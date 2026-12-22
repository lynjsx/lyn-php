<?php

declare(strict_types=1);

namespace Lyn\Live;

use Closure;
use InvalidArgumentException;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use RuntimeException;
use Throwable;

/**
 * Zero-dependency realtime subscription & database change-tracking manager for Lyn's `live()` API.
 *
 * - Deny-by-default channel authorization: `Live::channel('orders', fn (?array $user): bool => $user !== null)`
 *   Supports parameterized patterns like `'order:{id}'` or `'job:{id}'`.
 * - Opt-in DB table watching: `Live::watch(['orders', 'messages'])` hooks `Query::insert/update/delete`
 *   with zero overhead on unwatched tables.
 * - Explicit publishing: `Live::publish('orders', ['action' => 'created'])` or `Live::publish("job:{$id}", $progress)`.
 * - Works out-of-the-box via lightweight cursor polling (`GET /_lyn/live?channels=...&since=...`) so PHP-FPM
 *   workers are never blocked, with an optional external Push Hub (`Live::useHub(...)`) for instant push.
 */
final class Live
{
    public const PATH = '/_lyn/live';
    public const EVENTS_TABLE = '_lyn_live_events';

    /** @var array<string, ?Closure(string, string, array<string, mixed>): (string|list<string>|null)> table => mapper */
    private static array $watchedTables = [];

    /** @var list<array{pattern: string, regex: string, guard: Closure}> */
    private static array $channels = [];

    private static string $connection = 'default';

    /** @var array<string, bool> connection => table ensured */
    private static array $ensured = [];

    private static ?string $hubUrl = null;
    private static ?string $hubSecret = null;
    private static ?TransportInterface $transport = null;

    private static int $retentionSeconds = 3600;
    private static int $lastAutoPruneAt = 0;

    private static bool $suppressNotify = false;

    private static int $trackDepth = 0;

    /** @var list<list<array{table: string, where: array<string, mixed>}>> */
    private static array $trackedReads = [];

    /**
     * Change notifications held back until the write's transaction has ended (see `notifyTable()`).
     *
     * @var list<array{conn: string, channel: string, payload: mixed, event: string, id: ?int}>
     */
    private static array $deferred = [];

    private static bool $flushOnShutdown = false;

    /** @var ?Closure(string, Throwable): void */
    private static ?Closure $onPublishFailure = null;

    /**
     * How long APCu may vouch for the newest event id. APCu is per host (and per FPM pool), so it never hears
     * about events published by queue workers, the scheduler or other hosts: past this many seconds a poll
     * asks the database again, which bounds how late such an event can show up.
     */
    private const CURSOR_CACHE_SECONDS = 1;

    /** Sets the DB connection name used for `_lyn_live_events` (default: 'default'). */
    public static function useConnection(string $connection): void
    {
        self::$connection = $connection;
    }

    /**
     * Configures an optional external Push Hub (e.g. a Go/Limer SSE server) to receive instant
     * fire-and-forget notifications whenever `Live::publish()` emits an event.
     */
    public static function useHub(?string $url, ?string $secret = null): void
    {
        if ($url === null || trim($url) === '') {
            self::$hubUrl = null;
            self::$hubSecret = null;
            return;
        }
        $clean = rtrim(trim($url), '/');
        if (preg_match('#^https?://#i', $clean) !== 1) {
            throw new InvalidArgumentException('Live hub URL must use http:// or https:// scheme');
        }
        self::$hubUrl = $clean;
        self::$hubSecret = $secret;
    }

    /** Returns the configured external Push Hub URL, or `null` if using built-in `/_lyn/live`. */
    public static function hubUrl(): ?string
    {
        return self::$hubUrl;
    }

    /**
     * Installs a custom scale-out realtime transport (e.g. `RedisTransport` or `MercureTransport`).
     * Pass `null` to restore the default SQL database transport.
     */
    public static function useTransport(?TransportInterface $transport): void
    {
        self::$transport = $transport;
    }

    /** Returns the active custom transport, or `null` when using the built-in SQL table transport. */
    public static function transport(): ?TransportInterface
    {
        return self::$transport;
    }

    /** Configures Lyn `live()` to run on Redis (zero-dependency pure-PHP RESP client). */
    public static function useRedis(
        string $dsn = 'redis://127.0.0.1:6379',
        string $prefix = 'lyn:live',
        int $maxEventsPerChannel = 500,
        int $ttlSeconds = 3600,
    ): RedisTransport {
        $t = new RedisTransport($dsn, $prefix, $maxEventsPerChannel, $ttlSeconds);
        self::$transport = $t;
        return $t;
    }

    /** Configures Lyn `live()` to publish via a Mercure Hub with scoped HS256 subscriber JWTs. */
    public static function useMercure(
        string $hubUrl,
        string $publisherJwtKey,
        ?string $subscriberJwtKey = null,
        string $topicPrefix = 'https://lyn.local/live/',
        bool $privateUpdates = true,
    ): MercureTransport {
        $t = new MercureTransport($hubUrl, $publisherJwtKey, $subscriberJwtKey, $topicPrefix, $privateUpdates);
        self::$transport = $t;
        return $t;
    }

    /**
     * Returns `{hub, token, hubUrl?}` for browser SSE upgrade if a push hub or transport is configured, else `null`.
     *
     * @param list<string> $channels
     * @return array{hub: string, token?: string, hubUrl?: string}|null
     */
    public static function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array
    {
        if (self::$transport !== null) {
            $tHub = self::$transport->hubConnectionFor($channels, $ttlSeconds);
            if ($tHub !== null) {
                return $tHub;
            }
        }
        if (self::$hubUrl === null || self::$hubSecret === null || self::$hubSecret === '') {
            return null;
        }
        return [
            'hub' => self::$hubUrl,
            'token' => self::signToken($channels, $ttlSeconds),
        ];
    }

    /** Sets how long (seconds) live events are retained before automatic pruning (default: 3600s; 0 disables auto-prune). */
    public static function setRetention(int $seconds): void
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Retention seconds must be >= 0');
        }
        self::$retentionSeconds = $seconds;
    }

    /**
     * Signs a short-lived HMAC-SHA256 subscription token for an external Push Hub (e.g. Go/Limer SSE server),
     * authorizing the holder to subscribe only to the listed $channels without calling PHP on every message.
     *
     * @param list<string> $channels
     */
    public static function signToken(array $channels, int $ttlSeconds = 300, ?int $now = null): string
    {
        if (self::$hubSecret === null || self::$hubSecret === '') {
            throw new InvalidArgumentException('Live::useHub($url, $secret) must be configured with a non-empty secret to sign hub tokens');
        }
        $ts = $now ?? time();
        $payload = json_encode([
            'channels' => array_values(array_unique($channels)),
            'exp' => $ts + max(10, $ttlSeconds),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $b64 = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $b64, self::$hubSecret, true)), '+/', '-_'), '=');
        return $b64 . '.' . $sig;
    }

    /**
     * Verifies a signed hub token and returns its authorized channel list, or `null` if invalid/expired.
     *
     * @return list<string>|null
     */
    public static function verifyToken(string $token, ?int $now = null): ?array
    {
        if (self::$hubSecret === null || self::$hubSecret === '' || !str_contains($token, '.')) {
            return null;
        }
        [$b64, $sig] = explode('.', $token, 2);
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $b64, self::$hubSecret, true)), '+/', '-_'), '=');
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $json = base64_decode(strtr($b64, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['exp'], $data['channels']) || !is_array($data['channels'])) {
            return null;
        }
        if ((int) $data['exp'] < ($now ?? time())) {
            return null;
        }
        return array_values(array_map('strval', $data['channels']));
    }

    /**
     * Registers an authorization guard for a live channel (exact name or `{param}` pattern).
     * Unregistered channels are denied (`403 Forbidden`) by default.
     *
     * When $watch is true (default), table-shaped patterns like `'orders'` or `'orders:{id}'` also
     * automatically opt the `'orders'` table into live change notifications (unless already watched).
     *
     *     Live::channel('orders', fn (?array $user): bool => $user !== null);
     *     Live::channel('orders:{id}', fn (?array $user, string $id): bool => $user !== null);
     *
     * @param callable(?array<string, mixed>, string ...$params): bool $guard
     */
    public static function channel(string $pattern, callable $guard, bool $watch = true): void
    {
        $clean = trim($pattern);
        if ($clean === '') {
            throw new InvalidArgumentException('Live channel pattern cannot be empty');
        }
        $regex = self::compilePattern($clean);
        $closure = Closure::fromCallable($guard);

        $updated = false;
        foreach (self::$channels as $idx => $entry) {
            if ($entry['pattern'] === $clean) {
                self::$channels[$idx] = ['pattern' => $clean, 'regex' => $regex, 'guard' => $closure];
                $updated = true;
                break;
            }
        }
        if (!$updated) {
            self::$channels[] = ['pattern' => $clean, 'regex' => $regex, 'guard' => $closure];
        }

        if ($watch) {
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)$/', $clean, $m) === 1 && !array_key_exists($m[1], self::$watchedTables)) {
                self::$watchedTables[$m[1]] = null;
            } elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*):\{[A-Za-z_][A-Za-z0-9_]*\}$/', $clean, $m) === 1
                && $m[1] !== 'job' && !array_key_exists($m[1], self::$watchedTables)) {
                self::$watchedTables[$m[1]] = null;
            }
        }
    }

    /**
     * The registered channels and patterns, as written, in the order they were registered.
     *
     * @return list<string>
     * @internal
     */
    public static function patterns(): array
    {
        return array_column(self::$channels, 'pattern');
    }

    /** Whether $name stands for many channels: it has a {param} part. @internal */
    public static function isPattern(string $name): bool
    {
        return preg_match('/\{[A-Za-z_][A-Za-z0-9_]*\}/', $name) === 1;
    }

    /**
     * What Lyn Studio's Live Hub shows: the newest events of all channels, and the channels that have events, the one
     * with the latest event first. It only reads: no table yet is no events.
     *
     * @return array{events: list<array{id: int, channel: string, event: string, payload: string, createdAt: int}>, channels: list<string>}
     *         payload: its JSON, as it is stored
     * @throws RuntimeException when what is kept can't be listed; the message says why
     * @internal
     */
    public static function recent(int $limit): array
    {
        if (self::$transport !== null) {
            if (!self::$transport instanceof Listing) {
                throw new RuntimeException('This transport can\'t list its events');
            }
            return self::$transport->recent($limit);
        }
        $conn = self::$connection;
        if (!Db::hasConnection($conn)) {
            throw new RuntimeException('No database is connected, and that is where events are kept');
        }
        if (!Schema::hasTable(self::EVENTS_TABLE, $conn)) {
            return ['events' => [], 'channels' => []];
        }
        $events = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'channel' => (string) $row['channel'],
            'event' => (string) $row['event'],
            'payload' => (string) ($row['payload'] ?? 'null'),
            'createdAt' => (int) $row['created_at'],
        ], Db::table(self::EVENTS_TABLE, $conn)->select('id', 'channel', 'event', 'payload', 'created_at')->orderBy('id', 'desc')->limit($limit)->get());
        $channels = Db::table(self::EVENTS_TABLE, $conn)->select('channel')->orderBy('id', 'desc')->limit(1000)->get();
        return ['events' => $events, 'channels' => array_values(array_unique(array_map(strval(...), array_column($channels, 'channel'))))];
    }

    /** What $channel must not be, as publish() would say it; null when it is a name to publish on. @internal */
    public static function channelProblem(string $channel): ?string
    {
        try {
            self::checkChannel($channel);
            return null;
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    /** Returns true if any channel guards have been registered. */
    public static function hasChannels(): bool
    {
        return self::$channels !== [];
    }

    /** Returns true if a registered channel pattern matches $channel (without running the guard). */
    public static function hasChannelMatching(string $channel): bool
    {
        foreach (self::$channels as $entry) {
            if (preg_match($entry['regex'], $channel) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks whether $user is authorized to subscribe to $channel (the guard must return exactly `true`).
     *
     * @param array<string, mixed>|null $user
     */
    public static function canSubscribe(string $channel, ?array $user = null): bool
    {
        $clean = trim($channel);
        if ($clean === '' || strlen($clean) > 191 || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
            return false;
        }
        foreach (self::$channels as $entry) {
            if (preg_match($entry['regex'], $clean, $matches) === 1) {
                array_shift($matches);
                // Only a real `true` allows, like Context and Studio guards: a guard written as
                // `fn () => Auth::user()` returns an array or null, and must not let a guest in by accident
                return ($entry['guard'])($user, ...$matches) === true;
            }
        }
        return false;
    }

    /**
     * Opts one or more database tables into automatic live change notifications on insert/update/delete.
     * Unwatched tables incur zero overhead.
     *
     * @param string|list<string> $tables
     * @param (callable(string, string, array<string, mixed>): (string|list<string>|null))|null $channelMapper
     */
    public static function watch(string|array $tables, ?callable $channelMapper = null): void
    {
        $list = is_array($tables) ? $tables : [$tables];
        $mapper = $channelMapper !== null ? Closure::fromCallable($channelMapper) : null;
        foreach ($list as $table) {
            $t = trim($table);
            if ($t === '') {
                throw new InvalidArgumentException('Watched table name cannot be empty');
            }
            self::$watchedTables[$t] = $mapper;
        }
    }

    /** Fast O(1) check used by `Query` so unwatched tables pay zero overhead. */
    public static function hasWatchers(): bool
    {
        return self::$watchedTables !== [];
    }

    public static function isWatching(string $table): bool
    {
        return array_key_exists($table, self::$watchedTables);
    }

    /** Fast O(1) check used by `Query` during `live(list_orders())` SSR read-tracking. */
    public static function isTrackingReads(): bool
    {
        return self::$trackDepth > 0;
    }

    /**
     * Records a table read (and simple `where` equality filters) during `Live::trackReads()`.
     *
     * @param array<string, mixed> $where
     */
    public static function recordRead(string $table, array $where = []): void
    {
        if (self::$trackDepth <= 0 || $table === self::EVENTS_TABLE) {
            return;
        }
        self::$trackedReads[self::$trackDepth - 1][] = ['table' => $table, 'where' => $where];
    }

    /**
     * Executes $fn while tracking every DB table queried via `Query::get()` / `Query::count()`,
     * returning `[$result, $inferredChannels]`.
     *
     * @template T
     * @param Closure(): T $fn
     * @return array{0: T, 1: list<string>}
     */
    public static function trackReads(Closure $fn): array
    {
        self::$trackedReads[self::$trackDepth] = [];
        self::$trackDepth++;
        try {
            $result = $fn();
        } finally {
            self::$trackDepth--;
            $reads = self::$trackedReads[self::$trackDepth] ?? [];
            unset(self::$trackedReads[self::$trackDepth]);
        }

        $channels = [];
        foreach ($reads as $read) {
            $table = $read['table'];
            $where = $read['where'];
            $specific = null;
            if (isset($where['id']) && (is_int($where['id']) || is_string($where['id']))) {
                $candidate = $table . ':' . $where['id'];
                if (self::hasChannelMatching($candidate)) {
                    $specific = $candidate;
                }
            }
            $ch = $specific ?? $table;
            if (!in_array($ch, $channels, true)) {
                $channels[] = $ch;
            }
        }

        return [$result, $channels];
    }

    /**
     * Called by `Lyn\Db\Query` after a mutating statement succeeds on $table.
     *
     * The write has already happened, so this never throws: a failed publish (Redis or Mercure down, a bad
     * mapper) is logged, or passed to `Live::onPublishFailure()`, and the write stands. Inside a transaction,
     * the built-in SQL transport records the event in that same transaction, so it commits or rolls back with
     * the write. Inside `Db::transaction()`, Redis, Mercure and push-hub notifications are sent once it has
     * committed (Db::afterCommit), and not at all if it rolls back, or if the nested transaction() the write
     * was in does. In a transaction begun on the PDO directly, which Lyn can't follow, they are held until it
     * has ended, and also sent after a rollback (subscribers then refetch unchanged data).
     *
     * @param array<string, mixed> $context
     */
    public static function notifyTable(string $table, string $action, array $context = [], ?string $connection = null): void
    {
        if (self::$suppressNotify || $table === self::EVENTS_TABLE || !array_key_exists($table, self::$watchedTables)) {
            return;
        }
        self::flushDeferred();
        try {
            $channelList = self::channelsFor($table, $action, $context);
        } catch (Throwable $e) {
            self::reportPublishFailure($table, $e);
            return;
        }
        // Never leak arbitrary WHERE clause values (e.g. reset tokens, emails) into public event payloads
        $publicContext = $context;
        unset($publicContext['where']);
        $payload = ['table' => $table, 'action' => $action] + $publicContext;

        foreach ($channelList as $ch) {
            $ch = trim((string) $ch);
            if ($ch === '') {
                continue;
            }
            try {
                self::publishForWrite($ch, $payload, $action, $connection);
            } catch (Throwable $e) {
                self::reportPublishFailure($ch, $e);
            }
        }
    }

    /**
     * Runs $work without a notification for the rows it writes, whatever tables are watched.
     *
     * @internal
     */
    public static function withoutTableEvents(Closure $work): mixed
    {
        $before = self::$suppressNotify;
        self::$suppressNotify = true;
        try {
            return $work();
        } finally {
            self::$suppressNotify = $before;
        }
    }

    /**
     * Sends change notifications that were held back while their transaction was open, once it has ended.
     * Lyn calls this on its next table notification, after each queue job, and at shutdown; call it yourself
     * in a long-running process that writes in transactions and then sits idle.
     */
    public static function flushDeferred(): void
    {
        if (self::$deferred === []) {
            return;
        }
        $pending = self::$deferred;
        self::$deferred = [];
        foreach ($pending as $item) {
            if (self::inTransaction($item['conn'])) {
                self::$deferred[] = $item;
                continue;
            }
            self::deliver($item);
        }
    }

    /** Sends a held notification: never throws, failures go to onPublishFailure() / the error log. */
    private static function deliver(array $item): void
    {
        try {
            if ($item['id'] === null) {
                self::publish($item['channel'], $item['payload'], $item['event'], $item['conn']);
            } elseif (self::$hubUrl !== null) {
                self::notifyHub($item['id'], $item['channel'], $item['event'], $item['payload']);
            }
        } catch (Throwable $e) {
            self::reportPublishFailure($item['channel'], $e);
        }
    }

    /**
     * Handles publish failures from table notifications (default: `error_log`), e.g. to send them to an
     * error tracker. Pass `null` to restore the default.
     *
     * @param ?callable(string $channel, Throwable $error): void $handler
     */
    public static function onPublishFailure(?callable $handler): void
    {
        self::$onPublishFailure = $handler !== null ? Closure::fromCallable($handler) : null;
    }

    /**
     * @param array<string, mixed> $context
     * @return list<mixed>
     */
    private static function channelsFor(string $table, string $action, array $context): array
    {
        $mapper = self::$watchedTables[$table];
        if ($mapper !== null) {
            $channels = $mapper($table, $action, $context);
        } else {
            $channels = [$table];
            $rowId = $context['id'] ?? ($context['where']['id'] ?? null);
            if ($rowId !== null && (is_int($rowId) || is_string($rowId))) {
                $rowChannel = $table . ':' . $rowId;
                if (self::hasChannelMatching($rowChannel)) {
                    $channels[] = $rowChannel;
                }
            }
        }
        if ($channels === null) {
            return [];
        }
        return is_array($channels) ? array_values($channels) : [$channels];
    }

    /** Publishes a table notification, holding back what mustn't leave before the write's transaction ends. */
    private static function publishForWrite(string $channel, mixed $payload, string $event, ?string $connection): void
    {
        $clean = self::checkChannel($channel);
        $writeConn = $connection ?? self::$connection;
        $inTransaction = self::inTransaction($writeConn);
        if (self::$transport !== null) {
            if ($inTransaction) {
                self::defer(['conn' => $writeConn, 'channel' => $clean, 'payload' => $payload, 'event' => $event, 'id' => null]);
                return;
            }
            self::publish($clean, $payload, $event, $connection);
            return;
        }
        $id = self::insertEvent($clean, $payload, $event, $connection, null);
        if (self::$hubUrl !== null) {
            if ($inTransaction) {
                self::defer(['conn' => $writeConn, 'channel' => $clean, 'payload' => $payload, 'event' => $event, 'id' => $id]);
            } else {
                self::notifyHub($id, $clean, $event, $payload);
            }
        }
    }

    /**
     * Holds a notification until the write's transaction ends. Inside Db::transaction() it goes out after the
     * COMMIT and a rollback drops it; in a transaction begun on the PDO directly, which Lyn can't follow, it
     * waits in $deferred for flushDeferred() once the transaction is over, however it ended.
     *
     * @param array{conn: string, channel: string, payload: mixed, event: string, id: ?int} $item
     */
    private static function defer(array $item): void
    {
        if (Db::transactionLevel($item['conn']) > 0) {
            Db::afterCommit(static fn () => self::deliver($item), $item['conn']);
            return;
        }
        self::$deferred[] = $item;
        if (!self::$flushOnShutdown) {
            self::$flushOnShutdown = true;
            // A transaction still open at shutdown is rolled back by PDO, and flushDeferred() keeps (drops) its items
            register_shutdown_function(static fn () => self::flushDeferred());
        }
    }

    private static function inTransaction(string $connection): bool
    {
        return Db::inTransaction($connection);
    }

    private static function reportPublishFailure(string $channel, Throwable $e): void
    {
        if (self::$onPublishFailure !== null) {
            try {
                (self::$onPublishFailure)($channel, $e);
                return;
            } catch (Throwable) {
                // fall through to the log: a broken handler mustn't turn into a failed write
            }
        }
        \Lyn\Runtime\ErrorLog::write("[lyn] Live: publishing to '{$channel}' failed; the database write itself went through. "
            . get_class($e) . ': ' . $e->getMessage());
    }

    private static function checkChannel(string $channel): string
    {
        $clean = trim($channel);
        if ($clean === '' || strlen($clean) > 191 || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
            throw new InvalidArgumentException('Live channel must be a non-empty string without control characters (max 191 chars)');
        }
        return $clean;
    }

    /** Ensures `_lyn_live_events` exists on $connection (idempotent). */
    public static function ensureTable(?string $connection = null): void
    {
        $conn = Db::real($connection ?? self::$connection);
        if (isset(self::$ensured[$conn])) {
            return;
        }
        if (Db::driver($conn) === 'mysql' && self::inTransaction($conn)) {
            // MySQL commits the open transaction on any CREATE TABLE, even IF NOT EXISTS of a table that is there,
            // which would take the caller's rollback away: only look
            if (!Schema::hasTable(self::EVENTS_TABLE, $conn)) {
                throw new RuntimeException('Live: the ' . self::EVENTS_TABLE . ' table does not exist yet, and creating it inside '
                    . 'a transaction would commit the transaction on MySQL. Call Live::ensureTable() once outside a transaction '
                    . '(at deploy time, in a migration or at boot).');
            }
            self::$ensured[$conn] = true;
            return;
        }
        Schema::create(self::EVENTS_TABLE, static function (Table $t): void {
            $t->id();
            $t->string('channel', 191);
            $t->string('event', 64)->default('change');
            $t->text('payload')->nullable();
            $t->integer('created_at');
            $t->index(['channel', 'id']);
            $t->index(['created_at']);
        }, ifNotExists: true, connection: $conn);
        // Inside a transaction the CREATE can still be rolled back (SQLite and PostgreSQL DDL is transactional),
        // so only remember it once it can't be
        if (!self::inTransaction($conn)) {
            self::$ensured[$conn] = true;
        }
    }

    /**
     * Publishes an event onto $channel and returns its monotonic cursor ID.
     *
     * Unlike the automatic table notifications, an explicit publish sends at once and throws if the
     * transport fails, so the caller decides: catch it, or let it fail the request (or roll back the
     * transaction it runs in).
     */
    public static function publish(
        string $channel,
        mixed $payload = null,
        string $event = 'change',
        ?string $connection = null,
        ?int $now = null,
    ): int {
        $clean = self::checkChannel($channel);
        if (self::$transport !== null) {
            $id = self::$transport->publish($clean, $event, $payload, $now);
            if (self::$hubUrl !== null) {
                self::notifyHub($id, $clean, $event, $payload);
            }
            return $id;
        }
        $id = self::insertEvent($clean, $payload, $event, $connection, $now);
        if (self::$hubUrl !== null) {
            self::notifyHub($id, $clean, $event, $payload);
        }
        return $id;
    }

    /** Stores an event in `_lyn_live_events` (the built-in SQL transport) and returns its id. */
    private static function insertEvent(string $clean, mixed $payload, string $event, ?string $connection, ?int $now): int
    {
        $conn = Db::real($connection ?? self::$connection);
        self::ensureTable($conn);

        $ts = $now ?? time();
        $encoded = $payload !== null
            ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            : null;

        $quiet = self::$suppressNotify;
        self::$suppressNotify = true;
        try {
            // A savepoint when the caller is inside a transaction: on PostgreSQL one failed statement aborts the
            // whole transaction, so a failed event insert would otherwise take the caller's write down with it
            $id = Db::transaction(static function () use ($conn, $clean, $event, $encoded, $ts): int {
                $id = (int) Db::table(self::EVENTS_TABLE, $conn)->insertGetId([
                    'channel' => $clean,
                    'event' => $event,
                    'payload' => $encoded,
                    'created_at' => $ts,
                ]);
                if (self::$retentionSeconds > 0 && ($ts - self::$lastAutoPruneAt) >= 60) {
                    self::$lastAutoPruneAt = $ts;
                    Db::table(self::EVENTS_TABLE, $conn)->where('created_at', '<=', $ts - self::$retentionSeconds)->delete();
                }
                return $id;
            }, $conn);
        } finally {
            self::$suppressNotify = $quiet;
        }

        self::cacheCursor($conn, $id);
        return $id;
    }

    /**
     * Returns the current highest event cursor ID (0 if no events or table not yet created).
     * Uses APCu when available to spare the database (at most one query per second per host); never creates
     * tables eagerly.
     */
    public static function latestCursor(?string $connection = null): int
    {
        if (self::$transport !== null) {
            return self::$transport->latestCursor();
        }
        $conn = $connection ?? self::$connection;
        if (self::hasApcu()) {
            $ok = false;
            $cached = \apcu_fetch("lyn:live:{$conn}:cursor", $ok);
            if ($ok && is_int($cached)) {
                return $cached;
            }
        }
        if (!Db::hasConnection($conn) || !Schema::hasTable(self::EVENTS_TABLE, $conn)) {
            return 0;
        }
        $row = Db::selectOne(
            'SELECT MAX(' . Db::quoteIdentifier('id', $conn) . ') AS m FROM ' . Db::quoteIdentifier(self::EVENTS_TABLE, $conn),
            [],
            $conn,
        );
        $cursor = (int) ($row['m'] ?? 0);
        if (self::hasApcu()) {
            \apcu_store("lyn:live:{$conn}:cursor", $cursor, self::CURSOR_CACHE_SECONDS);
        }
        return $cursor;
    }

    /**
     * Fetches events for $channels with `id > $afterId`.
     * When APCu is enabled and knows no event newer than $afterId (it re-checks the database at least every
     * second, see CURSOR_CACHE_SECONDS), returns at once with 0 DB queries.
     *
     * @param list<string> $channels
     * @return array{cursor: int, events: list<array{id: int, channel: string, event: string, payload: mixed, createdAt: int}>}
     */
    public static function since(array $channels, int $afterId = 0, int $limit = 50, ?string $connection = null): array
    {
        $conn = $connection ?? self::$connection;
        $channels = array_values(array_unique(array_filter(array_map('trim', $channels), static fn (string $c): bool => $c !== '')));
        $after = max(0, $afterId);
        if ($channels === []) {
            return ['cursor' => $after, 'events' => []];
        }
        if (self::$transport !== null) {
            return self::$transport->since($channels, $after, max(1, min(200, $limit)));
        }

        // Fast path: nothing newer than $after as of the last second (see CURSOR_CACHE_SECONDS)
        if (self::hasApcu() && self::latestCursor($conn) <= $after) {
            return ['cursor' => $after, 'events' => []];
        }

        if (!Db::hasConnection($conn) || !Schema::hasTable(self::EVENTS_TABLE, $conn)) {
            return ['cursor' => $after, 'events' => []];
        }

        // The builder quotes identifiers and writes the row limit in the connection's own dialect
        $rows = Db::table(self::EVENTS_TABLE, $conn)
            ->select('id', 'channel', 'event', 'payload', 'created_at')
            ->where('id', '>', $after)
            ->whereIn('channel', $channels)
            ->orderBy('id', 'asc')
            ->limit(max(1, min(200, $limit)))
            ->get();

        $cursor = $after;
        $events = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if ($id > $cursor) {
                $cursor = $id;
            }
            $payload = null;
            if (isset($row['payload']) && $row['payload'] !== null && $row['payload'] !== '') {
                $payload = json_decode((string) $row['payload'], true);
            }
            $events[] = [
                'id' => $id,
                'channel' => (string) $row['channel'],
                'event' => (string) $row['event'],
                'payload' => $payload,
                'createdAt' => (int) $row['created_at'],
            ];
        }

        return ['cursor' => $cursor, 'events' => $events];
    }

    /** Deletes live events older than $olderThanSeconds and returns the count removed. */
    public static function prune(int $olderThanSeconds = 3600, ?string $connection = null, ?int $now = null): int
    {
        if (self::$transport !== null) {
            return self::$transport->prune($olderThanSeconds, $now);
        }
        $conn = $connection ?? self::$connection;
        if (!Db::hasConnection($conn) || !Schema::hasTable(self::EVENTS_TABLE, $conn)) {
            return 0;
        }
        $cutoff = ($now ?? time()) - max(0, $olderThanSeconds);
        return Db::table(self::EVENTS_TABLE, $conn)->where('created_at', '<=', $cutoff)->delete();
    }

    /** Resets all in-memory watchers, channel guards, and hub configuration (for tests). */
    public static function reset(): void
    {
        self::$watchedTables = [];
        self::$channels = [];
        self::$connection = 'default';
        self::$ensured = [];
        self::$hubUrl = null;
        self::$hubSecret = null;
        self::$transport = null;
        self::$retentionSeconds = 3600;
        self::$lastAutoPruneAt = 0;
        self::$suppressNotify = false;
        self::$trackDepth = 0;
        self::$trackedReads = [];
        self::$deferred = [];
        self::$onPublishFailure = null;
        // The APCu cursor cache outlives the database it was read from (APCu is on under phpdbg and FPM, where
        // apc.enable_cli doesn't apply): a later database would otherwise get the old cursor for 1s
        if (self::hasApcu()) {
            if (class_exists(\APCUIterator::class)) {
                \apcu_delete(new \APCUIterator('/^lyn:live:.*:cursor$/'));
            } else {
                \apcu_delete('lyn:live:default:cursor');
            }
        }
    }

    private static function hasApcu(): bool
    {
        return function_exists('apcu_enabled') && \apcu_enabled();
    }

    private static function cacheCursor(string $conn, int $id): void
    {
        if (!self::hasApcu()) {
            return;
        }
        \apcu_store("lyn:live:{$conn}:cursor", $id, self::CURSOR_CACHE_SECONDS);
    }

    private static function compilePattern(string $pattern): string
    {
        $escaped = preg_quote($pattern, '#');
        $regex = preg_replace('/\\\\\{([A-Za-z_][A-Za-z0-9_]*)\\\\\}/', '([^/:]+)', $escaped);
        return '#^' . $regex . '$#';
    }

    private static function notifyHub(int $id, string $channel, string $event, mixed $payload): void
    {
        $url = self::$hubUrl . '/publish';
        $headers = ['Content-Type' => 'application/json'];
        if (self::$hubSecret !== null && self::$hubSecret !== '') {
            $headers['X-Lyn-Live-Secret'] = self::$hubSecret;
        }
        $body = (string) json_encode(['id' => $id, 'channel' => $channel, 'event' => $event, 'payload' => $payload]);
        // Certificates checked and no redirects: one would take the hub's secret to wherever it points
        $ctx = \Lyn\Http\Outbound::context('POST', $headers, $body, 0.25);
        @file_get_contents($url, false, $ctx);
    }
}

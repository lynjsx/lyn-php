<?php

declare(strict_types=1);

namespace Lyn\Live;

use Closure;
use InvalidArgumentException;
use Lyn\Redis\Connection;
use RuntimeException;

/**
 * Zero-dependency pure-PHP Redis transport for `Lyn\Live\Live` (no `ext-redis` required).
 *
 * Uses raw RESP2 over `stream_socket_client` (TCP or Unix socket):
 * - Monotonic cursor via `INCR <prefix>:seq`, never below the clock's milliseconds
 * - Instant fan-out via `PUBLISH <prefix>:pubsub:<channel> <json>` (for external SSE/WS gateways)
 * - Rolling per-channel sorted-set buffer (`ZADD` + `ZREMRANGEBYRANK` + `EXPIRE`) so `since()`
 *   serves cursor polling with O(log N) Redis reads and zero SQL database queries.
 * An event is published with one `EVAL`, so that nobody sees half of it.
 */
final class RedisTransport implements TransportInterface, Listing
{
    /**
     * Numbers an event and stores it in one step. In several, a page that asks in between could get a later event
     * first, and would then never ask for this one. The number is at least the clock's milliseconds: when Redis has
     * lost its data (a restart without a saved file, FLUSHALL), pages that are open ask for what came after the last
     * number they saw, and numbers from 1 again would be older than that.
     *
     * KEYS: the counter, the channel's events, its Pub/Sub channel. ARGV: the event as JSON without its id, how many
     * events the channel keeps, for how many seconds (0: for good), the clock.
     */
    public const PUBLISH = <<<'LUA'
        local id = redis.call('INCR', KEYS[1])
        if id < tonumber(ARGV[4]) then
            id = tonumber(ARGV[4])
            redis.call('SET', KEYS[1], string.format('%.0f', id))
        end
        local event = '{"id":' .. string.format('%.0f', id) .. ',' .. string.sub(ARGV[1], 2)
        redis.call('ZADD', KEYS[2], string.format('%.0f', id), event)
        redis.call('ZREMRANGEBYRANK', KEYS[2], 0, -(tonumber(ARGV[2]) + 1))
        if tonumber(ARGV[3]) > 0 then
            redis.call('EXPIRE', KEYS[2], ARGV[3])
        end
        redis.call('PUBLISH', KEYS[3], event)
        return id
        LUA;

    private readonly Connection $connection;

    /** @var ?Closure(list<string>): mixed */
    private ?Closure $commandHandler;

    private ?string $hubUrl = null;
    private ?string $hubSecret = null;

    /**
     * @param string $dsn e.g. `redis://127.0.0.1:6379`, `redis://:secret@127.0.0.1:6379/2`, `unix:///var/run/redis/redis.sock`
     * @param ?callable(list<string>): mixed $commandHandler Optional custom RESP executor (for testing / custom clients)
     */
    public function __construct(
        string $dsn = 'redis://127.0.0.1:6379',
        private readonly string $prefix = 'lyn:live',
        private readonly int $maxEventsPerChannel = 500,
        private readonly int $ttlSeconds = 3600,
        float $timeout = 1.5,
        ?callable $commandHandler = null,
    ) {
        if ($this->maxEventsPerChannel < 1) {
            throw new InvalidArgumentException('maxEventsPerChannel must be >= 1');
        }
        $this->connection = new Connection($dsn, $timeout);
        $this->commandHandler = $commandHandler !== null ? Closure::fromCallable($commandHandler) : null;
    }

    /** Optional external SSE/WebSocket gateway that subscribes to Redis Pub/Sub. */
    public function withHub(string $url, string $secret): self
    {
        $clean = rtrim(trim($url), '/');
        if (preg_match('#^https?://#i', $clean) !== 1) {
            throw new InvalidArgumentException('Hub URL must use http:// or https:// scheme');
        }
        $this->hubUrl = $clean;
        $this->hubSecret = $secret;
        return $this;
    }

    public function publish(string $channel, string $event, mixed $payload = null, ?int $now = null): int
    {
        $json = json_encode([
            'channel' => $channel,
            'event' => $event,
            'payload' => $payload,
            'createdAt' => $now ?? time(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return (int) $this->cmd([
            'EVAL', self::PUBLISH, '3',
            "{$this->prefix}:seq", "{$this->prefix}:ch:{$channel}", "{$this->prefix}:pubsub:{$channel}",
            $json, (string) $this->maxEventsPerChannel, (string) max(0, $this->ttlSeconds), (string) (int) (microtime(true) * 1000),
        ]);
    }

    public function latestCursor(): int
    {
        $val = $this->cmd(['GET', "{$this->prefix}:seq"]);
        return is_numeric($val) ? (int) $val : 0;
    }

    public function since(array $channels, int $afterId = 0, int $limit = 50): array
    {
        $after = max(0, $afterId);
        $limit = max(1, min(200, $limit));

        // The newest number first, and nothing above it: an event published while the channels are read one after the
        // other would else move the page past an earlier one, on a channel that was read before that one came
        $answers = $this->cmds([
            ['GET', "{$this->prefix}:seq"],
            ...array_map(fn (string $ch): array => ['ZRANGEBYSCORE', "{$this->prefix}:ch:{$ch}", "({$after}", '+inf', 'LIMIT', '0', (string) $limit], $channels),
        ]);
        $newest = is_numeric($answers[0] ?? null) ? (int) $answers[0] : PHP_INT_MAX;

        $events = [];
        foreach (array_slice($answers, 1) as $rows) {
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $raw) {
                if (!is_string($raw)) {
                    continue;
                }
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && isset($decoded['id'], $decoded['channel'], $decoded['event']) && (int) $decoded['id'] <= $newest) {
                    $events[] = [
                        'id' => (int) $decoded['id'],
                        'channel' => (string) $decoded['channel'],
                        'event' => (string) $decoded['event'],
                        'payload' => $decoded['payload'] ?? null,
                        'createdAt' => (int) ($decoded['createdAt'] ?? 0),
                    ];
                }
            }
        }

        usort($events, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        if (count($events) > $limit) {
            $events = array_slice($events, 0, $limit);
        }

        $cursor = $after;
        foreach ($events as $ev) {
            if ($ev['id'] > $cursor) {
                $cursor = $ev['id'];
            }
        }

        return ['cursor' => $cursor, 'events' => $events];
    }

    /** Channels with a key each: more than these aren't gone through, one by one */
    private const MAX_CHANNELS = 1000;

    public function recent(int $limit): array
    {
        // SCAN, never KEYS, which stops the server for everybody; the prefix is a name, not a pattern
        $start = "{$this->prefix}:ch:";
        $match = preg_replace('/[*?\[\]\\\\]/', '\\\\$0', $start) . '*';
        $keys = [];
        $cursor = '0';
        do {
            $page = $this->cmd(['SCAN', $cursor, 'MATCH', $match, 'COUNT', '500']);
            $cursor = is_array($page) ? (string) ($page[0] ?? '0') : '0';
            foreach (is_array($page) && is_array($page[1] ?? null) ? $page[1] : [] as $key) {
                $keys[(string) $key] = true; // SCAN may give one twice
            }
            if (count($keys) > self::MAX_CHANNELS) {
                throw new RuntimeException('More than ' . self::MAX_CHANNELS . ' channels: too many to list');
            }
        } while ($cursor !== '0');

        // First the newest id of each channel: the newest $limit events are in the $limit channels with the highest
        $keys = array_map(strval(...), array_keys($keys));
        $newest = [];
        foreach ($this->cmds(array_map(static fn (string $key): array => ['ZREVRANGE', $key, '0', '0', 'WITHSCORES'], $keys)) as $i => $row) {
            if (is_array($row) && isset($row[1])) { // (not one that expired just now)
                $newest[$keys[$i]] = (int) $row[1];
            }
        }
        arsort($newest);
        $keys = array_map(strval(...), array_keys($newest));
        $events = [];
        $top = array_slice($keys, 0, $limit);
        foreach ($this->cmds(array_map(static fn (string $key): array => ['ZREVRANGE', $key, '0', (string) ($limit - 1)], $top)) as $rows) {
            foreach (is_array($rows) ? $rows : [] as $raw) {
                // (as objects: {} stays {})
                $record = is_string($raw) ? json_decode($raw) : null;
                if ($record === null && json_last_error() === JSON_ERROR_INVALID_PROPERTY_NAME) {
                    $record = (object) json_decode((string) $raw, true); // a key that starts with a NUL
                }
                if ($record instanceof \stdClass && isset($record->id, $record->channel, $record->event)) {
                    $events[] = [
                        'id' => (int) $record->id,
                        'channel' => (string) $record->channel,
                        'event' => (string) $record->event,
                        'payload' => (string) json_encode($record->payload ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
                        'createdAt' => (int) ($record->createdAt ?? 0),
                    ];
                }
            }
        }
        usort($events, static fn (array $a, array $b): int => $b['id'] <=> $a['id']);
        return ['events' => array_slice($events, 0, $limit), 'channels' => array_map(static fn (string $key): string => substr($key, strlen($start)), $keys)];
    }

    public function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array
    {
        if ($this->hubUrl === null || $this->hubSecret === null || $this->hubSecret === '') {
            return null;
        }
        $payload = json_encode([
            'channels' => array_values($channels),
            'exp' => time() + max(10, $ttlSeconds),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $b64 = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $b64, $this->hubSecret, true)), '+/', '-_'), '=');
        return [
            'hub' => $this->hubUrl,
            'token' => $b64 . '.' . $sig,
        ];
    }

    public function prune(int $olderThanSeconds = 3600, ?int $now = null): int
    {
        // Redis channel keys self-expire via TTL + ZREMRANGEBYRANK cap.
        return 0;
    }

    /** Encodes a Redis command array into a RESP2 wire payload. */
    public static function encodeResp(array $args): string
    {
        return Connection::encodeResp($args);
    }

    /**
     * Reads one RESP2 reply from a stream resource.
     *
     * @param resource $stream
     */
    public static function readResp($stream): mixed
    {
        return Connection::readResp($stream);
    }

    /** @param list<string> $args */
    public function cmd(array $args): mixed
    {
        if ($this->commandHandler !== null) {
            return ($this->commandHandler)($args);
        }
        return $this->connection->cmd($args);
    }

    /**
     * Several commands at once, and their answers in order: one round trip for all of them.
     *
     * @param list<list<string>> $commands
     * @return list<mixed>
     */
    private function cmds(array $commands): array
    {
        return $this->commandHandler !== null ? array_map($this->commandHandler, $commands) : $this->connection->cmds($commands);
    }

    public function close(): void
    {
        $this->connection->close();
    }

    /** @return array{target: string, user: ?string, pass: ?string, db: int} */
    public static function parseDsn(string $dsn): array
    {
        return Connection::parseDsn($dsn);
    }
}

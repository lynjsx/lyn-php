<?php

declare(strict_types=1);

namespace Lyn\Db;

use Closure;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Zero-dependency PDO database manager with named connections, nested savepoint transactions,
 * and query logging for Lyn Studio and tests.
 *
 *     Db::connect('sqlite:' . __DIR__ . '/app.db');
 *     $users = Db::table('users')->where('active', 1)->orderBy('id', 'desc')->get();
 */
final class Db
{
    /** @var array<string, PDO> */
    private static array $connections = [];

    /** @var array<string, array{dsn: string, username: ?string, password: ?string, options: array<int, mixed>, wal: bool}> */
    private static array $configs = [];

    /** @var array<string, int> transaction nesting depth per connection */
    private static array $txDepth = [];

    /** @var array<string, array<int, array<int|string, Closure>>> afterCommit() callbacks per connection and nesting level */
    private static array $afterCommit = [];

    /** @var array<string, array<int, array<int|string, Closure>>> the same for beforeCommit() */
    private static array $beforeCommit = [];

    /** How many beforeCommit() callbacks may wait: an import of a million rows mustn't fill the memory */
    private const MAX_WAITING = 10_000;

    /** @var array<string, string> driver name per connection */
    private static array $drivers = [];

    /** @var array<string, true> connection names in the order they were first registered */
    private static array $names = [];

    /** @var array<string, string> name => the connection that stands in for it, see standIn() */
    private static array $standIns = [];

    /** Seconds after which opening a MySQL or PostgreSQL connection gives up, see openWithin(); null: the driver's own */
    private static ?int $openWithin = null;

    private static bool $logging = false;

    /** @var list<array{connection: string, sql: string, bindings: array<int|string, mixed>, durationMs: float, rows: int, time: float}> */
    private static array $queryLog = [];

    private static int $maxLogEntries = 500;

    /**
     * Registers a lazy database connection (default: 'default'). The PDO connection is not opened until
     * the first query executes, so non-DB endpoints (e.g. /api/ping or cached pages) pay zero DB overhead.
     *
     * @param array<int, mixed> $options
     */
    public static function register(
        string $dsn,
        ?string $username = null,
        ?string $password = null,
        array $options = [],
        string $name = 'default',
        bool $wal = false,
    ): void {
        unset(self::$connections[$name], self::$drivers[$name], self::$txDepth[$name], self::$afterCommit[$name], self::$beforeCommit[$name]);
        self::$names[$name] = true;
        self::$configs[$name] = [
            'dsn' => $dsn,
            'username' => $username,
            'password' => $password,
            'options' => $options,
            'wal' => $wal,
        ];
    }

    /**
     * Connects a PDO instance (or DSN string) under a connection name (default: 'default').
     *
     * For SQLite, `PRAGMA journal_mode = WAL` is persistent in the database file header and is therefore
     * opt-in (`$wal = true` or one-time via `Db::enableWal()` / `Migrator::migrate()`) to avoid per-request
     * lock overhead in PHP-FPM.
     *
     * @param array<int, mixed> $options
     */
    public static function connect(
        string|PDO $dsnOrPdo,
        ?string $username = null,
        ?string $password = null,
        array $options = [],
        string $name = 'default',
        bool $wal = false,
    ): PDO {
        unset(self::$configs[$name]);
        if ($dsnOrPdo instanceof PDO) {
            $pdo = $dsnOrPdo;
        } else {
            // Auto-create parent directory for file-based SQLite
            if (str_starts_with($dsnOrPdo, 'sqlite:')) {
                $path = substr($dsnOrPdo, 7);
                if ($path !== ':memory:' && $path !== '' && !str_starts_with($path, 'file:')) {
                    $dir = dirname($path);
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0775, true);
                    }
                }
            }
            $defaults = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            if (self::$openWithin !== null && preg_match('/^(?:mysql|pgsql):/i', $dsnOrPdo) === 1) {
                $defaults[PDO::ATTR_TIMEOUT] = self::$openWithin; // (for SQLite it is how long to wait for a lock)
            }
            try {
                $pdo = new PDO($dsnOrPdo, $username, $password, $options + $defaults);
            } catch (\PDOException $e) {
                throw self::missingDriver($dsnOrPdo, $e) ?? $e;
            }
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000');
            if ($wal && ($dsnOrPdo instanceof PDO || !str_contains($dsnOrPdo, ':memory:'))) {
                self::setWal($pdo);
            }
        }

        self::$names[$name] = true;
        self::$connections[$name] = $pdo;
        self::$drivers[$name] = $driver;
        self::$txDepth[$name] = 0;
        unset(self::$afterCommit[$name], self::$beforeCommit[$name]);
        return $pdo;
    }

    /** "could not find driver" with the name of what is missing and the way to get it, or null for another error. */
    private static function missingDriver(string $dsn, \PDOException $e): ?\PDOException
    {
        $driver = strtolower((string) strstr($dsn, ':', true));
        $packages = ['sqlite' => 'php-sqlite3', 'mysql' => 'php-mysql', 'pgsql' => 'php-pgsql'];
        if (!isset($packages[$driver]) || in_array($driver, PDO::getAvailableDrivers(), true)) {
            return null;
        }
        return new \PDOException("This PHP has no pdo_{$driver}, the extension for the app's database."
            . " Ubuntu and Debian: sudo apt install {$packages[$driver]} (Homebrew's PHP has it); then start the app again", 0, $e);
    }

    /**
     * Persistently enables SQLite WAL journal mode (call once during setup/migrations, not per request).
     */
    public static function enableWal(string $name = 'default'): void
    {
        if (self::driver($name) === 'sqlite') {
            self::setWal(self::pdo($name));
        }
    }

    /** SQLite doesn't wait busy_timeout for this pragma: while another process uses the file, try again as long. */
    private static function setWal(PDO $pdo): void
    {
        for ($tries = 1; ; $tries++) {
            try {
                $pdo->exec('PRAGMA journal_mode = WAL');
                return;
            } catch (\PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 5 || $tries >= 100) { // 5: SQLITE_BUSY
                    throw $e;
                }
                usleep(50_000);
            }
        }
    }

    /**
     * The registered connections and their drivers, in the order they were registered; none is opened for it. The
     * driver is null when only opening the connection would tell (a DSN alias of php.ini).
     *
     * @return array<string, ?string>
     */
    public static function connections(): array
    {
        $out = [];
        foreach (array_keys(self::$names) as $name) {
            $name = (string) $name; // (PHP makes "7" a number when it is an array's key)
            $dsn = self::$configs[$name]['dsn'] ?? '';
            $out[$name] = self::$drivers[$name] ?? (preg_match('/^(\w+):/', $dsn, $m) === 1 ? strtolower($m[1]) : null);
        }
        return $out;
    }

    /**
     * Runs $work with $connection in the place of the connection called $name: whatever names $name, or no connection
     * at all, uses $connection until $work is done. A migration written for the default database runs on another one so.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     * @internal
     */
    public static function standIn(string $connection, Closure $work, string $name = 'default'): mixed
    {
        $before = self::$standIns;
        self::$standIns[$name] = self::real($connection);
        try {
            return $work();
        } finally {
            self::$standIns = $before;
        }
    }

    /**
     * The connection that is really used for $name: itself, unless another stands in for it.
     *
     * @internal
     */
    public static function real(string $name): string
    {
        return self::$standIns[$name] ?? $name;
    }

    /**
     * How long opening a MySQL or PostgreSQL connection may take from now on, in seconds; null: as long as the driver
     * waits by itself. Lyn Studio sets it for its own requests, so a server that doesn't answer can't hold it up.
     *
     * @internal
     */
    public static function openWithin(?int $seconds): void
    {
        self::$openWithin = $seconds;
    }

    public static function hasConnection(string $name = 'default'): bool
    {
        $name = self::real($name);
        return isset(self::$connections[$name]) || isset(self::$configs[$name]);
    }

    /** True only when the underlying PDO instance has actually been opened (false for lazy registered configs). */
    public static function isConnected(string $name = 'default'): bool
    {
        $name = self::real($name);
        return isset(self::$connections[$name]);
    }

    public static function pdo(string $name = 'default'): PDO
    {
        $name = self::real($name);
        if (!isset(self::$connections[$name])) {
            if (isset(self::$configs[$name])) {
                $cfg = self::$configs[$name];
                try {
                    return self::connect($cfg['dsn'], $cfg['username'], $cfg['password'], $cfg['options'], $name, $cfg['wal']);
                } catch (\Throwable $e) {
                    self::$configs[$name] = $cfg; // still registered: a worker tries again when the server is back
                    throw $e;
                }
            }
            throw new RuntimeException("Database connection '{$name}' is not configured. Call Db::connect() or Db::register() first.");
        }
        return self::$connections[$name];
    }

    public static function driver(string $name = 'default'): string
    {
        $name = self::real($name);
        if (!isset(self::$drivers[$name])) {
            if (isset(self::$configs[$name])) {
                $dsn = self::$configs[$name]['dsn'];
                $colon = strpos($dsn, ':');
                if ($colon !== false && $colon > 0) {
                    return strtolower(substr($dsn, 0, $colon));
                }
            }
            self::pdo($name);
        }
        return self::$drivers[$name];
    }

    public static function table(string $table, string $connection = 'default'): Query
    {
        return new Query($table, $connection);
    }

    /**
     * Executes a SELECT query and returns all rows as associative arrays.
     *
     * @param array<int|string, mixed> $bindings
     * @return list<array<string, mixed>>
     */
    public static function select(string $sql, array $bindings = [], string $connection = 'default'): array
    {
        $connection = self::real($connection);
        $bindings = self::checkBindings($bindings);
        $start = hrtime(true);
        $stmt = self::pdo($connection)->prepare($sql);
        $stmt->execute($bindings);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::record($connection, $sql, $bindings, $start, count($rows));
        return $rows;
    }

    /**
     * Executes a SELECT query and returns the first row or null.
     *
     * @param array<int|string, mixed> $bindings
     * @return array<string, mixed>|null
     */
    public static function selectOne(string $sql, array $bindings = [], string $connection = 'default'): ?array
    {
        $rows = self::select($sql, $bindings, $connection);
        return $rows[0] ?? null;
    }

    /**
     * Executes an INSERT, UPDATE, DELETE, or DDL statement and returns affected row count.
     *
     * @param array<int|string, mixed> $bindings
     */
    public static function statement(string $sql, array $bindings = [], string $connection = 'default'): int
    {
        $connection = self::real($connection);
        $bindings = self::checkBindings($bindings);
        $start = hrtime(true);
        $stmt = self::pdo($connection)->prepare($sql);
        $stmt->execute($bindings);
        $count = $stmt->rowCount();
        self::record($connection, $sql, $bindings, $start, $count);
        return $count;
    }

    /**
     * Executes an INSERT and returns the last insert ID as string (or int if numeric).
     *
     * @param array<int|string, mixed> $bindings
     */
    public static function insert(string $sql, array $bindings = [], string $connection = 'default'): string
    {
        self::statement($sql, $bindings, $connection);
        return (string) self::pdo($connection)->lastInsertId();
    }

    /**
     * Runs $callback once the transaction() it is called in has committed, or now when no transaction() is
     * open on $connection. A rollback drops it: of the whole transaction, or of the nested transaction() it
     * was registered in (a savepoint), and so does a retry of the transaction after a lock error. Use it for
     * what must only happen if the data is really there: notifications, emails, cache invalidation.
     *
     * The callbacks run in the order they were registered, after the COMMIT. If one throws, the others still
     * run and the first exception is rethrown: the transaction has committed all the same.
     *
     * A transaction begun on the PDO directly (`Db::pdo()->beginTransaction()`) isn't tracked: there,
     * $callback runs at once.
     *
     * @param ?string $once a name: $callback isn't added when one of that name already waits in this transaction() or in
     *        one around it, so that a thousand changes make one call
     */
    public static function afterCommit(Closure $callback, string $connection = 'default', ?string $once = null): void
    {
        $connection = self::real($connection);
        $level = self::$txDepth[$connection] ?? 0;
        if ($level === 0) {
            $callback();
            return;
        }
        self::wait(self::$afterCommit[$connection], $level, $callback, $once);
    }

    /**
     * Runs $callback as the last thing before the transaction() it is called in commits, still inside it, or now when no
     * transaction() is open on $connection. A rollback drops it, as with afterCommit(). If it throws, the others still
     * run, and then the transaction rolls back. When 10,000 wait, they run before the next one is added.
     *
     * For a row whose number tells others how far they have read: on PostgreSQL and MySQL it is numbered at the INSERT
     * but seen at the COMMIT, and the longer that takes, the more rows with higher numbers are seen before it.
     *
     * @param ?string $once see afterCommit()
     * @internal
     */
    public static function beforeCommit(Closure $callback, string $connection = 'default', ?string $once = null): void
    {
        $connection = self::real($connection);
        $level = self::$txDepth[$connection] ?? 0;
        if ($level === 0) {
            $callback();
            return;
        }
        if (count(self::$beforeCommit[$connection][$level] ?? []) >= self::MAX_WAITING) {
            self::runBeforeCommit($connection, $level);
        }
        self::wait(self::$beforeCommit[$connection], $level, $callback, $once);
    }

    /** How many callbacks wait for the end of the transaction() that is open on $connection. @internal */
    public static function waiting(string $connection = 'default'): int
    {
        $connection = self::real($connection);
        $all = [...array_values(self::$beforeCommit[$connection] ?? []), ...array_values(self::$afterCommit[$connection] ?? [])];
        return array_sum(array_map(count(...), $all));
    }

    /** @param ?array<int, array<int|string, Closure>> $waiting by nesting level; a callback with a name has it as its key */
    private static function wait(?array &$waiting, int $level, Closure $callback, ?string $once): void
    {
        if ($once === null) {
            $waiting[$level][] = $callback;
            return;
        }
        for ($outer = 1; $outer <= $level; $outer++) {
            if (isset($waiting[$outer][":{$once}"])) {
                return;
            }
        }
        $waiting[$level][":{$once}"] = $callback;
    }

    /** A savepoint is released: what waited for it now waits for the transaction around it. */
    private static function waitForOuter(?array &$waiting, int $level): void
    {
        foreach ($waiting[$level] ?? [] as $key => $callback) {
            if (is_string($key)) {
                $waiting[$level - 1][$key] ??= $callback;
            } else {
                $waiting[$level - 1][] = $callback;
            }
        }
        unset($waiting[$level]);
    }

    /** Runs what waits at this level, and what that adds to it, in the order it came. */
    private static function runBeforeCommit(string $connection, int $level): void
    {
        while (($callbacks = self::$beforeCommit[$connection][$level] ?? []) !== []) {
            unset(self::$beforeCommit[$connection][$level]);
            self::runAll($callbacks);
        }
    }

    /**
     * Runs all of them, and throws the first exception once the last one is done.
     *
     * @param array<int|string, Closure> $callbacks
     */
    private static function runAll(array $callbacks): void
    {
        $first = null;
        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $e) {
                $first ??= $e;
            }
        }
        if ($first !== null) {
            throw $first;
        }
    }

    /** How many transaction() calls are open on $connection: 0 outside one, 2 inside a nested one. */
    public static function transactionLevel(string $connection = 'default'): int
    {
        return self::$txDepth[self::real($connection)] ?? 0;
    }

    /**
     * Whether a transaction is open on the connection: one begun by Db::transaction(), or on the PDO directly.
     * Before PHP 8.4, pdo_sqlite's inTransaction() misses a `BEGIN IMMEDIATE`, Db::transaction()'s own or the app's,
     * so Lyn's own depth is checked first, and SQLite is asked.
     */
    public static function inTransaction(string $connection = 'default'): bool
    {
        if (self::transactionLevel($connection) > 0) {
            return true;
        }
        if (!self::isConnected($connection)) {
            return false;
        }
        $pdo = self::pdo($connection);
        if ($pdo->inTransaction()) {
            return true;
        }
        if (PHP_VERSION_ID >= 80400 || self::driver($connection) !== 'sqlite') {
            return false;
        }
        try {
            $pdo->exec('BEGIN'); // refused inside a transaction; by itself it takes no lock
        } catch (Throwable) {
            return true;
        }
        $pdo->exec('COMMIT');
        return false;
    }

    /**
     * Runs a callback inside a database transaction, using SAVEPOINTs for nested calls.
     *
     * On SQLite, outer transactions default to `BEGIN IMMEDIATE` so concurrent same-ms writers
     * serialize cleanly via `busy_timeout` instead of hitting read-to-write lock-upgrade deadlocks.
     * Transient deadlock / SQLITE_BUSY errors on outer transactions are retried up to $attempts times
     * with exponential backoff + jitter.
     *
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public static function transaction(
        Closure $callback,
        string $connection = 'default',
        int $attempts = 3,
        bool $immediate = true,
    ): mixed {
        $connection = self::real($connection);
        $pdo = self::pdo($connection);
        $depth = self::$txDepth[$connection] ?? 0;
        $maxAttempts = $depth === 0 ? max(1, $attempts) : 1;
        $driver = self::driver($connection);

        for ($try = 1; $try <= $maxAttempts; $try++) {
            $usedManualBegin = false;
            if ($depth === 0) {
                if ($driver === 'sqlite' && $immediate) {
                    $pdo->exec('BEGIN IMMEDIATE');
                    $usedManualBegin = true;
                } else {
                    $pdo->beginTransaction();
                }
            } else {
                $pdo->exec($driver === 'sqlsrv' ? 'SAVE TRANSACTION lyn_sp_' . $depth : 'SAVEPOINT lyn_sp_' . $depth);
            }
            self::$txDepth[$connection] = $depth + 1;

            try {
                $result = $callback();
                if ($depth === 0) {
                    self::runBeforeCommit($connection, 1);
                }
                self::$txDepth[$connection] = $depth;
                if ($depth === 0) {
                    if ($usedManualBegin) {
                        $pdo->exec('COMMIT');
                    } else {
                        $pdo->commit();
                    }
                } elseif ($driver !== 'sqlsrv') {
                    $pdo->exec('RELEASE SAVEPOINT lyn_sp_' . $depth);
                }
            } catch (Throwable $e) {
                self::$txDepth[$connection] = $depth;
                // What was to run before or after this (nested) transaction commits won't: it didn't
                if ($depth === 0) {
                    unset(self::$beforeCommit[$connection], self::$afterCommit[$connection]);
                } else {
                    unset(self::$beforeCommit[$connection][$depth + 1], self::$afterCommit[$connection][$depth + 1]);
                }
                try {
                    if ($depth > 0) {
                        $pdo->exec($driver === 'sqlsrv' ? 'ROLLBACK TRANSACTION lyn_sp_' . $depth : 'ROLLBACK TO SAVEPOINT lyn_sp_' . $depth);
                    } elseif ($usedManualBegin) {
                        $pdo->exec('ROLLBACK');
                    } elseif ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                } catch (Throwable) {
                    // The database did it: SQLite after certain errors, MySQL with the whole transaction of a deadlock, any
                    // server when the connection is lost. $e says why, and whether to try again
                }

                if ($try < $maxAttempts && self::isRetryableLockError($e)) {
                    usleep((int) (min(250000, (10000 * (2 ** ($try - 1))) + random_int(1000, 10000))));
                    continue;
                }
                throw $e;
            }

            if ($depth > 0) {
                self::waitForOuter(self::$beforeCommit[$connection], $depth + 1);
                self::waitForOuter(self::$afterCommit[$connection], $depth + 1);
                return $result;
            }
            $callbacks = self::$afterCommit[$connection][1] ?? [];
            unset(self::$afterCommit[$connection]);
            self::runAll($callbacks);
            return $result;
        }

        throw new RuntimeException('Transaction failed after retries');
    }

    /**
     * PDO binds an array as the string "Array" with only a warning, so a request field sent as `name[]=` would be
     * stored or matched as "Array". Refuse it where the mistake is made.
     *
     * Booleans become 1 and 0: PDO binds false as '', which MySQL's strict mode refuses for an integer column and
     * PostgreSQL refuses for a boolean one, while both (and SQLite) take 1 and 0 for either.
     *
     * @param array<int|string, mixed> $bindings
     * @return array<int|string, mixed>
     */
    private static function checkBindings(array $bindings): array
    {
        foreach ($bindings as $key => $value) {
            if (is_array($value)) {
                throw new InvalidArgumentException("Cannot bind an array to SQL parameter {$key}: use whereIn() for a list, "
                    . 'a json cast or json_encode() for structured data, or validate the input as a single value');
            }
            if (is_bool($value)) {
                $bindings[$key] = (int) $value;
            }
        }
        return $bindings;
    }

    private static function isRetryableLockError(Throwable $e): bool
    {
        if (!$e instanceof \PDOException) {
            return false;
        }
        $state = (string) $e->getCode();
        $msg = strtolower($e->getMessage());
        return in_array($state, ['40001', '40P01', '1205'], true)
            // MariaDB 11.8+ (innodb_snapshot_isolation): a locking read of a row changed since the transaction's
            // snapshot fails with 1020 and asks for the transaction to be restarted
            || (($e->errorInfo[1] ?? null) === 1020 && str_contains($msg, 'record has changed since last read'))
            || str_contains($msg, 'database is locked')
            || str_contains($msg, 'database table is locked')
            || str_contains($msg, 'deadlock found')
            || str_contains($msg, 'deadlock detected')
            || str_contains($msg, 'deadlock victim')
            || str_contains($msg, 'serialization failure');
    }

    /**
     * Quotes a validated SQL identifier (table or column name, optionally qualified with table.column).
     * Throws InvalidArgumentException on any suspicious characters to prevent SQL injection.
     */
    public static function quoteIdentifier(string $identifier, string $connection = 'default'): string
    {
        $identifier = trim($identifier);
        if ($identifier === '*') {
            return '*';
        }
        if (str_contains($identifier, '.')) {
            $parts = explode('.', $identifier);
            if (count($parts) !== 2) {
                throw new InvalidArgumentException("Invalid SQL identifier: '{$identifier}'");
            }
            return self::quoteSingle($parts[0], $connection)
                . '.'
                . ($parts[1] === '*' ? '*' : self::quoteSingle($parts[1], $connection));
        }
        return self::quoteSingle($identifier, $connection);
    }

    private static function quoteSingle(string $part, string $connection): string
    {
        // \z, not $: $ also matches before a final newline, which would let "name\n" through into the quotes
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $part)) {
            throw new InvalidArgumentException("Invalid SQL identifier: '{$part}'");
        }
        return self::quoteName($part, $connection);
    }

    /**
     * Quotes one existing name exactly as it is, however odd: quoteIdentifier() refuses "order-items", which a table
     * may well be called. Never split at a dot, and quotes in it are doubled, so it can't end early.
     *
     * @internal
     */
    public static function quoteName(string $name, string $connection = 'default'): string
    {
        if ($name === '' || str_contains($name, "\0")) {
            throw new InvalidArgumentException('A table or column name is not empty and has no NUL byte');
        }
        $connection = self::real($connection);
        $driver = self::$drivers[$connection] ?? (self::hasConnection($connection) ? self::driver($connection) : 'sqlite');
        return match ($driver) {
            'mysql' => '`' . str_replace('`', '``', $name) . '`',
            'sqlsrv' => '[' . str_replace(']', ']]', $name) . ']',
            default => '"' . str_replace('"', '""', $name) . '"',
        };
    }

    public static function enableQueryLog(bool $enabled = true): void
    {
        self::$logging = $enabled;
    }

    public static function isQueryLogEnabled(): bool
    {
        return self::$logging;
    }

    /**
     * @return list<array{connection: string, sql: string, bindings: array<int|string, mixed>, durationMs: float, rows: int, time: float}>
     */
    public static function queryLog(): array
    {
        return self::$queryLog;
    }

    public static function flushQueryLog(): void
    {
        self::$queryLog = [];
    }

    public static function disconnect(?string $name = null): void
    {
        if ($name === null) {
            self::$connections = [];
            self::$configs = [];
            self::$drivers = [];
            self::$txDepth = [];
            self::$afterCommit = [];
            self::$beforeCommit = [];
            self::$names = [];
        } else {
            unset(self::$names[$name], self::$connections[$name], self::$configs[$name], self::$drivers[$name], self::$txDepth[$name], self::$afterCommit[$name], self::$beforeCommit[$name]);
        }
    }

    public static function reset(): void
    {
        self::disconnect();
        self::$logging = false;
        self::$queryLog = [];
    }

    /**
     * Adds a statement to the query log, when it is on.
     *
     * @internal
     * @param array<int|string, mixed> $bindings
     */
    public static function record(string $connection, string $sql, array $bindings, int $startNs, int $rows): void
    {
        if (!self::$logging) {
            return;
        }
        $entry = [
            'connection' => $connection,
            'sql' => $sql,
            'bindings' => $bindings,
            'durationMs' => round((hrtime(true) - $startNs) / 1e6, 3),
            'rows' => $rows,
            'time' => microtime(true),
        ];
        self::$queryLog[] = $entry;
        if (count(self::$queryLog) > self::$maxLogEntries) {
            array_shift(self::$queryLog);
        }
    }
}

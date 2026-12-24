<?php

declare(strict_types=1);

namespace Lyn\Db;

use Closure;
use Lyn\Live\Live;
use Lyn\Runtime\PrivateDir;
use Lyn\Runtime\RpcError;
use RuntimeException;
use Throwable;

/**
 * Versioned database migration runner with batch tracking and rollback support.
 *
 * Migration files live in a directory (e.g. `database/migrations/`):
 *  - `.php` files returning `['up' => fn() => ..., 'down' => fn() => ...]` or an object with `up()` / `down()`
 *  - `.sql` files executed directly on migrate (optional `-- down` marker splits up/down SQL)
 *
 * On another connection than the default one, that connection stands in for it while the files run: what a migration does
 * without naming a connection (`Schema::create('orders', ...)`) happens there, never in the default database.
 *
 * On one machine only one process at a time migrates or rolls back a folder: a second one waits, and then does only
 * what is left.
 */
final class Migrator
{
    public const TABLE = '_lyn_migrations';

    /** @see whileHeld() */
    private static bool $held = false;

    /**
     * Runs $work without the migrations that it starts itself: an app's bootstrap file may migrate for the app that is
     * served, but in a command (`lyn migrate:status`, `lyn migrate:rollback`) that would undo or hide what was asked for.
     *
     * @internal
     */
    public static function whileHeld(Closure $work): void
    {
        [$before, self::$held] = [self::$held, true];
        try {
            $work();
        } finally {
            self::$held = $before;
        }
    }

    public function __construct(
        private readonly string $directory,
        private readonly string $connection = 'default',
    ) {
    }

    /** Ensures the migrations tracking table exists (and persistently enables SQLite WAL mode once). */
    public function ensureTable(): void
    {
        Db::enableWal($this->connection);
        Schema::create(self::TABLE, static function (Table $t): void {
            $t->id();
            $t->string('migration')->unique();
            $t->integer('batch');
            $t->timestamp('ran_at')->defaultCurrent();
        }, ifNotExists: true, connection: $this->connection);
    }

    /**
     * Runs all pending migrations in alphabetical order.
     *
     * @return list<string> migration names that ran
     */
    public function migrate(): array
    {
        if (self::$held) {
            return [];
        }
        $this->ensureTable();
        if ($this->pending() === []) {
            return []; // what an app that migrates in its bootstrap gets with every request
        }
        return $this->alone(fn (): array => $this->runPending());
    }

    /** @return list<string> */
    private function pending(): array
    {
        $ran = $this->ranMap();
        return array_values(array_filter($this->files(), static fn (string $name): bool => !isset($ran[$name])));
    }

    /**
     * @param Closure(): list<string> $work
     * @return list<string>
     */
    private function alone(Closure $work): array
    {
        static $mine = [];
        $key = sha1(realpath($this->directory) ?: $this->directory);
        if (isset($mine[$key])) {
            return $work(); // a migration that migrates: this process has the lock
        }
        try {
            $lock = @fopen(PrivateDir::temp('migrations') . '/' . $key . '.lock', 'c');
        } catch (RuntimeException) {
            $lock = false;
        }
        // Where nothing can be written (a container with a read-only disk) it migrates without the lock
        $locked = $lock !== false && flock($lock, LOCK_EX);
        $mine[$key] = true;
        try {
            return $work();
        } finally {
            unset($mine[$key]);
            if ($locked) {
                flock($lock, LOCK_UN);
            }
            if ($lock !== false) {
                fclose($lock);
            }
        }
    }

    /** @return list<string> */
    private function runPending(): array
    {
        $nextBatch = $this->lastBatch() + 1;
        $applied = [];

        foreach ($this->pending() as $name) {
            $path = $this->safePath($name);
            $this->runFile($path, 'up');
            Db::table(self::TABLE, $this->connection)->insert([
                'migration' => $name,
                'batch' => $nextBatch,
            ]);
            $applied[] = $name;
        }

        return $applied;
    }

    /**
     * Rolls back the last $steps batches (default 1) in reverse order.
     *
     * @return list<string> migration names that were rolled back
     */
    public function rollback(int $steps = 1): array
    {
        if (!$this->hasTable()) {
            return []; // nothing was ever run here
        }
        return $this->alone(fn (): array => $this->rollBackBatches(max(1, $steps)));
    }

    /** @return list<string> */
    private function rollBackBatches(int $steps): array
    {
        $lastBatch = $this->lastBatch();
        if ($lastBatch === 0) {
            return [];
        }

        $minBatch = max(1, $lastBatch - $steps + 1);
        $rows = Db::table(self::TABLE, $this->connection)
            ->where('batch', '>=', $minBatch)
            ->orderBy('batch', 'DESC')
            ->orderBy('id', 'DESC')
            ->get();

        $rolledBack = [];
        foreach ($rows as $row) {
            $name = (string) $row['migration'];
            $path = $this->safePath($name);
            if (is_file($path)) {
                $this->runFile($path, 'down');
            }
            Db::table(self::TABLE, $this->connection)->where('id', $row['id'])->delete();
            $rolledBack[] = $name;
        }

        return $rolledBack;
    }

    /**
     * Returns status of all discovered and previously-run migrations. It only reads: a database without the table of
     * migrations has run none, and doesn't get one for being asked.
     *
     * @return list<array{migration: string, status: string, batch: ?int, ran_at: ?string}>
     */
    public function status(): array
    {
        $ran = $this->hasTable() ? $this->ranMap() : [];
        $all = array_unique(array_merge($this->files(), array_keys($ran)));
        sort($all);

        $out = [];
        foreach ($all as $name) {
            $info = $ran[$name] ?? null;
            $out[] = [
                'migration' => $name,
                'status' => $info !== null ? 'ran' : 'pending',
                'batch' => $info !== null ? (int) $info['batch'] : null,
                'ran_at' => $info !== null ? (string) $info['ran_at'] : null,
            ];
        }
        return $out;
    }

    private function hasTable(): bool
    {
        return Schema::hasTable(self::TABLE, $this->connection);
    }

    /** @return list<string> */
    private function files(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }
        $entries = scandir($this->directory) ?: [];
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ((str_ends_with($entry, '.php') || str_ends_with($entry, '.sql'))
                && is_file($this->directory . '/' . $entry)) {
                $files[] = $entry;
            }
        }
        sort($files);
        return $files;
    }

    /** @return array<string, array<string, mixed>> */
    private function ranMap(): array
    {
        $rows = Db::table(self::TABLE, $this->connection)->orderBy('id', 'ASC')->get();
        $map = [];
        foreach ($rows as $r) {
            $map[(string) $r['migration']] = $r;
        }
        return $map;
    }

    private function lastBatch(): int
    {
        $row = Db::selectOne(
            'SELECT MAX(' . Db::quoteIdentifier('batch', $this->connection) . ') AS max_batch FROM ' . Db::quoteIdentifier(self::TABLE, $this->connection),
            [],
            $this->connection,
        );
        return (int) ($row['max_batch'] ?? 0);
    }

    private function safePath(string $name): string
    {
        if (str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) {
            throw new RuntimeException("Invalid migration filename: '{$name}'");
        }
        return rtrim(\Lyn\Runtime\Path::slashes($this->directory), '/\\') . '/' . $name;
    }

    private function runFile(string $path, string $direction): void
    {
        try {
            $this->execute($path, $direction);
        } catch (Throwable $e) {
            $name = basename($path);
            $what = $direction === 'up' ? 'failed' : 'could not be rolled back';
            $message = "Migration {$name} {$what}: {$e->getMessage()}";
            throw match (true) {
                str_contains($e->getMessage(), $name) => $e,
                $e instanceof RpcError => new RpcError($message, $e->status, $e, $e->data, $e->headers), // (its status is for Studio)
                default => new RuntimeException($message, 0, $e),
            };
        }
    }

    private function execute(string $path, string $direction): void
    {
        if (str_ends_with($path, '.sql')) {
            $content = (string) file_get_contents($path);
            $parts = preg_split('/^--\s*down\s*$/im', $content, 2) ?: [$content];
            $sql = $direction === 'up' ? ($parts[0] ?? '') : ($parts[1] ?? '');
            $sql = trim($sql);
            if ($sql !== '') {
                Db::pdo($this->connection)->exec($sql);
            }
            return;
        }

        $run = static function () use ($path, $direction): void {
            $migration = require $path;
            if (is_array($migration)) {
                $fn = $migration[$direction] ?? null;
                if (is_callable($fn)) {
                    $fn();
                }
                return;
            }
            if (is_object($migration) && method_exists($migration, $direction)) {
                $migration->{$direction}();
                return;
            }
            throw new RuntimeException("Migration '{$path}' must return an array ['up' => ..., 'down' => ...] or an object with up()/down() methods");
        };
        // (rows of another database aren't the ones that pages with live() follow)
        $this->connection === 'default' ? $run() : Db::standIn($this->connection, static fn () => Live::withoutTableEvents($run));
    }
}

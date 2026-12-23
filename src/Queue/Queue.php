<?php

declare(strict_types=1);

namespace Lyn\Queue;

use Closure;
use InvalidArgumentException;
use Lyn\Db\Db;
use Lyn\Db\Query;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Live\Live;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Zero-dependency durable database-backed job queue with:
 *  - Atomic race-safe job claiming (BEGIN IMMEDIATE on SQLite / conditional atomic update)
 *  - Priority ordering + delayed scheduling (`dispatchAfter`)
 *  - Unique job deduplication (`uniqueKey`), enforced by a unique index so concurrent dispatches can't both insert
 *  - Crash recovery via worker leases (`leaseSeconds`), renewed with `$job->extendLease()`; a worker that lost its
 *    lease can't delete, retry or dead-letter the job another worker now holds
 *  - Optional job owner (`owner:`) so `job:{id}` live channels and progress reads can be limited to that user
 *  - Exponential backoff retries + dead-letter `_lyn_failed_jobs` table
 *  - Named closure handlers OR invokable / `handle(array $payload)` job classes
 */
final class Queue
{
    public const JOBS_TABLE = '_lyn_jobs';
    public const FAILED_TABLE = '_lyn_failed_jobs';
    public const PROGRESS_TABLE = '_lyn_job_progress';
    /** One row per live `uniqueKey`: its unique index is what makes deduplication safe under concurrency. */
    public const UNIQUE_TABLE = '_lyn_job_unique_keys';
    public const MAX_PAYLOAD_BYTES = 1_048_576; // 1 MiB safety cap

    /** @var array<string, Closure(array<string, mixed>, Job): void> */
    private static array $handlers = [];

    private static string $connection = 'default';

    private static int $backoffBaseSeconds = 5;

    private static int $progressTtlSeconds = 3600;

    /** @var array<string, bool> connection => its tables are there; false: made in a transaction that may roll back */
    private static array $ensured = [];

    /** @var array<string, array<int, bool>> connection => [jobId => tracked] */
    private static array $trackedProgress = [];

    /** Sets the default DB connection name used by Queue (default: 'default'). */
    public static function useConnection(string $connection): void
    {
        self::$connection = $connection;
    }

    /** Sets the base delay (seconds) for exponential backoff retries (default: 5s -> 5s, 10s, 20s...). */
    public static function setBackoffBase(int $seconds): void
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Backoff base seconds must be >= 0');
        }
        self::$backoffBaseSeconds = $seconds;
    }

    /** Sets how long (in seconds) completed/failed job progress rows are retained before pruning (default: 3600s). */
    public static function setProgressTtl(int $seconds): void
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Progress TTL seconds must be >= 0');
        }
        self::$progressTtlSeconds = $seconds;
    }

    /**
     * Registers a named job handler:
     *     Queue::register('send_welcome', fn(array $payload) => ...);
     *
     * @param callable(array<string, mixed>, Job): mixed $handler
     */
    public static function register(string $name, callable $handler): void
    {
        $clean = trim($name);
        if ($clean === '') {
            throw new InvalidArgumentException('Job handler name cannot be empty');
        }
        self::$handlers[$clean] = Closure::fromCallable($handler);
    }

    /** Ensures `_lyn_jobs` and `_lyn_failed_jobs` tables exist on $connection (idempotent). */
    public static function ensureTables(?string $connection = null): void
    {
        $conn = Db::real($connection ?? self::$connection); // (in a migration that runs on another connection: that one)
        if (self::$ensured[$conn] ?? false) {
            return;
        }
        // Looked for, not left to CREATE TABLE IF NOT EXISTS: PostgreSQL and MySQL refuse that to a user who may only
        // read and write rows, also when the table is there
        $missing = array_values(array_diff([self::JOBS_TABLE, self::UNIQUE_TABLE, self::FAILED_TABLE, self::PROGRESS_TABLE], Schema::tables($conn)));
        foreach ([self::JOBS_TABLE, self::PROGRESS_TABLE] as $table) {
            // (a table from before jobs had an owner)
            if (!in_array($table, $missing, true)
                && !in_array('owner', array_map('strtolower', array_column(Schema::columns($table, $conn), 'name')), true)) {
                $missing[] = $table . '.owner';
            }
        }
        if ($missing === []) {
            self::$ensured[$conn] = !isset(self::$ensured[$conn]) || !Db::inTransaction($conn);
            return;
        }
        if (Db::driver($conn) === 'mysql' && Db::inTransaction($conn)) {
            // MySQL commits the open transaction on any CREATE or ALTER TABLE, which would take the caller's rollback away
            throw new RuntimeException('Queue: ' . implode(', ', $missing) . ' must be created first, and creating them '
                . 'inside a transaction would commit the transaction on MySQL. Call Queue::ensureTables() once outside a '
                . 'transaction (at deploy time, in a migration or at boot).');
        }
        Schema::create(self::JOBS_TABLE, static function (Table $t): void {
            $t->id();
            $t->string('queue', 64)->default('default');
            $t->string('name', 191);
            $t->text('payload');
            $t->integer('attempts')->default(0);
            $t->integer('max_attempts')->default(3);
            $t->integer('priority')->default(0);
            $t->integer('available_at');
            $t->integer('reserved_at')->nullable();
            $t->string('reserved_by', 120)->nullable();
            $t->string('unique_key', 191)->nullable();
            $t->text('last_error')->nullable();
            $t->integer('created_at');
            $t->string('owner', 191)->nullable();
            $t->index(['queue', 'available_at', 'reserved_at']);
            $t->index(['queue', 'unique_key']);
        }, ifNotExists: true, connection: $conn);

        // A separate table rather than a unique index on _lyn_jobs: SQL Server lets a unique index hold only one
        // NULL, and most jobs have no key
        Schema::create(self::UNIQUE_TABLE, static function (Table $t): void {
            $t->id();
            $t->string('queue', 64);
            $t->string('unique_key', 191);
            $t->integer('job_id');
            $t->integer('created_at');
            $t->unique(['queue', 'unique_key']);
        }, ifNotExists: true, connection: $conn);

        Schema::create(self::FAILED_TABLE, static function (Table $t): void {
            $t->id();
            $t->string('queue', 64)->default('default');
            $t->string('name', 191);
            $t->text('payload');
            $t->integer('attempts')->default(0);
            $t->string('exception_class', 191);
            $t->text('error_message');
            $t->text('trace')->nullable();
            $t->integer('failed_at');
            $t->index(['queue', 'failed_at']);
        }, ifNotExists: true, connection: $conn);

        Schema::create(self::PROGRESS_TABLE, static function (Table $t): void {
            $t->id();
            $t->integer('job_id')->unique();
            $t->string('queue', 64)->default('default');
            $t->string('name', 191);
            $t->string('status', 32)->default('pending');
            $t->integer('progress')->default(0);
            $t->text('message')->nullable();
            $t->text('result')->nullable();
            $t->text('error')->nullable();
            $t->integer('updated_at');
            $t->integer('expires_at');
            $t->string('owner', 191)->nullable();
            $t->index(['status', 'updated_at']);
            $t->index(['expires_at']);
        }, ifNotExists: true, connection: $conn);

        self::addMissingColumn(self::JOBS_TABLE, 'owner', $conn);
        self::addMissingColumn(self::PROGRESS_TABLE, 'owner', $conn);
        // Made inside a transaction, they can still be rolled back: look again the next time
        self::$ensured[$conn] = !Db::inTransaction($conn);
    }

    /**
     * Persists a durable job onto $queue and returns its job ID.
     * If $uniqueKey is provided and a job with that key is already pending/reserved on $queue,
     * returns the existing job ID without inserting a duplicate.
     *
     * $owner (usually the user's id) is recorded with the job and its progress, so `Queue::jobGuard()` and
     * `Queue::isOwner()` can keep other users from reading it. Owned jobs always get a progress row, so their
     * final status stays readable after they finish.
     *
     * @param array<string, mixed> $payload
     */
    public static function dispatch(
        string $job,
        array $payload = [],
        string $queue = 'default',
        int $delaySeconds = 0,
        int $maxAttempts = 3,
        ?string $uniqueKey = null,
        int $priority = 0,
        ?string $connection = null,
        ?int $now = null,
        int|string|null $owner = null,
    ): int {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);

        $job = trim($job);
        if ($job === '') {
            throw new InvalidArgumentException('Job name cannot be empty');
        }
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('maxAttempts must be at least 1');
        }
        $ts = $now ?? time();
        $availableAt = $ts + max(0, $delaySeconds);
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Job payload exceeds maximum size of ' . self::MAX_PAYLOAD_BYTES . ' bytes');
        }

        $uniqueKey = $uniqueKey !== '' ? $uniqueKey : null;
        $ownerId = $owner !== null && $owner !== '' ? (string) $owner : null;

        return Db::transaction(static function () use ($conn, $queue, $job, $encoded, $maxAttempts, $priority, $availableAt, $uniqueKey, $ts, $ownerId): int {
            if ($uniqueKey !== null) {
                // Cheap check first; claimUniqueKey() below is what settles two dispatches racing each other
                $existing = Db::table(self::JOBS_TABLE, $conn)
                    ->where('queue', $queue)
                    ->where('unique_key', $uniqueKey)
                    ->first();
                if ($existing !== null) {
                    return (int) $existing['id'];
                }
            }

            $id = (int) Db::table(self::JOBS_TABLE, $conn)->insertGetId([
                'queue' => $queue,
                'name' => $job,
                'payload' => $encoded,
                'attempts' => 0,
                'max_attempts' => $maxAttempts,
                'priority' => $priority,
                'available_at' => $availableAt,
                'reserved_at' => null,
                'reserved_by' => null,
                'unique_key' => $uniqueKey,
                'last_error' => null,
                'created_at' => $ts,
                'owner' => $ownerId,
            ]);

            if ($uniqueKey !== null) {
                $holder = self::claimUniqueKey($conn, $queue, $uniqueKey, $id, $ts);
                if ($holder !== $id) {
                    Db::table(self::JOBS_TABLE, $conn)->where('id', $id)->delete();
                    return $holder;
                }
            }

            if ($ownerId !== null) {
                Db::table(self::PROGRESS_TABLE, $conn)->insert([
                    'job_id' => $id,
                    'queue' => $queue,
                    'name' => $job,
                    'status' => 'pending',
                    'progress' => 0,
                    'message' => null,
                    'result' => null,
                    'error' => null,
                    'updated_at' => $ts,
                    // Counted from when the job can first run, so a long delay doesn't prune it before it starts
                    'expires_at' => $availableAt + self::$progressTtlSeconds,
                    'owner' => $ownerId,
                ]);
            }

            return $id;
        }, $conn);
    }

    /**
     * Convenience wrapper to schedule a delayed job.
     *
     * @param array<string, mixed> $payload
     */
    public static function dispatchAfter(
        int $delaySeconds,
        string $job,
        array $payload = [],
        string $queue = 'default',
        int $maxAttempts = 3,
        ?string $uniqueKey = null,
        int $priority = 0,
        ?string $connection = null,
        ?int $now = null,
        int|string|null $owner = null,
    ): int {
        return self::dispatch($job, $payload, $queue, $delaySeconds, $maxAttempts, $uniqueKey, $priority, $connection, $now, $owner);
    }

    /**
     * Atomically claims the next eligible job from $queue (or reclaims an expired worker lease).
     * Safe under concurrent workers: wrapped in a write transaction + conditional update.
     */
    public static function reserve(
        string $queue = 'default',
        ?string $workerId = null,
        int $leaseSeconds = 60,
        ?string $connection = null,
        ?int $now = null,
    ): ?Job {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);

        $ts = $now ?? time();
        $staleBefore = $ts - max(1, $leaseSeconds);
        $worker = $workerId ?? (gethostname() . ':' . getmypid());

        // Free, or held by a worker whose lease ran out
        $claimable = static fn (Query $q): Query => $q->whereNull('reserved_at')->orWhere('reserved_at', '<=', $staleBefore);

        return Db::transaction(static function () use ($conn, $queue, $ts, $worker, $claimable): ?Job {
            // Built with the query builder so identifiers and the row limit come out in the connection's dialect
            // (MySQL backticks, SQL Server's OFFSET ... FETCH)
            $row = Db::table(self::JOBS_TABLE, $conn)
                ->where('queue', $queue)
                ->where('available_at', '<=', $ts)
                ->where($claimable)
                ->orderBy('priority', 'desc')
                ->orderBy('available_at', 'asc')
                ->orderBy('id', 'asc')
                ->first();
            if ($row === null) {
                return null;
            }
            $id = (int) $row['id'];
            $nextAttempts = ((int) $row['attempts']) + 1;

            // Conditional, so a worker that read the same row concurrently claims nothing. attempts goes up on
            // every claim, which makes (id, reserved_by, attempts) identify this one reservation: see ownedBy()
            $affected = Db::table(self::JOBS_TABLE, $conn)
                ->where('id', $id)
                ->where($claimable)
                ->update(['reserved_at' => $ts, 'reserved_by' => $worker, 'attempts' => $nextAttempts]);
            if ($affected !== 1) {
                return null;
            }

            $row['reserved_at'] = $ts;
            $row['reserved_by'] = $worker;
            $row['attempts'] = $nextAttempts;
            return Job::fromRow($row, $conn);
        }, $conn);
    }

    /**
     * Renews a reserved job's lease, so a job that runs longer than `leaseSeconds` isn't handed to a second
     * worker while it is still running. Call it (or `$job->extendLease()`, or report progress, which renews it
     * too) more often than the lease length.
     *
     * Returns false if this worker no longer holds the job: the lease ran out and another worker took it, or
     * the job was cleared. The handler should then stop, since its result won't be recorded.
     */
    public static function extendLease(Job $job, ?int $now = null): bool
    {
        if ($job->reservedBy === null) {
            return false; // not a reserved job (e.g. one from Queue::list()): don't mark it reserved
        }
        $updated = self::ownedBy($job)->update(['reserved_at' => $now ?? time()]);
        if ($updated > 0) {
            return true;
        }
        // MySQL counts only changed rows, so a second renewal in the same second reports 0: look again
        return self::ownedBy($job)->exists();
    }

    /**
     * Claims and executes a single job from $queue.
     * Returns `'processed'`, `'failed'` (retried or dead-lettered), or `'empty'`.
     */
    public static function workNext(
        string $queue = 'default',
        ?string $workerId = null,
        int $leaseSeconds = 60,
        ?string $connection = null,
        ?int $now = null,
    ): string {
        $conn = $connection ?? self::$connection;
        $job = self::reserve($queue, $workerId, $leaseSeconds, $conn, $now);
        if ($job === null) {
            return 'empty';
        }
        return self::executeReserved($job, $conn, $now) ? 'processed' : 'failed';
    }

    /**
     * Runs a worker loop over one or more queues (comma-separated, checked in priority order).
     *
     * @return int number of jobs attempted (processed + failed)
     */
    public static function work(
        string $queues = 'default',
        int $sleepMs = 250,
        int $maxJobs = 0,
        bool $stopWhenEmpty = false,
        int $leaseSeconds = 60,
        ?string $workerId = null,
        ?string $connection = null,
    ): int {
        $queueList = array_values(array_filter(array_map('trim', explode(',', $queues)), static fn (string $q): bool => $q !== ''));
        if ($queueList === []) {
            $queueList = ['default'];
        }
        $processed = 0;

        while (true) {
            $didWork = false;
            foreach ($queueList as $q) {
                $status = self::workNext($q, $workerId, $leaseSeconds, $connection);
                if ($status !== 'empty') {
                    $didWork = true;
                    $processed++;
                    if ($maxJobs > 0 && $processed >= $maxJobs) {
                        return $processed;
                    }
                    break; // re-check higher-priority queues first
                }
            }

            if (!$didWork) {
                if ($stopWhenEmpty) {
                    return $processed;
                }
                usleep(max(10, $sleepMs) * 1000);
            }
        }
    }

    /**
     * Returns aggregate queue counts (pending, delayed, reserved, failed) and per-queue breakdown.
     *
     * @return array{pending: int, delayed: int, reserved: int, failed: int, queues: array<string, int>}
     */
    public static function stats(?string $connection = null, ?int $now = null): array
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $ts = $now ?? time();

        $jobs = static fn (): Query => Db::table(self::JOBS_TABLE, $conn);
        $pending = $jobs()->whereNull('reserved_at')->where('available_at', '<=', $ts)->count();
        $delayed = $jobs()->whereNull('reserved_at')->where('available_at', '>', $ts)->count();
        $reserved = $jobs()->whereNotNull('reserved_at')->count();
        $failed = Db::table(self::FAILED_TABLE, $conn)->count();

        $queues = [];
        $qQueue = Db::quoteIdentifier('queue', $conn);
        $sql = "SELECT {$qQueue}, COUNT(*) AS c FROM " . Db::quoteIdentifier(self::JOBS_TABLE, $conn) . " GROUP BY {$qQueue}";
        foreach (Db::select($sql, [], $conn) as $row) {
            $queues[(string) $row['queue']] = (int) $row['c'];
        }

        return [
            'pending' => $pending,
            'delayed' => $delayed,
            'reserved' => $reserved,
            'failed' => $failed,
            'queues' => $queues,
        ];
    }

    /**
     * Lists active/pending jobs.
     *
     * @return list<Job>
     */
    public static function list(?string $queue = null, int $limit = 50, ?string $connection = null): array
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $q = Db::table(self::JOBS_TABLE, $conn);
        if ($queue !== null && $queue !== '') {
            $q = $q->where('queue', $queue);
        }
        $rows = $q->orderBy('priority', 'desc')->orderBy('available_at', 'asc')->orderBy('id', 'asc')->limit($limit)->get();
        return array_map(static fn (array $r): Job => Job::fromRow($r, $conn), $rows);
    }

    /**
     * Lists dead-lettered failed jobs (most recent first).
     *
     * @return list<array<string, mixed>>
     */
    public static function failed(int $limit = 50, ?string $connection = null): array
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        return Db::table(self::FAILED_TABLE, $conn)->orderBy('id', 'desc')->limit($limit)->get();
    }

    /**
     * Re-queues a single failed job from `_lyn_failed_jobs` back into `_lyn_jobs` and returns the new job ID.
     */
    public static function retry(int $failedId, ?string $connection = null, ?int $now = null): int
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);

        return self::requeue($failedId, $conn, $now) ?? throw new RuntimeException("Failed job #{$failedId} not found");
    }

    /** The new job's id, or null when the failed job is gone: deleting it comes first, so of two retries one finds it. */
    private static function requeue(int $failedId, ?string $conn, ?int $now): ?int
    {
        return Db::transaction(static function () use ($conn, $failedId, $now): ?int {
            $row = Db::table(self::FAILED_TABLE, $conn)->where('id', $failedId)->first();
            if ($row === null || Db::table(self::FAILED_TABLE, $conn)->where('id', $failedId)->delete() < 1) {
                return null;
            }
            $payload = json_decode((string) ($row['payload'] ?? '{}'), true);
            return self::dispatch(
                (string) $row['name'],
                is_array($payload) ? $payload : [],
                (string) ($row['queue'] ?? 'default'),
                delaySeconds: 0,
                maxAttempts: max(1, (int) ($row['attempts'] ?? 3)),
                connection: $conn,
                now: $now,
            );
        }, $conn);
    }

    /** Re-queues all failed jobs and returns the number of jobs re-queued. */
    public static function retryAll(?string $connection = null, ?int $now = null): int
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $rows = Db::table(self::FAILED_TABLE, $conn)->orderBy('id', 'asc')->get();
        $count = 0;
        foreach ($rows as $row) {
            $count += self::requeue((int) $row['id'], $conn, $now) !== null ? 1 : 0;
        }
        return $count;
    }

    /** Deletes a single failed job record. */
    public static function forget(int $failedId, ?string $connection = null): bool
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        return Db::table(self::FAILED_TABLE, $conn)->where('id', $failedId)->delete() > 0;
    }

    /** Deletes all failed job records and returns the count removed. */
    public static function flushFailed(?string $connection = null): int
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        return Db::table(self::FAILED_TABLE, $conn)->delete();
    }

    /** Clears pending/reserved jobs (for a single queue or all queues). */
    public static function clear(?string $queue = null, ?string $connection = null): int
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        return Db::transaction(static function () use ($conn, $queue): int {
            $jobs = Db::table(self::JOBS_TABLE, $conn);
            $keys = Db::table(self::UNIQUE_TABLE, $conn);
            if ($queue !== null && $queue !== '') {
                $jobs = $jobs->where('queue', $queue);
                $keys = $keys->where('queue', $queue);
            }
            $keys->delete();
            return $jobs->delete();
        }, $conn);
    }

    /**
     * Records or updates progress (0–100) for a running job in `_lyn_job_progress`.
     * Usually called via `$job->progress($percent, $message, $result)` inside a job handler.
     */
    public static function reportProgress(
        int $jobId,
        int $percent,
        ?string $message = null,
        mixed $result = null,
        string $queue = 'default',
        string $name = '',
        ?string $connection = null,
        ?int $now = null,
    ): void {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $ts = $now ?? time();
        $pct = max(0, min(100, $percent));
        $encodedResult = $result !== null
            ? json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            : null;
        $expiresAt = $ts + self::$progressTtlSeconds;

        $existing = Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $jobId)->first();
        if ($existing !== null) {
            $update = [
                'status' => 'running',
                'progress' => $pct,
                'message' => $message,
                'error' => null,
                'updated_at' => $ts,
                'expires_at' => $expiresAt,
            ];
            if ($encodedResult !== null) {
                $update['result'] = $encodedResult;
            }
            Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $jobId)->update($update);
        } else {
            Db::table(self::PROGRESS_TABLE, $conn)->insert([
                'job_id' => $jobId,
                'queue' => $queue,
                'name' => $name,
                'status' => 'running',
                'progress' => $pct,
                'message' => $message,
                'result' => $encodedResult,
                'error' => null,
                'updated_at' => $ts,
                'expires_at' => $expiresAt,
            ]);
        }

        self::$trackedProgress[$conn][$jobId] = true;
        self::publishProgressLive($jobId, $conn, $ts);
    }

    /**
     * Returns live progress & status for a job ID, or `null` if unknown/expired.
     * Works even before the worker starts (falls back to `_lyn_jobs` for `'pending'` / `'running'`).
     *
     * Pages show this, so outside debug mode `error` is "The job failed" unless the job threw an RpcError, whose
     * message is written for visitors. The exception itself is in Queue::failed() and Queue::recentProgress().
     *
     * @return array{jobId: int, queue: string, name: string, status: string, progress: int, message: ?string, result: mixed, error: ?string, updatedAt: int}|null
     */
    public static function progress(int $jobId, ?string $connection = null): ?array
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);

        $row = Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $jobId)->first();
        if ($row !== null) {
            return ['error' => self::publicError($row['error'] ?? null)] + self::formatProgressRow($row);
        }

        $job = Db::table(self::JOBS_TABLE, $conn)->where('id', $jobId)->first();
        if ($job !== null) {
            return [
                'jobId' => (int) $job['id'],
                'queue' => (string) $job['queue'],
                'name' => (string) $job['name'],
                'status' => $job['reserved_at'] !== null ? 'running' : 'pending',
                'progress' => 0,
                'message' => null,
                'result' => null,
                'error' => self::publicError($job['last_error'] ?? null),
                'updatedAt' => (int) ($job['reserved_at'] ?? $job['created_at']),
            ];
        }

        return null;
    }

    /**
     * Lists recently updated job progress records (most recent first) for monitoring dashboards.
     *
     * @return list<array{jobId: int, queue: string, name: string, status: string, progress: int, message: ?string, result: mixed, error: ?string, updatedAt: int}>
     */
    public static function recentProgress(int $limit = 25, ?string $connection = null): array
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $rows = Db::table(self::PROGRESS_TABLE, $conn)
            ->orderBy('updated_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get();
        return array_map(static fn (array $r): array => self::formatProgressRow($r), $rows);
    }

    /** Deletes expired progress rows (`expires_at <= $now`) and returns the number removed. */
    public static function pruneProgress(?string $connection = null, ?int $now = null): int
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $ts = $now ?? time();
        return Db::table(self::PROGRESS_TABLE, $conn)->where('expires_at', '<=', $ts)->delete();
    }

    /** The owner recorded when the job was dispatched (as a string), or null if it has none or is unknown. */
    public static function ownerOf(int $jobId, ?string $connection = null): ?string
    {
        $conn = $connection ?? self::$connection;
        self::ensureTables($conn);
        $owner = Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $jobId)->value('owner')
            ?? Db::table(self::JOBS_TABLE, $conn)->where('id', $jobId)->value('owner');
        return $owner !== null ? (string) $owner : null;
    }

    /** True if $userId is the owner recorded for the job. Jobs dispatched without an owner belong to nobody. */
    public static function isOwner(int $jobId, int|string|null $userId, ?string $connection = null): bool
    {
        if ($userId === null || $userId === '') {
            return false;
        }
        $owner = self::ownerOf($jobId, $connection);
        return $owner !== null && hash_equals($owner, (string) $userId);
    }

    /**
     * A ready-made guard for job progress channels that lets only the job's owner subscribe:
     *
     *     Live::channel('job:{id}', Queue::jobGuard());
     *
     * Dispatch with `owner: Auth::id()` for it to match. $userKey is the field of the signed-in user array
     * holding the id compared with the owner.
     *
     * @return Closure(?array<string, mixed>, string): bool
     */
    public static function jobGuard(string $userKey = 'id', ?string $connection = null): Closure
    {
        return static function (?array $user, string $id = '') use ($userKey, $connection): bool {
            if ($user === null || preg_match('/^[1-9][0-9]{0,17}$/', $id) !== 1) {
                return false;
            }
            $userId = $user[$userKey] ?? null;
            return (is_int($userId) || is_string($userId)) && self::isOwner((int) $id, $userId, $connection);
        };
    }

    /** A stored "Class: message", or what visitors may see of it. */
    private static function publicError(mixed $error): ?string
    {
        if (!is_string($error) || \Lyn\Runtime\ServerRegistry::isDebug()) {
            return $error === null ? null : \Lyn\Dev\Mask::secrets((string) $error);
        }
        $class = explode(': ', $error, 2)[0];
        return is_a($class, \Lyn\Runtime\RpcError::class, true) ? $error : 'The job failed';
    }

    /** Resets in-memory handler registry & ensured-table cache (for tests). */
    public static function reset(): void
    {
        self::$handlers = [];
        self::$connection = 'default';
        self::$backoffBaseSeconds = 5;
        self::$progressTtlSeconds = 3600;
        self::$ensured = [];
        self::$trackedProgress = [];
    }

    /** Adds a nullable string column to a table that predates it (tables are only ever created, never migrated). */
    private static function addMissingColumn(string $table, string $column, string $conn): void
    {
        $has = static function () use ($table, $column, $conn): bool {
            foreach (Schema::columns($table, $conn) as $c) {
                if (strcasecmp($c['name'], $column) === 0) {
                    return true;
                }
            }
            return false;
        };
        if ($has()) {
            return;
        }
        $driver = Db::driver($conn);
        $definition = (new Table($table, $conn))->string($column, 191)->nullable()->toSql($driver, $conn);
        try {
            Db::statement(
                'ALTER TABLE ' . Db::quoteIdentifier($table, $conn) . ($driver === 'sqlsrv' ? ' ADD ' : ' ADD COLUMN ') . $definition,
                [],
                $conn,
            );
        } catch (Throwable $e) {
            if (!$has()) { // another process adding it at the same time is fine
                throw $e;
            }
        }
    }

    /**
     * Records $uniqueKey for job $id and returns $id, or returns the job that already holds the key.
     * The unique index on (queue, unique_key) is what decides between two dispatches racing each other.
     */
    private static function claimUniqueKey(string $conn, string $queue, string $uniqueKey, int $id, int $ts): int
    {
        $keys = static fn (): Query => Db::table(self::UNIQUE_TABLE, $conn)->where('queue', $queue)->where('unique_key', $uniqueKey);
        for ($try = 1; ; $try++) {
            try {
                // In a savepoint: on PostgreSQL a failed insert would otherwise abort the whole dispatch
                Db::transaction(static fn (): int => Db::table(self::UNIQUE_TABLE, $conn)->insert([
                    'queue' => $queue,
                    'unique_key' => $uniqueKey,
                    'job_id' => $id,
                    'created_at' => $ts,
                ]), $conn);
                return $id;
            } catch (PDOException $e) {
                if ($try > 1 || !in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                    throw $e;
                }
            }
            // Locking reads: under MySQL's repeatable read a plain SELECT wouldn't see the other dispatch's
            // rows, committed after this transaction began
            $holder = $keys()->lockForUpdate()->value('job_id');
            if ($holder !== null
                && Db::table(self::JOBS_TABLE, $conn)->where('id', (int) $holder)->lockForUpdate()->value('id') !== null) {
                return (int) $holder;
            }
            // The key outlived its job (deleted outside Queue): free it and try once more
            $keys()->delete();
        }
    }

    /** Frees the job's unique key once it has left `_lyn_jobs`, so the same key can be dispatched again. */
    private static function releaseUniqueKey(Job $job, string $conn): void
    {
        if ($job->uniqueKey === null) {
            return;
        }
        Db::table(self::UNIQUE_TABLE, $conn)
            ->where('queue', $job->queue)
            ->where('unique_key', $job->uniqueKey)
            ->where('job_id', $job->id)
            ->delete();
    }

    /**
     * The job's row, only while this reservation still holds it. attempts goes up on every claim, so a
     * worker whose lease ran out (and whose job another worker claimed) matches nothing, even if both
     * workers use the same worker id.
     */
    private static function ownedBy(Job $job): Query
    {
        $q = Db::table(self::JOBS_TABLE, $job->connection)
            ->where('id', $job->id)
            ->where('attempts', $job->attempts);
        return $job->reservedBy !== null ? $q->where('reserved_by', $job->reservedBy) : $q->whereNull('reserved_by');
    }

    private static function reportLostLease(Job $job, string $outcome): void
    {
        \Lyn\Runtime\ErrorLog::write("[lyn] Queue: job #{$job->id} ({$job->name}) {$outcome} after its lease ran out and another worker "
            . 'took it over, so this result was not recorded. Renew the lease with $job->extendLease() (or report '
            . 'progress) during long jobs, or reserve with a longer leaseSeconds.');
    }

    /**
     * @param array<string, mixed> $row
     * @return array{jobId: int, queue: string, name: string, status: string, progress: int, message: ?string, result: mixed, error: ?string, updatedAt: int}
     */
    private static function formatProgressRow(array $row): array
    {
        $result = null;
        if (isset($row['result']) && $row['result'] !== null && $row['result'] !== '') {
            $result = json_decode((string) $row['result'], true);
        }
        return [
            'jobId' => (int) $row['job_id'],
            'queue' => (string) $row['queue'],
            'name' => (string) $row['name'],
            'status' => (string) $row['status'],
            'progress' => (int) $row['progress'],
            'message' => isset($row['message']) && $row['message'] !== null ? (string) $row['message'] : null,
            'result' => $result,
            'error' => isset($row['error']) && $row['error'] !== null ? (string) $row['error'] : null,
            'updatedAt' => (int) $row['updated_at'],
        ];
    }

    private static function executeReserved(Job $job, string $conn, ?int $now): bool
    {
        unset(self::$trackedProgress[$conn][$job->id]);
        if ($job->owner !== null) {
            self::$trackedProgress[$conn][$job->id] = true; // owned jobs got a progress row at dispatch
        }
        try {
            try {
                $handler = self::resolveHandler($job->name);
                $handler($job->payload, $job);
            } catch (Throwable $e) {
                // Only the handler's own errors count as a failed attempt; bookkeeping errors below propagate
                self::recordFailure($job, $conn, $now ?? time(), $e);
                return false;
            }
            self::recordSuccess($job, $conn, $now ?? time());
            return true;
        } finally {
            unset(self::$trackedProgress[$conn][$job->id]);
            // Live notifications held back for transactions the job ran
            Live::flushDeferred();
        }
    }

    private static function recordSuccess(Job $job, string $conn, int $ts): void
    {
        $delete = static function () use ($job, $conn): bool {
            if (self::ownedBy($job)->delete() === 0) {
                return false;
            }
            self::releaseUniqueKey($job, $conn);
            return true;
        };
        $owned = $job->uniqueKey !== null ? Db::transaction($delete, $conn) : $delete();
        if (!$owned) {
            self::reportLostLease($job, 'finished');
            return;
        }
        if (!empty(self::$trackedProgress[$conn][$job->id])) {
            Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $job->id)->update([
                'status' => 'completed',
                'progress' => 100,
                'error' => null,
                'updated_at' => $ts,
                'expires_at' => $ts + self::$progressTtlSeconds,
            ]);
            self::publishProgressLive($job->id, $conn, $ts);
        }
    }

    private static function recordFailure(Job $job, string $conn, int $ts, Throwable $e): void
    {
        $errText = get_class($e) . ': ' . $e->getMessage();
        $tracked = !empty(self::$trackedProgress[$conn][$job->id]);

        if ($job->attempts < $job->maxAttempts) {
            $delay = self::$backoffBaseSeconds > 0
                ? min(3600, self::$backoffBaseSeconds * (1 << max(0, $job->attempts - 1)))
                : 0;
            $released = self::ownedBy($job)->update([
                'reserved_at' => null,
                'reserved_by' => null,
                'available_at' => $ts + $delay,
                'last_error' => $errText,
            ]);
            if ($released === 0) {
                self::reportLostLease($job, 'failed');
                return;
            }
            if ($tracked) {
                Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $job->id)->update([
                    'status' => 'pending',
                    'error' => $errText,
                    'updated_at' => $ts,
                    'expires_at' => $ts + self::$progressTtlSeconds,
                ]);
                self::publishProgressLive($job->id, $conn, $ts);
            }
            return;
        }

        $owned = Db::transaction(static function () use ($conn, $job, $e, $ts, $errText, $tracked): bool {
            if (self::ownedBy($job)->delete() === 0) {
                return false;
            }
            self::releaseUniqueKey($job, $conn);
            Db::table(self::FAILED_TABLE, $conn)->insert([
                'queue' => $job->queue,
                'name' => $job->name,
                'payload' => json_encode($job->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'attempts' => $job->attempts,
                'exception_class' => get_class($e),
                'error_message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'failed_at' => $ts,
            ]);
            if ($tracked) {
                Db::table(self::PROGRESS_TABLE, $conn)->where('job_id', $job->id)->update([
                    'status' => 'failed',
                    'error' => $errText,
                    'updated_at' => $ts,
                    'expires_at' => $ts + self::$progressTtlSeconds,
                ]);
            }
            return true;
        }, $conn);
        if (!$owned) {
            self::reportLostLease($job, 'failed');
            return;
        }
        self::publishProgressLive($job->id, $conn, $ts);
    }

    private static function publishProgressLive(int $jobId, string $conn, int $ts): void
    {
        $channel = 'job:' . $jobId;
        if (!Live::hasChannels() || !Live::hasChannelMatching($channel)) {
            return;
        }
        $report = static function (Throwable $e) use ($jobId): void {
            // The progress is already stored, and pages can still poll it: a Redis or Mercure outage
            // mustn't fail (and so retry) the job
            \Lyn\Runtime\ErrorLog::write("[lyn] Queue: publishing progress for job #{$jobId} failed: " . get_class($e) . ': ' . $e->getMessage());
        };
        try {
            $snap = self::progress($jobId, $conn);
        } catch (Throwable $e) {
            $report($e);
            return;
        }
        if ($snap !== null) {
            // Where pages ask for it, which may be another connection than the queue's, and once it can be read there
            Db::afterCommit(static function () use ($channel, $snap, $ts, $report): void {
                try {
                    Live::publish($channel, $snap, 'progress', now: $ts);
                } catch (Throwable $e) {
                    $report($e);
                }
            }, $conn);
        }
    }

    /** @return Closure(array<string, mixed>, Job): mixed */
    private static function resolveHandler(string $name): Closure
    {
        if (isset(self::$handlers[$name])) {
            return self::$handlers[$name];
        }
        if (class_exists($name)) {
            $ref = new \ReflectionClass($name);
            $hasHandle = $ref->hasMethod('handle') && $ref->getMethod('handle')->isPublic();
            $hasInvoke = $ref->hasMethod('__invoke') && $ref->getMethod('__invoke')->isPublic();
            if (!$ref->isInstantiable() || (!$hasHandle && !$hasInvoke)) {
                throw new RuntimeException("Job class '{$name}' must be instantiable and implement public handle(array \$payload) or __invoke(array \$payload)");
            }
            $ctor = $ref->getConstructor();
            if ($ctor !== null && (!$ctor->isPublic() || $ctor->getNumberOfRequiredParameters() > 0)) {
                throw new RuntimeException("Job class '{$name}' must have a public zero-required-argument constructor");
            }
            $instance = $ref->newInstance();
            if ($hasHandle) {
                return static fn (array $payload, Job $job): mixed => $instance->handle($payload, $job);
            }
            return static fn (array $payload, Job $job): mixed => $instance($payload, $job);
        }
        throw new RuntimeException("No job handler registered for '{$name}'");
    }
}

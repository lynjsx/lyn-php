<?php

declare(strict_types=1);

namespace Lyn\Schedule;

use DateTimeInterface;
use Lyn\Cache\Cache;
use Lyn\Dev\ActivityStore;
use Lyn\Queue\Queue;
use RuntimeException;
use Throwable;

/**
 * Zero-dependency task scheduler registry & runner (`lyn schedule:run`, `lyn schedule:work`, `lyn schedule:list`).
 *
 * Register tasks in `app/boot.php`:
 *
 *     Schedule::call(fn () => Live::prune(3600), 'prune-live')->hourly()->withoutOverlapping();
 *     Schedule::job('export_payroll_csv', ['week' => 'current'], 'default', 'weekly-payroll')
 *         ->weeklyOn(1, '06:00');
 */
final class Schedule
{
    /** @var list<Task> */
    private static array $tasks = [];

    private static ?string $lockDir = null;

    public static function call(callable $callback, ?string $name = null): Task
    {
        $task = new Task($callback, $name ?? ('task-' . (count(self::$tasks) + 1)));
        self::$tasks[] = $task;
        return $task;
    }

    /**
     * Schedules a durable `Lyn\Queue\Queue` job dispatch.
     *
     * @param array<string, mixed> $payload
     */
    public static function job(string $handler, array $payload = [], string $queue = 'default', ?string $name = null): Task
    {
        $task = new Task(
            static fn (): int => Queue::dispatch($handler, $payload, $queue),
            $name ?? "job:{$handler}",
        );
        $task->description("Dispatch queue job '{$handler}' on '{$queue}'");
        self::$tasks[] = $task;
        return $task;
    }

    public static function setLockDir(?string $dir): void
    {
        self::$lockDir = $dir;
    }

    /** @return list<Task> */
    public static function all(): array
    {
        return self::$tasks;
    }

    /** @return list<Task> without those of which it can't be told (Task::problem()) */
    public static function due(?DateTimeInterface $at = null): array
    {
        return array_values(array_filter(self::$tasks, static fn (Task $t): bool => $t->problem() === null && $t->isDue($at)));
    }

    /**
     * Executes every task due at `$at`, honoring `withoutOverlapping()` locks. A task of which that can't be told (its
     * condition asks a cache that is down) is `failed`, and the others run.
     *
     * The locks are `flock()` locks on files in `$lockDir` (default: a folder of this user's in the system temp dir), held while the task
     * runs and released by the OS if the process dies, so a crash never leaves a stale lock behind. They only
     * stop overlaps between schedulers on the same host sharing that directory: with several hosts, run the
     * scheduler on one of them, or point `$lockDir` at a shared filesystem whose `flock()` works across hosts.
     *
     * @return list<array{name: string, expression: string, status: 'ran'|'skipped_lock'|'skipped_server'|'failed', durationMs: float, error: ?string}>
     */
    public static function runDue(?DateTimeInterface $at = null, ?string $lockDir = null): array
    {
        $results = $due = [];
        foreach (self::$tasks as $i => $task) { // (all are asked first: a long one must not make the next miss its minute)
            try {
                if ($task->isDue($at)) {
                    $due[$i] = $task;
                }
            } catch (Throwable $e) {
                $results[$i] = self::result($task, 'failed', 0.0, $e->getMessage());
            }
        }
        foreach ($due as $i => $task) {
            $results[$i] = self::runTask($task, $lockDir, static fn (): bool => !$task->oneServer || self::claimMinute($task, $at));
        }
        ksort($results);
        return array_values($results);
    }

    /** @return array{name: string, expression: string, status: 'ran'|'skipped_lock'|'skipped_server'|'failed', durationMs: float, error: ?string} */
    private static function result(Task $task, string $status, float $ms = 0.0, ?string $error = null): array
    {
        return ['name' => $task->name, 'expression' => $task->expression, 'status' => $status, 'durationMs' => round($ms, 2), 'error' => $error];
    }

    /**
     * Runs one task now, whether or not it is due and without asking its conditions or claiming the minute; the lock of
     * `withoutOverlapping()` is taken as always. For Lyn Studio's Run now.
     *
     * @return array{name: string, expression: string, status: 'ran'|'skipped_lock'|'skipped_server'|'failed', durationMs: float, error: ?string}
     * @param (\Closure(): void)|null $release gives back what the caller holds for the run, before it shows as ended
     * @internal
     */
    public static function runNow(Task $task, ?\Closure $release = null): array
    {
        return self::runTask($task, null, static fn (): bool => true, $release);
    }

    /**
     * @param \Closure(): bool $claim asked when the lock is taken: false leaves the run to another server
     * @return array{name: string, expression: string, status: 'ran'|'skipped_lock'|'skipped_server'|'failed', durationMs: float, error: ?string}
     */
    private static function runTask(Task $task, ?string $lockDir, \Closure $claim, ?\Closure $release = null): array
    {
        $result = static fn (string $status, float $ms = 0.0, ?string $error = null): array => self::result($task, $status, $ms, $error);
        $lock = null;
        if ($task->preventOverlap) {
            try {
                $lock = self::acquireLock($lockDir ?? self::$lockDir ?? \Lyn\Runtime\PrivateDir::temp('schedule-locks'), $task->name);
            } catch (RuntimeException $e) {
                return $result('failed', 0.0, $e->getMessage());
            }
            if ($lock === null) {
                return $result('skipped_lock');
            }
        }

        // In development, what Lyn Studio's Schedules page says about the last run
        $kept = ActivityStore::keeping();
        $keys = $kept === null ? [] : ActivityStore::taskKeys(self::$tasks);
        $run = null;
        $start = hrtime(true);
        $ms = static fn (): float => (hrtime(true) - $start) / 1_000_000;
        // Before the run shows as ended: who sees that and starts it again must not hear that it is still running
        $free = static function () use (&$lock, &$release): void {
            if ($lock !== null) {
                // Keep the file: if it were deleted, a process that already opened it could lock the deleted
                // file while another creates and locks a new one, and both would run
                flock($lock, LOCK_UN);
                fclose($lock);
                $lock = null;
            }
            [$give, $release] = [$release, null]; // once
            $give !== null && $give();
        };
        try {
            if (!$claim()) {
                return $result('skipped_server');
            }
            $index = array_search($task, self::$tasks, true);
            $run = $index === false ? null : $kept?->runStarted($keys[$index]);
            $task->execute();
            $took = $ms();
            $free();
            $kept?->runEnded($run, 'ran', $took, null, $keys);
            return $result('ran', $took);
        } catch (Throwable $e) {
            $took = $ms();
            $free();
            $kept?->runEnded($run, 'failed', $took, $e->getMessage(), $keys);
            return $result('failed', $took, $e->getMessage());
        } finally {
            $free();
        }
    }

    /** Whether this server is the first to run $task in the minute of $at. A cache that can't be reached throws. */
    private static function claimMinute(Task $task, ?DateTimeInterface $at): bool
    {
        $minute = intdiv(($at ?? new \DateTimeImmutable())->getTimestamp(), 60);
        return Cache::increment('lyn:schedule:' . sha1($task->name . "\n" . $task->expression) . ":{$minute}", 1, 3600) === 1;
    }

    public static function reset(): void
    {
        self::$tasks = [];
        self::$lockDir = null;
    }

    /**
     * Takes the task's lock without waiting, or returns null if another process holds it.
     *
     * @return resource|null
     */
    private static function acquireLock(string $dir, string $name)
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $file = rtrim($dir, '/\\') . '/' . sha1($name) . '.lock';
        $fp = @fopen($file, 'c+be'); // (e: a program that the task starts doesn't get the lock, and can't keep it when the task crashes)
        if ($fp === false) {
            // Reported as a failure: skipping it as "already running" would hide it on every run
            throw new RuntimeException("Cannot open schedule lock file {$file}");
        }
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            return null;
        }
        // For people looking at the lock directory: who holds it and since when
        ftruncate($fp, 0);
        fwrite($fp, getmypid() . ' ' . gmdate('c') . ' ' . $name);
        fflush($fp);
        return $fp;
    }
}

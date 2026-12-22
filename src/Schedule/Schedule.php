<?php

declare(strict_types=1);

namespace Lyn\Schedule;

use DateTimeInterface;
use Lyn\Cache\Cache;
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

    /** @return list<Task> */
    public static function due(?DateTimeInterface $at = null): array
    {
        return array_values(array_filter(self::$tasks, static fn (Task $t): bool => $t->isDue($at)));
    }

    /**
     * Executes every task due at `$at`, honoring `withoutOverlapping()` locks.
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
        $results = [];
        $dir = $lockDir ?? self::$lockDir;

        foreach (self::due($at) as $task) {
            $lock = null;
            if ($task->preventOverlap) {
                try {
                    $dir ??= \Lyn\Runtime\PrivateDir::temp('schedule-locks');
                    $lock = self::acquireLock($dir, $task->name);
                } catch (RuntimeException $e) {
                    $results[] = [
                        'name' => $task->name,
                        'expression' => $task->expression,
                        'status' => 'failed',
                        'durationMs' => 0.0,
                        'error' => $e->getMessage(),
                    ];
                    continue;
                }
                if ($lock === null) {
                    $results[] = [
                        'name' => $task->name,
                        'expression' => $task->expression,
                        'status' => 'skipped_lock',
                        'durationMs' => 0.0,
                        'error' => null,
                    ];
                    continue;
                }
            }

            $start = hrtime(true);
            try {
                if ($task->oneServer && !self::claimMinute($task, $at)) {
                    $results[] = [
                        'name' => $task->name,
                        'expression' => $task->expression,
                        'status' => 'skipped_server',
                        'durationMs' => 0.0,
                        'error' => null,
                    ];
                    continue;
                }
                $task->execute();
                $results[] = [
                    'name' => $task->name,
                    'expression' => $task->expression,
                    'status' => 'ran',
                    'durationMs' => round((hrtime(true) - $start) / 1_000_000, 2),
                    'error' => null,
                ];
            } catch (Throwable $e) {
                $results[] = [
                    'name' => $task->name,
                    'expression' => $task->expression,
                    'status' => 'failed',
                    'durationMs' => round((hrtime(true) - $start) / 1_000_000, 2),
                    'error' => $e->getMessage(),
                ];
            } finally {
                if ($lock !== null) {
                    // Keep the file: if it were deleted, a process that already opened it could lock the deleted
                    // file while another creates and locks a new one, and both would run
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }

        return $results;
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
        $fp = @fopen($file, 'c+b');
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

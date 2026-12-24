<?php

declare(strict_types=1);

namespace Lyn\Tests;

use DateTimeImmutable;
use Lyn\Cache\Cache;
use Lyn\Cli\Application;
use Lyn\Db\Db;
use Lyn\Dev\ActivityStore;
use Lyn\Dev\TaskRuns;
use Lyn\Queue\Queue;
use Lyn\Schedule\CronExpression;
use Lyn\Schedule\Schedule;
use Lyn\Schedule\Task;
use RuntimeException;

final class ScheduleTest
{
    public function run(): void
    {
        try {
            $this->testCronExpression();
            $this->testTasksOverlapAndQueueDispatch();
            $this->testOneTaskDoesNotStopTheOthers();
            $this->testUnreadableTimes();
            $this->testLocksAreFreeWhenTheRunHasEnded();
            $this->testCliScheduleCommands();
        } finally {
            Schedule::reset();
            Queue::reset();
            Db::reset();
        }
    }

    /** A schedule that can't be read stops neither the app nor the other tasks, and says what is wrong. */
    private function testUnreadableTimes(): void
    {
        Schedule::reset();
        $ran = [];
        $task = static function (string $name) use (&$ran): Task {
            return Schedule::call(static function () use (&$ran, $name): void {
                $ran[] = $name;
            }, $name);
        };
        $bad = [
            'five fields' => $task('few')->cron('every day'),
            'minute' => $task('minute')->cron('61 * * * *')->weekdays(),
            "'25:00' isn't a time" => $task('hour')->dailyAt('25:00'),
            "'noon' isn't a time" => $task('word')->weeklyOn(1, 'noon'),
            "'08:60' isn't a time" => $task('month')->monthlyOn(2, '08:60'),
            'hourlyAt' => $task('hourly')->hourlyAt(75),
            'Mars/Base' => $task('zone')->everyMinute()->timezone('Mars/Base'),
        ];
        $good = $task('good')->everyMinute();
        $mended = $task('mended')->cron('oops')->cron('* * * * *')->timezone('Mars/Base')->timezone('UTC');
        foreach ($bad as $why => $broken) {
            $why = match ($why) {
                'five fields' => 'expected 5 fields',
                'hourlyAt' => 'minute',
                default => $why,
            };
            Assert::contains($why, (string) $broken->problem());
            Assert::throws(static fn () => $broken->isDue(), $why);
            Assert::throws(static fn () => $broken->nextRunDate(), $why);
        }
        Assert::same([null, null], [$good->problem(), $mended->problem()]);
        Assert::same(['good', 'mended'], array_map(static fn (Task $t): string => $t->name, Schedule::due()));
        $results = Schedule::runDue();
        Assert::same([...array_fill(0, 7, 'failed'), 'ran', 'ran'], array_column($results, 'status'));
        Assert::same(['good', 'mended'], $ran);
        Assert::contains('expected 5 fields', (string) $results[0]['error']);
        Assert::same('every day', $results[0]['expression'], 'as it was written');
    }

    /** Who sees that a run has ended can start the next one at once. */
    private function testLocksAreFreeWhenTheRunHasEnded(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_sched_end_' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            $store = new ActivityStore($dir);
            $store->renew();
            ActivityStore::keepIn($dir);
            foreach (['ran' => static fn (): int => 1, 'failed' => static fn () => throw new RuntimeException('no')] as $status => $work) {
                Schedule::reset();
                $locks = "{$dir}/locks";
                Schedule::setLockDir($locks);
                $task = Schedule::call($work, 'report')->withoutOverlapping();
                $free = $running = null;
                $result = Schedule::runNow($task, static function () use ($store, $locks, &$free, &$running): void {
                    $running = array_values($store->runs())[0]['running'];
                    $lock = fopen($locks . '/' . sha1('report') . '.lock', 'c');
                    $free = flock($lock, LOCK_EX | LOCK_NB);
                });
                Assert::same($status, $result['status']);
                Assert::same([true, true], [$running, $free], 'the lock is given back while the run still shows as running');
                Assert::same($status, array_values($store->runs())[0]['last']['status'] ?? null);
            }
        } finally {
            ActivityStore::keepIn(null);
            Schedule::reset();
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($dir);
        }

        // The requests of servers that died are removed, one that is waited for stays
        $folder = \Lyn\Runtime\PrivateDir::temp('task-runs') . DIRECTORY_SEPARATOR;
        [$old, $new] = [$folder . bin2hex(random_bytes(12)) . '.json', $folder . bin2hex(random_bytes(12)) . '.json'];
        touch($old, time() - 3700);
        touch($new);
        (new \ReflectionMethod(TaskRuns::class, 'removeOld'))->invoke(null, $folder);
        Assert::same([false, true], [is_file($old), is_file($new)]);
        unlink($new);
    }

    private function testCronExpression(): void
    {
        $every5 = new CronExpression('*/5 * * * *');
        Assert::true($every5->isDue(new DateTimeImmutable('2026-12-16 10:15:00')));
        Assert::true(!$every5->isDue(new DateTimeImmutable('2026-12-16 10:17:00')));
        Assert::same('2026-12-16 10:20:00', $every5->nextRunDate(new DateTimeImmutable('2026-12-16 10:17:30'))->format('Y-m-d H:i:s'));

        $sunday = new CronExpression('30 9 * * 7'); // 7 == Sunday
        Assert::true($sunday->isDue(new DateTimeImmutable('2026-12-20 09:30:00'))); // Sunday
        Assert::true(!$sunday->isDue(new DateTimeImmutable('2026-12-21 09:30:00'))); // Monday

        $daily = new CronExpression('@daily');
        Assert::same('0 0 * * *', $daily->expression);
        Assert::same('2026-12-17 00:00:00', $daily->nextRunDate(new DateTimeImmutable('2026-12-16 00:00:00'))->format('Y-m-d H:i:s'));

        // The next run is the first minute that isDue() finds, on the nights the clocks change too (Lord Howe's move by 30 minutes)
        $minute = static fn (int $t, string $zone): DateTimeImmutable => (new DateTimeImmutable('@' . $t))->setTimezone(new \DateTimeZone($zone));
        foreach (['America/New_York 2026-03-07 23:00', 'America/New_York 2026-10-31 23:00', 'Australia/Lord_Howe 2026-04-04 23:00',
            'Australia/Lord_Howe 2026-10-03 23:00', 'America/Santiago 2026-09-05 22:00', '+05:45 2026-05-01 23:00'] as $night) {
            [$zone, $start] = explode(' ', $night, 2);
            foreach (['0 0 * * *', '45 1 * * *', '30 2 * * *', '*/7 * * * *', '15 */2 * * *', '10-20 1,2 * * 0'] as $line) {
                $cron = new CronExpression($line);
                for ($t = (new DateTimeImmutable($start, new \DateTimeZone($zone)))->getTimestamp() + 17, $end = $t + 5 * 3600; $t < $end; $t += 41 * 60) {
                    for ($want = $t + 43; !$cron->isDue($minute($want, $zone));) {
                        $want += 60;
                    }
                    Assert::same($minute($want, $zone)->format('c'), $cron->nextRunDate($minute($t, $zone))->format('c'), "{$line} after {$minute($t, $zone)->format('c')} in {$zone}");
                }
            }
        }

        $rangeStep = new CronExpression('10-30/10 8-10 1,16 12 1-5');
        Assert::true($rangeStep->isDue(new DateTimeImmutable('2026-12-16 09:20:00'))); // Wed Dec 16
        Assert::true(!$rangeStep->isDue(new DateTimeImmutable('2026-12-16 09:25:00')));

        Assert::throws(static fn () => new CronExpression('* * *'), 'expected 5 fields');
        Assert::throws(static fn () => new CronExpression('99 * * * *'), 'out of range');
        Assert::throws(static fn () => new CronExpression('*/0 * * * *'), 'Invalid step');
    }

    private function testTasksOverlapAndQueueDispatch(): void
    {
        $lockDir = sys_get_temp_dir() . '/lyn_sched_locks_' . bin2hex(random_bytes(4));
        mkdir($lockDir, 0777, true);
        try {
            Db::connect('sqlite::memory:');
            $ran = [];

            Schedule::call(static function () use (&$ran): void {
                $ran[] = 'weekday-morning';
            }, 'weekday-morning')
                ->dailyAt('08:30')
                ->weekdays()
                ->timezone('UTC')
                ->description('Morning digest');

            Schedule::call(static function () use (&$ran): void {
                $ran[] = 'guarded';
            }, 'guarded')
                ->everyMinute()
                ->when(static fn (): bool => true)
                ->skip(static fn (): bool => false)
                ->withoutOverlapping(300);

            Schedule::call(static function (): void {
                throw new RuntimeException('boom');
            }, 'failing')->hourly();

            Schedule::job('nightly_cleanup', ['days' => 30], 'maintenance', 'cleanup-job')
                ->hourlyAt(0);

            $ts = new DateTimeImmutable('2026-12-16 08:30:00 UTC'); // Wed
            $res = Schedule::runDue($ts, $lockDir);
            Assert::same(2, count($res), 'weekday-morning + guarded due at 08:30');
            Assert::same(['weekday-morning', 'guarded'], $ran);

            // Simulate another process still running `guarded`: it holds the flock() on the task's lock file
            $lockPath = $lockDir . '/' . sha1('guarded') . '.lock';
            $held = fopen($lockPath, 'c+b');
            Assert::true($held !== false && flock($held, LOCK_EX | LOCK_NB), 'test takes the overlap lock');
            $resLocked = Schedule::runDue(new DateTimeImmutable('2026-12-16 08:31:00 UTC'), $lockDir);
            Assert::same('skipped_lock', $resLocked[0]['status'] ?? null, 'withoutOverlapping skips locked task');
            flock($held, LOCK_UN);
            fclose($held);

            // Top of hour runs failing + cleanup-job + guarded
            $topOfHour = Schedule::runDue(new DateTimeImmutable('2026-12-16 09:00:00 UTC'), $lockDir);
            $statuses = array_column($topOfHour, 'status', 'name');
            Assert::same('failed', $statuses['failing'] ?? null);
            Assert::same('ran', $statuses['cleanup-job'] ?? null);
            Assert::same(1, Db::table('_lyn_jobs')->where('name', 'nightly_cleanup')->count(), 'Schedule::job dispatched durable Queue job');
        } finally {
            foreach (glob($lockDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($lockDir);
        }
    }

    /** A cache or a lock that can't be asked is one task's problem: the others run, and it is said */
    private function testOneTaskDoesNotStopTheOthers(): void
    {
        Schedule::reset();
        $dir = sys_get_temp_dir() . '/lyn-no-locks-' . bin2hex(random_bytes(4));
        file_put_contents($dir, 'a file, so no lock can be made in it');
        Cache::useRedis('redis://127.0.0.1:1/0');
        $ran = [];
        $run = static function (string $name) use (&$ran): \Closure {
            return static function () use (&$ran, $name): void {
                $ran[] = $name;
            };
        };
        try {
            Schedule::call($run('first'), 'first');
            Schedule::call($run('condition'), 'condition')->when(static fn (): bool => Cache::increment('runs') < 100);
            Schedule::call($run('server'), 'server')->onOneServer();
            Schedule::call($run('lock'), 'lock')->withoutOverlapping();
            Schedule::call($run('typo'), 'typo')->expression = 'not a cron';
            Schedule::call($run('never'), 'never')->monthlyOn(1)->when(static fn (): bool => throw new RuntimeException('not asked'));
            Schedule::call($run('last'), 'last');
            $results = array_column(Schedule::runDue(new DateTimeImmutable('2026-12-16 09:01:00 UTC'), $dir), null, 'name');
            Assert::same(['first', 'last'], $ran);
            Assert::same(['first' => 'ran', 'condition' => 'failed', 'server' => 'failed', 'lock' => 'failed', 'typo' => 'failed', 'last' => 'ran'], array_map(static fn (array $r): string => $r['status'], $results), 'in the order of the tasks');
            foreach (['condition', 'server', 'lock', 'typo'] as $name) {
                Assert::true((string) $results[$name]['error'] !== '', "{$name} says why");
            }
        } finally {
            unlink($dir);
            Cache::reset();
            Schedule::reset();
        }
    }

    private function testCliScheduleCommands(): void
    {
        Schedule::reset();
        $hit = false;
        Schedule::call(static function () use (&$hit): void {
            $hit = true;
        }, 'cli-ping')->everyMinute()->description('Ping check');

        $app = new Application();
        ob_start();
        $rc1 = $app->run(['lyn', 'schedule:list']);
        $listOut = (string) ob_get_clean();
        Assert::same(0, $rc1);
        Assert::contains('cli-ping', $listOut);

        ob_start();
        $rc2 = $app->run(['lyn', 'schedule:run']);
        $runOut = (string) ob_get_clean();
        Assert::same(0, $rc2);
        Assert::true($hit, 'schedule:run executed due task');
        Assert::contains('[OK]', $runOut);

        ob_start();
        $rc3 = $app->run(['lyn', 'schedule:work', '--once']);
        ob_get_clean();
        Assert::same(0, $rc3);
    }
}

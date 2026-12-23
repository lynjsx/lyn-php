<?php

declare(strict_types=1);

namespace Lyn\Tests;

use DateTimeImmutable;
use Lyn\Cache\Cache;
use Lyn\Cli\Application;
use Lyn\Db\Db;
use Lyn\Queue\Queue;
use Lyn\Schedule\CronExpression;
use Lyn\Schedule\Schedule;
use RuntimeException;

final class ScheduleTest
{
    public function run(): void
    {
        try {
            $this->testCronExpression();
            $this->testTasksOverlapAndQueueDispatch();
            $this->testOneTaskDoesNotStopTheOthers();
            $this->testCliScheduleCommands();
        } finally {
            Schedule::reset();
            Queue::reset();
            Db::reset();
        }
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

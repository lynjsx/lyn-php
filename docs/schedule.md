# Scheduled Tasks (Cron Runner)

`Lyn\Schedule\Schedule` provides a zero-dependency 5-field cron scheduler with fluent intervals, timezone support, `withoutOverlapping()` locking, and direct durable `Queue` job dispatching.

## Register Scheduled Tasks

Register tasks in `app/boot.php`:

```php
use Lyn\Live\Live;
use Lyn\Schedule\Schedule;

Schedule::call(fn () => Live::prune(3600), 'prune-live')
    ->hourly()
    ->withoutOverlapping()
    ->description('Prune expired live subscription events');

Schedule::job('export_payroll_csv', ['week' => 'previous'], queue: 'default', name: 'weekly-payroll')
    ->weeklyOn(1, '06:00')
    ->timezone('America/New_York')
    ->withoutOverlapping(1800);

Schedule::call(fn () => send_daily_digest(), 'daily-digest')
    ->dailyAt('08:30')
    ->weekdays();
```

## Cron Rules

Expressions follow Vixie cron (the cron in most Linux distributions):

- When both day-of-month and day-of-week are restricted, a day matches if **either** does: `0 0 1 * 1` runs on the 1st of each month and on every Monday. If either field starts with `*`, both must match.
- Daylight-saving changes (in the task's `timezone()`, or PHP's default timezone) only shift fixed-time tasks, those whose minute and hour don't start with `*` (`dailyAt('01:30')`, `weeklyOn(1, '06:00')`):
  - When clocks go back, the repeated hour doesn't run them a second time: a 01:30 task runs once.
  - When clocks go forward, a task whose time was skipped runs in the first minute after the change: a 02:30 task runs at 03:00.
  - Tasks like `everyFiveMinutes()` or `hourly()` follow the real clock: they run in both copies of a repeated hour and not in a skipped one.

## Overlap Locks

`withoutOverlapping()` takes an `flock()` lock on a file in this user's own folder in the system temp directory (`/tmp/lyn-<uid>`, or `Schedule::setLockDir()`) for as long as the task runs. If the process dies, the operating system frees the lock, also when a program that the task started goes on, so a crash never blocks the task; the TTL argument is no longer needed and is ignored.

These locks only work between schedulers on the same host.

## Several Servers

```php
Cache::useRedis(env('REDIS_URL'), 'shop:');                 // the servers share this cache
Schedule::call(fn () => send_daily_digest(), 'daily-digest')
    ->dailyAt('08:30')
    ->onOneServer();                                        // the first server to claim the minute runs it
```

If the cache can't be reached, the task fails and says so; it doesn't run twice. A task that takes longer than its interval can still overlap with itself on another server: for `withoutOverlapping()` across hosts, point `Schedule::setLockDir()` at a shared filesystem whose `flock()` works across hosts (many NFS setups don't).

## When a Task Fails

One task doesn't stop the others of its minute. That goes for a task that throws, and for one of which it can't be told whether it is due: a `when()` or `skip()` condition that throws (it asks a cache that is down), or an expression that can't be read. `lyn schedule:run` reports it as failed with the message.

A mistake in a schedule (`cron('every day')`, `dailyAt('25:00')`, an unknown timezone) doesn't stop your app either, although it registers its tasks with every request. That task never runs, and `lyn schedule:list`, `lyn schedule:run` and Studio's Schedules page say why. To find such mistakes in a test, look at `$task->problem()` of each task in `Schedule::all()`; it is `null` when all is well.

## Trying a Task

[Lyn Studio](studio.md) → **Activity → Schedules** lists the tasks with their next and last run, and **Run now** runs one, due or not. The dev server doesn't run due tasks by itself: keep `lyn schedule:work` open for that.

## Running the Scheduler

Add a single system cron entry in production:

```cron
* * * * * cd /var/www/app && php vendor/bin/lyn schedule:run >> /var/log/lyn-schedule.log 2>&1
```

Or run the built-in loop in Docker / local development:

```bash
./bin/lyn schedule:list
./bin/lyn schedule:run
./bin/lyn schedule:work
```

# Durable Job Queue & Progress Tracking

Lyn includes a zero-dependency, database-backed durable job queue (`Lyn\Queue\Queue`) with atomic claiming, priority ordering, delayed scheduling, deduplication, crash-safe worker leases, exponential backoff retries, dead-letter storage, job owners, and opt-in progress tracking.

## Quickstart

Register a handler in your bootstrap file and dispatch jobs from any page, endpoint, or server function:

```php
use Lyn\Queue\Job;
use Lyn\Queue\Queue;

Queue::register('export_csv', function (array $payload, Job $job): void {
    $job->progress(25, 'Querying rows...');
    // ... heavy work ...
    $job->progress(80, 'Writing CSV...', ['url' => '/downloads/report.csv']);
}); // auto-marks completed (100%) on return
```

Dispatch a job from anywhere:

```php
$jobId = dispatch('export_csv', ['report' => 'monthly']);

// Delayed + prioritized + deduplicated
$jobId = Queue::dispatch(
    job: 'send_invoice',
    payload: ['invoice_id' => 42],
    queue: 'emails',
    delaySeconds: 60,
    maxAttempts: 5,
    uniqueKey: 'invoice:42',
    priority: 10,
);
```

You can also dispatch invokable or `handle(array $payload, Job $job)` job classes without registering closures:

```php
<?php

namespace App\Jobs;

use Lyn\Queue\Job;

final class SendReceiptJob
{
    public function handle(array $payload, Job $job): void
    {
        $job->progress(20, 'Rendering PDF...');
        // ... generate PDF ...
        $job->progress(80, 'Sending email...');
        // ... send email ...
    }
}

// Dispatch directly by class name:
dispatch(SendReceiptJob::class, ['order_id' => 1042], queue: 'emails');
```

## Common Snippets

### Trigger a Job & Show Live Progress + Error State

```php
function start_import(string $file): int
{
    return dispatch('import_customers', ['file' => $file], maxAttempts: 3);
}

function ImportWidget(): mixed
{
    $jobId = state(0);
    $status = state(null);

    $start = () => {
        $jobId = start_import('customers.csv');
    };

    $refresh = () => {
        if ($jobId > 0) {
            $status = get_export_progress($jobId);
        }
    };

    return (
        <div>
            <button onClick={$start}>Start Import</button>
            {$jobId > 0 ? <button onClick={$refresh}>Check Status (#{$jobId})</button> : null}
            {$status !== null ? (
                <p>{$status['status']} ({$status['progress']}%) — {$status['message'] ?? $status['error'] ?? ''}</p>
            ) : null}
        </div>
    );
}
```

### Deduplicate Rapid Dispatches (`uniqueKey`)

Prevent duplicate jobs when a user double-clicks or webhooks fire twice:

```php
// Second call while the first job is pending/reserved returns the same job ID
$id1 = Queue::dispatch('sync_stripe', ['customer_id' => 9], uniqueKey: 'stripe:9');
$id2 = Queue::dispatch('sync_stripe', ['customer_id' => 9], uniqueKey: 'stripe:9');
// $id1 === $id2
```

The key is held in `_lyn_job_unique_keys`, whose unique index decides between two dispatches that race each other, on every database. It is freed when the job completes, is dead-lettered or is cleared, so the same key can then be dispatched again.

### Long Jobs and Leases

A worker holds a job for `leaseSeconds` (default 60). If a job runs longer without renewing its lease, another worker assumes the first one crashed and runs it again. Renew the lease in long jobs; reporting progress renews it too:

```php
Queue::register('rebuild_index', function (array $payload, Job $job): void {
    foreach (chunks() as $chunk) {
        index($chunk);
        if (!$job->extendLease()) {
            return; // another worker took the job over: stop, this run's result won't be recorded
        }
    }
});
```

A worker whose lease ran out can no longer complete, retry or dead-letter the job: those updates only apply while the row still belongs to that worker's reservation, and Lyn logs the late result instead.

### API Reference

| Method | Purpose |
| --- | --- |
| `dispatch($job, $payload = [], $queue = 'default', ...)` | Global helper to enqueue a durable job and return its ID |
| `Queue::dispatchAfter($delaySec, $job, $payload, ...)` | Schedule a delayed job |
| `Queue::register($name, $handler)` | Register a closure handler `fn (array $payload, Job $job)` |
| `$job->progress($pct, $msg = null, $result = null)` | Report progress (`0–100`) for tracked jobs (0 overhead if unused); also renews the lease |
| `$job->extendLease()` / `Queue::extendLease($job)` | Renew a running job's lease; `false` if another worker has taken it over |
| `Queue::dispatch(..., owner: Auth::id())` | Record who the job belongs to |
| `Queue::isOwner($jobId, $userId)` / `Queue::jobGuard()` | Check the owner; ready-made `Live::channel('job:{id}', ...)` guard |
| `job_progress($jobId)` / `Queue::progress($jobId)` | Read `{status, progress, message, result, error}` for a job. `error` is `The job failed`, in development too, unless the job threw an `RpcError`; Studio, `Queue::failed()` and `Queue::recentProgress()` have the exception |
| `Queue::stats()` / `Queue::failed()` / `Queue::retry($id)` | Inspect queue metrics and manage dead-lettered jobs |
| `Queue::useConnection($name)` | Isolate queue tables on a dedicated DB connection |

## Displaying Job Progress in `.lyn`

Calling `$job->progress(int $percent, ?string $message = null, mixed $result = null)` writes to `_lyn_job_progress` **only when called** — normal jobs that don't report progress incur zero extra queries.

Job ids are sequential, and a job's progress carries its result and error text, so check who is asking before returning it. Dispatch with an owner, then compare it:

```php
function start_export(): int
{
    return Queue::dispatch('export_csv', ['report' => 'monthly'], owner: \Lyn\Auth::id());
}

function get_export_progress(int $jobId): ?array
{
    return Queue::isOwner($jobId, \Lyn\Auth::id()) ? job_progress($jobId) : null;
}
```

Owned jobs always get a progress row, so their final `completed` or `failed` status stays readable after the job has finished (for `setProgressTtl()` seconds).

Or pair it with [`live()`](live.md) for automatic realtime UI updates, guarded with `Live::channel('job:{id}', Queue::jobGuard())`:

```php
function ExportStatus(int $jobId): mixed
{
    $status = live("job:{$jobId}", job_progress($jobId));
    $pct = $status['progress'] ?? 0;

    return (
        <div>
            <progress value={$pct} max={100} />
            <span>{$pct}% — {$status['message'] ?? $status['status'] ?? 'pending'}</span>
        </div>
    );
}
```

## Running Workers via CLI

```bash
# Process jobs across priority-ordered queues
vendor/bin/lyn queue:work --queue high,default,emails

# Drain ready jobs once and exit (useful for cron)
vendor/bin/lyn queue:work --stop-when-empty

# Inspect counts and dead-lettered jobs
vendor/bin/lyn queue:status
vendor/bin/lyn queue:failed
vendor/bin/lyn queue:retry --all
```

## Lyn Studio Integration

In dev mode (`lyn serve`), open **Lyn Studio (`/_lyn/studio`) → Database → Queue & Jobs** to view Pending, Delayed, Reserved, and Failed counts, watch live progress bars, drain ready jobs, and retry or forget failed jobs with one click.

## Performance & SQLite Isolation

- **Zero overhead when unused**: `Queue` and `Job` are autoloaded lazily and never touch HTTP requests unless called.
- **Dedicated SQLite file (optional)**: Under heavy write traffic, point the queue at its own SQLite database to avoid lock contention with your main app DB:

```php
Db::register('sqlite:' . __DIR__ . '/storage/queue.sqlite', name: 'queue', wal: true);
Queue::useConnection('queue');
```

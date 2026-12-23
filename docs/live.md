# Realtime `live()` Subscriptions

Lyn's `live()` API lets `.lyn` components subscribe to database table mutations, custom channels, and background job progress — with automatic SSR, server-side authorization, zero Node.js, and zero extra JS on pages that don't use `live()`.

## Quickstart

### 1. Authorize channels (`app/boot.php`)

Channels are **deny-by-default** (`403 Forbidden`) unless explicitly registered with `Live::channel()`. A guard allows only by returning exactly `true`: `null`, `1` or a user array deny, so `fn () => Auth::user()` can't let a guest in by accident. Table-shaped patterns like `'orders'` or `'orders:{id}'` automatically opt the `'orders'` table into live change notifications (unwatched tables pay zero overhead).

```php
use Lyn\Live\Live;
use Lyn\Queue\Queue;

// Authorize who can subscribe (auto-watches the 'orders' table)
Live::channel('orders', fn (?array $user): bool => $user !== null);
Live::channel('orders:{id}', fn (?array $user, string $id): bool => $user !== null && user_can_see_order($user, (int) $id));

// Job progress: only the user who started the job (dispatch it with `owner: Auth::id()`)
Live::channel('job:{id}', Queue::jobGuard());
```

Job ids are sequential and a job's progress includes its result and error text, so don't guard `job:{id}` with just `$user !== null`: any signed-in user could read every job. `Queue::jobGuard()` compares the signed-in user's `id` with the owner recorded at dispatch; jobs dispatched without an owner are readable by nobody through it.

### 2. Subscribe in a `.lyn` component (no channel string needed!)

```php
<?php

namespace App\Ui\Pages;

use Lyn\Db\Db;

function list_orders(): array
{
    return Db::table('orders')->orderBy('id', 'desc')->limit(20)->get();
}

function get_order(int $id): ?array
{
    return Db::table('orders')->where('id', $id)->first();
}

function Orders(int $orderId = 1): mixed
{
    // Auto-tracks the 'orders' table queried by list_orders()
    $orders = live(list_orders());

    // Parameterized: auto-tracks 'orders:{$orderId}' from ->where('id', $orderId)
    $current = live(get_order($orderId));

    return (
        <main>
            <h1>Live Orders ({count($orders)})</h1>
            <p>Selected: {$current['status'] ?? '—'}</p>
            <ul>
                {array_map(fn($o) => <li>#{$o['id']} — {$o['status']}</li>, $orders)}
            </ul>
        </main>
    );
}
```

You can also pass an explicit channel name as the first argument (`live("job:{$jobId}", job_progress($jobId))` or `live('metrics', ['online' => 0])`) for custom non-DB channels and job progress streams.

Read the first value in the component that calls `live()`, as above. A change that comes while the page is being made then reaches it too. Read in a component around it and passed on, it may miss one until the next change.

## Custom Publishing & Row-Scoped Channels

You can map table writes to row-specific channels or publish arbitrary payloads manually:

```php
Live::watch('orders', fn (string $table, string $action, array $ctx): array =>
    isset($ctx['id']) ? [$table, 'order:' . $ctx['id']] : [$table]
);

Live::publish('metrics', ['online' => 142, 'rpm' => 380]);
```

### When publishing fails

Table notifications run after the write has happened, so they never throw: if Redis or Mercure is down, the failure is logged (or passed to your handler) and the insert, update or delete still succeeds.

```php
Live::onPublishFailure(fn (string $channel, Throwable $e) => report_to_tracker($e));
```

An explicit `Live::publish()` does throw, so you decide whether a failure should fail the request.

### In a transaction

Pages hear of a write once they can read it, never before:

- Inside `Db::transaction()`, the built-in SQL transport stores the event in the same transaction, as the last thing before the COMMIT, so it commits or rolls back with the write.
- Redis, Mercure and push-hub notifications, and those of a write on [another connection](#another-database-connection), are sent right after the COMMIT (through `Db::afterCommit()`), and not at all after a rollback.
- If a nested `Db::transaction()` rolls back, the notifications for its writes are dropped, even when the transaction around it commits.
- A transaction with more than 1,000 changes, an import for example, sends one event per channel for the rest. That is all a page needs to ask again.
- A transaction begun on the PDO directly (`Db::pdo()->beginTransaction()`) is one Lyn can't follow: its notifications wait until it has ended, whichever way, and go out on Lyn's next table notification, after each queue job, or at the end of the request (or when you call `Live::flushDeferred()`). Use `Db::transaction()` to get exact behaviour.

`Live::publish()` inside `Db::transaction()` is stored with the COMMIT too, and returns 0, because the event has no number yet. Redis and Mercure send it at once. When pages are to read what the transaction wrote, publish after it:

```php
Db::afterCommit(fn () => Live::publish('orders'));
```

### Another database connection

Events are kept on the default connection, whichever connection the write was on, because that is where pages ask for them. `Live::useConnection('events')` keeps them on another one.

`_lyn_live_events` is created with the first event. If the app's database user may not create tables, call `Live::ensureTable()` in a migration, and `Queue::ensureTables()` for the queue's.

## Common Snippets

### Live Chat Room (Parameterized by `$roomId`)

```php
// app/boot.php
Live::channel('room:{id}', fn (?array $user, string $id): bool =>
    $user !== null && is_room_member($user['id'], (int) $id)
);
```

```php
// ui/pages/Room.lyn
#[Route('/rooms/{roomId}')]
function list_messages(int $roomId): array
{
    return Db::table('messages')->where('room_id', $roomId)->orderBy('id', 'asc')->limit(50)->get();
}

function post_message(int $roomId, string $body): void
{
    $user = \Lyn\Auth::user();
    Db::table('messages')->insert([
        'room_id' => $roomId,
        'author' => $user['name'],
        'body' => trim($body),
        'created_at' => time(),
    ]);
    \Lyn\Live\Live::publish("room:{$roomId}");
}

function Room(int $roomId): mixed
{
    $messages = live("room:{$roomId}", list_messages($roomId));
    $draft = state('');

    $send = (e) => {
        e.preventDefault();
        if (trim($draft) === '') return;
        post_message($roomId, $draft);
        $draft = '';
    };

    return (
        <section>
            <ul>
                {array_map(fn ($m) => <li key={$m['id']}><strong>{$m['author']}:</strong> {$m['body']}</li>, $messages)}
            </ul>
            <form onSubmit={$send}>
                <input value={$draft} onInput={(e) => $draft = e.target.value} placeholder="Write a message..." />
                <button type="submit">Send</button>
            </form>
        </section>
    );
}
```

### Multi-Table Dashboard (Auto-Tracked)

When a server function queries multiple tables, 1-arg `live()` automatically subscribes to **all** of them:

```php
// app/boot.php
Live::channel('orders', fn (?array $u): bool => $u !== null);
Live::channel('invoices', fn (?array $u): bool => $u !== null);

// ui/pages/Stats.lyn
function dashboard_stats(): array
{
    return [
        'orders' => Db::table('orders')->count(),
        'unpaid' => Db::table('invoices')->where('status', 'unpaid')->count(),
    ];
}

function Stats(): mixed
{
    // Subscribes to both 'orders' and 'invoices' automatically!
    $stats = live(dashboard_stats());
    return <p>Orders: {$stats['orders']} · Unpaid Invoices: {$stats['unpaid']}</p>;
}
```

### Live Pushed Metrics (No RPC Re-Fetch)

Pass an initial value without a server function — whenever `Live::publish('metrics', $data)` runs, the pushed payload replaces state directly:

```php
// app/boot.php
Live::channel('metrics', fn (): bool => true);

// ui/components/OnlineCounter.lyn
function OnlineCounter(): mixed
{
    $m = live('metrics', ['online' => 0, 'rpm' => 0]);
    return <span>{$m['online']} online · {$m['rpm']} req/min</span>;
}
```

### API Reference

| Method | Purpose |
| --- | --- |
| `live($queryExpr)` | 1-arg form: auto-tracks queried DB tables & `where('id', ...)` row channels |
| `live($channel, $initial)` | 2-arg form: explicit channel name (static or dynamic string) |
| `Live::channel($pattern, $guard, $watch = true)` | Authorize a channel (`'orders'`, `'orders:{id}'`, `'job:{id}'`) |
| `Live::watch($tables, $mapper = null)` | Opt tables into DB mutation notifications with optional custom mapper |
| `Live::publish($channel, $payload = null, $event = 'change')` | Emit an event and return its monotonic cursor ID, or 0 [inside a transaction](#in-a-transaction) (throws if the transport fails) |
| `Live::onPublishFailure($handler)` | Handle failed table notifications (default: `error_log`) |
| `Live::flushDeferred()` | Send table notifications held back while their transaction was open |
| `Queue::jobGuard($userKey = 'id')` | Guard for `job:{id}` that lets only the job's owner subscribe |
| `Live::useConnection($name)` | Isolate `_lyn_live_events` on its own DB connection |
| `Live::ensureTable()` | Create `_lyn_live_events` now instead of with the first event |
| `Live::setRetention($seconds)` | Set auto-prune retention window (default `3600`s) |
| `Live::useHub($url, $secret)` | Enable zero-polling external SSE Push Hub with HMAC-signed tokens |
| `Live::useRedis($dsn, $prefix)` | Scale `live()` on Redis (zero-dependency pure-PHP RESP client + Pub/Sub) |
| `Live::useMercure($hubUrl, $pubKey, $subKey)` | Publish to any Mercure Hub (Caddy/FrankenPHP/Mercure) with scoped HS256 subscriber JWTs |
| `Live::useTransport($transport)` | Plug in any custom `Lyn\Live\TransportInterface` backend |

## Scale-Out Transports (Redis, Mercure & Native SSE)

### Redis Transport (Zero Dependencies)

Offload cursor reads and realtime Pub/Sub fan-out from SQL onto Redis using Lyn's built-in pure-PHP RESP2 client (`no ext-redis required`):

```php
use Lyn\Live\Live;

Live::useRedis(
    dsn: env('REDIS_URL', 'redis://127.0.0.1:6379/0'),
    prefix: 'app:live',
    maxEventsPerChannel: 500,
    ttlSeconds: 3600,
)->withHub('https://push.example.com', env('LIVE_HUB_SECRET'));
```

Every `Live::publish()` writes to a capped sorted-set buffer (`ZADD` + `ZREMRANGEBYRANK`) AND broadcasts on Redis `PUBLISH <prefix>:pubsub:<channel>` so external WebSocket/SSE gateways fan out immediately. It does so in one step, with a script: a Redis user whose rights are limited (ACL) needs `+eval`.

### Mercure Hub Transport (Caddy / FrankenPHP / Mercure)

Push directly to any Mercure Hub with zero-dependency HS256 publisher & subscriber JWTs:

```php
use Lyn\Live\Live;

Live::useMercure(
    hubUrl: 'https://hub.example.com/.well-known/mercure',
    publisherJwtKey: env('MERCURE_PUBLISHER_KEY'),
    subscriberJwtKey: env('MERCURE_SUBSCRIBER_KEY'),
    topicPrefix: 'https://myapp.com/live/',
);
```

`/_lyn/live` automatically returns a signed Mercure `hubUrl` for the user's authorized channels, and `runtime/live.js` upgrades to native `EventSource` seamlessly.

Browsers receive events from the hub, and the hub's own history serves `Last-Event-ID` when they reconnect (enable history in your hub's configuration). The transport keeps no shared state between PHP requests: cursor ids are time-based, so ids from different FPM workers still increase and each update gets a unique Mercure id, but the `/_lyn/live` polling fallback only sees events published by the same PHP process. Under PHP-FPM that means polling returns the hub URL and no events; if you need polling to work when the hub is unreachable, use the Redis transport.

### Native SSE Mode

Clients (or FrankenPHP / long-running runtimes) can request `GET /_lyn/live?channels=orders&since=0&stream=1` (or send `Accept: text/event-stream` and `Last-Event-ID`) to receive standard Server-Sent Events (`text/event-stream`).

## Seeing Events in Lyn Studio

In development, [Lyn Studio](studio.md) → **Activity → Live Hub** lists the channels and the last 50 events, whichever process published them, and can send one. It reads what the transport keeps: the `_lyn_live_events` table, or Redis (up to 1,000 channels). Mercure keeps its events itself, so there the page only lists the channels.

For a transport of your own (`Live::useTransport()`), implement `Lyn\Live\Listing` next to `TransportInterface`:

```php
use Lyn\Live\Listing;
use Lyn\Live\TransportInterface;

final class MyTransport implements TransportInterface, Listing
{
    /** The newest $limit events of all channels, and the channels that have events, latest first. It must not change anything. */
    public function recent(int $limit): array
    {
        return [
            'events' => [['id' => 7, 'channel' => 'orders', 'event' => 'change', 'payload' => '{"id":1}', 'createdAt' => time()]],
            'channels' => ['orders'],
        ];
    }

    // ... and the methods of TransportInterface: publish(), latestCursor(), since(), hubConnectionFor() and prune()
}
```

## Built for Production Scale

Holding open SSE connections inside PHP-FPM ties up one worker per browser tab. Lyn avoids PHP-FPM starvation with layered scalability built in:

1. **Fewer idle queries (APCu)**: When APCu is enabled, the latest cursor is cached in shared memory for one second, so idle `/_lyn/live` checks cost at most one small query per second per host instead of one per poll. The cache is that short because APCu only sees events published on its own host and FPM pool: events from queue workers, the scheduler or other hosts show up within about two seconds.
2. **ETag / `304 Not Modified`**: Unchanged polls return an empty `304` response with no JSON serialization.
3. **Adaptive backoff + jitter**: The browser runtime (`3.5 KB` minified) polls at `1.5s`, smoothly backs off to `3s → 5s → 10s` when idle with `±15%` jitter, pauses in background tabs, and snaps back to `1.5s` on activity or focus.
4. **Cross-tab `BroadcastChannel`**: Sibling tabs share incoming events and avoid redundant requests.
5. **Automatic retention pruning**: `_lyn_live_events` auto-prunes expired rows (`Live::setRetention(3600)` default).
6. **Numbers that only go up**: Events are numbered from the clock's milliseconds up, so pages that are open keep updating with a new database, or a Redis that has lost its data.
7. **Zero-polling External Push Hub**: Point Lyn at a standalone Go/Limer SSE hub with `Live::useHub('https://hub.example.com', $secret)`. `/_lyn/live` issues short-lived HMAC-SHA256 channel tokens (`Live::signToken()` / `Live::verifyToken()`), and browsers automatically upgrade to `EventSource` directly against the hub — falling back to cursor polling if the hub is unreachable.

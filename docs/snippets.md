# Common Snippets & Cookbook

Copy-paste recipes for the most common patterns in Lyn. Every snippet runs in pure PHP 8.2+ with zero Composer dependencies and no Node.js build step.

---

## 1. Reactive Component with Local Handler Functions

Declare reactive state with `state()`, derived values with a single assignment or in the branches of an `if`/`else`, and reusable handlers as local closures or named functions inside your component:

```php
<?php

namespace App\Ui\Components;

function Counter(int $step = 1): mixed
{
    $count = state(0);
    $double = $count * 2;

    function increment(): void
    {
        $count += $step;
    }

    $reset = fn () => $count = 0;

    return (
        <div>
            <p>Count: <strong>{$count}</strong> (Double: {$double})</p>
            <button onClick={increment}>+{$step}</button>
            <button onClick={$reset}>Reset</button>
        </div>
    );
}
```

---

## 2. Controlled Form with Server Validation (HTTP 422 Errors)

Call a lowercase PHP server function directly from `onSubmit`. `validate()` strips unknown fields and throws `ValidationError`, which Lyn returns as structured field errors:

```php
<?php

namespace App\Ui\Pages;

use Lyn\Db\Db;
use Lyn\Runtime\RpcError;

function create_contact(string $name, string $email): array
{
    $data = validate(
        ['name' => $name, 'email' => $email],
        ['name' => 'required|min:2|max:80', 'email' => 'required|email'],
    );

    $id = Db::table('contacts')->insertGetId([
        'name' => $data['name'],
        'email' => $data['email'],
        'created_at' => date('c'),
    ]);

    return ['id' => (int) $id, 'name' => $data['name']];
}

function ContactForm(): mixed
{
    $name = state('');
    $email = state('');
    $message = state('');
    $saving = state(false);

    $submit = (e) => {
        e.preventDefault();
        $saving = true;
        $message = '';
        try {
            $res = create_contact($name, $email);
            $message = 'Saved #' . $res['id'] . ' (' . $res['name'] . ')';
            $name = '';
            $email = '';
        } catch (\Throwable $err) {
            $message = $err->getMessage();
        }
        $saving = false;
    };

    return (
        <form onSubmit={$submit}>
            <input value={$name} onInput={(e) => $name = e.target.value} placeholder="Full name" />
            <input value={$email} onInput={(e) => $email = e.target.value} placeholder="Email" />
            <button type="submit" disabled={$saving}>{$saving ? 'Saving...' : 'Save'}</button>
            {$message !== '' ? <p>{$message}</p> : null}
        </form>
    );
}
```

---

## 3. Authentication, Login & Protected Pages

Protect pages or server functions with `#[Auth]` (or `#[Auth('admin')]`, which also requires the `admin` gate from `Auth::defineGate()`) and reload after login/logout so session cookies apply cleanly:

```php
<?php

namespace App\Ui\Pages;

use Lyn\Auth;
use Lyn\Runtime\RpcError;

function sign_in(string $email, string $password): bool
{
    if (!Auth::attempt(['email' => $email, 'password' => $password])) {
        throw new RpcError('Invalid email or password', 401);
    }
    return true;
}

function Login(): mixed
{
    $email = state('');
    $password = state('');
    $error = state('');

    $submit = (e) => {
        e.preventDefault();
        $error = '';
        try {
            sign_in($email, $password);
            navigate('/dashboard', reload: true);
        } catch (\Throwable $err) {
            $error = $err->getMessage();
        }
    };

    return (
        <form onSubmit={$submit}>
            <input type="email" value={$email} onInput={(e) => $email = e.target.value} placeholder="Email" />
            <input type="password" value={$password} onInput={(e) => $password = e.target.value} placeholder="Password" />
            <button type="submit">Sign In</button>
            {$error !== '' ? <p style="color:#c0392b">{$error}</p> : null}
        </form>
    );
}
```

Protected page:

```php
#[Auth]
function Dashboard(): mixed
{
    $user = Auth::user();
    return <h1>Welcome back, {$user['name']}</h1>;
}
```

---

## 4. Race-Safe Financial Transaction (`BEGIN IMMEDIATE` + `lockForUpdate`)

Prevent double-spends on concurrent millisecond requests using `Db::transaction(..., immediate: true)` (SQLite) and `lockForUpdate()` (MySQL/PostgreSQL):

```php
use Lyn\Db\Db;
use Lyn\Runtime\RpcError;

function transfer_funds(int $fromId, int $toId, int $cents): array
{
    return Db::transaction(function () use ($fromId, $toId, $cents): array {
        $from = Db::table('accounts')->where('id', $fromId)->lockForUpdate()->first();
        $to = Db::table('accounts')->where('id', $toId)->lockForUpdate()->first();

        if (!$from || !$to) {
            throw new RpcError('Account not found', 404);
        }
        if ((int) $from['balance_cents'] < $cents) {
            throw new RpcError('Insufficient balance', 422);
        }

        Db::table('accounts')->where('id', $fromId)->decrement('balance_cents', $cents);
        Db::table('accounts')->where('id', $toId)->increment('balance_cents', $cents);

        return ['ok' => true, 'transferred' => $cents];
    }, immediate: true);
}
```

---

## 5. ActiveRecord ORM Model with Eager Loading

```php
<?php

namespace App\Models;

use Lyn\Db\Model;

final class Order extends Model
{
    protected static string $table = 'orders';
    protected static array $fillable = ['user_id', 'status', 'total_cents'];
    protected static array $casts = ['total_cents' => 'int'];

    public function items(): \Lyn\Db\Relation
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }
}

// Batched eager loading (avoids N+1 queries)
$orders = Order::where('status', 'paid')
    ->with('items')
    ->orderBy('id', 'desc')
    ->limit(25)
    ->get();
```

---

## 6. Realtime `live()` Database List & Row Detail

Zero manual channel strings — Lyn tracks which tables and row IDs your query reads during SSR:

```php
// bootstrap.php — authorize & auto-watch
use Lyn\Live\Live;

Live::channel('orders', fn (?array $user): bool => $user !== null);
Live::channel('orders:{id}', fn (?array $user, string $id): bool => $user !== null);
```

```php
// ui/Pages/Orders.lyn
function list_orders(): array
{
    return Db::table('orders')->orderBy('id', 'desc')->limit(20)->get();
}

function get_order(int $id): ?array
{
    return Db::table('orders')->where('id', $id)->first();
}

function Orders(int $selectedId = 1): mixed
{
    $orders = live(list_orders());          // watches 'orders'
    $detail = live(get_order($selectedId)); // watches 'orders:{$selectedId}'

    return (
        <section>
            <h2>Live Orders ({count($orders)})</h2>
            <p>Selected: {$detail['status'] ?? 'none'}</p>
            <ul>
                {array_map(fn ($o) => <li key={$o['id']}>#{$o['id']} — {$o['status']}</li>, $orders)}
            </ul>
        </section>
    );
}
```

---

## 7. Background Job with Live Progress Bar

Dispatch slow work to the durable queue, report progress with `$job->progress()`, and stream it to the browser with `live()`:

```php
// bootstrap.php
use Lyn\Live\Live;
use Lyn\Queue\Job;
use Lyn\Queue\Queue;

Live::channel('job:{id}', fn (?array $user, string $id): bool => $user !== null);

Queue::register('export_csv', function (array $payload, Job $job): void {
    $job->progress(15, 'Querying records...');
    // ... query rows ...
    $job->progress(75, 'Writing CSV file...');
    // ... write file ...
    $job->progress(100, 'Export ready', ['url' => '/downloads/' . $payload['file']]);
});
```

```php
// ui/Pages/Export.lyn
function start_export(): int
{
    return dispatch('export_csv', ['file' => 'report-' . time() . '.csv']);
}

function ExportStatus(int $jobId): mixed
{
    $p = live("job:{$jobId}", job_progress($jobId));
    $pct = $p['progress'] ?? 0;

    return (
        <div>
            <progress value={$pct} max={100} />
            <span>{$pct}% — {$p['message'] ?? $p['status'] ?? 'pending'}</span>
            {isset($p['result']['url']) ? <a href={$p['result']['url']}>Download CSV</a> : null}
        </div>
    );
}
```

---

## 8. Offloading Heavy Work to Microservices (`--split`)

Tag heavy server functions with `#[Service('name')]` and run `lyn serve --split --replicas 2`:

```php
use Lyn\Service;

#[Service('reports')]
function generate_annual_pdf(int $year): array
{
    // Runs on dedicated `reports` worker nodes in --split mode
    return ['year' => $year, 'url' => "/pdfs/{$year}.pdf", 'node' => \Lyn\Service\Mesh::selfName()];
}
```

```bash
vendor/bin/lyn serve --split --replicas 2
vendor/bin/lyn split:plan --replicas 2 --port 8080
```

---

## 9. Shared Global State Across Islands (`context()`)

Share state like a shopping cart or notification toast between independent components on the same page:

```php
function CartBadge(): mixed
{
    $cart = context('cart', []);
    return <span>Cart ({count($cart)})</span>;
}

function AddToCartButton(string $sku): mixed
{
    $cart = context('cart', []);
    return <button onClick={() => $cart = [...$cart, $sku]}>Add {$sku}</button>;
}
```

---

## 10. Stacked Modals & Tooltips with Z-Index Manager

Avoid hardcoded `z-index: 99999` wars using semantic layers (`dropdown`, `sticky`, `overlay`, `modal`, `popover`, `toast`, `tooltip`) with full SSR + client parity:

```php
function ModalStack(): mixed
{
    $open = state(false);
    $z = state(z_index('modal'));

    $show = () => {
        $z = z_index_next('modal');
        $open = true;
    };

    $close = () => {
        z_index_release('modal', $z);
        $open = false;
    };

    return (
        <div>
            <button onClick={$show}>Open Modal</button>
            {$open ? (
                <div style={"position:fixed;inset:0;z-index:" . $z}>
                    <button onClick={$close}>Close</button>
                </div>
            ) : null}
        </div>
    );
}
```

---

## 11. JSON API Endpoint with Attributes

```php
<?php

namespace App\Ui\Api;

use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Http\Response;
use Lyn\RateLimit;
use Lyn\Route;

#[Route('/api/orders/{id}', method: 'GET')]
#[Auth]
#[RateLimit(max: 120, decaySeconds: 60)]
function show_order(int $id): Response
{
    $order = Db::table('orders')->find($id);
    if ($order === null) {
        return Response::json(['error' => 'Order not found'], 404);
    }
    return Response::json(['order' => $order]);
}
```

---

## 12. Lazy SQLite Connection for Maximum Throughput

Use `Db::register()` instead of `Db::connect()` in `bootstrap.php` so endpoints that don't query the database pay zero PDO overhead (WAL mode is enabled once during migrations):

```php
use Lyn\Db\Db;

Db::register('sqlite:' . __DIR__ . '/storage/app.sqlite');
```

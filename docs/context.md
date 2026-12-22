# Shared Context & Global State

Some values belong to the whole request or page rather than a single component: the signed-in user, the current locale, tenant configuration, feature flags, or a shared shopping cart. Lyn provides two complementary primitives:

1. **Server-side `Lyn\Context`** — request-scoped values with strict component access policies.
2. **Client-shared `context('key', $default)`** — reactive state shared across every island on the page (surviving SPA navigation).

---

## 1. Server-Side Context (`bootstrap.php`)

Configure `Context` in your bootstrap file (referenced by `"bootstrap"` in `lyn.json`) so it runs consistently across `lyn serve`, `public/index.php`, CLI commands, and Laravel:

```json
{
    "sources": { "ui": "App\\Ui" },
    "bootstrap": "bootstrap.php"
}
```

```php
<?php

// bootstrap.php
use Lyn\Auth;
use Lyn\Context;

// Static value for the request
Context::set('locale', 'en');

// Lazy value: computed once on first read per request
Context::define('user', static function (): ?array {
    $u = Auth::user();
    return $u ? ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role']] : null;
});
```

Read it from any component or server function on the server (never sent to the browser unless used in `context()` or reactive markup):

```php
$locale = Context::get('locale', 'en');
$user = Context::get('user');
```

---

## 2. Shared Reactive State Across Islands (`context()`)

Inside any `.lyn` component, `$var = context('name', $default)` behaves like `state()`, except **every island on the page naming `'name'` shares the exact same reactive value**.

```php
// ui/pages/Layout.lyn
function Layout(mixed $children = null): mixed
{
    $cart = context('cart', []);
    $count = array_sum($cart);

    return (
        <div>
            <header>
                <a href="/">Shop</a>
                <span class="badge">Cart ({$count})</span>
            </header>
            <main>{$children}</main>
        </div>
    );
}
```

```php
// ui/pages/Products/Show.lyn
function Show(string $sku): mixed
{
    $cart = context('cart', []);

    return (
        <section>
            <h1>Product {$sku}</h1>
            <button onClick={() => $cart[$sku] = ($cart[$sku] ?? 0) + 1}>
                Add to Cart
            </button>
        </section>
    );
}
```

When the user clicks **Add to Cart** inside `Show`, the badge in `Layout` updates immediately — even though they are separate islands.

### Lifecycle & Rules
- **Initial value**: reads from `Context::set()` / `Context::define()` on the server if defined; otherwise uses the component's `$default`.
- **SPA persistence**: in the browser, `context()` values live for the lifetime of the document and survive SPA navigation between pages. A full page load resets from the server.
- **Long-term persistence**: to persist across reloads, save changes in a server function (session or DB) and re-hydrate via `Context::define()`.
- **Top-level only**: declare `context()` at the top level of a component, mutate only in event handlers, and keep values JSON-serializable (scalars and arrays).

---

## 3. Access Control Policies (`serverOnly`, `allow`, `guard`, `strict`)

Prevent sensitive server values (API keys, internal tenant secrets, admin flags) from accidentally leaking into browser components using `Context::policy()` or `Context::define()` options:

```php
use Lyn\Context;

// 1. Server-only: readable in PHP, but a component's context('stripe_secret') throws
Context::set('stripe_secret', env('STRIPE_SECRET'), serverOnly: true);

// 2. Allowlist specific components (supports `*` wildcards)
Context::set('admin_metrics', $metrics, allow: ['App\\Ui\\Pages\\Admin\\*']);

// 3. Dynamic runtime guard per component: access only when it returns true
Context::set('billing_summary', $summary, guard: fn (?string $component): bool => Auth::can('billing'));

// 4. Strict mode: deny every undeclared context key by default
Context::strict(true);
```

| Policy | Behavior |
| --- | --- |
| `serverOnly: true` | Readable via `Context::get()` in PHP, blocked from browser `context()` bindings |
| `allow: [...]` | Only listed components (or `*` patterns) may read the key via `context()` |
| `guard: $fn` | Calls `$fn(?string $componentName)` before exposing the key; only `true` allows (`null`, a user array or `1` deny) |
| `readonly: true` | A component that assigns to the variable it bound with `context()` fails to compile |
| `Context::strict(true)` | Requires every `context()` key to be explicitly registered via `set()` or `define()` |

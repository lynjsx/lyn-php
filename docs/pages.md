# Pages, Layouts & Navigation

A `pages` folder inside your first source directory (`ui/pages`; older projects' `ui/Pages` and Laravel's `resources/lyn/Pages` work too) automatically maps `.lyn` files to URLs. `"pages"` in lyn.json names another folder ([Project structure](project-structure.md)).

## File-Based Routing

| File | Component | URL |
| --- | --- | --- |
| `Pages/Index.lyn` | `Index()` | `/` |
| `Pages/AboutUs.lyn` | `AboutUs()` | `/about-us` |
| `Pages/Products/Index.lyn` | `Index(string $sort = 'name')` | `/products`, `/products?sort=price` |
| `Pages/Products/Show.lyn` | `Show(string $sku)` | `/products/show/{sku}` |
| Any `.lyn` file | `#[Route('/p/{sku}')] Product(string $sku)` | `/p/{sku}` |

### Typed Route & Query Parameters
- **Required parameters** become path segments; **optional parameters** (with defaults) are read from the query string.
- Values are coerced to their declared PHP type (`int`, `float`, `bool`, `string`, and `array` for query params). `/orders/abc` will not match `Order(int $id)`.
- A query value that can't be converted gives the parameter its default, and the page still renders: for `Index(int $page = 1)`, `/?page=abc`, `/?page=12abc` and `/?page=99999999999999999999` all show page 1, so a mistyped or old link never ends on an error page. (JSON endpoints answer `400` instead, see [Endpoints](endpoints.md).) Check the range yourself where it matters: `$page = max(1, $page);`.
- Literal segments always take priority over dynamic `{param}` segments (`/blog/new` beats `/blog/{slug}`).
- Duplicate routes or mismatched component names are caught immediately by `lyn check`.

```php
<?php

namespace App\Ui\Pages\Products;

use Lyn\Db\Db;
use Lyn\Page;
use Lyn\Route;

#[Route('/products/{slug}')]
function Show(string $slug, string $tab = 'overview'): mixed
{
    $product = Db::table('products')->where('slug', $slug)->first() ?? Page::notFound();
    Page::title($product['name'] . ' — Store');

    return (
        <article>
            <h1>{$product['name']}</h1>
            <p>Active tab: {$tab}</p>
        </article>
    );
}
```

---

## Nested Layouts & `NotFound.lyn`

- **`Layout.lyn`** (`function Layout(mixed $children = null): mixed`) wraps every page in its directory and subdirectories.
- Layouts nest automatically: `Pages/Layout.lyn` wraps `Pages/Admin/Layout.lyn`, which wraps `Pages/Admin/Users.lyn`.
- **`NotFound.lyn`** in `Pages/` renders with HTTP `404` whenever no route matches (or when a page calls `Page::notFound()`).

> **Important:** Do **not** return `<html>`, `<head>`, or `<body>` tags from `Layout.lyn`. Lyn renders the outer HTML document shell itself — use `Page::title()` and `Page::head()` to inject `<head>` tags.

```php
<?php

namespace App\Ui\Pages;

use Lyn\Page;

function Layout(mixed $children = null): mixed
{
    Page::title('My Lyn App');
    Page::meta('description', 'Built with Lyn PHP');
    Page::head('<link rel="icon" href="/favicon.svg" type="image/svg+xml">');

    return (
        <div class="shell">
            <nav>
                <a href="/">Home</a>
                <a href="/products">Products</a>
            </nav>
            <main>{$children}</main>
        </div>
    );
}
```

---

## Document Control (`Lyn\Page`)

| Call | Server (SSR) | Browser (Reactive / Handlers) |
| --- | --- | --- |
| `Page::title('Orders')` | Sets `<title>`. The page's title wins over its layouts', then the innermost layout's, in the browser too | **Reactive** — updates `document.title` when state, `context()`, `live()`, or `Page::path()` changes (and restores prior title when a conditional branch turns false). Also works in event handlers. |
| `Page::head('<link ...>')` | Injects HTML into `<head>` as it is (automatically deduplicated): escape any value you put in it with `htmlspecialchars()` | **Reactive** — updates `<meta name/property>`, `<link rel="canonical/icon">` in place, replaces unkeyed tags (like `<style>`), and removes conditional tags when false. Also works in event handlers. |
| `Page::meta('description', $post['summary'])` | Adds `<meta name="..." content="...">` with both values escaped; Open Graph names (`og:title`, `article:author`, `fb:app_id`) are written as `property="..."` | Server-only (for a tag that follows state, `Page::head()` with `htmlspecialchars()`) |
| `Page::redirect('/login', 302)` | Stops rendering and sends an HTTP redirect | **Reactive** — triggers SPA `navigate($url, replace: true)` when a guarded condition becomes true (or directly from event handlers). Like `navigate()`, it goes only to URLs a link could go to (see below), so `Page::redirect($_GET['next'])` can't run a `javascript:` URL. It also stays on this site: a URL naming another host (`https://evil.test`, `//evil.test`, `/\evil.test`) throws on the server and is refused in the browser, unless you pass `external: true` (`Page::redirect($checkoutUrl, external: true)`). On the server a URL that starts with a space counts as another host's too, and one with a control character is always refused. |
| `Page::path()` | Returns the current request path (`'/products/hat'`) | **Reactive** in interactive components — returns `location.pathname` and re-renders automatically on SPA navigations and shallow URL updates. A value of the server's that only some addresses show stays with the server: `{Page::path() === '/staff' ? $phone : ''}` is decided when the page is rendered, so the other pages don't have the number and that place doesn't change until a page is loaded. What depends on state is sent. |
| `Page::status(410)` | Sets the HTTP response status code | Server-only |
| `Page::notFound()` | Stops rendering and renders `NotFound.lyn` (`404`) | Server-only |
| `Page::url('Show', ['slug' => 'hat'])` | Generates a typed URL from a component name | Server-only |

### Reactive `Page::*` Example

Static `Page::*` calls ship **0 bytes of JS**. Whenever a `Page::title()`, `Page::head()`, or `Page::redirect()` call depends on `state()`, `context()`, `live()`, or `Page::path()`, Lyn renders it on SSR **and** keeps the browser document in sync automatically:

```php
<?php

namespace App\Ui\Pages;

use Lyn\Page;

function Inbox(): mixed
{
    $unread = live('inbox', count_unread());
    $dark = context('dark', false);
    $user = context('user', current_user());

    // Updates <title> automatically whenever $unread changes (even via live() pushes)
    Page::title($unread > 0 ? "({$unread}) Inbox" : 'Inbox');

    // Updates <meta name="theme-color"> and favicon in place without duplicating tags. Page::head() takes HTML:
    // a value goes in through htmlspecialchars(), never as it is
    $theme = $dark ? '#111827' : '#ffffff';
    $icon = $unread > 0 ? '/favicon-dot.svg' : '/favicon.svg';
    Page::head('<meta name="theme-color" content="' . htmlspecialchars($theme) . '">');
    Page::head('<link rel="icon" href="' . htmlspecialchars($icon) . '">');

    // Redirects immediately in the browser if another island clears context('user')
    if ($user === null) {
        Page::redirect('/login');
    }

    return (
        <section>
            <h1>Inbox ({$unread})</h1>
            <p>Current path: {Page::path()}</p>
            <button onClick={() => $dark = !$dark}>Toggle Theme</button>
        </section>
    );
}
```

---

## SSR + Seamless SPA Navigation

Configure `"navigation"` in `lyn.json`:

- **`"spa"` (default)**:
  - The initial request is full server-rendered HTML (works without JS, full SEO).
  - Subsequent same-origin link clicks fetch the next page and swap only the deepest changed layout slot.
  - Shared layout islands keep their client state (open menus, search inputs, audio players stay intact).
  - Handles browser Back/Forward, scroll restoration, `aria-current="page"`, focus management, and link prefetching on hover.
  - A page whose request was redirected to another site is loaded in full there, never swapped into this one.
  - Prefetching fetches a link's page when the pointer rests on it (or a finger touches it), so following a
    link must not change anything: that is what GET means. Links whose path has a `logout`, `logoff`, `signout`
    or `signoff` segment (`log-out` too) are never prefetched; mark any other such link `data-no-prefetch`, or
    better, make the action a button that posts.
- **`"mpa"`** (lyn-php also accepts `"ssr"`, its earlier name):
  - Every link is a standard full-page navigation. Static pages ship **0 bytes of JavaScript**.

### Programmatic Navigation (`navigate()`)

Inside any event handler:

```php
// SPA navigation (fetches next page, swaps changed layout slot, updates URL)
<button onClick={() => navigate('/products?q=' . urlencode($query))}>Search</button>

// Replace history entry (no Back button clutter)
<button onClick={() => navigate('/step/2', replace: true)}>Next</button>

// Shallow URL update (updates browser URL & optional title in place — no server fetch, keeps component state)
<button onClick={() => { $tab = 'billing'; navigate('?tab=billing', shallow: true, title: 'Settings · Billing'); }}>
    Billing
</button>

// Shallow replace (ideal for live search / filter query strings)
<input
    value={$q}
    onInput={(e) => {
        $q = e.target.value;
        navigate($q !== '' ? '?q=' . urlencode($q) : '?', shallow: true, replace: true);
    }}
/>

// navigate() goes where a link could (http, https, mailto, tel, sms, a path on this site), so a
// navigate($_GET['next']) can't be made to run javascript:alert(1): such a URL is reported as an error instead

// Full page reload (use after sign-in / sign-out so layouts re-render)
<button onClick={() => { sign_out(); navigate('/login', reload: true); }}>
    Sign Out
</button>
```

#### Handling Back / Forward after Shallow URL Updates
By default, pressing browser Back/Forward after a `shallow: true` push automatically fetches and renders the previous URL so the UI never goes stale. If you want to sync client state without a server fetch instead, listen for `lyn:popstate` in `onMount` and call `e.preventDefault()`:

```php
function ProductTabs(string $tab = 'overview'): mixed
{
    $active = state($tab);

    return (
        <section onMount={() => {
            $onPop = (e) => {
                e.preventDefault();
                $active = e.detail.query['tab'] ?? 'overview';
            };
            document.addEventListener('lyn:popstate', $onPop);
            return fn () => document.removeEventListener('lyn:popstate', $onPop);
        }}>
            <button onClick={() => { $active = 'overview'; navigate('?tab=overview', shallow: true); }}>Overview</button>
            <button onClick={() => { $active = 'reviews'; navigate('?tab=reviews', shallow: true); }}>Reviews</button>
            <p>Showing: {$active}</p>
        </section>
    );
}
```

### Opting Links Out & Loading Indicator
- Add `data-reload`, `target="_blank"`, `download`, or `rel="external"` to any `<a>` tag to force a full page load.
- While an SPA navigation is in flight, Lyn sets `html[data-lyn-loading]` so you can style a top progress bar in CSS.
- Browser JS can listen for `lyn:navigate` (cancelable), `lyn:popstate` (cancelable), and `lyn:navigated` events on `document`.

# Lyn in Laravel

Lyn components sit next to Blade: Blade (or a controller) renders the page, and `.lyn` components render
the parts that need to be interactive. Or let Lyn render whole pages: components in `resources/lyn/Pages`
become routes (see [Pages](#pages)). Server functions run inside Laravel with the session, `auth()`,
validation, Gates and Eloquent available.

## Install

Install Lyn from Packagist:

```bash
composer require lynjsx/lyn-php
```

If the app has the package under its old name, `composer remove lyn-framework/lyn` first.

To work against a local checkout instead, use a path repository:
`composer config repositories.lyn path ../lyn-php` and `composer require lynjsx/lyn-php:@dev`.

Laravel discovers the service provider. To change the defaults, publish the config:

```bash
php artisan vendor:publish --tag=lyn-config
```

## Components

Components live in `resources/lyn`, and the namespace follows the folder from `App\Ui`:

```bash
php artisan make:lyn Cart/CartPanel --island
```

creates `resources/lyn/Cart/CartPanel.lyn` declaring `namespace App\Ui\Cart;`.

```php
<?php
// resources/lyn/Cart/CartPanel.lyn
namespace App\Ui\Cart;

use App\Models\Order;
use function App\Ui\Design\Card;

function CartPanel(array $items): mixed
{
    $message = state('');
    return (
        <Card title="Your cart">
            <ul>{array_map(fn($i) => <li>{$i['name']}</li>, $items)}</ul>
            <button onClick={() => $message = place_order(array_column($items, 'id'))}>Order</button>
            <p>{$message}</p>
        </Card>
    );
}

// Runs on the server, because the handler above calls it.
function place_order(array $ids): string
{
    $user = auth()->user() ?? throw new \Illuminate\Auth\AuthenticationException();
    $order = Order::placeFor($user, $ids);
    return "Order #{$order->id} placed";
}
```

## Using components in Blade

```blade
<x-layout>
    @lyn('CartPanel', ['items' => $items])
</x-layout>
```

The name is the full one (`App\Ui\Cart\CartPanel`), or the short one when only one component has it. From PHP
code, `lyn('CartPanel', [...])` returns an `HtmlString`.

When a page renders an interactive component, the script tags are added before `</body>`. To place them
yourself, set `assets.inject` to `false` and put `@lynScripts` at the end of your layout. The tags get the
CSP nonce from `Vite::useCspNonce()` if you use one.

## Pages

Components in `resources/lyn/Pages` are pages, with URLs from their files (`Pages/Index.lyn` is `/`,
`Pages/Blog/Post.lyn` with `Post(string $slug)` is `/blog/post/{slug}`) or from `#[Route('/blog/{slug}')]`.
`Layout.lyn` wraps the pages of its folder, and `NotFound.lyn` handles unknown URLs. The rules are in the
[Pages and navigation](pages.md).

```php
<?php
// resources/lyn/Pages/Orders/Show.lyn
namespace App\Ui\Pages\Orders;

use App\Models\Order;
use Lyn\Page;
use Lyn\Route;

#[Route('/orders/{id}')]
function Show(int $id): mixed
{
    $order = Order::find($id) ?? Page::notFound();
    if (auth()->user()?->cannot('view', $order)) {
        Page::redirect('/login');
    }
    Page::title("Order #{$order->id}");
    return <h1>Order #{$order->id}</h1>;
}
```

- **Every page is a Laravel route** (`GET`/`HEAD`), so `php artisan route:list` shows it. Pages run behind
  `pages.middleware` (`web`: session, `auth()`, CSRF), and the page component can use anything a controller can.
  Add `auth` to the middleware to require a signed-in user on every page, or check in the page as above.
- **Your own routes win.** A route in `routes/web.php` for the same URL replaces the page; `NotFound.lyn`
  is registered with `Route::fallback()`, which your own fallback route replaces too. An `abort(404)` elsewhere
  in the app still shows Laravel's error page.
- **Route caching:** after `php artisan route:cache` (part of `optimize`), a new page appears once you cache
  again. In development, don't cache routes.
- **Navigation** is `spa` by default: the first visit is server-rendered, then links swap pages in place and
  layouts keep their state. Set `pages.navigation` to `ssr` for plain page loads. Laravel pages that aren't
  Lyn pages (Blade views, Livewire) are always opened with a full page load.
- The document's `<html lang>` is the app locale, and `<meta name="csrf-token">` is included so server
  functions called from pages pass CSRF checks.

## JSON endpoints

`#[Route('/api/v1/loans/{id}')]` on a plain function makes it a [JSON endpoint](endpoints.md), and
`#[Route('/api/v1/loans', method: 'POST')]` one for another method. Each is a Laravel route of its own behind
`api.middleware` (`['api']`: no session, no CSRF; add `auth:sanctum` for tokens, or use `['web']` for the
signed-in user's session, which then needs `X-CSRF-TOKEN` on writes). `abort()`, validation errors,
`authorize()` and missing models become 4xx responses with `{"error": ...}`.

## Context

Set values every component can read without props, in a service provider's `boot()`:

```php
use Lyn\Context;

Context::define('user', fn () => auth()->user()?->only(['id', 'name']));
Context::define('cart', fn () => session('cart', []));
```

`Context::get('user')` reads it on the server. `$cart = context('cart', [])` in components also makes it state
shared by every island on the page. Definitions are computed once per request, and the values are cleared
after each request (Octane included). Laravel's own `Context` facade is unrelated: import `Lyn\Context`.

## Hot reloading

With `APP_ENV=local` and `APP_DEBUG=true`, open pages watch `resources/lyn`, `resources/views` and the
stylesheets in `public/`. Lyn pages update in place and keep their islands' state; Blade pages with islands
reload. Set `LYN_HMR=false` to turn it off, or `LYN_HMR=true` to force it on. It works with
`php artisan serve` and Herd/Valet.

Pages poll for changes twice a second. To have changes pushed the moment you save, install the `lyn-hmr`
binary (`php vendor/bin/lyn hmr install`, for macOS, Linux or Windows) and serve with:

```bash
php artisan lyn:serve                                  # php artisan serve, with pushed updates, on :8000
php artisan lyn:serve --port=8080 --host=0.0.0.0
php artisan lyn:serve --upstream=http://myapp.test     # in front of Herd, Valet, nginx or Sail
```

The binary takes the port, streams changes to open pages, and passes every other request to Laravel with the
original `Host` header. Browse to the `lyn:serve` address. Without the binary, `lyn:serve` runs
`php artisan serve` and pages poll.

## Server functions

Every function a handler calls, or markup calls on the server, is a public endpoint: anyone who can load your
pages can call it with any arguments. Treat it like a controller action.

- **The route** is `POST /_lyn/rpc` behind the `web` middleware group, so the session, `auth()` and CSRF
  protection apply. The browser sends the CSRF token from `<meta name="csrf-token">` or Laravel's
  `XSRF-TOKEN` cookie. To require a signed-in user for every server function, set `rpc.middleware` to
  `['web', 'auth']`.
- **Authorize** inside the function: `Gate::authorize('update', $post)` or `auth()->user()->can(...)`.
- **Validate** with Laravel's validator. A `ValidationException` reaches the browser as status 422 with the
  first message, and the field errors in `$e->data['errors']`:

  ```php
  function register_user(string $email): string
  {
      validator(['email' => $email], ['email' => 'required|email|unique:users'])->validate();
      // ...
  }

  // in the component
  <form onSubmit={(e) => {
      e.preventDefault();
      try {
          $done = register_user($email);
          $errors = [];
      } catch (\Throwable $ex) {
          $errors = $ex->data['errors'] ?? ['email' => [$ex->getMessage()]];
      }
  }}>
  ```

- **Exceptions** map to the status the user should see:

  | Thrown | Browser gets |
  | --- | --- |
  | `ValidationException` | 422, the message, `data.errors` |
  | `AuthenticationException` | 401 "Unauthenticated." |
  | `AuthorizationException` (`Gate::authorize`) | 403, or the status the policy response gives |
  | `ModelNotFoundException` (`findOrFail`) | 404 "Not found." (the model and id are not revealed) |
  | `abort(4xx)` | that status |
  | `Lyn\Runtime\RpcError` | its status and message |
  | anything else | 500 "Server function ... failed"; the exception goes to `report()` |

  With `APP_DEBUG=true` (or `LYN_DEBUG=true`) the real message of a 500 is sent too. Never in production.

- **Parameter types are enforced** before the call: `int`, `float`, `string`, `bool`, `array`, nullable and union
  types of these. `php artisan lyn:check` reports a server function whose parameter the browser can't send
  (a model, a `Carbon`), with the handler that calls it. Pass ids and look the model up.

`php artisan lyn:list` shows every server function with the handlers that call it. A lowercase function
that no handler calls is never reachable over HTTP.

## Deploying

```bash
php artisan lyn:cache     # on Laravel 11.27+, php artisan optimize runs it too
```

compiles every component and freezes the cache in `storage/framework/lyn`: requests no longer check the
source files for changes. `php artisan lyn:clear` (or `optimize:clear`) undoes it. Without a frozen cache,
Lyn checks for changed files on requests that render components or call server functions, which is what
you want in development. Changed files and the files that use them are recompiled; the rest come from the
cache.

In CI, fail the build on any compile problem, as annotations on the pull request:

```bash
php artisan lyn:check --format=github
```

## Octane, RoadRunner, Swoole

The per-request state (which components rendered, whether scripts were added) is reset at the start of each
request by the package's middleware, and who `Lyn\Auth` takes the visitor for at the end of each, so long-running
workers are fine. Compiled components are plain PHP
functions loaded once per worker; after a deploy, restart the workers (`php artisan octane:reload`) as you
would for any PHP code change.

## Folders and namespaces

`config/lyn.php` maps folders to namespaces:

```php
'sources' => [
    resource_path('lyn') => 'App\\Ui',
    base_path('modules/Billing/ui') => 'Billing\\Ui',
],
```

Editors and the standalone `vendor/bin/lyn` CLI find `resources/lyn` => `App\Ui` on their own. If you
change the folders, put them in a `lyn.json` at the app root instead; when that file exists, the Laravel
package, editors and the CLI all read it:

```json
{
    "sources": {
        "resources/lyn": "App\\Ui",
        "modules/Billing/ui": "Billing\\Ui"
    },
    "cache": "storage/framework/lyn",
    "pages": "resources/lyn/Pages",
    "navigation": "spa"
}
```

With a `lyn.json`, its `pages` and `navigation` are used instead of the `pages.folder` and
`pages.navigation` settings.

## Configuration reference

| Key | Default | |
| --- | --- | --- |
| `sources` | `resources/lyn` => `App\Ui` | Folders and the namespace each maps to (`null`: no namespace rule) |
| `cache` | `storage/framework/lyn` | Compiled PHP and the manifest |
| `watch` | `env('LYN_WATCH')` | `null`: check sources for changes until `lyn:cache` |
| `pages.enabled` | `true` | Register pages and JSON endpoints as routes |
| `pages.folder` | `null` | The pages folder; `null`: `resources/lyn/Pages` if it exists; `false`: none |
| `pages.navigation` | `'spa'` | `'spa'`: links swap pages in place; `'ssr'`: full page loads |
| `pages.middleware` | `['web']` | Middleware for every page |
| `api.middleware` | `['api']` | Middleware for every JSON endpoint |
| `hmr` | `env('LYN_HMR')` | Hot reloading; `null`: on in a local environment with debug on |
| `rpc.path` | `/_lyn/rpc` | Where handlers call server functions |
| `rpc.middleware` | `['web']` | Middleware for server function calls |
| `rpc.debug` | `LYN_DEBUG`, else `APP_DEBUG` | Send exception messages to the browser |
| `assets.path` | `/_lyn/lyn.js` | Where the browser runtime is served, with `?part=nav` and `?part=hmr` (versioned, cached for a year) |
| `assets.inline` | `false` | Inline the runtime in the page instead |
| `assets.inject` | `true` | Add the scripts to HTML responses automatically |
| `assets.debug` | `LYN_DEBUG`, else `APP_DEBUG` | Components' code readable, with source maps to the `.lyn` files ([debugging](php-in-the-browser.md#debugging-in-the-browser)). Never in production |

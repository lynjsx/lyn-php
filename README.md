# Lyn

**Reclaiming Old Glory of PHP.** A zero-dependency full-stack PHP 8.2+ framework for interactive web apps — no JavaScript framework, no bundler, and **no Node.js required**.

Write reactive UI components as typed PHP functions with JSX-style markup (`.lyn`), zero `async`/`await` (server RPCs auto-await and `call()` tracks external requests & file upload `$progress`), realtime `live()` database subscriptions (DB, APCu, Redis Streams/PubSub, Mercure, SSE), durable background job queues with live progress tracking, multipart uploads & S3/R2 storage, Mailer, Cron Scheduler, OAuth 2.0 PKCE, `--split` microservices, ActiveRecord ORM, a built-in LSP 3.17 server (`lyn lsp`), headless E2E testing (`AppTester` & `BrowserSession`), an auto-discovered Application Admin Console (`/_lyn/admin`) with CSV Import & Granular RBAC Permission Objects, and **Lyn Studio**.

- **LynJSX Ecosystem Umbrella**: https://lynjsx.com (Lyn PHP, Lyn Ruby, Lyn Go, Lyn Perl, Lyn Python, Lyn Java)
- **Website & Docs**: https://lynjsx.com/php · https://lynjsx.com/php/docs · https://lynjsx.com/php/docs/snippets · [llms.txt](llms.txt) (https://lynjsx.com/php/llms.txt)
- **Packagist**: `composer require lynjsx/lyn-php`
- **VS Code Extension**: [lyn-framework.lyn-vscode](https://marketplace.visualstudio.com/items?itemName=lyn-framework.lyn-vscode)
- **Community Components**: https://github.com/lynjsx/php-components

```php
<?php

function add_to_cart(string $sku, int $qty): int
{
    $_SESSION['cart'][$sku] = ($_SESSION['cart'][$sku] ?? 0) + $qty;
    return array_sum($_SESSION['cart']);
}

function ProductCard(string $sku, string $name, float $price): mixed
{
    $qty = state(1);
    $inCart = state(0);

    return (
        <article>
            <h2>{$name}</h2>
            <p>{$qty} × {number_format($price, 2)} = <b>{number_format($qty * $price, 2)}</b></p>
            <button onClick={() => $qty = max(1, $qty - 1)}>−</button>
            <button onClick={() => $qty++}>+</button>
            <button onClick={() => $inCart = add_to_cart($sku, $qty)}>Add to cart</button>
            {$inCart > 0 ? <p>{$inCart} in your cart</p> : null}
        </article>
    );
}
```

That's the whole model:

- **Finished HTML on first paint.** `ProductCard` renders on the server, so search engines and slow networks see everything immediately.
- **Zero JS on static pages.** Static components ship 0 bytes of JavaScript. Interactive components compile only the ~80 PHP functions they actually call into a tiny tree-shaken runtime.
- **Direct Server Functions (RPC).** Calling a PHP function from an event handler automatically runs it on the server with typed argument validation, CSRF protection, and `#[Auth]` / `#[RateLimit]` guards.

---

## Quickstart

Requires **PHP 8.2+** with `pdo_sqlite`, and Composer (zero Composer dependencies). Node.js is not needed.

```bash
sudo apt install php-cli php-sqlite3 php-mbstring php-xml php-curl composer unzip   # Ubuntu 24.04, Debian 12 and later
brew install php composer                                                         # macOS
```

```bash
# Install via Composer
composer require lynjsx/lyn-php

# Scaffold a new project (presets: default full-stack, --minimal, --api, --saas)
vendor/bin/lyn new my-app
cd my-app
composer install

# Start the dev server with hot reload & Lyn Studio
vendor/bin/lyn serve
```

Open http://127.0.0.1:8080 (make your account at `/register`) and http://127.0.0.1:8080/_lyn/studio.

An app that has `lyn-framework/lyn`, the package's old name: `composer remove lyn-framework/lyn`, then
`composer require lynjsx/lyn-php`. Not both: Composer would take an old version of the new one.

---

## Key Features

### Frontend & Reactivity
- **Reactive `.lyn` Components & Zero `async`/`await`**: `state()`, shared `context()` across islands (with `serverOnly`/`allow`/`guard`/`strict` policies), local handler functions (`function inc(): void`), HTML5 Drag-and-Drop events, and ~80 PHP built-ins compiled to JS.
- **Reactive `call()` Wrapper**: `[$data, $status, $error, $loading, $run, $progress, $errorData, $code] = call(...)` for external REST APIs, multipart `File`/`Blob` uploads with live 0–100% `$progress`, browser Promise APIs, or server functions — with a failed call's data (`$errorData`), the last response's HTTP status (`$code`), race protection and automatic abort on unmount.
- **Two File Extensions**: name source files `.lyn` or `.lphp`, or mix both in one project (`lyn new app --ext=lphp`).
- **File-Based Pages & SPA Navigation**: `Pages/Products/Show.lyn` → `/products/show/{slug}`, nested `Layout.lyn`, `NotFound.lyn`, `#[Route]`, reactive `Lyn\Page::title()` / `Page::meta()` / `Page::path()`, shallow URL updates with full Back/Forward history (`lyn:popstate`), and seamless SPA swaps.
- **Z-Index Layer Manager**: semantic stacking layers (`z_index()`, `z_index_next()`, `z_index_release()`) with SSR + browser parity.
- **Hot Reloading & Built-in LSP 3.17 (`lyn lsp`)**: saved files update open pages in place (~90 ms) while preserving state, with full diagnostics, hover, completions, document symbols, and go-to-definition across VS Code, Neovim, Zed, Helix, and PhpStorm.

### Realtime, Queues, Scheduler & Microservices
- **Scale-Out Realtime `live()` Subscriptions**: write `$orders = live(list_orders());` or `$order = live(get_order($id));` with zero manual channel strings — Lyn auto-tracks queried DB tables & row IDs during SSR, enforces deny-by-default `Live::channel()` auth, and scales from single-node APCu + ETag `304` + native SSE (`?stream=1`) to multi-server **Redis** (`Live::useRedis()`) and **Mercure** (`Live::useMercure()`) hubs.
- **Durable Job Queue & Live UI Progress**: database-backed `dispatch()` / `Lyn\Queue\Queue` with atomic claiming, priority queues, delayed jobs, `uniqueKey` deduplication, crash-safe worker leases, exponential backoff, dead-letter recovery, `$job->progress()` / `job_progress()` live-streamed straight into UI, and CLI workers (`lyn queue:work|status|failed|retry`).
- **Scheduled Cron Runner**: fluent `Schedule::call()` / `Schedule::job()` / `Schedule::command()` with 5-field cron expressions, overlap locks, and `lyn schedule:list|run|work`.
- **Microservices `--split` Mode**: annotate heavy server functions with `#[Service('billing')]` and run `lyn serve --split --replicas 2` (or `lyn split:plan` for production) to offload load from your primary instance with HMAC-signed JWT propagation, round-robin load balancing, automatic failover, and isolated worker authentication.

### Full-Stack Backend & Testing (Zero Dependencies)
- **Database, Migrations & ORM**: lazy `Db::register()`, SQLite/MySQL/PostgreSQL/SQL Server, race-safe `Db::transaction(..., immediate: true)` + `lockForUpdate()`, Schema Builder, `Migrator`, and ActiveRecord `Model` (`$fillable`, `$hidden`, `$casts`, soft deletes, and N+1-free `with()` eager loading).
- **Multipart File Uploads & Local / S3 Storage**: `UploadedFile` endpoint injection with MIME/size/image validation, `Storage::disk('local')` (HMAC signed temporary URLs), and pure-PHP AWS SigV4 `S3Disk` for Amazon S3, Cloudflare R2, and MinIO.
- **Mail & Notifications**: `Mailer` with SMTP (STARTTLS/SSL + AUTH PLAIN/LOGIN), HTTP API drivers (Resend, Postmark, Mailgun), `.lyn` component HTML email rendering, queued delivery (`Mailer::queue()`), and `Mailer::fake()` test assertions.
- **Auth, OAuth 2.0 PKCE, Granular RBAC, Validation & Middleware**: `validate()` (structured HTTP 422), encrypted `Session` + CSRF, `Auth::attempt()` / `Auth::issueToken()` / `Auth::defineGate()`, zero-dependency `OAuth` (GitHub, Google, Discord, Microsoft, custom OIDC with PKCE S256), `#[Auth]`, `#[RateLimit]`, `#[Middleware]`, `SecurityHeaders`, `Cors`, plus **Granular RBAC Permission Objects** auto-discovered from `<div permission="key">`, `<Component permission="key" />`, `#[Permission]`, and `isAllowed()` / `is_allowed()` (enforced identically in SSR and browser JS without leaking `permission=` into HTML).
- **Application Admin Console (`/_lyn/admin`)**: enable `$app->admin()` to auto-discover `#[Admin]` endpoints and RPCs into grouped tabbed workspaces with 9 typed renderers (`table`, `stats`, `chart`, `log`, `detail`, `form`, `import` CSV, `action`, `custom`), built-in Login + Localhost Quick Admin Sign-In, fixed bottom Documentation dock, and live RBAC Roles, User Groups, Permission Objects catalog, and Effective Access Inspector.
- **Cache**: `Cache::remember('fx:usd', 300, fn () => fetch_rates())` with files (no setup), APCu, Redis or Laravel's cache ([docs](docs/cache.md)).
- **Built-in HTTP & Headless Browser E2E Testing**: `AppTester` (`actingAs()`, `rpc()`, `postMultipart()`, fluent assertions) and `BrowserSession` (Lyn's browser runtime in Node, without a browser to install: click, type, drag-and-drop, history `back()`, zero-console-error assertions).
- **Lyn Studio (`/_lyn/studio`)**: built-in dev dashboard with Overview & `.env` redaction, Routes & RPC Playground, Account Impersonation, Middleware Audit Matrix, Database Browser & SQL Runner, Migrations, Queue & Jobs Monitor, Activity (Live Hub, Schedules with Run now, Sent Mail), Online Component Explorer, CRUD Generator, live Request & SQL Profiler, and `lyn check` Diagnostics.
- **Standalone or Laravel**: run standalone via a 3-line `public/index.php` or drop components into Laravel Blade with `@lyn(...)`.

---

## Full-Stack Showcase Apps (Zero Custom JS)

Explore production-grade reference apps built 100% in `.lyn` + PHP inside `examples/`:
- **`examples/kanban` (SprintFlow)**: Advanced Project Management & HTML5 Drag-and-Drop Kanban board with cross-column & card-over-card reordering, WIP alerts, live `call()` multipart attachments (`$progress`), checklists, sprints/backlog DnD, durable Queue auto-balancer & CSV export, queued Mailer digests, Cron schedules, and `/_lyn/admin` (CSV import + Granular RBAC Permission Objects).
- **`examples/roster` (ShiftGrid)**: Hospital Employee Shift Roster Management & Scheduling with week/department/role filters, full Back/Forward browser history, drag/swap approvals, conflict detection, and live updates.
- **`examples/coop` & `examples/site`**: Multi-page community portal, JSON API, and storefront examples.

---

## Documentation

Read the full guides at **https://lynjsx.com/php/docs** or directly in `docs/`:

- [Common Snippets & Cookbook](docs/snippets.md)
- [CLI & Scaffolding](docs/cli.md)
- [Components, State & Server Functions](docs/components.md)
- [Pages, Layouts & Navigation](docs/pages.md)
- [Shared Context & Global State](docs/context.md)
- [PHP in the Browser](docs/php-in-the-browser.md)
- [JSON Endpoints](docs/endpoints.md)
- [Database, Migrations & ORM](docs/database.md)
- [Multipart File Uploads & Storage](docs/uploads-and-storage.md)
- [Mail & Notifications](docs/mail.md)
- [Durable Job Queue & Progress](docs/queue.md)
- [Scheduled Tasks & Cron](docs/schedule.md)
- [Realtime `live()` Subscriptions](docs/live.md)
- [Microservices & `--split` Mode](docs/microservices.md)
- [Auth, OAuth 2.0, Validation & Middleware](docs/auth-and-middleware.md)
- [Testing & Headless Browser E2E](docs/testing.md)
- [Editor Support & LSP (`lyn lsp`)](docs/editors.md)
- [Lyn Studio & Dev Error Page](docs/studio.md)
- [Admin Console (`/_lyn/admin`) & Granular RBAC](docs/admin.md)
- [Contributing to Lyn Components](docs/contributing-components.md)
- [Lyn in Laravel](docs/laravel.md)

Lyn is MIT licensed.

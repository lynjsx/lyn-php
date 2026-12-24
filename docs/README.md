# Lyn documentation

Live site & documentation: [lynjsx.com/php](https://lynjsx.com/php/docs).

## Start here

- [Getting started](getting-started.md): try the examples, then build a first page.
- [Common Snippets & Cookbook](snippets.md): copy-paste recipes for forms, auth, transactions, ORM, `live()`, queues, `--split`, context, z-index, and JSON APIs.
- [Components, state and server functions](components.md): the rules, local handlers, and what runs where.
- [PHP in the browser](php-in-the-browser.md): which PHP runs in the browser, and how it keeps PHP's behaviour.

## Building apps

- [Pages and navigation](pages.md): file-based URLs, `#[Route]`, nested layouts, SSR then SPA.
- [JSON endpoints](endpoints.md): `#[Route]` on a function, for mobile apps, partners and scripts.
- [Database, Migrations & ORM](database.md): lazy `Db::register()`, hardened `Query` builder, `BEGIN IMMEDIATE`, `Schema`, `Migrator`, and `Model` ORM with N+1-free eager loading.
- [Cache](cache.md): `Cache::remember()`, files, APCu, Redis or Laravel's cache, counters.
- [Durable Job Queue & Progress](queue.md): `dispatch()`, `Queue`, `$job->progress()`, `job_progress()`, CLI workers, and Studio Queue Monitor.
- [Realtime `live()` Subscriptions](live.md): 1-arg `live(list_orders())`, row-scoped channels, APCu fast path, ETag `304`, `BroadcastChannel`, Redis/Mercure transports, and SSE Push.
- [File Uploads, Progress & Cloud Storage](uploads-and-storage.md): `UploadedFile`, `multipart/form-data` endpoints, reactive `call()` `$progress` (0–100%), `LocalDisk`, and AWS SigV4 `S3Disk` (S3/R2/MinIO).
- [Mail & Notifications](mail.md): SMTP (STARTTLS/SSL), Resend/Postmark/Mailgun APIs, `.lyn` component HTML emails, durable `Queue` delivery, and `Mailer::fake()`.
- [Scheduled Tasks (Cron Runner)](schedule.md): `Lyn\Schedule\Schedule`, 5-field cron evaluator, `withoutOverlapping()` atomic locks, and `lyn schedule:run` / `schedule:work`.
- [Testing & Headless Browser E2E Harness](testing.md): `AppTester`, `TestResponse`, multipart upload/RPC/live assertions, and headless `BrowserSession` DOM testing.
- [Microservices & `--split` Mode](microservices.md): `#[Service]`, `lyn serve --split --replicas 2`, `lyn split:plan`, round-robin failover, and isolated workers.
- [Config, Validation, Auth, OAuth & Middleware](auth-and-middleware.md): `.env`, `validate()`, `Session`, `#[Auth]`, `OAuth` (PKCE S256 for GitHub/Google/Discord/Microsoft), `#[RateLimit]`, `#[Middleware]`, `SecurityHeaders`, `Cors`, plus Granular RBAC Permission Objects.
- [Admin Console (`/_lyn/admin`) & Granular RBAC](admin.md): auto-discovered `#[Admin]` tabbed workspaces, 9 typed renderers (including interactive CSV Import), built-in login + localhost Quick Sign-In, fixed sidebar documentation, Permission Objects (`<div permission="key">`, `#[Permission]`, `isAllowed`/`is_allowed`), Roles, User Groups, and Effective Access Inspector.
- [Lyn Studio & Dev Error Page](studio.md): `/_lyn/studio` management UI (RPC playground, Account Impersonation, Queue Monitor, Live Hub, Schedules, Sent Mail, Online Component Explorer, Middleware matrix, DB/Migrations, SQL profiler, Diagnostics).
- [Studio and Admin API](studio-api.md): the shared pages in `src/Dev/ui/` and the API contract every Lyn port implements to serve them.
- [Context](context.md): server-side values with access policies, and `context()` reactive state shared across islands.
- [Project structure and lyn.json](project-structure.md): the layout and `lyn.json` keys every Lyn port shares, what `lyn new` writes, upgrading.
- [Projects: many files, many people](projects.md): `lyn.json`, namespaces, cross-file checks.
- [Lyn for large teams](teams.md): folder ownership, reviewing server functions, CI.
- [Hot reloading](hot-reloading.md): updates that keep state, the `lyn-hmr` binary, and how fast it is.

## Running it

- [Lyn in Laravel](laravel.md): Blade, pages as routes, middleware, validation, configuration.
- [Running Lyn without a framework](standalone.md): your own `index.php`, and keeping server functions safe.
- [The `lyn` command](cli.md): `new`, `check`, `list`, `serve`, `migrate`, `make`, `make:model`, `make:migration`, `build`, `cache`, `compile`, `hmr`.

## Reference

- [Limits](limits.md): what Lyn doesn't do yet.
- [Editor support & LSP Server](editors.md): where the editor plugins live, and `lyn lsp` (LSP 3.17).
- [DevTools extension](../devtools/README.md): a Lyn panel in the browser's DevTools, with a page's components, their state, server calls and errors.
- [Benchmarks](../bench/README.md): the same page in Lyn, Blade and Livewire.
- [Contributing](contributing.md): running the tests.
- [Contributing to Lyn Components](contributing-components.md): packaging, documenting, and publishing UI components to `lynjsx/php-components`.

# CLI & Scaffolding (`lyn`)

Every command works against a Lyn project (`lyn.json` in the current directory or passed as `[target]`) or a single `.lyn` file. Both `--flag=value` and `--flag value` styles are supported. An unknown command or option is refused, and so is a command
in a folder without an app (no `lyn.json` there or above).

## Command Reference

| Command | Description |
| --- | --- |
| `lyn new <dir> [--minimal\|--api\|--saas] [--ext=lphp]` | Scaffold a new Lyn application with chosen starter preset; `--ext=lphp` names its source files `.lphp` instead of `.lyn` |
| `lyn serve [target] [--port 8080] [--split] [--replicas N] [--worker-ports 4610-4619] [--service name]` | Start the dev server (hot reload + Lyn Studio + optional microservice split) |
| `lyn check [target] [--format=text\|github\|json]` | Static-check every `.lyn` file for compile, type, and route problems (CI-ready) |
| `lyn list [target] [--json]` | List pages, JSON endpoints, components, and server functions (with why a function runs on the server, when markup calls it) |
| `lyn version` (or `--version`, `-V`) | Show the version of Lyn |
| `lyn migrate [target]` | Run pending database migrations |
| `lyn migrate:status [target]` | Show applied and pending migrations |
| `lyn migrate:rollback [target] [--steps 1]` | Roll back the last migration batch(es) |
| `lyn queue:work [target] [--queue default] [--stop-when-empty]` | Run a durable background job worker |
| `lyn queue:status [target]` | Show pending, delayed, reserved, and failed job counts |
| `lyn queue:failed [target]` | List dead-lettered failed jobs |
| `lyn queue:retry <id\|all>` | Re-queue a failed job or all failed jobs |
| `lyn schedule:list [target]` | List scheduled cron tasks and their next run time |
| `lyn schedule:run [target]` | Execute all due scheduled tasks once (invoke from system cron every minute) |
| `lyn schedule:work [target]` | Run the scheduled task loop continuously in the foreground |
| `lyn split:plan [target] [--port 8080] [--replicas 1]` | Generate worker commands & `LYN_SPLIT_SERVICES` env for production microservices |
| `lyn lsp [target]` | Start the built-in stdio Language Server Protocol (LSP 3.17) server for Neovim, Zed, Helix, PhpStorm, and VS Code |
| `lyn make:page <Folder/Name> [target]` | Generate a page: `make:page Reports/Monthly` is `/reports/monthly` |
| `lyn make:component <Folder/Name> [target] [--island]` | Generate a component in the components folder (`lyn make` counts from the first source folder) |
| `lyn make:model <Name> [target] [--migration]` | Generate an ActiveRecord ORM model (and optional migration) |
| `lyn make:crud <Model> [target] [--fields=name:string,...] [--virtual] [--public] [--force]` | Generate a full-stack CRUD page (DataTable or VirtualList), and the migration when there is no table yet. The page asks for a sign-in (`--auth` says the same); `--public` opens it to everybody. For the users table it is for accounts with the role `admin`. Types: string, text, int, integer, float, number, bool, boolean, email; `:nullable` after one makes it optional. Columns that hold secrets (`password_hash`, `remember_token`) or decide who may do what (`role`, `is_admin`) are left out, unless `--fields` names them |
| `lyn make:migration <name> [target]` | Create a migration file. Its name begins with the time in UTC, or a second after the newest one there, so migrations run in the order in which they were made |
| `lyn ui:list \| ui:add <Name>\|--all \| ui:export \| ui:install` | Manage built-in & shareable `.lyn` UI components |
| `lyn cache [target]` / `lyn clear [target]` | Precompile & freeze the production cache, or delete the compiled files. When the cache folder holds something of the app (`"cache": "."` or `"ui"`), `clear` deletes nothing and exits with 1 |
| `lyn compile <file.lyn> [--out-php=...] [--out-js=...]` | Inspect compiled PHP and JS for a single `.lyn` file |
| `lyn build [target] [--out dist] [--root=App]` | One component as static HTML + JS (no PHP server). An app with pages is deployed with `lyn cache` and `lyn migrate`, see below |
| `lyn hmr [install]` | Check or install the `lyn-hmr` push hot-reload binary |

---

## Starter Presets (`lyn new`)

Pick the right starting point for your project:

```bash
vendor/bin/lyn new my-app && cd my-app && composer install && vendor/bin/lyn serve
# or in a folder where `composer require lynjsx/lyn-php` ran first:
vendor/bin/lyn new . && vendor/bin/lyn serve
```

No account is made in advance: sign up at `/register`. `lyn new` goes into a new or empty folder, or one with only what
Composer and Git put there.

```bash
# Default full-stack app (SQLite, migrations, sign-up and sign-in, Validation, Dashboard, Lyn Studio)
vendor/bin/lyn new my-app

# Ultra-lean static/interactive site (0 DB, minimal footprint)
vendor/bin/lyn new my-site --minimal

# JSON REST API starter (health check, rate limiting, CRUD endpoints: /api/items, open to everybody until you guard them)
vendor/bin/lyn new my-api --api

# SaaS starter (the default app with /projects, of which everybody sees their own, and /settings)
vendor/bin/lyn new my-saas --saas
```

Every preset writes the standard layout shared by all Lyn ports (`lyn.json` with every key, `.env`,
`ui/pages`, `ui/components`, `public/`, `database/migrations/`, `app/boot.php`): see
[Project structure and lyn.json](project-structure.md). `lyn serve` listens on `"port"` from lyn.json unless
`--port` is given; `lyn migrate` and `lyn make:migration` use `"migrations"`; `lyn ui:add` uses `"components"`.

---

## Development Server & `--split` Microservices

```bash
# Standard dev server with hot reload + Lyn Studio at /_lyn/studio
vendor/bin/lyn serve --port 8080

# Custom host/port (e.g. LAN testing)
vendor/bin/lyn serve --host 0.0.0.0 --port 8989

# Disable hot reload or force polling instead of push HMR
vendor/bin/lyn serve --no-hot
vendor/bin/lyn serve --poll

# Auto-spawn isolated workers for every #[Service('...')] function
vendor/bin/lyn serve --split --replicas 2 --port 8080

# Run a single isolated microservice node
vendor/bin/lyn serve --service billing --port 8081
```

---

## Generators & CRUD Scaffolding

```bash
# Create an interactive island component
vendor/bin/lyn make:component SearchBar --island

# Create a page, /reports/monthly
vendor/bin/lyn make:page Reports/Monthly

# Create a Model + matching migration
vendor/bin/lyn make:model Invoice --migration

# Generate a full-stack CRUD page with its migration, for signed-in people and with virtualized scrolling
vendor/bin/lyn make:crud Task --fields="title:string,priority:int,done:bool" --virtual
vendor/bin/lyn migrate

# Install built-in UI components or share custom bundles
vendor/bin/lyn ui:list
vendor/bin/lyn ui:add DataTable
vendor/bin/lyn ui:export ui/components/DataTable.lyn
vendor/bin/lyn ui:install DataTable.lyn-ui.json
```

---

## Scheduled Tasks & Language Server (`lyn lsp`)

```bash
# Inspect registered cron tasks and next run timestamps
vendor/bin/lyn schedule:list

# Run due tasks once (add `* * * * * php vendor/bin/lyn schedule:run` to crontab)
vendor/bin/lyn schedule:run

# Run the scheduler continuously in development or containers
vendor/bin/lyn schedule:work

# Start the built-in stdio LSP 3.17 server for any LSP-capable editor
vendor/bin/lyn lsp
```

See [Scheduled Tasks & Cron](schedule.md) and [Editor Support & LSP](editors.md) for full details.

---

## CI Checks & Production Deployment

Add `lyn check` to your GitHub Actions workflow to catch compile, type, and route collisions on every pull request:

```yaml
- name: Check Lyn templates & routes
  run: vendor/bin/lyn check --format=github
```

Before starting PHP-FPM or your production workers, precompile and freeze the cache so production requests never scan `.lyn` source directories:

```bash
# Production build step
vendor/bin/lyn clear
vendor/bin/lyn cache
vendor/bin/lyn migrate
```

An app made by `lyn new` runs its migrations by itself when it is served while you develop; a command such as `migrate:status`
or `migrate:rollback` only does what it says. In production the app leaves them to this step, and opens the database at the first query: a page that asks nothing of the database doesn't wait for it.

An app that runs from the cache of `lyn cache` is in production unless `APP_ENV` (or `LYN_ENV`) says something else, so it
shows no exception to visitors when `.env` was left out. Set `APP_KEY` there too: without one of 32 bytes or more, production
refuses to sign tokens and links.

> Note: `lyn build` produces a static HTML/JS bundle with no PHP backend. If any event handler calls a server function, `build` prints a warning because RPC calls require a running PHP endpoint.

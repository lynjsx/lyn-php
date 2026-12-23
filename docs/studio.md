# Lyn Studio & Dev Error Page

**Lyn Studio** is a built-in, zero-dependency developer management UI served at `/_lyn/studio` whenever you run `lyn serve` (or enable `$app->hot()`). It includes a dark/light theme toggle, syntax-highlighted code inspection, and live project telemetry.

```bash
vendor/bin/lyn serve
# App:           http://127.0.0.1:8080
# Lyn Studio UI: http://127.0.0.1:8080/_lyn/studio
```

---

## Sections in Lyn Studio

### The top bar
The section tabs sit in the top bar. When the window is narrower than 960px they fold into a **Sections ▾** menu at the left. The signed-in user and Refresh stay on the bar; the database status, the theme switch, **Admin console ↗** and **Open the app ↗** are in the **⋯** menu. Esc or a click outside closes a menu.

### 1. Overview & Environment
- Live counts of **Components** (interactive vs. static), **Pages**, **JSON Endpoints**, **Server Functions**, **DB Tables**, and **Recent Errors**.
- **Last Compile Speed**: shows the exact duration (`ms`) and file count of the most recent compile run.
- **Cache**: the keys `Cache` keeps with their size and the time left (not the values), **Forget** for one and **Flush** for all.
- **Environment Inspector**: displays loaded `.env` variables. The value of a sensitive key (`SECRET`, `KEY`, `PASSWORD`, `PASS`, `TOKEN`, `AUTH`, `PRIVATE`, `CREDENTIAL`, `DSN`, `WEBHOOK`) arrives with its middle hidden (`sk_l••••••••3f9a`; values under 8 characters are hidden whole). **Unmask** shows the full value and **Copy** copies it; both fetch it then from `POST /_lyn/studio/api/env/reveal`, which only Studio's own page can call and which only gives values loaded from `.env` files, not the process environment.

### 2. Routes, RPC Playground & Microservices
- Lists every page, JSON endpoint, and server function with its HTTP method, typed parameter signature, and attached `#[Auth]`, `#[RateLimit]`, `#[Middleware]`, and `#[Service]` attributes.
- **Interactive RPC Playground**: invoke any server function (`POST /_lyn/rpc`) directly from Studio with JSON arguments and inspect the HTTP status, latency, and formatted response body.
- **Microservices Tab**: shows the current node identity (`Mesh::selfName()`) and every registered remote service, replica count, URL, and signing status.

### 3. Components: the component graph
- Every component of the project as a box: pages (with their route), layouts and components, in columns from the pages to what they render.
- **Renders**: an arrow from a component to each component it uses, labelled with the props it passes (`title, count, children`). A layout's dashed arrow points to the pages it wraps.
- **Contexts**: shared browser state (`context('cart', [])`) and request values on the server (`Context::get('user')`) as round boxes. An orange arrow goes from each component that writes a context (a handler assigns to it, or `Context::set`/`define`, in the bootstrap file too), a dotted one to each component that only reads it.
- Click a box for its details: the props with their types and defaults, what it renders and with which props, who renders it (and a required prop they leave out), the layouts around it, and its contexts. Clicking a context lists who writes and who reads it.
- The list on the left filters by name, route or file; scroll to zoom and drag to move. Components that nothing renders, and files that couldn't be read, are listed when nothing is selected.
- `GET /_lyn/studio/api/graph` answers the same data as JSON: `{components: [{id, name, file, line, kind, route, layouts, props: [{name, type, required, default}], renders: [{component, tag, props, line}], contexts: [{id, key, kind, access}]}], contexts: [{id, key, kind, default, readers, writers}], problems: [{file, line, message}]}`. Every Lyn port answers it in this shape and draws it with the same view.

### 4. Auth & Middleware
- **Account Impersonation (Dev Only)**: displays the active session (`SIGNED IN` / `IMPERSONATING` / `GUEST`), lists discoverable accounts from your `users` table (with password hashes stripped), and lets you switch identities with one click — or restore your original session via **Stop Impersonating**.
- **Global HTTP Middleware Stack**: lists middlewares registered via `$app->use(...)` in execution order.
- **Route & RPC Middleware Matrix**: filterable (`All`, `Protected`, `Public`, `Pages`, `Endpoints`, `RPC`) security audit table showing which routes are protected by `#[Auth]`.

### 5. Database, Migrations & Queue Monitor
- **Table Browser**: lists every table, row count, and column schema; click any table in the sidebar to browse paginated rows.
- **SQL Query Runner**: executes one reading `SELECT` / `WITH` / `PRAGMA` / `EXPLAIN` / `SHOW` statement by default, in a read-only transaction. Writes, functions that read the server's files, take locks or wait, and comments or quotes that databases read in different ways are blocked unless you explicitly check **Allow write queries**. Results show as a table, one column per field (the first 200 rows; `NULL` marked, JSON values shown inline); switch to **JSON** to see the raw response.
- **Migrations**: displays applied vs. pending migrations with one-click **Run Migrations** and **Rollback Last Batch**.
- **Queue & Jobs Monitor**: displays live **Pending**, **Delayed**, **Reserved**, and **Failed** job counts, visual **Job Progress** bars (`$job->progress()`), active job payloads, and dead-letter recovery (**Work Ready Jobs**, **Retry**, **Retry All**, **Forget**, **Flush Failed**).

### 6. UI Library, Online Explorer & CRUD Generator
- **Built-in UI Kit**: browse and install built-in components (`DataTable`, `Pagination`, `VirtualList`, `CrudPanel`) directly into your project.
- **Online Component Explorer**: browse community components from `lynjsx/php-components` by category and tag, inspect live rendered demos, rendered Markdown docs, contributor attribution, and install with one click.
  - **Pinned to a commit**: a branch can move between the moment you look at a component and the moment you
    install it, so Lyn first resolves the branch to a commit SHA (GitHub's commits API) and reads every file at
    that commit. Listings and previews return it as `commit`; a SHA given in place of the branch is used as it
    is, without a lookup.
  - **`lyn-ui.lock.json`**: each install is recorded in this file at the project root (the folder with
    `lyn.json`, `composer.json` or `artisan`), keyed by the installed file's path:
    ```json
    {
        "lockfileVersion": 1,
        "components": {
            "ui/Components/StatusBadge.lyn": {
                "repo": "lynjsx/php-components",
                "branch": "main",
                "commit": "3f9c…",
                "file": "components/Feedback/StatusBadge/component/StatusBadge.lyn",
                "url": "https://raw.githubusercontent.com/lynjsx/php-components/3f9c…/components/…/StatusBadge.lyn",
                "sourceSha256": "…",
                "sha256": "…",
                "installedAt": "2026-12-16T10:00:00Z"
            }
        }
    }
    ```
    `sourceSha256` is the hash of the file as downloaded, `sha256` the hash of the file written (after the
    namespace is rewritten). Commit it with your code. Installing again at a commit the lock file already has
    must give the same `sourceSha256`, or nothing is written: a commit's content never changes, so a
    difference means the download was altered. `RemoteRegistry::verifyLock('lyn-ui.lock.json')` lists the
    installed files that have since been edited or deleted.
  - **Demos run apart from your app**: a demo is code from a repository, so Studio runs it in a PHP process of its own,
    without your app's environment, files or database, and shows it in an iframe whose JavaScript can't reach Studio.
    These limits are no container: read [what a demo can reach](contributing-components.md#live-demo-demodemolyn)
    before you run one from a repository you don't know.
- **CRUD Generator**: generate full-stack database CRUD pages from any Model or field list right from the browser.
- **Export / Install Bundles**: export your own `.lyn` components as portable `lyn-ui/v1` JSON bundles.

### 7. Live Request & SQL Profiler
- Ring-buffer timeline of recent HTTP requests and RPC calls showing status code, total duration, route match, redacted headers, `Lyn\Context` values, response size, and every executed SQL query with individual timings.

### 8. Diagnostics (`lyn check`)
- Runs `$project->check()` on demand and displays every compile, type, or route problem with exact `file:line:column` locations.

---

## Dev Error Page

When an unhandled exception occurs under `$app->hot()`, Lyn renders an interactive error page that:
- Maps compiled `.lyn-cache` paths back to your original `.lyn` file and line number.
- Highlights the source code around the crash.
- Shows the stack trace, executed SQL queries, and request headers (with `Cookie`, `Authorization`, and `X-CSRF-Token` redacted).
- Automatically returns structured JSON instead of HTML when the client sends `Accept: application/json` or `X-Lyn-Rpc: 1`.

Under `lyn serve`, PHP's notices, warnings and deprecations go to the terminal, with the `.lyn` file and line,
never into the response, where they would break a server function's JSON or put a page in quirks mode:

```
[lyn] PHP Deprecated: Implicit conversion from float 7.5 to int loses precision in ui/Lib/cases.lyn:12
```

---

## Companion: Application Admin Console (`/_lyn/admin`)

While **Lyn Studio** (`/_lyn/studio`) is a developer tool for inspecting internals, SQL, queues, and diagnostics during development, Lyn also includes a production-ready **Application Admin Console** at `/_lyn/admin` (linked from the **⋯** menu in Studio's top bar whenever enabled with `$app->admin()`). It auto-discovers `#[Admin]` endpoints into grouped tabbed workspaces (`table`, `stats`, `chart`, `log`, `detail`, `form`, `import`, `action`, `custom`), ships built-in login + localhost dev Quick Admin Sign-In, and manages **Granular RBAC Permission Objects**, Roles, and User Groups. See [Admin Console (`/_lyn/admin`) & Granular RBAC](admin.md).

---

## Security & Staging Access

- **Disabled in production by default**: `/_lyn/studio` returns `404` unless `$app->hot()` or `$app->studio($guard)` is explicitly enabled.
- **Localhost-only by default**: without a custom guard, Studio rejects non-loopback client IPs with `403`.
  Under `lyn serve` with pushed hot reloading, PHP runs behind the lyn-hmr binary and every request reaches
  it from `127.0.0.1`; the dev router takes the client's real address from the binary instead, so
  `lyn serve --host=0.0.0.0` (to test from a phone) doesn't open Studio to the network.
- **Not through a tunnel or proxy that says who it connects for**: ngrok, cloudflared and reverse proxies connect from
  `127.0.0.1` for visitors anywhere. Studio reads whom they connect for (`X-Forwarded-For`, `X-Real-IP`, `CF-Connecting-IP`, `Forwarded`…) and answers
  `403` unless that is this computer too, even at a name in `LYN_STUDIO_HOSTS`. It does the same when
  `X-Forwarded-Host` names another host than the one asked for.
- **What passes on no address opens Studio to everyone it lets in**, because nothing tells its visitors from you. Never
  put these in front of a development server that others can reach: a raw TCP forward (`ssh -R`, `ngrok tcp`, a port
  forwarded in a router), or a proxy that isn't set to pass the address on, such as nginx with only `proxy_pass`. A
  proxy on your own computer needs these lines (Apache passes the address on by itself; add `ProxyPreserveHost On`):
  ```nginx
  proxy_set_header Host $host;
  proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
  ```
  To use Studio on a remote machine, bring its port to your own computer (`ssh -L 8080:127.0.0.1:8080 …`) and open
  `http://localhost:8080/_lyn/studio`.
- **DNS rebinding protection**: a page on another site can re-point its own domain name at `127.0.0.1`, which
  makes its requests look local and same-origin. Studio therefore only answers to the host names `localhost`,
  `*.localhost` and IP addresses (`127.0.0.1`, `[::1]`, a LAN address). To open it at another name, such as
  `myapp.test` from `/etc/hosts`, allow that name:
  ```ini
  # .env (comma-separated)
  LYN_STUDIO_HOSTS=myapp.test
  ```
  or `$app->studio(allowedHosts: ['myapp.test'])`. `lyn serve --host=myapp.test` allows its `--host` name by
  itself. With a custom guard (below), Studio answers to any host name unless you list them, and then only
  to those.
- **Staging opt-in with custom guard**:
  ```php
  use Lyn\Auth;
  use Lyn\Http\Request;

  $app->studio(guard: fn (Request $req): bool => Auth::can('admin'));
  ```
  Only `true` lets a request in: a guard that returns `null`, a user array or `1` denies.
  This needs your own entry file (`public/index.php`), with `studio(guard: …)` after `hot()` if you call both: `lyn serve`
  runs Studio without a guard, for this computer only.
- **CSRF & cross-site protection**: every mutating Studio API call (`migrations/*`, `db/query`, `env/reveal`, `queue/*`, `impersonation/*`, `ui/*`, `profiler/clear`) requires `POST`, the `X-Lyn-Studio: 1` header, and a same-origin `Sec-Fetch-Site`.

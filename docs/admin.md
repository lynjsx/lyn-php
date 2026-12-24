# Lyn Admin Console (`/_lyn/admin`)

**Lyn Admin** is a built-in, zero-dependency application admin console served at `/_lyn/admin`. It shares the exact look, dark/light theme, SVG-only iconography, and ergonomics of [Lyn Studio](studio.md), while focusing on **your application's own admin endpoints, REST APIs, CSV imports, and RPC functions** — grouped into top-level tabs and rendered automatically according to each item's declared type.

Unlike Lyn Studio (which is strictly development-only), **Lyn Admin works in both development and production** with built-in authentication, rate-limited login, CSRF verification, and per-item RBAC.

```bash
vendor/bin/lyn serve
# App:           http://127.0.0.1:8080
# Lyn Studio UI: http://127.0.0.1:8080/_lyn/studio
# Lyn Admin UI:  http://127.0.0.1:8080/_lyn/admin
```

---

## Built-in Interactive Documentation (Available in Every Tab)

Full interactive documentation is built right into `/_lyn/admin` and accessible from every screen:

- **Topbar `Docs` tab & menu item** (`/_lyn/admin#docs/quickstart`) — opens the searchable 9-guide reference covering Quickstart & Architecture, Discovery & Live Inspector, `#[Admin]` & PHP API Reference, Groups/Tabs & interactive click-to-copy 23-icon SVG Gallery, Panel Types & Return Shapes (with live semantic badge preview), Forms/Fields & Validation, CSV Import & Export, Permissions & RBAC, and Login/Auth/Troubleshooting.
- **Fixed bottom `Documentation` dock on every tab** — keeps the `Documentation` label pinned at the bottom of the left sidebar with all 9 Docs sub-tabs right below it across Overview, Group tabs, Access Control, and Docs.
- **Contextual `Tab Docs` button in every Group Tab** — click **Tab Docs** in any group tab header (or the compact **Tab Docs** pill in the sidebar `Documentation` header) to expand an inline guide showing that tab's `Admin::group(...)` snippet, live discovery breakdown of every panel inside that tab, quick links to matching panel-type docs, and copyable boilerplate targeting that exact group.

---

## 1. Quickstart: Annotate Endpoints & RPCs with `#[Admin]`

Attach `#[Admin(...)]` to any `#[Route]` endpoint, public RPC server function, or admin-only plain function inside a `.lyn` file:

```php
<?php

declare(strict_types=1);

namespace App\Ui\Api;

use Lyn\Admin;
use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Http\UploadedFile;
use Lyn\Route;

// 1. KPI Stats card (auto-loads on tab open)
#[Admin(group: 'Dashboard', type: Admin::STATS, title: 'Workspace KPIs', order: 1)]
#[Route('/api/admin/kpis')]
function admin_kpis(): array
{
    return [
        'healthy' => true,
        'users' => Db::table('users')->count(),
        'openTickets' => Db::table('tickets')->where('status', 'open')->count(),
    ];
}

// 2. Searchable, sortable, CSV-exportable table (auto-links to group Import CSV)
#[Admin(
    group: 'Users',
    type: Admin::TABLE,
    title: 'All Users',
    order: 1,
    columns: ['id', 'name', 'email', 'role'],
    fields: [
        'role' => ['type' => 'select', 'options' => ['admin', 'lead', 'member']],
    ],
)]
#[Route('/api/admin/users')]
function list_admin_users(string $role = '', string $search = ''): array
{
    $q = Db::table('users');
    if ($role !== '') {
        $q = $q->where('role', $role);
    }
    if ($search !== '') {
        $q = $q->where('name', 'LIKE', '%' . $search . '%');
    }
    return ['items' => $q->get()];
}

// 3. Auto-generated typed form (admin-only RPC — never exposed on public /_lyn/rpc!)
#[Admin(
    group: 'Users',
    type: Admin::FORM,
    title: 'Create User',
    order: 2,
    submitLabel: 'Create Account',
    fields: [
        'email' => ['type' => 'email', 'placeholder' => 'ada@example.com'],
        'role' => ['type' => 'select', 'options' => ['member', 'lead', 'admin']],
    ],
)]
#[Auth('admin')]
function create_admin_user(string $name, string $email, string $role = 'member'): array
{
    $clean = validate(
        ['name' => trim($name), 'email' => strtolower(trim($email))],
        ['name' => 'required|min:2', 'email' => 'required|email'],
    );
    $id = (int) Db::table('users')->insertGetId([...$clean, 'role' => $role]);
    return ['id' => $id, ...$clean, 'role' => $role];
}

// 4. Bulk CSV Import (file dropzone + Paste CSV + live preview + Download Template CSV)
#[Admin(
    group: 'Users',
    type: Admin::IMPORT,
    title: 'Import Users CSV',
    icon: 'upload',
    order: 3,
    columns: ['name', 'email', 'role'],
    fields: ['dryRun' => ['type' => 'checkbox', 'label' => 'Dry run (validate only)']],
)]
#[Auth('admin')]
#[Route('/api/admin/users/import', method: 'POST')]
function import_admin_users(UploadedFile $file, bool $dryRun = false): array
{
    // ...
}

// 5. Destructive operational action with inline confirmation bar
#[Admin(
    group: 'Maintenance',
    type: Admin::ACTION,
    title: 'Prune Expired Sessions',
    confirm: 'Remove expired sessions now?',
    danger: true,
    submitLabel: 'Run Prune',
)]
#[Auth('admin')]
function prune_sessions(int $olderThanDays = 30): array
{
    // ...
}
```

---

## 2. How Discovery & Smart Inference Work

### 4 Ways Endpoints & RPCs Appear in `/_lyn/admin`

| Source | Item ID Prefix | Transport | How to Declare | Publicly Exposed? |
|---|---|---|---|---|
| **HTTP Endpoints** | `endpoint:METHOD:/path` | Direct HTTP `GET`/`POST`/`PUT`/`PATCH`/`DELETE` or `multipart/form-data` | Add `#[Admin(...)]` alongside `#[Route('/api/...')]` in a `.lyn` file | At its `#[Route]` URL |
| **Public RPC Functions** | `rpc:Namespace\fn` | `POST /_lyn/rpc` | Add `#[Admin(...)]` to a server function called from a browser event handler | Via `/_lyn/rpc` |
| **Admin-Only `.lyn` Functions** | `admin_rpc:Namespace\fn` | `POST /_lyn/admin/api/invoke` | Add `#[Admin(...)]` to a plain `.lyn` function with no `#[Route]` and no UI callers | **Admin only** (never on `/_lyn/rpc`) |
| **Programmatic Callables** | `registered:id` | `POST /_lyn/admin/api/invoke` | Call `Admin::register('id', fn (...) => ..., ...)` in `app/boot.php` | **Admin only** |

### Automatic Convention Discovery (`autoDiscover: true`)

Even without an explicit `#[Admin]` attribute, any `#[Route]` endpoint or public RPC is auto-discovered when **any** of these match:

- Route path equals or starts with `/admin` or `/api/admin`, or contains `/admin/`
- Function short name starts with `admin_`, or its namespace contains `\Admin\`
- Function declares `#[Auth('...admin...')]` (any ability containing `admin`)

Plain `.lyn` helper functions without `#[Route]` or UI callers are **never** guessed by convention — they only appear when explicitly annotated with `#[Admin(...)]`.

Control discovery scope with:
- `#[Admin(hidden: true)]` — exclude a specific route even if its URL starts with `/api/admin/`
- `$app->admin(autoDiscover: false)` — require explicit `#[Admin]` attributes only
- `$app->admin(includeAll: true)` — surface every endpoint and public RPC in the project (except `hidden: true`)

### Metadata Auto-Inference Rules

When properties are omitted on convention-discovered items:

| Property | Inference Rule |
|---|---|
| `group` | First non-placeholder URL segment after skipping leading `api` / `admin` (e.g. `/api/admin/reports/summary` -> **Reports**); for RPCs, the last namespace segment (skipping `Ui`, `Api`, `Actions`, `Admin`); fallback **General** |
| `type` | 1) `UploadedFile` + `import\|csv\|bulk` (or `import_*`) -> `import`<br>2) `stats\|metrics\|kpi\|summary\|overview\|counts` -> `stats`<br>3) `audit\|log\|logs\|activity\|activities\|events\|feed\|history` -> `log`<br>4) `chart\|breakdown\|series\|trend\|distribution` -> `chart`<br>5) `health\|status\|info\|config\|detail\|inspect\|get_\|show_` -> `detail`<br>6) HTTP `GET` or `list_\|all_\|search_\|find_\|browse_\|fetch_` -> `table`<br>7) HTTP `DELETE` or `delete_\|remove_\|purge_\|prune_\|clear_\|reset_\|flush_\|run_\|trigger_\|dispatch_\|revoke_\|suspend_\|ban_` -> `action`<br>8) Otherwise `form` if it takes parameters, else `action` |
| `danger` & `confirm` | Auto-enabled for HTTP `DELETE` or names matching `delete\|remove\|purge\|prune\|flush\|revoke\|reset\|drop\|destroy\|ban\|suspend` |
| `title` | Humanized function name (e.g. `list_admin_users` -> **List Admin Users**) |
| `description` | First summary line extracted from the function's `/** PHPDoc */` comment |
| `autoLoad` | `true` for `table`, `stats`, `log`, `detail`, `chart` **when no required parameter lacks a default**; `false` for `form`, `action`, `import`, `custom` |
| `ability` | Falls back to the function's `#[Auth('...')]` ability if `#[Admin(ability: ...)]` is omitted |

---

## 3. `#[Admin]` Attribute & PHP API Reference

### `#[Admin(...)]` (All 15 Named Parameters)

| Parameter | Type | Default | Description |
|---|---|---|---|
| `group` | `string` | `'General'` | Top-level tab name |
| `type` | `string` | `Admin::ACTION` | One of `table`, `stats`, `chart`, `log`, `detail`, `form`, `import`, `action`, `custom` |
| `title` | `?string` | `null` | Display title (defaults to humanized function name) |
| `description` | `string` | `''` | Subtitle shown on the card (falls back to PHPDoc summary) |
| `icon` | `string` | `''` | Built-in SVG icon key (defaults to panel type icon) |
| `order` | `int` | `100` | Sort priority within its group tab (lower comes first) |
| `groupOrder` | `?int` | `null` | Optional sort priority for the group tab |
| `ability` | `?string` | `null` | Per-item `Auth::can($ability)` gate (hides from schema + 403 on direct invoke) |
| `fields` | `array` | `[]` | Per-parameter UI overrides keyed by PHP parameter name |
| `columns` | `list<string>` | `[]` | Preferred table column order for `TABLE` (columns such as `password`, `*_hash`, `*_token` and `*_secret` show only when named here; the browser still receives what the function returns, so select only what is needed), or CSV template header columns for `IMPORT` |
| `confirm` | `?string` | `null` | Inline amber confirmation prompt required before executing |
| `danger` | `bool` | `false` | Renders the action/submit button in destructive red styling |
| `autoLoad` | `?bool` | `null` | Override automatic loading on tab open (`null` uses type default) |
| `submitLabel` | `?string` | `null` | Custom submit button text |
| `hidden` | `bool` | `false` | Exclude from `/_lyn/admin` even if auto-discovery matches |

### `Admin::group(...)` & `Admin::register(...)`

Configure group tab metadata and register plain PHP closures/callables outside `.lyn` files in `app/boot.php`:

```php
use Lyn\Admin;

Admin::group('Dashboard', icon: 'dashboard', order: 1, description: 'Live KPIs and charts');
Admin::group('Users', icon: 'users', order: 2, description: 'Accounts, roles, and CSV import');
Admin::group('Maintenance', icon: 'settings', order: 3, description: 'Operational commands');

Admin::register(
    id: 'flush_cache',
    handler: static fn (string $tag = 'all'): array => ['flushed' => $tag],
    group: 'Maintenance',
    type: Admin::ACTION,
    title: 'Flush Cache',
    fields: ['tag' => ['type' => 'select', 'options' => ['all', 'routes', 'views']]],
    confirm: 'Flush application cache?',
    danger: true,
    submitLabel: 'Flush Cache',
);
```

### `$app->admin(...)` Options (All 10 Parameters)

| Parameter | Type | Default | Description |
|---|---|---|---|
| `guard` | `?callable(Request): bool` | `null` | Explicit access predicate (must return `=== true`) |
| `ability` | `?string` | `null` | `Auth::can($ability)` gate required to access `/_lyn/admin` |
| `authenticate` | `?callable(string, string, Request)` | `null` | Custom login verifier returning user array, `true`, or `null`/`false` |
| `title` | `?string` | `null` | Console title. By default the `name` in lyn.json followed by "Admin" (`Acme Admin`), or `Lyn Admin` without a name |
| `builtInLogin` | `bool` | `true` | Serve built-in login page (`false` redirects guests via `Auth::loginRedirect()`) |
| `requireLogin` | `?bool` | `null` | Force login in dev (`true`) or allow loopback without login (`false`); `null` auto-enables login when auth is configured |
| `autoDiscover` | `bool` | `true` | Enable convention discovery |
| `includeAll` | `bool` | `false` | Discover all endpoints and public RPCs |
| `allowedHosts` | `list<string>` | `[]` | Host allow-list (merged with comma-separated `LYN_ADMIN_HOSTS`) |
| `prefix` | `string` | `'/_lyn/admin'` | Custom mount URL prefix |

---

## 4. Groups, Tabs & Built-in SVG Icons

- **Tab ordering**: `Admin::group(..., order: N)` takes precedence, then the lowest `groupOrder` among items in that group, then the lowest item `order`, then alphabetical.
- **Built-in SVG icon names (23 icons, zero emojis)**:
  `dashboard`, `users`, `tasks`, `settings`, `table`, `stats`, `chart`, `form`, `action`, `log`, `detail`, `import`, `upload`, `download`, `shield`, `database`, `mail`, `key`, `layers`, `folder`, `terminal`, `spreadsheet`, `book`.
- **Automatic group icon fallback**: when `icon` is omitted, group names containing `dash`/`over`, `user`/`team`/`member`, `task`/`audit`/`order`, `op`/`maint`/`sys`/`set`, `mail`/`notif`, or `db`/`data` automatically receive their matching SVG icon (else `folder`).

---

## 5. Supported Panel Types & Return Shapes

| Constant | Value | Default Auto-Load | Rendered UI | Expected Return Shape |
|---|---|---|---|---|
| `Admin::STATS` | `'stats'` | Yes | KPI `.stat` grid + boolean Yes/No coloring + nested sub-tables | Flat scalar object + optional nested arrays of row objects |
| `Admin::TABLE` | `'table'` | Yes | Searchable, sortable, paginated (25/pg) table + Export/Import CSV | Array of row objects, or `{items\|data\|rows\|records\|entries\|logs\|events\|users\|tasks\|results: [...]}` |
| `Admin::CHART` | `'chart'` | Yes | Proportional horizontal bar chart with share % & optional `color` | List of `{label, value, color?}` or `{key: number}` map |
| `Admin::LOG` | `'log'` | Yes | Chronological event/audit stream with status badges and live filter | List of log/event objects |
| `Admin::DETAIL` | `'detail'` | Yes | Two-column key/value property inspector with formatted nested JSON | Associative object |
| `Admin::FORM` | `'form'` | No | Auto-generated labeled typed form with inline HTTP `422` field errors | Any JSON value (auto-refreshes sibling auto-load panels) |
| `Admin::IMPORT` | `'import'` | No | Drag-and-drop `.csv` upload, Paste CSV toggle, live preview table, Download Template CSV, and summary stats | Summary object (e.g. `{dryRun, totalRows, imported, skipped, created, errors}`) |
| `Admin::ACTION` | `'action'` | No | Operational command card with optional `danger` styling and inline `confirm` prompt | Any JSON summary (auto-refreshes sibling auto-load panels) |
| `Admin::CUSTOM` | `'custom'` | No | Flexible executor with smart response renderer and Raw JSON toggle | Any JSON value |

### Semantic Status Badge Auto-Coloring

Table, log, stats, and detail cells automatically render semantic badges for booleans and common status keywords:
- **Green**: `active`, `completed`, `ok`, `done`, `open`, `enabled`, `pass`, `admin`, `approved`, `true`
- **Amber**: `pending`, `warning`, `warn`, `medium`, `lead`, `delayed`, `in progress`, `draft`
- **Red**: `failed`, `error`, `deleted`, `blocked`, `suspended`, `rejected`, `critical`, `high`, `false`

When a `form`, `action`, or `import` succeeds inside a group tab, read-only auto-loaded panels (`table`, `stats`, `chart`, `log`, `detail`) in the same group automatically refresh so tables and KPIs stay in sync. **Refresh** reads those panels again; it never repeats a form, an action or an import.

---

## 6. Forms, Fields, Parameter Binding & CSV Import

### Parameter Binding by Transport

- Route placeholders (`{userId}`) are URL-encoded into the endpoint path. `.` and `..` are refused: they would make it another address.
- `GET` / `DELETE` parameters bind as query-string parameters.
- `POST` / `PUT` / `PATCH` parameters bind as a JSON request body.
- `UploadedFile $file` parameters automatically switch the endpoint request to `multipart/form-data` (and `Endpoints::call()` coerces sibling `bool`/`int`/`float` multipart fields cleanly).
- `Lyn\Http\Request $req` parameters are server-injected and hidden from the form UI.

### Automatic Input Type Inference

| PHP Type / Parameter Name | Inferred Control |
|---|---|
| `bool` | `checkbox` |
| `int` / `float` | `number` (`step="1"` / `step="any"`) |
| `array` | `json` (`<textarea>`, validated via `JSON.parse`) |
| `UploadedFile` | `file` (or interactive CSV Dropzone for `Admin::IMPORT`) |
| Name contains `password`, `passwd`, `secret`, `token` | `password` |
| Name contains `email` | `email` |
| Name matches `date`, `*_date`, `due_date`, `start_date`, `end_date` | `date` |
| Name matches `url`, `*_url`, `website`, `endpoint`, `webhook` | `url` |
| Name contains `body`, `content`, `description`, `notes`, `bio`, `message`, `reason`, `sql`, `json`, `payload`, `markdown`, `html` | `textarea` |
| Everything else | `text` |

Override any parameter with `fields: ['param' => [...]]` supporting `type`, `label`, `options` (list `['a','b']`, map `['k'=>'Label']`, or `[['value'=>'k','label'=>'Label']]`), `placeholder`, `help`, `default`, `required`, `min`, `max`, `step`, and `rows`.

### CSV Import Pairing

When an `Admin::TABLE` and an `Admin::IMPORT` share the same `group`, the table toolbar automatically adds an **Import CSV** button beside **Export CSV**. Setting `columns: ['name', 'email', 'role']` on `Admin::IMPORT` generates a **Download Template CSV** button with those headers. In an exported file, text that a spreadsheet would run as a formula (starting with `=`, `+`, `-` or `@`) gets a `'` in front; plain numbers, negative ones too, stay as they are.

---

## 7. Built-in Login, Localhost Picker & Production Security

`/_lyn/admin` includes a zero-dependency, Studio-styled login page (`/_lyn/admin/login`, `POST /_lyn/admin/api/login`, `POST /_lyn/admin/api/logout`) with brute-force rate limiting per address (`10` attempts / `60s`; an IPv6 `/64` network counts as one address) and per account (`20` attempts / `5 min` from addresses that haven't signed in to it in the last 30 days), session regeneration, and a Sign Out button in the topbar. When the window is narrower than 960px the group tabs fold into a **Sections ▾** menu; the item count, Docs, the theme switch, **Lyn Studio ↗** and **Open the app ↗** are always in the **⋯** menu, while the user, Sign In/Out and Refresh stay on the bar.

Credentials are verified automatically in this priority order:
1. **Custom verifier**: `$app->admin(authenticate: fn (string $email, string $password, Request $req): array|bool|null => ...)`
2. **Environment credentials**: `LYN_ADMIN_PASSWORD_HASH` (or `LYN_ADMIN_PASSWORD`) + optional `LYN_ADMIN_EMAIL` / `LYN_ADMIN_USER` (defaults to `admin`). Make a hash with `php -r "echo password_hash('your password', PASSWORD_DEFAULT);"` (bcrypt; Argon2id works too) and put it between single quotes in `.env`, because it contains `$`: `LYN_ADMIN_PASSWORD_HASH='$2y$12$...'`
3. **Database `users` table (`Lyn\Auth`)**: verifies email/username against `Auth::tableName()` and `Auth::passwordColumn()` with constant-time dummy-hash protection

While the `users` table decides who gets in and the database can't be reached, the console stays closed for everybody, you included: pages answer `403`, the API `503`, and the terminal or the log has the error. Start the database, or set `LYN_ADMIN_PASSWORD` to get in without it.

### Localhost Quick Admin Sign-In (Development Only)

While you develop on your own machine, the login screen shows a **Localhost Dev — Quick Admin Sign-In** selector listing accounts whose `role` is in `['admin', 'super', 'superadmin', 'super_admin', 'owner']` for one-click sign-in via `POST /_lyn/admin/api/dev-login`. Other accounts are left out and refused. It signs in without a password, so it is there only while **all** of this holds (otherwise the list is empty and the endpoint answers `403`):

- `APP_ENV` isn't `production`;
- nothing says who may come in: no `guard`, `ability` or `authenticate`, and no `LYN_ADMIN_PASSWORD` / `LYN_ADMIN_PASSWORD_HASH`;
- the address in the browser is `localhost`, `*.localhost`, `127.0.0.1` or `[::1]`; a name in `LYN_ADMIN_HOSTS` or `allowedHosts` doesn't count, since it may be a tunnel's (the login page then says to open it at `localhost`);
- the request comes from this computer. A tunnel or proxy that says who it connects for (ngrok and cloudflared do) connects from `127.0.0.1` too, but the address it passes on (`X-Forwarded-For`, `X-Real-IP`, `CF-Connecting-IP`, `Forwarded`…) isn't this computer's, or `X-Forwarded-Host` or `Forwarded` names another host than the one asked for.

The session it makes works only at this computer, and ends when the account changes or a password is configured. In an app without a users table, `LYN_ADMIN_PASSWORD` or another access rule, the whole console is only for you in the same way.

### Which names the console answers to

In development the console answers only to `localhost`, `*.localhost`, IP addresses and the names in `LYN_ADMIN_HOSTS` (comma-separated) or `allowedHosts`, so another website can't reach it through a name that points at your machine. A configured password doesn't change that: with `lyn serve --host=my-mac.local`, put `LYN_ADMIN_HOSTS=my-mac.local` in `.env`. On a server (`APP_ENV=production`), or with a `guard`, `ability` or `authenticate`, any name works unless you list some; then only those do.

To show the console to someone through a tunnel, set `LYN_ADMIN_PASSWORD`, and the tunnel's name in `LYN_ADMIN_HOSTS`.

**What passes on no address opens the console to everyone it lets in**, because nothing tells its visitors from you. Never put these in front of a development server that others can reach:

- Raw TCP forwards: `ssh -R`, `ngrok tcp`, a port forwarded in a router.
- A proxy that isn't set to pass the address on. nginx's plain `proxy_pass` is one.

A proxy on your own computer needs these lines, with the name you browse to in `LYN_ADMIN_HOSTS`:

```nginx
proxy_set_header Host $host;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
```

Apache passes the address on by itself; add `ProxyPreserveHost On`.

### Production Configuration (Fail-Closed)

In production (`APP_ENV=production`), `$app->admin()` refuses to start unless at least one of `ability`, `guard`, `authenticate`, or `LYN_ADMIN_PASSWORD` / `LYN_ADMIN_PASSWORD_HASH` is configured:

```php
// Option 1: Gate with Lyn\Auth ability (built-in login screen; pass builtInLogin: false to 302 redirect)
$app->admin(
    ability: 'admin',
    title: 'Acme Admin',
    allowedHosts: ['admin.acme.test'],
);

// Option 2: Custom credential verifier + custom mount prefix
$app->admin(
    authenticate: static fn (string $email, string $pw): ?array => verifyAdmin($email, $pw),
    title: 'Acme Admin',
    prefix: '/internal/admin',
);

// Option 3: Explicit request guard callback (must return === true)
$app->admin(
    guard: static fn (\Lyn\Http\Request $req): bool => Auth::can('admin'),
    allowedHosts: ['admin.acme.test'],
);
```

Security guarantees enforced on every request:
- Every `/_lyn/admin/api/*` call requires `X-Lyn-Admin: 1`, same-origin `Origin`/`Host`, and non-`cross-site` `Sec-Fetch-Site`.
- Per-item `#[Admin(ability: '...')]` (or `#[Auth('...')]`) hides unauthorized items from `/_lyn/admin/api/schema` and refuses direct `/_lyn/admin/api/invoke` calls with HTTP `403`.
- Target functions' own `#[Auth]`, `#[RateLimit]`, and `#[Middleware]` attributes are always enforced on invocation.
- Responses always include `Cache-Control: no-store`, `X-Frame-Options: DENY`, `Content-Security-Policy: frame-ancestors 'none'`, `Cross-Origin-Resource-Policy: same-origin`, and `Referrer-Policy: no-referrer`.


---

## 8. Granular RBAC — Permission Objects, Roles & User Groups

Lyn Admin includes a built-in **Access Control** tab (`/_lyn/admin#rbac/roles`) where administrators create **Roles**, assign granular **Permission Objects** via categorized checkboxes (or wildcards like `*` and `tasks.*`), create **User Groups**, assign Roles to User Groups, manage group members, and inspect any user's effective permissions live.

### Who may change roles and groups

Being let into the console isn't enough: the Access Control tab is for administrators and for accounts with the `admin.rbac` permission.

- **Administrators** may change everything. They are accounts whose `role` is `admin`, `super`, `superadmin`, `super_admin` or `owner`, that hold `*`, or that pass the `admin` ability (`Auth::defineGate('admin', ...)` or a permission). So is whoever signs in with `LYN_ADMIN_PASSWORD` or through `authenticate:`.
- **Holders of `admin.rbac`** may hand out only permissions they hold themselves, and may not change or delete roles and groups that hold others.

### 4 Ways Developers Define & Check Permission Objects

Permission Objects are automatically discovered across your `.lyn` project and surfaced inside `/_lyn/admin#rbac/permissions` and the role permission matrix:

1. **JSX element or component tag (`permission="..."`)** — unauthorized elements are omitted cleanly from both SSR HTML and reactive browser renders (no `permission` attribute leaks into DOM HTML):
   ```php
   <div permission="tasks.delete" class="danger-zone">
       <button onClick={() => delete_task($task['id'])}>Delete</button>
   </div>
   <BillingPanel permission="billing.view" />
   ```
2. **Component, page, endpoint, or RPC attribute (`#[Permission(...)]`)**:
   ```php
   use Lyn\Permission;

   #[Permission('analytics.view', label: 'View Sprint Analytics', group: 'Analytics')]
   function AnalyticsWidget(): mixed { ... }
   ```
3. **Top component body (`isAllowed()` / `is_allowed()`)**:
   ```php
   $canManageColumns = isAllowed('board.manage_columns');
   if (!is_allowed('tasks.view')) {
       return '';
   }
   ```
4. **Inline JSX flow (`{isAllowed('key') && ...}` / `{is_allowed('key') ? ... : ...}`)**, here with `$creating = state(false);` above:
   ```php
   {isAllowed('tasks.create') && <button onClick={() => $creating = true}>New Task</button>}
   {is_allowed('tasks.export') ? <a href="/export">Export CSV</a> : <span>Read-only</span>}
   ```

Effective permissions for the active user are evaluated on the server during SSR and hydrated into `<meta name="lyn-permissions" content="[...]">` so reactive client-side re-renders and SPA navigations stay 100% consistent with server-side checks. Only pages whose browser code asks for a permission carry the list; the others don't look for it, and with `Db::register()` they don't open the database for it. Programmatic definitions (`Permissions::define()`), role/group seeding (`Permissions::createRole()`, `Permissions::createUserGroup()`), OR expressions (`'tasks.edit|tasks.manage'`), and wildcards (`'*'`, `'tasks.*'`) are all supported out of the box.

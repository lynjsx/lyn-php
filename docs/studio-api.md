# Studio and Admin Console: the contract every port implements

Lyn Studio (`/_lyn/studio`, development only) and the Admin Console (`/_lyn/admin`, development and production) look
and work the same in every Lyn port. Their pages are **the same files in every port**; a port only serves them and
answers their API. This document is everything a port needs to do that. lyn-php is the reference implementation
(`src/Dev/Studio.php`, `src/Admin/AdminPanel.php`, `src/Dev/PortInfo.php`).

## 1. The shared files

| File | What it is | Placeholders |
|------|------------|--------------|
| `src/Dev/ui/studio.html` | Studio's page | `__STUDIO_GRAPH_JS__` |
| `src/Dev/ui/studio-graph.js` | the component graph view, put into the page | none |
| `src/Dev/ui/admin.html` | the Admin Console | `__BASE_JSON__`, `__ADMIN_TITLE__`, `__ADMIN_PREFIX__` |
| `src/Dev/ui/admin-login.html` | the Admin sign-in page | `__BASE_JSON__`, `__ADMIN_TITLE__`, `__ADMIN_PREFIX__`, `__LOGIN_JSON__` |
| `src/Dev/ui/admin-forbidden.html` | the Admin "403 Access denied" page | `__BASE_JSON__`, `__ADMIN_TITLE__`, `__REASON__` |

Copy them byte for byte (LF line ends) into the port, wherever its resources live, and keep a test that compares
their SHA-256 with lyn-php's. Never edit a copy: change lyn-php's file and copy it again to every port.

The files contain no language-specific text. Everything that differs between ports (the framework's name, version,
language and file extension, code samples, API names in hints, the Docs tab) comes from the API below.

### Placeholders

Fill them in **one pass** (PHP `strtr()`; elsewhere: scan the file once and replace each placeholder as you meet
it), so a value that happens to contain another placeholder's name is left alone. Nothing else in the file changes.

| Placeholder | Value |
|-------------|-------|
| `__STUDIO_GRAPH_JS__` | the whole content of `studio-graph.js`, as it is |
| `__BASE_JSON__` | the Admin prefix (default `/_lyn/admin`) as a JSON string, script-safe: `<`, `>`, `&`, `'`, `"` escaped as `\u003C`, `\u003E`, `\u0026`, `\u0027`, `\u0022`; `/` not escaped. Example: `"/_lyn/admin"` |
| `__ADMIN_TITLE__` | the console's title, HTML-escaped (`& < > " '`). Default `Lyn Admin`; lyn-php uses `"<name> Admin"` when lyn.json has `name` |
| `__ADMIN_PREFIX__` | the Admin prefix, HTML-escaped |
| `__LOGIN_JSON__` | `{"studioUrl": string\|null, "devAccounts": [{"id": string, "name": string\|null, "email": string\|null, "role": string\|null}]}`, script-safe JSON as for `__BASE_JSON__`. `studioUrl` shows a Studio link; `devAccounts` (only on localhost in development, see `dev-login`) shows the quick sign-in list; send `[]` otherwise |
| `__REASON__` | why access was denied, HTML-escaped |

Studio's own paths are fixed: the page calls `/_lyn/studio/api/<action>`, runs server functions through
`POST /_lyn/rpc` (header `X-Lyn-Rpc: 1`, body `{"fn": "...", "args": [...]}`) and links to `/_lyn/admin` and `/`.

### Response headers

- Studio page: `200`, `Content-Type: text/html; charset=utf-8`, `Cache-Control: no-store`,
  `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`.
- Every Admin response (pages, API, errors): `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`,
  `X-Frame-Options: DENY`, `Content-Security-Policy: frame-ancestors 'none'`, `Cross-Origin-Resource-Policy:
  same-origin`, `Referrer-Policy: no-referrer`.

## 2. Studio

### Guards (port them exactly; never weaker)

Every request to `/_lyn/studio` and below goes through, in order:

1. **Host** (DNS rebinding): with no guard, the `Host` name (lowercased, without port or IPv6 brackets) must be
   `localhost`, `*.localhost`, an IP address, or a name the developer allowed (`LYN_STUDIO_HOSTS`, comma-separated,
   from `.env` or the process environment, plus the `allowedHosts` option). With a guard and no allowed names, Host
   isn't checked; with a guard and allowed names, only those. No `Host` header: allowed. Refused: `403 {"error"}`.
2. **Cross-site**: `Sec-Fetch-Site: cross-site` → `403`. An `Origin` (other than `null`) whose host:port differs
   from `Host` (default ports 80/443 by scheme) → `403`.
3. **Who**: with a guard, only a guard that returns exactly `true` lets the request in (`403 {"error":"Forbidden"}`).
   Without one, only a loopback peer (`127.0.0.1`, `::1`): `403` otherwise.
4. `GET /_lyn/studio` (or `/_lyn/studio/`) is the page; `/_lyn/studio/api/<action>` the API; anything else `404`.

Per action, one of:

- **read**: any method; no more checks.
- **studio call**: header `X-Lyn-Studio: 1` (`403` without), `Sec-Fetch-Site`, when sent, `same-origin` or `none`
  (`403`), and the Origin check of step 2.
- **mutation**: `POST` (`405`, `Allow: POST` otherwise), then as a studio call.
- **frame**: `Sec-Fetch-Site: same-origin` required (`403` text otherwise, also when the header is missing), and the
  Origin check.

Errors are `{"error": "message"}` with a 4xx/5xx status; an exception in an action is `500 {"error": message}`.
Unknown action: `404 {"error":"Unknown studio endpoint"}`. Studio is off in production unless the app turns it on.

### Actions

| Action | Guard | Request | Response |
|--------|-------|---------|----------|
| `overview` | read | | see below |
| `routes` | read | | `{pages:[{method:"GET", path, component, layouts:[...], attributes:[string]}], endpoints:[{method, path, function, params, attributes}], serverFunctions:[{function, path, line, callers:[...], params:[{name, type, optional}], signature, attributes}]}`. `signature` is how the port writes the call, e.g. `App\Ui\save(string $title)`; `attributes` are display strings such as `#[Auth('admin')]` |
| `graph` | read | | `{components:[{id, name, file, line, kind:"page"\|"layout"\|"component", route, layouts, props, renders:[{component, tag, props, line}], contexts:[{id, key, kind:"client"\|"server", access:"read"\|"write", variable?}]}], contexts:[...], problems:[...]}`; the shape `studio-graph.js` draws (`LynGraph.mount(el, data)`) |
| `services` | read | | `{self: string, services:[{name, url, urls, replicas, prefixes:[string], timeoutSeconds, retries, signed: bool}]}` |
| `middlewares` | read | | `{global:[string], builtin:[{name, usage, description}], routes:[{kind:"page"\|"endpoint"\|"rpc", method, target, symbol, middlewares:[string], protected: bool}]}`. `builtin` is in the port's syntax |
| `impersonation` | read | | `{currentUser: object\|null, isImpersonating: bool, impersonatorId, accounts:[{id, email?, name?, role?, ...}]}` (up to 50) |
| `impersonation/start` | mutation | `{id?, email?}` | `{ok:true, currentUser, isImpersonating, impersonatorId}`; `400` without id or email |
| `impersonation/stop` | mutation | | as `start` |
| `env/reveal` | mutation | `{key}` | `{key, value}` (the full value); `404` for a key `.env` didn't load |
| `db/tables` | read | | `{connected:false, tables:[]}` or `{connected:true, driver, tables:[{name, rows, columns:[{name, ...}]}]}` |
| `db/rows` | read | query `table`, `page` (1), `perPage` (25, max 100) | `{items:[row], total, page, perPage, ..., columns:[...]}`; `400` not connected, `404` unknown table |
| `db/query` | mutation | `{sql, allowWrite: bool}` | `{type:"select", rows:[...] (first 200), count, durationMs}` or `{type:"statement", affected, durationMs}`. A statement that isn't a single read-only SELECT is refused (`403 {"error":"Not run, because <why>. To run it anyway, enable \"Allow write queries\""}`) unless `allowWrite`; reads run read-only (lyn-php: `SqlGuard`) |
| `migrations` | read | | `{connected:false, migrations:[]}` or `{connected:true, directory, migrations:[{migration, status:"ran"\|"pending", batch, ran_at}]}` |
| `migrations/run` | mutation | | `{ok:true, applied:[...], migrations}` |
| `migrations/rollback` | mutation | | `{ok:true, rolledBack:[...], migrations}` (last batch) |
| `queue` | read | | `{connected, initialized, stats:{pending, delayed, reserved, failed, queues:{name: n}}\|null, jobs:[{id, queue, name, payload, attempts, maxAttempts, priority, availableAt, reservedAt, reservedBy, uniqueKey, lastError, createdAt}], failed:[{id, queue, name, payload, exception_class, error_message, ...}], progress:[{jobId, queue, name, status, progress, message, error, updatedAt}]}` (50/50/25) |
| `queue/work` | mutation | `{queue?, maxJobs? (25, max 100)}` | `{ok:true, processed, stats}` |
| `queue/retry` | mutation | `{id}` or `{all:true}` | `{ok:true, retried, jobId?, stats}` |
| `queue/forget` | mutation | `{id}` or `{all:true}` | `{ok, removed, stats}` |
| `cache` | read | | `{store, listed: bool, entries:[{key, bytes, expiresAt\|null}] (200), now, error\|null}`: keys only, never values |
| `cache/forget` | mutation | `{key}` | `{ok}`; `422` without key |
| `cache/flush` | mutation | | `{ok}` |
| `profiler` | read | | `{entries:[{id, time, timestamp, method, uri, path, ip, status, durationMs, memoryMb, route:{kind, pattern, handler, params}, params:{query, route, body, rpc}, headers, context:{user, isImpersonating, values}, response:{status, size, headers, preview}, queryCount, totalSqlMs, queries:[{sql, bindings, rows, durationMs}], error}]}`, newest first, secrets redacted |
| `profiler/clear` | mutation | | `{ok:true}` |
| `ui/catalog` | read | | `{catalog:[{name, version, category, description, tags, installed}], componentsDir, componentsNamespace, tables:[string], files:[string]}` |
| `ui/remote` | studio call | query `repo`, `branch`, `refresh=1` | `{repo, branch, commit, source, empty, cached, categories, tags, items:[{name, version, description, category, author, website, contributedAt, tags, file, demo, docs, faq, image, imageUrl, kind, installed}], componentsDir, componentsNamespace}` |
| `ui/remote/preview` | studio call | query `file`, `repo`, `branch` | `{file, kind:"lyn"\|"markdown"\|"bundle", source, bundle, ...}` |
| `ui/remote/demo` | frame | query `file`, `demo`, `repo`, `branch` | an HTML page (the component and its demo, compiled), `X-Frame-Options: SAMEORIGIN` |
| `ui/remote/install` | mutation | `{file, repo?, branch?, commit? (40/64 hex), force?}` | `{ok:true, path, namespace, commit, sha256}` |
| `ui/add` | mutation | `{name, force?}` | `{ok:true, path, namespace}` |
| `ui/crud` | mutation | `{model, fields?, virtual?, auth?, force?}` | `{ok:true, path, component, table, route, mode}` |
| `ui/export` | mutation | `{file, name?, version?, author?, description?}` | `{ok:true, bundle}` (a `lyn-ui/v1` bundle); only project source files |
| `ui/install` | mutation | `{bundle (JSON text), force?}` | `{ok:true, path, namespace}` |
| `diagnostics` | read | | `{files, problems:[{message, file, line, column}]}` (`lyn check`) |

### `overview`

```json
{
  "phpVersion": "8.4.1", "root": "/path/to/app", "navigation": "spa",
  "filesCount": 12, "componentsCount": 9, "interactiveComponentsCount": 4, "staticComponentsCount": 5,
  "pagesCount": 4, "endpointsCount": 2, "serverFunctionsCount": 5,
  "dbConnected": true, "dbDriver": "sqlite", "tablesCount": 3,
  "recentRequests": 20, "recentErrors": 0,
  "lastCompile": {"durationMs": 12.5, "compiledFiles": 2, "totalFiles": 12, "time": "14:02:11", "timestamp": 1.7e9},
  "refreshMs": 0.8,
  "env": [{"key": "APP_KEY", "value": "base…f3", "masked": true}],
  "framework": {
    "name": "Lyn PHP", "id": "lyn-php", "lang": "php", "version": "0.13.0", "fileExt": ".lyn",
    "runtime": "PHP", "runtimeVersion": "8.4.1",
    "componentsRepo": "lynjsx/php-components", "keywords": ["composer", "php"]
  },
  "features": ["overview.summary", "..."],
  "text": {"envEmpty": "...", "...": "..."}
}
```

(`phpVersion` is lyn-php's own; other ports leave it out.)

- `framework.id` is the port's package name (`lyn-go`, `lyn-ruby`, ...), `lang` its language (used to pick code
  highlighting), `runtime`/`runtimeVersion` what the "Version" card shows (`Go`, `go1.23.1`), `componentsRepo` the
  default repository of the Online Explorer, `keywords` extra words the code highlighter colours (letters, digits,
  `_` only).
- `features`: the Studio sections the port has. **Every port lists all of them**; the list exists so a port in the
  middle of catching up hides what it lacks instead of showing a broken section. Without `features` the page shows
  everything. Names (tab.section):
  `overview.summary overview.env overview.cache routes.pages routes.endpoints routes.rpc routes.services
  routes.playground graph auth.impersonation auth.matrix auth.global auth.builtin db.tables db.sql db.migrations
  db.queue ui.catalog ui.remote ui.crud ui.export ui.install profiler diagnostics`.
  A tab is hidden when none of its sections is listed.
- `text`: hints and samples in the port's syntax. Values are **HTML written by the port** (trusted; never put user
  data in them); the page inserts them as they are, except `rpcPlaceholder` and `bundlePlaceholder`, which it escapes
  (they go into attributes).

| Key | Where | lyn-php |
|-----|-------|---------|
| `envEmpty` | Environment, no variables | `No .env variables loaded via Env::load()` |
| `cacheEmpty` | Cache, nothing cached | `Nothing is cached. Keep a slow result with <code>Cache::remember(key, seconds, fn)</code>.` |
| `servicesEmpty` | Microservices, none | `No remote microservices registered. Call <code>Mesh::register(...)</code> in bootstrap.php.` |
| `rpcPlaceholder` | RPC Playground input | `Server function name (e.g. App\Ui\save)` |
| `middlewareEmpty` | Global stack, empty | `No global middlewares registered via <code>$app->use(...)</code>.` |
| `accountsEmpty` | Impersonation, no accounts | `No accounts discovered. Connect a DB with a <code>users</code> table or ...` |
| `dbNotConnected` | Database tab, no connection | `No database connected. Call <code>Db::connect('sqlite:...')</code> in your bootstrap file.` |
| `queueEmpty` | Queue, no jobs | `... Dispatch jobs with <code>dispatch('job_name', [...])</code>.` |
| `queueProgressEmpty` | Queue, no progress | `... Call <code>$job->progress($pct, $msg)</code> inside a job handler.` |
| `crudAuthLabel` | CRUD generator checkbox | `Protect with <code>#[Auth]</code>` |
| `bundlePlaceholder` | Install Bundle textarea | `{"schema":"lyn-ui/v1","name":"MyCard","source":"<?php ..."}` |

The exact lyn-php texts are in `src/Dev/PortInfo.php`.

## 3. Admin Console

### Routes and guards

All paths are under the prefix (default `/_lyn/admin`, configurable). In order:

1. **Host**: in loopback dev mode (no guard, ability, authenticator or `LYN_ADMIN_PASSWORD(_HASH)`), Host must be
   `localhost`, `*.localhost`, an IP or an allowed name (`LYN_ADMIN_HOSTS`, `allowedHosts`); when guarded, Host is
   checked only against allowed names, if any. `403 {"ok":false, "error"}`.
2. **Loopback dev mode**: the peer must be loopback, `403` otherwise.
3. `GET|HEAD <prefix>/login`: the sign-in page (`405`, `Allow: GET, HEAD` for other methods).
4. `<prefix>/api/login`, `/api/logout`, `/api/dev-login`: the **admin call** check, then the action (no session
   needed).
5. **Access**: a guard must return exactly `true` (page: `403` forbidden page, reason "Your request was rejected by
   the configured admin guard."; API: `403 {"ok":false,"error":"Forbidden"}`). With an ability: signed in (admin
   session or the app's own) and `can(ability)`, else the login page (or `302` to the app's login when the built-in
   login is off) / `401 {"ok":false,"error":"Unauthenticated"}`, and `403` without the ability. With login required
   (authenticator, env password, `requireLogin`, or a users table): an admin session, else as above. Loopback dev
   mode: loopback peer. Otherwise `403`.
6. `GET|HEAD <prefix>`: `admin.html`. `<prefix>/api/<action>`: admin call check, then the action. Else `404`.

**Admin call**: header `X-Lyn-Admin: 1` (`403`), `Sec-Fetch-Site` when sent `same-origin` or `none` (`403`), and an
`Origin` (other than `null`) must match `Host` (`403`).

Errors: `{"ok": false, "error": "..."}`. A `RuntimeException`-like "argument" error is `422`; an RPC error its own
status; anything else `500` with the message in development and `Internal Server Error` in production.

### Sign-in

- `POST api/login` `{email | username, password}` → `{ok:true, user:{id, name, email, role}}`. Rate limits: 10
  attempts per 60 s per address (`429`, `Retry-After`), and 20 per 300 s per account from addresses that haven't
  signed in to it in the last 30 days. Backends, first that applies: the app's authenticator; `LYN_ADMIN_USER` or
  `LYN_ADMIN_EMAIL` (default `admin`) with `LYN_ADMIN_PASSWORD_HASH` or `LYN_ADMIN_PASSWORD`; the users table (with no
  ability configured, the account's `role` must be one of `admin super superadmin super_admin owner`). Unknown
  account: still spend a password hash's time. `422` without both fields, `401` wrong, `403` not an administrator /
  missing ability, `400` no backend. The session id is regenerated; the session remembers a mark of the password
  so that changing it (or the role) signs the session out.
- `POST api/logout` → `{ok:true}`.
- `POST api/dev-login` `{id}` → `{ok:true, user}`: only in loopback dev mode, not in production, from a loopback
  peer, and only for an account whose role is an administrator's (`403` otherwise, `422` without id).

### `GET api/schema`

```json
{
  "ok": true, "title": "Lyn Admin", "prefix": "/_lyn/admin", "rpcPath": "/_lyn/rpc", "studioUrl": "/_lyn/studio",
  "mode": "guarded" | "dev-loopback", "loggedIn": true, "loginAvailable": true,
  "user": {"id": 1, "name": "Ada", "email": "ada@example.com", "role": "admin"} | null,
  "framework": {"name": "Lyn PHP", "id": "lyn-php", "lang": "php", "version": "0.13.0", "fileExt": ".lyn",
                "runtime": "PHP", "runtimeVersion": "8.4.1", "componentsRepo": "...", "keywords": [...]},
  "features": ["groups", "login", "devLogin", "rbac", "rbac.inspect", "docs", "csv.import", "csv.export"],
  "text": {"emptyTitle": "...", "...": "..."},
  "rbacSummary": {"permissions": 12, "roles": 3, "groups": 1},
  "counts": {"total": 9, "groups": 3, "endpoints": 4, "rpcs": 2, "adminRpcs": 3, "byType": {"table": 2}},
  "groups": [{"name": "Users", "slug": "users", "icon": "users", "order": 2, "description": "", "count": 3, "types": ["table"]}],
  "items": [item]
}
```

With an ability or guard, items the user may not use are left out. An **item**:

```json
{
  "id": "endpoint:GET:/api/admin/users" | "rpc:Ns\\fn" | "admin_rpc:Ns\\fn" | "registered:<id>",
  "kind": "endpoint" | "rpc" | "admin_rpc" | "registered",
  "group": "Users", "groupSlug": "users", "groupOrder": null,
  "type": "table" | "stats" | "chart" | "log" | "detail" | "form" | "import" | "action" | "custom",
  "title": "All Users", "description": "", "icon": null, "order": 100, "ability": "admin" | null,
  "method": "GET", "path": "/api/admin/users" | null, "fn": "Ns\\fn",
  "placeholders": ["userId"], "hasUpload": false, "columns": ["name", "email"],
  "attributes": ["#[Auth('admin')]"], "source": "ui/api/Admin.lyn:12",
  "confirm": null, "danger": false, "autoLoad": true, "submitLabel": "Load", "discovery": "attribute" | "registered" | "convention",
  "params": [{
    "name": "role", "label": "Role", "valueType": "string", "input": "text",
    "source": "query" | "path" | "body" | "file", "required": false, "nullable": false, "default": "",
    "placeholder": null, "help": null, "options": [{"value": "a", "label": "A"}],
    "min": null, "max": null, "step": null, "rows": 3
  }]
}
```

`valueType` is one of `int float bool string array mixed` (the page converts form values by it); `input` one of
`text number checkbox select textarea json email password date datetime-local url tel color file`. lyn-php also
sends the same value as `phpType`; other ports need not.

### `POST api/invoke`

`{id, args: {name: value}}` → `{ok:true, status:200, result, durationMs}`. The item's ability and the target's own
auth, rate-limit and middleware rules apply; a validation error is `422 {ok:false, status:422, error, errors:{field:[...]}, durationMs}`,
an RPC error `{ok:false, status, error, data?, durationMs}` with its status. Endpoints (`kind: "endpoint"`) that take
an upload are called by the page directly at their own URL (`multipart/form-data`), public RPCs through `rpcPath`.

### Access control (feature `rbac`)

Only for administrators and holders of `admin.rbac` (`403` otherwise). Someone who isn't an administrator may only
grant permissions they hold (`403` naming the permission).

| Action | Method | Request | Response |
|--------|--------|---------|----------|
| `rbac` | GET | | `{ok, dbAvailable, permissions:[{key, label, category, description, sources:[{kind, tag?, file?, line?}], custom}], roles:[{id, name, slug, description, permissions:[key]}], groups:[{id, name, slug, description, roleIds, memberIds, effectivePermissions}], users:[{id, name, email, role}]}` |
| `rbac/permissions` | POST / DELETE | `{key, label, category, description}` / `{key}` | `{ok, permission}` / `{ok, deleted}` |
| `rbac/roles` | POST / DELETE | `{id?, name, slug?, description, permissions:[key]}` / `{id}` | `{ok, role}` / `{ok, deleted}` |
| `rbac/groups` | POST / DELETE | `{id?, name, slug?, description, roleIds, memberIds}` / `{id}` | `{ok, group}` / `{ok, deleted}` |
| `rbac/inspect` | GET | query `userId`, `check?` | `{ok, user:{id, name, email, role}, roles, groups, effectivePermissions, check?:{key, allowed}}` |

Permission `sources[].kind`: `jsx_tag`, `jsx_component`, `jsx_flow`, `component_body`, `component_attr`, `custom`.

### `GET api/docs` (feature `docs`)

`{ok:true, sections:[{id, label, icon, keywords, html}]}`: the Docs tab, written for the port's language. Section
ids, in this order: `quickstart discovery attributes groups types fields csv rbac security`. `icon` is one of the
page's icon names, `keywords` words the topic search matches. `html` is trusted HTML using the page's classes
(`card`, `card-head`, `pad`, `grid`, `stat`, `doc-flow`, `doc-step`, `doc-callout`, `doc-sub`, `tbl-wrap`,
`icon-grid`, `badge b-get|b-post|b-warn|b-err|b-attr`, ...) and these tokens, which the page fills in:

| Token | Becomes |
|-------|---------|
| `{{icon:<name>:<size>}}` | the inline SVG icon |
| `{{copy}}` | the Copy button of a code block; write code blocks as `<div class="code-wrap">{{copy}}<pre>escaped code</pre></div>` |
| `{{prefix}}`, `{{rpcPath}}`, `{{mode}}` | the schema's values, escaped |
| `{{count:total}}`, `{{count:endpoints}}`, `{{count:groups}}`, `{{count:rpcsAll}}` | the schema's counts (`rpcsAll` = rpcs + adminRpcs) |
| `{{widget:discoveryRows}}` | the rows of the live discovery table (8 columns) |

lyn-php keeps its docs in `src/Admin/admin-docs.json`: a port translates the samples to its syntax and keeps the
structure.

### `text` (Admin)

| Key | Where | Kind |
|-----|-------|------|
| `emptyTitle` | Overview with nothing discovered: card title | HTML |
| `emptyIntro` | same: the paragraph | HTML |
| `emptyCode` | same: the code sample | plain text (the page escapes it) |
| `discoveryAttribute` | badge of items found by the admin attribute/annotation | HTML |
| `discoveryRegistered` | badge of items registered in code | HTML |
| `groupSnippet` | Tab Docs: config sample (plain text) with `{name}` (raw), `{nameJson}`, `{iconJson}`, `{descriptionJson}` (JSON strings), `{order}`, `{nextOrder}`, `{slug}`, `{slugIdent}` (slug with non-alphanumerics as `_`) | text |
| `permissionAttr` | label of permission source `component_attr` | HTML |
| `rbacDbWarn` | Access Control without a database | HTML |
| `rbacNoPermissions` | Access Control, no permission objects | HTML |

### `features` (Admin)

`groups login devLogin rbac rbac.inspect docs csv.import csv.export`. Every port lists all of them. The page hides
the Access Control tab without `rbac` and the Docs tab, button and sidebar without `docs`.

## 4. Checklist for a port

1. Copy the five files; add the hash test.
2. Serve them with the placeholders above, one pass, with the headers above.
3. Implement every Studio action and the Admin routes with the same guards, statuses and JSON shapes.
4. `overview` and `schema` carry `framework`, `features` (all) and `text` in the port's syntax; `api/docs` the
   nine sections.
5. Test: served page equals the file apart from its placeholders; the files' hashes equal lyn-php's.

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
their SHA-256 with lyn-php's (`HASHES` in `tests/SharedUiTest.php`). Never edit a copy: change lyn-php's file and copy
it again to every port.

The files contain no language-specific text. Everything that differs between ports (the framework's name, version,
language and file extension, code samples, API names in hints, the Docs tab) comes from the API below.

### Placeholders

Fill them in **one pass** (PHP `strtr()`; elsewhere: scan the file once and replace each placeholder as you meet
it), so a value that happens to contain another placeholder's name is left alone. Nothing else in the file changes.

| Placeholder | Value |
|-------------|-------|
| `__STUDIO_GRAPH_JS__` | the whole content of `studio-graph.js`, as it is |
| `__BASE_JSON__` | the Admin prefix (default `/_lyn/admin`) as a JSON string, script-safe: `<`, `>`, `&`, `'`, `"` escaped as `\u003C`, `\u003E`, `\u0026`, `\u0027`, `\u0022`; `/` not escaped. Example: `"/_lyn/admin"` |
| `__ADMIN_TITLE__` | the console's title, HTML-escaped (`& < > " '`). Default `"<name> Admin"` with lyn.json's `name`, `Lyn Admin` without one |
| `__ADMIN_PREFIX__` | the Admin prefix, HTML-escaped |
| `__LOGIN_JSON__` | `{"studioUrl": string\|null, "devAccounts": [{"id": string, "name": string\|null, "email": string\|null, "role": string\|null}], "openAtLocalhost"?: true}`, script-safe JSON as for `__BASE_JSON__`, also when a value holds bytes that aren't valid UTF-8 (replace them: an empty placeholder is a syntax error and the page dies). An `id` may be a number too: `dev-login` gets it back as it was sent. `studioUrl` shows a Studio link; `devAccounts` shows the quick sign-in list; send `[]` unless every condition of `dev-login` holds; `openAtLocalhost` is there when all of them hold except the Host, and shows where the quick sign-in works |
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
   isn't checked; with a guard and allowed names, only those. No `Host` header: allowed. Refused: `403 {"error"}`, also
   when the value isn't UTF-8 or has a NUL in it (never a `500`; the same goes for `Origin` and `Sec-Fetch-Site`).
2. **Cross-site**: `Sec-Fetch-Site: cross-site`, or a value browsers don't have → `403`. An `Origin` (other than `null`) whose host:port differs
   from `Host` (default ports 80/443 by scheme) → `403`.
3. **Who**: with a guard, only a guard that returns exactly `true` lets the request in (`403 {"error":"Forbidden"}`).
   Without one, only a **local visitor**: `403` otherwise.
4. `GET /_lyn/studio` (or `/_lyn/studio/`) is the page; `/_lyn/studio/api/<action>` the API; anything else `404`.

**Local visitor** (lyn-php: `Lyn\Http\LocalVisitor`, one function for Studio, the Admin Console and its quick sign-in).
A loopback connection doesn't show that the visitor is the developer: a tunnel or proxy on the same computer connects
from there for people anywhere. A visitor is local only when all of this holds:

- the address that **connected** is loopback (`127.0.0.0/8`, `::1`, `::ffff:127.0.0.1`): never the client address a
  trusted-proxies setting works out;
- every address in `X-Forwarded-For`, `X-Real-IP`, `CF-Connecting-IP`, `True-Client-IP`, `X-Client-IP`,
  `X-Cluster-Client-IP`, `Fly-Client-IP` and `Forwarded` (`for=`) is loopback too. Each part is one address with an
  optional port; anything else (`unknown`, a quote left open) counts as remote;
- `X-Forwarded-Host` and `Forwarded`'s `host=`, when sent, are a local name or the same as `Host`.

A `Host` is a name (or an IPv4 address, or an IPv6 one in brackets) with maybe `:` and a port, and nothing else: read
all of it, so that `localhost:80@evil.test` and `[::1].evil.test` are no names of this computer.

Compare header names with every character other than letters and digits read as `-`: CGI-style servers give
`X_Forwarded_For` and `X.Forwarded.For` the name of the real header, so look at the names as they were sent. Headers
only ever make a visitor less local. A port's own dev proxy must pass the visitor on (lyn-hmr: `hmr/visitor.go`). Raw TCP
forwards and proxies that send none of these headers can't be told from the developer: the docs have to say so.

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

| Action | Guard | Request | Refused with |
|--------|-------|---------|--------------|
| `overview` | read | | |
| `routes` | read | | |
| `graph` | read | | |
| `services` | read | | |
| `middlewares` | read | | |
| `impersonation` | read | | |
| `impersonation/start` | mutation | `{id?, email?}` | `400` without id or email; `404` no such account (the session stays as it was); `409` when the app decides itself who is signed in and gave no way to switch |
| `impersonation/stop` | mutation | | |
| `env/reveal` | mutation | `{key}` | `404` for a key `.env` didn't load |
| `db/tables` | read | | |
| `db/rows` | read | query `table`, `page` (1), `perPage` (25, max 100) | `400` not connected, `404` unknown table |
| `db/query` | mutation | `{sql, allowWrite?: bool}` | `400` not connected or no SQL; `403` for anything but a single read-only SELECT without `allowWrite`: `Not run, because <why>. To run it anyway, enable "Allow write queries"` |
| `migrations` | read | | |
| `migrations/run` | mutation | | `400` not connected |
| `migrations/rollback` | mutation | (the last batch) | `400` not connected |
| `queue` | read | | |
| `queue/work` | mutation | `{queue?, maxJobs? (25, max 100)}` | `400` not connected |
| `queue/retry` | mutation | `{id}` or `{all: true}` | `400` without either, `404` no failed job has this id |
| `queue/forget` | mutation | `{id}` or `{all: true}` | as `queue/retry` |
| `cache` | read | | |
| `cache/forget` | mutation | `{key}` | `422` without key |
| `cache/flush` | mutation | | |
| `profiler` | read | | |
| `profiler/clear` | mutation | | |
| `ui/catalog` | read | | |
| `ui/remote` | studio call | query `repo`, `branch`, `refresh=1` | |
| `ui/remote/preview` | studio call | query `file`, `repo`, `branch` (or a commit) | `400` without file |
| `ui/remote/demo` | frame | query `file`, `demo`, `repo`, `branch` (or a commit) | see [Remote demos](#remote-demos) |
| `ui/remote/install` | mutation | `{file, repo?, branch?, commit? (40/64 hex), force?}` | `400` without file, `422` for another `commit` |
| `ui/add` | mutation | `{name, force?}` | `400` without name |
| `ui/crud` | mutation | `{model, fields?, virtual?, auth?, force?}` | `400` without model |
| `ui/export` | mutation | `{file, name?, version?, author?, description?}` | `400` without a path or with `..`, `404` when it isn't a source file of the project |
| `ui/install` | mutation | `{bundle (JSON text), force?}` | `400` without bundle |
| `diagnostics` | read | | |

For every action: `400 {"error":"Send a JSON object"}` when the body is something else (an empty body is an object
without fields), and `422` naming the field when one has the wrong type. A field is never converted from a list or an
object, and a flag is on only for `true` (or `1`).

### Answers

How to read them: `name: type`; `name?` may be missing; `A|B` is one of both; `[T]` is a list; `{<name>: T}` is an
object with any names; `"text"` is that text. `number` is a JSON number, never a text of digits. lyn-php's
`tests/StudioApiDocTest.php` reads these blocks and compares them with what lyn-php answers, names and types, so they
are right as they stand; a port can do the same.

```shapes
overview = {
  root: string, navigation: "spa"|"mpa", phpVersion?: string,
  filesCount: number, componentsCount: number, interactiveComponentsCount: number, staticComponentsCount: number,
  pagesCount: number, endpointsCount: number, serverFunctionsCount: number,
  dbConnected: bool, dbDriver: string|null, tablesCount: number,
  recentRequests: number, recentErrors: number,
  lastCompile: null|{durationMs: number, compiledFiles: number, totalFiles: number, time: string, timestamp: number},
  refreshMs: number,
  env: [{key: string, value: string, masked: bool}],
  framework: {
    name: string, id: string, lang: string, version: string, fileExt: string, runtime: string, runtimeVersion: string,
    componentsRepo: string, keywords: [string]
  },
  features: [string],
  text: {<key>: string}
}
routes = {
  pages: [{method: "GET", path: string, component: string, layouts: [string], attributes: [string]}],
  endpoints: [{
    method: string, path: string, function: string, attributes: [string],
    params: [{name: string, type: string|null, optional: bool, nullable?: bool, variadic?: bool, byRef?: bool}]
  }],
  serverFunctions: [{
    function: string, path: string, line: number, callers: [string], signature: string, attributes: [string],
    params: [{name: string, type: string, optional: bool}]
  }]
}
graph = {
  components: [{
    id: string, name: string, file: string, line: number, kind: "page"|"layout"|"component", route: string|null,
    layouts: [string],
    props: [{name: string, type: string, required: bool, default: string|null}],
    renders: [{component: string|null, tag: string, props: [string], line: number}],
    contexts: [{id: string, key: string, kind: "client"|"server", access: "read"|"write", variable?: string}]
  }],
  contexts: [{id: string, key: string, kind: "client"|"server", default: string|null, readers: [string], writers: [string]}],
  problems: [{file: string, line: number, message: string}]
}
services = {
  self: string,
  services: [{
    name: string, url: string, urls: [string], replicas: number, prefixes: [string], timeoutSeconds: number,
    retries: number, signed: bool
  }]
}
middlewares = {
  global: [string],
  builtin: [{name: string, usage: string, description: string}],
  routes: [{
    kind: "page"|"endpoint"|"rpc", method: string, target: string, symbol: string, middlewares: [string], protected: bool
  }]
}
impersonation = {
  currentUser: null|{<field>: any}, isImpersonating: bool, impersonatorId: number|string|null,
  accounts: [{id: number|string, <field>: any}]
}
impersonation/start = {
  ok: true, currentUser: null|{<field>: any}, isImpersonating: bool, impersonatorId: number|string|null
}
impersonation/stop = {
  ok: true, currentUser: null|{<field>: any}, isImpersonating: bool, impersonatorId: number|string|null
}
env/reveal = {key: string, value: string}
db/tables = {
  connected: bool, driver?: string,
  tables: [{
    name: string, rows: number|null, error?: string,
    columns: [{name: string, type: string, nullable: bool, default: string|null, pk: bool}]
  }]
}
db/rows = {
  items: [{<column>: any}], total: number, page: number, perPage: number, lastPage: number, hasMore: bool,
  columns: [{name: string, type: string, nullable: bool, default: string|null, pk: bool}]
}
db/query = {type: "select", rows: [{<column>: any}], count: number, durationMs: number}
         | {type: "statement", affected: number, durationMs: number}
migrations = {
  connected: bool, directory?: string,
  migrations: [{migration: string, status: "ran"|"pending", batch: number|null, ran_at: string|null}]
}
migrations/run = {
  ok: true, applied: [string],
  migrations: [{migration: string, status: "ran"|"pending", batch: number|null, ran_at: string|null}]
}
migrations/rollback = {
  ok: true, rolledBack: [string],
  migrations: [{migration: string, status: "ran"|"pending", batch: number|null, ran_at: string|null}]
}
queue = {
  connected: bool, initialized: bool,
  stats: null|{pending: number, delayed: number, reserved: number, failed: number, queues: {<queue>: number}},
  jobs: [{
    id: number|string, queue: string, name: string, payload: any, attempts: number, maxAttempts: number,
    priority: number, availableAt: number, reservedAt: number|null, reservedBy: string|null, uniqueKey: string|null,
    lastError: string|null, createdAt: number
  }],
  failed: [{
    id: number|string, queue: string, name: string, payload: string, attempts: number, exception_class: string,
    error_message: string, trace: string|null, failed_at: number
  }],
  progress: [{
    jobId: number|string, queue: string, name: string, status: string, progress: number, message: string,
    result: any, error: string|null, updatedAt: number
  }]
}
queue/work = {
  ok: true, processed: number,
  stats: {pending: number, delayed: number, reserved: number, failed: number, queues: {<queue>: number}}
}
queue/retry = {
  ok: true, retried: number, jobId?: number|string,
  stats: {pending: number, delayed: number, reserved: number, failed: number, queues: {<queue>: number}}
}
queue/forget = {
  ok: true, removed: number,
  stats: {pending: number, delayed: number, reserved: number, failed: number, queues: {<queue>: number}}
}
cache = {
  store: string, listed: bool, entries: [{key: string, bytes: number, expiresAt: number|null}], now: number,
  error: string|null
}
cache/forget = {ok: bool}
cache/flush = {ok: bool}
profiler = {
  entries: [{
    id: string, time: string, timestamp: number, method: string, uri: string, path: string, ip: string, status: number,
    durationMs: number, memoryMb: number,
    route: null|{kind: "page"|"endpoint"|"rpc", pattern?: string, handler: string, params: {<name>: any}},
    params: {query: {<name>: any}, route: {<name>: any}, body: any, rpc: any},
    headers: {<name>: string},
    context: {user: null|{<field>: any}, isImpersonating: bool, values: {<key>: any}},
    response: {status: number, size: number, headers: {<name>: string}, preview: any},
    queryCount: number, totalSqlMs: number,
    queries: [{connection: string, sql: string, bindings: any, durationMs: number, rows: number, time: number}],
    error: string|null
  }]
}
profiler/clear = {ok: true}
ui/catalog = {
  catalog: [{name: string, version: string, category: string, description: string, tags: [string], installed: bool}],
  componentsDir: string, componentsNamespace: string, tables: [string], files: [string]
}
ui/remote = {
  repo: string, branch: string, commit: string|null, source: string, empty: bool, cached: bool,
  categories: [string], tags: [string],
  items: [{
    name: string, version: string, description: string, category: string, author: string, website: string|null,
    contributedAt: string, tags: [string], file: string, demo: string|null, docs: string|null, faq: string|null,
    image: string|null, imageUrl: string|null, kind: string, installed: bool
  }],
  componentsDir: string, componentsNamespace: string
}
ui/remote/preview = {
  file: string, kind: "lyn"|"markdown"|"bundle", source: string, bundle: null|{<field>: any}, repo: string,
  branch: string, commit: string, url: string, sha256: string
}
ui/remote/install = {ok: true, path: string, namespace: string, commit: string, sha256: string}
ui/add = {ok: true, path: string, namespace: string}
ui/crud = {ok: true, path: string, component: string, table: string, route: string|null, mode: string}
ui/export = {
  ok: true,
  bundle: {
    schema: "lyn-ui/v1", name: string, version: string, description: string, author: string, license: string,
    tags: [string], components: [string], source: string, requires?: [string]
  }
}
ui/install = {ok: true, path: string, namespace: string}
diagnostics = {files: number, problems: [{message: string, file: string, line: number, column: number}]}
```

- `routes`: `signature` is how the port writes the call, e.g. `App\Ui\save(string $title)`; `attributes` are display
  strings such as `#[Auth('admin')]`. `middlewares.builtin` is in the port's syntax.
- `graph` is what `studio-graph.js` draws (`LynGraph.mount(el, data)`).
- `impersonation.accounts`: up to 50, each the account without its password.
- `db/tables`: a table that can't be read has `rows: null`, no columns and `error`; the others are still listed. Every
  name works: `order-items`, `select`, one with a quote or an emoji.
- `db/rows`, `db/query`: a binary value is a text that says so; a whole number past 2^53 is a text (JavaScript would
  round it). `db/query` sends the first 200 rows and `count` of what it read. Reads run read-only (lyn-php: `SqlGuard`),
  and the connection isn't left read-only for the app.
- `queue`: 50 jobs, 50 failed ones, 25 progress records. A failed job's `payload` is its JSON text.
- `cache`: keys only, never values; at most 200.
- `profiler`: newest first, at most 50 queries each. Secrets are redacted wherever they are: headers, parameters,
  bodies (also cut off or invalid ones) and the positional arguments of server functions, by the parameter's name.
- `ui/export`: `requires` lists the project's components that this one uses; an install says which are missing.

### Values

These hold for both APIs, and lyn-php has a test for each:

- **Numbers are JSON numbers**: counts, sizes, durations, lines, and times (Unix seconds, `now` and `expiresAt` too). A
  page that gets `"5"` shows it, but compares and adds it wrongly. Exceptions: a whole number past 2^53 is a text, and
  `time` and `ran_at` are texts for people.
- **Ids are numbers or texts**, whatever the port's queue or table has. The page sends an id back exactly as it got it,
  type included: `queue/retry`, `queue/forget`, `impersonation/start`, `dev-login`, `rbac/*`. Compare ids as texts, and
  never convert a text to a number to look it up (`"abc"` isn't `0`, `"7x"` isn't `7`).
- **`website` is an `http:` or `https:` URL or `null`.** The library is a repository anyone may contribute to: any other
  scheme (`javascript:`, `data:`) is dropped by the server, and the page checks again before it makes a link.
- **Text is text.** The page escapes every value it shows, whatever its type. Only `text`, `api/docs` and what this
  document calls HTML are inserted as they are: never put data in them.
- **An answer is always valid JSON.** Bytes that aren't UTF-8 (a table's old data, a file's name) are replaced, not
  dropped, and never make the answer empty.
- An empty map may be `[]` (PHP's `json_encode([])`) or `{}`: the pages take both.

### Remote demos

`ui/remote/demo` runs code from a repository: `component` and `demo` are compiled and rendered on the developer's
machine, so whoever can push to the repository can run code there. The pages and every port treat it as that:

- **The page asks first.** For a repository other than `framework.componentsRepo` the Live Demo tab says that it will
  run that repository's code, and loads the frame only after a click.
- **A frame of its own.** `<iframe sandbox="allow-scripts" referrerpolicy="no-referrer">`, never `allow-same-origin`:
  the demo's JavaScript can't read Studio, the app's cookies or its storage. The answer says the same for when it is
  opened by itself: `Content-Security-Policy: sandbox allow-scripts; frame-ancestors 'self'; form-action 'none';
  base-uri 'none'`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff`,
  `Cache-Control: no-store`, on errors too.
- **A process of its own.** Never compile or run it in the server's process. Start a separate one with an allow-listed
  environment (no `.env`, no keys or tokens), a new temporary folder as its working folder and home, removed afterwards,
  a time limit (10 s) and limits on output and memory; kill the whole process group when it goes over one. Where the
  language can also restrict files, programs and network, do so. It is a layer, not a container: keep the click.
- **What limits it is a list of what it may use**, not of what is harmful. A demo that can open any connection is out:
  it calls Studio's own API at `127.0.0.1` with the header and reads every secret. In lyn-php a list of forbidden
  functions left `SoapClient`, `mysqli` and `socket_addrinfo_connect()`, so now only the extensions a render needs stay,
  and a PHP that can't drop the others doesn't run it.
- **It can't write files** once its code runs: a native library it wrote could be loaded, past every limit of the
  language. (lyn-php: `RLIMIT_FSIZE` 0; its output goes through a pipe. Read it from no place the demo can reach: with a
  FIFO there, reading it never ends.)
- **Use the operating system's sandbox where there is one**: on macOS `/usr/bin/sandbox-exec` is always there (no
  network, no other programs, only its folder and the language's own files).
- Answers: `200` the HTML page; `400` text without `file` or `demo`; `500` text with what went wrong (it didn't
  compile, it was stopped). The demo is from the commit the component is from.

### `overview`

(`phpVersion` is lyn-php's own; other ports leave it out.)

- `framework.id` is the port's package name (`lyn-go`, `lyn-ruby`, ...), `lang` its language (used to pick code
  highlighting), `runtime`/`runtimeVersion` what the "Version" card shows (`Go`, `go1.23.1`), `componentsRepo` the
  default repository of the Online Explorer, `keywords` extra words the code highlighter colours (letters, digits,
  `_` only).
- `features`: the Studio sections the port has. **Every port lists all of them**; the list exists so a port in the
  middle of catching up hides what it lacks instead of showing a broken section. A hidden section can't be opened
  either: not by its tab, a link (`#auth/matrix`), the menu or the address of an old bookmark; the page goes to the
  first section there is. Without `features` the page shows everything. Names (tab.section):
  `overview.summary overview.env overview.cache routes.pages routes.endpoints routes.rpc routes.services
  routes.playground graph auth.impersonation auth.matrix auth.global auth.builtin db.tables db.sql db.migrations
  db.queue ui.catalog ui.remote ui.crud ui.export ui.install profiler diagnostics`.
  A tab is hidden when none of its sections is listed.
- `framework`, `features` and `text` may change while the page is open (the server restarted): the page takes them from
  every `overview` answer.
- `text`: hints and samples in the port's syntax. Values are **HTML written by the port** (trusted; never put user
  data in them); the page inserts them as they are, except `rpcPlaceholder` and `bundlePlaceholder`, which it escapes
  (they go into attributes).

| Key | Where | lyn-php |
|-----|-------|---------|
| `envEmpty` | Environment, no variables | `No .env variables loaded via Env::load()` |
| `cacheEmpty` | Cache, nothing cached | `Nothing is cached. Keep a slow result with <code>Cache::remember(key, seconds, fn)</code>.` |
| `servicesEmpty` | Microservices, none | `No remote microservices registered. Call <code>Mesh::register('billing', 'http://.../rpc', prefixes: ['Billing\\'])</code> in app/boot.php.` |
| `rpcPlaceholder` | RPC Playground input | `Server function name (e.g. App\Ui\save)` |
| `middlewareEmpty` | Global stack, empty | `No global middlewares registered via <code>$app->use(...)</code>.` |
| `accountsEmpty` | Impersonation, no accounts | `No accounts discovered. Connect a DB with a <code>users</code> table or ...` |
| `dbNotConnected` | Database tab, no connection | `No database connected. Call <code>Db::connect('sqlite:...')</code> in app/boot.php.` |
| `queueEmpty` | Queue, no jobs | `... Dispatch jobs with <code>dispatch('job_name', [...])</code>.` |
| `queueProgressEmpty` | Queue, no progress | `... Call <code>$job->progress($pct, $msg)</code> inside a job handler.` |
| `crudAuthLabel` | CRUD generator checkbox | `Protect with <code>#[Auth]</code>` |
| `bundlePlaceholder` | Install Bundle textarea | `{"schema":"lyn-ui/v1","name":"MyCard","source":"<?php ..."}` |

The exact lyn-php texts are in `src/Dev/PortInfo.php`.

## 3. Admin Console

### Routes and guards

All paths are under the prefix (default `/_lyn/admin`, configurable). In order:

1. **Host**: the name must be `localhost`, `*.localhost`, an IP address or an allowed name (`LYN_ADMIN_HOSTS`,
   `allowedHosts`) in development, also when `LYN_ADMIN_PASSWORD(_HASH)` is configured: a password doesn't stop another
   site's page from reaching this machine under a name of its own. With a guard, ability or authenticator, or a password
   on a server (production), Host is checked only against allowed names, if there are any. No `Host` header: allowed.
   `403 {"ok":false, "error":"Lyn Admin does not answer to Host '...'. ..."}`.
2. **Loopback dev mode** (development with no guard, ability, authenticator or `LYN_ADMIN_PASSWORD(_HASH)`): the
   visitor must be local (see Studio's guards), `403` otherwise.
3. `GET|HEAD <prefix>/login`: the sign-in page (`405`, `Allow: GET, HEAD` for other methods).
4. `<prefix>/api/login`, `/api/logout`, `/api/dev-login`: the **admin call** check, then the action (no session
   needed).
5. **Access**: a guard must return exactly `true` (page: `403` forbidden page, reason "Your request was rejected by
   the configured admin guard."; API: `403 {"ok":false,"error":"Forbidden"}`). With an ability: signed in (admin
   session or the app's own) and `can(ability)`, else the login page (or `302` to the app's login when the built-in
   login is off) / `401 {"ok":false,"error":"Unauthenticated"}`, and `403` without the ability. With login required
   (authenticator, env password, `requireLogin`, or a users table): an admin session, else as above. Loopback dev
   mode: a local visitor. Otherwise `403`.
6. `GET|HEAD <prefix>`: `admin.html`. `<prefix>/api/<action>`: admin call check, then the action. Else `404`.

**Admin call**: header `X-Lyn-Admin: 1` (`403`), `Sec-Fetch-Site` when sent `same-origin` or `none` (`403`), and an
`Origin` (other than `null`) must match `Host` (`403`).

Errors: `{"ok": false, "error": "..."}`. A body that isn't a JSON object is `400`; a field of the wrong type, or a value
that isn't allowed, `422`; an RPC error its own status; anything else `500` with the message in development and
`Internal Server Error` in production.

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
- `POST api/dev-login` `{id}` → `{ok:true, user}`: a developer's sign-in without a password. It works, and the sign-in
  page lists accounts, only while **all** of these hold; `403` and an empty list otherwise:
  1. development: the app runs in dev mode and `APP_ENV` isn't `production`;
  2. nothing says who may come in: no guard, ability or authenticator, and no `LYN_ADMIN_PASSWORD(_HASH)`;
  3. the visitor is local (see Studio's guards);
  4. the `Host` is `localhost`, `*.localhost` or a loopback address (an allowed name isn't enough: it may be a
     tunnel's), or there is none;
  5. the account's role is an administrator's.

  `422` without id. The session is a quick one: it carries a mark, and is over as soon as a request comes in for which
  one of 1 to 4 doesn't hold, or the account changed. A session without a mark, made before there were marks, is over too.

### `GET api/schema`

```shapes
schema = {
  ok: true, title: string, prefix: string, rpcPath: string, studioUrl: string|null, phpVersion?: string,
  mode: "guarded"|"dev-loopback", loggedIn: bool, loginAvailable: bool,
  user: null|{id: number|string|null, name: string|null, email: string|null, role: string|null},
  framework: {
    name: string, id: string, lang: string, version: string, fileExt: string, runtime: string, runtimeVersion: string,
    componentsRepo: string, keywords: [string]
  },
  features: [string],
  text: {<key>: string},
  rbacSummary: {permissions: number, roles: number, groups: number},
  counts: {
    total: number, groups: number, endpoints: number, rpcs: number, adminRpcs: number, byType: {<type>: number}
  },
  groups: [{
    name: string, slug: string, icon: string, order: number, description: string, count: number, types: {<type>: number}
  }],
  items: [{
    id: string, kind: "endpoint"|"rpc"|"admin_rpc", group: string, groupSlug: string, groupOrder: number|null,
    type: "table"|"stats"|"chart"|"log"|"detail"|"form"|"import"|"action"|"custom",
    title: string, description: string, icon: string, order: number, ability: string|null,
    method: string, path: string|null, fn: string, placeholders: [string], hasUpload: bool, columns: [string],
    attributes: [string], source: string, confirm: string|null, danger: bool, autoLoad: bool, submitLabel: string,
    discovery: "attribute"|"registered"|"convention",
    params: [{
      name: string, label: string, phpType?: string, valueType: string, input: string,
      source: "query"|"path"|"body"|"file"|"arg", required: bool, nullable: bool, default: any,
      placeholder: string, help: string, options: [{value: string, label: string}],
      min: number|string|null, max: number|string|null, step: number|string|null, rows: number
    }]
  }]
}
```

- With an ability or guard, items the user may not use are left out.
- An item's `id` is `endpoint:GET:/api/admin/users`, `rpc:Ns\fn`, `admin_rpc:Ns\fn` or `registered:<id>`. **What was
  registered in code has the kind `admin_rpc`** (it is called the same way) with `discovery: "registered"`.
- `icon`, `description`, `placeholder` and `help` are `""` when they aren't set, not `null`.
- A parameter's `source` says where an endpoint takes it from; for `rpc` and `admin_rpc` it is `arg`.
- `types` and `byType` are maps from a panel type to how many items have it (`{"table": 2, "form": 1}`), not lists.
- A group's `slug` is its tab's address. **Slugs are unique**: a second group whose name gives the same slug (`R&D`,
  `R D`; any two names without Latin letters) gets `-2`, `-3`..., and `overview`, `rbac` and `docs` are the page's own.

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

| Action | Method | Request | Refused with |
|--------|--------|---------|--------------|
| `rbac` | GET | | |
| `rbac/permissions` | POST | `{key, label?, category?, description?}` | `422` without a valid key |
| `rbac/permissions` | DELETE | `{key}` (or a query) | `400` without key |
| `rbac/roles` | POST | `{id?, name, slug?, description?, permissions: [key]}` | `422` for what isn't allowed |
| `rbac/roles` | DELETE | `{id}` (or a query) | `400` without id |
| `rbac/groups` | POST | `{id?, name, slug?, description?, roleIds: [id], memberIds: [id]}` | `422` for what isn't allowed |
| `rbac/groups` | DELETE | `{id}` (or a query) | `400` without id |
| `rbac/inspect` | GET | query `userId`, `check?` | `400` without userId, `404` for an id no user has |

```shapes
rbac = {
  ok: true, dbAvailable: bool,
  permissions: [{
    key: string, label: string, category: string, description: string, isCustom: bool,
    sources: [{kind: string, tag?: string, component?: string, file?: string, line?: number}]
  }],
  roles: [{
    id: number|string, slug: string, name: string, description: string, isSystem: bool, permissions: [string],
    permissionCount: number, groupIds: [number|string], groupCount: number
  }],
  groups: [{
    id: number|string, slug: string, name: string, description: string, roleIds: [number|string],
    roles: [{id: number|string, slug: string, name: string, permissionCount: number}],
    memberIds: [number|string], memberCount: number, effectivePermissions: [string]
  }],
  users: [{id: number|string, name: string, email: string, role: string}]
}
rbac/permissions = {ok: true, permission: {<field>: any}} | {ok: true, deleted: bool}
rbac/roles = {
  ok: true,
  role: {
    id: number|string, slug: string, name: string, description: string, isSystem: bool, permissions: [string],
    permissionCount: number, groupIds: [number|string], groupCount: number
  }
} | {ok: true, deleted: bool}
rbac/groups = {
  ok: true,
  group: {
    id: number|string, slug: string, name: string, description: string, roleIds: [number|string],
    roles: [{id: number|string, slug: string, name: string, permissionCount: number}],
    memberIds: [number|string], memberCount: number, effectivePermissions: [string]
  }
} | {ok: true, deleted: bool}
rbac/inspect = {
  ok: true,
  user: {id: number|string, name?: string|null, email?: string|null, role?: string|null},
  groups: [{id: number|string, slug: string, name: string}],
  roles: [{id: number|string, slug: string, name: string, sources: [string], permissions: [string]}],
  permissions: [string],
  check?: {key: string, allowed: bool}
}
```

- `users` lists the first 200 accounts. Saving a group sends all its `memberIds`, those that aren't listed too.
- `rbac/inspect`: `permissions` is everything the user may do; a role's `sources` say where it comes from
  (`direct assignment`, `group: Desk`). `user` has only these fields: the row may hold secrets.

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
5. The rules in [Values](#values) and [Remote demos](#remote-demos), each with a test.
6. Test: served page equals the file apart from its placeholders; the files' hashes equal lyn-php's; the answers have
   the names and types of the `shapes` blocks; every code sample in `text` and `api/docs` compiles.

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
  `X-Cluster-Client-IP`, `Fly-Client-IP`, any other header whose name ends like one of these
  (`X-Original-Forwarded-For`), and `Forwarded` (`for=`) is loopback too. Each part is one address with an optional
  port; anything else (`unknown`, a quote left open) counts as remote;
- `X-Forwarded-Host` and `Forwarded`'s `host=`, when sent, are a local name or the same as `Host`.
- `Forwarded` reads from end to end as `name=value` pairs, separated by `;` or `,`, a value in quotes or without. A
  visitor sends the first part of it, the proxy adds the rest: text after a value (`for=127.0.0.1 x`), a quote that
  isn't closed or `for=` after a space (`proto=https for=…`) could hide the proxy's part, so the visitor isn't local
  then. Quotes are taken off in pairs only, in the other headers too.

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
| `db/connections` | read | | |
| `db/tables` | read | query `connection?` | |
| `db/rows` | read | query `table`, `page` (1), `perPage` (25, max 100), `connection?` | `400` not connected, `404` unknown table, `500` a table that is there but can't be read |
| `db/query` | mutation | `{sql, allowWrite?: bool, connection?}` | `400` not connected or no SQL; `403` for anything but a single read-only SELECT without `allowWrite`: `Not run, because <why>. To run it anyway, enable "Allow write queries"`; `422` for a statement stopped after 30 seconds (SQLite files) and one that left a transaction open (it is rolled back); an error of the statement: see [below](#errors-of-the-database) |
| `migrations` | read | query `connection?` | |
| `migrations/run` | mutation | `{connection?}` | `400` not connected; an error of a migration: see [below](#errors-of-the-database) |
| `migrations/rollback` | mutation | `{connection?}` (the last batch) | as `migrations/run` |
| `queue` | read | | |
| `queue/work` | mutation | `{queue?, maxJobs? (25, max 100)}` | `400` not connected |
| `queue/retry` | mutation | `{id}` or `{all: true}` | `400` not connected or without either, `404` no failed job has this id |
| `queue/forget` | mutation | `{id}` or `{all: true}` | as `queue/retry` |
| `live` | studio call | | |
| `live/send` | mutation | `{channel, payload? (JSON text)}` | `400` without channel; `422` when the payload isn't JSON or is longer than 64 KiB, the channel is a pattern, the port's own publish refuses the name, or channels carry no payload here |
| `schedules` | read | | |
| `schedules/run` | mutation | `{id}` | `400` without id, `404` no task has this id |
| `mail` | studio call | | |
| `mail/message` | studio call | query `id` | `400` without id, `404` this mail isn't kept (any more) |
| `mail/clear` | mutation | | |
| `workflows` | studio call | | |
| `workflows/run` | studio call | query `id` | `400` without id, `404` no run has this id |
| `traces` | read | | |
| `traces/trace` | read | query `id` | `400` without id, `404` this trace isn't kept (any more) |
| `traces/clear` | mutation | | |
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
object, and a flag is on only for `true` (or `1`). Order: wrong type `422`, missing `400`, not found `404`. "Without" is
missing, `null` or an empty text; the number `0` is an id.

- A `connection` that isn't one of the app's: `404 {"error":"No connection is called \"reports\""}` (the first 100
  characters of the name), after the guards and before anything else the action refuses ([Connections](#connections)).
  It is a query parameter of the reads and a field of the mutations, which don't look at the query.
- `live`, `mail*` and `workflows*` are studio calls, not reads: these answers hold what the app sent to people, so a
  request must come from Studio's page.
- **A read creates nothing and changes nothing** of the app's, on any connection: no table, no journal mode. (Studio's own
  files are another matter: `on.json` is renewed, and `mail` deletes mails that are too old.)
- Every answer has `Cache-Control: no-store`.
- An action whose feature the port doesn't list is unknown: `404 {"error":"Unknown studio endpoint"}`. What one port has
  besides these (lyn-go's `queues`, `runtime`) is its own.
- When the store or transport behind an action fails (Redis is down), a mutation is `500` with its message; a read is
  `200` with `error` where the shape has one, else `500`. That also holds where the port's public publish hides failures
  from the app: Studio calls the inner one that returns them, or answers `500` with `The event wasn't published: the
  server's log says why`. (A push to a hub in the background isn't waited for.)
- **One masking function for every message Studio shows or keeps**, and for the errors of the Admin Console (lyn-php:
  `Lyn\Dev\Mask`), of refusals (`4xx`) as well as failures, before the message is cut at 1,000 characters: what is
  between `scheme://` and the last `@` of an address, also of one that can't be parsed (`redis://app:S3cr/et@1@host`);
  the same without a scheme, user and password together (`app:S3cr/et@1@host` → `••••••••@host`; `ann@x.example` has no
  colon before its `@`, and stays; so does `{"id":7,"to":"ann@x.example"}`: a colon after a closing quote separates a name
  and a value, not a user and a password, but `{"url":"app:s3cret@host"}` is masked); the values of `password=`, `passwd=` and `pwd=`; the values of the settings the port
  knows to be secret (`.env`), when they have 4 characters or more (not `PWD`,
  `OLDPWD`, `SSH_AUTH_SOCK`, nor a value that is the absolute path of a folder: the app's own is in every message that
  names a file). Each becomes `••••••••` (eight U+2022). An address
  ends at the first white space. The errors of jobs in `queue` and the `message` of
  their progress are masked too, but not cut.

#### Errors of the database

- **Not connected** is `400 {"error":"Database is not connected"}`: the app registered no database (for `queue*`: the
  jobs' own store has none). It goes for `db/rows`, `db/query`, `migrations/run`, `migrations/rollback`, `queue/work`,
  `queue/retry` and `queue/forget`, before the other fields are looked at. A database that is registered but **can't be
  reached** is another thing: `500` with the masked message, for these and for the reads, except where the shape has a
  place for it (`overview`, below, and `error`); `ui/catalog` may also answer `200` with no tables.
- **An error of the statement itself** (a typing mistake in `db/query`, a migration whose SQL is refused) is `500` with the
  database's masked message in lyn-php, which doesn't tell the two apart. A port whose driver does may answer `422` for
  the statement's own error, with the same message. It never answers `422` for a database that can't be reached. The page
  shows the message of either, so a port's test should accept only the one its port sends.
- A migration that fails: in lyn-php those that ran before it in the same call stay, and are in the journal. A port whose
  migrations run all or nothing may take the whole call back; its docs and its answer then say that nothing was applied.
- `db/rows` of a table that is listed but can't be read (a view whose table is gone, no permission) is `500` with the
  message, never `404` and never an empty list. `404` is only for a name that isn't in the list.
- **`overview` never fails because of the database.** It is the first thing Studio asks for, and with a `500` the page
  shows nothing at all, not even Diagnostics. When the database can't be reached it is `200` with `dbConnected: false`,
  `dbDriver` from the settings (no connection is needed for it), `tablesCount: 0`, and everything else as always. `null`
  is `dbDriver` without a database. The app itself must be able to start: lyn-php's `Db::register()` opens nothing until
  the first query.
- What failed to open once is tried again at the next request, also in a server that keeps running.

Texts of the errors of Activity and the connections, the same in every port:

| Status | Text |
|--------|------|
| `400` | `A channel is required`; `An id is required` |
| `404` | `No task has this id`; `This mail is no longer kept`; `No workflow run has this id`; `This trace is no longer kept` |
| `422` | `"payload" isn't valid JSON`; `"payload" is longer than 64 KiB` (checked before it is parsed); `Channels carry no payload here`; `"orders:{id}" stands for many channels: write the name of one`; the port's own message for a name it refuses; `This app's migrations run on the default connection only` |
| `500` | `The event wasn't published: the server's log says why` |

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
  connected: bool, directory?: string, runnable?: bool,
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
diagnostics = {
  files: number, checked?: [{file: string, errors: number, warnings: number}],
  problems: [{message: string, file: string, line: number, column: number, severity?: "error"|"warning"}]
}
```

- `routes`: `signature` is how the port writes the call, e.g. `App\Ui\save(string $title)`; `attributes` are display
  strings such as `#[Auth('admin')]`. `middlewares.builtin` is in the port's syntax.
- `graph` is what `studio-graph.js` draws (`LynGraph.mount(el, data)`).
- `impersonation.accounts`: up to 50, each the account without its password. It and `currentUser` (the `user` of a
  profiler entry too) carry `id`, also where the app calls that column something else: the page finds the signed-in account
  in the list by it, and names someone without a name or email `#7`.
- **Several id columns**: `id` is the value of the column the app finds accounts by (lyn-php: `Auth`'s `idColumn`), also
  when the table has another column called `id`; `impersonation/start` with that value finds the same account. In
  `db/query`, of two columns with one name (`SELECT u.*, o.*`) a row has the last one: rename one with `AS`.
- `db/tables`: a table that can't be read has `rows: null`, no columns and `error`; the others are still listed. Every
  name works: `order-items`, `select`, one with a quote or an emoji.
- `db/rows`, `db/query`: a binary value is a text that says so; a whole number past 2^53 is a text (JavaScript would
  round it). `db/query` sends the first 200 rows and `count` of what it read. Reads run read-only (lyn-php: `SqlGuard`),
  and the connection isn't left read-only for the app.
- `queue`: 50 jobs, 50 failed ones, 25 progress records. A failed job's `payload` is its JSON text.
- `cache`: keys only, never values; at most 200.
- `profiler`: newest first, at most 50 queries each. Secrets are redacted wherever they are: headers, parameters,
  bodies (also cut off or invalid ones) and the positional arguments of server functions, by the parameter's name.
  A query's `bindings` are hidden by the column they are stored in or compared with:
  - In an INSERT, count the values of the row, not the placeholders: in `INSERT INTO t (a, secret, b) VALUES (1, ?, ?)`
    the first `?` is `secret`'s. The same for each `SELECT` of `INSERT ... SELECT ?, ? UNION SELECT ?, ?`, also with a
    `WITH` before it.
  - A value belongs to **every** column of its comparison, on both sides and inside functions: `COALESCE(secret, '') = ?`,
    `? = secret`, `secret = ANY(ARRAY[?])`. It is hidden when one of them is secret. `(secret, a) = (?, ?)` goes by
    position, or hides all of them (lyn-php): the secret's value is never shown.
  - **Numbers and names count, not the order in the text.** In SQLite's `VALUES (?2, ?1)` the first value of the list is
    the second column's; a `?` is one more than the highest number before it. A named value (`:name`, `@name`, `$name`)
    goes by its name. A port that can't match them hides them.
  - **When unsure, hide.** Where no column is named (`INSERT INTO users VALUES (?, ?)`), can't be told
    (`INSERT INTO t (a, b) SELECT u.*, ?`, `(SELECT * FROM t) = ?`, `(SELECT t.* FROM t) = ?`), or the
    statement can't be read to its end (an unclosed quote), no text is shown.
  - Any statement is read in under a second and little memory: thousands of placeholders, brackets in brackets, 200 KB in
    one text. Past a port's own limit, don't read it and show no text.
  - `sql` is kept up to 100,000 characters, after secrets were taken out. A longer one ends with
    `… (cut at 100,000 characters)`: it is in the text, there is no field for it.
- `diagnostics.checked` has one row for each of the `files`, and one for any other file a problem names (`lyn.json`), most
  errors first, then most warnings, then by file. `file` is the same text as in `problems`, so that the page can compare
  them, and the numbers are those of `problems`. `severity` missing is `error`. A port whose check gives no warnings sends
  `warnings: 0` (it knows). Where the list of files isn't known, `checked` is left out (with the feature
  `diagnostics.files`), never `[]`.
- `ui/export`: `requires` lists the project's components that this one uses; an install says which are missing.

### Activity

What the app does when nobody looks at it: events, scheduled tasks and mail, and where the port has them workflows and
traces. The tests every port needs for it are in the [checklist](#4-checklist-for-a-port).

**`null` means that there is none, where the field's text says so, and otherwise that this port can't know.** Such a
field is there and `null`: never left out, never `0`, `""`, now or a guess. The page shows `—`. A `durationMs` has two
decimals at most: the page shows it as it is.

```shapes
live = {
  transport: string, scope: "process"|"shared", history: "all"|"latest", payloads: bool, error: string|null,
  channels: [{name: string, pattern: bool, subscribers: number|null}],
  events: null|[{
    id: number|string, channel: string, event: string|null, payload: string|null, createdAt: number|null
  }]
}
live/send = {ok: true, registered: bool}
schedules = {
  scope: "process"|"shared",
  tasks: [{
    id: number|string, name: string, description: string|null, expression: string, timezone: string|null,
    problem: string|null, nextRun: number|null, running: bool|null,
    lastRun: null|{startedAt: number, status: "ran"|"failed", durationMs: number|null, error: string|null}
  }]
}
schedules/run = {
  ok: bool, status: "ran"|"failed"|"skipped"|"running", durationMs: number|null, error: string|null
}
mail = {
  scope: "process"|"shared",
  messages: [{
    id: number|string, sentAt: number, to: [string], recipients: number, subject: string, transport: string,
    status: "sent"|"logged"|"failed", error: string|null
  }]
}
mail/message = {
  id: number|string, sentAt: number, from: string|null, replyTo: string|null, to: [string], cc: [string],
  bcc: [string], recipients: number, subject: string, transport: string, status: "sent"|"logged"|"failed",
  error: string|null, text: string|null, html: string|null, cut: bool,
  headers: [{name: string, value: string}],
  attachments: [{name: string, type: string|null, bytes: number|null}]
}
mail/clear = {ok: true}
workflows = {
  scope: "process"|"shared",
  runs: [{
    id: number|string, name: string, status: "running"|"sleeping"|"waiting"|"completed"|"failed",
    step: string|null, wakeAt: number|null, attempts: number|null, error: string|null, createdAt: number|null,
    updatedAt: number|null
  }]
}
workflows/run = {
  id: number|string, name: string, status: "running"|"sleeping"|"waiting"|"completed"|"failed",
  step: string|null, wakeAt: number|null, attempts: number|null, error: string|null, createdAt: number|null,
  updatedAt: number|null, input: string|null, ordered: bool, cut: bool,
  steps: [{
    name: string, kind: "step"|"sleep"|"event", status: "running"|"waiting"|"completed"|"failed",
    attempts: number|null, durationMs: number|null, result: string|null, error: string|null
  }]
}
traces = {
  scope: "process"|"shared",
  traces: [{
    id: string, name: string, startedAt: number, durationMs: number, spans: number, errors: number, partial: bool
  }]
}
traces/trace = {
  id: string, name: string, startedAt: number, durationMs: number, partial: bool, cut: bool,
  spans: [{
    id: string, parentId: string|null, depth: number, name: string, kind: string, offsetMs: number,
    durationMs: number, status: "ok"|"error", error: string|null, attributes: {<name>: any}
  }]
}
traces/clear = {ok: true}
db/connections = {default: string|null, connections: [{name: string, driver: string|null}]}
```

Order and limits. The server cuts, not the page:

| List | Order | At most |
|------|-------|---------|
| `live.channels` | the app's own, as registered; then those of the newest 1,000 kept events and those with a subscriber, latest event first | 200 |
| `live.events` | newest first (by id) | 50 |
| `schedules.tasks` | as registered | all |
| `workflows/run.steps` | as they ran, or by name | 200 (`cut`) |
| `mail.messages` | newest first | 50 |
| addresses of one list, headers, attachments of a mail | as in the mail | 100 each |
| `workflows.runs` | last changed first, then by id | 50 |
| `traces.traces` | newest start first | 50 |
| `traces/trace.spans` | a parent before its children, children by start | 200 (`cut`) |
| attributes of a span | as set | 50, each 1,000 characters |
| every error | | 1,000 characters |
| `db/connections.connections` | the default first, then as registered | all |
| `diagnostics.checked` | most errors, most warnings, then by file | all |

"As registered" is by name in a port that doesn't keep that order (channels, tasks, connections). A limit is part of the
query to the store: a journal of a million steps isn't read to show 200. KiB and MiB are bytes of UTF-8, characters are
code points, and no cut splits one.

**JSON texts.** `live.events[].payload`, `workflows/run.input` and `steps[].result` are the value's JSON as text: the
store's own text, unchanged, where it keeps one, else what the port's encoder for pages makes of the value. Whole
numbers up to 2^63-1 are exact, and keys are in order where the port's objects have one. A kept payload that isn't JSON
is sent as it is. Longer than 8 KiB: the first 8 KiB, then `…` (no JSON text ends with it). `live/send` takes `payload`
the same way, uncut, at most 64 KiB; missing, empty or only spaces and line ends is `null`. What the port can read but
not send on (`1e400`, too many levels) is `422` `"payload" isn't valid JSON` as well, never a `500`.

#### Live Hub: `live`

- `channels`: every name or pattern the app registered, written as in its code (`orders`, `orders:{id}`, `orders:*`);
  `pattern` is `true` exactly when the name holds the port's own wildcard, and `live/send` refuses exactly those. Then
  the channels that have a kept event or a subscriber and aren't in the list themselves, `job:17` too; channels of
  another hub of the same framework as well (lyn-go's broadcast). A port whose rule is one function for every channel
  (`allowAll`) has registered none. A pattern's `subscribers` are those of all channels it matches, so the numbers of a
  pattern and its channels aren't to be added up; the page shows no total.
- `subscribers`: the open streams (SSE, WebSocket) of the server process that answers. `null` when the port doesn't
  count them by channel, or can't (lyn-php: every request starts fresh). When all are `null`, the page leaves the column
  and its note out. Pages of `live()` poll in every port unless a hub is configured; they can't be counted, and the page
  says so.
- `events`: what the transport keeps, on every channel. Studio keeps no copy. `null` only when the port has nowhere to
  read all of them, with the reason in `error`; otherwise `error` is `null`. A port that hands events to a hub and also
  keeps them lists them (and `scope` follows where they are read, not where they are sent).
- `history`: `latest` when only the newest event of each channel is kept (lyn-zig), else `all`.
- `payloads`: `false` in a port whose channels carry no data, only "something changed" (lyn-ocaml): `payload` is `null`,
  the page shows neither the column nor the field, and `live/send` with a payload is `422`. Elsewhere an event without a
  payload has the JSON text `null`.
- More than 1,000 channels in a store with a key for each (Redis): `events` is `null` and `error` is
  `More than 1000 channels: too many to list`. Keys are found with `SCAN` and an escaped pattern, never `KEYS`. `event`
  is the event's own name where the port has such names (`created`, `change`), else `null`.
- `transport`: `memory`, `database`, `redis`, `file`, `mercure`, or the name of the app's own class or module, `custom`
  when it has none. No address.
- Reading makes nothing: no events table yet means `[]`.
- `live/send` publishes through the port's public function, so open pages get it like any event of the app. `channel` is
  taken without the white space around it. Where events have names, it has the port's default one (`change`; `update` in
  lyn-gleam). `registered` says whether a page can follow this channel: `false` when the app registered none that
  matches; `true` in a port where channels aren't registered.

#### Schedules: `schedules`

- `id`: a value for `schedules/run` that finds the same task again or none. A task's name is enough where names are
  unique. Elsewhere it holds the position and the name (lyn-php: `"0:clean-up"`), and is `404` when the task at that
  position has another name by now.
- `expression`: when it runs, as registered (`0 3 * * *`, `@daily`). `timezone`: the zone it is read in (`UTC`,
  `Asia/Tokyo`); `null` is the computer's local time, where the port has no name for that.
- `nextRun`: the next minute the expression matches, whether or not a scheduler runs and without asking the task's
  conditions (`when`, `skip`). `null` when there is none within four years (29 February). A port with no function for it
  steps through the minutes with **the matcher its scheduler uses**, never a second reader of cron expressions (skip a
  whole day when its day, month or weekday can't match).
- `problem`: why the scheduler can't run it (its expression can't be read, it is switched off), else `null`. `nextRun`
  is `null` then. One bad task never breaks the list, and Run now still runs it, except one that is switched off:
  `skipped` with that text.
- The scheduler goes on in the same way: a task of which it can't tell whether it may run (its condition or its lock asks
  a cache that is down, its expression can't be read) is reported as `failed`, and the other tasks of that minute run.
- `running`: whether a run is going on now; `null` when the port can't know.
- `lastRun`: the last run that **ended**, by the scheduler or by Run now. A skip doesn't replace it. `null`: none is
  known. A failed run always has an `error` (`The task failed` where it gave none), one that `ran` never. A run whose
  process is gone without an end has ended: `failed`, `durationMs: null`, `The task's process ended before it finished`.
- `schedules/run` runs the task once, now: not asked are the time, the conditions and the once-per-minute claim of "on
  one server". It never counts as the minute's run (the scheduler still runs the task when it is due), and is never
  refused because the task already ran in this minute. **Taken** are two locks, given back in every case:
  - the one against overlapping, exactly as the scheduler takes it. Where the port's scheduler has none (lyn-gleam,
    lyn-tcl), or this task doesn't ask for it, none is taken. A lock in memory covers this process only, and
    `schedulesNote` says so;
  - one of Run now's own for each task, so that a second Run now of the same task is `skipped`. The scheduler doesn't
    look at it.
- A run that crashes gives back the locks **it** took, and only those: one that was `skipped` leaves the other run's
  alone. A lock the system frees with the process does this by itself, if programs the task started don't inherit it
  (close-on-exec). A lock that is a row or a key needs a mark of its run.
- It runs as from the scheduler: no signed-in user, no session, no request. Leaving the page doesn't cancel it. A
  transaction it left open is rolled back.
- A server that handles one request at a time, or whose task could end it (`exit`), runs it in **a process of its own**,
  the scheduler's own command with the task's id: same program, environment and folder. A process that ends without a
  result is `failed`, `The task ended its process (exit code 1)`. It must not inherit the server's listening socket,
  whatever its number is: a restarted dev server would find its port taken while the task runs.
- An app may start more slowly than Studio waits. What tells the process which task to run must stay until the process has
  read it or has ended: `running` means that the task will run. In lyn-php that is a file. Studio deletes it when it got
  the result, or stops waiting for a process that has read it; when it stops waiting for one that hasn't, it leaves the
  file with a mark that nobody waits any more, and the process deletes it as soon as it has read it.
- The answer is `200` in all of these:
  - `ran`: `ok: true`;
  - `failed`: `ok: false`, `error` is its message (`The task failed` where the port has none), never a `500`;
  - `skipped`: `ok: false`, `error` says why: `Not run: it is still running`;
  - `running`: `ok: true`: the task goes on, and its result will be in `lastRun`. After at most 30 s; a server that
    handles one request at a time answers it after 3 s, so that the app isn't held up.
  - What the task prints goes to the server's log, never into the answer.

#### Sent Mail: `mail`

- One entry for each time the app's mailer handed a message to its transport, also when that failed: a queue job tried
  three times gives three. Failures are kept before the error goes on to the app.
- Kept only in a process that one of the port's own commands or servers started (`serve`, `queue:work`, `schedule:*`),
  never in a test run. A mailer that sends nowhere is kept too (`logged`, transport `memory`), but never one a test
  helper switched on (`Mailer::fake()`). A message refused before the mailer had it (a bad address) isn't kept.
- `status`: `sent`, a mail server or API took it; `logged`, it was only written down (log file, memory) and reaches
  nobody; `failed`, with `error` (`The mail wasn't sent` where the port only knows yes or no).
- `transport`: `smtp`, `log`, `memory`, `command`, `resend`, `postmark`, `mailgun`, `http`, `none` (no mailer is set up:
  `failed`), or the name of the app's own class or module, `custom` when it has none. Never a host, user or key.
- Addresses are `Ann <ann@example.com>` or `ann@example.com`. `recipients` is the number of all To, Cc and Bcc
  addresses, also those past the 100. A port without Cc, Bcc or attachments sends `[]`: that is known, not unknown.
- `headers`: the top ones besides From, To, Cc, Bcc, Reply-To and Subject, readable, in order; a name may be there
  twice, and a map of the port is sorted by name. They are noted while the message that is handed over is built, never
  made a second time (another Message-ID). Where the port builds none (an HTTP API), what the app set, else `[]`.
- `text` and `html`: what the app gave the mailer; `null` when the mail has none, or an empty one. `cut` is `true` when
  one was longer than its limit; that one ends with `…`, and the page says so there.
- Attachments: name, type and size. Their content isn't kept.
- `mail/message` compares `id` as text with the ids of the list. It is never used as a file's name or path.
- `mail/clear` empties Studio's list only, never a table or an outbox of the app's own (lyn-ocaml's `lyn_mail`).

#### Workflows and traces

Only in a port that has durable workflows, or tracing (today lyn-go has both). Nobody builds one for this.

- `step`: the step, sleep or event the run is at. `wakeAt`: when a sleeping run goes on, only while it is `sleeping`. A
  run that waits for an event is `waiting`, and `step` is the event's name.
- `ordered`: whether `steps` are in the order they ran. When the journal doesn't know, `false` and by name. The steps
  are those in the journal, plus the one the run is at when it is known.
- `cut`: there were more than the 200 that are sent. A store that fails is `500`, not `404`.
- A trace is all kept spans with the same trace id. `name` is its root's, or without a root the name of its earliest
  span. `partial: true` when a span's parent isn't among them (dropped, still open, in another service), and when the
  store is full and the trace began before the oldest kept span ended: such a span has `depth` 0. A chain of parents
  that leads back to itself must not hang the answer.
- `startedAt` of a trace is its earliest start, `durationMs` from there to its latest end, `offsetMs` counts from there.
- Requests to the dev tools and to live's own addresses (`/_lyn/studio`, `/_lyn/live`, `/_lyn/events`, `/_lyn/ws`,
  `/_lyn/hmr`) aren't kept as traces; `/_lyn/rpc` is.
- `attributes`, names and errors of spans are masked like the profiler's entries: by the attribute's name, in URLs and
  in SQL. (Events, mails and workflow values are shown as they are; their pages say so.)

#### Several processes

`scope` says what the answer covers, and the page writes it down:

| | `process` | `shared` |
|--|-----------|----------|
| Means | only what the answering server process saw | what every process of the app on the same store did |
| Live Hub | events in this process's memory | events of the table, Redis, file |
| Schedules (`lastRun`) | runs of this process | also those of `schedule:work` and `schedule:run` |
| Sent Mail | mails of this process | also those of queue workers |
| Workflows, Traces | the memory store; the spans of this process | the database's runs |

- `shared` only when it is true for everything in the answer except `subscribers`, which is always this process's. In
  doubt: `process`.
- A dev server that runs several workers with stores in memory answers from one of them, so a list may change from one
  refresh to the next; `process` says that. Then `subscribers` is `null`: one worker's number would look complete.
- **Mail is usually sent by a queue worker, and tasks by `schedule:work`.** Where these are processes of their own, the
  port needs the store in files ([below](#what-is-kept-and-where)), or the pages stay empty in a normal app. That is
  every port: also a server that does both itself is a new process after each save. (Events in memory start empty after
  such a restart; that is what the transport keeps.)

#### What is kept, and where

Two things only: the last mails, and each task's last run. Events, workflow runs and spans are read from where they
already are.

- **In development only.** A process keeps something only when all of this is so:
  - it isn't in production (the port's own rule);
  - Studio's file `studio/on.json` in the cache folder (`.lyn-cache/studio/on.json`) says so:
    `{"machine": <host name>, "until": <Unix seconds>}`, this machine and a time to come. The dev server writes it when
    it starts with Studio, and each request Studio answers renews it to 24 hours from now. A process without `APP_ENV`
    can't tell where it is, and a folder copied to a server would otherwise go on collecting real people's mail there;
  - it is one of the port's own commands or servers, not a test run (see `mail`).
- When that time is over, the next process that would keep a mail deletes those that are there. On another machine (also
  another container with its own host name) nothing is kept, and nothing deleted: two containers of one app share the
  folder. (A Mac's host name can change with the network it is on: the next request to Studio puts it right.)
- **Nothing in production**, also where Studio was turned on there: the mails hold sign-in and reset links and people's
  addresses, and a second copy of them on a server is something to steal. `activity.mail` isn't listed then, and
  `schedules` has only what the port's scheduler keeps by itself.
- **In files**: folder `0700`, files `0600` from the first byte, also locks and marks that hold nothing. (Windows has no
  such modes: there a file has the rights of the folder it is in, and a project in the user's own folder is closed to
  other accounts, but one in `C:\projects` is not.) One file for
  each mail (`studio/mail/<time>-<8 random hex>.json`), written under another name and renamed: several workers need no
  lock, and a file that can't be read is passed over. Last runs: `studio/schedule.json`, changed under a lock, tasks
  that are gone dropped. A run that is going on is a file of its own that its process holds locked: the system gives the
  lock back when the process dies, so nobody has to guess from a process id.
- **Limits**: 50 mails; text and HTML 256 KiB each; other texts (subject, address, name, header, error) 1,000
  characters, cut with `…`; 8 MiB in all, the sizes of the files; 24 hours. The oldest go first, when a mail is added
  and when the list is read.
- Keeping never changes sending, nor delays a task: when it fails (a read-only folder), the mail goes out (or fails) as
  before and the app doesn't notice; a lock is tried for at most half a second; a file that can't be read is replaced. A mail
  or an error of many megabytes is cut before it is checked or masked: running out of memory after the mail went out
  would send its job again. The dev server deletes mails older than 24 hours when it starts.
- Nothing of a mail or an event goes to a log, the profiler or another store because of Studio. Studio's own requests
  aren't in the profiler (a payload sent from the form isn't either).

### Connections

- `default` is the connection used without `connection`, `null` when the app registered none. `driver` is from the
  settings (`sqlite`); listing opens no connection. No DSN, host or user.
- `connection` missing, `null` or empty is the default. Any other name must be in the list, compared exactly; in a port
  without the feature only the default's name is known.
- Every rule of the action holds for the chosen connection: `db/query` checks SQL for **its** driver, runs a read in a
  read-only transaction on **it**, and leaves it as it was.
- A database without a read-only transaction runs a read in a transaction that is rolled back; one that has neither runs
  none without `allowWrite`: `403 Not run, because this database has no read-only mode. To run it anyway, enable "Allow
  write queries"`.
- `db/tables` of a connection other than the default counts nothing: `rows` is `null` (a reporting database can have
  tables of billions).
- `migrations`: no table of migrations yet means that all are `pending`; none is made. `directory` is the folder the
  port uses for that connection.
- **`migrations/run` and `migrations/rollback` on another connection never touch the default one.** While they run,
  every statement of a migration that names no connection goes to the chosen one (it stands in for the default until
  they are done, given back in every case); the same for the file's transaction and dialect, and for what the port
  remembers of a connection (that the queue's tables are there): it is remembered of the real one. A port that can't do
  that refuses both with `422 This app's migrations run on the default connection only` and answers `runnable: false`,
  and the page shows no buttons. (`runnable` missing is `true`.)
- Opening a connection for Studio gives up after 5 s, where the driver can. It is opened as the app opens it, which may
  make an empty file (SQLite) or set the journal mode the app asked for: that isn't what "a read changes nothing" means.
- `queue*`, `overview` and `impersonation*` don't take it.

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
- **An address is a path of this site or an `http(s)` URL, without control characters.** This goes for `routes.pages[].path`,
  `website`, `imageUrl`, `studioUrl`, the Admin prefix and an item's `path`. Browsers leave tabs and line breaks out of an
  address, so `/<tab>/other.example` is `//other.example`, another site. The pages show such a text, and never make it a
  link, an image or a place to go; without a valid Admin prefix they go to `/` after signing in or out.
- **An address with a space or a control character in front counts as another site's**, for the framework's own redirects
  too (lyn-php: `Page::redirect()`), as does one with a control character anywhere: browsers
  drop them, so ` //other.example`, `\x01//other.example` and `/<tab>/other.example` all go to `other.example`. Don't trim
  and look again: refuse it, also when what follows is a path (` /inside`), unless the call says that other sites are
  meant (`external: true`). A control character is refused in every case. In the browser,
  `new URL()` decides, never a comparison of the text's beginning.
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
  compile, it was stopped). A demo that throws while it renders is a `500` too, never an empty `200`. The demo is from the
  commit the component is from.

### A mail's HTML

The page shows it in `<iframe sandbox="" referrerpolicy="no-referrer" srcdoc="...">`: no scripts, no forms, no windows, not
the page's origin. Before that it takes out what could load, run or lead away (a policy doesn't stop `preconnect`, nor a
click inside the frame), and again until nothing changes any more: a browser reads HTML that was taken apart and written
again in another way than the first time. A mail that never gets there isn't shown. The frame's own policy refuses
everything but styles, and pictures and fonts that are in the mail. The page's policy (`frame-src 'self'`) stops the frame
from showing another site. Links are listed below it as text with a **Copy** button. The server sends the HTML as the app
wrote it, inside JSON, and **has no address that serves it as a page**.

### Tables and jobs

- `pk` is `true` for every column of the table's primary key, for each of a composite key's too, and for a database user
  who may only read. (`information_schema.table_constraints` shows such a user no keys in PostgreSQL; read
  `pg_constraint`.) The page marks these columns with **PK**. A column that is only unique isn't a key.
- `queue.connected` speaks for the jobs' own store. It may be `true` while `db/tables` says `connected: false` (jobs in
  Redis, an app without a database): **Queue & Jobs** is then there, and the rest of the tab says that nothing is
  connected.

### `overview`

(`phpVersion` is lyn-php's own; other ports leave it out.)

- `framework.id` is the port's package name (`lyn-go`, `lyn-ruby`, ...), `lang` its language in small letters
  (used to pick code highlighting: comments are read as in C, except for `python ruby perl elixir tcl roc sh yaml toml`,
  `lua sql`, `erlang`, `cobol`, `ocaml` and `pascal`), `runtime`/`runtimeVersion` what the "Version" card shows (`Go`, `go1.23.1`), `componentsRepo` the
  default repository of the Online Explorer, `keywords` extra words the code highlighter colours (letters, digits,
  `_` only).
- `features`: the Studio sections the port has. **Every port lists all of them**, except these, which only a port with
  the thing behind it lists: `db.connections` (an app can register several connections by name), `activity.workflows`
  and `activity.traces` (nobody builds one for this). `activity.mail` isn't listed in production, where no mail is kept.
  The list also lets a port in the middle of catching up hide what it lacks instead of showing a broken section. A
  hidden section can't be opened either: not by its tab, the sidebar, the menu or a button in another section; the page
  goes to the first section there is. A section may still ask for an answer it shares with a hidden one (`services`,
  `impersonation`, `middlewares`, `ui/catalog`): the `404` of an unknown action is fine then. Without `features` the page
  shows everything.
  Names (tab.section):
  `overview.summary overview.env overview.cache routes.pages routes.endpoints routes.rpc routes.services
  routes.playground graph auth.impersonation auth.matrix auth.global auth.builtin db.tables db.sql db.migrations
  db.queue db.connections activity.live activity.schedules activity.mail activity.workflows activity.traces ui.catalog
  ui.remote ui.crud ui.export ui.install profiler diagnostics diagnostics.files`.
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
| `liveEmpty` | Live Hub, no channels | `No channels. Pages may follow one after <code>Live::channel('orders', fn (?array $user): bool =&gt; $user !== null)</code> in app/boot.php.` |
| `liveEventsEmpty` | Live Hub, no events | `No events yet. The app sends one with <code>Live::publish('orders', ['id' =&gt; 1])</code>.` |
| `schedulesEmpty` | Schedules, no tasks | `No scheduled tasks. Add one with <code>Schedule::call(fn () =&gt; cleanUp(), 'clean-up')-&gt;dailyAt('03:00')</code> in app/boot.php.` |
| `schedulesNote` | Schedules, above the list: what runs due tasks | `Due tasks run while <code>lyn schedule:work</code> runs, or when cron calls <code>lyn schedule:run</code> every minute. The dev server doesn't start them.` |
| `mailEmpty` | Sent Mail, no mail | `No mail yet. Mail sent with <code>Mailer::send($message)</code> shows here; queued mail does once <code>lyn queue:work</code> has sent it.` |
| `crudAuthLabel` | CRUD generator checkbox | `Protect with <code>#[Auth]</code>` |
| `bundlePlaceholder` | Install Bundle textarea | `{"schema":"lyn-ui/v1","name":"MyCard","source":"<?php ..."}` |

The exact lyn-php texts are in `src/Dev/PortInfo.php`.

`workflowsEmpty` and `tracesEmpty` come from ports with these features only (lyn-go: `No workflow runs yet. Start one with
<code>workflow.Default.Start(ctx, "onboarding", input)</code>.` and `No traces yet. Turn tracing on with
<code>trace.Configure("shop", nil)</code> and <code>app.Use(trace.Middleware())</code>.`).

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
    discovery: "attribute"|"registered"|"convention"|"all",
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
- An endpoint's `path` has its placeholders as `{name}`, whatever the port's router calls them, and `placeholders` lists
  the names. The page puts the values in, URL-encoded, and refuses `.` and `..`: that would be another address.
- The page's **Refresh** reads again what is only read (`table stats log detail chart`, and what has `autoLoad`). It never
  repeats a `form`, `action`, `import` or `custom` item that was run by hand, so don't give one `autoLoad`.
- An item's `id` is `endpoint:GET:/api/admin/users`, `rpc:Ns\fn`, `admin_rpc:Ns\fn` or `registered:<id>`. **What was
  registered in code has the kind `admin_rpc`** (it is called the same way) with `discovery: "registered"`.
- `discovery` is `all` for what is only there because the app asked for every endpoint and RPC (lyn-php: `includeAll`).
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

A role or group id that doesn't exist is refused with `422` and "Role #9 not found." or "User group #9 not found.", and
nothing is changed then: not the name in the same request, and no group is left without its roles. It must not be
stored either: the role that gets the id later would go to that group unchecked. Check and change belong in one
transaction. Member ids aren't looked up, since the app's users needn't be in this database.

**Reading creates nothing here either**: `rbac`, `rbac/inspect`, `schema` and the pages leave a database without the
tables of Access Control as it is, and answer with empty lists (`dbAvailable: true`). The first change makes the tables.
Rows for a role or a group that doesn't exist (of an earlier version, or written by hand) aren't listed and give nobody a
permission.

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
- A role's `groupIds` name only groups that exist, and `groupCount` counts those: rows that a deleted group left behind
  aren't sent. The same for `roleIds` of a group.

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
4. `overview` and `schema` carry `framework`, `features` and `text` in the port's syntax; `api/docs` the
   nine sections.
5. The rules in [Values](#values) and [Remote demos](#remote-demos), each with a test.
6. Open every view with the port's own answers: copy `tests/js/smoke.js` and `tests/js/dom.js` of lyn-php (they need
   Node 20 or later and no package), collect the answers in a file, and run `node smoke.js answers.json <folder of the five
   files>` in the port's tests. It opens each view that `features` allows, writes a line for each problem and ends with
   exit code 1 when there is one: a script error, an action that isn't in this document or wasn't answered, a missing
   `text`, an error instead of a view, and `undefined`, `null`, `NaN` or `[object Object]` where a person reads.

   ```json
   {
     "studio": {"overview": {}, "db/tables": {}, "db/rows?table=users&page=1": {}, "mail/message?id=7": {}},
     "admin": {"schema": {}, "docs": {}, "rbac": {}, "rbac/inspect?userId=2": {}}
   }
   ```

   An action is written as the page asks for it (`{}` stands for the whole answer). Give every read action the port has;
   of `db/rows`, `mail/message`, `workflows/run`, `traces/trace` and `ui/remote/preview` one answer for each thing to
   open, at least one when the list has any. Actions of features that aren't listed are left out. Do it twice: for an app
   with something everywhere, and for one with nothing (an empty database, no jobs, no mail). A name that is missing in an
   answer is mostly shown as nothing, so this doesn't replace the test of the shapes. lyn-php runs it in
   `tests/SharedSmokeTest.php`.
7. Test: served page equals the file apart from its placeholders; the files' hashes equal lyn-php's; the answers have
   the names and types of the `shapes` blocks; every code sample in `text` and `api/docs` compiles.
8. Activity and connections, on top of the shapes:

   - each new action with each guard, unknown and wrong-typed ids, an unknown and a wrong-typed `connection` on all six;
   - `live/send`: not JSON, `{"n": 9007199254740993}` comes back exact, `</script>`, NUL, 9 KiB cut, a pattern, 60
     events;
   - `live/send`: 64 KiB of payload and one byte more, a name no channel matches (`registered: false`), a store that is
     down whose address has the password `S3cr/et@1` (no part of it in any answer);
   - a task that throws, one that prints, one that is running (skipped), the same Run now twice at once (one ran, one
     skipped, one effect), two different ones at once, two tasks of the same name, `not a cron` and an expression that
     never matches (`0 0 31 2 *`), one that calls `exit` or crashes, one longer than the wait, Run now in the minute the
     scheduler ran it in (and the other way round), one that asks who is signed in (nobody);
   - a mail and a last run are still there after a restart of the dev server;
   - the database's schema is the same before and after all the reads, on every connection;
   - a mail that fails, 60 mails, 300 KiB of HTML, an attachment (no content anywhere in the answer), a mail sent by a
     worker process, `id=../../.env`, file modes `0600`/`0700` (not on Windows), and **nothing kept**: in production; without `APP_ENV`
     and with a folder copied from another machine; when `until` is over (what was there is deleted); in a test run with
     the fake mailer; with a read-only folder (the mail still goes out);
   - a mail of 12 MB of bytes that aren't UTF-8 in a process with little memory left: sent, kept in part, and the process
     goes on;
   - the database is down: `overview` is `200` (shape and values as [above](#errors-of-the-database)), and works again when the
     database is back, without a restart; `db/query` and `migrations/run` are `500`;
   - an app that takes longer to start than Studio waits (the task still runs, once), a task that crashes while a program
     it started goes on (it can run again), a condition that throws next to a task that is due (it runs);
   - `db/query` with a mistake, `db/rows` of a view whose table is gone, `queue/retry` without a database;
   - a component demo that throws shows an error page with status `500`, never an empty `200`;
   - the masking examples above, one by one, and the profiler's statements, each with a secret and a plain column;
   - a second connection: its rows and not the default's, no `COUNT` sent, `migrations` leaves it unchanged, a write
     refused there too, and `migrations/run` and `rollback` leave the default's tables, rows and journal as they were,
     also a migration that makes the queue's tables on one connection after the other.

What is `null`, or fixed, where. When a port can find out more than this says, it does.

| Field | Ports |
|-------|-------|
| `live.events[].event` | `null` where events have no name (C, C++, COBOL, C#, Erlang, Java, OCaml, Perl, Python, Ruby, Rust, Zig); the name in PHP, Go, Tcl and Gleam |
| `live.events[].createdAt` | `null` where it isn't stored (Rust, OCaml, Zig's memory). Milliseconds (Erlang, Java) become seconds |
| `live.channels[].subscribers` | `null` in PHP, Rust, Gleam, Tcl, Zig, Java, OCaml; a number in Go and Erlang, and in C, C++, COBOL and C# once they keep a list of the channels of a stream |
| `live.events` | `null` with Mercure in PHP, which keeps none, or a transport of the app's own that can't list them. C# lists them with Redis from its own memory: `scope: "process"` |
| `live` in Zig | `history: "latest"`: "60 events" is tested with 60 channels |
| `live` in OCaml | `payloads: false`; the channels are those with a kept event, `pattern: false`; its own `liveEmpty` |
| `schedules.tasks[].description` | `null` where tasks have none (Python, Ruby, Perl, Java, Rust, C, C++, COBOL, OCaml) |
| `schedules.tasks[].timezone` | `UTC` in Erlang, Rust, Tcl, Elixir, Zig; the task's own where it can have one (PHP, Go, Python, Ruby, Swift, C# with Windows' names too), else the default the port reads it in; `null` for the computer's local time without a name (Gleam, OCaml, C, C++, COBOL, Go's `Local`) |
| `schedules.tasks[].running` | `null` where the port can't know (no lock and no record at the start) |
| `lastRun.durationMs` | `null` when the scheduler's own record has none, and for a process that ended before its task |
| `mail.messages[].error` | `The mail wasn't sent` in C, C++, COBOL (they know yes or no) |
| `mail/message.html` | `null` in COBOL, C and Gleam (plain text only) |
| `workflows` in Go | `attempts`, step durations and errors `null`, `ordered: false`; `waiting_event` is sent as `waiting`; `step` of a sleeping run is the journal's `sleep:<name>` whose time is `wakeAt`, else `null` |

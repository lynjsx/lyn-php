# Config, Validation, Auth & Middleware

Lyn provides a complete, zero-dependency backend security and HTTP layer built around plain PHP functions and PHP 8 attributes.

## `.env` & Configuration

Example `.env` file at your project root (generated automatically by `lyn new`):

```ini
# Application
APP_NAME="My Lyn App"
APP_ENV=local             # local | production
APP_DEBUG=true            # false in production
APP_KEY=64-hex-char-key   # generate with: php -r "echo bin2hex(random_bytes(32));"

# Database (SQLite, MySQL, or PostgreSQL PDO DSN)
DB_DSN=sqlite:database/app.sqlite
# DB_DSN=mysql:host=127.0.0.1;port=3306;dbname=myapp;charset=utf8mb4
# DB_DSN=pgsql:host=127.0.0.1;port=5432;dbname=myapp
# DB_USER=root
# DB_PASS=secret

# Optional: Microservices (--split) & Realtime Push Hub
# INTERNAL_SERVICE_KEY=separate-secret-for-service-to-service-jwt
# LYN_SERVICE=gateway
# LYN_SPLIT_SERVICES='{"billing":["http://127.0.0.1:8081/_lyn/rpc"]}'
```

| Key | Purpose |
| --- | --- |
| `APP_NAME` | Application display name |
| `APP_ENV` | `local`, `dev`, `development`, `test` or `testing` where you develop. Every other name is production, `staging` and a misspelled `prodution` too; the error log then names it once an hour. Not set: development. `LYN_ENV` comes first |
| `APP_DEBUG` | Enables verbose errors in dev (keep `false` in production) |
| `APP_KEY` | Signing secret for `Auth::issueToken()` / `Auth::verifyToken()` & session security |
| `DB_DSN` | PDO DSN (`sqlite:...`, `mysql:...`, `pgsql:...`) |
| `DB_USER` / `DB_PASS` | Database credentials (for MySQL / PostgreSQL) |
| `INTERNAL_SERVICE_KEY` | Shared HMAC secret for `--split` microservice RPC authentication |
| `LYN_SERVICE_SIGNING_KEY` / `LYN_SERVICE_PUBLIC_KEYS` | Optional per-service Ed25519 keys instead of the shared secret ([microservices](microservices.md#per-service-keys-ed25519)) |
| `LYN_SERVICE` | Current node role (`gateway`, or an isolated service name like `billing`) |
| `LYN_SPLIT_SERVICES` | Remote microservice URLs (JSON or `svc=url1,url2;svc2=url3`) |

```php
use Lyn\Config\Config;
use Lyn\Config\Env;

Env::load(__DIR__ . '/../.env');
$debug = env('APP_DEBUG', false);         // 'true'/'false'/'null' auto-coerced
$key   = Env::require('APP_KEY');         // throws if missing or empty

Config::load(__DIR__ . '/../config');     // loads config/*.php under filename keys
$dsn = config('db.dsn', 'sqlite::memory:');
```

The `.env` parser handles UTF-8 BOM, CRLF/LF, `export KEY=VAL`, single/double/multiline quotes, escape sequences, inline `#` comments outside quotes, and `${VAR}` / `${VAR:-default}` interpolation with cycle protection. `Env::masked()` redacts keys containing `SECRET`, `KEY`, `PASSWORD`, `TOKEN`, `AUTH`, or `DSN` (used by [Lyn Studio](studio.md)).

## Validation

Use `validate()` (or `Lyn\Validation\Validator::validate()`) inside server functions and JSON endpoints. It returns **only the validated subset** of keys (preventing mass assignment) and throws `ValidationError` (a `422` `RpcError`) on failure:

```php
function register(string $email, string $password, string $password_confirmation): array
{
    $clean = validate([
        'email' => $email,
        'password' => $password,
        'password_confirmation' => $password_confirmation,
    ], [
        'email' => 'required|email|unique:users,email',
        'password' => 'required|string|min:8|confirmed',
    ]);

    // $clean contains only 'email' and 'password'
    return $clean;
}
```

Supported rules: `required`, `nullable`, `sometimes`, `string`, `int`/`integer`, `float`/`numeric`, `bool`/`boolean`, `array`, `email`, `url` (http/https only), `uuid`, `ip`, `alpha`, `alpha_num`, `slug`, `date` (a date that exists, up to 100 characters: `2026-02-30` fails), `min:N`, `max:N`, `between:A,B` (UTF-8 `mb_strlen` aware), `in:a,b`, `not_in:a,b`, `regex:/.../`, `confirmed`, `same:field`, `different:field`, `unique:table,col,exceptId`, `exists:table,col`, dot-notation (`user.email`), wildcards (`items.*.qty`), and custom closures.

How the size and list rules read their input:
- `min`, `max` and `between` compare the **number** when the field also has `int`, `integer`, `float` or `numeric`, even though form and query values arrive as strings: `required|integer|min:1|max:10` rejects `"999"`. Otherwise they compare a string's length in characters.
- An array is sized by its item count only when the field has the `array` rule. Without it, a list fails `min`/`max`, so `password[]=` sent eight times doesn't pass `required|min:8`.
- A `|` inside a regex's delimiters belongs to the pattern, and rules after it still run: `regex:/^(draft|live)$/i|max:5`. Rules can also be given as an array (`['required', 'regex:/^a|b$/', 'max:5']`), which never needs splitting.
- `items.*.qty => required` fails when `items` is missing or isn't a list. An empty list has no items to check, so it passes; add `items => 'required|array|min:1'` to require at least one.
- `uuid` accepts versions 1 to 8.

## Sessions & CSRF

`Lyn\Auth\Session` configures `HttpOnly`, `SameSite=Lax`, `Secure` (on HTTPS), and strict mode, with an automatic in-memory fallback in CLI/tests (`Session::useMemory(true)`):

```php
use Lyn\Auth\Session;

Session::put('theme', 'dark');
Session::flash('notice', 'Saved!');
$msg = Session::getFlash('notice'); // read once, then removed

$token = Session::csrfToken();
$ok    = Session::verifyCsrf($candidate); // constant-time hash_equals
```

- **`Secure` behind a TLS-terminating proxy**: the cookie is `Secure` when the request came over HTTPS (`HTTPS`,
  port 443, or `X-Forwarded-Proto: https`). If your proxy terminates TLS without sending `X-Forwarded-Proto`, set
  `SESSION_SECURE_COOKIE=true` in `.env` or call `Session::secureCookie(true)` in the bootstrap file.
- **`$_SESSION` in `.lyn` files**: a function in a `.lyn` file that reads or writes `$_SESSION` starts the
  session first (`Session::start()`, which does nothing when it has started), so PHP's own session array works
  in server functions, pages and endpoints, as in the README's `add_to_cart()`:

  ```php
  function visits(): int
  {
      $_SESSION['visits'] = ($_SESSION['visits'] ?? 0) + 1;   // kept from one call to the next
      return $_SESSION['visits'];
  }
  ```

  Plain `.php` files (a bootstrap file, a controller) start it with `Session::start()` before they use
  `$_SESSION`; `Session::get()`/`put()` start it themselves.
- **Your own `session_start()`**: a function in a `.lyn` file that calls `session_start()` starts the session itself,
  with the options it gives. `session_start(['read_and_close' => true])`, for example, reads the session without
  making the visitor's other requests wait. Lyn only sets the cookie's flags first (`HttpOnly`, `SameSite=Lax`,
  `Secure` on HTTPS, strict mode); an option you give wins.
- **Closing the session early** (`session_write_close()`) lets the visitor's other requests through while a slow one
  goes on. `Session` and `Auth` still save after it, a sign-in or a sign-out too: they open the session for that
  moment and close it again. Once you have sent output, PHP can't open it: saving then throws a `RuntimeException`,
  and reading goes on working.
- **The session's name and lifetime** belong in the bootstrap file. `Session`, `Auth`, `$_SESSION` and your own
  `session_start()` then share one session:

  ```php
  // app/boot.php
  session_name('shop');                                        // the cookie's name (PHP's own is PHPSESSID)
  session_set_cookie_params(['lifetime' => 30 * 24 * 3600]);   // the browser keeps it for 30 days
  ```

  A name set in one function only makes a second session there: it doesn't hold what other functions, or
  `Auth::login()`, keep in the first. The server has to keep the data as long as the browser keeps the cookie: set
  `session.gc_maxlifetime` in `php.ini` to the same number of seconds. (`ini_set()` isn't enough on Debian and
  Ubuntu, which delete old sessions by the value in `php.ini`.)
- **Start the session before any output**: if a web request starts the session after output was sent, the
  cookie can't be set. Reads then see an empty session and writes (`put`, `Auth::login()`, ...) throw a
  `RuntimeException` naming where the output started, rather than a login that looks successful and isn't
  saved. Call `Session::start()` early in the bootstrap file if you echo output yourself.

## Authentication, Gates & Signed Tokens

`Lyn\Auth` is **both** a PHP 8 attribute and a static API — one `use Lyn\Auth;` covers everything:

```php
use Lyn\Auth;
use Lyn\Route;

// Configure once in bootstrap
Auth::configure(table: 'users', loginRedirect: '/login', secret: (string) env('APP_KEY'));
Auth::defineGate('admin', static fn (array $u): bool => ($u['role'] ?? '') === 'admin');

// Sign in (Argon2id/bcrypt verify, dummy verify on missing user, session_regenerate_id on login)
if (Auth::attempt(['email' => $email, 'password' => $password])) {
    $user = Auth::user(); // password column automatically stripped
}

// Protect a page (redirects guests to /login, 403 on failed gate)
#[Auth]
function Dashboard(): mixed { ... }

// Protect a JSON endpoint or server function (401 JSON for guests, 403 on failed gate)
#[Auth('admin')]
#[Route('/api/admin/stats')]
function admin_stats(): array { ... }

// Stateless HMAC-SHA256 signed tokens (for APIs, email links, password resets)
$token   = Auth::issueToken(['sub' => $user['id']], ttlSeconds: 3600, type: 'password-reset');
$payload = Auth::verifyToken($token, type: 'password-reset'); // null if tampered, expired or another type
Auth::revokeToken($payload['jti'], $payload['exp']);          // single use: refused from now on with checkRevoked: true
```

`Auth::attempt()` takes as long for an unknown email as for a wrong password, so response times don't reveal
which accounts exist. After a successful login it re-hashes the password when the stored hash was made with
older settings (bcrypt, or a lower cost), so hashes move to Argon2id as users sign in.

**A changed password signs the user out everywhere.** With the users table of `Auth::configure()`, a session remembers
which password it was signed in with and ends when the stored hash changes. Sign in again where it was changed, so
that session continues (with a new id), and revoke tokens if you issue them:

```php
Db::table('users')->where('id', $id)->update(['password' => Auth::hash($new)]);
Auth::login($id);
Auth::revokeUserTokens($id);
```

With a `userResolver` or `currentUserResolver` of your own, ending sessions is up to your code.

**Responses for signed-in visitors aren't for shared caches.** When a request asked `Auth` who the visitor is and it
was someone, `App` adds `Cache-Control: private, no-cache` unless the response (or PHP's session) already set one.

### Signed tokens: type, audience and clock leeway

Every token carries a type (`typ`), and `verifyToken()` only accepts the type it is asked for, so a token made
for one purpose can't be used for another. Without `type:` both sides use the generic type `'token'`; give
each purpose its own (`'password-reset'`, `'verify-email'`, ...). Pass `audience:` to both to bind a token to
one receiver: a token that names an audience is refused wherever that audience isn't checked.

Tokens issued by Lyn 0.8 or earlier have no type and are refused: links sent before the upgrade stop working.

`verifyToken()` allows 30 seconds of clock difference between servers on `exp`, `nbf` and `iat` (change it with
`leeway:`).

### Stateless sign-in (`Auth::useStatelessToken()`)

`Auth::useStatelessToken()` reads the user from a signed token in a cookie or an `Authorization: Bearer` header.
Only tokens of type `Auth::TOKEN_ACCESS` count, so a password-reset link can't sign anyone in:

```php
Auth::useStatelessToken('lyn_token');
$token = Auth::issueToken(['id' => $user['id'], 'role' => $user['role']], 900, type: Auth::TOKEN_ACCESS);
```

The token's payload *is* the user: it isn't reloaded from the database, so a changed role only takes effect when
the token expires. Keep the TTL short. Signing out, and taking tokens back, work before then:

```php
Auth::logout();                 // revokes the token this request was signed in with (cookie or Bearer)
Auth::revokeToken($jti, $exp);  // one token, by its id: every token from issueToken() has a `jti`
Auth::revokeUserTokens($id);    // every token of user $id issued before now, e.g. after a password change
```

`revokeUserTokens()` matches the token's `sub` claim, or without one the id column of `Auth::configure()` (`id`
by default), and refuses tokens issued before the call, to the microsecond (tokens carry `iatu`, their issue time
in microseconds, next to `iat`). Tokens issued after it, even within the same second, such as the new token you
hand back after a password change, still work. It keeps the entry for a week by default; pass `longestTtl:` if you
issue tokens that live longer. Under `useStatelessToken()`, `logout()` revokes the current token and also tells
the browser to delete its cookie (path `/`; clear it yourself if you set it with another path).

`useStatelessToken()` always checks revocations. `verifyToken()` checks them when asked:
`Auth::verifyToken($token, type: 'password-reset', checkRevoked: true)`.

**Where revocations are kept.** By default, as small files in this user's own folder in the system temp directory
(`/tmp/lyn-<uid>`), which every PHP worker of one host that runs as the same user shares; entries are dated with when they can be forgotten (when the token would have expired
anyway) and cleaned up now and then. Apps whose tokens are checked on several hosts need a store those hosts
share: implement `Lyn\Auth\TokenRevocations` (two methods, `put(key, value, until)` and `get(key)`) over Redis or
your database, and pass it to `Auth::useRevocationStore()`:

```php
use Lyn\Auth\TokenRevocations;

Auth::useRevocationStore(new class ($redis) implements TokenRevocations {
    public function __construct(private \Redis $redis) {}
    public function put(string $key, int $value, int $until): void
    {
        $this->redis->set("lyn:revoked:$key", $value, ['exat' => $until]);
    }
    public function get(string $key): ?int
    {
        $v = $this->redis->get("lyn:revoked:$key");
        return $v === false ? null : (int) $v;
    }
});
```

Each request signed in with a token then does one or two lookups in the store (the token's id, and its user).

### Dev Account Impersonation

During development, `Auth::impersonate($user)` switches the active session while remembering the original user ID so `Auth::stopImpersonating()` restores it cleanly. Apps with custom session stores can hook into [Lyn Studio's](studio.md) one-click impersonation via `Auth::configure(currentUserResolver: ..., accountsResolver: ..., impersonateHandler: ..., stopImpersonatingHandler: ...)`.

## Rate Limiting

Protect any page, JSON endpoint, or server function with `#[RateLimit]`:

```php
use Lyn\RateLimit;

#[RateLimit(max: 5, decaySeconds: 60)]                  // 5 a minute from each address (an IPv6 /64 network is one)
#[RateLimit(max: 10, decaySeconds: 3600, by: 'email')]  // and 10 an hour for each email, from any address
function sign_in(string $email, string $password): string { ... }
```

When exceeded, Lyn returns HTTP `429 Too Many Requests` with `Retry-After` and `X-RateLimit-*` headers (a
server function call throws in the browser with status 429).

- **Who is counted.** By default, each visitor's address. `by: 'email'` counts per value of the `$email`
  parameter instead (trimmed, in lowercase), so guesses at one account spread over many addresses still add
  up. The attribute is repeatable: put one per address and one per account on a login function.
- **Where counts are kept.** In files, so they outlive the request: PHP-FPM, mod_php and `php -S` start every
  request with nothing in memory. With `App`, the files are under the project's cache folder
  (`.lyn-cache/ratelimit`); otherwise in this user's own folder in the system's temp folder. Only the command line (tests, scripts)
  counts in memory. Choose the folder with `RateLimiter::useDirectory('/path/to/ratelimit')` in your
  bootstrap file; several servers behind a load balancer need a folder they share.
- **Behind a reverse proxy** (nginx, a load balancer, a CDN), every request comes from the proxy's address,
  so all visitors would share one count. Say which proxies to believe, and Lyn takes the visitor's address
  from their `X-Forwarded-For` header:

  ```php
  Request::trustProxies(['10.0.0.0/8', '127.0.0.1']);   // in app/boot.php; or in .env:
  // LYN_TRUSTED_PROXIES=10.0.0.0/8,127.0.0.1
  ```

  `'*'` believes whichever address connects (then only the last address in the header is used): only when
  the app can't be reached except through the proxy. Without trusted proxies the header is ignored, since
  anyone can send it. `lyn serve` already passes the real address on.

## HTTP Middleware

Register global middlewares on `Lyn\Http\App` or attach per-route/per-function middlewares with `#[Middleware]`:

```php
use Lyn\Http\App;
use Lyn\Http\Cors;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Http\SecurityHeaders;
use Lyn\Middleware;

// Global stack in public/index.php
App::fromConfig(__DIR__ . '/../lyn.json')
    ->use(new SecurityHeaders())
    ->use(new Cors(allowedOrigins: ['https://app.example.com']))
    ->run();

// Per-route or per-endpoint attribute (repeatable)
#[Middleware(AuditLog::class)]
#[Route('/api/orders', method: 'POST')]
function create_order(int $itemId): array { ... }
```

Any invokable class or callable matching `function (Request $request, Closure $next): Response` can be used as middleware.

`App` adds the `SecurityHeaders` defaults (nosniff, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy`,
`Cross-Origin-Opener-Policy: same-origin`, `Permissions-Policy`, a baseline CSP, HSTS over HTTPS) to every
response even without `->use(new SecurityHeaders())`. Register your own `SecurityHeaders([...])` to change some of
them (a value of `''` leaves one out), or call `$app->withoutSecurityHeaders()` when your web server sets them.

`SecurityHeaders` adds these to every response that doesn't already set them (compared in any case):

| Header | Value |
|---|---|
| `X-Content-Type-Options` | `nosniff` |
| `X-Frame-Options` | `SAMEORIGIN` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `Permissions-Policy` | `camera=(), microphone=(), geolocation=()` |
| `Content-Security-Policy` | `base-uri 'self'; object-src 'none'; frame-ancestors 'self'` |
| `Strict-Transport-Security` | `max-age=31536000`, on HTTPS requests only |

The CSP is a baseline that can't break a page: it stops a `<base>` tag pointing elsewhere, plugin content and framing by other sites. It leaves scripts and styles alone, because Lyn pages use inline scripts; set your own `Content-Security-Policy` (on a response, or `new SecurityHeaders(['Content-Security-Policy' => ...])`) to go further. HSTS is sent only when `$request->isSecure()`: PHP's `HTTPS` variable is on, or a trusted proxy (`LYN_TRUSTED_PROXIES`) says `X-Forwarded-Proto: https`. It leaves out `includeSubDomains` and `preload`, which commit every subdomain to HTTPS; add them when you mean to. Pass `''` as a header's value to leave it out.

Every middleware sees the request as it came: its URI, headers, cookies, body and the visitor's address. What
`$next` does depends on where the attribute is:

| `#[Auth]`, `#[RateLimit]`, `#[Middleware]` on | `$next($request)` |
| --- | --- |
| a page | renders the page |
| a layout | renders the page inside it: a layout's `#[Auth]` protects every page that uses the layout |
| a JSON endpoint | runs the function and returns its response |
| a server function | runs the function: a transaction or a lock covers the call. The response is `200` when it returns, or the error's status (`RpcError`'s, else `500`) when it throws; the exception then reaches the browser as usual |

A middleware that returns an error response without calling `$next` refuses the call: a server function call
then throws in the browser with that status and the response's `{"error": "..."}` message.

Attributes on a page or a layout don't cover the server functions its event handlers call: each server
function is a URL of its own, so give it its own `#[Auth]`.

`$request->path` is the one URL of what the router opens: `/admin/`, `//admin` and `/%61dmin` are all `/admin`, so a
middleware can compare it. `$request->uri` is what the browser sent.

#### What guards cover

`#[Auth]`, `#[Permission]`, `#[RateLimit]` and `#[Middleware]` check calls from **outside**: a browser, an HTTP client,
the Admin Console, another service. When your own PHP calls a guarded function, for example a page that calls it while
it renders, it simply runs. Guard the page as well, or call `Auth::authorize('ability')` inside the function.

- A guarded function that markup uses is never compiled to JavaScript: the browser asks the server for its value, and
  the guard runs.
- A component inside a page can have `#[Auth]` and `#[Permission]`: others see nothing of it (`#[Permission]` can show a
  `fallback`). In markup that re-renders in the browser, `#[Permission]` hides it, but its markup is in the page's
  JavaScript: keep secrets in server functions. `#[Auth]` is a compile error there.
- `#[RateLimit]`, `#[Middleware]` and `#[Service]` on a component inside a page are compile errors: they need a whole
  request.
- A guard PHP would ignore is a compile error: `#[Auth]` without `use Lyn\Auth;`, a misspelled name, a guard on a
  parameter or on a closure, `#[Middleware]` without a class.
- `lyn check` reports a guard on a function that only your own PHP calls, since it would never run.
- `ServerRegistry::configure(guard: ...)` covers every server function call, those from the Admin Console included.

### Writing a Custom Middleware Class

```php
<?php

namespace App\Middleware;

use Closure;
use Lyn\Auth;
use Lyn\Http\Request;
use Lyn\Http\Response;

final class AuditLog
{
    public function __invoke(Request $request, Closure $next): Response
    {
        $start = hrtime(true);
        $response = $next($request);
        $ms = round((hrtime(true) - $start) / 1e6, 2);

        $userId = Auth::id() ?? 'guest';
        error_log("[audit] {$request->method} {$request->path} -> {$response->status} ({$ms}ms) user={$userId}");

        return $response;
    }
}
```

### Authorization Gates (`Auth::defineGate()`)

Register reusable ability gates in `app/boot.php` and enforce them with `#[Auth('ability')]`:

```php
use Lyn\Auth;

Auth::defineGate('manage-billing', static fn (array $user): bool =>
    in_array($user['role'] ?? '', ['owner', 'treasurer'], true)
);

// Enforced automatically on pages, JSON endpoints, and server functions:
#[Auth('manage-billing')]
function refund_invoice(int $invoiceId): array
{
    return ['refunded' => $invoiceId];
}
```

### Granular RBAC & Permission Objects (`#[Permission]`, `isAllowed()`, `<div permission="...">`)

Beyond coarse gates, Lyn provides full **Granular RBAC** backed by auto-discovered **Permission Objects**, admin-creatable **Roles**, and **User Groups** managed from [`/_lyn/admin`](admin.md#8-granular-rbac--permission-objects-roles--user-groups):

- **JSX element & component gating**: `<div permission="tasks.create">...</div>` or `<DeleteButton permission="tasks.delete" />` — enforced in both SSR and reactive browser JS (`<meta name="lyn-permissions">`), never leaking `permission=` into DOM HTML.
- **Component body & JSX flow checks**: call `isAllowed('tasks.create')` or `is_allowed('tasks.create')` in PHP or reactive JSX expressions (supports `*`, `prefix.*`, `prefix:*`, and OR `a|b`).
- **Endpoint & component attribute**: `#[Permission('tasks.delete', label: 'Delete Tasks', group: 'Tasks')]` enforces HTTP `401`/`403` on JSON endpoints and server RPCs while auto-registering the permission key into the RBAC catalog.
- **Programmatic API**: `Lyn\Permissions::define()`, `Permissions::createRole()`, `Permissions::setRolePermissions()`, `Permissions::createUserGroup()`, `Permissions::setGroupRoles()`, `Permissions::setGroupMembers()`, and `Permissions::allowed($key)`. A role or group that doesn't exist is refused with an `InvalidArgumentException` ("Role #9 not found."), and a change that fails leaves everything as it was. Member ids aren't looked up, since your users needn't be in this database.

See the complete guide in [Admin Console (`/_lyn/admin`) & Granular RBAC](admin.md).

### Structured Validation Error Payload (HTTP 422)

When `validate($data, $rules)` fails inside a JSON endpoint or server function, Lyn returns HTTP `422` with per-field messages:

```json
{
  "ok": false,
  "error": "Validation failed",
  "data": {
    "errors": {
      "email": ["The email field must be a valid email address."],
      "password": ["The password field must be at least 8 characters."]
    }
  }
}
```

## OAuth 2.0 / Social Login (PKCE S256)

`Lyn\Auth\OAuth` provides zero-dependency OAuth 2.0 Authorization Code + PKCE (S256) with stateless HMAC-signed `state` CSRF cookies and built-in presets for **GitHub**, **Google**, **Discord**, and **Microsoft** (plus `OAuth::registerProvider()` for any custom OIDC/OAuth2 provider).

```php
// app/boot.php
use Lyn\Auth\OAuth;

OAuth::configure(
    provider: 'github',
    clientId: env('GITHUB_CLIENT_ID'),
    clientSecret: env('GITHUB_CLIENT_SECRET'),
    redirectUri: 'https://myapp.com/auth/github/callback',
);
```

```php
// ui/api/SocialAuth.lyn
use Lyn\Auth;
use Lyn\Auth\OAuth;
use Lyn\Db\Db;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Route;

#[Route('/auth/{provider}')]
function oauth_start(string $provider): Response
{
    return OAuth::redirect($provider);
}

#[Route('/auth/{provider}/callback')]
function oauth_callback(string $provider, Request $req): Response
{
    $profile = OAuth::handleCallback($provider, $req);

    // Find the account by the provider's own id: a returning user
    $link = Db::table('social_logins')->where('provider', $provider)->where('provider_id', $profile->id)->first();
    $userId = $link['user_id'] ?? null;

    // A new provider for an existing account: only by an address the provider verified
    if ($userId === null && $profile->email !== null) {
        $userId = Db::table('users')->where('email', $profile->email)->first()['id'] ?? null;
    }
    $userId ??= Db::table('users')->insertGetId(['name' => $profile->name, 'email' => $profile->email]);
    if ($link === null) {
        Db::table('social_logins')->insert(['provider' => $provider, 'provider_id' => $profile->id, 'user_id' => $userId]);
    }

    Auth::login((int) $userId);
    return new Response(302, ['Location' => '/', 'Set-Cookie' => OAuth::clearStateCookie($provider)], '');
}
```

**Emails.** `$profile->email` is set only when the provider verified the address; otherwise it is `null` and
the address is in `$profile->unverifiedEmail`. Never find an account by `unverifiedEmail`: anyone can put
someone else's address on their own GitHub, Discord or Microsoft account, and an app that signs in by email
would sign them into that person's account. Microsoft addresses are always unverified (a tenant's admins
set `mail` and `userPrincipalName`). For GitHub, Lyn reads `/user/emails` and returns the primary verified
address. For a custom provider, the address is verified when the profile has OIDC's `email_verified: true`,
or when you register it with `'emailVerified' => true` (only for a provider that never returns an address it
hasn't verified).

**State cookie.** `OAuth::redirect()` sets a signed, `HttpOnly`, `SameSite=Lax` state cookie that lasts 10
minutes. It is `Secure` when the provider's `redirectUri` is https (pass `secureCookie:` to choose). Send
`OAuth::clearStateCookie($provider)` with the callback's response, as above, so the state can't be used
again. The cookie is signed with `APP_KEY` (from `.env` or the environment), or `OAuth::setStateSecret()`.

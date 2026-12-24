# Running Lyn without a framework

```php
<?php
// public/index.php
require __DIR__ . '/../lyn/src/Autoloader.php';
\Lyn\Autoloader::register();

use Lyn\Lyn;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;

session_start();
$app = __DIR__ . '/../app.lyn';

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === Lyn::DEFAULT_RPC_PATH) {
    ServerRegistry::configure(guard: function (string $function, array $args): bool {
        if (!isset($_SESSION['user_id'])) {
            throw new RpcError('Please sign in', 401);
        }
        return true;
    });
    Lyn::serveRpc($app);
    exit;
}

echo Lyn::renderPage($app, 'App', title: 'My app', inlineRuntime: true);
```

`renderPage` compiles the file on first use and caches the result until the file (or Lyn) changes. Pass
`runtimePath: '/lyn.js'` instead of `inlineRuntime: true` to serve the runtime (`runtime/dist/lyn.js`) as a cached file.

For a project, pass a `Project` instead of a path: `$app = \Lyn\Project::fromConfigFile(__DIR__ . '/../lyn.json');`.
To put components inside pages another template engine renders (Twig, plain PHP), use `Lyn\Integration\Islands`:
`$islands->render('Cart', [...])` where a component goes, and `$islands->inject($html)` (or `scripts()`) at the end.

## Server functions are public endpoints

Every function an event handler calls, or markup calls on the server, can be called by anyone who can reach the
page, with any arguments. Treat it like a controller action:

- **Check permissions** in the function, or for all of them with `ServerRegistry::configure(guard: ...)`. The guard
  receives the function name and raw arguments; return `false` (403) or throw `RpcError` to refuse.
- **Declare parameter types.** Arguments are checked against them before the call (`int`, `float`, `string`,
  `bool`, `array`, nullable and union types of these, or `mixed`). A function with a parameter the browser can't
  send, such as an object, is refused when the file loads.
- **Throw `RpcError` for messages meant for the user**: `throw new RpcError('Name is taken', 409)`. A handler can
  catch it with `try { ... } catch (\Throwable $e) { $error = $e->getMessage(); }`.
- **Other exceptions are hidden**: the browser gets "Server function save() failed" and the real error goes to
  `error_log` (or `ServerRegistry::configure(logger: ...)`). The dev server shows it to a browser on
  your own computer, with passwords masked, and in the terminal.

Requests must be `POST` with `Content-Type: application/json` and an `X-Lyn-Rpc: 1` header, and cross-origin
requests are refused. Together these block cross-site form posts (CSRF). Bodies over 1 MiB are refused
(`configure(maxBodyBytes: ...)`).

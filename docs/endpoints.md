# JSON endpoints

Your own pages don't need an API: event handlers call server functions directly. When something else needs
your data, such as a mobile app, a partner, a script or a webhook, give a plain function a URL with
`#[Route]`. What it returns is sent as JSON.

```php
<?php
// ui/api/Loans.lyn
namespace App\Ui\Api;

use Lyn\Http\Response;
use Lyn\Route;
use Lyn\Runtime\RpcError;

#[Route('/api/v1/loans/{id}')]
function loan(int $id): array
{
    return find_loan($id) ?? throw new RpcError('Loan not found', 404);
}

#[Route('/api/v1/loan-quote')]
function loanQuote(int $configId, float $principal, int $termMonths = 12): array
{
    return quote($configId, $principal, $termMonths);
}

#[Route('/api/v1/loans', method: 'POST')]
function applyForLoan(int $configId, float $amount, string $purpose = ''): Response
{
    $loan = create_loan($configId, $amount, $purpose);
    return Response::json($loan, 201, ['Location' => "/api/v1/loans/{$loan['id']}"]);
}
```

```bash
curl http://127.0.0.1:8080/api/v1/loans/7
curl 'http://127.0.0.1:8080/api/v1/loan-quote?configId=2&principal=20000'
curl -X POST http://127.0.0.1:8080/api/v1/loans -H 'Content-Type: application/json' -d '{"configId": 2, "amount": 5000}'
```

A route on a function with a lowercase name is an endpoint; on a component (capitalised) it is a
[page](pages.md). Endpoints can live in any `.lyn` file, outside the pages folder too.

## Where the arguments come from

| | `GET`, `DELETE` | `POST`, `PUT`, `PATCH` |
| --- | --- | --- |
| `{param}` in the path | the parameter of that name | the parameter of that name |
| the other parameters | the query string: `?principal=20000` | the keys of a JSON object body: `{"amount": 5000}` |

- **`method:`** is `GET` (the default, which also answers `HEAD`), `POST`, `PUT`, `PATCH` or `DELETE`. One
  URL can have one function per method.
- **Values are converted and checked** against the parameter types. Path and query values are text, so they are
  converted to `int`, `float` or `bool` (`1`, `0`, `true`, `false`, `yes`, `no`, `on`, `off`); query arrays
  are `ids[]=1&ids[]=2`. Body values are JSON, checked the way [server function](components.md) arguments
  are: `int`, `float`, `string`, `bool`, `array` or `mixed`. A parameter without a default must be there.
- **A bad request is a 400**, with a message that says what is wrong: `{"error": "Query parameter 'principal'
  must be a number"}`, `{"error": "Missing \"amount\" in the request body"}`. A body key that is not a
  parameter is refused too. A path value of the wrong type (`/api/v1/loans/abc` for `int $id`) matches no
  endpoint, as with pages. Text that isn't valid UTF-8 (`?q=%C0%AF`) is a 400 too: `{"error": "Query parameter
  'q' is not valid UTF-8"}`, and likewise for path parameters and form fields.
- **JSON bodies nest at most 64 levels** (`Request::JSON_MAX_DEPTH`), here, in server function calls and in
  `Request::json()`. A body that isn't JSON, nests deeper, or holds half of a UTF-16 surrogate pair on its own
  is a 400 that says which: `{"error": "Invalid JSON in request body: it nests deeper than 64 levels"}`.
  `Request::json()` throws that error (an `RpcError` with status 400), and returns `null` only for an empty
  body or one that is a scalar:

  ```php
  #[Route('/api/notes', method: 'POST')]
  function add_note(Request $req): array
  {
      $data = $req->json() ?? [];   // invalid JSON never gets here: the client gets the 400
      return ['saved' => trim((string) ($data['text'] ?? ''))];
  }
  ```
- **A JSON integer past `PHP_INT_MAX`** is never rounded: an `int` parameter refuses it with a 400 that says it
  is outside an int's range.
- **`POST`, `PUT` and `PATCH` take JSON only**, sent with `Content-Type: application/json` (or another
  `+json` type); anything else is a 415. Browsers can't send that from another site without asking first, so
  a form on another site can't post JSON to your endpoints. Bodies are limited like server function calls
  (1 MB by default, `ServerRegistry::configure(maxBodyBytes: ...)`).
- **An endpoint with a `Lyn\Http\Request` or `Lyn\Http\UploadedFile` parameter** also takes other bodies: forms,
  [uploads](uploads-and-storage.md) (`multipart/form-data`, up to 50 MB, within PHP's own `upload_max_filesize`
  and `post_max_size`, see [Uploads](uploads-and-storage.md#how-large-a-file-can-be)) and text. A form on another site can
  send those, with your visitor's cookies, so they are taken only from your own site: a browser request whose
  `Sec-Fetch-Site` isn't `same-origin` (or `none`), or whose `Origin` isn't the `Host` it was sent to, is a
  `403`, as for server functions. Requests without these headers (`curl`, another server) aren't browsers
  carrying someone's cookies, and are let through.
- **The `Request`** is the one the browser sent: its `uri` and `path` are the real URL (`/api/loans/7`, not
  the route), with the cookies, headers and the visitor's address, and what global middleware added with
  `withAttribute()`.

## What comes back

| The function | The response |
| --- | --- |
| returns an array, a string, a number or a boolean | `200`, the value as JSON (`NAN` and `INF` as `null`, as JavaScript's `JSON.stringify` writes them; invalid UTF-8 as U+FFFD) |
| returns `null` (or is `void`) | `204 No Content` |
| returns a `Lyn\Http\Response` | that response, built with one of the helpers below |
| throws `RpcError($message, $status, data: ...)` | that status, with `{"error": $message}` and `"data"` if given |
| throws anything else | `500`, logged; the message is shown only in debug mode |

To choose the status, the headers or the content type, return a `Response`:

```php
Response::json($loan, 201, ['Location' => "/api/v1/loans/{$loan['id']}"]);
Response::text("pong\n");                                       // text/plain, status 200
Response::make($xml, 'application/rss+xml; charset=utf-8');     // any body and content type
Response::make($csv, 'text/csv; charset=utf-8', 200, ['Content-Disposition' => 'attachment; filename="loans.csv"']);
```

The helpers take the body first. The constructor takes the status first, `new Response(int $status, array
$headers, string $body)`, and sets no content type.

JSON responses have `Cache-Control: no-store`. A method the URL doesn't answer is a `405` with an `Allow`
header (a `GET` too, on a URL with only a `POST` endpoint and no page), and `OPTIONS` lists the methods. Exceptions go through the same exception mapper and logger as server
functions (`ServerRegistry::configure(exceptionMapper: ..., logger: ...)`); in Laravel, `abort(404)`,
validation errors, `authorize()` and missing models become the matching 4xx.

## Pages and endpoints together

A `GET` endpoint can't have the URL of a page (`lyn check` says so), but other methods can: `POST /login` can
be an endpoint while `GET /login` is the sign-in page. Literal segments win over parameters, as with pages:
`/api/v1/loans/summary` beats `/api/v1/loans/{id}`.

`lyn list` shows every endpoint with its method, function and where its parameters come from, and `lyn check`
reports two functions answering the same method and URL, and parameters a URL or a JSON body can't carry
(`\DateTime $from`, `object $x`).

## Who can call them

Endpoints are public URLs, like server functions: check who is asking inside each one, the way you would in
a controller. Without a framework, read your own session or an `Authorization` header (`$_SERVER['HTTP_AUTHORIZATION']`).

In Laravel, every endpoint is a route of its own (`php artisan route:list` shows it) behind the `api.middleware`
in `config/lyn.php`, `['api']` by default: no session and no CSRF check, ready for tokens (`['api', 'auth:sanctum']`).
Use `['web']` to have the signed-in user's session and `auth()`; then `POST`, `PUT`, `PATCH` and `DELETE` calls
need the `X-CSRF-TOKEN` header. Your own routes in `routes/api.php` for the same URL win.

# Getting started

You need PHP 8.2 or later. Node.js isn't needed to build or run Lyn apps.

## Try the examples

```bash
git clone https://github.com/lynjsx/lyn-php && cd lyn-php
php bin/lyn serve examples/site          # a small shop: pages, a cart shared across the page, search
php bin/lyn serve examples/app.lyn       # one file with counters, a todo list and a server call
php bin/lyn serve examples/coop          # a cooperative's portal: savings, loans, store, approvals, a JSON API
php bin/lyn serve docs/site              # these docs, as a Lyn site
```

Open http://127.0.0.1:8080, then edit a file under `examples/`: the open page updates as you save. In the coop
example, the buttons under the sign-in form sign in as each demo member (the password is `coop1234`).

## Your first project

Install Lyn from Packagist:

```bash
mkdir hello && cd hello
composer require lynjsx/lyn-php
```


Then add a `lyn.json` that says where your components are and which namespace that folder has:

```json
{
    "sources": { "ui": "App\\Ui" },
    "cache": ".lyn-cache"
}
```

Components in `ui/pages` are pages. `ui/pages/Index.lyn` is the home page (the folder is lowercase, the
namespace keeps PHP's StudlyCase; see [Project structure](project-structure.md)):

```php
<?php
namespace App\Ui\Pages;

use Lyn\Page;

function save_name(string $name): string
{
    return 'Saved ' . strtoupper($name) . ' on the server at ' . date('H:i:s');
}

function Index(): mixed
{
    Page::title('Hello, Lyn');
    $name = state('');
    $status = state('');

    return (
        <main>
            <h1>Hello, {$name === '' ? 'stranger' : $name}!</h1>
            <input value={$name} onInput={(e) => $name = e.target.value} placeholder="Your name" />
            <p>{strlen($name)} characters</p>
            <button onClick={() => $status = save_name($name)} disabled={trim($name) === ''}>Save</button>
            <p>{$status}</p>
        </main>
    );
}
```

Check it and serve it:

```bash
vendor/bin/lyn check     # every problem with file:line:column; "No problems in 1 file" here
vendor/bin/lyn serve     # http://127.0.0.1:8080
```

As you type, the heading and the character count update in the browser: `strlen()` and the `?:` were
compiled to JavaScript. "Save" calls `save_name()`, which runs on the server because a handler calls it.

For changes pushed to the page the moment you save, rather than checked twice a second, install the
`lyn-hmr` binary for your machine:

```bash
vendor/bin/lyn hmr install
```

## In Laravel

The same `composer require`, then components go in `resources/lyn` and render from Blade with
`@lyn('Cart', [...])`, or whole pages from `resources/lyn/Pages`. See [Lyn in Laravel](laravel.md).

## Next

- [Components, state and server functions](components.md): the rules, and what runs where.
- [Pages and navigation](pages.md): URLs, layouts, and SPA navigation after a server-rendered first visit.
- [Limits](limits.md): what Lyn doesn't do yet. Worth reading before a big build.

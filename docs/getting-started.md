# Getting started

You need PHP 8.2 or later with the SQLite extension (`pdo_sqlite`, which Ubuntu and Debian have in a package of its own),
and Composer. Node.js isn't needed to build or run Lyn apps.

```bash
sudo apt install php-cli php-sqlite3 php-mbstring php-xml php-curl composer unzip   # Ubuntu 24.04, Debian 12 and later
brew install php composer                                                         # macOS
```

(Ubuntu 22.04 has PHP 8.1, which is too old: `sudo add-apt-repository ppa:ondrej/php` has newer ones.)

## A new app

```bash
composer require lynjsx/lyn-php
vendor/bin/lyn new my-app
cd my-app
composer install
vendor/bin/lyn serve
```

Open http://127.0.0.1:8080, make an account at `/register`, and look at http://127.0.0.1:8080/_lyn/studio. While you
develop, the app runs its migrations when it is served. The first `composer require` is only there for its `lyn new`; that
folder can go.

`--minimal` is an app without accounts and tables, `--api` a JSON API, `--saas` the default app with projects of which
everybody sees their own. See [the presets](cli.md#starter-presets-lyn-new).

A page for a table, with its migration:

```bash
vendor/bin/lyn make:crud Product --fields=name:string,price:float
vendor/bin/lyn migrate
```

`/products` is for people who are signed in; `--public` opens it to everybody.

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

## By hand, from an empty folder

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

and a `.gitignore` with `vendor/`, `.lyn-cache/` and `.env`.

Components in `ui/pages` are pages. `ui/pages/Index.lyn` is the home page (in an app of `lyn new`, replace the one that is
there; the folder is lowercase, the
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

## From lyn-framework/lyn

The package was called `lyn-framework/lyn` before. The code is the same, and the namespaces and commands haven't changed.
Remove the old name first:

```bash
composer remove lyn-framework/lyn
composer require lynjsx/lyn-php
```

With both in one app, Composer takes an old version of the new one (v0.9.1), and which of the two runs depends on the
autoloader.

## In Laravel

The same `composer require`, then components go in `resources/lyn` and render from Blade with
`@lyn('Cart', [...])`, or whole pages from `resources/lyn/Pages`. See [Lyn in Laravel](laravel.md).

## Next

- [Components, state and server functions](components.md): the rules, and what runs where.
- [Pages and navigation](pages.md): URLs, layouts, and SPA navigation after a server-rendered first visit.
- [Limits](limits.md): what Lyn doesn't do yet. Worth reading before a big build.

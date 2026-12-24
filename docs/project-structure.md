# Project structure and lyn.json

Every Lyn port (PHP, Go, Python, Ruby, and the rest) uses the same project layout and the same `lyn.json`
keys, so a Lyn app looks the same whatever language runs it. This page is the same in every port; only the
code-entry file and the namespace syntax change. In lyn-php the code entry is `app/boot.php`, and the
source folder has a PHP namespace (`App\Ui`).

## The layout

`lyn new my-app` creates:

```
my-app/
├── lyn.json              the project's settings (below)
├── .env                  APP_ENV, APP_KEY (random), APP_NAME, DB settings; never committed
├── .gitignore            .env, the cache, vendor/, dist/, build/, *.sqlite
├── ui/
│   ├── pages/            pages: ui/pages/Index.lyn is /, ui/pages/Layout.lyn wraps them
│   └── components/       components the pages use
├── public/               static files (images, CSS, favicon), served as they are
├── database/
│   ├── app.sqlite        the default SQLite database (created on first use, gitignored)
│   └── migrations/       migrations, run in file-name order
├── app/                  server code in the port's language, with the bootstrap (lyn-php: app/boot.php)
└── tests/                optional
```

lyn-php also writes `composer.json` (so `composer install` is all a new app needs) and `public/index.php`
(the front controller for PHP-FPM or `php -S`).

Other folders under `ui/` are yours: `ui/api/` for JSON endpoints, `ui/billing/` for a team's feature. Every
`.lyn` and `.lphp` file under a source folder belongs to the project.

## File extensions

A source file ends in `.lyn` or in `.lphp`: `Card.lyn` and `Card.lphp` are the same kind of file. Use the one you
like, or both in one project; components, pages, layouts and hot reloading work across them. To switch, rename the
files: nothing in them changes, and addresses stay the same (`ui/pages/About.lphp` is still `/about`).

`"extension"` in lyn.json says which one the generators write (`lyn make`, `lyn make:crud`, `lyn ui:add`, Studio's
UI kit). `lyn new my-app --ext=lphp` starts an app with it. A component can't be in two files, so having both
`Card.lyn` and `Card.lphp` declare `Card` is an error that names both files; the generators replace or refuse the
file that is there, whichever extension it has.

Every Lyn port has two extensions: its own `.lyn…` one, and `l` with the language's (`.lpy`, `.lrs`, `.lgo`).

## lyn.json

```json
{
    "name": "My app",
    "sources": { "ui": "App\\Ui" },
    "pages": "ui/pages",
    "components": "ui/components",
    "extension": "lyn",
    "public": "public",
    "cache": ".lyn-cache",
    "navigation": "spa",
    "bootstrap": "app/boot.php",
    "database": "database/app.sqlite",
    "migrations": "database/migrations",
    "port": 8080
}
```

Every key may be left out; the default is used then. `lyn new` writes them all so they are easy to find and
change. Paths are relative to the folder lyn.json is in (absolute paths work too).

A key with a wrong value is named once on the command line (or in the web server's log) and its default is used:
the other keys still count. `lyn check` and `lyn cache` fail until it is right. Only a wrong `sources` or
`bootstrap` stops the app: without its bootstrap it would run without its sign-in and access rules. Keys Lyn
doesn't know are ignored.

| Key | Meaning | Default |
| --- | --- | --- |
| `name` | The app's name: the Admin Console's title (`<name> Admin`) | none (`Lyn Admin`) |
| `sources` | The source folders and the namespace each one maps to. A list (`["src"]`) gives folders without a namespace rule | `{"ui": "App\\Ui"}` when a `ui/` folder exists |
| `pages` | The pages folder; `false` for none (`#[Route]` endpoints still work) | `pages` (or `Pages`) in the first source folder |
| `components` | The components folder: where `lyn ui:add`, Studio's UI kit and the generators put components | `components` (or `Components`) in the first source folder |
| `extension` | What the generators name source files: `"lyn"` or `"lphp"`. Files of both are always read | `"lyn"` |
| `public` | Static files, served as they are (never dotfiles) | `public/` if it exists |
| `cache` | Compiled files and the cache's data. Give it a folder of its own: `lyn clear` deletes nothing in one that holds something of the app (`.`, `ui`, `public`) | `.lyn-cache` |
| `navigation` | `"spa"`: links load the next page in the background and keep shared layouts alive; `"mpa"`: every link loads a whole page | `"spa"` |
| `bootstrap` | The code every entry point runs first: `.env`, the database, auth, context | none |
| `database` | The default SQLite database: used when the bootstrap connects no database. Opened on the first query | none |
| `migrations` | The migrations folder: `lyn migrate`, `lyn make:migration`, Studio's Migrations tab | `database/migrations` |
| `port` | The port `lyn serve` listens on unless `--port` is given | `8080` |

lyn-php: `"ssr"` is accepted as another name for `"mpa"`. `.env`'s `DB_DSN` (read by the bootstrap `lyn new`
writes) can point at another database, such as MySQL or PostgreSQL; `database` is the SQLite fallback.

## Folder names and case

The standard folders are lowercase: `ui/pages`, `ui/components`. A port may keep another case only where its
language has a hard rule that requires it.

**lyn-php has no such rule.** Lyn loads `.lyn` files itself (Composer's PSR-4 autoloader never sees them),
and PHP namespaces are case-insensitive. So the folders are lowercase and the namespaces keep PHP's usual
StudlyCase: `ui/pages/Index.lyn` declares `namespace App\Ui\Pages;` and `ui/components/Card.lyn` declares
`namespace App\Ui\Components;`. Lyn checks that a file's namespace follows its folder, ignoring case, and its
message suggests the StudlyCase name. Component and page files keep their component's name (`Index.lyn`,
`Card.lyn`). Composer's PSR-4 rule does apply to PHP classes in `app/` (`app/Models/Post.php` is
`App\Models\Post`), as in any PHP project.

## Compatibility

Projects made before this layout keep working unchanged:

- lyn-php: `ui/Pages` and `ui/Components` are still found when `pages` and `components` aren't set, and every
  key lyn-php read before (`sources`, `cache`, `pages`, `navigation`, `bootstrap`) means what it meant. lyn-php
  has no old key names, so it prints no notice.
- Other ports read their old keys and folders too (for example COBOL's `src/`, Lua's `sourceDir`, Java's and
  OCaml's `title`, `data/`, `storage/`) and print one line naming the new key or folder, such as
  `lyn.json: "title" is now "name"`.

`lyn new` only writes the standard layout.

## What `lyn new` writes

Every preset (`--minimal`, `--api`, `--saas`, and the default) writes the same base: `lyn.json` with every key
above, `.env` with a random `APP_KEY`, `.gitignore`, `app/boot.php`, `public/index.php`, `ui/pages/`,
`ui/components/`, `database/migrations/` (empty folders get a `.gitkeep`). The presets differ in what is in
them:

| Preset | ui/pages | ui/components | Other |
| --- | --- | --- | --- |
| default | Index, Login, Register, Dashboard | Counter | users migration, auth in the bootstrap |
| `--minimal` | Layout, Index | Counter | no database code (`database` still works) |
| `--api` | (empty) | (empty) | `ui/api/` endpoints, items migration |
| `--saas` | default + Projects, Settings | Counter | projects migration, `app/Models/ProjectRecord.php` |

The app's name comes from its folder: `lyn new my-shop` names it "My Shop" in `lyn.json` and `.env`.

## Upgrading an existing project

Look at these things:

- **`APP_ENV` (or `LYN_ENV`)**: a name Lyn doesn't know counts as production, with a line in the error log. It counted as
  development. If you develop with a name of your own, such as `docker`, write `local`; `$app->hot()` and `$app->studio()`
  refuse to start otherwise. A `.env` that is there but can't be read, or that is UTF-16, stops the app.
- **Failed jobs**: `Queue::progress()` says `The job failed`, in debug mode too. The exception is in Studio and the log.
- **CRUD pages made by `lyn make:crud`** before this version send every column of the table to the browser, also those
  the page doesn't show. If yours is for a table with password hashes or tokens, make it again with `--force`, or add
  `->select('id', 'name', 'email')` with the columns of the page to its three queries.
  A page made now also keeps ids and other whole numbers beyond 9007199254740991 (2^53 − 1): JavaScript rounds them, so
  *Delete* in an older page could remove the row next to it. Make the page again if your ids are that long (snowflake ids).
- **`/projects` of an app made with `--saas`** (v0.14.0 and before) let anyone read and add projects, also signed out. Give
  the page and `addProject()` an `#[Auth]`, begin `fetchProjects()` with `Auth::authorize();`, and keep whose project it is:
  a `user_id` column, set from `Auth::id()` and asked for in the query, as `lyn new --saas` writes it now.
- **`lyn make:crud` asks for a sign-in** unless you give `--public`, and a page for the users table is for admins. Pages that
  are there already stay as they are: look at those made without `--auth`, which everybody can open and change.
- **Commands don't run the bootstrap's migrations**: `lyn migrate` does, and the app when it is served.
- **A frozen cache means production** (`lyn cache`) when neither `APP_ENV` nor `LYN_ENV` is set.
- **An unknown option is refused** where it was ignored, so a script with a misspelled one stops.
- **`<meta name="lyn-permissions">`** is only in pages whose browser code asks for a permission (`isAllowed()` or
  `permission=""` in something that changes). It was in every page, which opened the database for it. A script of your own
  that reads it needs such a component on the page.

Your `app/boot.php` stays as it is. One made before this version connects and looks for new migrations at every request,
in production too. To spare your pages that, write `Db::register($dsn)` for `Db::connect($dsn)` and put the `migrate()`
line in `if (!Env::isProduction()) { ... }`; then run `lyn migrate` whenever you deploy.

To use the standard layout:

1. Rename `ui/Pages` to `ui/pages` and `ui/Components` to `ui/components` (namespaces stay as they are), and
   set `"pages": "ui/pages"` if lyn.json names the old folder. On a case-insensitive disk (macOS, Windows),
   rename in two steps with git: `git mv ui/Pages ui/pages-tmp && git mv ui/pages-tmp ui/pages`.
2. Add the keys you want: `name`, `components`, `database`, `migrations`, `port`.
3. `"navigation": "ssr"` may become `"mpa"`; both work.

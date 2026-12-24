# Projects: many files, many people

A real app is a folder of `.lyn` files, usually one folder per feature or team. A `lyn.json` at the root
says where they are:

```json
{
    "sources": { "ui": "App\\Ui" },
    "cache": ".lyn-cache"
}
```

Other keys: `"name"`, `"pages"` (the pages folder, or `false`), `"components"`, `"public"`, `"navigation"`
(`"spa"` or `"mpa"`, see [Pages](pages.md)), `"bootstrap"` (a PHP file every entry point runs before
handling a request, see [Context](context.md)), `"database"`, `"migrations"`, `"port"` and `"extension"` (what the generators name source
files: `"lyn"` or `"lphp"`, which mean the same, see [File extensions](project-structure.md#file-extensions)). They are the same
in every Lyn port: [Project structure and lyn.json](project-structure.md) lists them with their defaults.

Files use PHP's own namespaces and `use function`, and the namespace follows the folder, the way PSR-4 works
for classes (`ui/Cart/Cart.lyn` declares `namespace App\Ui\Cart;`):

```php
<?php
// ui/Cart/Cart.lyn
namespace App\Ui\Cart;

use function App\Ui\Design\{Card, Badge};   // components from the design-system team's folder
use function App\Ui\format_money;          // compiled to JavaScript too, because reactive markup uses it

function Cart(array $products): mixed
{
    $message = state('');
    return (
        <Card title="Your cart">
            ...
            <button onClick={() => $message = place_order($quantities)}>Place order</button>
        </Card>
    );
}
```

`place_order()` lives in `ui/Cart/actions.lyn` and runs on the server because a handler calls it.
[examples/team-app](../examples/team-app) is the full example.

What the compiler checks across files, with `file:line:column` and a suggested fix:

- **Props**: `<Card titel="x">` is "`<Card>` has no prop 'titel'. Did you mean 'title'?"; a missing prop without
  a default, and children passed to a component that takes none, are errors too. When the design-system team
  renames a prop, `lyn check` lists every call site that breaks.
- **Names**: an unknown component or function suggests the `use function` line, or a near spelling.
- **Duplicates**: two files declaring the same name, and a file whose namespace doesn't match its folder.
- **Server functions**: a parameter the browser can't send (an object type) is reported where it's declared,
  with the handler that calls it.

Handlers can be passed down: `<Button onClick={() => $count++} />` works whether `Button` is static or
interactive; `Button` puts `onClick={$onClick}` on its `<button>`.

Only changed files and the files that use what changed are recompiled. Compiled files load each other on
demand, so a page pays only for the components it renders. `lyn cache` freezes everything for production:
the source files aren't even checked for changes.

[Lyn for large teams](teams.md) covers folder conventions, reviewing server functions, and CI.

## Upgrading

**A second file extension (lyn-php 0.14).** Source files may end in `.lphp` as well as `.lyn`; nothing changes for a
project that uses `.lyn`. See [File extensions](project-structure.md#file-extensions). `lyn serve` needs the
`lyn-hmr` program of this version: run `lyn hmr install` again (until then, pages poll for changes).

**To the standard project format (lyn-php 0.14).** Every Lyn port now shares one layout (`ui/pages`,
`ui/components`, `public/`, `database/migrations/`, `app/`) and one set of `lyn.json` keys; see
[Project structure and lyn.json](project-structure.md). Existing projects need no change: `ui/Pages` and
`ui/Components` are still found, `"ssr"` still works (`"mpa"` is the new name), and every old key means what
it meant. New, all optional: `name`, `components`, `public`, `database`, `migrations`, `port`; and `sources`
may be left out when the sources are in `ui/` with the namespace `App\Ui`. `lyn new` writes the lowercase
folders; the api preset's endpoints moved from `ui/Api` (`App\Api\Api`) to `ui/api` (`App\Ui\Api`), and its
database from `database/api.sqlite` to `database/app.sqlite`.

**Studio and the Admin Console are shared files (lyn-php 0.14).** Their pages moved out of the PHP classes into
`src/Dev/ui/` (`studio.html`, `studio-graph.js`, `admin.html`, `admin-login.html`, `admin-forbidden.html`), the same
files in every Lyn port; what differs comes from their API ([Studio and Admin API](studio-api.md)). They look and
work as before. If you read the Admin `api/schema` yourself: `framework` is now an object
(`{"name":"Lyn PHP","id":"lyn-php",...}`; it was the string `"lyn-php"`), and parameters carry `valueType` next to
`phpType`. Studio's UI kit, remote installs and generators put components in `ui/components` when no components
folder exists yet (an existing `ui/Components` is still used).

**The Admin Console's sign-in in development (lyn-php 0.14).** The quick sign-in without a password now appears only
while no guard, ability, authenticator or `LYN_ADMIN_PASSWORD` is configured, on a `localhost` or loopback address, and
not to visitors of a proxy or tunnel (since 0.13.1). `LYN_ADMIN_PASSWORD` no longer switches the `Host` check off in
development: with `lyn serve --host=my-mac.local` or a tunnel, add the name to `.env` (`LYN_ADMIN_HOSTS=my-mac.local`).
See [Admin Console](admin.md).

**Roles and groups that don't exist (lyn-php 0.14).** `Permissions::setGroupRoles()`, `setGroupMembers()` and
`setRolePermissions()`, and the role ids of `createUserGroup()` and `updateUserGroup()`, now throw an
`InvalidArgumentException` for a role or group that doesn't exist, where they used to store the id. A seeder must make
the roles before the groups. Rows that an earlier version stored for such ids no longer give anyone a permission, and are
removed when a new role gets the id. The Admin Console's Access Control no longer makes its tables when it is opened,
only with the first change; `Permissions::ensureTables()` in a migration or `app/boot.php` makes them earlier.

**Redirects with a space in front (lyn-php 0.14).** `Page::redirect(' /inside')` now throws like a URL of another host,
because browsers drop the space: `trim()` a target that comes from a form. `Lyn\Auth`'s account lists give `id` from the
configured id column, also when the table has another column called `id`.

**Error details only on your own computer (lyn-php 0.14, stricter).** Under `lyn serve` and with `$app->hot()`, the message,
source and stack of an error, and the components' source maps, go only to a browser on the computer that runs the server.
Somebody who opens the site over the network or through a tunnel gets a plain error page; look in the terminal, or open the
page at `localhost`. Passwords and keys in what is shown are masked. In Docker or a virtual machine the browser counts as
another computer: read the details in the terminal there. An error now always names the right line of the `.lyn` file.
See [Dev Error Page](studio.md#dev-error-page).

**A mistake in a schedule doesn't stop the app (lyn-php 0.14).** `cron()`, `dailyAt()` and `timezone()` no longer throw for
what they can't read: that task is reported as failed, and the rest of the app works. A test that relied on the exception
can ask `$task->problem()`. See [When a Task Fails](schedule.md#when-a-task-fails).

**Profiles without an id (lyn-php 0.14, stricter).** `OAuth::handleCallback()` throws when the provider's answer has no `sub` or
`id`, where it used to return a user with the id `''`. The message of a failed migration now starts with the name of its file.

**Live events in transactions (lyn-php 0.14).** `Live::publish()` inside `Db::transaction()` returns 0 instead of a
number: the event is stored with the COMMIT, and numbered then. The events of writes on another database connection are
now kept where pages ask for them, on the default connection or the one of `Live::useConnection()`; they used to go to
the connection of the write, where no page looked. See [In a transaction](live.md#in-a-transaction).

**Prefilled textareas (lyn-php 0.13.2).** A `<textarea value={$text}>` in markup that the browser re-renders (behind a
condition, in a list row) was empty as soon as the page had loaded. It now keeps its text, also what a visitor typed
before the page's JavaScript ran, and a form's reset brings the text back. A value that starts with a line break keeps it.

**Text typed before the page has started (lyn-php 0.13.2).** What a visitor typed or chose in an `<input>` (also a checkbox
or a radio button) or a `<textarea>` before the page's JavaScript ran, or what the browser filled in after a reload, now
stays in markup that the browser re-renders, when the server wrote the field for the value the state has. The state
doesn't know it until an event reports it: the first handler that runs gets it from `$ev->target`, and a re-render of that
markup before then shows the state again. A `<select>` shows the state from the start.

**While you develop (lyn-php 0.14).** Studio's new **Activity** tab shows sent mail and scheduled tasks, so in
development the last 50 mails and each task's last run are kept for a day in `.lyn-cache/studio`; in production nothing is
([what is kept](studio.md#what-is-kept-for-these-pages)). `lyn serve` ends with a message when its port is taken. Two processes that migrate the same folder on one machine no longer run a migration
twice: the second waits. A component's folder is found whatever the case of its name, and new ones are lowercase.

**Primary keys (lyn-php 0.14).** `Schema::columns()` tells the primary key on PostgreSQL and SQL Server too (`pk` was
always `false` there), and on MySQL no longer takes a unique column for it in a table without one. The CRUD generator
asks for key columns that the database doesn't fill in, such as a `tenant_id`.

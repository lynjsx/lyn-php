# Lyn for large teams

How to lay out a Lyn codebase that many people change at once, and what the tooling checks for you.

## One folder per team or feature

```
ui/                      App\Ui
  Design/                App\Ui\Design      the design-system team: Card, Button, Badge, format_money()
    Card.lyn
    Button.lyn
  Cart/                  App\Ui\Cart        the checkout team
    Cart.lyn            components
    actions.lyn         server functions
  Account/               App\Ui\Account     the accounts team
    ...
  Pages/                 App\Ui\Pages       URLs: thin pages that compose the teams' components
    Layout.lyn          the site shell (navigation, footer), owned by whoever owns the shell
    Checkout/Index.lyn  /checkout
```

- **The namespace follows the folder**, like PSR-4. `lyn.json` maps the root (`{"sources": {"ui": "App\\Ui"}}`)
  and a file in `ui/Cart` that doesn't declare `namespace App\Ui\Cart;` is an error. People find code where
  its name says it is, and two teams can both have a `Header` without colliding.
- **Several roots** for a modular monolith: `{"sources": {"ui": "App\\Ui", "modules/Billing/ui": "Billing\\Ui"}}`.
- **Other teams' components and functions are imported** with `use function`, the same as PHP functions:
  `use function App\Ui\Design\{Card, Button};`.
- **New files** come from `lyn make Cart/LineItem` (or `php artisan make:lyn Cart/LineItem`), which picks the
  folder and namespace for you.
- **Pages stay thin.** A page reads its URL props, loads data, and renders the components that teams own. A
  team can keep its URLs next to its code instead: `#[Route('/checkout/{step}')]` on a component in `ui/Cart`
  makes it a page. `lyn check` catches two pages that want the same URL, and `lyn list` prints every URL
  with its component and layouts.
- **Ownership** is ordinary GitHub `CODEOWNERS`:

  ```
  /ui/Design/          @acme/design-system
  /ui/Cart/            @acme/checkout
  /ui/Pages/Layout.lyn  @acme/web-platform
  **/actions.lyn    @acme/security-reviewers
  ```

## Component props are the contract

A component's parameters are its public API, and the compiler checks every use of it in every file:

| Change to `Card` | Effect on other teams |
| --- | --- |
| Add a prop with a default | Nothing breaks |
| Change markup, styles, internal state | Nothing breaks, and only `Card`'s file is recompiled |
| Add a required prop (no default) | Every `<Card>` without it is an error |
| Rename or remove a prop | Every `<Card>` passing it is an error, with "Did you mean ..." |
| Move the component to another folder | Every `<Card>` is an error that gives the new `use function` line |
| Rename the component | Every `<Card>` is an error, suggesting near spellings |

So the design-system team runs `lyn check` before merging and sees every call site their change breaks,
with `file:line:column`. To rename a prop without a flag day, add the new name with a default, keep the old one
optional for a release, then remove it.

## Server functions need review

A function becomes reachable from the browser when an event handler calls it, from any file. That's what makes
Lyn short to write, and it's why reviews must watch for it: a one-line change to a handler can expose a
function to anyone who can load the page.

- **Keep them in `actions.lyn` files** (a convention, not a rule) so `CODEOWNERS` can route them to reviewers.
- **`lyn list`** prints every server function with the handlers that call it:

  ```
  Server functions (1) - reachable from the browser by anyone who can load your pages
    App\Ui\Cart\place_order()  ui/Cart/actions.lyn:11
        called from ui/Cart/Cart.lyn:29
  ```

- **Make new endpoints visible in pull requests** by committing the list and failing CI when it changes without
  being updated:

  ```bash
  lyn list --json | jq -r '.serverFunctions | keys[]' > server-functions.txt
  git diff --exit-code server-functions.txt
  ```

- **Functions no handler calls are never reachable**: calling them over HTTP returns 404, even when they're in a
  file that has server functions.

Review checklist for a server function:

1. Does it check who is calling (`auth()`, a Gate, or the `guard` in `ServerRegistry::configure`)?
2. Does it check that the caller may touch *this* record (`Gate::authorize('update', $order)`), not only that
   someone is signed in?
3. Are its parameters scalars or arrays with declared types? (`lyn check` rejects objects.) Are array
   contents validated?
4. Does it return only what the browser should see? The return value is sent as JSON.
5. Are user-facing errors `RpcError` (or a Laravel `ValidationException`), so internal messages stay hidden?

## Continuous integration

`lyn check` compiles every file and reports every problem, not only the first, with exit code 1 if there are
any. `--format=github` turns them into annotations on the pull request's changed lines:

```yaml
# .github/workflows/lyn.yml
name: lyn
on: pull_request
jobs:
  check:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with: { php-version: '8.3' }
      - run: composer install --no-interaction --no-progress
      - run: vendor/bin/lyn check --format=github        # or: php artisan lyn:check --format=github
      - run: |
          vendor/bin/lyn list --json | jq -r '.serverFunctions | keys[]' > server-functions.txt
          git diff --exit-code server-functions.txt
```

`--format=json` prints `[{"file", "line", "column", "message"}]` on stdout for other tools (the summary goes to
stderr).

One broken file doesn't hide problems in the others: it's reported, the rest of the project is still checked,
and components that use it report that the file they need is broken.

## Editors

The VS Code extension (in [lynjsx/lyn-editors](https://github.com/lynjsx/lyn-editors)) checks the file you're typing in against the whole project, before you
save: an unknown prop on another team's component is underlined as you type it. Go to definition jumps across
files and namespaces, and hovering a component shows its props and the file it's declared in. It keeps its own
cache, so it never fights with a running dev server.

## Speed

Measured on a laptop (Apple Silicon) with a generated project of 401 files: 40 team folders of 10 interactive
components each, every one using the design system's components, a design-system function compiled to
JavaScript, and its own server function.

| | |
| --- | --- |
| Compile everything from scratch (`lyn check`, cold) | 155 ms |
| Development request, nothing changed | 22 ms |
| Development request after editing one component | 22 ms, 1 file recompiled |
| After changing a design-system component's markup | 20 ms, 1 file recompiled |
| After changing a design-system function that is compiled into every file's JavaScript | 176 ms, 401 files recompiled |
| Production request overhead (frozen cache, opcache on) | 0.15 ms |
| Rendering a component that uses 10 others | 1.6 ms, 11 of the 401 compiled files loaded |

A file is recompiled when it changes, or when something it uses changes in a way that matters to it: a
component's props, a function's parameters, or the body of a function it compiles to JavaScript. Pages load
only the compiled files of the components they render.

In production, run `lyn cache` (`php artisan lyn:cache`) on the machine or image that serves the app: the
cache records absolute paths, so build it where the code will run rather than copying it from elsewhere.

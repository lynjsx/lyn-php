# PHP in the browser

Handlers and markup that depend on state are compiled to JavaScript, with a small runtime that keeps PHP's
behaviour: `"5" + 1` is `6`, `"a" . 1` is `"a1"`, `0 == "a"` is `false`, `"0"` is falsy, `7.5 % 2` is `1`,
`$s = 'a9'; $s++` makes `'b0'`, arrays are values, and `foreach`, `match`, `switch`, `??`, `?:`, `isset`,
`empty`, closures, string interpolation, spreading (`[...$a, $x]`, also of an array that isn't a list) and
destructuring work as in PHP:

```php
[$a, $b] = [$b, $a];                              // swap
['name' => $name, 'tags' => [$first]] = $row;     // by key, nested
foreach ($pairs as [$label, $count]) { ... }      // in foreach
list(, $second) = $parts;                         // skip an element
```
 Arrays keep their keys in the order they were added, integer or not (`['b' => 1, 10 => 2, 2 => 3]` loops
as b, 10, 2, as in PHP, though a JavaScript object would list 2 and 10 first), cast keys as PHP does (`'1'` is
the key `1`, `'01'` stays a string), and give `$a[] = ...` the key PHP would, after an `unset()` too.
`tests/ParityTest.php` runs about 250 expressions and statement blocks through both PHP and Node, listing
each array key's type and place, and requires identical results.

These PHP functions are available in the browser:

> abs, array_chunk, array_column, array_combine, array_count_values, array_diff, array_fill, array_filter, array_flip,
> array_intersect, array_is_list, array_key_exists, array_key_first, array_key_last, array_keys, array_map,
> array_merge, array_pop, array_product, array_push, array_reduce, array_reverse, array_search, array_shift,
> array_slice, array_sum, array_unique, array_unshift, array_values, boolval, ceil, count, explode, floatval,
> floor, fmod, htmlspecialchars, http_build_query, implode, in_array, intdiv, intval, is_array, is_bool,
> is_float, is_int, is_integer, is_null, is_numeric, is_scalar, is_string, join, json_decode, json_encode,
> key_exists, lcfirst, ltrim, max, mb_str_split, mb_strlen, mb_strpos, mb_strtolower, mb_strtoupper, mb_substr, min, mt_rand,
> nl2br, number_format, pi, pow, rand, random_int, range, rawurlencode, round, rsort, rtrim, sizeof, sort,
> sprintf, sqrt, str_contains, str_ends_with, str_pad, str_repeat, str_replace, str_split, str_starts_with,
> strcasecmp, strcmp, stripos, strlen, strpos, strrev, strtolower, strtoupper, strval, substr, substr_count,
> time, trim, ucfirst, ucwords, urlencode, usort

A page only downloads the ones its components call, and the ones those call in turn: the compiler knows them,
so they're sent with the page's component code rather than in `lyn.js`. A page that formats a price with
`number_format()` gets that function (about 0.4 KB) and nothing else from this list. The rest of the runtime
works the same way (see [What a page downloads](#what-a-page-downloads)).

Your own functions (from any file of the project), called from markup that updates in the browser, run in the
browser too when their bodies only use these. One that uses anything else (a database call, `date()`, a class)
runs on the server, and the markup asks the server for its value (see
[Functions the browser can't run](components.md#functions-the-browser-cant-run)). `lyn list` lists such
functions with the reason: `on the server, as the browser can't run it: PHP's serialize() is not available in
the browser.` A function an event handler calls always runs on the server, whatever its body: the handler waits
for its result (see [Limits](limits.md)). Only a PHP function from outside this list, called straight from
markup, is a compile error: call it from a function of your own.

Where the browser can't match PHP (integers past 2^53, whole-number floats, `substr` counting UTF-16 units),
[Limits](limits.md) lists the differences.

Handlers can also use browser APIs directly: `e.target.value`, `e.preventDefault()`, `alert()`, `setTimeout()`,
`fetch()`, `localStorage` and similar. The rule for dots and arrows:

- **Browser names use JavaScript's dots**: the event (`e.target.value`), and globals such as `document`,
  `window` and `localStorage` (`document.getElementById('x').classList.add('open')`). You can assign to them:
  `document.body.className = 'dark'`.
- **Your variables use PHP's `->`**: in PHP, `$el.value` joins two strings, so write `$el->value`. A handler
  variable that holds a browser value has its properties and methods that way:

```php
<button onClick={() => {
    $ta = document.getElementById('body');
    $ta->focus();
    $ta->setSelectionRange(0, 0);
    $start = $ta->selectionStart;
}}>Edit</button>
```

## What a page downloads

A page without islands downloads no JavaScript, unless it navigates in place (`"navigation": "spa"`). A page
with islands loads the core runtime, `lyn.js`, plus whatever its components use. Sizes are minified and
gzipped:

| What | Size | When the page gets it |
| --- | --- | --- |
| Core: islands, state, text and attribute updates, PHP's operators | 5.3 KB | Islands on the page; the same file everywhere, cached once |
| Blocks: markup built in the browser (`{$open ? <p>...</p> : null}`, keyed lists, row templates) | 8.0 KB | A component has such markup |
| Components in that markup (`<Item />` in a list over state) | 1.4 KB | Such markup uses a component |
| Context: `context('cart', ...)` shared across islands | 0.5 KB | A component uses `context()` |
| Server calls: handlers and markup calling server functions | 1.3 KB | A handler or markup calls one |
| PHP functions (`number_format()`, `array_map()`, ...) | about 0.2 to 0.8 KB each | A component calls them in the browser |
| Navigation in place | 3.0 KB | `"navigation": "spa"` |
| Hot reloading | 2.4 KB | Development only |

So a counter is about 5.4 KB of JavaScript in all. A server-rendered shop page with a cart shared across
islands and SPA navigation is about 9.3 KB: the example site's pages load 5.3 KB of core, 3.0 KB of
navigation and about 1 KB of components with what they use. Navigation and hot reloading are files of their
own (`lyn.js?part=nav`, `lyn.js?part=hmr`), cached like the core. The rest comes inline, in front of the
page's component code, which the compiler also stores minified. A page that arrives by navigation brings what its components need, and code the browser
already has is kept rather than run again.

## Debugging in the browser

Under `lyn serve`, pages get their components' code for debugging: readable rather than minified, each
component in a script of its own, with a source map back to its `.lyn` file on disk. Set a breakpoint on a line
of a handler, or of markup that updates in the browser, and the page stops there:

- **In VS Code**, with the options that `lyn new` writes or the extension: see
  [Debug in VS Code](#debug-in-vs-code).
- **In the browser's DevTools**, the Sources panel lists the `.lyn` files under `file://`, by their path on
  disk. The compiled code is under `lyn://`, named after its file and component (`lyn:///ui/Composer.lyn.Composer.js`),
  where state is `s.name` and props are `p.name`.

Breakpoints stop only in the code that runs in the browser. The server runs a compiled copy of each file from
the cache, so a breakpoint in a server function or in the first render doesn't stop there, in VS Code or under
Xdebug.

`debugger;` in a handler stops there too while DevTools is open. It is left out of the code pages get
otherwise, so one forgotten in a handler does nothing in production.

```php
<button onClick={() => {
    $open = !$open;
    debugger;
}}>Menu</button>
```

`__lyn.islands()` lists the islands on the page: their id, component, element, current state and props.
In the console, `console.table(__lyn.islands())` shows them as a table, and
`__lyn.islands()[0].element.__peState` is an island's live state, which you can change to see the page update.

The [DevTools extension](../devtools/README.md) shows the same in a panel of its own, on any page that uses
Lyn: the islands and the components inside them, their state (which can be edited) and props, the server
functions the page calls and the errors it reports.

In Laravel this is on with `APP_DEBUG=true` (`LYN_DEBUG=false` turns it off; see
[configuration](laravel.md#configuration-reference)); without a framework, call `\Lyn\Runtime\ComponentRegistry::debug()`
before rendering. The source maps hold the source of the components and functions the browser code came from; the
rest of each file (server functions, other components) is blanked. Never turn this on in production.

### Debug in VS Code

`lyn new` writes `.vscode/` (the `--api` preset doesn't: it sends no code to the browser). Click left of a line
number in a `.lyn` file, open **Run and Debug** and start:

- **Lyn: browser only**: runs `lyn serve --reuse` in a terminal, on port 8080, and opens the page in a Chrome that
  VS Code debugs. A dev server of this project that already runs there is used as it is. Breakpoints stop in
  handlers and in markup that updates in the browser.

There is no option for the server: PHP runs a compiled copy of each file, so a breakpoint in a server function or in
the first render doesn't stop there.

With DevTools open in that Chrome, both VS Code and DevTools stop at a breakpoint; continue in either one.

With the extension ([editor support](editors.md)), `Lyn: Debug in Chrome` (the bug icon in the editor's title bar)
does the same without these files.

For a project that has no `.vscode` yet, add these three files. For another port, change it in `url` and add
`--port=...` to the command.

`.vscode/launch.json`:

```json
{
  "version": "0.2.0",
  "configurations": [
    {
      "name": "Lyn: browser only",
      "type": "chrome",
      "request": "launch",
      "url": "http://127.0.0.1:8080",
      "webRoot": "${workspaceFolder}",
      "preLaunchTask": "lyn serve",
      "skipFiles": [
        "**/_lyn/**",
        "**/lyn.js*"
      ]
    }
  ]
}
```

`.vscode/tasks.json`:

```json
{
  "version": "2.0.0",
  "tasks": [
    {
      "label": "lyn serve",
      "type": "shell",
      "command": "php vendor/bin/lyn serve --reuse",
      "options": {
        "cwd": "${workspaceFolder}"
      },
      "isBackground": true,
      "problemMatcher": {
        "owner": "lyn",
        "pattern": {
          "regexp": "^(__lyn_none__)(\\d+)(.*)$",
          "file": 1,
          "line": 2,
          "message": 3
        },
        "background": {
          "activeOnStart": true,
          "beginsPattern": "^__lyn_none__$",
          "endsPattern": "Lyn dev server (already )?running at"
        }
      }
    }
  ]
}
```

`.vscode/settings.json` (VS Code sets breakpoints only in files of languages it has a debugger for, unless told
otherwise):

```json
{
  "debug.allowBreakpointsEverywhere": true
}
```

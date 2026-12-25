# Components, state and server functions

## The rules

- **A capitalized function is a component.** `function Counter(...)` returns JSX; `<Counter initial={3} />` renders it.
- **A lowercase function is plain PHP.** `function pluralize(...)` stays a normal function.
- **`state()` makes a value reactive.** `$count = state(0)` renders `0` on the server; event handlers change it in
  the browser and everything that reads it updates.
- **The component body runs on the server.** You can call any PHP function, database query, or ORM model directly at the top of a component to render HTML or seed `state()` / `live()`. Functions called only during server rendering stay private and are never exposed over HTTP.
- **Event handlers run in the browser — and automatically call PHP on the server when needed.** State updates (`$count++`) run locally in the browser; calling a `.lyn` PHP function (like `saveNote($text)`) from `onClick` / `onSubmit` automatically sends its arguments to PHP over typed RPC and waits for the result — no `async`, no `await`, and no API route needed.
- **Event attributes are written `onClick`, not `onclick`.** On an element, `on` with a lowercase name and a
  `{...}` value (`onclick={$x}`, `ONCLICK={...}`) is a compile error: it isn't a handler, and it would render the
  value as inline JavaScript in the page, where escaping doesn't help. A quoted value (`onclick="history.back()"`)
  is your own code and stays allowed, as do a component's props (`<Status online={true} />`).
- **`call()` wraps external client calls & file uploads with reactive state.** `[$data, $status, $error, $loading, $run, $progress, $errorData, $code] = call('https://api.example.com/items', initial: [])` handles external HTTP requests, multipart `File`/`Blob` uploads with live 0–100% `$progress`, browser Promise APIs, or server functions with automatic loading/error/status tracking, the last response's HTTP status code, race protection, and abort-on-unmount — zero `async`/`await`.
- **A function markup calls runs in the browser when it can, on the server when it can't.** `{pluralize($n,
  'item')}` is compiled to JavaScript; `{priceOf($qty)}`, which reads the database, runs on the server, and the
  browser asks for its value when `$qty` changes.
- **Components with no state and no event handlers ship no JavaScript.**
- **`context()` is state every island shares.** `$cart = context('cart', [])` in two components gives both the
  same value: when one changes it, the other updates. See [Context](context.md).
- **A component in the `Pages` folder is a page.** `Pages/Blog/Post.lyn` with `Post(string $slug)` answers
  `/blog/post/{slug}`. The server renders the first visit; after that, links swap pages in place. See
  [Pages and navigation](pages.md).

## Example

```php
<?php

function saveNote(string $text): string
{
    file_put_contents(__DIR__ . '/note.txt', $text);
    return 'Saved at ' . date('H:i:s');
}

function pluralize(int $n, string $word): string
{
    return $n === 1 ? "1 {$word}" : "{$n} {$word}s";
}

function Notes(int $initial = 0): mixed
{
    $count = state($initial);
    $text = state('');
    $status = state('');

    return (
        <div class="notes">
            <p>{pluralize($count, 'click')}</p>
            <button onClick={() => $count++}>+</button>
            <button onClick={() => $count = $initial}>Reset</button>

            <input value={$text} onInput={(e) => $text = e.target.value} />
            <button onClick={() => $status = saveNote($text)} disabled={trim($text) === ''}>Save</button>
            <p>{$status}</p>
        </div>
    );
}
```

What happens to each piece:

| Code | Where it runs |
| --- | --- |
| The body of `Notes` | Once, on the server, to produce the HTML |
| `{pluralize($count, 'click')}` | On the server for the first render, then compiled to JavaScript and re-run in the browser when `$count` changes |
| `onClick={() => $count++}` | In the browser |
| `saveNote($text)` inside a handler | On the server; the handler waits for the result |
| A function markup calls that uses the database, files or `date()` | On the server, for the first render and each time its arguments change |
| `$initial` inside a handler | Its server value is sent with the page, because the handler reads it |

Functions used only in server-rendered markup are never sent to the browser and can't be called over HTTP.

## What reaches the browser

Whatever browser code needs is in the page, and anyone who loads the page can read it (view the source, or
`<script type="application/json" data-pe-state>`):

- the value of each `state()`, `context()` and `live()` variable;
- the values that handlers and markup that updates in the browser read from the component body or its
  parameters, such as `$initial` in the example above;
- the results of the server functions such markup calls.

A value is in the page as soon as browser code reads it, even in a branch that rarely runs:
`onClick={() => $debug ? log($apiKey) : null}` puts `$apiKey` in every page. Keep secrets (API keys, tokens,
`env()` values) out of browser code: read them in a server function the handler calls, which runs on the server.
The exception is an `if` the server decides: see [Branches for some visitors only](#branches-for-some-visitors-only).

**Only what browser code reads is sent.** When it reads a value through keys written in the code, the page gets
just those keys:

```php
function Users(): mixed
{
    $rows = Db::select('SELECT * FROM users'); // id, name, email, password_hash...
    $selected = state(0);
    return <ul>{array_map(fn($r) => <li key={$r['id']} onClick={() => $selected = $r['id']}>{$r['name']}</li>, $rows)}</ul>;
}
```

The page gets the `id` and `name` of each row, not `email` or `password_hash`. This works for `$user['name']` and
`$user->name`, for the item of `array_map(fn($r) => ..., $rows)`, of a keyed list and of `foreach ($rows as $r)`,
for `$rows[$i]['name']` (the `name` of every row), and for `count($rows)` (only its keys). An object is sent as its
JSON (`jsonSerialize()`), so `$user->name` on a model sends its `name`.

**A value used any other way is sent whole**, as the browser needs all of it: passed to a function
(`implode(',', $user)`, `json_encode($r)`, a server function's argument), passed to a child component
(`<Card user={$user} />`), assigned to another variable (`$x = $r`), changed in place in a handler
(`$r['seen'] = true`), or named in `use ($r)`. When a large value is used like this, give browser code a smaller
one: select only the columns it needs, or map the rows first:
`$items = array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name']], $rows)`.

While debugging (`lyn serve`), each component's script also comes with a source map to its `.lyn` file. It carries
the source of the components and functions the code came from; the rest of the file (server functions, other
components) is blanked. Debug mode is for development only: in Laravel it follows `APP_DEBUG` unless `LYN_DEBUG`
is set.

## Functions the browser can't run

Markup that updates in the browser can call any function of your `.lyn` files. One whose body only uses the
[PHP Lyn supports in the browser](php-in-the-browser.md), and that has no guard such as `#[Auth]`, is compiled to
JavaScript (which every visitor can read) and updates at once. Any other
(it reads the database or files, calls `date()`, uses a class, or calls such a function) runs on the server:

```php
function stockOf(int $productId): int
{
    return DB::table('stock')->where('product_id', $productId)->value('quantity');
}

function Product(array $product): mixed
{
    $qty = state(1);
    return <div>
        <input type="number" value={$qty} onInput={(e) => $qty = (int) e.target.value} />
        <p>{stockOf($product['id']) >= $qty ? 'In stock' : 'Only ' . stockOf($product['id']) . ' left'}</p>
    </div>;
}
```

- The page carries the values the first render used, so loading it asks for nothing.
- When the arguments change, the browser asks the server for the new value, and the markup updates when it
  arrives. Until then, a call shows its last value (in a list row, nothing). The calls of one update go out
  together, in batches of up to 100 calls per request.
- A value is asked for once per arguments: `stockOf(7)` isn't asked for again while the page is open, even if
  the stock changes. To refresh it, keep it in state and set it from a handler.
- A call that fails shows nothing and reports the error like a handler's (the `lyn:error` event).
- Like the functions handlers call, these can be called over HTTP by anyone who can load the page, with any
  arguments: check permissions in them (see [Standalone](standalone.md) or [Laravel](laravel.md#server-functions)).

A mistake in the function (an undefined variable or function) is still a compile error. A function given by name
as a callback (`array_map('stockOf', $ids)`) has to run in the browser; write `fn($id) => stockOf($id)` to call
it on the server.

## Conditions: `if`

An `if` that reads state works the way it reads. Values assigned in its branches update in the browser, and so
does the markup the component returns from them:

```php
function Inbox(string $user): mixed
{
    $messages = state(loadMessages($user));
    $open = state(null);

    $label = 'No messages';
    if (count($messages) > 9) {
        $label = 'Lots of messages';
    } elseif ($messages !== []) {
        $label = count($messages) . ' messages';
    }

    if ($open !== null) {
        return <article><button onClick={() => $open = null}>Back</button><p>{$messages[$open]['body']}</p></article>;
    }
    return <section>
        <h2>{$label}</h2>
        <ul>{array_map(fn($i, $m) => <li key={$m['id']} onClick={() => $open = $i}>{$m['subject']}</li>, array_keys($messages), $messages)}</ul>
    </section>;
}
```

The browser turns the branches into `?:`: `$label` is recomputed from them, and when `$open` changes, it renders
the markup of the return that now applies. Markup assigned in a branch (`$panel = <div>...</div>;`) works too, and
so do `elseif`, branches without braces and `if (...): ... endif;`.

`Page::title()`, `Page::head()` and `Page::redirect()` follow the same paths: after
`if ($open !== null) return ...;`, a title applies only while that return doesn't.

### Branches for some visitors only

The server decides a condition that reads no state. The browser gets the answer, and the page carries nothing that
only the other branch reads:

```php
function Salaries(bool $isAdmin): mixed
{
    $open = state(false);
    if (!$isAdmin) {
        return <p onClick={() => $open = !$open}>{$open ? 'Ask your manager for access.' : 'Not for you'}</p>;
    }
    $rows = Db::select('SELECT name, salary FROM staff');
    if ($open) {
        return <ul>{array_map(fn($r) => <li key={$r['name']}>{$r['name']}: {$r['salary']}</li>, $rows)}</ul>;
    }
    return <button onClick={() => $open = true}>Show salaries</button>;
}
```

A visitor who isn't an admin gets no `$rows`. The same goes for values assigned in branches
(`if ($isAdmin) { $label = $secret; }`) and for the part of a condition that reads no state
(`if ($open && $isAdmin)`), also when a local holds it. The local can be set in one step
(`$show = $open && $isAdmin;`) or in several (`$show = $open; if (!$isAdmin) $show = false;`). A `?:` that a local is
assigned, or that the component returns, works like the `if` it stands for. A condition that reads no state can use
anything PHP can, as it never runs in the browser.

A condition on state that is written twice counts as one: after `if ($open && !$isAdmin) return ...;`, what
`if ($open)` guards isn't in the page of a visitor who isn't an admin. Conditions that only mean the same
(`$n > 0` and `$n >= 1`) don't.

The same goes for conditions in markup and in handlers. The server works out the part it knows, wherever it stands:

```php
function Account(array $user, array $orders, string $code, string $file): mixed
{
    $open = state(false);
    $said = state('');
    $mayBuy = $user['role'] === 'buyer' && $open;
    return (
        <section onClick={() => $open = !$open}>
            {$open && $user['role'] === 'buyer' ? <b title={$code}>{$code}</b> : <i>no code</i>}
            {$mayBuy ? $code : ''}
            {match ($user['role']) { 'buyer' => $open ? $code : 'click', default => 'ask us' }}
            {array_map(fn($o) => <li key={$o['id']}>{$o['paid'] && $open ? $file : 'later'}</li>, $orders)}
            <button onClick={() => { if ($user['role'] !== 'buyer') { return; } $said = $code; }}>{$said}</button>
        </section>
    );
}
```

Only a buyer's page has `$code`, before and after the click. In the list, `$o['paid']` is asked of each order: the page
has `$file` when one of them is paid. It works through `!`, `&&`, `||`, `?:`, `??`, `match`, `switch` and
`permission="..."`, through names that hold a condition, and in lists made with `array_map()` and `array_filter()`.

What it doesn't cover:

- The code of every branch, with the text written in it, is in the page's JavaScript. Data belongs in variables.
- What a function is given is sent, and so is what a component is given in markup the browser re-renders:
  `{label($isAdmin && $open, $secret)}` and `<Card show={$isAdmin && $open} text={$secret} />` need `$secret`, whatever
  `label()` or `Card` does with it. Put the condition around them. A condition that a function works out from state (`canSee($open, $isAdmin)`) is one condition,
  and the browser's.
- A comparison of state with a value of the server's (`$typed === $secret`) is made in the browser, which needs the value.
- In a list, a field that one row shows (`{$row['open'] && $n > 0 ? $row['note'] : ''}`) is sent for all rows once one
  row is open. Leave it out of the others where you make the list.
- Of a list that a function of yours makes from state, or that a `foreach` in a handler goes through, the server
  doesn't know the rows: a condition on a row doesn't keep anything out there. One on `$isAdmin` does.
- The time and random numbers (`time() > $end`) are the browser's to ask.

The server decides once, when it renders the page. A condition behind an `if` on state is decided then too, even
when the page doesn't show that branch yet. In markup, one that fails with an error there counts as no.

### What can't be followed

A few things keep a value from being recomputed. The compiler reports each of them:

- Changing it in a loop, or with `.=` or `++`, instead of assigning it with `=`.
- Reading it between two of its assignments.
- A local computed after a return that depends on state, when a later return reads it. The browser has no value
  for it when it switches to that markup, so compute it before that `if`. (After a return the server decides, like
  `if (!$isAdmin)` above, it is fine.)
- A `return` inside a loop, a `switch` or a `try`, when the returned markup depends on state. Use if/else, `?:`
  or `match` to choose what to return.

Markup returned this way re-renders in the browser, and it can contain components (see
[Components in markup the browser re-renders](#components-in-markup-the-browser-re-renders)).

## Lists: `key={...}`

A list the browser re-renders (`array_map` or `foreach` over state) is patched in place: rows are matched by
position. Give each row a `key` that identifies it, and rows are matched by key instead: when rows are added,
removed or reordered, each keeps its elements (and their focus, caret and anything typed into them) and only
the rows out of place are moved.

```php
<ul>{array_map(fn($todo) => <li key={$todo['id']}>{$todo['title']}</li>, $todos)}</ul>
```

Keys must be unique in the list; if two rows share one, the list falls back to matching by position.

Rows whose markup has a fixed shape (plain elements with `{...}` values) are built once as a template and
cloned, and a re-render compares only their values. A keyed row whose item holds what it held keeps its nodes
without being compared, unless it reads other values that changed (`$selected` in
`class={$row['id'] === $selected ? 'on' : ''}`): changing, removing or adding one row of a long list touches
only that row, also when the handler assigns the list anew (`$rows = array_filter(...)`) or the rows come
back from the server. Rows
that call functions from your `.lyn` files, `rand()` or `time()`, or hold markup, are compared every time.
Rows with form fields (`<input>`, `<select>`, `<textarea>`) are built element by element. What a visitor typed or
chose in an `<input>` or `<textarea>` before the page's JavaScript ran stays when it starts; the next re-render of
that markup shows the state again, so give the field a handler that stores what it holds. A `<select>` shows the
state from the start.

## Components in markup the browser re-renders

Rows of a list over state, and markup a `?:` or an `if` chooses, can use components like any other markup.
The browser renders them, with their bodies compiled to JavaScript:

```php
use Lyn\Runtime\Handler;

function TodoItem(array $todo, ?Handler $onRemove = null): mixed
{
    $done = state(false);
    return <li class={$done ? 'done' : ''}>
        <input type="checkbox" checked={$done} onChange={() => $done = !$done} />
        {$todo['title']}
        <button onClick={$onRemove}>Remove</button>
    </li>;
}

function Todos(): mixed
{
    $todos = state([['id' => 1, 'title' => 'Milk'], ['id' => 2, 'title' => 'Bread']]);
    return <ul>{array_map(fn($t) => <TodoItem key={$t['id']} todo={$t}
        onRemove={() => $todos = array_values(array_filter($todos, fn($x) => $x['id'] !== $t['id']))} />, $todos)}</ul>;
}
```

- **Each one keeps its own state.** Give the component a `key`, as you would a row: when rows are removed or
  reordered, each `TodoItem` keeps its `$done` and its elements. Without a key they are matched by position.
- **New props re-render it**, with its state kept. A component with no state is rendered as part of the markup
  around it. So is a component tag anywhere in an island's markup whose props read state
  (`<Pill text={"{$left} open"} />`): it re-renders when they change.
- **A handler given as a prop runs where it was written.** `onRemove` above changes `Todos`' state, and the child
  attaches it to any of its elements.
- **The server sends plain HTML** for the first render, with each component's state, and the browser takes it
  over without rendering it again. (Rows of a keyed list the browser builds from a row template are made again
  on load, with the text the server wrote kept, so the page doesn't change.)
- **Its body has to be computable in the browser.** Each value it assigns at the top is recomputed from its props
  and state, like a [value computed from state](#conditions-if). A function it calls that the browser can't run
  runs on the server, as in [Functions the browser can't run](#functions-the-browser-cant-run). Anything else
  (`$_SESSION`, a class, a value built in a loop) is a compile error at the tag:

  ```
  ui/Rows.lyn:4:32: <Row> is inside markup that re-renders in the browser, so the browser renders it, but:
  $_SESSION is not available in the browser; read it on the server and pass the value down
  ```

  Read such values in the component that owns the list, and pass them as props.

## Attribute values

An attribute's value is escaped, and the server and the browser render it the same way:

| Value | Renders as |
| --- | --- |
| `null`, `false` | no attribute |
| `true` | the attribute alone (`<input required>`) |
| any truthy value of `disabled`, `checked`, `selected`, `readonly`, `required`, `multiple`, `hidden`, `open`, `autofocus`, `novalidate` | the attribute alone |
| `true` or `false` on `aria-*`, `draggable`, `spellcheck`, `contenteditable` | `"true"` or `"false"`: `aria-expanded={$open}`, `spellcheck={false}` |
| an array on `style` | declarations: `style={['color' => $c, 'margin' => null]}` is `style="color:red"`. A `;`, `{` or `}` in a value is escaped, so a value can't add a declaration |
| an array on `class` or any other attribute | a space-separated list of its values, and of its keys whose value is truthy: `class={['row', 'on' => $selected]}`, `rel={['noopener', 'nofollow' => $ugc]}` |

**URLs.** `href`, `src`, `action`, `formaction`, `xlink:href`, `poster` and `cite` keep a URL only when it is
relative (`/path`, `?q=1`, `#top`, `//host/path`) or uses `http:`, `https:`, `mailto:`, `tel:`, `sms:` or
`blob:`. `src`, `poster` and `srcset`, which load an image, also keep `data:image/` URLs; a link (`href`) or a
form's `action` doesn't. Anything else, `javascript:alert(1)` first of all, renders as `about:blank`, as React does: a
profile's website field can't run script on the page. That includes a literal `href="javascript:void(0)"`; use a
`<button>` for an action.

## Text: `{$value}`

`{$value}` writes text, escaped, the same on the server and in the browser:

| Value | Writes |
| --- | --- |
| a string, an int | itself: `{'<b>'}` shows `<b>` |
| a float | as PHP writes it: `{0.1 + 0.2}` is `0.3`, `{-0.0}` is `-0`, `{1.5e25}` is `1.5E+25` |
| `null`, `true`, `false` | nothing (PHP's `echo true` writes `1`: write `{$on ? 'yes' : 'no'}`) |
| an array | its items one after another, as a list of children: `{[1, 2]}` is `12`, `{array_map(fn($t) => <li>{$t}</li>, $tags)}` a list |

## Trusted HTML: `html={...}`

`{$text}` is always escaped. To show HTML you made or cleaned on the server (rendered Markdown, a sanitized
rich-text field), give it to an element's `html` attribute:

```php
<article class="post" html={renderMarkdown($post['body'])}></article>
```

The string becomes the element's content as it is, so it must never contain unchecked user input. The element
can't also have children. `html=` works in markup the browser re-renders too: a live preview from state, or a
list of messages each with its own HTML:

```php
$preview = state('');
<textarea onInput={(e) => $preview = previewMarkdown(e.target.value)}></textarea>
<div class="preview" html={$preview}></div>

<ul>{array_map(fn($m) => <li html={$m['html']} />, $messages)}</ul>
```

It replaces the element's content only when the string changes. `grep 'html={'` finds every place a page
outputs raw HTML.

The element is marked `data-pe-html`, and what is inside it is never Lyn's: sanitizers keep `data-*` attributes,
so `data-pe-id`, `data-pe-e` and the like in that HTML are ignored rather than hydrated as islands or given
handlers.

## When an element appears: `onMount`

`onMount` runs in the browser once, when its element appears: after the page loads, or when markup the browser
re-renders adds it. It receives the element. Use it to focus a field, restore a draft or start polling:

```php
<input onMount={(el) => el.focus()} />

<textarea onMount={(el) => { el.value = localStorage.getItem('draft') ?? ''; }}></textarea>
```

A function it returns runs when the element goes away: removed by a re-render, or replaced when the next page
is swapped in (`"navigation": "spa"`). Return one to stop what you started, so intervals and listeners don't
outlive the page:

```php
$replies = state([]);
<section onMount={() => {
    $timer = setInterval(fn() => $replies = newReplies($threadId), 5000);
    return fn() => clearInterval($timer);
}}>...</section>
```

Like other handlers it can change state and call server functions. Attributes it sets on its element are kept when
the markup around it re-renders.

---

## Local Handler Functions Inside Components

Instead of writing long inline callbacks inside JSX attributes, declare reusable event handlers inside your component as arrow functions, closures, or named PHP functions — and pass them directly (`onClick={inc}` or `onClick={$reset}`):

```php
<?php

namespace App\Ui\Components;

function Counter(int $step = 1): mixed
{
    $current = state(0);
    $double = $current * 2;
    $increase = () => $current += $step;

    // Named local function (can even call other local handlers!)
    function inc(): void
    {
        $increase();
    }

    $reset = fn () => $current = 0;

    return (
        <section>
            <p>Current: <strong>{$current}</strong> · Double: {$double}</p>
            <button onClick={inc}>+{$step}</button>
            <button onClick={$reset}>Reset</button>
        </section>
    );
}
```

Local handlers that call server functions (or call other local handlers that call server functions) automatically wait for the server response in the browser — write plain PHP without `async` or `await`.

---

## Derived & Computed State

Any variable assigned once from `state()` (using pure PHP expressions or browser-supported functions) is automatically recomputed in the browser whenever its inputs change:

```php
function CartSummary(float $taxRate = 0.08): mixed
{
    $items = state([
        ['name' => 'Coffee', 'price' => 14.50, 'qty' => 2],
        ['name' => 'Mug', 'price' => 18.00, 'qty' => 1],
    ]);

    $subtotal = array_sum(array_map(fn ($i) => $i['price'] * $i['qty'], $items));
    $tax = $subtotal * $taxRate;
    $total = $subtotal + $tax;

    return (
        <aside>
            <p>Subtotal: ${number_format($subtotal, 2)}</p>
            <p>Tax: ${number_format($tax, 2)}</p>
            <p><strong>Total: ${number_format($total, 2)}</strong></p>
        </aside>
    );
}
```

---

## Passing Reactive State to Child Components

Pass reactive state or derived values as regular props — whenever `$current` changes in the parent, `<CounterBadge />` re-renders automatically in the browser:

```php
function CounterBadge(string $label, int $count, int $double): mixed
{
    return (
        <span class="badge">
            {$label}: <strong>{$count}</strong> (2× = {$double})
        </span>
    );
}

function DashboardWidget(): mixed
{
    $current = state(0);
    $double = $current * 2;

    return (
        <div>
            <button onClick={() => $current++}>Increment</button>
            <CounterBadge label="Clicks" count={$current} double={$double} />
        </div>
    );
}
```

---

## Controlled Forms: Text, Select, Checkbox & Submit

Handle inputs with `value` + `onInput` (or `checked` + `onChange` for checkboxes/selects), and prevent full page reloads in `onSubmit` with `e.preventDefault()`:

```php
function save_profile(string $name, string $role, bool $newsletter): array
{
    $clean = validate(
        ['name' => $name, 'role' => $role],
        ['name' => 'required|min:2|max:80', 'role' => 'required|in:member,staff,admin'],
    );
    return ['saved' => true, 'name' => $clean['name'], 'newsletter' => $newsletter];
}

function ProfileForm(): mixed
{
    $name = state('');
    $role = state('member');
    $newsletter = state(true);
    $saving = state(false);
    $error = state('');
    $notice = state('');

    $submit = (e) => {
        e.preventDefault();
        $saving = true;
        $error = '';
        $notice = '';
        try {
            $res = save_profile($name, $role, $newsletter);
            $notice = 'Saved profile for ' . $res['name'];
        } catch (\Throwable $err) {
            $error = $err->getMessage();
        }
        $saving = false;
    };

    return (
        <form onSubmit={$submit}>
            <label>
                Name
                <input type="text" value={$name} onInput={(e) => $name = e.target.value} />
            </label>

            <label>
                Role
                <select value={$role} onChange={(e) => $role = e.target.value}>
                    <option value="member">Member</option>
                    <option value="staff">Staff</option>
                    <option value="admin">Admin</option>
                </select>
            </label>

            <label>
                <input type="checkbox" checked={$newsletter} onChange={(e) => $newsletter = e.target.checked} />
                Subscribe to updates
            </label>

            <button type="submit" disabled={$saving}>
                {$saving ? 'Saving...' : 'Save Changes'}
            </button>

            {$error !== '' ? <p class="error">{$error}</p> : null}
            {$notice !== '' ? <p class="ok">{$notice}</p> : null}
        </form>
    );
}
```

---

## Array & List State Patterns (Add, Toggle, Filter, Remove)

```php
function TaskBoard(): mixed
{
    $tasks = state([
        ['id' => 1, 'title' => 'Write tests', 'done' => true],
        ['id' => 2, 'title' => 'Deploy v0.6', 'done' => false],
    ]);
    $draft = state('');
    $filter = state('all'); // 'all' | 'open' | 'done'

    $visible = array_values(array_filter($tasks, fn ($t) =>
        $filter === 'all' || ($filter === 'done' ? $t['done'] : !$t['done'])
    ));

    $add = (e) => {
        e.preventDefault();
        $clean = trim($draft);
        if ($clean === '') return;
        // One more than the highest id: count($tasks) + 1 would repeat an id after a removal
        $tasks = [...$tasks, ['id' => max([0, ...array_column($tasks, 'id')]) + 1, 'title' => $clean, 'done' => false]];
        $draft = '';
    };

    return (
        <section>
            <form onSubmit={$add}>
                <input value={$draft} onInput={(e) => $draft = e.target.value} placeholder="New task..." />
                <button type="submit">Add</button>
            </form>

            <div>
                <button onClick={() => $filter = 'all'}>All</button>
                <button onClick={() => $filter = 'open'}>Open</button>
                <button onClick={() => $filter = 'done'}>Done</button>
            </div>

            <ul>
                {array_map(fn ($t) => (
                    <li key={$t['id']}>
                        <input
                            type="checkbox"
                            checked={$t['done']}
                            onChange={() => $tasks = array_map(
                                fn ($x) => $x['id'] === $t['id'] ? [...$x, 'done' => !$x['done']] : $x,
                                $tasks,
                            )}
                        />
                        <span>{$t['title']}</span>
                        <button onClick={() => $tasks = array_values(array_filter($tasks, fn ($x) => $x['id'] !== $t['id']))}>
                            ×
                        </button>
                    </li>
                ), $visible)}
            </ul>
        </section>
    );
}
```

---

## Tabs & Stacked Modals (with Z-Index Manager)

Use `z_index()`, `z_index_next()`, and `z_index_release()` to stack modals, drawers, popovers, and toasts cleanly across SSR and the browser without hardcoded `z-index: 9999` conflicts:

```php
function TabsAndModal(): mixed
{
    $tab = state('details');
    $open = state(false);
    $modalZ = state(z_index('modal'));

    $openModal = () => {
        $modalZ = z_index_next('modal');
        $open = true;
    };

    $closeModal = () => {
        z_index_release('modal', $modalZ);
        $open = false;
    };

    return (
        <div>
            <div>
                <button class={$tab === 'details' ? 'active' : ''} onClick={() => $tab = 'details'}>Details</button>
                <button class={$tab === 'activity' ? 'active' : ''} onClick={() => $tab = 'activity'}>Activity</button>
                <button onClick={$openModal}>Confirm Action</button>
            </div>

            {$tab === 'details'
                ? <p>Overview and specification details.</p>
                : <p>Recent audit trail entries.</p>}

            {$open ? (
                <div style={['position' => 'fixed', 'inset' => '0', 'background' => 'rgba(0,0,0,.5)', 'z-index' => $modalZ]}>
                    <div class="dialog">
                        <h3>Confirm?</h3>
                        <button onClick={$closeModal}>Close</button>
                    </div>
                </div>
            ) : null}
        </div>
    );
}
```

---

## External & Client Async Calls: `call()`

Lyn eliminates `async` and `await` from `.lyn` files completely:
- **Server functions** in `.lyn` files are awaited automatically when called inside event handlers.
- **External HTTP APIs, browser Promise APIs, or server functions needing automatic loading/error state** use `call()` destructured at the top level of a component:

```php
[$data, $status, $error, $loading, $run, $progress, $errorData, $code] = call($target, initial: null, method: 'GET', headers: [], body: null, credentials: null, lazy: null);
```

| Slot | Variable | Initial (SSR) | Runtime values |
| --- | --- | --- | --- |
| `0` | `$data` | `initial:` (`null`) | Parsed JSON, text, or resolved callback value |
| `1` | `$status` | `'idle'` | `'idle'`, `'loading'`, `'success'`, or `'error'` |
| `2` | `$error` | `null` | `null` or error message string |
| `3` | `$loading` | `false` | `true` while request is in flight, `false` otherwise |
| `4` | `$run` | no-op on SSR | Callable trigger for event handlers (`onClick={$run}` or `onClick={() => $run($payload)}`) |
| `5` | `$progress` | `0` | Upload progress integer `0`–`100` (populated automatically via `XMLHttpRequest` when uploading a `File`, `Blob`, or `FormData`) |
| `6` | `$errorData` | `null` | After a failed call, what the error carries beyond its message: a URL's JSON `"data"` (or `{"errors": ...}` when it sent `"errors"`), or a server function's `RpcError` data. A `422` from `validate()` gives `['errors' => ['title' => [...]]]`. `null` again when the next call starts |
| `7` | `$code` | `0` | HTTP status of the last response; `0` before the first response or after a network error. A URL's response gives its own status (`200`, `201`, `422`, ...); a server function gives `200` when it succeeds, or its RPC response's status when it fails (`401`/`403` from `RpcError`, `422` from `validate()`). A callback that resolves to something other than a `Response` (a server function's result, a browser Promise's value) counts as `200`. `0` again when the next call starts |

Skip slots you don't need with an empty place: `[$saved, $status, $error, , $save, , $errorData] = call('/api/notes', method: 'POST');`
then `{$errorData['errors']['title'][0] ?? ''}` next to the field.

`$code` tells responses apart that `$status` doesn't, such as a `201 Created` from a `200`, or a `409 Conflict` from
a `422`:

```php
[$saved, $status, $error, , $save, , $errorData, $code] = call('/api/notes', method: 'POST');
// ...
{$code === 201 ? <p>Created.</p> : null}
{$code === 409 ? <p>Someone else changed this note. Reload it first.</p> : null}
```

### Fetching an External REST API

`GET` URLs auto-run on mount (never blocking SSR) and cancel in-flight requests automatically on re-run or SPA unmount:

```php
function GitHubUsers(): mixed
{
    [$users, $status, $error, $loading, $reload] = call(
        'https://api.github.com/users?per_page=5',
        initial: [],
    );

    return (
        <section>
            <button onClick={$reload} disabled={$loading}>
                {$loading ? 'Loading...' : 'Refresh'}
            </button>
            {$error !== null ? <p class="error">{$error}</p> : null}
            <ul>
                {array_map(fn ($u) => <li key={$u['id']}>{$u['login']}</li>, $users)}
            </ul>
        </section>
    );
}
```

### Sending External `POST` Requests (`lazy` by Default)

Non-`GET` URLs (`POST`, `PUT`, `PATCH`, `DELETE`) are `lazy: true` by default so they only fire when you call the trigger. Pass a payload array to send JSON automatically (or pass `($url, $body)` to override both):

```php
function ExternalContact(string $apiToken): mixed
{
    $title = state('');
    [$created, $status, $error, $loading, $submit] = call(
        'https://api.example.com/tickets',
        method: 'POST',
        headers: ['Authorization' => 'Bearer ' . $apiToken],
    );

    return (
        <form onSubmit={(e) => { e.preventDefault(); $submit(['title' => $title]); }}>
            <input value={$title} onInput={(e) => $title = e.target.value} />
            <button type="submit" disabled={$loading}>
                {$loading ? 'Sending...' : 'Create Ticket'}
            </button>
            {$status === 'success' ? <p>Created #{$created['id']}</p> : null}
            {$error !== null ? <p class="error">{$error}</p> : null}
        </form>
    );
}
```

### Wrapping Browser Promise APIs or Server Functions

`call()` also accepts a callback — `Response` objects from `fetch()` are automatically checked and JSON/text unwrapped, and 1+-parameter callbacks are `lazy: true` by default:

```php
function QuickNotes(): mixed
{
    $draft = state('');

    // Browser Promise API (clipboard)
    [$pasted, , $clipErr, $reading, $paste] = call(
        () => navigator.clipboard.readText(),
        lazy: true,
    );

    // Lyn server function with automatic $saved / $status / $error / $saving tracking
    [$saved, $status, $error, $saving, $save] = call(
        ($text) => saveNote($text),
    );

    return (
        <section>
            <input value={$draft} onInput={(e) => $draft = e.target.value} />
            <button onClick={$paste} disabled={$reading}>Paste</button>
            <button onClick={() => $save($draft)} disabled={$saving}>
                {$saving ? 'Saving...' : 'Save'}
            </button>
            {$pasted !== null ? <p>Clipboard: {$pasted}</p> : null}
            {$status === 'success' ? <p>{$saved}</p> : null}
            {$error !== null ? <p class="error">{$error}</p> : null}
            {$clipErr !== null ? <p class="error">{$clipErr}</p> : null}
        </section>
    );
}
```

### File Uploads with Live `$progress`

Pass a `File` or `Blob` (from `e.target.files[0]`) or a `FormData` object into `$run(...)`. Lyn automatically wraps raw `File`/`Blob` arguments in `FormData`, streams the upload over `XMLHttpRequest`, and updates the 6th `$progress` slot from `0` to `100`:

```php
function AvatarUpload(): mixed
{
    [$uploaded, $status, $error, $uploading, $upload, $progress] = call(
        '/api/avatar',
        method: 'POST',
    );

    return (
        <div>
            <input
                type="file"
                disabled={$uploading}
                onChange={(e) => {
                    if (e.target.files && e.target.files[0]) {
                        $upload(e.target.files[0]);
                    }
                }}
            />
            {$uploading ? <progress max="100" value={$progress}>{$progress}%</progress> : null}
            {$status === 'success' ? <p>Uploaded: {$uploaded['url']}</p> : null}
            {$error !== null ? <p class="error">{$error}</p> : null}
        </div>
    );
}
```

See [Multipart File Uploads & Storage](uploads-and-storage.md) for server-side `UploadedFile` validation and Local / S3 / R2 storage.

---

## HTML5 Drag and Drop

All standard HTML5 Drag-and-Drop events (`onDragStart`, `onDragOver`, `onDragEnter`, `onDragLeave`, `onDrop`, `onDragEnd`) work directly in `.lyn` markup without writing any JavaScript:

```php
function MiniBoard(): mixed
{
    $dragging = state(0);
    $overCol = state('');
    $items = state([
        ['id' => 1, 'title' => 'Ship v0.8', 'col' => 'todo'],
        ['id' => 2, 'title' => 'Write docs', 'col' => 'done'],
    ]);

    return (
        <div class="board">
            {array_map(fn ($col) => (
                <section
                    key={$col}
                    class={$overCol === $col ? 'col drop-active' : 'col'}
                    onDragOver={(e) => { e.preventDefault(); if ($overCol !== $col) $overCol = $col; }}
                    onDrop={(e) => {
                        e.preventDefault();
                        $overCol = '';
                        if ($dragging > 0) {
                            $items = array_map(
                                fn ($it) => $it['id'] === $dragging ? [...$it, 'col' => $col] : $it,
                                $items,
                            );
                            $dragging = 0;
                        }
                    }}
                >
                    {array_map(fn ($it) => (
                        <article
                            key={$it['id']}
                            draggable="true"
                            onDragStart={() => $dragging = $it['id']}
                            onDragEnd={() => { $dragging = 0; $overCol = ''; }}
                        >
                            {$it['title']}
                        </article>
                    ), array_values(array_filter($items, fn ($it) => $it['col'] === $col)))}
                </section>
            ), ['todo', 'done'])}
        </div>
    );
}
```

Pages that don't use `call()` ship **0 bytes** of the `call` runtime module.

---

## Permission-Gated Markup (`permission="..."`, `isAllowed()`, `is_allowed()`)

Lyn integrates **Granular RBAC Permission Objects** directly into `.lyn` components across both SSR and reactive browser updates:

```php
use Lyn\Permission;

#[Permission('tasks.create', label: 'Create Tasks', group: 'Tasks')]
function TaskToolbar(): mixed
{
    $canArchive = isAllowed('tasks.archive'); // or is_allowed('tasks.archive')

    return (
        <div class="toolbar">
            <button permission="tasks.create" onClick={() => openModal()}>New Task</button>
            <ArchiveDrawer permission="tasks.archive" />
            {isAllowed('tasks.export|tasks.admin') ? <button>Export CSV</button> : null}
            {$canArchive ? <span>Archive enabled</span> : null}
        </div>
    );
}
```

- Every `permission="key"` attribute on an HTML tag or `<Component />`, every `#[Permission('key')]`, and every `isAllowed('key')` / `is_allowed('key')` call is statically discovered into `/_lyn/admin` so administrators can toggle them on Roles and assign Roles to User Groups.
- When unauthorized, elements render nothing (`null`) on the server and stay omitted in the browser; `permission=` is stripped at compile time and never emitted into HTML.
- See [Admin Console (`/_lyn/admin`) & Granular RBAC](admin.md) for Roles, User Groups, wildcard matching (`*`, `prefix.*`, `prefix:*`, `a|b`), and live access inspection.

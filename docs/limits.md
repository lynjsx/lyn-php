# Limits

- **State is set at the top of a component** (`$x = state(...)`, not inside `if` or loops) and changes either in
  event handlers or in the component body, not in both. A `state()` variable that the body assigns is a
  [computed value](components.md#derived--computed-state). `context()`, `live()` and `call()` variables only
  change in event handlers.
- **A value computed from state is assigned with `=`**, in one statement (`$total = $price * $qty;`) or in the
  branches of an `if`/`else` (see [Conditions](components.md#conditions-if)), so the browser can recompute it.
  Building it in a loop or with `.=` is a compile error.
- **A component inside markup that re-renders in the browser is rendered by the browser** (for example
  `<Item />` inside `array_map` over state), so its body can only use what the browser can compute: a value
  that needs the server (`$_SESSION`, a class) is read by the component that owns the list and passed as a
  prop. See [Components in markup the browser re-renders](components.md#components-in-markup-the-browser-re-renders).
- **A handler received as a prop can only be attached to an element** (`onClick={$onClick}`). The child can't
  call it from its own handler, though the same element can have both
  (`onChange={$onChange} onClick={() => $on = !$on}`). A component the server renders attaches it outside its
  own markup that re-renders in the browser; one the browser renders attaches it anywhere.
- **A function a handler calls runs on the server, and the handler waits for it**, but not inside a function
  given to a PHP function (`array_map(fn($t) => nextOwner($t), $tasks)`): `array_map()`, `usort()` and the like
  call it at once. Call the server function first and use its result. Callbacks given to `setTimeout()` or
  `setInterval()` can call them.
- **List rows without a `key` are matched by position**: markup the browser re-renders is patched in place, so
  an `<input>` keeps its focus and caret while you type, in a list or a `?:`. When a row is added or removed in
  the middle of a list without `key={...}`, the rows after it are updated rather than moved, so text typed into
  an input that isn't bound to state stays at its position, not with its row. Give rows a `key` (see
  [Lists](components.md#lists-key)) or bind inputs in lists to state.
- **A whole-number float is a number like any other in the browser**: JavaScript has one number type, so
  `round(2.4)`, `floor(2.5)` and `5.0 + 3` (floats in PHP) can't be told from the int `2` or `8` there:
  `is_float()` says `false`, and `json_encode()` writes `8`, not `8.0`, and `'v=' . 1e15` is `v=1000000000000000`
  (PHP: `v=1.0E+15`). A float with a fraction and `-0.0` are floats on both sides. Code that runs in the
  browser shouldn't branch on `is_int()`/`is_float()` for a value that may be a whole-number float.
- **Integers are exact in the browser up to ±(2^53 − 1)** (`9007199254740991`), JavaScript's limit, not
  PHP's `PHP_INT_MAX`. In browser code `PHP_INT_MAX` is `9007199254740991`, and one past it is the int
  `9007199254740992`. A larger integer in state or a server function's arguments stays an int but is rounded
  there (`9007199254740993` becomes `9007199254740992`), and goes back to the server rounded. The page keeps
  the text the server rendered for it until the value changes, also inside text that mixes values
  (`<b>{$id} of {$total}</b>`): each value keeps its own piece. (A server for another language that writes such
  a number with 15 significant digits, `9.00719925474099e+15`, keeps its text the same way.) Keep 64-bit ids and other large numbers in
  strings (`(string) $id`) when the browser handles them. On the server they're exact, and a JSON integer past
  `PHP_INT_MAX` is refused with a 400 rather than rounded.
- **Byte counts in the browser**: `strlen` counts UTF-8 bytes on both sides, but in the browser `substr`,
  `strpos` and `stripos` count UTF-16 units (the units of `selectionStart` and other DOM offsets), not bytes.
  For ASCII text they agree. With accents or emoji, code that runs on both sides should use `mb_strlen`,
  `mb_substr` and `mb_strpos`, which count characters everywhere. `str_pad` pads to a length in bytes on both
  sides; `strrev` reverses bytes in PHP (it breaks multibyte characters) but characters in the browser. To loop
  over characters, split once with `mb_str_split($s)` and loop over the array: `mb_substr($s, $i, 1)` in a loop
  is slow on both sides, more so in the browser.
- **Text sent to the server is valid UTF-8**: a string the browser cut in the middle of an emoji (`substr()` in
  UTF-16 units) has half of a surrogate pair, which the browser sends as U+FFFD (`�`). The server refuses JSON
  that holds one anyway (`curl`, another client) with a 400 that says so.
- **State and captured values must be JSON**: scalars and arrays. Objects and closures are reported as errors
  when the page renders. `NAN`, `INF` and `-INF` reach the browser as `null`, as JavaScript's `JSON.stringify`
  writes them; so do they in server function results and endpoint responses.
- **How deep things nest**: components inside components, at most 10,000 levels (`ComponentRegistry::MAX_DEPTH`;
  deeper, that render fails with an error that says so, and other requests aren't affected); JSON request
  bodies, at most 64 levels (a 400, see [Endpoints](endpoints.md)).

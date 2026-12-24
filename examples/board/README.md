# Example: components in markup the browser re-renders

```bash
./bin/lyn serve examples/board     # http://127.0.0.1:8080
```

A sprint board. `Board` (`ui/Board/Board.lyn`) is an island whose task list is an `array_map` over its state,
and each row is a component: `<TaskCard key={$t['id']} ... />`. The browser renders those cards, from their
bodies compiled to JavaScript; the server sends their first render as plain HTML.

Things to try:

- Open a card (click its title) and tick a step or two of its checklist, then sort by points or title, or
  add and remove other tasks. Each card keeps its own state (open or not, its ticks), because it has a `key`.
  `Checklist` is a component with state inside one with state. A card that "Hide done" takes away starts
  afresh when it comes back, like a new one.
- Tick a task done, click its initials to reassign it, or remove it: those handlers are `Board`'s, given to
  `TaskCard` as props (`onToggle`, `onReassign`, `onRemove`), and they change `Board`'s state.
- `Pill` and `Avatar` (`ui/Design`) have no state: they are rendered as part of the card, from another folder
  and namespace. The two pills in the header are in `Board`'s own markup; their props read state, so they
  re-render too.
- `ownerName()` (`ui/Board/team.lyn`) reads `data/team.json`, so it runs on the server. The page carries the
  names the first render needed; reassign a task and the browser asks the server for the new name.
- Add a task: a new card, rendered by the browser.
- Choose a size under the board and click "Check the size": `SizeCheck` (`ui/components/SizeCheck.lyn`) asks the
  server with `checkTaskSize()`, and its `if` on the answer switches to the other markup in the browser.

`public/index.php` serves it in production, as in `examples/site`.

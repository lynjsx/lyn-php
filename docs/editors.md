# Editor support

The editor plugins are in [lynjsx/lyn-editors](https://github.com/lynjsx/lyn-editors) and cover every Lyn
language, each using its language server:

- **VS Code, Cursor, Windsurf, VSCodium, Antigravity**: the Lyn extension in `vscode/` (grammars, file icons,
  the language server client, snippets, auto-closing JSX tags, Studio and Admin launchers, Chrome debugging and
  pushed HMR). Download the `.vsix` of its latest `vscode-v…` release and run "Extensions: Install from VSIX".
- **Neovim, Vim, Helix, Zed, Sublime Text, JetBrains IDEs, Emacs, Kate, Kakoune, Micro, Nano, Notepad++,
  TextMate, Visual Studio**: a folder each.

The language server for `.lyn` files is `php vendor/bin/lyn lsp`.

## Language Server (`<cli> lsp`)

Every Lyn framework ships a standard zero-dependency **LSP 3.17** Language Server over JSON-RPC 2.0 stdio:

- **Live diagnostics** on unsaved buffers (`didOpen` / `didChange` / `didSave`)
- **Context-aware completions**: `<Component />` tags, props, JSX events (`onClick`, `onInput`, `onMount`, `onDragStart`, `onDrop`), `permission="..."` RBAC attribute, directives/attributes, and reactive builtins (`state`, `context`, `live`, `call`, `navigate`, `isAllowed`/`is_allowed`, `z_index*`, `Page.*`)
- **Rich Markdown hover cards** and **cross-file go-to-definition**
- **Document outline (`documentSymbol`)**: components, pages, server RPCs, and route endpoints

## PHP Chrome Breakpoints

For `.lyn` files, breakpoints can be set directly in `.lyn` source: `Lyn: Debug in Chrome` starts the dev server and attaches Chrome DevTools via source maps (see [debugging in the browser](php-in-the-browser.md#debugging-in-the-browser)).

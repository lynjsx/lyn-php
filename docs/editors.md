# Editor support (All 9 Lyn Languages)

The editor plugins in `editors/` support the **entire 9-language Lyn ecosystem**:

- **Lyn PHP** (`.lyn`) — `php vendor/bin/lyn lsp`
- **Lyn Go** (`.lyng`) — `lyn lsp`
- **Lyn Ruby** (`.lynr`) — `lynr lsp`
- **Lyn Perl** (`.lynp`) — `lynp lsp`
- **Lyn Python** (`.lynpy`) — `lynpy lsp`
- **Lyn Java** (`.lynj`) — `lynj lsp`
- **Lyn C#** (`.lyncs`) — `lyncs lsp`
- **Lyn Lua** (`.lynl`) — `lynlua lsp`
- **Lyn Zig** (`.lynz`) — `lynz lsp`

## Included Editor Plugins

| Editor | Location | Highlights |
| --- | --- | --- |
| **VS Code / Cursor / Antigravity** | `editors/vscode/` | All 8 TextMate grammars, 16 light/dark SVG file icons, built-in LSP 3.17 stdio client, snippets, auto-closing JSX tags, Studio/Admin launchers, PHP Chrome debugging & pushed HMR |
| **Neovim** | `editors/neovim/` | `ftdetect/lyn.lua` + `lua/lyn/init.lua` registering all 8 filetypes, Tree-sitter host highlighting, and native `vim.lsp.config` / `vim.lsp.start` |
| **Helix** | `editors/helix/languages.toml` | All 8 languages + all 8 LSP servers |
| **Zed** | `editors/zed/settings.json` | All 8 `file_types` mappings + all 8 LSP servers |
| **Sublime Text** | `editors/sublime/LSP-lyn.sublime-settings` | Sublime LSP client config for all 8 languages |

## Language Server (`<cli> lsp`)

Every Lyn framework ships a standard zero-dependency **LSP 3.17** Language Server over JSON-RPC 2.0 stdio:

- **Live diagnostics** on unsaved buffers (`didOpen` / `didChange` / `didSave`)
- **Context-aware completions**: `<Component />` tags, props, JSX events (`onClick`, `onInput`, `onMount`, `onDragStart`, `onDrop`), `permission="..."` RBAC attribute, directives/attributes, and reactive builtins (`state`, `context`, `live`, `call`, `navigate`, `isAllowed`/`is_allowed`, `z_index*`, `Page.*`)
- **Rich Markdown hover cards** and **cross-file go-to-definition**
- **Document outline (`documentSymbol`)**: components, pages, server RPCs, and route endpoints

## PHP Chrome Breakpoints

For `.lyn` files, breakpoints can be set directly in `.lyn` source: `Lyn: Debug in Chrome` starts the dev server and attaches Chrome DevTools via source maps (see [debugging in the browser](php-in-the-browser.md#debugging-in-the-browser)). Without the extension, `lyn new` writes a `Lyn: browser only` option to `.vscode/` ([Debug in VS Code](php-in-the-browser.md#debug-in-vs-code)).

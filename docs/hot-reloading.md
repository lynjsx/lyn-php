# Hot reloading

`lyn serve` reloads as you work. Saving a `.lyn` file updates open pages in place: islands keep their state
(an open menu, a half-filled form, a counter), as do context values and the scroll position. Saving a
stylesheet in `public/` reloads only the stylesheets. A file that doesn't compile shows its error, with file,
line and column, over the page, which stays as it was until you save the fix. `--no-hot` turns it off.

- **How state is kept:** the browser fetches the page again and matches islands by component and position. A
  state variable keeps its value unless its type changed (from a string to an array, say); new state starts
  from its initial value.
- **How changes are detected:** pushed, with the `lyn-hmr` binary; polled without it (below).
- **In Laravel** it is on when `APP_ENV=local` and `APP_DEBUG=true` (`LYN_HMR=false` to turn it off). Blade
  view changes count too: Lyn pages update in place, and Blade pages with islands reload.
- **Standalone**, `\Lyn\Http\App::fromConfig(...)->hot(__DIR__)` turns it on for development; never in
  production.

## Pushed updates: the `lyn-hmr` binary

Without it, each open tab asks `/_lyn/hmr` for a fingerprint of the sources twice a second, and PHP scans the
folders to answer. With it, changes are pushed the moment you save:

```bash
vendor/bin/lyn hmr install   # downloads this machine's build from GitHub releases, checked against its SHA-256
vendor/bin/lyn hmr           # shows the binary in use and its version
```

After updating Lyn, run `lyn hmr install` again. A binary from before 0.14 doesn't watch `.lphp` files,
and one from before 0.13.1 can't tell the visitors of a tunnel from you, so `lyn serve` says so and polls instead of
using it, and so does `lyn hmr`.

`lyn serve` then runs it on the port you browse to, with PHP's server on a private port behind it. The binary
watches the files and streams each change to open pages over Server-Sent Events, and passes every other
request through to PHP. Because it's one port and plain HTTP, it works over SSH port forwarding, a remote dev
box or a container. When it's missing, or with `--poll`, pages poll as before. A page first tries the stream:
without the binary, PHP answers that request with a one-event stream (`event: poll`) that tells the page to poll,
so the browser's console stays free of errors either way.

- **Platforms:** macOS (Apple silicon and Intel), Linux and Windows (x64 and ARM64). It is one self-contained
  Go program with no dependencies, in [`hmr/`](../hmr/).
- **Build it yourself:** `hmr/build.sh v1.0.0` builds every platform into `bin/hmr/`. It needs Go 1.24 or
  later: older Go makes macOS builds that recent macOS refuses to run. A version tag on GitHub does the same
  and attaches the builds to the release.
- **Point at a binary:** set `LYN_HMR_BIN=/path/to/lyn-hmr`. Lyn also looks for `lyn-hmr` on the `PATH`.
- **In Laravel:** `php artisan lyn:serve` (see [Lyn in Laravel](laravel.md#hot-reloading)).
- **By hand,** in front of any server:

  ```bash
  lyn-hmr -listen 127.0.0.1:8080 -upstream 127.0.0.1:8081 -code ui -views resources/views -css public
  ```

  `-code` takes source folders (their `.lyn` files) or single files, `-views` template folders (`.php`), and
  `-css` stylesheet folders. A command after `--` is started as the upstream server and stopped with the
  binary. Without `-upstream` it serves only `/_lyn/hmr`, with CORS, so a page served elsewhere can point its
  `lyn-hmr` meta tag at it: a page on localhost, a `.localhost` or `.test` name or a loopback address, or one given
  with `-origin https://dev.example.com` (repeatable).
- **Who can read the stream:** only requests whose Host is an IP address, localhost, a `.localhost` or `.test` name,
  the `-listen` name or one in the `LYN_STUDIO_HOSTS` environment variable, and not from other websites. It names the
  files you edit.
- **Check what a page uses:** `window.__lyn.hmrMode()` in the browser console returns `'push'` or `'poll'`.

## How fast it is

With `lyn-hmr` on a quiet machine, a save is on screen in about 90 ms. Measured over 20 edits in Chrome
(medians):

| Step | Time |
| --- | --- |
| Save → the binary pushes the change (it checks every 100 ms, then waits 30 ms for the save to finish) | 78 ms |
| The page request: PHP recompiles the changed file (1.8 ms) and renders (0.8 ms) | 4 ms |
| Parse the HTML, swap the DOM, hydrate the islands | 0.5 ms |
| Save → next painted frame | 93 ms |

Each update reports where its time went, so you can check on your own machine:

- **In the browser:** every `lyn:hot` event on `document` has `detail.timing` with `detect`, `fetch`,
  `compile`, `render`, `parse`, `swap`, `hydrate` and `total`, in milliseconds.

  ```js
  document.addEventListener('lyn:hot', (e) => console.table(e.detail.timing));
  ```

- **In dev tools:** page responses carry a `Server-Timing` header (`lyn-compile`, `lyn-render`), shown in
  the Network panel's Timing tab.
- **In the terminal:** the binary logs each change with how long after the save it saw it:
  `[lyn-hmr] ui/pages/Index.lyn changed: updating 1 page (78 ms after the save)`.

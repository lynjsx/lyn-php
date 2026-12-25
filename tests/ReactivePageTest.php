<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Http\App;
use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Runtime\Loader;

/**
 * Reactive Page::title(), Page::head(), Page::redirect(), and Page::path() across SSR,
 * compiler diagnostics, class-import resolution, and live browser execution.
 */
final class ReactivePageTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $this->testCompilerAndImports();
            $this->testCompileErrors();
            $this->testWhatOnlyAnotherAddressShowsStaysOnTheServer();
            $node = Os::node();
            if ($node !== '') {
                $this->testBrowserReactivity($node);
                $this->testLayoutTitleFollowsState($node);
            }
        } finally {
            Loader::use(null);
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    private function testCompilerAndImports(): void
    {
        // Alias `use Lyn\Page as P;` + qualified `use Lyn; Lyn\Page::...` + FQN `\Lyn\Page::...`
        $aliased = Lyn::compileSource(<<<'PHP'
            <?php
            namespace Demo\Ui;
            use Lyn\Page as P;
            use Lyn;
            function Demo(string $label): mixed
            {
                $n = state(1);
                $isDocs = P::path() === '/docs';
                P::title($label . ' ' . $n);
                Lyn\Page::head('<meta name="theme-color" content="' . ($n > 1 ? '#000' : '#fff') . '">');
                if ($n > 5) {
                    \Lyn\Page::redirect('/done', 302);
                }
                return <button onClick={() => { $n++; P::title('Set ' . $n); }}>{$isDocs ? 'docs' : P::path()}</button>;
            }
            PHP);
        Assert::contains('kind: "title"', $aliased->jsCode);
        Assert::contains('kind: "head"', $aliased->jsCode);
        Assert::contains('kind: "redirect"', $aliased->jsCode);
        Assert::contains('nav: true', $aliased->jsCode);
        Assert::contains('location.pathname', $aliased->jsCode);
        Assert::contains('document.title =', $aliased->jsCode);
        Assert::contains('pageCaptures', $aliased->phpCode);

        // Non-Lyn Page class and non-matching standalone statements are ignored by matchPageCall
        $otherPage = Lyn::compileSource(<<<'PHP'
            <?php
            namespace Demo\Ui;
            use App\Model\Page;
            function Other(): mixed
            {
                $n = state(0);
                Page::title("ignored {$n}");
                noop(1, 2, 3);
                \Lyn\Page::status(200);
                \Lyn\Page::title('a') . 'b';
                \Lyn\Page::title();
                return <button onClick={() => $n++}>{$n}</button>;
            }
            PHP);
        Assert::true(!str_contains($otherPage->jsCode, 'page:'), 'App\\Model\\Page and non-matching calls are ignored');

        // Static component with Page::path() and static Page::title() ships zero JS
        $static = Lyn::compileSource(<<<'PHP'
            <?php
            namespace Demo\Ui;
            use Lyn\Page;
            function PureStatic(): mixed
            {
                Page::title('Static');
                Page::head('<meta name="author" content="Lyn">');
                return <p>{Page::path()}</p>;
            }
            PHP);
        Assert::same('', $static->jsCode, 'static Page::* calls ship zero JS');

        // Block-scoped and multi-branch Page::title / Page::head / reactive return root with captures
        $branched = Lyn::compileSource(<<<'PHP'
            <?php
            namespace Demo\Ui;
            use Lyn\Page;
            function Branched(string $site): mixed
            {
                $tab = state('a');
                {
                    if ($tab === 'a') {
                        Page::title($site . ' A');
                        Page::head('<meta name="robots" content="index">');
                    } elseif ($tab === 'b') {
                        Page::title($site . ' B');
                        Page::head('<meta name="robots" content="noindex">');
                    } else {
                        Page::head('<meta name="robots" content="nofollow">');
                    }
                }
                if ($tab === 'a') {
                    return <p onClick={() => $tab = 'b'}>A</p>;
                }
                return <p onClick={() => $tab = 'c'}>Other</p>;
            }
            PHP);
        Assert::contains('kind: "title"', $branched->jsCode);
        Assert::contains('kind: "head"', $branched->jsCode);
        Assert::contains('p.site', $branched->jsCode);
    }

    private function testCompileErrors(): void
    {
        $cases = [
            "use Lyn\\Page;\nfunction E(): mixed { \$n = state(0); return <p>{Page::path(\$n)}</p>; }"
                => 'Page::path() takes no arguments',
            "use Lyn\\Page;\nfunction E(): mixed { \$n = state(0); return <p>{Page::title(\$n)}</p>; }"
                => 'Page::title() changes the document title',
            "use Lyn\\Page;\nfunction E(): mixed { return <button onClick={() => Page::title()}>x</button>; }"
                => 'Page::title() takes one argument',
            "use Lyn\\Page;\nfunction E(): mixed { \$n = state(0); return <p>{Page::head(\$n)}</p>; }"
                => 'Page::head() changes the document <head>',
            "use Lyn\\Page;\nfunction E(): mixed { return <button onClick={() => Page::head()}>x</button>; }"
                => 'Page::head() takes one argument',
            "use Lyn\\Page;\nfunction E(): mixed { \$n = state(0); return <p>{Page::redirect('/' . \$n)}</p>; }"
                => 'Page::redirect() changes the page',
            "use Lyn\\Page;\nfunction E(): mixed { return <button onClick={() => Page::redirect()}>x</button>; }"
                => 'Page::redirect() takes a URL',
            "use Lyn\\Page;\nfunction E(): mixed { return <button onClick={() => Page::status(404)}>x</button>; }"
                => 'Page::status() runs on the server and is not available in the browser',
            "use Lyn\\Page;\nfunction E(): mixed { return <button onClick={() => Page::notFound()}>x</button>; }"
                => 'Page::notFound() runs on the server and is not available in the browser',
            "use Lyn\\Page;\nfunction E(): mixed { return <button onClick={() => Page::url('Index')}>x</button>; }"
                => 'Page::url() runs on the server and is not available in the browser',
            "function E(): mixed { \$n = state(0); return <p>{Foo::BAR . \$n}</p>; }"
                => 'Static access (Foo::...) is not available in the browser',
        ];
        foreach ($cases as $code => $expected) {
            Assert::throws(
                static fn () => Lyn::compileSource("<?php\n" . $code),
                $expected,
                $code,
            );
        }
    }

    /** A value of the server's that the address decides about isn't in the page of another address. */
    private function testWhatOnlyAnotherAddressShowsStaysOnTheServer(): void
    {
        $forms = [
            'text' => "<b>{Page::path() === '/staff' ? \$n : 'no'}</b>",
            'attribute' => "<b title={Page::path() !== '/staff' ? 'no' : \$n}>x</b>",
            'markup' => "{Page::path() === '/staff' ? <b>{\$n}</b> : <i>no</i>}",
            'component' => "<Show name={Page::path() === '/staff' ? \$n : 'no'} />",
            'component in a branch' => "{Page::path() === '/staff' ? <Show name={\$n} /> : null}",
            'the address in a variable' => "<b>{\$here === '/staff' ? \$n : 'no'}</b>",
            'the value in a variable' => "<b>{\$label}</b>",
            'match' => "<b>{match (Page::path()) { '/staff' => \$n, default => 'no' }}</b>",
            'behind a condition on the value' => "<b>{\$n !== '' && Page::path() === '/staff' ? \$n : 'no'}</b>",
            'behind the value' => "<b>{\$n && Page::path() === '/staff' ? \$n : 'no'}</b>",
            'its length elsewhere' => "<b>{Page::path() === '/staff' ? \$n : strlen(\$n)}</b>",
            'its beginning elsewhere' => "<b>{Page::path() === '/staff' ? \$n : substr(\$n, 0, 2)}</b>",
            'a key' => "<b>{\$byPath[Page::path()] ?? 'no'}</b>",
            'a filter' => "{array_map(fn(\$r) => <b>{\$r['n']}</b>, array_filter(\$rows, fn(\$r) => \$r['at'] === Page::path()))}",
            'a field of a row' => "{array_map(fn(\$r) => <b>{Page::path() === '/staff' ? \$r['n'] : \$r['at']}</b>, \$rows)}",
            'a handler in the branch' => "{Page::path() === '/staff' ? <button onClick={() => \$s++}>{\$n}</button> : null}",
            'if' => null,
        ];
        foreach ($forms as $what => $markup) {
            $ns = 'Stay' . (array_search($what, array_keys($forms), true) + 1); // PHP knows a function by its name
            $body = $markup === null
                ? "if (Page::path() === '/staff') {\n return <p>{\$s}{\$n}</p>;\n}\nreturn <p onClick={() => \$s++}>{\$s}</p>;"
                : "return <div><button onClick={() => \$s++}>{\$s}</button>{$markup}</div>;";
            $files = ['ui/Pages/Layout.lyn' => <<<PHP
                <?php
                namespace {$ns}\\Ui\\Pages;
                use Lyn\\Page;
                function Show(string \$name): mixed { \$s = state(1); return <u onClick={() => \$s++}>{\$s}{\$name}</u>; }
                function Phone(string \$n): mixed
                {
                    \$s = state(1);
                    \$rows = [['at' => '/staff', 'n' => \$n]];
                    \$byPath = ['/staff' => \$n];
                    \$here = Page::path();
                    \$label = Page::path() === '/staff' ? \$n : 'no';
                    {$body}
                }
                function Layout(mixed \$children = null): mixed { return <div><Phone n={'555' . '-0199'} />{\$children}</div>; }
                PHP];
            foreach (['Index', 'Staff'] as $page) {
                $files["ui/Pages/{$page}.lyn"] = "<?php\nnamespace {$ns}\\Ui\\Pages;\nfunction {$page}(): mixed { return <h1>{$page}</h1>; }\n";
            }
            $app = new App($this->project($files, $ns));
            $staff = $app->handle('GET', '/staff');
            Assert::same(200, $staff->status, "{$what}: {$staff->body}");
            Assert::contains('555-0199', $staff->body, $what);
            Assert::notContains('555-0199', $app->handle('GET', '/')->body, "{$what}: the page of another address doesn't have the value");
        }

        // What is the same for every address still follows it, a menu of the server's links too
        $menu = Lyn::compileSource(<<<'PHP'
            <?php
            namespace Demo\Ui;
            use Lyn\Page;
            function Menu(array $links, string $name): mixed
            {
                $s = state(1);
                return <nav onClick={() => $s++}>
                    {array_map(fn($l) => Page::path() === $l['to'] ? <b>{$l['label']}</b> : <a href={$l['to']}>{$l['label']}</a>, $links)}
                    <i class={Page::path() === '/a' ? 'on' : ''}>{Page::path() === '/a' ? "{$name}!" : $name}</i>
                    <u>{$s > 1 && Page::path() === '/a' ? $name : ''}</u>
                </nav>;
            }
            PHP);
        Assert::same(4, substr_count($menu->jsCode, 'location.pathname'), $menu->jsCode);
    }

    private function testBrowserReactivity(string $node): void
    {
        $app = new App($this->project([
            'ui/Pages/Layout.lyn' => <<<'PHP'
                <?php
                namespace Rp\Ui\Pages;
                use Lyn\Page;
                function Layout(mixed $children = null): mixed
                {
                    Page::title('Default Site');
                    $open = state(false);
                    $isDocs = Page::path() === '/docs';
                    return <div class="layout">
                        <nav>
                            <span class="cur-path">{Page::path()}</span>
                            <span class="is-docs">{$isDocs ? 'yes' : 'no'}</span>
                            <button class="read-path" onClick={() => $open = !$open}>{$open ? 'open' : 'closed'}</button>
                        </nav>
                        <main>{$children}</main>
                    </div>;
                }
                PHP,
            'ui/Pages/Index.lyn' => <<<'PHP'
                <?php
                namespace Rp\Ui\Pages;
                use Lyn\Page;
                function Index(): mixed
                {
                    $prefix = 'Inbox';
                    $unread = state(2);
                    $editing = state(false);
                    $dark = state(false);
                    $noindex = state(true);
                    $color = state('blue');
                    $signedOut = state(false);
                    $seenPath = state('');

                    Page::title($unread > 0 ? "{$prefix} ({$unread})" : $prefix);
                    if ($editing) {
                        Page::title('Editing Draft');
                    }
                    Page::head('<meta name="theme-color" content="' . ($dark ? '#111' : '#fff') . '"' . ($dark ? '' : ' data-light="1"') . '>');
                    Page::head('<meta property="og:title" content="' . $prefix . ' ' . $unread . '">');
                    Page::head('<link rel="icon" href="' . ($unread > 2 ? '/dot.svg' : '/icon.svg') . '">');
                    Page::head('<link rel="canonical" href="https://app.test' . ($dark ? '/dark' : '/') . '">');
                    Page::head('<style>:root{--c:' . $color . '}</style>');
                    if ($noindex) {
                        Page::head('<meta name="robots" content="noindex">');
                    }
                    if ($signedOut) {
                        Page::redirect('/login', 302);
                    }

                    return <section>
                        <h1>Home</h1>
                        <span class="seen">{$seenPath}</span>
                        <button class="inc" onClick={() => $unread++}>+</button>
                        <button class="edit" onClick={() => $editing = !$editing}>edit</button>
                        <button class="dark" onClick={() => $dark = !$dark}>dark</button>
                        <button class="noindex" onClick={() => $noindex = !$noindex}>noindex</button>
                        <button class="color" onClick={() => $color = 'red'}>color</button>
                        <button class="signout" onClick={() => $signedOut = !$signedOut}>out</button>
                        <button class="manual-title" onClick={() => Page::title('Manual Title')}>mt</button>
                        <button class="manual-head" onClick={() => Page::head('<meta name="x-manual" content="ok">')}>mh</button>
                        <button class="manual-redir" onClick={() => Page::redirect('/docs')}>mr</button>
                        <button class="check-path" onClick={() => $seenPath = Page::path()}>cp</button>
                    </section>;
                }
                PHP,
            'ui/Pages/Docs.lyn' => <<<'PHP'
                <?php
                namespace Rp\Ui\Pages;
                use Lyn\Page;
                function Docs(): mixed
                {
                    $flag = state(false);
                    if ($flag) {
                        Page::title('Editing Docs');
                    }
                    return <section>
                        <h1>Docs</h1>
                        <button class="toggle" onClick={() => $flag = !$flag}>t</button>
                    </section>;
                }
                PHP,
            'ui/Pages/Login.lyn' => <<<'PHP'
                <?php
                namespace Rp\Ui\Pages;
                use Lyn\Page;
                function Login(): mixed
                {
                    Page::title('Sign In');
                    return <h1>Sign In</h1>;
                }
                PHP,
        ]));

        $pages = [];
        foreach (['/', '/docs', '/login'] as $uri) {
            $res = $app->handle('GET', $uri);
            Assert::same(200, $res->status, "{$uri} renders: {$res->body}");
            $pages[$uri] = ['status' => $res->status, 'headers' => $res->headers, 'body' => $res->body];
        }

        // SSR rendered the initial reactive title & head tags
        Assert::contains('<title>Inbox (2)</title>', $pages['/']['body']);
        Assert::contains('<meta name="theme-color" content="#fff" data-light="1">', $pages['/']['body']);
        Assert::contains('<meta name="robots" content="noindex">', $pages['/']['body']);
        Assert::contains('<style>:root{--c:blue}</style>', $pages['/']['body']);

        $jsonPages = json_encode($pages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $browser = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-browser.js', JSON_UNESCAPED_SLASHES);
        $runtime = json_encode(BrowserRuntime::path(), JSON_UNESCAPED_SLASHES);

        $script = <<<JS
            'use strict';
            const assert = require('node:assert');
            const { installBrowser } = require({$browser});
            const pages = {$jsonPages};
            const b = installBrowser(pages, '/');
            console.error = () => {};
            b.start({$runtime});
            const settle = (ms) => new Promise((r) => setTimeout(r, ms));
            const click = (sel) => b.$(sel).dispatchEvent({ type: 'click', button: 0 });

            (async () => {
              // 1. Reactive Page::title + Page::head keyed upsert (meta property, link icon)
              assert.strictEqual(document.title, 'Inbox (2)');
              click('button[class="inc"]');
              await settle(15);
              assert.strictEqual(document.title, 'Inbox (3)');
              assert.strictEqual(b.$('meta[property="og:title"]').getAttribute('content'), 'Inbox 3');
              assert.strictEqual(b.$('link[rel="icon"]').getAttribute('href'), '/dot.svg');
              assert.strictEqual(b.$$('meta[property="og:title"]').length, 1, 'keyed meta is updated in place');

              // 2. Conditional Page::title overrides then restores previous title
              click('button[class="edit"]');
              await settle(15);
              assert.strictEqual(document.title, 'Editing Draft');
              click('button[class="edit"]');
              await settle(15);
              assert.strictEqual(document.title, 'Inbox (3)');

              // 3. Reactive Page::head meta name + removed stale attr + canonical link
              click('button[class="dark"]');
              await settle(15);
              const theme = b.$('meta[name="theme-color"]');
              assert.strictEqual(theme.getAttribute('content'), '#111');
              assert.strictEqual(theme.getAttribute('data-light'), null, 'stale attribute removed on sync');
              assert.strictEqual(b.$('link[rel="canonical"]').getAttribute('href'), 'https://app.test/dark');

              // 4. Conditional Page::head seeded from SSR, removed when false, re-added when true
              assert.ok(b.$('meta[name="robots"]'));
              click('button[class="noindex"]');
              await settle(15);
              assert.strictEqual(b.$('meta[name="robots"]'), null, 'SSR-seeded conditional head tag removed');
              click('button[class="noindex"]');
              await settle(15);
              assert.strictEqual(b.$('meta[name="robots"]').getAttribute('content'), 'noindex');

              // 5. Unkeyed <style> seeded from SSR, replaced cleanly without duplicating
              click('button[class="color"]');
              await settle(15);
              const styles = document.head.querySelectorAll('style').filter((s) => s.textContent.includes('--c:'));
              assert.strictEqual(styles.length, 1, 'old SSR <style> removed when replaced');
              assert.strictEqual(styles[0].textContent, ':root{--c:red}');

              // 6. Event-handler Page::title(), Page::head(), Page::path()
              click('button[class="manual-title"]');
              assert.strictEqual(document.title, 'Manual Title');
              click('button[class="manual-head"]');
              assert.strictEqual(b.$('meta[name="x-manual"]').getAttribute('content'), 'ok');
              click('button[class="check-path"]');
              await settle(15);
              assert.strictEqual(b.$('span[class="seen"]').textContent, '/');

              // 7. Reactive Page::path() in Layout reacts to shallow URL updates AND SPA navigations
              assert.strictEqual(b.$('span[class="cur-path"]').textContent, '/');
              assert.strictEqual(b.$('span[class="is-docs"]').textContent, 'no');
              await window.__lyn.navigate('/docs', { shallow: true });
              await settle(15);
              assert.strictEqual(b.$('span[class="cur-path"]').textContent, '/docs');
              assert.strictEqual(b.$('span[class="is-docs"]').textContent, 'yes');

              // 8. Reactive Page::redirect() in component body
              click('button[class="signout"]');
              await settle(30);
              assert.strictEqual(location.pathname, '/login');
              assert.strictEqual(document.title, 'Sign In');
              assert.strictEqual(b.$('span[class="cur-path"]').textContent, '/login');
              assert.strictEqual(b.$('span[class="is-docs"]').textContent, 'no');

              // 9. Back to Home, then imperative Page::redirect() in handler -> /docs
              await window.__lyn.navigate('/');
              await settle(20);
              click('button[class="manual-redir"]');
              await settle(30);
              assert.strictEqual(location.pathname, '/docs');
              assert.strictEqual(document.title, 'Default Site');
              assert.strictEqual(b.$('span[class="cur-path"]').textContent, '/docs');
              assert.strictEqual(b.$('span[class="is-docs"]').textContent, 'yes');

              // 10. Conditional title with NO prior base title in same component (restores saved SSR title on false)
              click('button[class="toggle"]');
              await settle(15);
              assert.strictEqual(document.title, 'Editing Docs');
              click('button[class="toggle"]');
              await settle(15);
              assert.strictEqual(document.title, 'Default Site');

              // 11. Edge cases: shortcut icon, link without rel, missing CSS.escape, null parseHtml, missing document.head
              window.__lyn.head('<link rel="shortcut icon" href="/fav.ico"><link href="/plain.css">');
              assert.strictEqual(b.$('link[rel="shortcut icon"]').getAttribute('href'), '/fav.ico');
              const savedCss = global.CSS;
              global.CSS = null;
              window.__lyn.head('<meta name="x-nocss" content="1">');
              global.CSS = savedCss;
              const savedParse = window.__lyn.parseHtml;
              window.__lyn.parseHtml = () => null;
              window.__lyn.head('<meta name="x-null" content="1">');
              window.__lyn.parseHtml = savedParse;
              const savedDoc = global.document;
              const noHeadDoc = Object.create(savedDoc);
              Object.defineProperty(noHeadDoc, 'head', { get: () => null });
              global.document = noHeadDoc;
              window.__lyn.head('<meta name="x-nohead" content="1">');
              const noHeadRoot = savedDoc.createElement('div');
              noHeadRoot.setAttribute('data-pe-id', 'pe-nh-1');
              noHeadRoot.setAttribute('data-pe-comp', 'NoHeadPage');
              savedDoc.body.appendChild(noHeadRoot);
              window.__lyn.register('NoHeadPage', { page: [{ kind: 'head', fn: () => '<meta name="a" content="1">' }] });
              global.document = savedDoc;

              // 12. Error inside Page::head seeding & updating is reported via lyn:error without throwing
              const errRoot = document.createElement('div');
              errRoot.setAttribute('data-pe-id', 'pe-err-1');
              errRoot.setAttribute('data-pe-comp', 'BadPage');
              document.body.appendChild(errRoot);
              window.__lyn.register('BadPage', {
                page: [
                  { kind: 'head', fn: () => { throw new Error('boom head'); } },
                  { kind: 'redirect', fn: () => null },
                ],
              });
              errRoot.__peUpdate();
              assert.ok(b.errors.some((e) => e.where === 'seeding Page::head'));
              assert.ok(b.errors.some((e) => e.where === 'updating Page::head'));
              assert.strictEqual(b.errors.length, 2, 'no unexpected errors elsewhere');
            })().catch((e) => { process.stderr.write((e && e.stack || String(e)) + '\\n'); process.exit(1); });
            JS;

        $proc = proc_open([$node, '-e', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        Assert::same(0, proc_close($proc), "ReactivePageTest browser failed:\n{$out}\n{$err}");
    }

    /** A layout's title that follows state counts only where neither the page nor a layout further in has one. */
    private function testLayoutTitleFollowsState(string $node): void
    {
        $layout = static fn (string $ns, string $name, string $class): string => <<<PHP
            <?php
            namespace {$ns};
            use Lyn\\Page;
            function Layout(mixed \$children = null): mixed
            {
                \$n = state(0);
                Page::title("({\$n}) {$name}");
                return <div><button class="{$class}" onClick={() => \$n++}>{\$n}</button>{\$children}</div>;
            }
            PHP;
        $page = static fn (string $ns, string $name, string $title): string =>
            "<?php\nnamespace {$ns};\nuse Lyn\\Page;\nfunction {$name}(): mixed {\n    \$n = state(0);\n    {$title}\n"
            . "    return <p><button class=\"page\" onClick={() => \$n++}>{\$n}</button></p>;\n}\n";
        $app = new App($this->project([
            'ui/Pages/Layout.lyn' => $layout('Titles\Ui\Pages', 'Shop', 'outer'),
            'ui/Pages/Index.lyn' => $page('Titles\Ui\Pages', 'Index', ''),
            'ui/Pages/Own.lyn' => $page('Titles\Ui\Pages', 'Own', "Page::title('Own');"),
            'ui/Pages/Teas/Layout.lyn' => $layout('Titles\Ui\Pages\Teas', 'Teas', 'inner'),
            'ui/Pages/Teas/Index.lyn' => $page('Titles\Ui\Pages\Teas', 'Index', ''),
            'ui/Pages/Teas/Green.lyn' => $page('Titles\Ui\Pages\Teas', 'Green', 'Page::title("({$n}) Green");'),
        ], 'Titles'));
        $pages = [];
        foreach (['/', '/own', '/teas', '/teas/green'] as $uri) {
            $res = $app->handle('GET', $uri);
            Assert::same(200, $res->status, "{$uri} renders: {$res->body}");
            $pages[$uri] = ['status' => $res->status, 'headers' => $res->headers, 'body' => $res->body];
        }
        $json = json_encode($pages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $browser = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-browser.js', JSON_UNESCAPED_SLASHES);
        $runtime = json_encode(BrowserRuntime::path(), JSON_UNESCAPED_SLASHES);
        foreach ([
            ['/', ['outer' => '(1) Shop', '/own' => 'Own', 'outer ' => 'Own', '/' => '(2) Shop', 'outer  ' => '(3) Shop']],
            ['/own', ['outer' => 'Own', '/' => '(1) Shop', 'outer ' => '(2) Shop']],
            ['/teas', ['outer' => '(0) Teas', 'inner' => '(1) Teas', '/' => '(1) Shop', '/teas' => '(0) Teas', 'outer ' => '(0) Teas']],
            ['/teas/green', ['outer' => '(0) Green', 'inner' => '(0) Green', 'page' => '(1) Green', '/teas' => '(1) Teas', 'inner ' => '(2) Teas']],
        ] as [$start, $steps]) {
            $stepsJson = json_encode(array_map(null, array_map(trim(...), array_keys($steps)), array_values($steps)), JSON_UNESCAPED_SLASHES);
            $startJson = json_encode($start, JSON_UNESCAPED_SLASHES);
            $script = <<<JS
                const { installBrowser } = require({$browser});
                const b = installBrowser({$json}, {$startJson});
                b.start({$runtime});
                (async () => {
                  const seen = [];
                  for (const [step] of {$stepsJson}) {
                    if (step[0] === '/') await window.__lyn.navigate(step);
                    else b.$('button[class="' + step + '"]').dispatchEvent({ type: 'click', button: 0 });
                    await new Promise((r) => setTimeout(r, 20));
                    seen.push([step, document.title]);
                  }
                  console.log(JSON.stringify(seen));
                })();
                JS;
            $proc = proc_open([$node, '-e', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $out = trim((string) stream_get_contents($pipes[1]));
            $err = (string) stream_get_contents($pipes[2]);
            array_map(fclose(...), $pipes);
            proc_close($proc);
            Assert::same($stepsJson, $out, "the titles from {$start} on {$err}");
        }
    }

    /** @param array<string, string> $files */
    private function project(array $files, string $ns = 'Rp'): Project
    {
        $dir = sys_get_temp_dir() . '/lyn_rp_' . uniqid();
        $this->dirs[] = $dir;
        foreach ($files as $rel => $content) {
            $path = $dir . '/' . $rel;
            @mkdir(dirname($path), 0777, true);
            file_put_contents($path, $content);
        }
        return new Project([$dir . '/ui' => $ns . '\\Ui'], $dir . '/.lyn-cache', $dir, pages: $dir . '/ui/Pages', navigation: 'spa');
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::rmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}

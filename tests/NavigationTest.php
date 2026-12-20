<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Http\App;
use Lyn\Project;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Loader;

/**
 * The browser side of navigation (runtime/nav.js) and hot reloading (runtime/hmr.js), past the main paths
 * RoutingTest and HmrTest walk: links the browser keeps, prefetching, navigations that overlap or fail, the
 * history, the <head>, CSP nonces; pushed and polled changes, error pages, state that can't be kept. Pages
 * are rendered by PHP in this process and clicked through in Node (src/Testing/js/fake-browser.js).
 */
final class NavigationTest
{
    private const SITE = [
        'ui/Pages/Layout.lyn' => <<<'PHP'
            <?php
            namespace Nv\Ui\Pages;
            use Lyn\Page;
            function Layout(mixed $children = null): mixed
            {
                Page::title('Site');
                $open = state(false);
                return <div class="site">
                    <nav>
                        <a href="/">Home</a> <a href="/docs">Docs</a> <a href="/about">About</a>
                        <a href="/docs" target="_blank">Tab</a> <a href="/docs" target="_self">Self</a>
                        <a href="/docs" rel="external nofollow">External</a> <a href="#top">Top</a> <a href="/#top">Here</a>
                        <a href="mailto:team@app.test">Mail</a> <a href="http://[bad">Bad</a> <a href="/_lyn/rpc">Rpc</a>
                        <a href="/file.txt" download>File</a> <a href="/docs" data-no-prefetch>Quiet</a>
                        <a href="/" aria-current="step">Step</a> <a href="">Empty</a>
                    </nav>
                    <button class="menu" onClick={() => $open = !$open}>{$open ? 'open' : 'closed'}</button>
                    <main>{$children}</main>
                </div>;
            }
            PHP,
        'ui/Pages/Index.lyn' => <<<'PHP'
            <?php
            namespace Nv\Ui\Pages;
            use Lyn\Page;
            function Index(): mixed
            {
                Page::title('Home');
                Page::head('<meta name="robots" content="all">');
                return <h1 id="top">Home</h1>;
            }
            PHP,
        'ui/Pages/About.lyn' => <<<'PHP'
            <?php
            namespace Nv\Ui\Pages;
            function About(): mixed { return <p class="about">No heading here</p>; }
            PHP,
        'ui/Pages/Docs/Layout.lyn' => <<<'PHP'
            <?php
            namespace Nv\Ui\Pages\Docs;
            function Layout(mixed $children = null): mixed { return <section class="docs">{$children}</section>; }
            PHP,
        'ui/Pages/Docs/Index.lyn' => <<<'PHP'
            <?php
            namespace Nv\Ui\Pages\Docs;
            use Lyn\Page;
            function Index(): mixed
            {
                Page::title('Docs');
                Page::head('<meta name="robots"><meta name="theme-color" content="#000"><link rel="stylesheet" href="/docs.css"><script src="/docs.js" defer></script>');
                $n = state(0);
                return <article><h1 tabindex="-1">Docs</h1><button class="docs-inc" onClick={() => $n++}>{$n}</button><p id="part">A part</p></article>;
            }
            PHP,
    ];

    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  (NavigationTest skipped: node not found)\n";
            return;
        }
        try {
            $this->otherServers($node);
            $this->brokenScripts($node);
            $this->navigation($node);
            $dir = $this->hotReload($node);
            $this->hotReloadWithoutSpa($node, $dir);
            // Again with the code for debugging: a script for each component
            ComponentRegistry::debug();
            $this->navigation($node);
            $dir = $this->hotReload($node);
            $this->hotReloadWithoutSpa($node, $dir);
        } finally {
            ComponentRegistry::debug(false);
            Loader::use(null);
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    private function navigation(string $node): void
    {
        $app = new App($this->project(self::SITE));
        $pages = [];
        foreach (['/', '/docs', '/about'] as $uri) {
            $res = $app->handle('GET', $uri);
            Assert::same(200, $res->status, "{$uri} renders: {$res->body}");
            $pages[$uri] = ['status' => $res->status, 'headers' => $res->headers, 'body' => $res->body];
        }
        if (ComponentRegistry::isDebug()) {
            Assert::true(substr_count($pages['/']['body'], '<script data-lyn-components') > 1, 'while debugging, a script for each component');
            Assert::contains('//# sourceURL=lyn:///', $pages['/']['body']);
        }
        // A CSP nonce on the runtime's script tags, as Laravel's integration writes it
        $pages['/'] = self::withNonce($pages['/'], 'n0nce');
        // Pages that can't be swapped in: no lyn-layouts (the whole body is swapped), a layout's slot missing
        $pages['/bare'] = $pages['/about'];
        $pages['/bare']['body'] = preg_replace('/<meta name="lyn-layouts"[^>]*>/', '', $pages['/about']['body']);
        $pages['/noslot'] = $pages['/docs'];
        $pages['/noslot']['body'] = str_replace('data-pe-slot="Nv\Ui\Pages\Layout"', 'data-pe-slot="Other"', $pages['/docs']['body']);
        $pages['/api'] = ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"ok":true}'];
        $pages['/untyped'] = ['status' => 200, 'headers' => [], 'body' => 'no type'];

        $script = $this->scenario(<<<'JS'
            // Like a browser's fetch(): aborting rejects with an AbortError
            const plainFetch = global.fetch;
            global.fetch = (url, opts) => new Promise((resolve, reject) => {
              const signal = opts && opts.signal;
              if (signal) signal.addEventListener('abort', () => { const e = new Error('aborted'); e.name = 'AbortError'; reject(e); });
              plainFetch(url, opts).then(resolve, reject);
            });
            // A browser runs a <script> added to the document (the runtime adds the components' code that way)
            const appendChild = document.body.appendChild;
            const ran = [];
            document.body.appendChild = function (node) {
              const out = appendChild.call(this, node);
              if (node.tagName === 'SCRIPT') { ran.push(node.getAttribute('nonce')); (0, eval)(node.textContent); }
              return out;
            };
            window.__lyn.evalScript = null;

            const navigated = [];
            document.addEventListener('lyn:navigated', (e) => navigated.push(e.detail.url));
            const click = (a, extra) => { const ev = Object.assign({ type: 'click', button: 0 }, extra || {}); a.dispatchEvent(ev); return ev.defaultPrevented; };

            // Links the browser handles itself
            for (const text of ['Tab', 'External', 'Top', 'Here', 'Mail', 'Bad', 'Rpc', 'File', 'Empty']) {
              assert.strictEqual(click(link(text)), false, text + ' is left to the browser');
            }
            assert.strictEqual(click(link('Docs'), { defaultPrevented: true, preventDefault() {} }), true, 'a click another handler took is left alone');
            assert.strictEqual(click(link('Docs'), { button: 1 }), false, 'a middle click opens a tab');
            const onDocument = { type: 'click', button: 0 };
            document.dispatchEvent(onDocument);
            assert.ok(!onDocument.defaultPrevented, 'a click on the document itself is no link');
            assert.strictEqual(b.fetches.length, 0);
            assert.strictEqual(link('Step').getAttribute('aria-current'), 'step', 'an aria-current the page set is kept');
            assert.strictEqual(link('Home').getAttribute('aria-current'), 'page');

            // Shallow URL update before any fetch (controller is null): updates URL, title, history, active links without fetching
            const shallowEvents = [];
            document.addEventListener('lyn:navigated', (e) => { if (e.detail.shallow) shallowEvents.push(e.detail); });
            const startLen = history.length;
            await window.__lyn.navigate('/?tab=filters', { shallow: true, title: 'Home · Filters' });
            assert.strictEqual(b.fetches.length, 0, 'shallow push does not fetch');
            assert.strictEqual(location.pathname + location.search, '/?tab=filters');
            assert.strictEqual(document.title, 'Home · Filters');
            assert.strictEqual(history.length, startLen + 1);
            assert.strictEqual(history.state.shallow, true);
            assert.strictEqual(shallowEvents[shallowEvents.length - 1].url, 'https://app.test/?tab=filters');
            await window.__lyn.navigate('/docs', { shallow: true, replace: true });
            assert.strictEqual(b.fetches.length, 0, 'shallow replace does not fetch');
            assert.strictEqual(history.length, startLen + 1, 'shallow replace keeps history length');
            assert.strictEqual(location.pathname, '/docs');
            assert.strictEqual(link('Docs').getAttribute('aria-current'), 'page', 'active links update after shallow URL change');
            const cancelShallow = (e) => e.preventDefault();
            document.addEventListener('lyn:navigate', cancelShallow);
            await window.__lyn.navigate('/about', { shallow: true });
            assert.strictEqual(location.pathname, '/docs', 'lyn:navigate can cancel a shallow update');
            document.listeners.get('lyn:navigate').splice(0);
            // Popstate handled client-side via lyn:popstate preventDefault skips server fetch
            let poppedDetail = null;
            const handlePop = (e) => { poppedDetail = e.detail; e.preventDefault(); };
            document.addEventListener('lyn:popstate', handlePop);
            history.back();
            await settle(10);
            assert.strictEqual(b.fetches.length, 0, 'prevented lyn:popstate skips server fetch');
            assert.strictEqual(location.pathname, '/');
            assert.strictEqual(poppedDetail && poppedDetail.url, 'https://app.test/');
            assert.strictEqual(poppedDetail && poppedDetail.pathname, '/');
            assert.deepStrictEqual(poppedDetail && poppedDetail.query, {});
            assert.strictEqual(link('Home').getAttribute('aria-current'), 'page');
            document.listeners.get('lyn:popstate').splice(0);
            document.title = 'Home';

            // target="_self" is this tab: navigated in place, the new page's head merged, its code run with the nonce
            assert.strictEqual(click(link('Self')), true);
            await settle(20);
            assert.strictEqual(location.pathname, '/docs');
            assert.strictEqual(document.title, 'Docs');
            // (one script, or while debugging, the runtime's part and then each component's)
            assert.ok(ran.length >= 1 && ran.every((n) => n === 'n0nce'), 'the components\' code runs with the page\'s nonce');
            const added = b.$('script[src="/docs.js"]');
            assert.ok(added && added.getAttribute('nonce') === 'n0nce' && added.hasAttribute('defer'), 'a head script is added with its attributes and the nonce');
            assert.strictEqual(b.$('meta[name="robots"]').getAttribute('content'), '', 'a meta without content clears it');
            assert.ok(b.$('meta[name="theme-color"]') && b.$('link[href="/docs.css"]'), 'new head elements are added');
            assert.strictEqual(document.activeElement.getAttribute('tabindex'), '-1', 'focus moves to the heading, keeping its tabindex');
            assert.strictEqual(b.$('div[data-lyn-announcer]').textContent, 'Docs', 'screen readers hear the new title');

            // A page without a heading; then the whole body swapped for a page without layouts
            await window.__lyn.navigate('/about');
            assert.strictEqual(b.$('p[class="about"]').textContent, 'No heading here');
            // (the heading that had the focus left with its page: as in a browser, the focus is back on the body)
            assert.strictEqual(document.activeElement, document.body, 'focus is not moved into a page without a heading');
            for (const tag of b.$$('script[data-lyn-runtime]')) tag.removeAttribute('nonce');
            await window.__lyn.navigate('/bare');
            assert.strictEqual(location.pathname, '/bare');
            assert.strictEqual(b.$$('div[class="site"]').length, 1);
            assert.strictEqual(ran[ran.length - 1], null, 'no nonce on the page, none on its scripts');

            // Fragments: scrolled to, or the top when there is no such element; the hash is kept after a redirect
            await window.__lyn.navigate('/docs#part');
            assert.strictEqual(location.hash, '#part');
            assert.strictEqual(scrolls[scrolls.length - 1], b.$('p[id="part"]'), 'the element the fragment names is scrolled into view');
            await window.__lyn.navigate('/docs#nowhere');
            assert.deepStrictEqual(scrolls[scrolls.length - 1], [0, 0]);

            // Options: replace the history entry; reload in full; another site; a listener that says no
            const entries = history.length;
            await window.__lyn.navigate('/', { replace: true });
            assert.strictEqual(history.length, entries, 'replace keeps the number of entries');
            assert.strictEqual(location.pathname, '/');
            await window.__lyn.navigate('/docs', { reload: true });
            await window.__lyn.navigate('/docs', { reload: true, replace: true });
            await window.__lyn.navigate('https://elsewhere.test/x');
            assert.deepStrictEqual(b.fullLoads, ['https://app.test/docs', 'https://app.test/docs', 'https://elsewhere.test/x']);
            const stop = (e) => e.preventDefault();
            document.addEventListener('lyn:navigate', stop);
            await window.__lyn.navigate('/about');
            assert.strictEqual(location.pathname, '/', 'a lyn:navigate listener can cancel');
            document.listeners.get('lyn:navigate').splice(0);

            // What can't be shown in place loads in full: a slot that isn't there, JSON, a failed request
            await window.__lyn.navigate('/noslot');
            await window.__lyn.navigate('/api');
            await window.__lyn.navigate('/gone');
            await window.__lyn.navigate('/untyped');
            assert.deepStrictEqual(b.fullLoads.slice(3), ['https://app.test/noslot', 'https://app.test/api', 'https://app.test/gone', 'https://app.test/untyped']);

            // A navigation started while another loads: the first is aborted
            const first = window.__lyn.navigate('/docs');
            const second = window.__lyn.navigate('/about');
            await Promise.all([first, second]);
            assert.strictEqual(location.pathname, '/about', 'the newer navigation wins');
            assert.strictEqual(document.documentElement.hasAttribute('data-lyn-loading'), false);

            // A shallow update while another navigation is in flight aborts the fetch and clears loading state
            const slow = window.__lyn.navigate('/docs');
            history.replaceState(null, '', '/about');
            await window.__lyn.navigate('/about?filter=1', { shallow: true, replace: true });
            await slow;
            assert.strictEqual(location.pathname + location.search, '/about?filter=1', 'shallow update supersedes in-flight fetch');
            assert.strictEqual(document.documentElement.hasAttribute('data-lyn-loading'), false);

            // Prefetching: hovering a link fetches its page once; a click then uses it
            let count = b.fetches.length;
            link('Docs').dispatchEvent({ type: 'mouseover' });
            link('Docs').dispatchEvent({ type: 'mouseout' });
            await settle(80);
            assert.strictEqual(b.fetches.length, count, 'leaving the link in time cancels it');
            link('Docs').dispatchEvent({ type: 'mouseover' });
            await settle(80);
            assert.strictEqual(b.fetches.length, count + 1, 'hovering fetches the page');
            link('Docs').dispatchEvent({ type: 'touchstart' });
            await settle(5);
            assert.strictEqual(b.fetches.length, count + 1, 'a fresh prefetch is not repeated');
            link('Quiet').dispatchEvent({ type: 'mouseover' });
            link('Mail').dispatchEvent({ type: 'touchstart' });
            document.dispatchEvent({ type: 'mouseover' });
            await settle(80);
            assert.strictEqual(b.fetches.length, count + 1, 'data-no-prefetch, links the browser keeps and the document are not prefetched');
            // Clicked, and another navigation starts before the prefetched page is shown: that one wins
            click(link('Docs'));
            await window.__lyn.navigate('/');
            await settle(5);
            assert.strictEqual(location.pathname, '/');
            assert.strictEqual(b.fetches.length, count + 2);

            // A prefetch older than ten seconds is fetched again; one that failed loads in full when clicked
            const now = Date.now;
            link('About').dispatchEvent({ type: 'touchstart' });
            await settle(5);
            Date.now = () => now() + 60000;
            link('About').dispatchEvent({ type: 'touchstart' });
            await settle(5);
            Date.now = now;
            assert.strictEqual(b.fetches.length, count + 4, 'a stale prefetch is fetched again');
            Date.now = () => now() + 120000;
            click(link('About'));
            await settle(20);
            Date.now = now;
            assert.strictEqual(location.pathname, '/about', 'a stale prefetch is not used');
            const missing = document.createElement('a');
            missing.setAttribute('href', '/missing');
            document.body.appendChild(missing);
            missing.dispatchEvent({ type: 'touchstart' });
            await settle(5);
            click(missing);
            await settle(20);
            assert.strictEqual(b.fullLoads[b.fullLoads.length - 1], 'https://app.test/missing');

            // Back to an entry left at the top of the page
            await window.__lyn.navigate('/docs');
            await window.__lyn.navigate('/about');
            history.back();
            await settle(20);
            assert.strictEqual(location.pathname, '/docs');
            assert.deepStrictEqual(scrolls[scrolls.length - 1], [0, 0]);

            // The history: an entry another script pushed (no state), and one for a #fragment of this page
            history.pushState(null, '', '/docs');
            history.pushState(null, '', '/');
            history.back();
            await settle(20);
            assert.strictEqual(document.title, 'Docs', 'going back to an entry without state shows its page');
            assert.deepStrictEqual(scrolls[scrolls.length - 1], [0, 0]);
            history.pushState(null, '', '/docs#part');
            const before = b.fetches.length;
            history.back();
            await settle(20);
            assert.strictEqual(b.fetches.length, before, 'only the fragment changed: nothing to fetch');
            await window.__lyn.navigate('/');
            assert.ok(history.state && history.state.lyn, 'leaving an entry without state saves its scroll position');

            // Runtime scripts that aren't Lyn's tags (bundled by the app): the components' code runs without a nonce
            for (const tag of b.$$('script[data-lyn-runtime]')) tag.removeAttribute('data-lyn-runtime');
            await window.__lyn.navigate('/docs');
            assert.strictEqual(ran[ran.length - 1], null);
            assert.deepStrictEqual(b.errors, []);
            JS, $pages);
        self::runNode($node, $script, 'navigation');
    }

    private const HOT_SITE = [
        'ui/Pages/Layout.lyn' => <<<'PHP'
            <?php
            namespace Hv\Ui\Pages;
            use Lyn\Page;
            function Layout(mixed $children = null): mixed
            {
                Page::head('<link rel="stylesheet" href="/site.css"><link rel="stylesheet" href="https://cdn.test/x.css"><link rel="stylesheet" href="http://[bad.css">');
                $open = state(false);
                return <div class="site"><a href="/about">About</a><button class="menu" onClick={() => $open = !$open}>{$open ? 'open' : 'closed'}</button>{$children}</div>;
            }
            PHP,
        'ui/Pages/Index.lyn' => <<<'PHP'
            <?php
            namespace Hv\Ui\Pages;
            function Counter(): mixed
            {
                $n = state(0);
                $kind = state('x');
                $ref = state(null);
                return <div class="counter">
                    <button class="inc" onClick={() => $n++}>Count {$n}</button>
                    <button class="kind" onClick={() => $kind = 'y'}>{$kind}</button>
                    <button class="grab" onClick={() => $ref = window}>{$ref ? 'held' : 'none'}</button>
                </div>;
            }
            function Extra(): mixed { $on = state(false); return <button class="extra" onClick={() => $on = !$on}>{$on ? 'on' : 'off'}</button>; }
            function Index(int $more = 0): mixed
            {
                return <main><h1>Hot {$more}</h1><Counter />{$more > 0 ? <Counter /> : ''}{$more > 1 ? <Extra /> : ''}</main>;
            }
            PHP,
        'ui/Pages/About.lyn' => <<<'PHP'
            <?php
            namespace Hv\Ui\Pages;
            function About(): mixed { return <h1>About</h1>; }
            PHP,
        'public/site.css' => 'body { color: black; }',
    ];

    /**
     * Hot reloading pushed over an event stream, then polled: islands keep the state that can be kept, error
     * pages show over the page, and only the stylesheets of this site reload.
     */
    private function hotReload(string $node): string
    {
        $project = $this->project(self::HOT_SITE, 'Hv\\Ui');
        $app = (new App($project))->hot($project->basePath() . '/public');
        $pages = [];
        foreach (['/', '/?more=1', '/?more=2', '/about'] as $uri) {
            $res = $app->handle('GET', $uri);
            Assert::same(200, $res->status, "{$uri} renders: {$res->body}");
            Assert::true(isset($res->headers['Server-Timing']), 'a hot page says where the time went');
            $pages[$uri] = ['status' => $res->status, 'headers' => $res->headers, 'body' => $res->body];
        }
        // The page edited: its counter's $kind starts as a number now
        $pages['/?more=2']['body'] = str_replace('&quot;kind&quot;:&quot;x&quot;', '&quot;kind&quot;:5', $pages['/?more=2']['body'], $count);
        if ($count === 0) {
            $pages['/?more=2']['body'] = str_replace('"kind":"x"', '"kind":5', $pages['/?more=2']['body'], $count);
        }
        Assert::true($count > 0, 'the state script holds $kind');
        $untimed = $pages['/?more=1'];
        unset($untimed['headers']['Server-Timing']);
        $pages['untimed'] = $untimed;
        $html = ['Content-Type' => 'text/html; charset=utf-8'];
        $pages['laravel-error'] = ['status' => 500, 'headers' => $html, 'body' => '<!DOCTYPE html><html><head><title>Undefined variable $x</title></head><body><p>Whoops</p></body></html>'];
        $pages['body-error'] = ['status' => 500, 'headers' => $html, 'body' => '<!DOCTYPE html><html><head><title>Lyn error</title></head><body>Fatal: out of memory</body></html>'];
        $pages['untitled-error'] = ['status' => 500, 'headers' => $html, 'body' => "<!DOCTYPE html><html><body><pre>Parse error\n\n\n\nline 3</pre></body></html>"];
        $pages['empty-error'] = ['status' => 500, 'headers' => $html, 'body' => '<!DOCTYPE html><html><head><title>Lyn error</title></head><body>  </body></html>'];
        $pages['json-error'] = ['status' => 500, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"error":"boom"}'];
        $pages['blade'] = ['status' => 200, 'headers' => $html, 'body' => '<!DOCTYPE html><html><head><title>Blade</title></head><body><p>A Blade view</p></body></html>'];

        $script = $this->scenario(<<<'JS'
            const variants = pages;
            const show = (key) => { pages['/'] = variants[key]; };
            window.__lyn.hmrInterval = 1e9;
            const hot = [];
            document.addEventListener('lyn:hot', (e) => hot.push(e.detail));
            const text = (sel) => b.$(sel) && b.$(sel).textContent;
            let es = FakeEventSource.all[0];
            assert.strictEqual(window.__lyn.hmrMode(), 'push');
            const push = (fp) => es.onmessage({ data: typeof fp === 'string' ? fp : JSON.stringify(fp) });
            const until = async (fn) => { for (let i = 0; i < 200 && !fn(); i++) await settle(5); assert.ok(fn()); };

            push('not json');
            es.readyState = 0;
            es.onerror(); // the dev server restarts: the page opens a new stream, at once when the tab gets the focus
            assert.strictEqual(window.__lyn.hmrMode(), 'push');
            window.dispatchEvent({ type: 'focus' });
            assert.strictEqual(FakeEventSource.all.length, 2);
            es = FakeEventSource.all[1];
            push({ code: 'a', css: 'a' });
            push({ code: 'a', css: 'a' });
            await settle(5);
            assert.strictEqual(hot.length, 0, 'nothing changed');

            // A navigation first, so the page has its screen reader announcer
            await window.__lyn.navigate('/about');
            await window.__lyn.navigate('/');
            assert.strictEqual(b.$$('div[data-lyn-announcer]').length, 1);
            b.$('button[class="menu"]').click();
            b.$('button[class="inc"]').click();
            b.$('button[class="kind"]').click();
            await settle();

            // Code and stylesheets changed together; the page now has a second counter and a new island
            show('/?more=2');
            push({ code: 'b', css: 'b', changed: ['ui/Pages/Index.lyn'], timing: { lag: 2.5 } });
            await until(() => hot.length === 1);
            assert.strictEqual(text('h1'), 'Hot 2');
            assert.strictEqual(text('button[class="inc"]'), 'Count 1', 'the counter keeps its count');
            assert.strictEqual(text('button[class="kind"]'), '5', 'state whose type changed starts from its new value');
            assert.strictEqual(b.$$('button[class="inc"]')[1].textContent, 'Count 0', 'a second counter starts afresh');
            assert.strictEqual(text('button[class="extra"]'), 'off', 'a new island starts afresh');
            assert.strictEqual(text('button[class="menu"]'), 'open');
            assert.strictEqual(b.$$('div[data-lyn-announcer]').length, 1, 'the announcer stays');
            assert.strictEqual(hot[0].timing.detect, 2.5, "the binary's part of the time");
            assert.ok(typeof hot[0].timing.compile === 'number' && typeof hot[0].timing.render === 'number', "and the server's");
            const links = b.$$('link[rel="stylesheet"]').map((l) => l.getAttribute('href'));
            assert.ok(/^\/site\.css\?lyn-hmr=\d+$/.test(links[0]), "this site's stylesheet reloads");
            assert.deepStrictEqual(links.slice(1), ['https://cdn.test/x.css', 'http://[bad.css'], 'others are left alone');

            // State that can't be copied (it holds the window) starts afresh; a server that doesn't time itself
            b.$('button[class="inc"]').click();
            b.$('button[class="grab"]').click();
            await settle();
            assert.strictEqual(text('button[class="grab"]'), 'held');
            show('untimed');
            push({ code: 'c', css: 'b' });
            await until(() => hot.length === 2);
            assert.strictEqual(text('button[class="inc"]'), 'Count 0');
            assert.deepStrictEqual([hot[1].timing.detect, hot[1].timing.compile, hot[1].timing.render], [null, null, null]);

            // Error pages: a framework's (its title), Lyn's without a <pre> (the body's text), an empty one, not HTML
            const overlay = () => text('div[data-lyn-hmr-overlay]').split('\n')[0];
            show('laravel-error');
            push({ code: 'd', css: 'b' });
            await until(() => b.$('div[data-lyn-hmr-overlay]'));
            assert.strictEqual(overlay(), 'Undefined variable $x');
            show('body-error');
            push({ code: 'e', css: 'b' });
            await until(() => overlay() === 'Fatal: out of memory');
            show('untitled-error');
            push({ code: 'e2', css: 'b' });
            await until(() => overlay() === 'Parse error');
            assert.ok(text('div[data-lyn-hmr-overlay]').startsWith('Parse error\n\nline 3'), 'blank lines are squeezed');
            show('empty-error');
            push({ code: 'f', css: 'b' });
            await until(() => overlay() === 'The server answered with an error');
            show('json-error');
            push({ code: 'g', css: 'b' });
            await until(() => overlay() === 'HTTP 500');
            assert.strictEqual(b.$$('div[data-lyn-hmr-overlay]').length, 1, 'one overlay');
            // The dev server is down: the page stays as it is
            delete pages['/'];
            push({ code: 'h', css: 'b' });
            await settle(20);
            assert.strictEqual(overlay(), 'HTTP 500');
            // A page Lyn didn't render as a whole (a Blade view) reloads
            show('blade');
            push({ code: 'i', css: 'b' });
            await until(() => b.fullLoads.length === 1);
            assert.deepStrictEqual(b.fullLoads, ['https://app.test/']);

            // The stream closes (no lyn-hmr): the page polls; the first poll fails while the server restarts
            show('/?more=1');
            delete pages['/_lyn/hmr'];
            delete window.__lyn.hmrInterval;
            es.readyState = 2;
            es.onerror();
            assert.strictEqual(window.__lyn.hmrMode(), 'poll');
            await settle(10);
            document.hidden = true; // the tab is in the background: the next ticks don't poll
            window.__lyn.hmrInterval = 1e9;
            es.onerror();
            assert.strictEqual(window.__lyn.hmrMode(), 'poll', 'a closed stream already replaced is left alone');
            pages['/_lyn/hmr'] = { status: 503, headers: {}, body: '' };
            assert.strictEqual(await window.__lyn.hmrCheck(), null, 'an error answer changes nothing');
            pages['/_lyn/hmr'] = { status: 200, headers: { 'Content-Type': 'application/json' }, body: '{"code":"j","css":"b"}' };
            assert.strictEqual(await window.__lyn.hmrCheck(), null, 'the first answer after the switch is recorded');
            pages['/_lyn/hmr'].body = '{"code":"k","css":"b"}';
            assert.strictEqual(await window.__lyn.hmrCheck(), 'code');
            assert.strictEqual(b.$('div[data-lyn-hmr-overlay]'), null, 'the overlay goes once the page renders');
            assert.strictEqual(text('h1'), 'Hot 1');
            assert.deepStrictEqual(b.errors, []);
            JS, $pages, true);
        self::runNode($node, $script, 'hot reload');
        return $project->basePath();
    }

    /** Hot reloading on a page without in-place navigation, with the runtime's scripts in <head>. */
    private function hotReloadWithoutSpa(string $node, string $dir): void
    {
        $project = $this->project(self::HOT_SITE, 'Hv\\Ui', $dir, 'ssr'); // the same components
        $app = (new App($project))->hot($project->basePath() . '/public');
        $pages = [];
        foreach (['/', '/?more=1'] as $uri) {
            $body = $app->handle('GET', $uri)->body;
            // The runtime's tags moved into <head>, as a layout might put them
            preg_match_all('#<script data-lyn-runtime[^>]*></script>\n#', $body, $tags);
            Assert::true(count($tags[0]) === 3, 'the core, nav and hmr: ' . $body);
            $body = str_replace('</head>', implode('', $tags[0]) . '</head>', str_replace($tags[0], '', $body));
            $pages[$uri] = ['status' => 200, 'headers' => ['Content-Type' => 'text/html'], 'body' => $body];
        }
        $pages['/_lyn/hmr'] = ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"code":"a","css":"a"}'];

        $script = $this->scenario(<<<'JS'
            assert.strictEqual(window.__lyn.hmrMode(), 'poll', 'no EventSource: the page polls');
            await settle(10);
            window.__lyn.hmrInterval = 1e9;
            await window.__lyn.navigate('/about');
            assert.deepStrictEqual(b.fullLoads, ['https://app.test/about'], 'without spa, navigating is a page load');
            b.$('button[class="inc"]').click();
            await settle();
            pages['/'] = pages['/?more=1'];
            pages['/_lyn/hmr'].body = '{"code":"b","css":"a"}';
            assert.strictEqual(await window.__lyn.hmrCheck(), 'code');
            assert.strictEqual(b.$('h1').textContent, 'Hot 1');
            assert.strictEqual(b.$('button[class="inc"]').textContent, 'Count 1');
            assert.strictEqual(b.$$('script[data-lyn-runtime]').length, 3);
            assert.deepStrictEqual(b.errors, []);
            JS, $pages);
        self::runNode($node, $script, 'hot reload without spa');
    }

    /**
     * Pages written the way other Lyn servers write them (doc-challenge C# DC-05, Perl DC-05): runtime modules as
     * <script src> files of their own, island state at the end of the <body> (outside the slot), and island ids that
     * start again on every page. The new page's modules load before its components run, and its islands start from
     * its own state, not from that of the page before's island with the same id. A component whose code throws
     * while it registers or hydrates is reported with its name, and the others still work (decision 2).
     */
    private function otherServers(string $node): void
    {
        $page = static fn (string $island, string $scripts, string $state): string => '<!DOCTYPE html><html><head>'
            . '<meta name="lyn-navigation" content="spa"><meta name="lyn-layouts" content=""><meta name="lyn-version" content="1"><title>T</title></head>'
            . '<body><a href="/">A</a> <a href="/b">B</a> <a href="/c">C</a><lyn-slot data-pe-slot="">' . $island . '</lyn-slot>'
            . '<script data-lyn-runtime src="/lyn.js"></script><script data-lyn-runtime src="/lyn.js?part=nav"></script>'
            . $scripts . $state . '</body></html>';
        $html = ['status' => 200, 'headers' => ['Content-Type' => 'text/html; charset=utf-8']];
        $pages = [
            '/' => $html + ['body' => $page(
                '<div data-pe-id="i1" data-pe-comp="A"><p>a</p></div>',
                '<script data-lyn-components>__lyn.register("A", { texts: {} });</script>',
                '<script type="application/json" data-pe-state="i1">{"state":{"count":1},"props":{}}</script>',
            )],
            '/b' => $html + ['body' => $page(
                '<div data-pe-id="i1" data-pe-comp="B"><p>b</p></div>',
                '<script src="/assets/context.js?v=1"></script><script data-lyn-components>__lyn.register("B", { texts: {}, context: {"cart": "cart"} });</script>',
                '<script type="application/json" data-pe-state="i1">{"state":{"items":["x","y"],"cart":[]},"props":{}}</script>',
            )],
            // Three islands; the first one's code throws while it registers, the second one's while it hydrates
            '/c' => $html + ['body' => $page(
                '<div data-pe-id="i1" data-pe-comp="Bad"><p>bad</p></div><div data-pe-id="i2" data-pe-comp="Worse"><p>worse</p></div>'
                . '<div data-pe-id="i3" data-pe-comp="Good"><button>0</button></div>',
                '<script data-lyn-components>'
                . '__lyn.guard("Bad", () => { __pe.fn.badHelper = null; __pe.fn.badHelper(); __lyn.register("Bad", {}); });'
                . '__lyn.guard("Worse", () => { __lyn.register("Worse", { get events() { throw new Error("worse"); } }); });'
                . '__lyn.guard("Good", () => { __lyn.register("Good", { events: [{ el: 0, event: "click", fn: (s) => { s.n++; } }], texts: {} }); });'
                . '</script>',
                '<script type="application/json" data-pe-state="i1">{"state":{},"props":{}}</script>'
                . '<script type="application/json" data-pe-state="i2">{"state":{},"props":{}}</script>'
                . '<script type="application/json" data-pe-state="i3">{"state":{"n":0},"props":{}}</script>',
            )],
        ];
        $pages['/c']['body'] = str_replace('<button>0</button>', '<button data-pe-e="0">0</button>', $pages['/c']['body']);
        $context = json_encode(dirname(\Lyn\Runtime\BrowserRuntime::path()) . '/context.js');
        $script = $this->scenario(<<<JS
            const loaded = [];
            __lyn.loadScript = (src) => { loaded.push(new URL(src).pathname); require({$context}); };
            assert.strictEqual(b.\$('[data-pe-comp="A"]').__peState.count, 1);
            link('B').dispatchEvent({ type: 'click' });
            await settle(30);
            assert.deepStrictEqual(b.fullLoads, [], 'swapped in place');
            assert.deepStrictEqual(loaded, ['/assets/context.js'], "the new page's runtime module is loaded");
            assert.deepStrictEqual(b.errors.map((e) => String(e.error)), [], 'nothing is missing');
            const island = b.\$('[data-pe-comp="B"]');
            assert.deepStrictEqual(JSON.parse(__pe.php.json(island.__peState.items)), ['x', 'y'], "the new island starts from its own state");
            assert.strictEqual(island.__peState.count, undefined, "not from the state of the page before's island i1");
            assert.strictEqual(b.\$\$('script[data-pe-state="i1"]').length, 1, 'one state for each island id');
            // Back and forth: the module is loaded once
            link('A').dispatchEvent({ type: 'click' });
            await settle(30);
            assert.strictEqual(b.\$('[data-pe-comp="A"]').__peState.count, 1);
            link('B').dispatchEvent({ type: 'click' });
            await settle(30);
            assert.deepStrictEqual(loaded, ['/assets/context.js']);
            // One broken island never takes down the others
            link('C').dispatchEvent({ type: 'click' });
            await settle(30);
            const named = b.errors.map((e) => e.component + ': ' + e.where);
            assert.deepStrictEqual(named, ['Bad: registering', 'Worse: hydrating'], 'each failure is reported with its component');
            const good = b.\$('[data-pe-comp="Good"]');
            good.querySelector('button').dispatchEvent({ type: 'click' });
            assert.strictEqual(good.__peState.n, 1, 'the island after them works');
            JS, $pages);
        self::runNode($node, $script, 'other servers');
    }

    /**
     * A page whose components' code is three scripts (as while debugging), the middle one broken: after a navigation
     * and after a hot reload, the scripts after it still run, so the islands after it work (decision 2). The broken
     * one is reported once, with its component when its script names one. Navigation runs the scripts through
     * lyn.evalScript, then as a browser runs an added <script> (its error goes to the window's "error" event).
     */
    private function brokenScripts(string $node): void
    {
        $html = ['status' => 200, 'headers' => ['Content-Type' => 'text/html; charset=utf-8']];
        $page = static function (string $head, string $runtime, string $islands, string $scripts, string $state): string {
            return '<!DOCTYPE html><html><head><meta name="lyn-navigation" content="spa"><meta name="lyn-layouts" content="">'
                . '<meta name="lyn-version" content="1">' . $head . '<title>T</title></head>'
                . '<body><a href="/">Home</a> <a href="/eval">Eval</a> <a href="/browser">Browser</a>'
                . '<lyn-slot data-pe-slot="">' . $islands . '</lyn-slot>' . $runtime . $scripts . $state . '</body></html>';
        };
        // Islands First, Broken and Third (their names ending in $suffix); Broken's script throws ($broken)
        $three = static function (string $suffix, string $broken): array {
            $islands = '';
            $scripts = '';
            $state = '';
            foreach (['First', 'Broken', 'Third'] as $i => $name) {
                $id = 'i' . ($i + 1);
                $islands .= '<div data-pe-id="' . $id . '" data-pe-comp="' . $name . $suffix . '"><button data-pe-e="0">0</button></div>';
                $scripts .= '<script data-lyn-components>' . ($name === 'Broken' ? $broken
                    : '__lyn.guard("' . $name . $suffix . '", () => { __lyn.register("' . $name . $suffix
                        . '", { events: [{ el: 0, event: "click", fn: (s) => { s.n++; } }], texts: {} }); });') . '</script>';
                $state .= '<script type="application/json" data-pe-state="' . $id . '">{"state":{"n":0},"props":{}}</script>';
            }
            return [$islands, $scripts, $state];
        };
        $nav = '<script data-lyn-runtime src="/lyn.js"></script><script data-lyn-runtime src="/lyn.js?part=nav"></script>';
        // A component's code that doesn't parse (it never gets to lyn.guard(), which would catch a throw inside it)
        $syntaxError = static fn (string $suffix): string => '__lyn.guard("Broken' . $suffix . '", () => { __lyn.register("Broken' . $suffix . '", { ) });';
        $pages = [
            '/' => $html + ['body' => $page('', $nav, '<p>home</p>', '', '')],
            '/eval' => $html + ['body' => $page('', $nav, ...$three('E', $syntaxError('E')))],
            '/browser' => $html + ['body' => $page('', $nav, ...$three('B', $syntaxError('B')))],
        ];
        $script = $this->scenario(<<<'JS'
            const island = (comp) => b.$('[data-pe-comp="' + comp + '"]');
            const works = (comp) => {
              const el = island(comp);
              el.querySelector('button').dispatchEvent({ type: 'click' });
              return !!el.__peState && el.__peState.n === 1;
            };
            const failures = () => b.errors.map((e) => e.component + ': ' + e.where + ': ' + e.error.name);

            // Through lyn.evalScript (the fake browser's eval)
            link('Eval').dispatchEvent({ type: 'click' });
            await settle(30);
            assert.deepStrictEqual(b.fullLoads, [], 'swapped in place');
            assert.strictEqual(location.pathname, '/eval');
            assert.deepStrictEqual(failures(), ['BrokenE: navigating: SyntaxError'], 'the broken script is reported once, with its component');
            assert.ok(works('FirstE'), 'the island before it works');
            assert.ok(works('ThirdE'), 'the island after it works');
            assert.strictEqual(island('BrokenE').__peState, undefined, 'the broken one stays static');

            // As a browser runs an added <script>: its error isn't thrown to the code that added it, but fired on the window
            window.__lyn.evalScript = null;
            const windowListeners = new Map();
            const addEventListener = global.addEventListener;
            global.addEventListener = (type, fn) => {
              if (type === 'error') windowListeners.set(fn, true);
              else addEventListener(type, fn);
            };
            global.removeEventListener = (type, fn) => { if (type === 'error') windowListeners.delete(fn); };
            const appendChild = document.body.appendChild;
            const prevented = [];
            document.body.appendChild = function (node) {
              const out = appendChild.call(this, node);
              if (node.tagName === 'SCRIPT' && !node.hasAttribute('type')) { // (not the islands' state)
                try {
                  (0, eval)(node.textContent);
                } catch (error) {
                  const event = { type: 'error', error, message: String(error), defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
                  for (const fn of [...windowListeners.keys()]) fn(event);
                  prevented.push(event.defaultPrevented);
                }
              }
              return out;
            };
            b.errors.length = 0;
            link('Browser').dispatchEvent({ type: 'click' });
            await settle(30);
            assert.strictEqual(location.pathname, '/browser');
            assert.deepStrictEqual(failures(), ['BrokenB: navigating: SyntaxError'], 'reported once, from the error event');
            assert.deepStrictEqual(prevented, [true], 'and not also left to the browser as uncaught');
            assert.strictEqual(windowListeners.size, 0, 'the listener is gone once the script ran');
            assert.ok(works('FirstB'), 'the island before it works');
            assert.ok(works('ThirdB'), 'the island after it works');
            // An error event without an error (a script from elsewhere, its details hidden) is reported too
            document.body.appendChild = function (node) {
              const out = appendChild.call(this, node);
              if (node.tagName === 'SCRIPT' && !node.hasAttribute('type')) {
                for (const fn of [...windowListeners.keys()]) fn({ type: 'error', message: 'Script error.' });
              }
              return out;
            };
            b.errors.length = 0;
            link('Eval').dispatchEvent({ type: 'click' });
            await settle(30);
            assert.deepStrictEqual(b.errors.map((e) => e.component + ': ' + e.error.message), ['FirstE: Script error.', 'BrokenE: Script error.', 'ThirdE: Script error.']);
            JS, $pages);
        self::runNode($node, $script, 'broken scripts');

        // Hot reloading: the edited page's code has a script that throws, ahead of a new island's
        $hmr = '<meta name="lyn-hmr" content="/_lyn/hmr">';
        $runtime = $nav . '<script data-lyn-runtime src="/lyn.js?part=hmr"></script>';
        $throws = 'window.__brokenRuns = (window.__brokenRuns || 0) + 1; throw new Error("broken");';
        $pages = [
            '/' => $html + ['body' => $page($hmr, $runtime, ...$three('H', '/* fine for now */'))],
            'edited' => $html + ['body' => $page($hmr, $runtime, ...$three('Hot', $throws))],
            '/_lyn/hmr' => ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"code":"a","css":"a"}'],
        ];
        $script = $this->scenario(<<<'JS'
            assert.strictEqual(window.__lyn.hmrMode(), 'poll');
            await settle(10);
            window.__lyn.hmrInterval = 1e9;
            assert.deepStrictEqual(b.errors, []);
            pages['/'] = pages['edited'];
            pages['/_lyn/hmr'].body = '{"code":"b","css":"a"}';
            assert.strictEqual(await window.__lyn.hmrCheck(), 'code');
            assert.strictEqual(window.__brokenRuns, 1);
            assert.deepStrictEqual(b.errors.map((e) => e.component + ': ' + e.where + ': ' + e.error.message), ['null: hot reload: broken'], 'reported once');
            for (const comp of ['FirstHot', 'ThirdHot']) {
              const el = b.$('[data-pe-comp="' + comp + '"]');
              el.querySelector('button').dispatchEvent({ type: 'click' });
              assert.strictEqual(el.__peState && el.__peState.n, 1, comp + ' works');
            }
            assert.strictEqual(b.$('[data-pe-comp="BrokenHot"]').__peState, undefined);
            JS, $pages);
        self::runNode($node, $script, 'broken scripts, hot reload');
    }

    /** A Node script showing $pages['/'] in the fake browser, then running $body (with await) on it. */
    private function scenario(string $body, array $pages, bool $eventSource = false): string
    {
        $dir = $this->tempDir();
        file_put_contents("{$dir}/pages.json", json_encode($pages));
        $browser = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-browser.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $pagesJson = json_encode("{$dir}/pages.json");
        $eventSourceJs = $eventSource ? 'true' : 'false';
        return <<<JS
            const assert = require('assert');
            const { installBrowser, settle } = require({$browser});
            const pages = JSON.parse(require('fs').readFileSync({$pagesJson}, 'utf8'));
            const b = installBrowser(pages, '/');
            console.error = () => {};
            // What the lyn-hmr binary's stream looks like to the page
            class FakeEventSource {
              constructor(url) { this.url = url; this.readyState = 1; FakeEventSource.all.push(this); }
              close() { this.readyState = 2; }
            }
            FakeEventSource.all = [];
            if ({$eventSourceJs}) global.EventSource = FakeEventSource;
            b.start({$runtime});
            const link = (text) => b.\$\$('a[href]').find((a) => a.textContent === text);
            (async () => {
            {$body}
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
    }

    private function runNode(string $node, string $script, string $what): void
    {
        $file = $this->tempDir() . '/scenario.js';
        file_put_contents($file, $script);
        exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "the {$what} scenario failed:\n" . implode("\n", $out));
        Assert::same(['ok'], $out, "the {$what} scenario ran to the end");
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $page
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function withNonce(array $page, string $nonce): array
    {
        $page['body'] = str_replace('<script data-lyn-runtime', '<script data-lyn-runtime nonce="' . $nonce . '"', $page['body']);
        return $page;
    }

    /** @param array<string, string> $files */
    private function project(array $files, string $namespace = 'Nv\\Ui', ?string $dir = null, string $navigation = 'spa'): Project
    {
        $dir ??= $this->tempDir();
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname("{$dir}/{$path}"))) {
                mkdir(dirname("{$dir}/{$path}"), 0777, true);
            }
            file_put_contents("{$dir}/{$path}", $contents);
        }
        return new Project(["{$dir}/ui" => $namespace], "{$dir}/cache", $dir, null, null, $navigation);
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_nav_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $this->dirs[] = $dir;
        return (string) realpath($dir);
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

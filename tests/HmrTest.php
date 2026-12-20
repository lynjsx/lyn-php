<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Runtime\Loader;

/**
 * Hot reloading: the fingerprint endpoint, and a browser (Node) that keeps island state while the files it
 * shows are edited, broken, fixed and restyled.
 */
final class HmrTest
{
    private const LAYOUT = <<<'PHP'
        <?php
        namespace Hm\Ui\Pages;
        use Lyn\Page;
        function Layout(mixed $children = null): mixed
        {
            Page::head('<link rel="stylesheet" href="/site.css">');
            $open = state(false);
            return <div class="site"><button class="menu" onClick={() => $open = !$open}>{$open ? 'open' : 'closed'}</button>{$children}</div>;
        }
        PHP;

    private const V1 = <<<'PHP'
        <?php
        namespace Hm\Ui\Pages;
        function Index(): mixed
        {
            $n = state(0);
            $mode = state('list');
            return <main>
                <h1>Version one</h1>
                <button class="inc" onClick={() => $n++}>Count: {$n}</button>
                <button class="mode" onClick={() => $mode = 'cards'}>{$mode}</button>
            </main>;
        }
        PHP;

    private const V2 = <<<'PHP'
        <?php
        namespace Hm\Ui\Pages;
        function Index(): mixed
        {
            $n = state(0);
            $mode = state(['grid']);
            $added = state('new');
            return <main>
                <h1>Version two</h1>
                <button class="inc" onClick={() => $n++}>Clicks: {$n}</button>
                <button class="mode" onClick={() => $mode = ['cards']}>{implode(',', $mode)}</button>
                <p class="added">{$added}</p>
            </main>;
        }
        PHP;

    private string $dir = '';

    public function run(): void
    {
        $this->dir = sys_get_temp_dir() . '/lyn_hmr_' . bin2hex(random_bytes(5));
        try {
            $this->write('ui/Pages/Layout.lyn', self::LAYOUT, 0);
            $this->write('ui/Pages/Index.lyn', self::V1, 0);
            $this->write('public/site.css', 'body { color: black; }', 0);
            $this->dir = (string) realpath($this->dir);
            $stages = [];
            $stages[] = $this->stage();
            $page = $stages[0]['/']['body'];
            Assert::contains('<meta name="lyn-hmr" content="/_lyn/hmr">', $page);
            Assert::contains('window.__lyn.hot("/_lyn/hmr")', $page);
            $fp = static fn (array $stage): array => json_decode($stage['/_lyn/hmr']['body'], true);
            Assert::same($fp($stages[0]), $fp($this->stage(false)), 'the fingerprint is stable while nothing changes');

            $this->write('ui/Pages/Index.lyn', self::V2, 5);
            // The layout now shows trusted HTML that holds what looks like an Index island, ahead of the real one:
            // it isn't an island, so it mustn't take the real one's place when state is carried over
            $this->write('ui/Pages/Layout.lyn', str_replace(
                '{$children}',
                '<div class="cms" html={\'<div data-pe-id="pe-90" data-pe-comp="Hm\\\\Ui\\\\Pages\\\\Index">cms</div>\'}></div>{$children}',
                self::LAYOUT,
            ), 5);
            $stages[] = $this->stage();
            Assert::true($fp($stages[1])['code'] !== $fp($stages[0])['code'], 'editing a .lyn file changes the code fingerprint');
            Assert::same($fp($stages[0])['css'], $fp($stages[1])['css']);

            $this->write('ui/Pages/Index.lyn', str_replace('<h1>Version two</h1>', '<h1>Version two</h2>', self::V2), 10);
            $stages[] = $this->stage();
            Assert::same(500, $stages[2]['/']['status'], 'a broken file fails to render');

            $this->write('ui/Pages/Index.lyn', str_replace('Version two', 'Version three', self::V2), 15);
            $stages[] = $this->stage();

            $this->write('public/site.css', 'body { color: navy; }', 20);
            $stages[] = $this->stage();
            Assert::same($fp($stages[3])['code'], $fp($stages[4])['code'], 'a stylesheet change leaves the code fingerprint alone');
            Assert::true($fp($stages[3])['css'] !== $fp($stages[4])['css']);

            $this->browser($stages);
            $this->browser($stages, push: true);
        } finally {
            Loader::use(null);
            self::rmdir($this->dir);
        }
    }

    /**
     * Renders the page and the fingerprint in a new PHP process, as a request to the dev server would: a
     * process can't redefine a component it has already loaded.
     *
     * @return array<string, array{status: int, headers: array<string, string>, body: string}>
     */
    private function stage(bool $page = true): array
    {
        $autoloader = var_export(dirname(__DIR__) . '/src/Autoloader.php', true);
        $dir = var_export($this->dir, true);
        $uris = var_export($page ? ['/', '/_lyn/hmr'] : ['/_lyn/hmr'], true);
        file_put_contents($this->dir . '/stage.php', <<<PHP
            <?php
            require {$autoloader};
            \\Lyn\\Autoloader::register();
            \$app = (new \\Lyn\\Http\\App(new \\Lyn\\Project([{$dir} . '/ui' => 'Hm\\\\Ui'], {$dir} . '/cache', {$dir})))->hot({$dir} . '/public');
            \$out = [];
            foreach ({$uris} as \$uri) {
                try {
                    \$r = \$app->handle('GET', \$uri);
                    \$out[\$uri] = ['status' => \$r->status, 'headers' => \$r->headers, 'body' => \$r->body];
                } catch (\\Throwable \$e) {
                    // what `lyn serve` shows for an error
                    \$out[\$uri] = ['status' => 500, 'headers' => ['Content-Type' => 'text/html'], 'body' => '<!DOCTYPE html><title>Lyn error</title><pre>Compile error: ' . htmlspecialchars(\$e->getMessage()) . '</pre>'];
                }
            }
            echo json_encode(\$out);
            PHP);
        $json = shell_exec(Assert::phpCommand() . ' ' . escapeshellarg($this->dir . '/stage.php'));
        $out = json_decode((string) $json, true);
        Assert::true(is_array($out), 'rendering a stage failed: ' . $json);
        return $out;
    }

    /** @param list<array<string, mixed>> $stages */
    private function browser(array $stages, bool $push = false): void
    {
        $node = trim((string) shell_exec('which node 2>/dev/null'));
        if ($node === '') {
            echo "  (hot reload browser scenario skipped: node not found)\n";
            return;
        }
        file_put_contents($this->dir . '/stages.json', json_encode($stages));
        $browser = var_export(dirname(__DIR__) . '/src/Testing/js/fake-browser.js', true);
        $runtime = var_export(\Lyn\Runtime\BrowserRuntime::path(), true);
        $stagesJson = var_export($this->dir . '/stages.json', true);
        $script = $push ? $this->pushScenario($browser, $runtime, $stagesJson) : <<<JS
            const assert = require('assert');
            const { installBrowser, settle } = require({$browser});
            const stages = JSON.parse(require('fs').readFileSync({$stagesJson}, 'utf8'));
            const pages = Object.assign({}, stages[0]);
            const b = installBrowser(pages, '/');
            console.error = () => {};
            b.start({$runtime});
            window.__lyn.hmrInterval = 1e9;
            const hot = [];
            document.addEventListener('lyn:hot', (e) => hot.push(e.detail));
            const text = (sel) => b.\$(sel) && b.\$(sel).textContent;

            (async () => {
              await settle(10); // the first poll records the fingerprint
              b.\$('button[class="menu"]').click();
              for (let i = 0; i < 3; i++) b.\$('button[class="inc"]').click();
              b.\$('button[class="mode"]').click();
              await settle();
              assert.strictEqual(text('button[class="inc"]'), 'Count: 3');
              window.scrollTo(0, 120);

              // Edit the page
              Object.assign(pages, stages[1]);
              assert.strictEqual(await window.__lyn.hmrCheck(), 'code');
              await settle();
              assert.strictEqual(text('h1'), 'Version two', 'the new markup is shown');
              assert.strictEqual(text('button[class="inc"]'), 'Clicks: 3', 'the island keeps its state');
              assert.strictEqual(text('button[class="menu"]'), 'open', 'and so does the layout\\'s');
              assert.strictEqual(text('button[class="mode"]'), 'grid', 'state whose type changed starts from its new initial value');
              assert.strictEqual(text('p[class="added"]'), 'new', 'new state starts from its initial value');
              assert.deepStrictEqual([scrollX, scrollY], [0, 120], 'the scroll position stays');
              b.\$('button[class="inc"]').click();
              await settle();
              assert.strictEqual(text('button[class="inc"]'), 'Clicks: 4', 'the new handlers work');
              assert.strictEqual(b.\$\$('[data-pe-id]').length, 3, 'the old islands are gone (2, and the marker inside html= content)');
              assert.strictEqual(b.\$\$('script[data-lyn-runtime]').length, 3, 'the runtime (core, nav, hmr) is not loaded twice');

              // Break it
              Object.assign(pages, stages[2]);
              assert.strictEqual(await window.__lyn.hmrCheck(), 'code');
              const overlay = b.\$('div[data-lyn-hmr-overlay]');
              assert.ok(overlay && overlay.textContent.indexOf('Compile error') === 0, 'the error is shown over the page');
              assert.strictEqual(text('h1'), 'Version two', 'the page stays as it was');

              // Fix it
              Object.assign(pages, stages[3]);
              await window.__lyn.hmrCheck();
              await settle();
              assert.strictEqual(b.\$('div[data-lyn-hmr-overlay]'), null, 'the overlay goes away');
              assert.strictEqual(text('h1'), 'Version three');
              assert.strictEqual(text('button[class="inc"]'), 'Clicks: 4');

              // Restyle it
              Object.assign(pages, stages[4]);
              assert.strictEqual(await window.__lyn.hmrCheck(), 'css');
              assert.ok(/^\/site\.css\?lyn-hmr=\d+$/.test(b.\$('link[rel="stylesheet"]').getAttribute('href')), 'stylesheets reload');
              assert.strictEqual(text('h1'), 'Version three');

              assert.strictEqual(hot.length, 2);
              assert.deepStrictEqual(b.fullLoads, [], 'no full page loads');
              assert.deepStrictEqual(b.errors, []);
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
        file_put_contents($this->dir . '/scenario.js', $script);
        exec(escapeshellarg($node) . ' ' . escapeshellarg($this->dir . '/scenario.js') . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "hot reload scenario failed:\n" . implode("\n", $out));
        Assert::same(['ok'], $out);
    }

    /**
     * The same edits pushed over an event stream (what the lyn-hmr binary sends), then the stream closing at
     * once, as on a server without the binary: the page falls back to polling.
     */
    private function pushScenario(string $browser, string $runtime, string $stagesJson): string
    {
        return <<<JS
            const assert = require('assert');
            const { installBrowser, settle } = require({$browser});
            const stages = JSON.parse(require('fs').readFileSync({$stagesJson}, 'utf8'));
            const pages = Object.assign({}, stages[0]);
            const b = installBrowser(pages, '/');
            console.error = () => {};
            class FakeEventSource {
              constructor(url) { this.url = url; this.readyState = 1; this.listeners = {}; FakeEventSource.all.push(this); }
              addEventListener(type, fn) { this.listeners[type] = fn; }
              push(stage, changed) {
                const fp = JSON.parse(stage['/_lyn/hmr'].body);
                if (changed) fp.changed = changed;
                this.onmessage({ data: JSON.stringify(fp) });
              }
              close() { this.readyState = 2; }
            }
            FakeEventSource.all = [];
            global.EventSource = FakeEventSource;
            b.start({$runtime});
            window.__lyn.hmrInterval = 1e9;
            const hot = [];
            document.addEventListener('lyn:hot', (e) => hot.push(e.detail));
            const text = (sel) => b.\$(sel) && b.\$(sel).textContent;

            (async () => {
              assert.strictEqual(FakeEventSource.all.length, 1, 'the page opens one stream');
              let es = FakeEventSource.all[0];
              assert.strictEqual(es.url, '/_lyn/hmr');
              assert.strictEqual(window.__lyn.hmrMode(), 'push');
              es.push(stages[0]); // sent when the stream opens
              for (let i = 0; i < 2; i++) b.\$('button[class="inc"]').click();
              await settle();

              Object.assign(pages, stages[1]);
              es.push(stages[1], ['ui/Pages/Index.lyn']);
              await settle();
              assert.strictEqual(text('h1'), 'Version two', 'a pushed change updates the page');
              assert.strictEqual(text('button[class="inc"]'), 'Clicks: 2', 'keeping its state');
              const { timing, ...detail } = hot[0];
              assert.deepStrictEqual(detail, { url: 'https://app.test/', mode: 'push', changed: ['ui/Pages/Index.lyn'] });
              assert.deepStrictEqual(Object.keys(timing), ['detect', 'fetch', 'compile', 'render', 'parse', 'swap', 'hydrate', 'total'], 'the event says where the time went');
              assert.ok(timing.total >= timing.fetch && timing.fetch >= 0);

              // Two saves in quick succession: the second waits for the first update, and wins
              Object.assign(pages, stages[2]);
              es.push(stages[2]);
              Object.assign(pages, stages[3]);
              es.push(stages[3]);
              for (let i = 0; i < 300 && text('h1') !== 'Version three'; i++) await settle(10);
              assert.strictEqual(text('h1'), 'Version three');
              assert.strictEqual(b.\$('div[data-lyn-hmr-overlay]'), null);
              assert.strictEqual(text('button[class="inc"]'), 'Clicks: 2');

              // The stream drops (the server restarts, or was stopped): the page closes it, so the browser doesn't
              // ask every second, and opens a new one later, or at once when the tab gets the focus
              es.readyState = 0;
              es.onerror();
              assert.strictEqual(es.readyState, 2, 'the page closes the dropped stream');
              assert.strictEqual(FakeEventSource.all.length, 1, 'and waits before it opens another');
              assert.strictEqual(window.__lyn.hmrMode(), 'push');
              window.dispatchEvent({ type: 'focus' });
              assert.strictEqual(FakeEventSource.all.length, 2, 'focus reconnects at once');
              es = FakeEventSource.all[1];
              // A server without the binary answers with a "poll" event (an older one with JSON, which closes the
              // stream: onerror, the same way): the page closes the stream and polls instead
              es.readyState = 1;
              es.listeners.poll({ data: stages[0]['/_lyn/hmr'].body });
              assert.strictEqual(es.readyState, 2, 'the page closes the stream');
              assert.strictEqual(window.__lyn.hmrMode(), 'poll');
              await settle(10);
              Object.assign(pages, stages[4]);
              assert.strictEqual(await window.__lyn.hmrCheck(), 'css', 'polling picks up the next change');
              assert.strictEqual(FakeEventSource.all.length, 2);
              assert.deepStrictEqual(b.fullLoads, []);
              assert.deepStrictEqual(b.errors, []);
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
    }

    private function write(string $path, string $contents, int $age): void
    {
        $file = $this->dir . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $contents);
        touch($file, time() + $age); // a later mtime, as a save a few seconds later would give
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

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Http\App;
use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Html;
use Lyn\Runtime\Loader;

/**
 * Round 2 of the hardening (feedback/hardening-round2.md), the part in the browser runtime (runtime/*.js) that the
 * other ports copy: what navigation swaps in and runs, and what HTML shown with html={...} can reach. Run in Node.
 */
final class HardeningRound2RuntimeTest
{
    private const SOURCE = <<<'PHP'
<?php
namespace App\Hr2;
function Notes(): mixed
{
    $rows = state([['id' => 1, 'body' => '<b class="x">note</b><form class="f"><input name="closest"></form>'], ['id' => 2, 'body' => '<i>two</i>']]);
    $log = state([]);
    return <div>
        <ul>{array_map(fn($r) => <li key={$r['id']}>{$r['body'] !== '' ? <div class="body" html={$r['body']}></div> : null}<button onClick={() => $log[] = 'deleted ' . $r['id']}>Delete</button></li>, $rows)}</ul>
        <p class="log">{implode('|', $log)}</p>
    </div>;
}
function Counter(string $bio = ''): mixed
{
    $n = state(0);
    return <div><section class="bio" html={$bio}></section><button class="inc" onClick={() => $n++}>{$n}</button></div>;
}
PHP;

    /**
     * A browser's own Element.prototype.closest and Node.prototype.parentElement, which the name of a form control
     * doesn't get in the way of: real says where a form sits whose parentNode a scenario replaced.
     */
    private const NATIVE = <<<'JS'
        const real = new Map();
        const up = (el) => { const p = real.has(el) ? real.get(el) : el.parentNode; return p && p.nodeType === 1 ? p : null; };
        Object.defineProperty(Node.prototype, 'parentElement', { configurable: true, get() { return up(this); } });
        global.Element = class Element {
          closest(selector) {
            for (let el = this; el; el = up(el)) if (el.matches(selector)) return el;
            return null;
          }
        };
        JS;

    private string $node = '';

    public function run(): void
    {
        $this->urlsInObjectData();
        $this->node = Os::node();
        if ($this->node === '') {
            echo "  (HardeningRound2RuntimeTest skipped: node not found)\n";
            return;
        }
        try {
            $this->htmlContentCannotReachRowHandlers();
            $this->clobberingFormsLeaveIslandsAlone();
            $this->elementsAreTheComponentsAgainWithoutHtml();
            $this->clobberedZIndexState();
            $this->navigationSwapsInOnlyPages();
        } finally {
            Loader::use(null);
        }
    }

    /** <object data="javascript:..."> is a URL attribute like src, on the server as in the browser. */
    private function urlsInObjectData(): void
    {
        Assert::same(' data="about:blank"', Html::attribute('data', "java\tscript:alert(1)"));
        Assert::same(' data="/files/a.pdf"', Html::attribute('data', '/files/a.pdf'));
        Assert::same(' data-id="javascript:x"', Html::attribute('data-id', 'javascript:x'));
    }

    /** data-pe-re in html={...} content (sanitizers keep data-*) must not run the row's own handlers. */
    private function htmlContentCannotReachRowHandlers(): void
    {
        $this->island('Notes', [], <<<'JS'
            S.rows = [{ id: 3, body: '<b class="x">note</b><form class="f"><input name="parentElement"></form><div data-pe-html=""><u>nested</u></div>' }];
            await settle();
            const button = $$('button')[0];
            assert.ok(/^click:/.test(button.getAttribute('data-pe-re')), 'rows share one listener, which data-pe-re steers');
            const planted = $$('b')[0];
            planted.setAttribute('data-pe-re', button.getAttribute('data-pe-re'));
            planted.click();
            await settle();
            assert.deepStrictEqual(S.log.slice(), [], 'a click in the note runs no handler of the row');
            const nested = $$('u')[0];
            nested.setAttribute('data-pe-re', button.getAttribute('data-pe-re'));
            nested.parentNode.setAttribute('data-pe-re', button.getAttribute('data-pe-re'));
            nested.click();
            await settle();
            assert.deepStrictEqual(S.log.slice(), [], 'nor when the note brings a data-pe-html of its own');
            button.click();
            await settle();
            assert.deepStrictEqual(S.log.slice(), ['deleted 3'], 'the real button still works');
            assert.strictEqual(errors.length, 0);
            // <form><input name="parentNode">: the form answers with its input, and a walk up by that property never ends
            const form = $$('form')[0];
            const input = form.querySelector('input');
            const ul = $('ul');
            real.set(form, form.parentNode);
            form.parentNode = input;
            for (const fn of ul.listeners.get('click')) fn({ type: 'click', target: input, currentTarget: ul });
            assert.strictEqual(S.log.length, 1);
            assert.strictEqual(errors.length, 0);
            JS, self::NATIVE);
    }

    /** <form data-pe-id><input name="getAttribute"></form> in html={...} used to stop every island of the page. */
    private function clobberingFormsLeaveIslandsAlone(): void
    {
        $this->island('Counter', ['bio' => '<form data-pe-id="x" data-pe-comp="y"><input name="getAttribute"><i data-pe-e="9"></i><!--c--></form>'
            . '<form data-pe-e="8"><input name="closest"></form>'], <<<'JS'
            $('button').click();
            await settle();
            assert.strictEqual($('button').textContent, '1', 'the island around it hydrated');
            assert.strictEqual(errors.length, 0);
            JS, <<<'JS'
            for (const form of $$('form')) for (const input of form.querySelectorAll('input')) form[input.getAttribute('name')] = input;
            // Before the island in document order, as a comment shown above it
            const holder = document.createElement('div');
            holder.setAttribute('data-pe-html', '');
            document.body.insertBefore(holder, document.body.childNodes[0]);
            holder.appendChild($$('form')[0]);
            JS . "\n" . self::NATIVE);
    }

    /** An element that showed html={...} and now has children: the components in it start. */
    private function elementsAreTheComponentsAgainWithoutHtml(): void
    {
        $this->island('Notes', [], <<<'JS'
            const host = document.createElement('main');
            host.innerHTML = '<!--a--><!--b-->';
            document.body.appendChild(host);
            let blocks;
            window.__lyn.extend('probe', ({ modules }) => { blocks = modules.blocks; return {}; });
            const slots = new Map([['0', { start: host.childNodes[0], end: host.childNodes[1] }]]);
            let html = '<b>x</b>';
            const def = { 0: () => html === null ? __pe.h('div', {}, __pe.h('p', {})) : __pe.h('div', { html }) };
            blocks.update(def, slots, {}, {}, 'T', {});
            const div = host.querySelector('div');
            assert.ok(div.hasAttribute('data-pe-html'));
            html = null;
            blocks.update(def, slots, {}, {}, 'T', {});
            assert.strictEqual(host.querySelector('div'), div, 'the same element');
            assert.ok(div.querySelector('p'));
            assert.ok(!div.hasAttribute('data-pe-html'), 'its content is no longer marked as HTML from elsewhere');
            assert.strictEqual(errors.length, 0);
            JS);
    }

    /** id="__lynZ" in the page is window.__lynZ until the runtime assigns it. */
    private function clobberedZIndexState(): void
    {
        $dir = $this->tempDir();
        $path = json_encode(BrowserRuntime::path());
        $source = json_encode(dirname(__DIR__) . '/runtime/php.js');
        file_put_contents("{$dir}/z.js", <<<JS
            const assert = require('assert');
            global.document = { readyState: 'complete', querySelector: () => null, querySelectorAll: () => [], addEventListener() {} };
            global.__lynZ = new (class HTMLElement {})(); // what the browser answers for an element with that id
            require({$path});
            let factory = null;
            const extend = global.__lyn.extend;
            require('vm').runInThisContext(require('fs').readFileSync({$source}, 'utf8').replace(/^\(\(/m, 'global.__phpFactory = (('));
            const php = global.__phpFactory({ php: {}, global, entriesOf: Object.entries });
            assert.strictEqual(typeof (php.z_index || php.zIndex)('modal'), 'number');
            console.log('ok');
            JS);
        $this->node("{$dir}/z.js", 'window.__lynZ');
    }

    /**
     * Navigation swaps in pages only: not a download, not a sandboxed document, and when the new page's policy has
     * nonces, only its scripts with one run.
     */
    private function navigationSwapsInOnlyPages(): void
    {
        $dir = $this->tempDir();
        foreach ([
            'ui/Pages/Layout.lyn' => "<?php\nnamespace Hr2n\\Ui\\Pages;\nfunction Layout(mixed \$children = null): mixed { \$o = state(0); return <div><a href=\"/about\">About</a><button onClick={() => \$o++}>{\$o}</button><main>{\$children}</main></div>; }\n",
            'ui/Pages/Index.lyn' => "<?php\nnamespace Hr2n\\Ui\\Pages;\nfunction Index(): mixed { return <h1>Home</h1>; }\n",
            'ui/Pages/About.lyn' => "<?php\nnamespace Hr2n\\Ui\\Pages;\nfunction About(): mixed { return <h1>About</h1>; }\n",
        ] as $path => $code) {
            @mkdir(dirname("{$dir}/{$path}"), 0777, true);
            file_put_contents("{$dir}/{$path}", $code);
        }
        $app = new App(new Project(["{$dir}/ui" => 'Hr2n\\Ui'], "{$dir}/cache", $dir, null, null, 'spa'));
        $page = static function (string $uri) use ($app): array {
            $res = $app->handle('GET', $uri);
            Assert::same(200, $res->status, $res->body);
            return ['status' => 200, 'headers' => $res->headers, 'body' => $res->body];
        };
        // An uploaded file that copies a page of the site, with a script of its own
        $evil = $page('/about');
        $evil['body'] = str_replace('</body>', '<script data-lyn-components>global.pwned = (global.pwned || 0) + 1;</script></body>', $evil['body']);
        $pages = ['/' => $page('/'), '/about' => $page('/about')];
        $pages['/upload'] = $evil;
        $pages['/upload']['headers']['Content-Disposition'] = 'attachment; filename="cv.html"';
        $pages['/sandboxed'] = $evil;
        $pages['/sandboxed']['headers']['Content-Security-Policy'] = "default-src 'none'; sandbox";
        // A page whose content carries an injected script its own policy blocks: no nonce, or a guessed one
        $pages['/injected'] = $evil;
        $pages['/injected']['headers']['Content-Security-Policy'] = "script-src 'self' 'nonce-r4nd0m'";
        $pages['/injected']['body'] = str_replace(
            '</body>',
            '<script data-lyn-components nonce="guess">global.pwned = (global.pwned || 0) + 1;</script>'
                . '<script data-lyn-components nonce="r4nd0m">global.allowed = true;</script></body>',
            str_replace('</head>', '<script>global.pwned = (global.pwned || 0) + 1;</script><script src="/plain.js"></script></head>', $evil['body']),
        );
        $pages['/']['body'] = str_replace('<script data-lyn-runtime', '<script data-lyn-runtime nonce="here"', $pages['/']['body']);

        file_put_contents("{$dir}/pages.json", (string) json_encode($pages));
        $browser = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-browser.js');
        $runtime = json_encode(BrowserRuntime::path());
        $json = json_encode("{$dir}/pages.json");
        file_put_contents("{$dir}/nav.js", <<<JS
            const assert = require('assert');
            const { installBrowser, settle } = require({$browser});
            const b = installBrowser(JSON.parse(require('fs').readFileSync({$json}, 'utf8')), '/');
            console.error = () => {};
            b.start({$runtime});
            (async () => {
              for (const path of ['/upload', '/sandboxed']) {
                await window.__lyn.navigate(path);
                await settle();
                assert.strictEqual(global.pwned, undefined, path + ' runs no script');
                assert.deepStrictEqual(b.fullLoads, ['https://app.test' + path], path + ' is left to the browser');
                assert.strictEqual(location.pathname, '/');
                b.fullLoads.length = 0;
              }
              await window.__lyn.navigate('/injected');
              await settle();
              assert.strictEqual(location.pathname, '/injected', 'the page itself is shown');
              assert.strictEqual(global.pwned, undefined, 'a script without the nonce of the page\\'s policy does not run');
              assert.strictEqual(global.allowed, true, 'one with it does');
              const added = b.\$\$('script[src="/plain.js"]')[0];
              assert.ok(added && added.getAttribute('nonce') === null, 'a script file without a nonce does not get this page\\'s');
              assert.ok(!b.\$\$('script').some((s) => s.parentNode === document.head && /pwned/.test(s.textContent)), 'nor is an inline one added to the head');
              await window.__lyn.navigate('/about');
              await settle();
              assert.strictEqual(location.pathname, '/about');
              assert.strictEqual(b.fullLoads.length, 0, 'pages without such a policy are swapped in as before');
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS);
        $this->node("{$dir}/nav.js", 'navigation');
    }

    /**
     * @param array<string, mixed> $props
     */
    private function island(string $component, array $props, string $scenario, string $before = ''): void
    {
        static $compiled = null;
        if ($compiled === null) {
            $compiled = Lyn::compileSource(self::SOURCE);
            $php = $this->tempDir() . '/c.php';
            file_put_contents($php, $compiled->phpCode);
            require $php;
        }
        $dir = $this->tempDir();
        file_put_contents("{$dir}/components.js", BrowserRuntime::withComponents($compiled->jsCode));
        $html = json_encode((string) ComponentRegistry::render('App\\Hr2\\' . $component, $props));
        $dom = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js');
        $runtime = json_encode(BrowserRuntime::path());
        file_put_contents("{$dir}/s.js", <<<JS
            const assert = require('assert');
            const { install, settle } = require({$dom});
            const { \$, \$\$, errors } = install({$html});
            console.error = () => {};
            {$before}
            require({$runtime});
            require('./components.js');
            const S = \$\$('[data-pe-comp]').map((el) => el.__peState).find(Boolean);
            (async () => {
            {$scenario}
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS);
        $this->node("{$dir}/s.js", $component);
    }

    private function node(string $file, string $what): void
    {
        // A walk round in circles shows as a timeout, not as a hung test run
        $proc = proc_open([$this->node, $file], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        Assert::true(is_resource($proc), 'node started');
        stream_set_blocking($pipes[1], false);
        $out = '';
        $end = microtime(true) + 20;
        do {
            $out .= (string) stream_get_contents($pipes[1]);
            $status = proc_get_status($proc);
            usleep(10_000);
        } while ($status['running'] && microtime(true) < $end);
        $out .= (string) stream_get_contents($pipes[1]);
        if ($status['running']) {
            proc_terminate($proc, 9);
            throw new \RuntimeException("{$what}: the scenario did not end");
        }
        proc_close($proc);
        Assert::same(0, $status['exitcode'], "{$what} failed:\n" . substr($out, 0, 3000));
        Assert::same('ok', trim($out), $what);
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_hr2_' . bin2hex(random_bytes(5));
        mkdir($dir);
        return (string) realpath($dir);
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Runtime\ComponentRegistry;

/**
 * The browser runtime's core (runtime/lyn.js) and its context and server modules: components PHP renders,
 * hydrated in Node over src/Testing/js/fake-dom.js, and the PHP semantics compiled code relies on, checked against
 * what PHP itself does.
 */
final class CoreRuntimeTest
{
    private const SOURCE = <<<'PHP'
<?php
function CoreAttrs(): mixed
{
    $v = state('a');
    $on = state(true);
    $style = state(['color' => 'red', 'margin' => null]);
    $cls = state(['x', '', 'y']);
    $html = state('<b>1</b>');
    return <div>
        <label htmlFor={$v} className={$v} data-flag={$on} hidden={$on}>l</label>
        <input value={$v} checked={$on} disabled={$on} />
        <p class={$cls} style={$style} html={$html}></p>
        <svg class={$cls}></svg>
        <button class="next" onClick={() => { $v = null; $on = false; $style = 'top:1px'; $cls = ['a' => true, 'b' => false, 3 => 'n']; $html = null; }}>next</button>
        <button class="last" onClick={() => { $style = null; $cls = null; $v = 0; }}>last</button>
        <button class="again" onClick={() => { $style = ['top' => '2px', 'left' => false]; $cls = ['p', 0, 'q']; $on = true; }}>again</button>
    </div>;
}

function CoreOrder(): mixed
{
    $m = state(['b' => 'B', 10 => 'Ten', 2 => 'Two']);
    return <div>
        <ul>{array_map(fn($v) => <li>{$v}</li>, $m)}</ul>
        <p class="keys">{implode(',', array_keys($m))}</p>
        <p class="json">{json_encode($m)}</p>
        <button class="add" onClick={() => { $m[1] = 'One'; $m['z'] = 'Z'; }}>add</button>
        <button class="again" onClick={() => { unset($m[10]); $m[10] = 'Ten again'; }}>again</button>
        <button class="push" onClick={() => { $m[] = 'next'; }}>push</button>
    </div>;
}

function CoreMount(): mixed
{
    $log = state([]);
    $node = state(null);
    return <div>
        <p class="plain" onMount={(el) => { $log[] = 'plain'; }}>a</p>
        <p class="async" onMount={(el) => { return Promise.resolve().then(() => { $log[] = 'async'; return fn() => $log[] = 'async gone'; }); }}>b</p>
        <p class="bad" onMount={(el) => { return fn() => throw new \RuntimeException('cleanup failed'); }}>c</p>
        <p class="fails" onMount={(el) => { return Promise.reject(new \RuntimeException('mount failed')); }}>f</p>
        <p class="node" onMount={(el) => { $node = el; }}>{$node ? 'has node' : 'none'}</p>
        <p class="log">{implode(',', $log)}</p>
    </div>;
}

function CoreErrors(): mixed
{
    $s = state('1');
    $none = state(null);
    return <div title={$s + 1}>
        <p class="m">{match($s) { '1' => 'one', '2' => 'two' }}</p>
        <button class="bad" onClick={() => $s = 'abc'}>bad</button>
        <button class="later" onClick={() => { return Promise.reject(new \RuntimeException('later')); }}>later</button>
        <button class="raise" onClick={() => $s = $none ?? throw new \LogicException('no value')}>raise</button>
    </div>;
}

function CoreState(): mixed
{
    $m = state(['a' => 1, 'b' => 2]);
    $n = state(5);
    $tags = state(['x', ['y', 'z']]);
    $on = state(true);
    $total = state(0.1);
    return <div>
        <p class="m">{json_encode($m)}</p>
        <p class="tags">{$tags}</p>
        <p class="on">{$on}|{$total}</p>
        <button class="unset" onClick={() => { unset($m['a']); unset($m['zz']); }}>unset</button>
        <button class="same" onClick={() => $n = $n}>same</button>
        <button class="tag" onClick={() => { $tags[] = '!'; $total += 0.2; }}>tag</button>
    </div>;
}

function CoreCartBadge(): mixed
{
    $cart = context('cart', []);
    $theme = context('theme', 'light');
    return <p class="badge">{count($cart)} {$theme}</p>;
}

function CoreCartButtons(): mixed
{
    $cart = context('cart', []);
    $theme = context('theme', 'light');
    return <div>
        <button class="add" onClick={() => $cart['mug'] = 1}>add</button>
        <button class="more" onClick={() => $cart['mug']++}>more</button>
        <button class="dark" onClick={() => $theme = 'dark'}>dark</button>
        <button class="again" onClick={() => $theme = $theme}>again</button>
    </div>;
}

function CoreShop(): mixed
{
    return <div><CoreCartBadge /><CoreCartButtons /></div>;
}

function CoreCount(): mixed
{
    $n = state(0);
    return <button onClick={() => $n++}>{$n}</button>;
}

function CoreBtn(string $label, ?\Lyn\Runtime\Handler $onClick = null): mixed
{
    return <button class={$label} onClick={$onClick}>{$label}</button>;
}

function CoreDirect(): mixed
{
    $n = state(0);
    return <CoreBtn label="direct" onClick={() => $n++} />;
}

// file_exists() doesn't run in the browser: markup gets coreLabel() from the server
function coreLabel(int $n): string
{
    return file_exists('/nonexistent/lyn') ? 'x' : "label {$n}";
}

function CoreServerValue(): mixed
{
    $n = state(1);
    $rows = state([1, 2]);
    return <div>
        <p>{coreLabel($n)}</p>
        <ul>{array_map(fn($r) => <li key={$r}>{coreLabel($r)}</li>, $rows)}</ul>
        <button onClick={() => $n++}>+</button>
    </div>;
}

function CoreInner(): mixed
{
    $n = state(0);
    return <div class="inner"><CoreBtn label="in" onClick={() => $n++} /><i>{$n}</i></div>;
}

function CoreOuter(): mixed
{
    $n = state(0);
    return <section><CoreBtn label="out" onClick={() => $n++} /><CoreInner /><b>{$n}</b></section>;
}
PHP;

    /** component (or a list of them, rendered one after another) => [scenario JS, JS run before the runtime loads] */
    private const SCENARIOS = [
        'CoreServerValue' => [<<<'JS'
            const S = $('[data-pe-id]').__peState;
            const p = () => $('p').textContent;
            const rows = () => $('ul').children.map((li) => li.textContent);
            const arrive = async () => { await new Promise((r) => setTimeout(r, 20)); await settle(); };
            assert.strictEqual(p(), 'label 1');
            assert.deepStrictEqual(rows(), ['label 1', 'label 2']);
            await arrive();
            assert.strictEqual(sent.length, 0, 'the page carries the values its first render used');
            $('button').click();
            await settle();
            assert.strictEqual(p(), 'label 2', 'a value another call got (a row, here) is there at once');
            S.n = 5;
            await settle();
            assert.strictEqual(p(), 'label 2', 'the last value until the new one arrives');
            await arrive();
            assert.strictEqual(p(), 'label 5');
            assert.deepStrictEqual(sent, [{ batch: [{ fn: 'coreLabel', args: [5] }] }]);
            S.rows = [1, 3, 4];
            await settle();
            assert.deepStrictEqual(rows(), ['label 1', '', ''], 'a new row shows nothing until its value arrives');
            await arrive();
            assert.deepStrictEqual(rows(), ['label 1', 'label 3', 'label 4']);
            assert.deepStrictEqual(sent[1].batch.map((c) => c.fn + c.args).sort(), ['coreLabel3', 'coreLabel4'], 'one request for the values of one render');
            S.n = 1;
            await arrive();
            assert.strictEqual(p(), 'label 1');
            assert.strictEqual(sent.length, 2, 'values it has are not asked for again');
            S.n = 9;
            await arrive();
            assert.strictEqual(p(), '', 'a call that fails shows nothing');
            assert.strictEqual(errors.length, 1);
            assert.match(String(errors[0].error), /no nine/);
            offline = true;
            S.n = 10;
            await arrive();
            assert.strictEqual(errors.length, 2, 'nor does a request that fails');
            assert.match(String(errors[1].error), /Could not reach the server/);
            assert.strictEqual(sent.length, 3);
        JS, <<<'JS'
            global.sent = [];
            global.offline = false;
            global.fetch = async (url, opts) => {
              const body = JSON.parse(opts.body);
              if (offline) throw new TypeError('Failed to fetch');
              sent.push(body);
              await new Promise((r) => setTimeout(r, 5));
              const results = body.batch.map((c) => (c.args[0] === 9 ? { ok: false, error: 'no nine', status: 500 } : { ok: true, result: 'label ' + c.args[0] }));
              return { ok: true, status: 200, text: async () => JSON.stringify({ ok: true, results }) };
            };
        JS],
        'CoreOrder' => [<<<'JS'
            // A PHP array keeps its keys in the order they were added; a JS object would list 2 and 10 first
            const items = () => $$('li').map((li) => li.textContent).join(',');
            const state = () => document.querySelector('script[data-pe-state]').textContent;
            assert.ok(state().includes('{"b":"B","10":"Ten","2":"Two"}'), 'the server sends the keys in their order');
            assert.strictEqual(items(), 'B,Ten,Two');
            assert.strictEqual($('p.keys').textContent, 'b,10,2');
            $('button.add').click();
            await settle();
            assert.strictEqual($('p.keys').textContent, 'b,10,2,1,z', 'new keys go last, integer or not');
            assert.strictEqual(items(), 'B,Ten,Two,One,Z');
            assert.strictEqual($('p.json').textContent, '{"b":"B","10":"Ten","2":"Two","1":"One","z":"Z"}');
            $('button.again').click();
            await settle();
            assert.strictEqual($('p.keys').textContent, 'b,2,1,z,10', 'a key unset and set again goes last');
            $('button.push').click();
            await settle();
            assert.strictEqual($('p.keys').textContent, 'b,2,1,z,10,11');
            assert.strictEqual(items(), 'B,Two,One,Z,Ten again,next');
        JS, ''],
        'CoreAttrs' => [<<<'JS'
            const label = $('label');
            assert.strictEqual(label.getAttribute('for'), 'a', 'htmlFor is the for attribute');
            assert.strictEqual(label.getAttribute('class'), 'a', 'className is the class attribute');
            assert.strictEqual(label.getAttribute('data-flag'), '', 'true is an empty attribute');
            assert.strictEqual(label.getAttribute('hidden'), '');
            assert.strictEqual($('input').disabled, true);
            assert.strictEqual($('p').getAttribute('class'), 'x y', 'a list of classes leaves out the empty ones');
            assert.strictEqual($('p').getAttribute('style'), 'color:red', 'a style map leaves out null');
            assert.strictEqual($('svg').getAttribute('class'), 'x y', 'an SVG element (className is not a string) gets the attribute');
            $('button[class="next"]').click();
            await settle();
            assert.strictEqual(label.getAttribute('for'), null, 'null removes an attribute');
            assert.strictEqual(label.getAttribute('class'), null);
            assert.strictEqual(label.getAttribute('data-flag'), null, 'false removes an attribute');
            assert.strictEqual(label.getAttribute('hidden'), null);
            assert.strictEqual($('input').value, '', 'a null value is empty');
            assert.strictEqual($('input').checked, false);
            assert.strictEqual($('input').disabled, false);
            assert.strictEqual($('p').getAttribute('style'), 'top:1px', 'a style string');
            assert.strictEqual($('p').getAttribute('class'), 'a n', 'a class map: the keys whose values are true, values of numeric keys, in the array order, as the server writes them');
            assert.strictEqual($('p').childNodes.length, 0, 'html={null} empties the element');
            $('button[class="last"]').click();
            await settle();
            assert.strictEqual($('p').getAttribute('style'), null);
            assert.strictEqual($('p').getAttribute('class'), null, 'no classes, no attribute');
            assert.strictEqual($('input').value, '0');
            assert.strictEqual(label.getAttribute('for'), '0');
            $('button[class="again"]').click();
            await settle();
            assert.strictEqual($('p').getAttribute('style'), 'top:2px', 'a style map leaves out false');
            assert.strictEqual($('p').getAttribute('class'), 'p q', 'a class list leaves out falsy values');
            assert.strictEqual(label.getAttribute('data-flag'), '');
            assert.strictEqual(label.getAttribute('hidden'), '');
            assert.strictEqual(errors.length, 0);
        JS, <<<'JS'
            // SVG elements have an object as className
            Object.defineProperty($('svg'), 'className', { get: () => ({ baseVal: '' }) });
        JS],
        'CoreMount' => [<<<'JS'
            await settle();
            assert.strictEqual($('p[class="log"]').textContent, 'plain,async', 'onMount handlers ran, the async one too');
            assert.strictEqual($('p[class="node"]').textContent, 'has node', 'state can hold an element');
            assert.strictEqual(errors.length, 1, 'an async onMount that fails is reported, once');
            assert.strictEqual(errors[0].where, 'onMount');
            assert.strictEqual(errors[0].error.message, 'mount failed');
            window.__lyn.unmount(document.body);
            await settle();
            assert.strictEqual($('p[class="log"]').textContent, 'plain,async,async gone', 'the cleanup an async onMount resolves to runs');
            assert.strictEqual(errors.length, 2, 'a failing cleanup is reported');
            assert.strictEqual(errors[1].where, 'onMount cleanup');
            assert.strictEqual(errors[1].component, null);
            assert.strictEqual(errors[1].error.message, 'cleanup failed');
            window.__lyn.unmount(document.body);
            assert.strictEqual(errors.length, 2, 'cleanups run once');
        JS, ''],
        'CoreErrors' => [<<<'JS'
            assert.strictEqual($('p').textContent, 'one');
            let throwing = true;
            window.addEventListener('lyn:error', () => { if (throwing) { throwing = false; throw new Error('listener'); } });
            $('button[class="bad"]').click();
            await settle();
            assert.deepStrictEqual(errors.map((e) => e.where), ['updating text binding 0', 'updating attribute title'], 'failing bindings are reported, even when a listener throws');
            assert.strictEqual(errors[0].error.name, 'UnhandledMatchError');
            assert.strictEqual(errors[0].error.message, 'Unhandled match case "abc"');
            assert.ok(errors[1].error instanceof TypeError);
            assert.strictEqual($('p').textContent, 'one', 'the text keeps its last value');
            $('button[class="later"]').click();
            await settle();
            assert.strictEqual(errors[2].where, 'click handler', 'an async handler that rejects');
            assert.strictEqual(errors[2].error.message, 'later');
            $('button[class="raise"]').click();
            await settle();
            assert.strictEqual(errors[3].error.message, 'no value', 'throw as an expression');
            assert.strictEqual(errors.length, 4);
        JS, ''],
        'CoreState' => [<<<'JS'
            assert.strictEqual($('p[class="tags"]').textContent, 'xyz', 'the server writes an array as its values');
            assert.strictEqual($('p[class="on"]').textContent, '|0.1');
            $('button[class="tag"]').click();
            await settle();
            assert.strictEqual($('p[class="tags"]').textContent, 'xyz!', 'and so does the browser');
            assert.strictEqual($('p[class="on"]').textContent, '|0.3', 'a bool shows nothing; a float shows as PHP writes it');
            const root = $('div');
            const before = root.__peState.n;
            $('button[class="same"]').click();
            await settle();
            assert.strictEqual(root.__peState.n, before);
            $('button[class="unset"]').click();
            await settle();
            assert.strictEqual($('p[class="m"]').textContent, '{"b":2}', 'unset() on state, and of a key it does not have');
            assert.strictEqual(errors.length, 0);
        JS, ''],
        'CoreShop' => [<<<'JS'
            const badge = () => $('p[class="badge"]').textContent;
            assert.strictEqual(badge(), '0 light');
            assert.strictEqual(window.__lyn.context('theme'), 'light', 'the page context, for debugging');
            assert.deepStrictEqual(window.__lyn.context('cart'), []);
            $('button[class="add"]').click();
            await settle();
            assert.strictEqual(badge(), '1 light', 'a string key turns the shared list into a map, for every island');
            assert.deepStrictEqual({ ...window.__lyn.context('cart') }, { mug: 1 });
            $('button[class="again"]').click();
            $('button[class="dark"]').click();
            await settle();
            assert.strictEqual(badge(), '1 dark');
            $('button[class="more"]').click();
            await settle();
            assert.deepStrictEqual({ ...window.__lyn.context('cart') }, { mug: 2 }, 'a change inside the shared value');

            // An island that arrives later (a page navigated to in place) with the value the server rendered
            late.setAttribute('data-pe-id', 'late');
            const script = document.createElement('script');
            script.setAttribute('type', 'application/json');
            script.setAttribute('data-pe-state', 'late');
            script.appendChild(document.createTextNode('{"state":{"cart":[],"theme":"light"},"props":{}}'));
            document.body.appendChild(late);
            document.body.appendChild(script);
            window.__lyn.hydrateAll();
            await settle();
            assert.strictEqual(late.textContent, '1 dark', "it shows the page's value");

            // The page's script again (a navigation brings it): its modules are kept, its islands not hydrated twice
            delete require.cache[require.resolve(COMPONENTS)];
            require(COMPONENTS);
            $('button[class="dark"]').click();
            await settle();
            assert.strictEqual(late.textContent, '1 dark');
            assert.strictEqual(errors.length, 0);
        JS, <<<'JS'
            global.late = $('p[class="badge"]').cloneNode(true);
        JS],
        'CoreCount' => [<<<'JS'
            const [bad, noProps, noState, plain] = $$('button');
            assert.strictEqual(errors.length, 1, 'a broken state script is reported');
            assert.strictEqual(errors[0].where, 'reading the server state (the island stays static)');
            for (const button of [bad, noProps, noProps, plain]) button.click();
            await settle();
            assert.strictEqual(bad.textContent, '0', 'the island stays static');
            assert.strictEqual(noProps.textContent, '7', 'a state script without props');
            assert.strictEqual(noState.__peState.n, undefined, 'a state script without state');
            assert.strictEqual(plain.textContent, '1', 'a root element with a handler');
            assert.strictEqual(errors.length, 1);
        JS, <<<'JS'
            // Copies with a broken state script, one without props, one without state; and no CSS.escape
            const scripts = $$('script');
            scripts[0].childNodes[0].nodeValue = '{broken';
            scripts[1].childNodes[0].nodeValue = '{"state":{"n":5}}';
            scripts[2].childNodes[0].nodeValue = '{"props":{}}';
            global.CSS = undefined;
        JS, 4],
        'CoreDirect' => [<<<'JS'
            const root = $('button');
            root.click();
            await settle();
            assert.strictEqual(root.__peState.n, 1, 'a handler passed to the element the island is');
            assert.strictEqual(errors.length, 0);
        JS, ''],
        'CoreOuter' => [<<<'JS'
            $('button[class="in"]').click();
            await settle();
            assert.strictEqual($('i').textContent, '1');
            assert.strictEqual($('b').textContent, '0', 'the handler of the island inside runs once, for that island');
            $('button[class="out"]').click();
            await settle();
            assert.strictEqual($('b').textContent, '1');
            assert.strictEqual($('i').textContent, '1');
            assert.strictEqual(errors.length, 0);
        JS, ''],
    ];

    public function run(): void
    {
        $nodeBin = Os::node();
        if ($nodeBin === '') {
            echo "  (CoreRuntimeTest skipped: node not found)\n";
            return;
        }

        $dir = sys_get_temp_dir() . '/lyn_core_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            ComponentRegistry::reset();
            $compiled = Lyn::compileSource(self::SOURCE);
            file_put_contents("{$dir}/components.php", $compiled->phpCode);
            // Minified, with what it uses from the runtime first (modules, PHP functions), as pages get it
            file_put_contents("{$dir}/components.js", BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
            require "{$dir}/components.php";

            foreach (self::SCENARIOS as $component => $scenario) {
                [$js, $setup] = $scenario;
                $html = '';
                for ($i = 0; $i < ($scenario[2] ?? 1); $i++) {
                    $html .= (string) ComponentRegistry::render($component);
                }
                $this->runScenario($nodeBin, $dir, $component, $html, $js, $setup);
            }
            $this->runScenario($nodeBin, $dir, 'missing modules', '<div data-pe-id="m-1" data-pe-comp="NeedsModules"></div>', self::MISSING_MODULES, '', false);
            $this->runScenario($nodeBin, $dir, 'navigation', '', self::NAVIGATION, '', false);
            $this->runScenario($nodeBin, $dir, 'server calls', '<meta name="csrf-token" content="t1">', self::SERVER_CALLS, '', false);
            $this->runNode($nodeBin, $dir, 'without a DOM', self::WITHOUT_DOM);
            $this->testPhpSemantics($nodeBin, $dir);
        } finally {
            ComponentRegistry::reset();
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    private const MISSING_MODULES = <<<'JS'
        // A page that left out the modules its components use (they come with the components, inline)
        window.__lyn.register('NeedsModules', { blocks: { 0: () => null }, context: { cart: 'cart' } });
        assert.deepStrictEqual(errors.map((e) => e.error.message), [
            'the "context" runtime module is not on the page',
            'the "blocks" runtime module is not on the page',
        ]);
        assert.strictEqual(errors[0].component, 'NeedsModules');

        // A module gets the core's internals; one added again is kept as it is
        let calls = 0;
        window.__lyn.extend('probe', ({ mount }) => {
          const el = document.createElement('p');
          mount(el, () => { calls++; });
          mount(el, () => { calls++; });
        });
        window.__lyn.extend('probe', () => { throw new Error('not called'); });
        assert.strictEqual(calls, 1, 'mount() runs once for an element');
        JS;

    private const NAVIGATION = <<<'JS'
        // Without the nav module, navigating is a normal page load — unless shallow: true on the same origin
        const visits = [];
        const hist = [];
        const navEvents = [];
        document.dispatchEvent = (ev) => { navEvents.push(ev); return true; };
        global.location = {
            href: 'https://app.test/shop/cart?x=1',
            assign: (url) => visits.push(['assign', url]),
            replace: (url) => visits.push(['replace', url]),
        };
        global.history = {
            state: null,
            pushState(state, _t, url) { this.state = state; hist.push(['push', url, state]); },
            replaceState(state, _t, url) { this.state = state; hist.push(['replace', url, state]); },
        };
        window.__lyn.navigate('../about');
        window.__lyn.navigate('/login?next=1', { replace: true });
        window.__lyn.navigate('/x', {});
        window.__lyn.navigate('?tab=2', { shallow: true, title: 'Cart · Tab 2' });
        window.__lyn.navigate('?tab=3', { shallow: true, replace: true });
        window.__lyn.navigate('https://other.test/y', { shallow: true });
        assert.deepStrictEqual(visits, [
            ['assign', 'https://app.test/about'],
            ['replace', 'https://app.test/login?next=1'],
            ['assign', 'https://app.test/x'],
            ['assign', 'https://other.test/y'],
        ]);
        assert.deepStrictEqual(hist, [
            ['push', 'https://app.test/shop/cart?tab=2', { lyn: true, shallow: true }],
            ['replace', 'https://app.test/shop/cart?tab=3', { lyn: true, shallow: true }],
        ]);
        assert.strictEqual(document.title, 'Cart · Tab 2');
        assert.strictEqual(navEvents.length, 2);
        assert.strictEqual(navEvents[1].detail.shallow, true);
        assert.strictEqual(window.__lyn.hmrMode(), null, 'no hot reloading without the hmr module');
        global.DOMParser = class { parseFromString(html, type) { return { html, type }; } };
        assert.deepStrictEqual(window.__lyn.parseHtml('<p>'), { html: '<p>', type: 'text/html' });
        JS;

    private const SERVER_CALLS = <<<'JS'
        require(SERVER_MODULE);
        const sent = [];
        let reply = null;
        global.fetch = async (url, opts) => {
          sent.push({ url, headers: opts.headers, body: JSON.parse(opts.body) });
          if (reply instanceof Error) throw reply;
          return { ok: reply.status < 300, status: reply.status, text: async () => reply.text };
        };
        const call = async (...args) => {
          try {
            return { result: await window.__lyn.callServer(...args) };
          } catch (err) {
            return { error: err };
          }
        };

        reply = { status: 200, text: '{"ok":true,"result":3}' };
        assert.deepStrictEqual(await call('add', [1, 2]), { result: 3 });
        assert.strictEqual(sent[0].url, '/_lyn/rpc');
        assert.strictEqual(sent[0].headers['X-CSRF-TOKEN'], 't1', 'the CSRF token from <meta name="csrf-token">');
        reply = { status: 200, text: '{"ok":true}' };
        assert.deepStrictEqual(await call('nothing'), { result: null }, 'no result is null; no arguments is []');
        assert.deepStrictEqual(sent[1].body, { fn: 'nothing', args: [] });

        // Laravel's XSRF-TOKEN cookie when there is no meta tag
        $('meta').removeAttribute('content');
        document.cookie = 'a=b; XSRF-TOKEN=x%3Dy';
        await call('add', [1, 2]);
        assert.strictEqual(sent[2].headers['X-XSRF-TOKEN'], 'x=y');
        document.cookie = 'XSRF-TOKEN=%E0%A4%A';
        await call('add', [1, 2]);
        assert.strictEqual(sent[3].headers['X-XSRF-TOKEN'], undefined, 'a cookie that does not decode is left out');
        delete document.cookie;
        await call('add', [1, 2]);
        assert.strictEqual(Object.keys(sent[4].headers).join(), 'Content-Type,Accept,X-Lyn-Rpc', 'no token at all');

        const failure = async (status, text) => {
          reply = { status, text };
          const { error } = await call('save', []);
          assert.strictEqual(error.name, 'LynServerError');
          assert.strictEqual(error.fn, 'save');
          assert.strictEqual(error.status, status);
          return error;
        };
        let err = await failure(422, '{"ok":false,"error":"Check the form","data":{"email":"taken"}}');
        assert.strictEqual(err.message, 'Check the form');
        assert.deepStrictEqual(err.data, { email: 'taken' });
        err = await failure(403, '{"ok":false,"error":"Forbidden"}');
        assert.strictEqual(err.data, null, 'no data is null');
        assert.strictEqual((await failure(419, '')).message, 'Your session has expired. Reload the page and try again.');
        assert.strictEqual((await failure(429, '{"message":"Too Many Attempts."}')).message, 'Too Many Attempts.', "a framework's JSON error");
        assert.strictEqual((await failure(500, '<html>')).message, 'save() failed (HTTP 500)', 'a response that is not JSON');
        assert.strictEqual((await failure(404, '{"message":5}')).message, 'save() failed (HTTP 404)');
        assert.strictEqual((await failure(200, '{"ok":false}')).message, 'save() failed (HTTP 200)');

        reply = new TypeError('Failed to fetch');
        const offline = (await call('save', [])).error;
        assert.strictEqual(offline.message, 'Could not reach the server to call save()');
        assert.strictEqual(offline.status, 0);
        assert.strictEqual(offline.cause, reply);

        // Values for markup (window.__lyn.serverValue), asked for while an island renders
        const reported = [];
        window.addEventListener('lyn:error', (e) => reported.push(e.detail));
        const tick = () => new Promise((r) => setTimeout(r, 0));
        const base = sent.length;
        assert.strictEqual(window.__lyn.serverValue('label', [1], null), null, 'outside a render: nothing, and nothing asked for');
        await tick();
        assert.strictEqual(sent.length, base);
        let updates = 0;
        window.__lyn.rendering = { update: () => updates++, name: 'Big' };
        const many = [];
        for (let i = 0; i < 1001; i++) many.push(window.__lyn.serverValue('label', [i], null));
        reply = { status: 200, text: JSON.stringify({ ok: true, results: Array.from({ length: 100 }, () => ({ ok: true })) }) };
        await tick();
        await tick();
        assert.deepStrictEqual(sent.slice(base).map((r) => r.body.batch.length), [100, 100, 100, 100, 100, 100, 100, 100, 100, 100, 1], 'at most 100 calls a request');
        assert.strictEqual(updates, 1001);
        assert.strictEqual(window.__lyn.serverValue('label', [1000], null), null, 'no result is null');
        assert.strictEqual(sent.length, base + 11, 'the cache keeps the latest 1000 values');
        assert.strictEqual(window.__lyn.serverValue('label', [0], null), null);
        reply = { status: 403, text: '{"ok":false,"error":"Forbidden"}' };
        await tick();
        await tick();
        assert.strictEqual(sent.length, base + 12, 'the oldest is asked for again');
        assert.strictEqual(reported.length, 1);
        assert.strictEqual(reported[0].error.message, 'Forbidden', 'a refused request');
        assert.strictEqual(reported[0].component, 'Big');
        assert.strictEqual(reported[0].where, 'label() for markup');
        window.__lyn.rendering = null;
        JS;

    /** The core in plain Node (no window, no document): PHP semantics and server calls still work. */
    private const WITHOUT_DOM = <<<'JS'
        const assert = require('assert');
        require(RUNTIME);
        assert.strictEqual(globalThis.__pe.php.strval(1.5), '1.5');
        require(SERVER_MODULE);
        const sent = [];
        globalThis.fetch = async (url, opts) => {
          sent.push([url, opts.headers]);
          return { ok: true, status: 200, text: async () => '{"ok":true,"result":"hi"}' };
        };
        (async () => {
          assert.strictEqual(await globalThis.__lyn.callServer('hello', []), 'hi');
          assert.strictEqual(sent[0][0], '/_lyn/rpc');
          assert.strictEqual(sent[0][1]['X-CSRF-TOKEN'], undefined);

          // Loading the core again keeps the file functions pages added
          globalThis.__pe.fn.greet = () => 'hello';
          delete require.cache[require.resolve(RUNTIME)];
          require(RUNTIME);
          assert.strictEqual(globalThis.__pe.fn.greet(), 'hello');
          console.log('ok');
        })().catch((e) => { console.log(e.stack); process.exit(1); });
        JS;

    private function runScenario(string $nodeBin, string $dir, string $name, string $html, string $scenario, string $setup, bool $components = true): void
    {
        $fakeDom = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js');
        $htmlJson = json_encode($html);
        $componentsJs = json_encode("{$dir}/components.js");
        $loadComponents = $components ? 'require(COMPONENTS);' : '';
        $script = <<<JS
            const assert = require('assert');
            const COMPONENTS = {$componentsJs};
            const { install, settle } = require({$fakeDom});
            const { \$, \$\$, errors } = install({$htmlJson});
            console.error = () => {};
            {$setup}
            require(RUNTIME);
            {$loadComponents}
            (async () => {
            {$scenario}
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
        $this->runNode($nodeBin, $dir, $name, $script, "\n\nServer HTML:\n{$html}");
    }

    private function runNode(string $nodeBin, string $dir, string $name, string $script, string $context = ''): void
    {
        $prelude = 'const RUNTIME = ' . json_encode(BrowserRuntime::path()) . ";\n"
            . 'const SERVER_MODULE = ' . json_encode(BrowserRuntime::path('server')) . ";\n";
        $file = "{$dir}/scenario_" . preg_replace('/\W+/', '_', $name) . '.js';
        file_put_contents($file, $prelude . $script);
        $out = [];
        exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "{$name}: browser scenario failed:\n" . implode("\n", $out) . $context);
        Assert::same('ok', end($out), "{$name}: the scenario did not finish");
    }

    /**
     * The PHP semantics compiled code relies on (__pe.php), against PHP's own answers for the same values.
     */
    private function testPhpSemantics(string $nodeBin, string $dir): void
    {
        // (read in the browser with php.parseJson(), which keeps [1 => 2, 0 => 1] in its order)
        $values = [null, true, false, 0, 1, -1, 2, 1.5, 0.1, '', '0', '1', '-1', 'abc', ' 12', '12 ', '12abc', '1e3', '1000',
            '.5', '0.5', 'a', 'b', '10', '9', [], [1, 2], [2, 1], ['a' => 1], ['b' => 1], ['a' => 2], [1, [2]], [1, [3]],
            [1 => 2, 0 => 1], [0 => 1, 1 => 2], ['b' => 1, 10 => 2], [10 => 2, 'b' => 1]];
        $pairs = [];
        foreach ($values as $i => $a) {
            foreach ($values as $j => $b) {
                $pairs[] = [$i, $j, $a == $b, $a <=> $b, $a === $b];
            }
        }
        $single = [];
        foreach ($values as $i => $v) {
            $single[] = [$i, (bool) $v, is_array($v) ? 'Array' : (string) $v, is_array($v) ? null : floatval($v), intval($v)];
        }
        $floats = [];
        foreach ([1.5e-7, 1e21, -1e100, 0.1 + 0.2, 1 / 3, -2.5, 123456789.125, 1e25, 1.2345678901234567e25, 0.0001, 0.00001, 123456789012345.6, 12345678901234.56, -0.000123456789012345] as $f) {
            $floats[] = [$f, (string) $f];
        }
        $intvals = [];
        foreach (['0o17', '012', '0b11', '0x1A', '42', 'xyz', ' 12', '-0x1A', '-012', '0', 'z', '0B101', '+0x10', '1e3', '12abc', '', '0b', '0x', '-0b11', '08'] as $s) {
            foreach ([0, 2, 8, 10, 16, 36] as $base) {
                $intvals[] = [$s, $base, intval($s, $base)];
            }
        }
        $data = json_encode(compact('values', 'pairs', 'single', 'floats', 'intvals'), JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        file_put_contents("{$dir}/php.json", $data);
        $script = 'const DATA = ' . json_encode("{$dir}/php.json") . ";\n" . self::SEMANTICS;
        $this->runNode($nodeBin, $dir, 'PHP semantics', $script);
    }

    private const SEMANTICS = <<<'JS'
        const assert = require('assert');
        require(RUNTIME);
        const php = globalThis.__pe.php;
        const { values, pairs, single, floats, intvals } = php.parseJson(require('fs').readFileSync(DATA, 'utf8'));
        const show = (v) => JSON.stringify(v);

        for (const [i, j, eq, cmp, same] of pairs) {
          const a = values[i], b = values[j];
          assert.strictEqual(php.eq(a, b), eq, show(a) + ' == ' + show(b));
          assert.strictEqual(php.cmp(a, b), cmp, show(a) + ' <=> ' + show(b));
          assert.strictEqual(php.same(a, b), same, show(a) + ' === ' + show(b));
        }
        for (const [i, bool, str, float, int] of single) {
          const v = values[i];
          assert.strictEqual(php.bool(v), bool, '(bool) ' + show(v));
          assert.strictEqual(php.boolval(v), bool);
          assert.strictEqual(php.strval(v), str, '(string) ' + show(v));
          if (float !== null) assert.strictEqual(php.floatval(v), float, 'floatval(' + show(v) + ')');
          assert.strictEqual(php.intval(v), int, 'intval(' + show(v) + ')');
        }
        for (const [f, str] of floats) assert.strictEqual(php.strval(f), str, '(string) ' + f);
        for (const [s, base, int] of intvals) assert.ok(php.intval(s, base) === int, 'intval(' + show(s) + ', ' + base + ') is ' + int);

        // Values only JavaScript has: undefined is null; NAN and INF; objects that are not arrays
        assert.strictEqual(php.eq(undefined, null), true);
        assert.strictEqual(php.eq(null, undefined), true);
        assert.strictEqual(php.same(undefined, null), true);
        assert.strictEqual(php.same(null, undefined), true);
        assert.strictEqual(php.cmp(undefined, 1), -1);
        assert.strictEqual(php.cmp(1, undefined), 1);
        assert.deepStrictEqual([NaN, Infinity, -Infinity].map(php.strval), ['NAN', 'INF', '-INF']);
        assert.deepStrictEqual([php.intval(NaN), php.intval(Infinity), php.intval(-2.7)], [0, 0, -2]);
        const date = new Date(0);
        assert.strictEqual(php.bool(date), true, 'an object is true');
        assert.strictEqual(php.strval(Symbol.for('s')), 'Symbol(s)');
        assert.strictEqual(php.intval(date), 0);
        assert.strictEqual(php.floatval(true), 1);
        assert.strictEqual(php.eq(date, date), true);
        assert.strictEqual(php.eq(date, new Date(0)), false);
        assert.strictEqual(php.same(date, new Date(0)), false);
        assert.strictEqual(php.cmp(date, new Date(1)), 0);
        assert.strictEqual(php.cmp(Object.create(null), 1), 1, 'an object without a prototype is an array');
        assert.strictEqual(php.cmp(1, Object.create(null)), -1);
        assert.deepStrictEqual([php.cmp(Infinity, 'INF'), php.cmp('INF', Infinity), php.cmp(NaN, 'NAN')], [0, 0, 0], 'a number and a string that is not one compare as strings');
        assert.deepStrictEqual([php.cmp(5, '+'), php.cmp('+', 5), php.cmp(-Infinity, 'abc'), php.cmp('abc', -Infinity)], [1, -1, -1, 1]);
        assert.strictEqual(php.bool({}), false);
        assert.strictEqual(php.bool({ a: 1 }), true);

        // JSON in and out keeps each object's keys in the order the text has them (JSON.parse would file '10' and
        // '2' first). Keys that start with \u0000 (how parseJson() marks integer ones) come through as they are.
        const text = '{"b":1,"10":2,"2":{"9":"x","1":"y"},"\\u0000z":3,"\\u00007":4,"s":"\\"5\\": no","l":[{"3":0,"1":0}]}';
        const parsed = php.parseJson(text);
        assert.deepStrictEqual(php.keys(parsed), ['b', 10, 2, '\u0000z', '\u00007', 's', 'l']);
        assert.deepStrictEqual(php.keys(parsed[2]), [9, 1]);
        assert.deepStrictEqual(php.keys(parsed.l[0]), [3, 1]);
        assert.strictEqual(parsed.s, '"5": no');
        assert.strictEqual(php.json(parsed), text);
        // Half of a surrogate pair on its own (substr() cut an emoji) goes out as U+FFFD, so the server can read it;
        // whole pairs and keys stay as they are (DC-06)
        const cut = '\uD83D\uDE00'.slice(0, 1);
        assert.strictEqual(php.json([cut, 'a' + '\uDE00' + 'b', '\uD83D\uDE00', { [cut]: cut }]), '["\uFFFD","a\uFFFDb","\uD83D\uDE00",{"\\ud83d":"\uFFFD"}]');
        assert.strictEqual(php.json({ n: NaN, i: -Infinity }), '{"n":null,"i":null}', 'NAN and INF are null');
        assert.deepStrictEqual(php.parseJson('{"a":1,"b":[1,2]}'), { a: 1, b: [1, 2] });
        assert.deepStrictEqual(php.keys(php.parseJson('{"__proto__":1,"5":2,"x":3}')), ['__proto__', 5, 'x']);
        assert.strictEqual(Object.prototype.hasOwnProperty.call(php.parseJson('{"__proto__":{"5":1,"1":2}}'), '__proto__'), true);
        assert.strictEqual({}.polluted, undefined);
        // A map's order survives copies, unset() and keys set again; a list unset() leaves keeps its next key
        const m = php.lit([['b', 1], [10, 2], [2, 3]]);
        assert.deepStrictEqual(php.keys(php.copy(m)), ['b', 10, 2]);
        assert.deepStrictEqual(php.keys(php.add(m, { 0: 9 })), ['b', 10, 2, 0]);
        php.unset(m, 10);
        php.setKey(m, 10, 4);
        assert.deepStrictEqual(php.keys(m), ['b', 2, 10]);
        const l = php.unset([1, 2, 3], 2);
        assert.deepStrictEqual(php.keys(php.append(l, 4)), [0, 1, 3]);
        assert.deepStrictEqual(php.lit([[null, 'a'], ['k', 'b'], [null, 'c']]), { 0: 'a', k: 'b', 1: 'c' });
        assert.deepStrictEqual(php.lit([[0, 'a'], ['1', 'b']]), ['a', 'b'], 'keys 0, 1... in order are a list');
        assert.deepStrictEqual(php.keys(php.lit([[true, 'a'], ['', 'b'], [2.7, 'c'], ['08', 'd'], [-3, 'e'], [null, 'f']])), [1, '', 2, '08', -3, 3]);
        assert.deepStrictEqual([null, false, '10', '-10', '010', 1.9, '1.9'].map(php.castKey), ['', 0, 10, -10, '010', 1, '1.9']);

        // Conversions compiled casts use
        assert.deepStrictEqual(php.toArray(null), []);
        assert.deepStrictEqual(php.toArray(5), [5]);
        const list = [1];
        assert.strictEqual(php.toArray(list), list);
        assert.strictEqual(php.elvis(0, () => 'fallback'), 'fallback');
        assert.strictEqual(php.elvis('x', () => 'fallback'), 'x');

        // + on numbers, numeric strings and arrays (the union keeps the left side's keys)
        assert.strictEqual(php.add('2', '3.5'), 5.5);
        assert.strictEqual(php.add(true, null), 1);
        assert.strictEqual(php.add('12abc', 1), 13, 'a leading number');
        assert.deepStrictEqual(php.add([1, 2], [7, 8, 9]), [1, 2, 9]);
        assert.deepStrictEqual(php.add({ a: 1 }, { a: 2, b: 3 }), { a: 1, b: 3 });
        assert.throws(() => php.add('abc', 1), /Unsupported operand types: non-numeric string "abc" \+ number/);
        assert.throws(() => php.add([1], 1), /Unsupported operand types: array \+ number/);

        // Copies: arrays are values
        const nested = { a: [1, { b: 2 }], d: date };
        const copy = php.copy(nested);
        copy.a[1].b = 3;
        assert.strictEqual(nested.a[1].b, 2);
        assert.strictEqual(copy.d, date, 'objects that are not arrays are shared, as PHP objects are');
        assert.strictEqual(php.copy(date), date);

        // $a[] = $v
        const own = [1];
        assert.strictEqual(php.push(own, 2), own, "a function's own list grows in place");
        assert.deepStrictEqual(own, [1, 2]);
        assert.deepStrictEqual(php.push({ 3: 'c', x: 'y' }, 'd'), { 3: 'c', 4: 'd', x: 'y' });
        assert.deepStrictEqual(php.append(null, 1), [1]);
        assert.deepStrictEqual(php.append({ x: 1 }, 2), { x: 1, 0: 2 }, 'a map without integer keys');
        assert.deepStrictEqual(php.append({ '-5': 1 }, 2), { '-5': 1, '-4': 2 });
        assert.throws(() => php.append('s', 1), /Cannot use \[\] on a value of type string/);

        // $a[k1][k2] = $v and ??=
        assert.deepStrictEqual(php.put([1, 2], [2], 3), [1, 2, 3], 'the next index keeps a list');
        assert.deepStrictEqual(php.put([1, 2], ['1'], 9), [1, 9], 'a numeric string key is an index');
        assert.deepStrictEqual(php.put([1, 2], ['x'], 3), { 0: 1, 1: 2, x: 3 }, 'a string key makes a map');
        assert.deepStrictEqual(php.put([1], [5], 3), { 0: 1, 5: 3 }, 'a key past the end makes a map');
        assert.deepStrictEqual(php.put([1], [null], 3), { 0: 1, '': 3 }, 'null is the key ""');
        assert.deepStrictEqual(php.put([1], [true], 3), [1, 3], 'true is the key 1');
        assert.deepStrictEqual(php.put({ a: 1 }, [true], 3), { a: 1, 1: 3 });
        assert.deepStrictEqual(php.put({ a: 1 }, [null], 3), { a: 1, '': 3 });
        assert.deepStrictEqual(php.put([1, 2], [false], 3), [3, 2], 'false is the key 0');
        assert.deepStrictEqual(php.put([1, 2], [-1], 3), { 0: 1, 1: 2, '-1': 3 });
        assert.deepStrictEqual(php.put(null, ['a', 'b'], 1), { a: { b: 1 } });
        assert.deepStrictEqual(php.put({ a: 1 }, ['a'], 2, true), { a: 1 }, '??= leaves a value that is set');
        assert.deepStrictEqual(php.put({ a: null }, ['a'], 2, true), { a: 2 });
        assert.throws(() => php.put({ a: 'str' }, ['a', 'b'], 1), /Cannot use a scalar value as an array/);

        // Keys every JS object has are data in a PHP array: never Object.prototype, or a way to it
        const polluting = php.put({}, ['__proto__', 'html'], '<i>x</i>');
        assert.strictEqual(({}).html, undefined, "$a['__proto__']['html'] = ... changes no other object");
        assert.deepStrictEqual(Object.keys(polluting), ['__proto__'], '__proto__ is a key like any other');
        assert.strictEqual(polluting['__proto__'].html, '<i>x</i>');
        php.put({}, ['constructor', 'prototype', 'html'], 'x');
        assert.strictEqual(({}).html, undefined, "nor does $a['constructor']['prototype']['html'] = ...");
        assert.deepStrictEqual(Object.keys(php.put([1], ['__proto__'], 2)), ['0', '__proto__'], 'a list given __proto__ becomes a map with it');
        assert.deepStrictEqual(Object.keys(php.copy(JSON.parse('{"__proto__": {"x": 1}}'))), ['__proto__'], 'a copy keeps it');
        assert.deepStrictEqual(Object.keys(php.add({ a: 1 }, JSON.parse('{"__proto__": 2, "a": 3}'))), ['a', '__proto__'], '+ adds it, and keeps a key that is set');
        assert.strictEqual(php.at({ a: 1 }, 'a'), 1);
        assert.strictEqual(php.at({}, '__proto__'), undefined, "$a['__proto__'] on an array without that key is null");
        assert.strictEqual(php.at({}, 'constructor'), undefined);
        assert.strictEqual(php.at([], 'toString'), undefined);
        assert.strictEqual(php.at([7], 'length'), undefined, "a list's length isn't one of its keys");
        assert.strictEqual(php.at([7], 0), 7);
        assert.strictEqual(php.at('abc', 1), 'b', "a string's characters");
        assert.strictEqual(php.at(null, 'a', true), undefined, 'in isset() or ??, null has no keys');
        assert.throws(() => php.at(null, 'a'), TypeError, 'elsewhere, reading into null fails as before');

        // unset($a[k])
        assert.strictEqual(php.unset(null, 'a'), null);
        const keep = [1, 2];
        assert.strictEqual(php.unset(keep, 'x'), keep, 'a key a list does not have');
        assert.strictEqual(php.unset(keep, 5), keep);
        const left = php.unset([1, 2], 1);
        assert.deepStrictEqual([left, php.keys(left), php.nextIndex(left)], [{ 0: 1 }, [0], 2], 'the last item: a list in all but name, whose next key is still 2');
        assert.deepStrictEqual(php.unset([1, 2, 3], 0), { 1: 2, 2: 3 }, 'another item: a map');
        assert.deepStrictEqual(php.unset({ a: 1, b: 2 }, 'a'), { b: 2 });

        assert.throws(() => php.raise(new RangeError('r')), RangeError);
        assert.throws(() => php.unhandledMatch({ a: 1 }), { name: 'UnhandledMatchError', message: 'Unhandled match case {"a":1}' });

        // What PHP functions (runtime/php.js) get from the core
        let core;
        php.extend((internals) => { core = internals; return { strval: () => 'replaced', lynTestFn: () => 'added' }; });
        assert.strictEqual(php.strval(1), '1', 'functions the core has are kept');
        assert.strictEqual(php.lynTestFn(), 'added');
        const { keysOf, valuesOf, entriesOf, fromEntries, utf8Length, toNumber, typeName, isPlainObject } = core;
        assert.deepStrictEqual(keysOf(['a', 'b']), [0, 1]);
        assert.deepStrictEqual(keysOf({ 1: 'a', x: 'b', '-2': 'c', '01': 'd' }), [1, 'x', -2, '01']);
        assert.deepStrictEqual(valuesOf(null), []);
        assert.deepStrictEqual(valuesOf([1, 2]), [1, 2]);
        const holey = [1];
        holey.extra = 2;
        assert.deepStrictEqual(valuesOf(holey), [1, 2], 'an array with other keys');
        assert.deepStrictEqual(valuesOf({ a: 1 }), [1]);
        assert.deepStrictEqual(valuesOf('s'), []);
        assert.deepStrictEqual(entriesOf(undefined), []);
        assert.deepStrictEqual(entriesOf({ 2: 'a', b: 'c' }), [[2, 'a'], ['b', 'c']]);
        assert.deepStrictEqual(entriesOf(7), []);
        assert.deepStrictEqual(fromEntries([[3, 'a']], false), ['a']);
        assert.deepStrictEqual(fromEntries([[0, 'a'], [1, 'b']], true), ['a', 'b']);
        assert.deepStrictEqual(fromEntries([[3, 'a']], true), { 3: 'a' });
        assert.strictEqual(utf8Length('aé€😀'), 1 + 2 + 3 + 4);
        assert.strictEqual(toNumber(' 7 '), 7);
        assert.strictEqual(toNumber(undefined), 0);
        assert.throws(() => toNumber('x'), /non-numeric string "x"$/);
        assert.throws(() => toNumber({}, '*'), /array \* number/);
        assert.throws(() => toNumber([]), /Unsupported operand types: array$/);
        assert.deepStrictEqual([undefined, 2.5, () => 1, Symbol.for('x')].map(typeName), ['null', 'float', 'function', 'symbol']);
        assert.strictEqual(isPlainObject(Object.create(null)), true);
        assert.strictEqual(isPlainObject(date), false);
        console.log('ok');
        JS;
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Runtime\ComponentRegistry;

/**
 * End to end in the browser runtime: PHP renders a component, Node hydrates that HTML with the compiled
 * JavaScript, and each scenario clicks through it (src/Testing/js/fake-dom.js stands in for the DOM).
 */
final class JsIslandTest
{
    private const SOURCE = <<<'PHP'
<?php
function islandGreet(string $name): string
{
    return "Hello {$name}";
}

function IslandEditor(): mixed
{
    $list = state([['name' => 'a'], ['name' => 'b']]);
    $edit = state(['name' => '']);
    $tab = state('form');
    $pick = state('y');
    return <div>
        <button class="load" onClick={() => $edit = $list[0]}>load</button>
        <button class="tab" onClick={() => $tab = $tab === 'form' ? 'other' : 'form'}>tab</button>
        <p class="names">{implode(',', array_column($list, 'name'))}</p>
        {$tab === 'form' ? <form>
            <input class="name" value={$edit['name']} onInput={(e) => $edit['name'] = e.target.value} />
            <select class="pick" value={$pick} onChange={(e) => $pick = e.target.value}><option value="x">X</option><option value="y">Y</option></select>
            <textarea class="note" value={$edit['name']}></textarea>
        </form> : <p class="other">other</p>}
        <ul>{array_map(fn($r) => <li>{$r['name']}</li>, $list)}</ul>
    </div>;
}

function IslandPreview(string $initial = '<p>start</p>'): mixed
{
    $body = state($initial);
    $items = state(['<b>a</b>']);
    $raw = state(false);
    return <div>
        <div class="pv" html={$body}></div>
        <ul>{array_map(fn($h) => <li html={$h} />, $items)}</ul>
        {$raw ? <pre class="raw">{$body}</pre> : <div class="live" html={$body}></div>}
        <button class="set" onClick={() => $body = '<em>new</em> & <b>bold</b>'}>set</button>
        <button class="add" onClick={() => $items[] = '<i>b</i>'}>add</button>
        <button class="raw" onClick={() => $raw = !$raw}>raw</button>
    </div>;
}

function IslandMount(): mixed
{
    $mounts = state(0);
    $cleanups = state(0);
    $open = state(true);
    return <div>
        <p class="static" onMount={(el) => { el.setAttribute('data-m', 'yes'); $mounts++; return fn() => $cleanups++; }}>s</p>
        {$open ? <span class="blk" onMount={(el) => { el.setAttribute('data-m', 'b'); $mounts++; return fn() => $cleanups++; }}>b</span> : null}
        <button class="toggle" onClick={() => $open = !$open}>t</button>
        <p class="counts">{$mounts}/{$cleanups}</p>
    </div>;
}

function IslandBranchInputs(): mixed
{
    $tab = state('a');
    return <div>
        <button onClick={() => $tab = $tab === 'a' ? 'b' : 'a'}>switch</button>
        {$tab === 'a' ? <form><input type="number" value={8} /></form>
            : <form><input type="number" step="500" value={28000} /></form>}
    </div>;
}

function IslandNestedForm(): mixed
{
    $form = state(['user' => ['name' => 'Ann', 'tags' => []]]);
    return <div>
        <p class="name">{$form['user']['name']}</p>
        <p class="count">{count($form['user']['tags'])}</p>
        <button class="rename" onClick={() => $form['user']['name'] = 'Bob'}>rename</button>
        <button class="tag" onClick={() => $form['user']['tags'][] = 'x'}>tag</button>
    </div>;
}

function IslandListToMap(string $k = 'mug'): mixed
{
    $counts = state([]);
    $form = state(['tags' => []]);
    return <div>
        <button class="add" onClick={() => $counts[$k] = ($counts[$k] ?? 0) + 1}>add</button>
        <button class="tag" onClick={() => $form['tags']['red'] = true}>tag</button>
        <p class="counts">{json_encode($counts)}</p>
        <p class="tags">{json_encode($form)}</p>
        <p class="n">{count($counts)}</p>
    </div>;
}

function IslandFragile(): mixed
{
    $n = state(0);
    return <div>
        <button class="bad" onClick={() => { throw new \RuntimeException('bad click'); }}>bad</button>
        <button class="good" onClick={() => $n++}>good</button>
        <p class="n">{$n}</p>
    </div>;
}

function IslandGreeter(): mixed
{
    $name = state('Ann');
    $out = state('');
    $busy = state(false);
    return <div>
        <input value={$name} onInput={(e) => $name = e.target.value} />
        <button class="go" disabled={$busy} onClick={() => {
            $busy = true;
            try {
                $out = islandGreet($name);
            } catch (\Throwable $e) {
                $out = 'Error: ' . $e->getMessage();
            }
            $busy = false;
        }}>go</button>
        <p class="out">{$out}</p>
    </div>;
}

function IslandButton(string $label, ?\Lyn\Runtime\Handler $onClick = null, string $tone = 'plain'): mixed
{
    return <button class={"btn btn-{$tone}"} onClick={$onClick}>{$label}</button>;
}

function IslandToggle(string $label, ?\Lyn\Runtime\Handler $onChange = null): mixed
{
    $on = state(false);
    return <label class="toggle">
        <input type="checkbox" checked={$on} onChange={$onChange} onClick={() => $on = !$on} />
        <span>{$label}: {$on ? 'on' : 'off'}</span>
    </label>;
}

function IslandToolbar(int $step): mixed
{
    $count = state(0);
    $changes = state(0);
    return <div>
        <IslandButton label="Add" tone="primary" onClick={() => $count += $step} />
        <IslandButton label="Reset" onClick={() => $count = 0} />
        <IslandButton label="Static" />
        <IslandToggle label="Notify" onChange={() => $changes++} />
        <p class="count">{$count}</p>
        <p class="changes">{$changes}</p>
    </div>;
}

function IslandPicker(array $options, string $initial): mixed
{
    $picked = state($initial);
    return <div>
        <ul>{array_map(fn($o) => <li><button class={$o === $picked ? 'on' : 'off'} onClick={() => $picked = $o}>{$o}</button></li>, $options)}</ul>
        <p class="picked">{$picked}</p>
        <button class="reset" onClick={() => $picked = $initial}>reset</button>
    </div>;
}

function IslandShift(): mixed
{
    $items = state([['id' => 1, 'badge' => true, 'tags' => ['x', 'y'], 'w' => 10], ['id' => 2, 'badge' => false, 'tags' => [], 'w' => 20]]);
    return <div>
        <ul class="keyed">{array_map(fn($r) => <li key={$r['id']}><b>{$r['id']}</b>{$r['badge'] ? <i>new</i> : null}<span>{array_map(fn($t) => <em>{$t}</em>, $r['tags'])}</span><s style={'width:' . $r['w'] . 'px'}></s></li>, $items)}</ul>
        <ol class="plain">{array_map(fn($r) => <li><b>{$r['id']}</b>{$r['badge'] ? <i>new</i> : null}<span>{array_map(fn($t) => <em>{$t}</em>, $r['tags'])}</span><s style={'width:' . $r['w'] . 'px'}></s></li>, $items)}</ol>
        <button class="flip" onClick={() => {
            foreach ($items as $k => $r) {
                $items[$k]['badge'] = !$r['badge'];
                $items[$k]['tags'] = $r['badge'] ? ['z'] : ['p', 'q', 'r'];
                $items[$k]['w'] = $r['w'] + 1;
            }
        }}>flip</button>
    </div>;
}

function IslandRows(): mixed
{
    $rows = state([['id' => 1, 'name' => 'a', 'done' => false], ['id' => 2, 'name' => 'b', 'done' => false]]);
    $log = state([]);
    return <div>
        <ul>{array_map(fn($r) => <li key={$r['id']} class={$r['done'] ? 'done' : ''}><span>Item {$r['name']}!</span><em>{$r['done'] ? <b>finished</b> : $r['name']}</em><button onClick={() => { foreach ($rows as $k => $x) { if ($x['id'] === $r['id']) { $rows[$k]['done'] = !$x['done']; } } }}>toggle</button></li>, $rows)}</ul>
        <button class="add" onClick={() => {
            $list = $rows;
            $list[] = ['id' => count($list) + 1, 'name' => 'n' . count($list), 'done' => false];
            $rows = $list;
            $list[] = ['id' => 99, 'name' => 'ghost', 'done' => false];
            $log = $list;
        }}>add</button>
        <button class="reverse" onClick={() => $rows = array_reverse($rows)}>reverse</button>
        <button class="empty" onClick={() => $rows = []}>empty</button>
        <p class="counts">{count($rows)}/{count($log)}</p>
    </div>;
}

// Keys from data that every JS object has: __proto__, constructor, toString. As PHP array keys they're data;
// as JS property names they reach Object.prototype, and writing there changes every object on the page
function IslandKeys(): mixed
{
    $prefs = state(['ui' => ['theme' => 'light']]);
    $rows = state([]);
    $out = state('');
    return <div>
        <button class="local" onClick={() => {
            $import = [['__proto__', 'html', '<i class="pwn">x</i>'], ['constructor', 'prototype', 'y'], ['ui', 'theme', 'dark']];
            $local = [];
            foreach ($import as $r) {
                $local[$r[0]][$r[1]] = $r[2];
            }
            $copy = $local;
            $merged = array_merge(['a' => 1], $copy);
            $out = implode(',', array_keys($local)) . '|' . $local['__proto__']['html'] . '|' . count($merged) . '|' . implode(',', array_keys(array_flip(['__proto__', 'x'])));
        }}>local</button>
        <button class="nested" onClick={() => { $k = '__proto__'; $f = 'html'; $prefs[$k][$f] = '<i class="pwn">y</i>'; }}>nested</button>
        <button class="deep" onClick={() => { $a = 'constructor'; $b = 'prototype'; $prefs[$a][$b]['html'] = '<i class="pwn">z</i>'; }}>deep</button>
        <button class="state" onClick={() => {
            $k = '__proto__';
            $prefs[$k] = ['html' => 'kept'];
            $rows[] = 'r';
        }}>state</button>
        <button class="read" onClick={() => {
            $m = [];
            $k = 'constructor';
            $c = $m[$k] ?? 0;
            $out = ($c + 1) . ',' . (isset($m['toString']) ? 'set' : 'unset') . ',' . (array_key_exists('constructor', $m) ? 'has' : 'no') . ',' . $prefs['__proto__']['html'];
        }}>read</button>
        <p class="out">{$out}</p>
        <ul>{array_map(fn($r) => <li>{$r}</li>, $rows)}</ul>
        <p class="keys">{implode(',', array_keys($prefs))}</p>
    </div>;
}
PHP;

    /** component => [props, scenario JS (async body; has $, $$, errors, settle, assert, fetchCalls, nextFetch)] */
    private const SCENARIOS = [
        'IslandShift' => [[], <<<'JS'
            // Each row as its elements: a badge that comes and goes moves the parts after it
            const shape = (list) => $(list).querySelectorAll('li').map((li) => li.childNodes.filter((n) => n.nodeType === 1).map((n) =>
                n.tagName === 'SPAN' ? 'span[' + n.querySelectorAll('em').map((e) => e.textContent).join(',') + ']'
                : n.tagName === 'S' ? 's:' + n.getAttribute('style') : n.tagName.toLowerCase()).join(' ')).join(' | ');
            const both = (expected, why) => {
                assert.strictEqual(shape('ul[class="keyed"]'), expected, 'keyed rows: ' + why);
                assert.strictEqual(shape('ol[class="plain"]'), expected, 'rows without keys: ' + why);
            };
            both('b i span[x,y] s:width:10px | b span[] s:width:20px', 'from the server');
            $('button[class="flip"]').click();
            await settle();
            both('b span[z] s:width:11px | b i span[p,q,r] s:width:21px', 'a badge going and coming');
            $('button[class="flip"]').click();
            await settle();
            both('b i span[p,q,r] s:width:12px | b span[z] s:width:22px', 'and back, with the parts after it updated');
        JS],
        'IslandKeys' => [[], <<<'JS'
            const clean = (why) => {
              assert.strictEqual(({}).html, undefined, 'Object.prototype has no html after ' + why);
              assert.strictEqual(Object.prototype.hasOwnProperty('html'), false, why);
              assert.strictEqual(({}).constructor, Object, 'constructor is untouched after ' + why);
              assert.strictEqual(document.body.querySelectorAll('i').length, 0, 'no injected markup after ' + why);
            };
            $('button[class="local"]').click();
            await settle();
            clean('a local array given __proto__ and constructor keys');
            assert.strictEqual($('p[class="out"]').textContent, '__proto__,constructor,ui|<i class="pwn">x</i>|4|__proto__,x', 'they are keys like any other, as in PHP');

            // On state: $prefs['__proto__'] isn't the array's key yet, so it's missing, as a missing key is
            $('button[class="nested"]').click();
            await settle();
            clean('a state array written through __proto__');
            $('button[class="deep"]').click();
            await settle();
            clean('a state array written through constructor.prototype');
            assert.strictEqual(errors.length, 2, 'both are reported as writes into a missing key');

            $('button[class="state"]').click();
            await settle();
            clean('a state array given a __proto__ key, and rows rendered after it');
            assert.strictEqual($('p[class="keys"]').textContent, 'ui,__proto__', 'the state keeps __proto__ as its key');
            assert.strictEqual($('ul').querySelectorAll('li').length, 1, 'and renders after it');

            $('button[class="read"]').click();
            await settle();
            assert.strictEqual($('p[class="out"]').textContent, '1,unset,no,kept', "reads see the array's own keys only");
            $('button[class="nested"]').click();
            await settle();
            clean('a write into the state key __proto__, now that it is one');
            assert.strictEqual(errors.length, 2, 'which is a key like any other');
        JS],
        'IslandRows' => [[], <<<'JS'
            const ems = () => $('ul').querySelectorAll('em');
            const spans = () => $('ul').querySelectorAll('span');
            assert.strictEqual(ems()[0].textContent, 'a');
            $('ul').querySelectorAll('button')[0].click();
            await settle();
            assert.strictEqual($$('li').length, 2);
            assert.strictEqual(ems()[0].querySelectorAll('b').length, 1, 'a hole turns from text into markup');
            assert.strictEqual(ems()[0].textContent, 'finished');
            assert.strictEqual($$('li')[0].getAttribute('class'), 'done');
            assert.strictEqual(spans()[0].textContent, 'Item a!', 'a hole between static text');
            assert.strictEqual(ems()[1].textContent, 'b');
            $('ul').querySelectorAll('button')[0].click();
            await settle();
            assert.strictEqual(ems()[0].querySelectorAll('b').length, 0, 'and back into text');
            assert.strictEqual(ems()[0].textContent, 'a');
            assert.strictEqual($$('li')[0].getAttribute('class'), null, 'an empty class goes away');
            $('button[class="add"]').click();
            await settle();
            assert.strictEqual($('p[class="counts"]').textContent, '3/4', 'a local array assigned to state, then changed, is copied');
            assert.strictEqual(spans()[2].textContent, 'Item n2!');
            const first = $$('li')[0];
            const firstButton = $('ul').querySelectorAll('button')[0];
            $('button[class="reverse"]').click();
            await settle();
            assert.strictEqual(spans()[0].textContent, 'Item n2!');
            assert.strictEqual($$('li')[2], first, 'keyed rows keep their elements when they move');
            firstButton.click();
            await settle();
            assert.strictEqual(ems()[2].textContent, 'finished', "a moved row's handler acts on its own row");
            $('button[class="empty"]').click();
            await settle();
            assert.strictEqual($$('li').length, 0);
            assert.strictEqual($('p[class="counts"]').textContent, '0/4');
        JS],
        'IslandNestedForm' => [[], <<<'JS'
            assert.strictEqual($('p[class="name"]').textContent, 'Ann');
            $('button[class="rename"]').click();
            await settle();
            assert.strictEqual($('p[class="name"]').textContent, 'Bob', 'writes to nested state keys re-render');
            $('button[class="tag"]').click();
            $('button[class="tag"]').click();
            await settle();
            assert.strictEqual($('p[class="count"]').textContent, '2', 'appends to nested arrays re-render');
        JS],
        'IslandListToMap' => [[], <<<'JS'
            assert.strictEqual($('p[class="counts"]').textContent, '[]');
            $('button[class="add"]').click();
            $('button[class="add"]').click();
            await settle();
            assert.strictEqual($('p[class="counts"]').textContent, '{"mug":2}', 'a string key turns [] into a map, as in PHP');
            assert.strictEqual($('p[class="n"]').textContent, '1');
            $('button[class="tag"]').click();
            await settle();
            assert.strictEqual($('p[class="tags"]').textContent, '{"tags":{"red":true}}', 'nested lists too');
        JS],
        'IslandFragile' => [[], <<<'JS'
            $('button[class="bad"]').click();
            await settle();
            assert.strictEqual(errors.length, 1, 'a throwing handler is reported');
            assert.strictEqual(errors[0].component, 'IslandFragile');
            assert.strictEqual(errors[0].error.message, 'bad click');
            $('button[class="good"]').click();
            await settle();
            assert.strictEqual($('p[class="n"]').textContent, '1', 'the island keeps working after an error');
        JS],
        'IslandGreeter' => [[], <<<'JS'
            nextFetch = (body) => ({ ok: true, result: 'Hello ' + body.args[0] });
            const input = $('input');
            input.value = 'Zoe';
            input.dispatchEvent({ type: 'input', target: input });
            $('button[class="go"]').click();
            await settle();
            assert.strictEqual($('button[class="go"]').disabled, true, 'state set before the await renders while waiting');
            await wait(40);
            assert.deepStrictEqual(fetchCalls[0], { fn: 'islandGreet', args: ['Zoe'] });
            assert.strictEqual($('p[class="out"]').textContent, 'Hello Zoe');
            assert.strictEqual($('button[class="go"]').disabled, false);

            nextFetch = () => ({ status: 403, ok: false, error: 'Forbidden' });
            $('button[class="go"]').click();
            await wait(40);
            assert.strictEqual($('p[class="out"]').textContent, 'Error: Forbidden', 'server errors can be caught in handlers');
            assert.strictEqual(errors.length, 0);
        JS],
        'IslandToolbar' => [['step' => 5], <<<'JS'
            const [add, reset, plain] = $$('button');
            assert.ok(add.getAttribute('data-pe-h'), 'the child marks the element it attaches the handler to');
            assert.strictEqual(plain.getAttribute('data-pe-h'), null, 'no handler, no marker');
            add.click(); add.click();
            await settle();
            assert.strictEqual($('p[class="count"]').textContent, '10', 'a handler passed to a static child changes the parent state, with captured props');
            reset.click();
            await settle();
            assert.strictEqual($('p[class="count"]').textContent, '0');
            const box = $('input');
            box.dispatchEvent({ type: 'change', target: box });
            box.click();
            await settle();
            assert.strictEqual($('p[class="changes"]').textContent, '1', 'a handler passed to an interactive child');
            assert.ok($('label').textContent.includes('Notify: on'), 'the child keeps its own state and handlers');
            assert.strictEqual(errors.length, 0);
        JS],
        'IslandEditor' => [[], <<<'JS'
            const input = $('input');
            const li = $('li');
            $('button[class="load"]').click();
            await settle();
            assert.strictEqual(input.value, 'a');
            assert.strictEqual($('input'), input, 'the input in a re-rendered block is kept, not replaced');
            input.value = 'zz';
            input.dispatchEvent({ type: 'input', target: input });
            await settle();
            assert.strictEqual($('input'), input, 'typing keeps the same input element, so it keeps focus');
            assert.strictEqual($('p[class="names"]').textContent, 'a,b', '$edit = $list[0] copied the row: editing it leaves the list alone');
            assert.strictEqual($('li'), li, 'list rows are patched in place');
            assert.strictEqual($('textarea').value, 'zz');
            $('button[class="tab"]').click();
            await settle();
            assert.strictEqual($('p[class="other"]').textContent, 'other');
            assert.strictEqual($('input'), null);
            $('button[class="tab"]').click();
            await settle();
            assert.strictEqual($('input').value, 'zz', 'switching back renders the form again');
            assert.strictEqual(errors.length, 0);
        JS],
        'IslandPreview' => [[], <<<'JS'
            assert.strictEqual($('div[class="pv"]').querySelector('p').textContent, 'start', 'the server puts the HTML in, unescaped');
            $('button[class="set"]').click();
            await settle();
            assert.strictEqual($('div[class="pv"]').querySelector('em').textContent, 'new', 'state changes replace the HTML');
            assert.strictEqual($('div[class="live"]').querySelector('b').textContent, 'bold', 'html= in a block');
            $('button[class="add"]').click();
            await settle();
            assert.strictEqual($$('li').length, 2);
            assert.strictEqual($$('li')[1].querySelector('i').textContent, 'b', 'html= in a list row');
            $('button[class="raw"]').click();
            await settle();
            assert.strictEqual($('pre[class="raw"]').textContent, '<em>new</em> & <b>bold</b>', 'text stays escaped');
            assert.strictEqual(errors.length, 0);
        JS],
        'IslandMount' => [[], <<<'JS'
            await settle();
            assert.strictEqual($('p[class="static"]').getAttribute('data-m'), 'yes', 'onMount runs on hydration');
            assert.strictEqual($('span').getAttribute('data-m'), 'b', 'onMount runs for block elements from the server HTML');
            assert.strictEqual($('p[class="counts"]').textContent, '2/0');
            $('button').click();
            await settle();
            assert.strictEqual($('span'), null);
            assert.strictEqual($('p[class="counts"]').textContent, '2/1', 'the cleanup runs when the element is removed');
            $('button').click();
            await settle();
            assert.strictEqual($('span').getAttribute('data-m'), 'b', 'a new element mounts again');
            assert.strictEqual($('p[class="counts"]').textContent, '3/1', 're-rendering does not mount kept elements twice');
            window.__lyn.unmount(document.body);
            await settle();
            assert.strictEqual($('p[class="counts"]').textContent, '3/3', 'leaving the page runs every cleanup');
            assert.strictEqual(errors.length, 0);
        JS],
        'IslandBranchInputs' => [[], <<<'JS'
            await settle();
            $('button').click();
            await settle();
            const input = $('input');
            assert.strictEqual(input.value, '28000');
            assert.strictEqual(input.getAttribute('value'), '28000', 'a reused input does not keep the other branch\'s value attribute');
            assert.strictEqual(input.getAttribute('step'), '500');
            $('button').click();
            await settle();
            assert.strictEqual($('input').getAttribute('value'), '8');
            assert.strictEqual($('input').getAttribute('step'), null);
            assert.strictEqual(errors.length, 0);
        JS],
        'IslandPicker' => [['options' => ['a', '<b>', 'c'], 'initial' => 'c'], <<<'JS'
            assert.strictEqual($('p[class="picked"]').textContent, 'c');
            assert.strictEqual($$('li').length, 3, 'the browser re-renders the server markup on mount');
            $('ul').querySelectorAll('button')[1].click();
            await settle();
            assert.strictEqual($('p[class="picked"]').textContent, '<b>', 'loop variables are captured per row');
            assert.strictEqual($('ul').querySelectorAll('button')[1].getAttribute('class'), 'on');
            assert.strictEqual($('ul').querySelectorAll('button')[0].getAttribute('class'), 'off');
            $('button[class="reset"]').click();
            await settle();
            assert.strictEqual($('p[class="picked"]').textContent, 'c', 'props captured for handlers');
        JS],
    ];

    public function run(): void
    {
        $nodeBin = Os::node();
        if ($nodeBin === '') {
            echo "  (JsIslandTest skipped: node not found)\n";
            return;
        }

        ComponentRegistry::reset();
        $compiled = Lyn::compileSource(self::SOURCE);
        $dir = sys_get_temp_dir() . '/lyn_islands_' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/components.php", $compiled->phpCode);
        // Minified, with what it uses from the runtime first (modules, PHP functions), as pages get it
        file_put_contents("{$dir}/components.js", \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
        require "{$dir}/components.php";

        $editor = (string) ComponentRegistry::render('IslandEditor', []);
        Assert::contains('<option value="y" selected>Y</option>', $editor, 'the server marks the option a select value names');
        Assert::notContains('<select class="pick" value=', $editor);
        Assert::contains('<textarea class="note"></textarea>', $editor, 'a textarea value is its content');
        Assert::contains('<div class="pv" data-pe-html data-pe-e="0"><p>start</p></div>', (string) ComponentRegistry::render('IslandPreview', []), 'html= is the content, unescaped');
        Assert::throws(fn () => Lyn::compileSource("<?php\nfunction Bad(): mixed {\n    return <div html={'<b>x</b>'}>child</div>;\n}\n"), "can't also have children");

        try {
            foreach (self::SCENARIOS as $component => [$props, $scenario]) {
                $html = (string) ComponentRegistry::render($component, $props);
                $this->runScenario($nodeBin, $dir, $component, $html, $scenario);
            }
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    private function runScenario(string $nodeBin, string $dir, string $component, string $html, string $scenario): void
    {
        $fakeDom = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $componentsJs = json_encode("{$dir}/components.js");
        $htmlJson = json_encode($html);
        $script = <<<JS
            const assert = require('assert');
            const { install, settle } = require({$fakeDom});
            const { \$, \$\$, errors } = install({$htmlJson});
            const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
            const fetchCalls = [];
            let nextFetch = () => { throw new Error('unexpected server call'); };
            global.fetch = async (url, opts) => {
              const body = JSON.parse(opts.body);
              fetchCalls.push(body);
              await new Promise((resolve) => setTimeout(resolve, 20));
              const r = nextFetch(body);
              const status = r.status || 200;
              delete r.status;
              return { ok: status < 300, status, text: async () => JSON.stringify(r) };
            };
            console.error = () => {};
            require({$runtime});
            require({$componentsJs});
            (async () => {
            {$scenario}
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
        $file = "{$dir}/scenario_{$component}.js";
        file_put_contents($file, $script);
        $out = [];
        exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "<{$component}> browser scenario failed:\n" . implode("\n", $out) . "\n\nServer HTML:\n{$html}");
    }
}

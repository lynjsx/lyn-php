<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Loader;

/**
 * Components inside markup the browser re-renders: rows of a list over state, branches of a ?: or an if, what a
 * component returns when that depends on state. The browser renders them itself (Emitter::compileComponent), so the
 * server renders them as plain HTML for it to take over (ComponentContext::$plain). PHP renders, Node hydrates
 * (src/Testing/js/fake-dom.js), and each scenario changes state and checks the page.
 */
final class NestedComponentsTest
{
    private const SOURCE = <<<'PHP'
<?php
namespace Nested;

use Lyn\Runtime\Handler;

function Badge(string $label, int $n = 0): mixed
{
    $up = strtoupper($label);
    return <span class="badge">{$up}:{$n}</span>;
}

function Box(mixed $children = null, string $title = ''): mixed
{
    return <section class="box"><h3>{$title}</h3>{$children}</section>;
}

function Counter(int $start = 0, string $name = '', ?Handler $onDone = null): mixed
{
    $c = state($start);
    $big = $c > 3;
    return <div class={$big ? 'counter big' : 'counter'}>
        <b>{$name}</b><span class="v">{$c}</span>
        <button class="inc" onClick={() => $c++}>+</button>
        <button class="done" onClick={$onDone}>done</button>
        {$big ? <Badge label="big" n={$c} /> : null}
    </div>;
}

function NestList(): mixed
{
    $items = state([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
    $show = state(true);
    $done = state([]);
    return <div>
        <div class="list">{array_map(fn($i) => <Counter key={$i['id']} name={$i['name']} start={$i['id']} onDone={() => $done[] = $i['name']} />, $items)}</div>
        <div class="cond">{$show ? <Box title="T"><Badge label="shown" n={count($items)} /><i>kid</i></Box> : <p>hidden</p>}</div>
        <p class="head"><Badge label="rows" n={count($items)} /><Badge label="fixed" n={7} /></p>
        <p class="done">{implode(',', $done)}</p>
        <button class="add" onClick={() => $items[] = ['id' => count($items) + 1, 'name' => 'n' . (count($items) + 1)]}>add</button>
        <button class="rev" onClick={() => $items = array_reverse($items)}>rev</button>
        <button class="drop" onClick={() => $items = array_slice($items, 1)}>drop</button>
        <button class="rename" onClick={() => $items[0]['name'] = 'z'}>rename</button>
        <button class="tog" onClick={() => $show = !$show}>tog</button>
    </div>;
}

/** Several root nodes: the browser and the server put them in a wrapper */
function Pair(string $a): mixed
{
    $on = state(false);
    return <><em>{$a}</em><button class="pair" onClick={() => $on = !$on}>{$on ? 'on' : 'off'}</button><span class="raw" html={$on ? '<b>!</b>' : ''}></span></>;
}

/** What it returns depends on state, and it renders components */
function Switcher(): mixed
{
    $tab = state('a');
    if ($tab === 'a') {
        return <div class="sw"><Pair a="first" /><button class="to-b" onClick={() => $tab = 'b'}>b</button></div>;
    }
    return <div class="sw"><Badge label="tab" n={2} /><button class="to-a" onClick={() => $tab = 'a'}>a</button></div>;
}

/** A component rendering itself */
function Tree(array $node): mixed
{
    $open = state(false);
    return <li class="node"><button class="t" onClick={() => $open = !$open}>{$node['label']}</button>
        {$open ? <ul>{array_map(fn($k) => <Tree node={$k} />, $node['kids'])}</ul> : null}
    </li>;
}

function Forest(): mixed
{
    $roots = state([['label' => 'r', 'kids' => [['label' => 'r1', 'kids' => []], ['label' => 'r2', 'kids' => [['label' => 'r2a', 'kids' => []]]]]]]);
    return <ul class="forest">{array_map(fn($r) => <Tree node={$r} />, $roots)}</ul>;
}

/** Shared state, in an island and in a component the browser renders */
function Cart(): mixed
{
    $cart = context('cart', []);
    return <span class="cart">{count($cart)}<button class="buy" onClick={() => $cart[] = 'x'}>buy</button></span>;
}

function Shop(): mixed
{
    $cart = context('cart', []);
    $carts = state(1);
    return <div><p class="total">{count($cart)}</p>
        <div class="carts">{array_map(fn($i) => <Cart key={$i} />, range(1, $carts))}</div>
        <button class="more" onClick={() => $carts++}>more</button>
    </div>;
}

/** Every prop as one array; props that change keep the child's own state */
function Tag(array $props): mixed
{
    $hits = state(0);
    return <a class="tag" onClick={() => $hits++}>{$props['label']}#{$hits}</a>;
}

function Tags(): mixed
{
    $prefix = state('p');
    return <div class="tags">{array_map(fn($n) => <Tag key={$n} label={$prefix . $n} />, [1, 2])}
        <button class="prefix" onClick={() => $prefix = 'q'}>q</button>
    </div>;
}

function boom(int $d): int
{
    if ($d === 0) {
        throw new \RuntimeException('zero');
    }
    return $d;
}

/** Runs on the server (the browser has no files): the page carries its result */
function onDisk(string $f): string
{
    return file_exists($f) ? 'yes' : 'no';
}

function Fragile(int $d): mixed
{
    return <i class="fragile">{boom($d)}</i>;
}

/** Its initial state and its markup can fail; what it returns has another root when it opens */
function Sturdy(int $d, int $at = 1): mixed
{
    $n = state(boom($at));
    $open = state(false);
    if ($open) {
        return <p class="sturdy">{$n}/{boom($d)}<input class="focus" onMount={(el) => el.setAttribute('data-mounted', 'yes')} /></p>;
    }
    return <div class="sturdy" onMouseDown={() => $n++} onClick={() => $open = true}>{$n}/{boom($d)}</div>;
}

function Risky(): mixed
{
    $d = state(1);
    $at = state(1);
    $rows = state([1]);
    return <div>
        <div class="f">{array_map(fn($r) => <Fragile d={$d} />, $rows)}</div>
        <div class="s">{array_map(fn($r) => <Sturdy key={$r} d={$d} at={$at} />, $rows)}</div>
        <button class="zero" onClick={() => $d = 0}>0</button>
        <button class="one" onClick={() => $d = 1}>1</button>
        <button class="bad" onClick={() => { $at = 0; $rows[] = 2; }}>bad</button>
        <button class="clear" onClick={() => $rows = []}>clear</button>
    </div>;
}

function Shout(string $children, bool $loud = false): mixed
{
    return <b class="shout">{$loud ? strtoupper($children) : $children}</b>;
}

function Panel(mixed $actions = null, mixed $children = null): mixed
{
    return <div class="panel">{$actions}{$children}</div>;
}

function Btn(string $label, ?Handler $onPress = null): mixed
{
    return <button class="btn" onClick={$onPress}>{$label}</button>;
}

/** Passes a handler to a component in its own markup, which stays put */
function Stepper(): mixed
{
    $v = state(0);
    return <span class="stepper">{$v}<Btn label="+" onPress={() => $v++} /></span>;
}

function Disk(string $f): mixed
{
    return <em class="disk">{onDisk($f)}</em>;
}

function Kinds(): mixed
{
    $n = state(1);
    $clicks = state(0);
    return <div>
        <div class="k">{$n > 0 ? <Shout loud>hey</Shout> : null}{$n > 0 ? <Shout>{'v' . $n}</Shout> : null}{$n > 0 ? <Box title="m">a {$n} <u>b</u></Box> : null}</div>
        <div class="p">{$n > 0 ? <Panel actions={<button class="act" onClick={() => $clicks++}>act</button>} /> : null}</div>
        <div class="st">{$n > 0 ? <Stepper /> : null}</div>
        <div class="d">{$n > 0 ? <Disk f="/nonexistent/lyn" /> : null}</div>
        <p class="clicks">{$clicks}</p>
        <button class="up" onClick={() => $n++}>up</button>
    </div>;
}
PHP;

    public function run(): void
    {
        ComponentRegistry::reset();
        $compiled = Lyn::compileSource(self::SOURCE);
        $dir = sys_get_temp_dir() . '/lyn_nested_' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/components.php", $compiled->phpCode);
        file_put_contents("{$dir}/components.js", \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
        require "{$dir}/components.php";
        try {
            $this->serverHtml();
            $this->compiledCode($compiled->jsCode);
            $this->errors();
            $nodeBin = Os::node();
            if ($nodeBin === '') {
                echo "  (NestedComponentsTest browser scenarios skipped: node not found)\n";
            }
            foreach ($nodeBin === '' ? [] : $this->scenarios() as $name => [$component, $js, $edit]) {
                ComponentRegistry::resetRenderSession();
                $html = (string) ComponentRegistry::render('Nested\\' . $component);
                $this->runScenario($nodeBin, $dir, $name, $edit === null ? $html : $edit($html), $js);
            }
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
        $this->acrossFiles();
        $this->staleSymbols();
    }

    /** Inside a block, components are plain HTML: one with state carries it, and only the island is an island. */
    private function serverHtml(): void
    {
        ComponentRegistry::resetRenderSession();
        $html = (string) ComponentRegistry::render('Nested\NestList');
        Assert::same(1, substr_count($html, 'data-pe-id='), 'one island: the components inside its blocks are the browser\'s to render');
        Assert::same(1, substr_count($html, 'data-pe-state='), $html);
        Assert::contains('<div data-pe-s="{&quot;c&quot;:1}" class="counter"><b>a</b><span class="v">1</span><button class="inc">+</button><button class="done">done</button></div>', $html, 'a component with state: plain HTML with its state on its root, no element ids or handler marks');
        Assert::contains('<section class="box"><h3>T</h3><span class="badge">SHOWN:2</span><i>kid</i></section>', $html, 'one without state: plain HTML');
        $block = substr($html, (int) strpos($html, '<!--pe:b:0-->') + 13, (int) strpos($html, '<!--/pe:b:0-->') - (int) strpos($html, '<!--pe:b:0-->') - 13);
        Assert::notContains('<!--', $block, 'no markers inside');
        Assert::contains('<p class="head"><!--pe:b:2--><span class="badge">ROWS:2</span><!--/pe:b:2--><span class="badge">FIXED:7</span></p>', $html, 'a component whose props read state is a block; one whose props don\'t is not');
        $scripts = ComponentRegistry::collectScripts();
        Assert::contains('register("Nested\\\\NestList"', $scripts);
        Assert::notContains('register("Nested\\\\Counter"', $scripts, 'only the island registers: the components\' code comes with it');
        Assert::contains('__pe.fn["Nested\\\\Counter"]={', $scripts);

        ComponentRegistry::resetRenderSession();
        $html = (string) ComponentRegistry::render('Nested\Kinds');
        Assert::contains('"calls":{"Nested\\\\onDisk:[\\u0022\\/nonexistent\\/lyn\\u0022]":"no"}', $html, 'what a server function gave a component inside, for the browser\'s first render');
        Assert::contains('<span data-pe-s="{&quot;v&quot;:0}" class="stepper">0<button class="btn">+</button></span>', $html, 'a handler passed on inside it: the browser attaches it');

        $context = new \Lyn\Runtime\ComponentContext('Odd', 'pe-1', plain: true);
        $context->state('v', new class () implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return fopen('php://memory', 'r');
            }
        });
        Assert::throws(static fn () => $context->wrapOutput(new \Lyn\Runtime\RawHtml('<i></i>')), "<Odd>: its state can't be encoded as JSON");
        // INF (and NAN) are null, as JSON.stringify writes them
        $context = new \Lyn\Runtime\ComponentContext('Odd', 'pe-2', plain: true);
        $context->state('v', new class () implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return [INF, 2];
            }
        });
        Assert::contains('data-pe-s="{&quot;v&quot;:[null,2]}"', (string) $context->wrapOutput(new \Lyn\Runtime\RawHtml('<i></i>')));

        ComponentRegistry::resetRenderSession();
        $html = (string) ComponentRegistry::render('Nested\Switcher');
        Assert::contains('<div data-pe-s="{&quot;on&quot;:false}" style="display:contents"><em>first</em><button class="pair">off</button><span class="raw" data-pe-html></span></div>', $html, 'several roots: a wrapper carries the state');
    }

    private function compiledCode(string $js): void
    {
        Assert::contains('__pe.c(__pe.fn["Nested\\\\Counter"], { "name": $i["name"], "start": $i["id"], "onDone": (s, p, e) => {', $js, 'a component in a list: its props, handlers among them');
        Assert::contains('}, undefined, $i["id"])', $js, 'and its key');
        Assert::contains("__pe.fn[\"Nested\\\\Badge\"] = {\n  name: \"Nested\\\\Badge\",\n  d: () => ({ \"n\": 0 }),\n  render: (s, p) => __pe.h(\"span\", { \"class\": \"badge\" }, __pe.php.strtoupper(p.label), \":\", p.n)\n}", $js, 'without state: defaults and markup; what it assigns is computed where it is read');
        Assert::contains('init: (p) => {', $js, 'with state: its initial state from its props');
        Assert::contains('}, p.onDone, ', $js, 'a handler prop passed on to an element');
        Assert::contains('all: 1', $js, 'every prop as one array');
        Assert::contains('context: {"cart":"cart"}', $js);
        Assert::true(preg_match('/__pe\.fn\["Nested\\\\\\\\Tree"\] = \{\n(?:  .*\n)*?.*__pe\.c\(__pe\.fn\["Nested\\\\\\\\Tree"\], /', $js) === 1, 'a component rendering itself');
    }

    private function errors(): void
    {
        $cases = [
            'unknown component' => [
                "<?php\nfunction C(): mixed {\n    \$n = state([1]);\n    return <ul>{array_map(fn(\$x) => <Nope v={\$x} />, \$n)}</ul>;\n}",
                'Unknown component <Nope>',
            ],
            'a value the browser has no value for' => [
                "<?php\nfunction Item(): mixed { foreach ([1] as \$v) {} return <li>{\$v}</li>; }\nfunction C(): mixed {\n    \$n = state([1]);\n    return <ul>{array_map(fn(\$x) => <Item />, \$n)}</ul>;\n}",
                '<Item> is inside markup that re-renders in the browser, so the browser renders it, but: $v is changed in a loop',
            ],
            'a value never assigned' => [
                "<?php\nfunction Item(): mixed { return <li>{\$nope}</li>; }\nfunction C(): mixed {\n    \$n = state([1]);\n    return <ul>{array_map(fn(\$x) => <Item />, \$n)}</ul>;\n}",
                "\$nope isn't assigned at the top of <Item>, so the browser has no value for it",
            ],
            'what a component inside it can\'t render' => [
                "<?php\nfunction Leaf(): mixed { return <i>{\$_GET['x']}</i>; }\nfunction Item(): mixed { return <li><Leaf /></li>; }\nfunction C(): mixed {\n    \$n = state([1]);\n    return <ul>{array_map(fn(\$x) => <Item />, \$n)}</ul>;\n}",
                '<Item> is inside markup that re-renders in the browser, so the browser renders it, but: <Leaf> is inside markup that re-renders in the browser, so the browser renders it, but: $_GET is not available in the browser',
            ],
        ];
        $php = Lyn::compileSource("<?php\nfunction oops(): string { return \$nope; }\nfunction C(): mixed { return <p>{oops()}</p>; }")->phpCode;
        Assert::contains("ComponentRegistry::rememberIfTakenOver('oops', oops(...), )", $php, 'a function with a mistake, which the browser can\'t run: it runs on the server');

        foreach ($cases as $name => [$source, $message]) {
            try {
                Lyn::compileSource($source);
                Assert::true(false, "{$name}: expected a CompileError");
            } catch (\Lyn\Compiler\CompileError $e) {
                Assert::contains($message, $e->getMessage(), $name);
            }
        }
    }

    /**
     * A component in another file: its browser code comes with the file whose markup the browser re-renders it in,
     * which compiles again when its body changes; a file rendering it on the server only doesn't.
     */
    private function acrossFiles(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_nested_files_' . bin2hex(random_bytes(4));
        mkdir("{$dir}/ui", 0777, true);
        $dir = (string) realpath($dir);
        $write = static function (string $file, string $code) use ($dir): void {
            file_put_contents("{$dir}/ui/{$file}", "<?php\nnamespace Nf\\Ui;\n\n{$code}\n");
            touch("{$dir}/ui/{$file}", time() + random_int(1, 1000)); // (seen as changed)
        };
        $write('Item.lyn', "function Item(string \$t): mixed { \$n = state(0); return <li onClick={() => \$n++}>{\$t}:{\$n}</li>; }");
        $write('ListPage.lyn', "function ListPage(): mixed { \$rows = state(['a']); return <ul>{array_map(fn(\$r) => <Item t={\$r} />, \$rows)}</ul>; }");
        $write('Fixed.lyn', "function Fixed(): mixed { return <ul><Item t=\"s\" /></ul>; }");
        try {
            $project = new Project(["{$dir}/ui" => 'Nf\Ui'], "{$dir}/cache", $dir);
            $project->refresh();
            $html = (string) $project->render('Nf\Ui\ListPage');
            Assert::contains('<li data-pe-s="{&quot;n&quot;:0}">a:0</li>', $html);
            Assert::contains('__pe.fn["Nf\\\\Ui\\\\Item"]={', ComponentRegistry::collectScripts(), 'the component\'s browser code comes with the page\'s');

            $write('Item.lyn', "function Item(string \$t): mixed { \$n = state(1); return <li onClick={() => \$n++}>{\$t}={\$n}</li>; }");
            $project->refresh();
            Assert::same(['ui/Item.lyn', 'ui/ListPage.lyn'], self::sorted($project->recompiled()), 'a body change compiles the file that renders it in the browser');

            $write('Item.lyn', "function Item(string \$t): mixed { return <li>{\$_GET['t']}</li>; }");
            $project->refresh();
            $problems = array_map(static fn (\Lyn\Compiler\CompileError $e): string => $e->getMessage(), $project->problems());
            Assert::same(['ui/ListPage.lyn:4:84: <Item> is inside markup that re-renders in the browser, so the browser renders it, but at ui/Item.lyn:4:47: $_GET is not available in the browser; read it on the server and pass the value down'], $problems);
        } finally {
            Loader::use(null);
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($dir);
        }
    }

    /** A component another file declares, gone from that file since the project's symbols were read. */
    private function staleSymbols(): void
    {
        $page = \Lyn\Compiler\Project\SourceUnit::parse("<?php\nfunction Page(): mixed {\n    \$n = state([1]);\n    return <ul>{array_map(fn(\$x) => <Card />, \$n)}</ul>;\n}\n", '/app/page.lyn');
        $before = \Lyn\Compiler\Project\SourceUnit::parse("<?php\nfunction Card(): mixed { return <li>c</li>; }\n", '/app/card.lyn');
        $after = \Lyn\Compiler\Project\SourceUnit::parse("<?php\nfunction Tile(): mixed { return <li>c</li>; }\n", '/app/card.lyn');
        $session = new \Lyn\Compiler\Project\CompileSession(\Lyn\Compiler\Project\SymbolTable::of([...$page->symbols(), ...$before->symbols()]), static fn (string $path): \Lyn\Compiler\Project\SourceUnit => $after);
        try {
            (new \Lyn\Compiler\FileCompiler())->compileUnit($page, $session);
            Assert::true(false, 'Expected a CompileError for a component that is gone');
        } catch (\Lyn\Compiler\CompileError $e) {
            Assert::same('<Card> could not be found in /app/card.lyn', $e->reason);
        }
    }

    /** @return list<string> */
    private static function sorted(array $names): array
    {
        sort($names);
        return $names;
    }

    /** @return array<string, array{0: string, 1: string, 2: (callable(string): string)|null}> component, scenario, an edit of the server HTML */
    private function scenarios(): array
    {
        return [
            'list of components with state' => ['NestList', <<<'JS'
                const show = () => $$('.counter').map((c) => c.querySelector('b').textContent + '=' + c.querySelector('.v').textContent + (c.querySelector('.badge') ? '[' + c.querySelector('.badge').textContent + ']' : '')).join(' ');
                assert.strictEqual(show(), 'a=1 b=2', 'the server\'s state');
                assert.strictEqual($$('[data-pe-s]').length, 0, 'taken over');
                $$('.inc')[0].click(); await settle();
                assert.strictEqual(show(), 'a=2 b=2', 'its own state');
                $('.add').click(); await settle();
                assert.strictEqual(show(), 'a=2 b=2 n3=3', 'a new row: its state from its props');
                assert.deepStrictEqual($$('.counter').map((c) => c.__lynC.ctx.component.split('\\').pop() + ':' + c.__lynC.ctx.state.c + ':' + (c.__lynC.owner.el === c)), ['Counter:2:true', 'Counter:2:true', 'Counter:3:true'], 'each root element has its component, taken over or built here (for the DevTools extension)');
                assert.strictEqual($('.badge').textContent, 'SHOWN:3', 'props from state reach a component without state');
                assert.strictEqual($('.head').textContent, 'ROWS:3FIXED:7', 'also outside a block, in the island\'s own markup');
                const a = $$('.counter')[0];
                $('.rev').click(); await settle();
                assert.strictEqual(show(), 'n3=3 b=2 a=2', 'keyed rows move with their state');
                assert.strictEqual($$('.counter')[2], a, 'and their nodes');
                $$('button.done')[2].click(); $$('button.done')[0].click(); await settle();
                assert.strictEqual($('p.done').textContent, 'a,n3', 'a handler prop changes its owner\'s state');
                $$('.inc')[2].click(); $$('.inc')[2].click(); await settle();
                assert.strictEqual(show(), 'n3=3 b=2 a=4[BIG:4]', 'a component it renders, from its state');
                $('.rename').click(); await settle();
                assert.strictEqual(show(), 'z=3 b=2 a=4[BIG:4]', 'new props, the same state');
                $('.drop').click(); await settle();
                assert.strictEqual(show(), 'b=2 a=4[BIG:4]');
                assert.strictEqual(a.isConnected, true);
                $('.tog').click(); await settle();
                assert.strictEqual($('.cond').textContent, 'hidden');
                $('.tog').click(); await settle();
                assert.strictEqual($('.cond').textContent, 'TSHOWN:2kid', 'children');
                assert.strictEqual(errors.length, 0, JSON.stringify(errors.map((e) => String(e.error))));
                JS, null],
            'what a component returns, with components' => ['Switcher', <<<'JS'
                assert.strictEqual($('.sw').textContent, 'firstoffb');
                $('.pair').click(); await settle();
                assert.strictEqual($('.sw').textContent, 'firston!b', 'several roots, in a wrapper');
                assert.strictEqual($('.raw').querySelector('b').textContent, '!', 'trusted HTML, in its own update');
                $('.to-b').click(); await settle();
                assert.strictEqual($('.sw').textContent, 'TAB:2a');
                $('.to-a').click(); await settle();
                assert.strictEqual($('.sw').textContent, 'firstoffb', 'a new one starts again');
                assert.strictEqual(errors.length, 0, JSON.stringify(errors.map((e) => String(e.error))));
                JS, null],
            'a component rendering itself' => ['Forest', <<<'JS'
                const labels = () => $$('.t').map((b) => b.textContent).join(',');
                assert.strictEqual(labels(), 'r');
                $$('.t')[0].click(); await settle();
                assert.strictEqual(labels(), 'r,r1,r2');
                $$('.t')[2].click(); await settle();
                assert.strictEqual(labels(), 'r,r1,r2,r2a');
                $$('.t')[0].click(); await settle();
                assert.strictEqual(labels(), 'r');
                assert.strictEqual(errors.length, 0, JSON.stringify(errors.map((e) => String(e.error))));
                JS, null],
            'shared state' => ['Shop', <<<'JS'
                $('.more').click(); await settle();
                assert.strictEqual($$('.cart').length, 2);
                $$('.buy')[1].click(); await settle();
                assert.strictEqual($('.total').textContent, '1', 'the island sees what a component the browser rendered changed');
                assert.deepStrictEqual($$('.cart').map((c) => c.textContent), ['1buy', '1buy']);
                assert.strictEqual(errors.length, 0, JSON.stringify(errors.map((e) => String(e.error))));
                JS, null],
            'components that fail' => ['Risky', <<<'JS'
                const text = (sel) => $$(sel).map((n) => n.textContent).join('|');
                assert.strictEqual(text('.f') + ' ' + text('.s'), '1 1/1');
                $('.sturdy').click(); await settle();
                assert.strictEqual($('.sturdy').tagName, 'P', 'another root takes its place');
                assert.strictEqual($('.sturdy').textContent, '1/1');
                assert.strictEqual($('input.focus').getAttribute('data-mounted'), 'yes', 'onMount, in its own update');
                $('.zero').click(); await settle();
                assert.strictEqual(text('.f') + ' ' + text('.s'), ' 1/1', 'one without state that fails shows nothing; one with state keeps what it showed');
                assert.strictEqual(errors.length, 2);
                $('.one').click(); await settle();
                assert.strictEqual(text('.f') + ' ' + text('.s'), '1 1/1');
                $('.zero').click(); await settle();
                $('.bad').click(); await settle();
                const rows = $('.s').childNodes.filter((n) => n.nodeType === 1);
                assert.deepStrictEqual([rows.length, rows[1].getAttribute('style'), rows[1].childNodes.length], [2, 'display:contents', 0], 'a new one whose state and markup fail: an empty wrapper');
                $('.one').click(); await settle();
                assert.strictEqual(text('.s'), '1/1/1', 'its markup when it can: no state');
                const count = errors.length;
                $('.clear').click();
                $('div.sturdy').dispatchEvent({ type: 'mousedown' });
                await settle();
                assert.strictEqual(text('.s'), '', 'gone before its own update');
                assert.strictEqual(errors.length, count);
                JS, null],
            'children and props of every kind' => ['Kinds', <<<'JS'
                const k = () => $('.k').textContent;
                assert.strictEqual(k(), 'HEYv1ma 1 b');
                $('.up').click(); await settle();
                assert.strictEqual(k(), 'HEYv2ma 2 b', 'a lone text, a lone value, text and values and markup');
                $('.act').click(); await settle();
                assert.strictEqual($('.clicks').textContent, '1', 'markup with a handler, given as a prop: the handler is its writer\'s');
                $('.btn').click(); await settle();
                assert.strictEqual($('.stepper').textContent, '1+', 'a handler passed to a component inside it');
                assert.strictEqual($('.disk').textContent, 'no', 'a server function\'s value, as the page brought it');
                assert.strictEqual(errors.length, 0, JSON.stringify(errors.map((e) => String(e.error))));
                JS, null],
            'every prop as one array' => ['Tags', <<<'JS'
                assert.deepStrictEqual($$('.tag').map((t) => t.textContent), ['p1#0', 'p2#0']);
                $$('.tag')[1].click(); await settle();
                $('.prefix').click(); await settle();
                assert.deepStrictEqual($$('.tag').map((t) => t.textContent), ['q1#0', 'q2#1'], 'new props, its own state kept');
                assert.strictEqual(errors.length, 0, JSON.stringify(errors.map((e) => String(e.error))));
                JS, null],
            'state the page garbled' => ['Tags', <<<'JS'
                assert.strictEqual(errors.length, 1, 'reported');
                $$('.tag')[0].click(); await settle();
                assert.deepStrictEqual($$('.tag').map((t) => t.textContent), ['p1#1', 'p2#5'], 'its initial state, from its props');
                JS, static fn (string $html): string => (string) preg_replace('/data-pe-s="[^"]*"/', 'data-pe-s="{oops"', (string) preg_replace('/(data-pe-s="\{&quot;hits&quot;:)0/', '${1}5', $html), 1)],
        ];
    }

    private function runScenario(string $nodeBin, string $dir, string $name, string $html, string $scenario): void
    {
        $fakeDom = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $componentsJs = json_encode("{$dir}/components.js");
        $htmlJson = json_encode($html);
        $script = <<<JS
            const assert = require('assert');
            const { install, settle } = require({$fakeDom});
            const { \$, errors } = install({$htmlJson});
            const \$\$ = (sel) => Array.from(document.body.querySelectorAll(sel));
            console.error = () => {};
            require({$runtime});
            require({$componentsJs});
            (async () => {
            {$scenario}
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
        $file = "{$dir}/scenario_" . preg_replace('/\W+/', '_', $name) . '.js';
        file_put_contents($file, $script);
        $out = [];
        exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "nested components scenario '{$name}' failed:\n" . implode("\n", $out) . "\n\nServer HTML:\n{$html}");
    }
}

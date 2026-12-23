<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Runtime\ComponentRegistry;

/**
 * The blocks runtime module (runtime/blocks.js): markup the browser re-renders. PHP renders a component, Node
 * hydrates that HTML with the compiled JavaScript (src/Testing/js/fake-dom.js stands in for the DOM), and each scenario
 * changes the island's state and checks the page: keyed lists (row templates), lists of elements matched by key or
 * by position, templates, events, focus, and server HTML that is out of step with the state it came with.
 */
final class BlocksTest
{
    private const SOURCE = <<<'PHP'
<?php
function blocksRows(): array
{
    $rows = [];
    foreach ([1, 2, 3, 4, 5] as $id) {
        $rows[] = ['id' => $id, 'n' => 'n' . $id, 'c' => '', 't' => null, 'm' => false, 'v' => null, 'ty' => 'text'];
    }
    $rows[1]['c'] = 'on';
    $rows[1]['t'] = 'tip';
    $rows[1]['m'] = true;
    $rows[2]['v'] = 5;
    $rows[2]['c'] = null;
    $rows[3]['v'] = 1.5;
    $rows[3]['c'] = ['a', 'b'];
    $rows[4]['m'] = true;
    $rows[4]['v'] = '';
    return $rows;
}

function BlocksLists(): mixed
{
    $rows = state(blocksRows());
    $hits = state([]);
    $on = state(true);
    return <div>
        <ul class="text">{array_map(fn($r) => <li key={$r['id']} class={$r['c']} title={$r['t']}><b>{$r['n']}</b><button onClick={() => $hits[] = $r['n']}>x</button></li>, $rows)}</ul>
        <ul class="mark">{array_map(fn($r) => <li key={$r['id']}><b>{$r['n']}</b>{$r['m'] ? <i>{$r['n']}</i> : $r['v']}</li>, $rows)}</ul>
        <ul class="shift">{array_map(fn($r) => <li key={$r['id']} class={$r['c']} title={$r['t']}>{$r['m'] ? <u>m</u> : null}<b>{$r['n']}</b><i>{$r['v']}</i></li>, $rows)}</ul>
        <ul class="bare">{array_map(fn($r) => <li key={$r['id']}><b>row</b><i>!</i></li>, $rows)}</ul>
        <p class="fields">{array_map(fn($r) => <input key={$r['id']} type={$r['ty']} value={$r['n']} />, $rows)}</p>
        <ul class="tpl">{array_map(function ($r) { $n = $r['n']; return <li key={$r['id']}><b>{$n}</b></li>; }, $rows)}</ul>
        <ul class="plain">{array_map(fn($r) => <li><b>{$r['n']}</b><i>{$r['id']}</i></li>, $rows)}</ul>
        <div class="mixed">{$on ? <ol><input class="head" />{array_map(fn($r) => <li key={$r['id']}><input value={$r['n']} /></li>, $rows)}</ol> : null}</div>
        <p class="hits">{implode(',', $hits)}</p>
    </div>;
}

function BlocksRowEvents(): mixed
{
    $a = state([['id' => 1, 'n' => 'a1'], ['id' => 2, 'n' => 'a2']]);
    $b = state([['id' => 1, 'n' => 'b1']]);
    $showA = state(true);
    $log = state([]);
    return <div>
        <ul class="twins">{$showA ? array_map(fn($r) => <li key={$r['id']}><button onClick={() => $log[] = $r['n']} onDblClick={(e) => { e.stopPropagation(); $log[] = 'dbl ' . $r['n']; }}>{$r['n']}</button></li>, $a) : null}{array_map(fn($r) => <li key={$r['id']}><button onClick={() => $log[] = $r['n']} onDblClick={(e) => { e.stopPropagation(); $log[] = 'dbl ' . $r['n']; }}>{$r['n']}</button></li>, $b)}</ul>
        <div class="outer">{array_map(fn($r) => <p key={$r['id']}><button onClick={() => $log[] = 'outer ' . $r['n']}>{$r['n']}</button></p>, $a)}<section><div>{array_map(fn($r) => <p key={$r['id']}><button onClick={() => $log[] = 'inner ' . $r['n']}>{$r['n']}</button></p>, $b)}</div><div>{array_map(fn($r) => <p key={$r['id']}><a onClick={() => $log[] = 'link ' . $r['n']}>{$r['n']}</a></p>, $b)}</div></section></div>
        <p class="log">{implode('|', $log)}</p>
    </div>;
}

function BlocksSwitch(): mixed
{
    $rows = state([['id' => 1, 'n' => 'a'], ['id' => 2, 'n' => 'b']]);
    $mode = state('b');
    return <div>
        <ul>{$mode === 'b' ? array_map(fn($r) => <li key={$r['id']}><b>{$r['n']}</b></li>, $rows) : ($mode === 'i' ? array_map(fn($r) => <li key={$r['id']}><i>{$r['n']}</i></li>, $rows) : <li>none</li>)}</ul>
        <ol>{$mode === 'none' ? <li>empty</li> : array_map(fn($r) => <li key={$r['id']}><b>{$r['n']}</b></li>, $rows)}</ol>
    </div>;
}

function BlocksBig(): mixed
{
    $rows = state([]);
    return <div>
        <ul>{array_map(fn($r) => <li key={$r['id']}><b>{$r['n']}</b></li>, $rows)}</ul>
    </div>;
}

function BlocksMarkup(): mixed
{
    $on = state(true);
    $items = state([1, 2, 3, 4, 5, 6, 7, 8, 9]);
    $map = state(['a' => 'x', 'b' => 'y']);
    $color = state('red');
    $v = state('a');
    $checked = state(true);
    $html = state(null);
    $clicks = state(0);
    $f = state(1.5);
    $el = state(null);
    $k = state('a');
    $rows = state([['id' => 1, 'n' => 'a'], ['id' => 2, 'n' => 'b']]);
    $pick = state('y');
    $mk = state(true);
    $mounted = state(0);
    return <div>
        <p class="pick">{$on ? <select value={$pick}><option value="x">X</option><option value="y">Y</option></select> : null}</p>
        <div class="holes">{$on ? <section><b>{$mk ? <u>{$v}</u> : $v}</b><i>{$f}</i><a>{$k}</a><a>{$k}</a><a>{$k}</a></section> : null}</div>
        <p class="frag">{$on ? <><b onMount={(el) => $mounted++}>x</b><i onClick={() => $mounted += 100}>y</i></> : null}</p>
        <p class="mounted">{$mounted}</p>
        <p class="style">{$on ? <span style={['color' => $color]}>s</span> : null}</p>
        <p class="ev">{$on ? <a title="on" onClick={() => $clicks++}>on</a> : <a>off</a>}</p>
        <p class="mnt">{$on ? <b onMount={(el) => $clicks += 10}>m</b> : <b>m</b>}</p>
        <p class="field">{$on ? <input value={$v} /> : null}{$on ? <input type="checkbox" checked={$checked} /> : null}</p>
        <div class="raw">{$on ? <><div html={$html}></div><div html={'<i>' . $k . '</i>'}></div></> : null}</div>
        <ul class="many">{array_map(fn($x) => <li>{$x}</li>, $items)}</ul>
        <div class="nest">{$on ? <ul>{array_map(fn($x) => <li>{$x}</li>, $items)}</ul> : null}</div>
        <div class="deep">{$on ? <div title={$v} class={$on ? '' : 'off'}><p><b>{$f}</b></p><p><b>{$f}</b><b><i>{$f}</i></b></p></div> : null}</div>
        <div class="inlist">{$on ? <ul><input />{array_map(fn($r) => <li key={$r['id']}><b>{$r['n']}</b><button onClick={() => $clicks += 100}>x</button></li>, $rows)}</ul> : null}</div>
        <div class="flat">{$on ? <p><b>static</b><i>{$v}</i></p> : <p><b>static</b>{$f}</p>}</div>
        <ul class="assoc">{array_map(fn($x) => <li>{$x}</li>, $map)}</ul>
        <div class="node">{$el ? $el : <b>none</b>}</div>
        <button class="make" onClick={() => $el = document.createElement('hr')}>make</button>
        <div class="match">{match($k) { 'a' => <b>a</b>, 'b' => <i>b</i> }}</div>
        <p class="clicks">{$clicks}</p>
    </div>;
}

function BlocksFilled(): mixed
{
    $t = state('saved text');
    $lines = state("\r\nsecond\r\nthird");
    $none = state(null);
    $n = state(0);
    $own = state('its own');
    $pick = state('b');
    $open = state(true);
    $rows = state([['id' => 1, 'n' => 'one'], ['id' => 2, 'n' => 'two']]);
    return <form>
        <p>{$open ? <b>{$n}<textarea class="value" value={$t} onInput={fn($ev) => $t = $ev->target->value}></textarea></b> : <i>closed</i>}</p>
        <p>{$open ? <b>{$n}<textarea class="lines" value={$lines}></textarea><textarea class="empty" value={$none}></textarea></b> : null}</p>
        <p>{$open ? <b>{$n}<textarea class="child">{$t}</textarea><textarea class="both" value={$t}>child {$n}</textarea>{$own ? <textarea class="own" value={$own}></textarea> : <textarea class="own">child {$n}</textarea>}</b> : null}</p>
        <p>{$open ? <b>{$n}<select class="pick" value={$pick}><option value="a">A</option><option value="b">B</option></select><select class="mark"><option value="a">A</option><option value="b" selected={$pick === 'b'}>B</option></select></b> : null}</p>
        <div>{array_map(fn($r) => <p key={$r['id']}>{$r['n']}<textarea class={'row' . $r['id']} value={$r['n']}></textarea></p>, $rows)}</div>
        <div>{$open ? <section><b>{$n}</b><em>{$t}</em><i><textarea class="beside" value={$t}></textarea></i></section> : null}</div>
        <div>{$open ? <section><b>x</b><i>{$n}</i>{$t !== '' ? <u><textarea class="hole" value={$t}></textarea><textarea class="holechild">{$t}</textarea></u> : null}</section> : null}</div>
    </form>;
}

function BlocksStale(): mixed
{
    $on = state(true);
    $word = state('new');
    $rows = state([['id' => 1, 'n' => 'a'], ['id' => 2, 'n' => 'b']]);
    $items = state(['p', 'q']);
    return <div>
        <p class="kind">{$on ? <b>yes</b> : 'no'}</p>
        <p class="word">{$on ? <>{$word}<b>x</b></> : null}</p>
        <ul class="extra">{array_map(fn($x) => <li><input value={$x} /></li>, $items)}</ul>
        <ol class="short">{array_map(fn($x) => <li><input value={$x} /></li>, $items)}</ol>
        <div class="card">{$on ? <div><b>{$word}</b><button class="go">go</button></div> : null}</div>
        <ul class="rows">{array_map(fn($r) => <li key={$r['id']}><button>{$r['n']}</button></li>, $rows)}</ul>
        <div class="gone">{$on ? <b>here</b> : null}</div>
        <p class="was">{$on ? 'text' : <span><button>b</button></span>}{$on ? 'text' : <button>b</button>}</p>
    </div>;
}

// A focused row that moves keeps its focus and caret (doc-challenge DC-07): rows of a compiled template, and rows
// the browser matches as elements (here, after another child of the list)
function BlocksFocusMove(): mixed
{
    $rows = state([['id' => 1, 'n' => 'a'], ['id' => 2, 'n' => 'b'], ['id' => 3, 'n' => 'c'], ['id' => 4, 'n' => 'd']]);
    $on = state(true);
    return <div>
        <ul class="tl">{array_map(fn($r) => <li key={$r['id']}><input value={$r['n']} /></li>, $rows)}</ul>
        <div class="vn">{$on ? <ol><input class="head" />{array_map(fn($r) => <li key={$r['id']}><input value={$r['n']} /></li>, $rows)}</ol> : null}</div>
    </div>;
}

function BlocksNumbers(): mixed
{
    $big = state(9007199254740993);
    $rows = state([['id' => 1, 'v' => 9007199254740993], ['id' => 2, 'v' => 5]]);
    $c = state(0);
    return <div>
        <p class="big">{$big}</p>
        <p class="other">{$c}</p>
        <ul class="nums">{array_map(fn($r) => <li key={$r['id']}><b>{$r['v']}</b></li>, $rows)}</ul>
    </div>;
}

// Text that mixes several values with text, in a block: the server writes it as one text node, the browser has a
// text node per value and per piece of text between them. ul.map has rows of a compiled template (rebuilt on
// hydration), div.vn rows the browser matches as elements, div.tplc a template in a condition.
function BlocksMixedText(): mixed
{
    $whole = state(2.0);
    $big = state(9007199254740993);
    $n = state(0);
    $empty = state('');
    $on = state(true);
    $rows = state([['id' => 1, 'a' => 9007199254740993, 'b' => 'x'], ['id' => 2, 'a' => 5, 'b' => 'y'], ['id' => 3, 'a' => 2.0, 'b' => 'z']]);
    return <div>
        <p class="cond">{$on ? <b>{$whole} {$big}</b> : null}</p>
        <p class="pair">{$on ? <b>{$n}{$n}</b> : null}</p>
        <p class="slash">{$on ? <b>{$whole}/{$big}</b> : null}</p>
        <p class="lone">{$on ? <b>{$n}</b> : null}</p>
        <p class="lonebig">{$on ? <b>{$big}</b> : null}</p>
        <p class="gap">{$on ? <b>{$empty}[{$empty}]{$big}</b> : null}</p>
        <p class="none">{$on ? <>{$empty}{$empty}<i>i</i></> : null}</p>
        <div class="tplc">{$on ? <section><b>{$whole} {$big}</b><i>{$n}</i></section> : null}</div>
        <ul class="map">{array_map(fn($r) => <li key={$r['id']}><b>{$r['a']} {$r['b']}</b><button>x</button></li>, $rows)}</ul>
        <div class="vn">{$on ? <ol><input class="head" />{array_map(fn($r) => <li key={$r['id']}><b>{$r['a']} {$r['b']}</b><input value={$r['b']} /></li>, $rows)}</ol> : null}</div>
    </div>;
}

function blocksFmt(string $s): string
{
    return '<' . $s . '>';
}

function BlocksKeep(string $unit): mixed
{
    $rows = state([['id' => 1, 'n' => 'a', 'tags' => ['x']], ['id' => 2, 'n' => 'b', 'tags' => []], ['id' => 3, 'n' => 'c', 'tags' => ['y', 'z']]]);
    $sel = state(0);
    $picked = state([]);
    $prefix = state('#');
    $nums = state([1, 2, 3]);
    $label = strtoupper($prefix);
    return <div>
        <ul class="sel">{array_map(fn($r) => <li key={$r['id']} class={$r['id'] === $sel ? 'on' : ''}>{$r['n']}</li>, $rows)}</ul>
        <ul class="deep">{array_map(fn($r) => <li key={$r['id']}>{$r['n']}:{implode(',', $r['tags'])}</li>, $rows)}</ul>
        <ul class="count">{array_map(fn($r) => <li key={$r['id']}>{$r['n']}/{count($rows)}</li>, $rows)}</ul>
        <ul class="picked">{array_map(fn($r) => <li key={$r['id']}>{in_array($r['id'], $picked) ? 'yes' : 'no'}</li>, $rows)}</ul>
        <ul class="label">{array_map(fn($r) => <li key={$r['id']}>{$label}{$r['n']}{$unit}</li>, $rows)}</ul>
        <ul class="helper">{array_map(fn($r) => <li key={$r['id']}>{blocksFmt($r['n'])}</li>, $rows)}</ul>
        <ul class="nums">{array_map(fn($n) => <li key={$n}>{$n * 10}</li>, $nums)}</ul>
        <ul class="act">{array_map(fn($r) => <li key={$r['id']}><button onClick={() => { $r['n'] = 'zz'; $sel = $r['id']; }}>{$r['n']}</button></li>, $rows)}</ul>
    </div>;
}

function BlocksKeepCopies(): mixed
{
    $rows = state([['id' => 1, 'n' => 'a', 'x' => ['p' => 1]], ['id' => 2, 'n' => 'b', 'x' => [9]], ['id' => 3, 'n' => 'c', 'x' => [1, 2]]]);
    $odd = state([null, 'w']);
    $picked = state([2]);
    return <div>
        <ul class="rows">{array_map(fn($r) => <li key={$r['id']}>{$r['n']}{is_array($r['x']) ? implode(',', array_keys($r['x'])) . '=' . implode(',', $r['x']) : '-'}{in_array($r['id'], $picked) ? '*' : ''}</li>, $rows)}</ul>
        <ul class="odd">{array_map(fn($o) => <li key={is_array($o) ? $o['k'] : (is_string($o) ? 1 : 0)}>{is_array($o) ? $o['v'] : $o}</li>, $odd)}</ul>
        <button class="drop" onClick={() => $rows = array_values(array_filter($rows, fn($r) => $r['id'] !== 2))}>drop</button>
    </div>;
}

function BlocksKeepShared(): mixed
{
    $items = context('items', [['id' => 1, 'n' => 'p'], ['id' => 2, 'n' => 'q']]);
    return <ul class="shared">{array_map(fn($r) => <li key={$r['id']}>{$r['n']}</li>, $items)}</ul>;
}

function BlocksSvg(): mixed
{
    $points = state([['id' => 1, 'x' => 10, 'c' => 'hot'], ['id' => 2, 'x' => 20, 'c' => '']]);
    $on = state(false);
    return <div>
        <svg class="chart" viewBox="0 0 100 100">{array_map(fn($p) => <circle key={$p['id']} cx={$p['x']} cy="5" r="2" class={$p['c']} />, $points)}</svg>
        <svg class="plain">{array_map(fn($p) => <rect x={$p['x']} class={$p['c']}><title>{$p['x']}</title></rect>, $points)}</svg>
        <div class="icon">{$on ? <svg viewBox="0 0 10 10"><path d="M0 0L10 10" class="line" /><foreignObject><p class="html">x</p></foreignObject></svg> : null}</div>
        <svg class="labels">{$on ? <g class="g"><text>{count($points)}</text></g> : null}</svg>
        <div class="form">{$on ? <svg><foreignObject><input class="field" value={count($points)} /></foreignObject></svg> : null}</div>
    </div>;
}

function BlocksIfReturn(string $who = 'ann'): mixed
{
    $mode = state('list');
    $items = state(['a', 'b']);
    $log = state([]);
    if ($mode === 'none') {
        return;
    }
    if ($mode === 'empty' || $items === []) {
        return <p class="empty">nothing for {$who}<button onClick={() => $mode = 'list'}>back</button></p>;
    }
    if ($mode === 'text') return "just text {$who}";
    return <section>
        <ul>{array_map(fn($i) => <li key={$i}><button onClick={() => $log[] = $i}>{$i}</button></li>, $items)}</ul>
        <p class="log">{implode(',', $log)}</p>
        <button class="clear" onClick={() => $mode = 'empty'}>clear</button>
    </section>;
}

function BlocksIfValues(): mixed
{
    $n = state(0);
    $open = state(false);
    $label = 'none';
    if ($n > 5) {
        $label = 'many';
        $tone = 'hot';
    } elseif ($n > 0) {
        $label = 'some';
        $tone = 'warm';
    } else {
        $tone = 'cold';
    }
    $panel = null;
    if ($open) {
        $panel = <div class="panel"><b>{$label}</b><button onClick={() => $open = false}>close</button></div>;
    }
    return <div>
        <p class={$tone}>{$label}</p>
        {$panel}
        <button class="open" onClick={() => $open = true}>open</button>
        <button class="inc" onClick={() => $n++}>+</button>
    </div>;
}
PHP;

    public function run(): void
    {
        $nodeBin = trim((string) shell_exec('which node 2>/dev/null'));
        if ($nodeBin === '') {
            echo "  (BlocksTest skipped: node not found)\n";
            return;
        }

        ComponentRegistry::reset();
        $compiled = Lyn::compileSource(self::SOURCE);
        $dir = sys_get_temp_dir() . '/lyn_blocks_' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/components.php", $compiled->phpCode);
        file_put_contents("{$dir}/components.js", \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
        require "{$dir}/components.php";

        try {
            foreach ($this->scenarios() as $name => $s) {
                $html = (string) ComponentRegistry::render($s['component'], $s['props'] ?? []);
                if (isset($s['html'])) {
                    $html = ($s['html'])($html);
                }
                $this->runScenario($nodeBin, $dir, $name, $html, $s['before'] ?? '', $s['js'], $s['runtime'] ?? '');
            }
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    /**
     * Each scenario: the component, the server HTML (optionally edited), JavaScript run before the page hydrates,
     * and the scenario (an async body with $, $$, S (the island's state), errors, settle and assert).
     *
     * @return array<string, array{component: string, props?: array<string, mixed>, html?: callable(string): string, before?: string, js: string}>
     */
    private function scenarios(): array
    {
        return [
            'keyed lists' => ['component' => 'BlocksLists', 'js' => self::LISTS],
            'row events' => ['component' => 'BlocksRowEvents', 'js' => self::ROW_EVENTS],
            'switching templates' => ['component' => 'BlocksSwitch', 'js' => self::SWITCH],
            'long lists' => ['component' => 'BlocksBig', 'js' => self::BIG],
            'elements' => ['component' => 'BlocksMarkup', 'js' => self::MARKUP],
            'filled textareas' => ['component' => 'BlocksFilled', 'js' => self::FILLED],
            'textareas typed in before' => ['component' => 'BlocksFilled', 'before' => self::TYPE_BEFORE, 'js' => self::TYPED_BEFORE],
            'textareas of another state' => [
                'component' => 'BlocksFilled',
                'html' => static fn (string $html): string => str_replace('"t":"saved text"', '"t":"newer"', $html),
                'before' => self::TYPE_BEFORE,
                'js' => "assert.deepStrictEqual(['value', 'hole', 'holechild'].map((name) => $('textarea[class=\"' + name + '\"]').value), ['newer', 'newer', 'newer'], 'the state counts');",
            ],
            'svg' => ['component' => 'BlocksSvg', 'js' => self::SVG],
            'rows kept' => ['component' => 'BlocksKeep', 'props' => ['unit' => 'kg'], 'js' => self::KEEP],
            'rows kept, copies' => ['component' => 'BlocksKeepCopies', 'js' => self::KEEP_COPIES],
            'rows kept, shared state' => ['component' => 'BlocksKeepShared', 'js' => self::KEEP_SHARED],
            'if returns' => ['component' => 'BlocksIfReturn', 'js' => self::IF_RETURN],
            'if values' => ['component' => 'BlocksIfValues', 'js' => self::IF_VALUES],
            'stale server html' => [
                'component' => 'BlocksStale',
                // The page was rendered for other values than the state it carries (a page cached before a change)
                'html' => static function (string $html): string {
                    $html = str_replace('"word":"new"', '"word":"newer"', $html);
                    $html = str_replace('<!--pe:b:0--><b>yes</b>', '<!--pe:b:0-->no', $html);
                    $html = str_replace('<b>x</b>', '<b class="old">x</b>', $html);
                    $html = preg_replace('~(<ol class="short"><!--pe:b:\d+--><li><input value="p"></li>)<li><input value="q"></li>~', '$1', $html);
                    $html = str_replace('<li><input value="q"></li>', '<li><input value="q"></li><li><input value="r"></li>', $html);
                    $html = str_replace('<li><button>b</button></li>', '<li><button>b</button></li><li><button>c</button></li>', $html);
                    // A block whose markers the page lost
                    return preg_replace('~<div class="gone"><!--pe:b:\d+--><b>here</b><!--/pe:b:\d+-->~', '<div class="gone"><b>here</b>', $html);
                },
                // Nothing has the focus: browsers then report the body
                'before' => <<<'JS'
                    document.activeElement = document.body;
                    JS,
                'js' => self::STALE,
            ],
            'server text kept on hydration' => ['component' => 'BlocksNumbers', 'js' => self::NUMBERS],
            // A server whose formatting the browser can't always match asks to keep all of its text
            'all server text kept when asked' => [
                'component' => 'BlocksStale',
                'html' => static fn (string $html): string => str_replace('"word":"new"', '"word":"newer"', $html),
                'runtime' => 'window.__lyn.keepServerText = true;',
                'js' => <<<'JS'
                    assert.strictEqual($('p[class="word"]').textContent, 'newx', 'the text the server wrote stays');
                    S.word = 'last';
                    await settle();
                    assert.strictEqual($('p[class="word"]').textContent, 'lastx', 'until its value changes');
                    assert.strictEqual(errors.length, 0);
                    JS,
            ],
            // A text binding outside blocks: the server's text it kept on load stays through updates that don't change it
            'stale text binding brought up to date' => [
                'component' => 'BlocksNumbers',
                'html' => static fn (string $html): string => preg_replace('~(<p class="big"><!--pe:t:\d+-->)9007199254740993~', '$1old', $html),
                'js' => <<<'JS'
                    assert.strictEqual($('p[class="big"]').textContent, 'old', 'hydration leaves a text binding alone');
                    S.c = 1;
                    await settle();
                    assert.strictEqual($('p[class="big"]').textContent, '9007199254740992', 'text that is not the same number is brought up to date');
                    assert.strictEqual(errors.length, 0);
                    JS,
            ],
            'text binding keeps a number written with 15 digits' => [
                'component' => 'BlocksNumbers',
                'html' => static fn (string $html): string => preg_replace('~(<p class="big"><!--pe:t:\d+-->)9007199254740993~', '${1}9.00719925474099e+15', $html),
                'js' => <<<'JS'
                    S.c = 1;
                    await settle();
                    assert.strictEqual($('p[class="big"]').textContent, '9.00719925474099e+15', 'the same number past 2^53, as a server that writes 15 digits wrote it');
                    S.big = 7;
                    await settle();
                    assert.strictEqual($('p[class="big"]').textContent, '7');
                    assert.strictEqual(errors.length, 0);
                    JS,
            ],
            'text binding kept when asked' => [
                'component' => 'BlocksNumbers',
                'html' => static fn (string $html): string => preg_replace('~(<p class="big"><!--pe:t:\d+-->)9007199254740993~', '$1old', $html),
                'runtime' => 'window.__lyn.keepServerText = true;',
                'js' => <<<'JS'
                    S.c = 1;
                    await settle();
                    assert.strictEqual($('p[class="other"]').textContent, '1');
                    assert.strictEqual($('p[class="big"]').textContent, 'old', 'the server text stays while its value is the same');
                    S.big = 7;
                    await settle();
                    assert.strictEqual($('p[class="big"]').textContent, '7');
                    assert.strictEqual(errors.length, 0);
                    JS,
            ],
            // Markup whose tag names come from data, as a port's compiled code could pass them: an element that would
            // run that data as code (<script>, also in SVG) or send the page's URLs elsewhere (<base>) is never made
            'tag names from data' => [
                'component' => 'BlocksIfValues',
                'html' => static fn (string $html): string => $html . '<div data-pe-id="pe-port" data-pe-comp="Port">'
                    . '<!--pe:b:0--><p>hi</p><!--/pe:b:0--><!--pe:b:1--><b>before</b><p>hi</p><i>after</i><!--/pe:b:1-->'
                    . '<!--pe:b:2--><!--/pe:b:2--><svg><!--pe:b:3--><circle></circle><!--/pe:b:3--></svg></div>'
                    . '<script type="application/json" data-pe-state="pe-port">{"state":{"tag":"p","text":"hi","on":false,"svgTag":"circle"},"props":{}}</script>',
                'before' => <<<'JS'
                    // Every element the runtime makes, by tag name
                    const made = [];
                    const createElement = document.createElement;
                    const createElementNS = document.createElementNS;
                    document.createElement = (t) => { made.push(String(t).toLowerCase()); return createElement(t); };
                    document.createElementNS = (ns, t) => { made.push(String(t).toLowerCase()); return createElementNS(ns, t); };
                    JS,
                'js' => self::TAGS_FROM_DATA,
            ],
            // Mixed text in a block: one server text node, several text vnodes (a server that writes 2.0 for 2, as Rails does)
            'mixed text kept on hydration' => [
                'component' => 'BlocksMixedText',
                'html' => [self::class, 'mixedHtml'],
                'before' => self::MIXED_BEFORE,
                'js' => self::MIXED,
            ],
            'mixed text kept when asked' => [
                'component' => 'BlocksMixedText',
                'html' => [self::class, 'mixedHtml'],
                'before' => self::MIXED_BEFORE,
                'runtime' => 'window.__lyn.keepServerText = true;',
                'js' => self::MIXED,
            ],
            'focus kept when a keyed row moves' => ['component' => 'BlocksFocusMove', 'js' => self::FOCUS_MOVE],
            'focus kept' => [
                'component' => 'BlocksStale',
                'before' => <<<'JS'
                    $('div[class="card"]').querySelector('button').focus();
                    JS,
                'js' => <<<'JS'
                    assert.strictEqual(document.activeElement, $('div[class="card"]').querySelector('button'), 'the copy of the focused button takes the focus');
                    assert.strictEqual(document.activeElement.textContent, 'go');
                    JS,
            ],
            'focus kept in a row' => [
                'component' => 'BlocksStale',
                'before' => <<<'JS'
                    $('ul[class="rows"]').querySelectorAll('button')[1].focus();
                    JS,
                'js' => <<<'JS'
                    assert.strictEqual(document.activeElement, $('ul[class="rows"]').querySelectorAll('button')[1], "the focused row's copy takes the focus");
                    JS,
            ],
            'focus in a row that is gone' => [
                'component' => 'BlocksStale',
                'html' => static fn (string $html): string => str_replace('<li><button>b</button></li>', '<li><button>b</button></li><li><button>c</button></li>', $html),
                'before' => <<<'JS'
                    $('ul[class="rows"]').querySelectorAll('button')[2].focus();
                    JS,
                'js' => <<<'JS'
                    assert.strictEqual($('ul[class="rows"]').querySelectorAll('button').length, 2);
                    assert.ok(document.activeElement === document.body || !document.body.contains(document.activeElement), 'no other row takes the focus');
                    JS,
            ],
            // The server wrote an element (focused before the script ran) where the state has text
            'focus inside an element that turns into text' => [
                'component' => 'BlocksStale',
                'html' => static fn (string $html): string => preg_replace('~(<p class="was"><!--pe:b:\d+-->)text~', '$1<span><button>b</button></span>', $html),
                'before' => <<<'JS'
                    $('p[class="was"]').querySelector('button').focus();
                    JS,
                'js' => <<<'JS'
                    assert.strictEqual($('p[class="was"]').textContent, 'texttext');
                    assert.strictEqual(errors.length, 0);
                    JS,
            ],
            'focus on an element that turns into text' => [
                'component' => 'BlocksStale',
                'html' => static fn (string $html): string => preg_replace('~(<p class="was">.*?)text(<!--/pe:b:\d+--></p>)~', '$1<button>b</button>$2', $html),
                'before' => <<<'JS'
                    $('p[class="was"]').querySelector('button').focus();
                    JS,
                'js' => <<<'JS'
                    assert.strictEqual($('p[class="was"]').textContent, 'texttext');
                    assert.strictEqual(errors.length, 0);
                    JS,
            ],
            'focus in a part that is gone' => [
                'component' => 'BlocksStale',
                'html' => static fn (string $html): string => str_replace('<button class="go">go</button>', '<span><button class="go">go</button></span>', $html),
                'before' => <<<'JS'
                    $('button[class="go"]').focus();
                    JS,
                'js' => <<<'JS'
                    assert.ok(document.activeElement === document.body || !document.body.contains(document.activeElement), 'the copy has no element where the focused one was');
                    assert.strictEqual($('div[class="card"]').querySelector('span'), null);
                    JS,
            ],
        ];
    }

    // Elements made for a place inside an <svg> are SVG elements (or browsers don't draw them), but HTML again
    // inside a <foreignObject>; an SVG element's class is an attribute (its className can't be assigned)
    private const SVG = <<<'JS'
        const SVG = 'http://www.w3.org/2000/svg';
        const HTML = 'http://www.w3.org/1999/xhtml';
        const ns = (el) => el.namespaceURI;
        const chart = () => $('svg[class="chart"]').children;
        assert.deepStrictEqual(chart().map(ns), [SVG, SVG], 'the server rendered SVG');

        S.points = [{ id: 1, x: 10, c: 'hot' }, { id: 2, x: 25, c: 'cold' }, { id: 3, x: 30, c: '' }];
        S.on = true;
        await settle();
        assert.deepStrictEqual(chart().map(ns), [SVG, SVG, SVG], 'keyed rows in an <svg>');
        assert.deepStrictEqual(chart().map((c) => [c.getAttribute('cx'), c.getAttribute('class')]), [['10', 'hot'], ['25', 'cold'], ['30', null]]);
        const rects = $('svg[class="plain"]').children;
        assert.deepStrictEqual(rects.map(ns), [SVG, SVG, SVG], 'unkeyed elements in an <svg>');
        assert.deepStrictEqual(rects.map((r) => ns(r.querySelector('title'))), [SVG, SVG, SVG]);
        assert.deepStrictEqual(rects.map((r) => r.getAttribute('class')), ['hot', 'cold', null]);
        const icon = $('div[class="icon"]').querySelector('svg');
        assert.strictEqual(ns(icon), SVG, 'an <svg> built in the browser');
        assert.strictEqual(ns(icon.querySelector('path')), SVG);
        assert.strictEqual(icon.querySelector('path').getAttribute('class'), 'line');
        assert.strictEqual(ns(icon.querySelector('foreignObject')), SVG);
        assert.strictEqual(ns(icon.querySelector('p')), HTML, 'HTML inside a <foreignObject>');
        const g = $('svg[class="labels"]').querySelector('g');
        assert.deepStrictEqual([ns(g), ns(g.querySelector('text')), g.textContent], [SVG, SVG, '3'], 'a block inside an <svg>');

        // Markup that can't be a template (a value) is built element by element, the same way
        const form = $('div[class="form"]').querySelector('svg');
        assert.deepStrictEqual([ns(form), ns(form.querySelector('foreignObject')), ns(form.querySelector('input'))], [SVG, SVG, HTML]);
        assert.strictEqual(form.querySelector('input').value, '3');

        // Patched in place: classes change, rows move, the HTML list next to them is unaffected
        S.points = [{ id: 3, x: 31, c: 'warm' }, { id: 1, x: 11, c: '' }];
        await settle();
        assert.deepStrictEqual(chart().map((c) => [ns(c), c.getAttribute('cx'), c.getAttribute('class')]), [[SVG, '31', 'warm'], [SVG, '11', null]]);
        assert.deepStrictEqual($('svg[class="plain"]').children.map((r) => [ns(r), r.getAttribute('class')]), [[SVG, 'warm'], [SVG, null]]);
        S.on = false;
        await settle();
        assert.strictEqual($('div[class="icon"]').querySelector('svg'), null);
        assert.strictEqual(errors.length, 0, JSON.stringify(errors));
        JS;

    // Integers past 2^53 the browser holds rounded: the page keeps what the server wrote until the value changes
    private const NUMBERS = <<<'JS'
        const text = (sel) => $(sel).textContent;
        assert.strictEqual(text('p[class="big"]'), '9007199254740993', 'a block keeps the text the server wrote');
        assert.deepStrictEqual($('ul[class="nums"]').querySelectorAll('b').map((b) => b.textContent), ['9007199254740993', '5'], 'so do keyed rows');
        S.c = 1;
        await settle();
        assert.strictEqual(text('p[class="other"]'), '1');
        assert.strictEqual(text('p[class="big"]'), '9007199254740993', 'a text binding keeps it through an update that leaves its value alone');
        S.big = 7;
        S.rows = [{ id: 1, v: 8 }, { id: 2, v: 5 }];
        await settle();
        assert.strictEqual(text('p[class="big"]'), '7');
        assert.deepStrictEqual($('ul[class="nums"]').querySelectorAll('b').map((b) => b.textContent), ['8', '5']);
        assert.strictEqual(errors.length, 0);
        JS;

    /**
     * BlocksMixedText's page as servers that write 2.0, 0.0 and 2^53 + 1 with 15 digits (Perl's
     * 9.00719925474099e+15) would write it, with one row's text out of date and a big number with too few digits.
     */
    public static function mixedHtml(string $html): string
    {
        $html = str_replace(['<b>2 9007199254740993</b>', '<b>2/9007199254740993</b>', '<b>[]9007199254740993</b>', '<b>2 z</b>', '<b>5 y</b>'],
            ['<b>2.0 9007199254740993</b>', '<b>2.0/9.00719925474099e+15</b>', '<b>[]9.00719925474099e+15</b>', '<b>2.0 z</b>', '<b>5 Y</b>'], $html);
        $html = preg_replace('~(<p class="lonebig"><!--pe:b:\d+--><b>)9007199254740993(</b>)~', '${1}9.00719925474099e+15$2', $html);
        $html = preg_replace('~(<div class="vn">.*?)<b>9007199254740993 x</b>~s', '$1<b>9.0071992547e+15 x</b>', $html);
        return preg_replace('~(<p class="lone"><!--pe:b:\d+--><b>)0(</b>)~', '${1}0.0$2', $html);
    }

    private const MIXED_BEFORE = <<<'JS'
        window.__serverI = $('p[class="none"]').querySelector('i');
        JS;

    private const MIXED = <<<'JS'
        const b = (cls) => $('p[class="' + cls + '"]').querySelector('b');
        const pieces = (el) => el.childNodes.filter((n) => n.nodeType === 3).map((n) => n.nodeValue);
        const rows = (sel) => (sel === 'map' ? $('ul[class="map"]').children : $('div[class="vn"]').querySelector('ol').children.slice(1));
        const rowTexts = (sel) => rows(sel).map((li) => li.querySelector('b').textContent);
        // The first row's number: div.vn's server wrote it with too few digits to be the same number (kept only when asked)
        const keepAll = window.__lyn.keepServerText === true;
        const first = { map: '9007199254740993', vn: keepAll ? '9.0071992547e+15' : '9007199254740992' };
        assert.deepStrictEqual(errors, []);
        assert.deepStrictEqual(pieces(b('cond')), ['2.0', ' ', '9007199254740993'], 'one text node per value, each keeping the number the server wrote');
        assert.deepStrictEqual(pieces(b('pair')), ['0', '0'], 'two values with nothing between them are not written twice');
        assert.deepStrictEqual(pieces(b('slash')), ['2.0', '/', '9.00719925474099e+15'], 'a number past 2^53 the server wrote with 15 digits');
        assert.deepStrictEqual(pieces(b('lone')), ['0.0'], 'a lone value keeps the number the server wrote');
        assert.deepStrictEqual(pieces(b('lonebig')), ['9.00719925474099e+15']);
        assert.deepStrictEqual(pieces(b('gap')), ['', '[', '', ']', '9.00719925474099e+15'], 'an empty value gets a node of its own');
        const none = () => $('p[class="none"]');
        assert.deepStrictEqual(pieces(none()), ['', ''], 'empty values the server wrote nothing for');
        assert.strictEqual(none().querySelector('i'), window.__serverI, 'and the element after them is the server one');
        const tplc = () => $('div[class="tplc"]').querySelector('b');
        assert.deepStrictEqual(pieces(tplc()), ['2.0', ' ', '9007199254740993'], 'a template in a block keeps the numbers the server wrote');
        for (const sel of ['map', 'vn']) {
          assert.deepStrictEqual(rowTexts(sel), [first[sel] + ' x', '5 y', '2.0 z'], sel + ': rows keep the numbers the server wrote, text out of date is brought up to date');
          assert.deepStrictEqual(pieces(rows(sel)[0].querySelector('b')), [first[sel], ' ', 'x'], sel);
        }

        // Later changes write the piece of their value, and only it
        S.n = 1;
        S.empty = 'e';
        await settle();
        assert.deepStrictEqual(pieces(b('pair')), ['1', '1']);
        assert.deepStrictEqual(pieces(b('lone')), ['1']);
        assert.deepStrictEqual(pieces(b('gap')), ['e', '[', 'e', ']', '9.00719925474099e+15']);
        assert.deepStrictEqual(pieces(none()), ['e', 'e']);
        assert.strictEqual(none().querySelector('i'), window.__serverI);
        assert.strictEqual($('div[class="tplc"]').querySelector('i').textContent, '1');
        S.whole = 3;
        await settle();
        assert.deepStrictEqual(pieces(b('cond')), ['3', ' ', '9007199254740993']);
        assert.deepStrictEqual(pieces(b('slash')), ['3', '/', '9.00719925474099e+15']);
        assert.deepStrictEqual(pieces(tplc()), ['3', ' ', '9007199254740993']);
        S.big = 7;
        await settle();
        assert.strictEqual(b('cond').textContent, '3 7');
        assert.strictEqual(b('slash').textContent, '3/7');
        assert.strictEqual(b('gap').textContent, 'e[e]7');
        assert.strictEqual(b('lonebig').textContent, '7');
        assert.strictEqual(tplc().textContent, '3 7');
        S.rows[0].b = 'w';
        await settle();
        for (const sel of ['map', 'vn']) assert.deepStrictEqual(rowTexts(sel), [first[sel] + ' w', '5 y', '2.0 z'], sel + ': a row patches the piece that changed');

        // Keyed rows that move keep their nodes, their text and the focus
        for (const sel of ['map', 'vn']) {
          const input = rows(sel)[1].querySelector(sel === 'map' ? 'button' : 'input');
          input.focus();
          S.rows.reverse();
          await settle();
          assert.deepStrictEqual(rowTexts(sel), ['2.0 z', '5 y', first[sel] + ' w'], sel + ': reversed');
          assert.strictEqual(document.activeElement, input, sel + ': the focused row keeps the focus');
          S.rows.reverse();
          await settle();
        }
        S.rows[2].a = 4;
        await settle();
        for (const sel of ['map', 'vn']) assert.deepStrictEqual(rowTexts(sel), [first[sel] + ' w', '5 y', '4 z'], sel);

        // Rendered again: the browser's text
        S.on = false;
        await settle();
        S.on = true;
        await settle();
        assert.deepStrictEqual(pieces(b('cond')), ['3', ' ', '7']);
        assert.strictEqual(b('pair').textContent, '11');
        assert.strictEqual(rowTexts('vn')[0], '9007199254740992 w');
        assert.deepStrictEqual(errors, []);
        JS;

    private const FOCUS_MOVE = <<<'JS'
        const R = (...ids) => ids.map((id) => ({ id, n: 'abcd'[id - 1] }));
        const tl = () => $('ul[class="tl"]').querySelectorAll('input');
        const vn = () => $('div[class="vn"]').querySelector('ol').children.slice(1).map((li) => li.querySelector('input'));
        for (const [rows, why] of [[R(4, 3, 2, 1), 'reversed'], [R(3, 2, 1, 4), 'moved up'], [R(2, 1, 4, 3), 'rotated']]) {
          for (const [inputs, which] of [[tl, 'template rows'], [vn, 'element rows']]) {
            const before = inputs().find((el) => el.value === 'c');
            before.focus();
            before.selectionStart = 1;
            before.selectionEnd = 1;
            S.rows = rows;
            await settle();
            assert.deepStrictEqual(inputs().map((el) => el.value), rows.map((r) => r.n), which + ' ' + why);
            assert.ok(inputs().includes(before), which + ': the row keeps its element');
            assert.strictEqual(document.activeElement, before, which + ': the focused row keeps the focus when ' + why);
            S.rows = R(1, 2, 3, 4);
            await settle();
          }
        }
        // A focused row that goes away gives the focus to no other row
        tl()[2].focus();
        S.rows = R(1, 2, 4);
        await settle();
        assert.ok(!tl().includes(document.activeElement), 'no other row takes the focus');
        assert.deepStrictEqual(errors, []);
        JS;

    private const LISTS = <<<'JS'
        const R = (id, o = {}) => Object.assign({ id, n: 'n' + id, c: '', t: null, m: false, v: null, ty: 'text' }, o);
        // (a number as PHP writes it, 1e20 as 1.0E+20: CoreRuntimeTest checks php.strval against PHP)
        const strv = (v) => (v === null || v === false || v === true ? '' : typeof v === 'number' ? window.__pe.php.strval(v) : String(v));
        const cls = (c) => {
          const s = Array.isArray(c) ? c.filter((x) => x).join(' ') : (c === null || c === false ? '' : String(c));
          return s === '' ? null : s;
        };
        let prev = null;
        const lists = ['ul[class="text"]', 'ul[class="mark"]', 'ul[class="shift"]', 'ul[class="bare"]', 'p[class="fields"]', 'ul[class="tpl"]', 'div[class="mixed"]'];
        const rowsOf = (sel) => sel === 'div[class="mixed"]' ? $(sel).querySelector('ol').children.slice(1) : $(sel).children;
        // kept: false when rows are matched by position, or the keys of rows that get a new element
        const check = (rows, why, kept = new Set()) => {
          const list = Array.isArray(rows) ? rows : Object.values(rows || {});
          const texts = (sel, f) => assert.deepStrictEqual(rowsOf(sel).map(f), list.map((r) => r.n), sel + ': ' + why);
          texts('ul[class="text"]', (li) => li.querySelector('b').textContent);
          for (const sel of ['ul[class="text"]', 'ul[class="shift"]']) {
            assert.deepStrictEqual($(sel).children.map((li) => [li.getAttribute('class'), li.getAttribute('title')]),
              list.map((r) => [cls(r.c), r.t === null ? null : String(r.t)]), sel + ' attributes: ' + why);
          }
          assert.deepStrictEqual($('ul[class="mark"]').children.map((li) => li.textContent), list.map((r) => r.n + (r.m ? r.n : strv(r.v))), 'holes: ' + why);
          assert.deepStrictEqual($('ul[class="mark"]').children.map((li) => li.querySelectorAll('i').length), list.map((r) => (r.m ? 1 : 0)), 'markup in holes: ' + why);
          assert.deepStrictEqual($('ul[class="shift"]').children.map((li) => li.textContent), list.map((r) => (r.m ? 'm' : '') + r.n + strv(r.v)), 'shifted parts: ' + why);
          assert.strictEqual($('ul[class="bare"]').children.length, list.length, 'rows without values: ' + why);
          assert.ok($('ul[class="bare"]').children.every((li) => li.textContent === 'row!'));
          texts('p[class="fields"]', (input) => input.value);
          assert.deepStrictEqual($('p[class="fields"]').children.map((input) => input.getAttribute('type')), list.map((r) => r.ty), 'field types: ' + why);
          texts('ul[class="tpl"]', (li) => li.textContent);
          texts('div[class="mixed"]', (li) => li.querySelector('input').value);
          assert.deepStrictEqual($('ul[class="plain"]').children.map((li) => li.textContent), list.map((r) => r.n + strv(r.id)), 'rows without keys: ' + why);
          // Rows with a key that stays keep their element
          const now = {};
          for (const sel of lists) {
            now[sel] = new Map(rowsOf(sel).map((el, i) => [list[i].id, el]));
            if (kept && prev) {
              for (const [id, el] of now[sel]) {
                if (prev[sel].has(id) && !kept.has(id)) assert.ok(el === prev[sel].get(id), sel + ': row ' + id + ' keeps its element: ' + why);
              }
            }
          }
          prev = now;
        };
        const set = async (rows, why, kept) => {
          S.rows = rows;
          await settle();
          check(rows, why, kept);
        };

        let rows = [R(1), R(2, { c: 'on', t: 'tip', m: true }), R(3, { v: 5, c: null }), R(4, { v: 1.5, c: ['a', 'b'] }), R(5, { m: true, v: '' })];
        check(rows, 'the first render');
        assert.strictEqual(errors.length, 0);

        // Values change in place
        rows = [R(1, { c: 'x', t: 't1' }), R(2, { m: false, v: 's' }), R(3, { m: true, c: ['p', null, 'q'] }), R(4, { v: null, c: ['a', 'b'] }), R(5, { m: false, v: 9 })];
        await set(rows, 'values change');
        rows = [R(1, { c: '', m: true }), R(2, { v: 7, t: 3 }), R(3, { m: true, n: 'third' }), R(4, { v: true, c: 'z' }), R(5, { v: 9, n: 'fifth' })];
        await set(rows, 'and again');
        rows = [R(1, { m: false, v: null }), R(2, { v: 2.5 }), R(3, { m: false, v: 1e20 }), R(4, { v: false, c: 'z' }), R(5, { m: true })];
        await set(rows, 'markup to empty, floats');

        // Rows come and go
        const ids = (...list) => list.map((id) => Object.values(rows).find((r) => r.id === id) || R(id));
        rows = ids(1, 2, 3, 4, 5, 6, 7); await set(rows, 'two appended');
        rows = ids(1, 2, 3, 4, 5, 6, 7, 8); await set(rows, 'one appended');
        rows = ids(1, 2, 3, 4, 5); await set(rows, 'the last three removed');
        rows = ids(2, 3, 4, 5); await set(rows, 'the first removed');
        rows = ids(2, 10, 3, 4, 5); await set(rows, 'one inserted');
        rows = ids(2, 10, 11, 12, 3, 4, 5); await set(rows, 'three inserted');
        rows = ids(1, 13, 2, 10, 11, 12, 3, 4, 5); await set(rows, 'two prepended');
        rows = ids(1, 13, 2, 10, 11, 12, 3, 4, 5).reverse(); await set(rows, 'reversed');
        rows = ids(5, 11, 12, 10, 14, 15, 1, 2, 3, 13, 4); await set(rows, 'moved, removed and added between kept rows');
        rows = ids(5, 4, 12, 10, 14, 15, 1, 2, 3, 13, 11); await set(rows, 'the second and the last swapped');
        rows = ids(4, 5, 12, 10, 3, 15, 1, 14, 2, 13); await set(rows, 'mixed moves');
        rows = ids(5, 12, 4, 10, 3, 15, 1, 14, 2, 13).map((r) => (r.id === 10 ? R(10, { ty: 'checkbox' }) : r)); await set(rows, 'a field turns into another kind', new Set([10]));
        rows = ids(5, 12, 4, 10, 3, 15, 1, 14, 2, 13); await set(rows, 'and back', new Set([10]));
        rows = ids(20, 21, 22, 23, 24); await set(rows, 'all new');

        // Keys that repeat: matched by position
        rows = [R(20), R(30), R(30, { n: 'again' }), R(24)];
        await set(rows, 'a repeated key', false);
        $('ul[class="text"]').querySelectorAll('button')[2].click();
        await settle();
        assert.strictEqual($('p[class="hits"]').textContent, 'again', 'rows matched by position still call their handlers');
        rows = [R(30), R(21)]; await set(rows, 'unique keys again', false);
        rows = [R(30), R(21), R(22)]; await set(rows, 'appended after');
        rows = [R(null, { n: 'nokey' }), R(21)]; await set(rows, 'a row without a key', false);
        rows = [R(21), R(30)]; await set(rows, 'keys again', false);
        rows = { a: R(21), b: R(31) }; await set(rows, 'a PHP array with keys');
        rows = ids(1, 2, 3, 4, 5, 6, 7, 8, 9, 10); await set(rows, 'ten rows', false);
        rows = []; await set(rows, 'none');
        rows = [R(1)]; await set(rows, 'one');
        $('ul[class="text"]').querySelector('button').click();
        await settle();
        assert.strictEqual($('p[class="hits"]').textContent, 'again,n1', 'a delegated row handler gets its row');
        S.on = false;
        await settle();
        assert.strictEqual($('div[class="mixed"]').querySelector('ol'), null);
        S.on = true;
        await settle();
        check(rows, 'shown again', false);
        assert.strictEqual(errors.length, 0, errors.map((e) => e.error && e.error.stack).join('\n'));
        JS;

    private const ROW_EVENTS = <<<'JS'
        const log = () => $('p[class="log"]').textContent;
        const twins = () => $('ul[class="twins"]').querySelectorAll('button');
        assert.deepStrictEqual(twins().map((b) => b.textContent), ['a1', 'a2', 'b1']);
        twins()[1].click();
        twins()[2].click();
        await settle();
        assert.strictEqual(log(), 'a2|b1', 'two lists of the same rows in one parent each run their own handlers');
        twins()[0].dispatchEvent({ type: 'dblclick' });
        await settle();
        assert.strictEqual(log(), 'a2|b1|dbl a1', 'an element with two handlers');
        S.showA = false;
        await settle();
        assert.deepStrictEqual(twins().map((b) => b.textContent), ['b1']);
        twins()[0].click();
        await settle();
        assert.strictEqual(log(), 'a2|b1|dbl a1|b1', 'the list left in the parent still gets its clicks');
        S.log = [];
        $('section').querySelector('button').click();
        $('section').querySelector('a').click();
        await settle();
        assert.strictEqual(log(), 'inner b1|link b1', 'a click in a list inside another list\'s parent runs only its own handler');
        $('div[class="outer"]').querySelectorAll('button')[1].click();
        await settle();
        assert.strictEqual(log(), 'inner b1|link b1|outer a2');
        assert.strictEqual(errors.length, 0);
        JS;

    private const SWITCH = <<<'JS'
        const ul = () => $('ul').children.map((li) => li.childNodes[0].tagName + ':' + li.textContent);
        assert.deepStrictEqual(ul(), ['B:a', 'B:b']);
        S.mode = 'i';
        await settle();
        assert.deepStrictEqual(ul(), ['I:a', 'I:b'], 'another row template replaces the rows');
        S.mode = 'none';
        await settle();
        assert.deepStrictEqual($('ul').children.map((li) => li.textContent), ['none'], 'a list turns into other markup');
        assert.deepStrictEqual($('ol').children.map((li) => li.textContent), ['empty']);
        S.mode = 'b';
        await settle();
        assert.deepStrictEqual(ul(), ['B:a', 'B:b'], 'and back into a list');
        assert.deepStrictEqual($('ol').children.map((li) => li.textContent), ['a', 'b']);
        S.rows = [];
        await settle();
        assert.strictEqual($('ul').children.length, 0);
        S.rows = null;
        await settle();
        assert.strictEqual($('ul').children.length, 0, 'nothing to list');
        S.rows = 'text';
        await settle();
        assert.strictEqual($('ul').children.length, 0);
        assert.strictEqual(errors.length, 0);
        JS;

    private const BIG = <<<'JS'
        const many = (from, n) => Array.from({ length: n }, (_, i) => ({ id: from + i, n: 'r' + (from + i) }));
        const ul = $('ul');
        const div = ul.parentNode;
        S.rows = many(1, 600);
        await settle();
        assert.strictEqual(ul.children.length, 600);
        assert.strictEqual(ul.parentNode, div, 'a long list is built off the page, then put back in its place');
        assert.strictEqual(div.childNodes.indexOf(ul), 0);
        assert.strictEqual(ul.children[599].textContent, 'r600');
        S.rows = many(1000, 600);
        await settle();
        assert.strictEqual(ul.children.length, 600);
        assert.strictEqual(ul.children[0].textContent, 'r1000', 'all rows replaced');
        assert.strictEqual(ul.parentNode, div);
        S.rows = [];
        await settle();
        assert.strictEqual(ul.children.length, 0);
        assert.strictEqual(ul.childNodes.length, 2, 'the markers stay');
        S.rows = many(1, 600);
        await settle();
        S.rows = many(1, 1);
        await settle();
        assert.strictEqual(ul.children.length, 1);
        assert.strictEqual(errors.length, 0);
        JS;

    private const MARKUP = <<<'JS'
        const text = (sel) => $(sel).textContent;
        assert.strictEqual(text('p[class="frag"]'), 'xy');
        assert.strictEqual(text('div[class="deep"]'), '1.51.51.5', 'a float in a template');
        assert.strictEqual(text('div[class="inlist"]'), 'axbx', 'a keyed list inside other markup');

        // Holes in a template: text and markup in turn
        const holes = () => $('div[class="holes"]').querySelector('b');
        assert.strictEqual(holes().querySelector('u').textContent, 'a');
        assert.strictEqual($('div[class="holes"]').textContent, 'a1.5aaa');
        S.v = 'v2';
        await settle();
        assert.strictEqual(holes().querySelector('u').textContent, 'v2', 'markup in a hole patched');
        S.mk = false;
        await settle();
        assert.strictEqual(holes().querySelector('u'), null, 'markup to text');
        assert.strictEqual(holes().textContent, 'v2');
        S.mk = true;
        await settle();
        assert.strictEqual(holes().querySelector('u').textContent, 'v2', 'text to markup');
        S.mk = false;
        S.v = '';
        await settle();
        assert.strictEqual(holes().textContent, '');

        // A select's value is set once its options are there
        assert.strictEqual($('select').value, 'y');
        S.pick = 'x';
        await settle();
        assert.strictEqual($('select').value, 'x');

        // Fields the server wrote keep their attributes in step
        S.v = 'b';
        S.checked = false;
        await settle();
        const [box, tick] = $('p[class="field"]').querySelectorAll('input');
        assert.strictEqual(box.value, 'b');
        assert.strictEqual(box.getAttribute('value'), 'b');
        assert.strictEqual(tick.checked, false);
        assert.strictEqual(tick.getAttribute('checked'), null);
        S.v = null;
        await settle();
        assert.strictEqual(box.getAttribute('value'), '');
        assert.strictEqual(text('ul[class="assoc"]'), 'xy', 'a list over a PHP array with keys');

        // A handler that a re-render takes away
        $('p[class="ev"]').querySelector('a').click();
        $('div[class="inlist"]').querySelectorAll('button')[1].click();
        await settle();
        assert.strictEqual(text('p[class="clicks"]'), '111', 'onMount ran, then the clicks');
        S.rows = [{ id: 2, n: 'b' }, { id: 3, n: 'c' }];
        await settle();
        assert.strictEqual(text('div[class="inlist"]'), 'bxcx');
        S.on = false;
        S.v = null;
        await settle();
        const off = $('p[class="ev"]').querySelector('a');
        assert.strictEqual(off.textContent, 'off');
        off.click();
        await settle();
        assert.strictEqual(text('p[class="clicks"]'), '111', 'the element kept, its handler gone');
        assert.strictEqual(text('p[class="frag"]'), '');
        assert.strictEqual($('p[class="field"]').querySelector('input'), null);
        assert.strictEqual(text('div[class="flat"]'), 'static1.5');
        assert.strictEqual($('p[class="ev"]').querySelector('a').getAttribute('title'), null, 'an attribute left out is removed');
        S.on = true;
        S.mk = true;
        S.color = 'blue';
        S.html = '<i>h</i>';
        S.v = 'b';
        S.checked = false;
        await settle();
        assert.strictEqual($('p[class="style"]').querySelector('span').getAttribute('style'), 'color:blue');
        assert.strictEqual($('p[class="ev"]').querySelector('a').getAttribute('title'), 'on');
        assert.strictEqual($('select').value, 'x', 'a new select gets its value');
        assert.strictEqual(holes().querySelector('u').textContent, 'b', 'a new template with markup in a hole');
        assert.strictEqual(text('div[class="raw"]'), 'ha');
        assert.strictEqual(text('p[class="mounted"]'), '2', 'onMount runs for an element the server wrote and for a new one');
        $('p[class="frag"]').querySelector('i').click();
        await settle();
        assert.strictEqual(text('p[class="mounted"]'), '102', 'a new element gets its handler');
        assert.strictEqual(text('div[class="flat"]'), 'staticb');
        assert.strictEqual($('p[class="field"]').querySelectorAll('input')[1].checked, false);
        assert.strictEqual(text('p[class="clicks"]'), '111', 'onMount ran once: the element stayed');
        S.color = 'green';
        await settle();
        assert.strictEqual($('p[class="style"]').querySelector('span').getAttribute('style'), 'color:green', 'a style map is applied each render');
        S.on = false;
        await settle();
        S.on = true;
        S.v = 'c';
        await settle();
        S.v = null;
        await settle();
        assert.strictEqual($('p[class="field"]').querySelector('input').value, '');

        // Long lists emptied: at once
        S.items = [];
        await settle();
        assert.strictEqual($('ul[class="many"]').children.length, 0);
        assert.strictEqual($('div[class="nest"]').querySelector('ul').children.length, 0);
        S.items = [1, 2];
        S.map = { c: 'z' };
        await settle();
        assert.strictEqual(text('ul[class="many"]'), '12');
        assert.strictEqual(text('ul[class="assoc"]'), 'z');

        // An element a handler made, kept in state
        $('button[class="make"]').click();
        await settle();
        const hr = $('div[class="node"]').querySelector('hr');
        assert.ok(hr, 'an element in state is put in the page');
        S.f = 2;
        await settle();
        assert.strictEqual($('div[class="node"]').querySelector('hr'), hr, 'and kept on re-renders');
        $('button[class="make"]').click();
        await settle();
        assert.notStrictEqual($('div[class="node"]').querySelector('hr'), hr, 'another element takes its place');
        assert.strictEqual($('div[class="node"]').querySelectorAll('hr').length, 1);

        // A block that throws keeps what it showed
        S.k = 'z';
        await settle();
        assert.strictEqual(errors.length, 1, 'the error is reported');
        assert.strictEqual(errors[0].component, 'BlocksMarkup');
        assert.strictEqual(text('div[class="match"]'), 'a');
        S.k = 'b';
        await settle();
        assert.strictEqual(text('div[class="match"]'), 'b');
        JS;

    private const STALE = <<<'JS'
        assert.strictEqual($('p[class="kind"]').querySelector('b').textContent, 'yes', 'text the server wrote where an element goes is replaced');
        assert.strictEqual($('p[class="word"]').textContent, 'newerx', 'text the server wrote is brought up to date');
        assert.strictEqual($('p[class="word"]').querySelector('b').getAttribute('class'), null, 'and attributes it no longer has are removed');
        assert.deepStrictEqual($('ol[class="short"]').querySelectorAll('input').map((i) => i.value), ['p', 'q'], 'rows the server left out are added');
        assert.deepStrictEqual($('ul[class="extra"]').querySelectorAll('input').map((i) => i.value), ['p', 'q'], 'rows the server wrote that the state has not are removed');
        assert.deepStrictEqual($('ul[class="rows"]').querySelectorAll('button').map((b) => b.textContent), ['a', 'b']);
        assert.strictEqual($('div[class="gone"]').textContent, 'here', 'a block without its markers is left alone');
        S.on = false;
        await settle();
        assert.strictEqual($('div[class="gone"]').textContent, 'here');
        assert.strictEqual($('p[class="kind"]').textContent, 'no');
        // Its markers taken out of the page by other code
        const end = $('div[class="card"]').childNodes.find((n) => n.nodeType === 8 && n.nodeValue.startsWith('/pe:b:'));
        end.parentNode.removeChild(end);
        S.on = true;
        await settle();
        assert.strictEqual($('div[class="card"]').querySelector('button'), null);
        assert.strictEqual(errors.length, 0);
        JS;

    // A list keeps the nodes of a row whose item is unchanged, as long as nothing else the rows read changed: each
    // change below must still show in every row it touches, and leave the others' nodes alone
    private const KEEP = <<<'JS'
        const texts = (ul) => $('ul[class="' + ul + '"]').children.map((li) => li.textContent);
        const nodes = (ul) => $('ul[class="' + ul + '"]').children.map((li) => li.firstChild);
        assert.deepStrictEqual(texts('label'), ['#akg', '#bkg', '#ckg']);
        const deep = nodes('deep');
        const helper = nodes('helper');
        // Rows compare their text with what they rendered, not with the node's, which a browser copies on each read
        let reads = 0;
        for (const ul of ['sel', 'helper', 'label']) {
          for (const node of nodes(ul)) {
            let text = node.nodeValue;
            Object.defineProperty(node, 'nodeValue', { get() { reads++; return text; }, set(v) { text = v; }, configurable: true });
          }
        }

        // A value every row reads
        S.sel = 2;
        await settle();
        assert.deepStrictEqual($('ul[class="sel"]').children.map((li) => li.getAttribute('class')), [null, 'on', null]);
        S.sel = 3;
        await settle();
        assert.deepStrictEqual($('ul[class="sel"]').children.map((li) => li.getAttribute('class')), [null, null, 'on']);

        // Inside an item: its own row changes, and only it
        S.rows[0].tags.push('w');
        await settle();
        assert.deepStrictEqual(texts('deep'), ['a:x,w', 'b:', 'c:y,z']);
        S.rows[2].tags[0] = 'Y';
        await settle();
        assert.deepStrictEqual(texts('deep'), ['a:x,w', 'b:', 'c:Y,z']);
        S.rows[1].n = 'B';
        await settle();
        assert.strictEqual(reads, 0, 'no text is read back from the page');
        assert.deepStrictEqual(texts('deep'), ['a:x,w', 'B:', 'c:Y,z']);
        assert.deepStrictEqual(texts('sel'), ['a', 'B', 'c']);
        assert.deepStrictEqual(nodes('deep').slice(0, 1), deep.slice(0, 1), 'the text node of a row is the one it had');
        assert.deepStrictEqual(texts('helper'), ['<a>', '<B>', '<c>'], 'rows that call a function from a .lyn file are patched every time');

        // The list itself, read by every row: a new item changes them all
        S.rows.push({ id: 4, n: 'd', tags: [] });
        await settle();
        assert.deepStrictEqual(texts('count'), ['a/4', 'B/4', 'c/4', 'd/4']);

        // Another array, changed in place
        S.picked.push(2);
        await settle();
        assert.deepStrictEqual(texts('picked'), ['no', 'yes', 'no', 'no']);

        // A derived value, read through the state it comes from
        S.prefix = '@';
        await settle();
        assert.deepStrictEqual(texts('label'), ['@akg', '@Bkg', '@ckg', '@dkg']);

        // Moved rows keep their nodes and still show their item: two swapped, then all of them moved
        const before = nodes('deep');
        S.rows.reverse();
        await settle();
        assert.deepStrictEqual(texts('deep'), ['d:', 'c:Y,z', 'B:', 'a:x,w']);
        assert.deepStrictEqual(nodes('deep'), before.slice().reverse());
        S.rows.push(S.rows.shift());
        await settle();
        assert.deepStrictEqual(texts('deep'), ['c:Y,z', 'B:', 'a:x,w', 'd:']);
        S.rows[1].tags.push('v');
        S.rows.unshift(S.rows.pop());
        await settle();
        assert.deepStrictEqual(texts('deep'), ['d:', 'c:Y,z', 'B:v', 'a:x,w']);
        assert.deepStrictEqual(texts('count'), ['d/4', 'c/4', 'B/4', 'a/4']);

        // Items that are plain values
        S.nums.push(4);
        await settle();
        S.nums.reverse();
        await settle();
        assert.deepStrictEqual(texts('nums'), ['40', '30', '20', '10']);

        // A row's handler gets its item: writing to it changes the handler's copy, not the state
        $('ul[class="act"]').querySelectorAll('button')[1].click();
        await settle();
        assert.strictEqual(S.sel, 3);
        assert.strictEqual(S.rows[1].n, 'c');
        assert.deepStrictEqual(texts('act'), ['d', 'c', 'B', 'a']);
        assert.strictEqual(errors.length, 0);
        JS;

    // A handler's $rows = array_filter(...) or a server's answer brings copies of the rows: a copy that holds what
    // its row showed keeps the row's nodes, anything else in it is shown
    private const KEEP_COPIES = <<<'JS'
        const texts = (ul) => $('ul[class="' + ul + '"]').children.map((li) => li.textContent);
        const nodes = () => $('ul[class="rows"]').children.map((li) => li.firstChild);
        const copy = () => JSON.parse(JSON.stringify(S.rows));
        const isMap = (x) => x !== null && typeof x === 'object' && Object.getPrototypeOf(x) === Object.prototype;
        const shown = (rows) => rows.map((r) => r.n + (Array.isArray(r.x) || isMap(r.x) ? Object.keys(r.x).join(',') + '=' + Object.values(r.x).join(',') : '-') + (S.picked.includes(r.id) ? '*' : ''));
        assert.deepStrictEqual(texts('rows'), ['ap=1', 'b0=9*', 'c0,1=1,2']);
        const before = nodes();

        // Removing a row: the others come back as copies
        $('button[class="drop"]').dispatchEvent({ type: 'click' });
        await settle();
        assert.deepStrictEqual(texts('rows'), ['ap=1', 'c0,1=1,2']);
        assert.deepStrictEqual(nodes(), [before[0], before[2]], 'the rows left keep their nodes');

        // Copies that differ where the rows read them (or not), one change after the other: a value, a map's
        // keys, their order, names and values, a map turned string, null and back, a list's values and length, a list
        // turned map and back, and objects other than lists and maps
        const changes = [
          (r) => { r[0].n = 'A'; },
          (r) => { r[0].x = { p: 1, q: 2 }; },
          (r) => { r[0].x = { q: 2, p: 1 }; },
          (r) => { r[0].x = { q: 2, r: 1 }; },
          (r) => { r[0].x = { p: 1, r: 2 }; },
          (r) => { r[0].x = { p: 1, r: 3 }; },
          (r) => { r[0].x = 'p'; },
          (r) => { r[0].x = { p: 1 }; },
          (r) => { r[0].x = null; },
          (r) => { r[0].x = { p: 1 }; },
          (r) => { r[1].x = [1, 3]; },
          (r) => { r[1].x = [1]; },
          (r) => { r[1].x = { 0: 1 }; },
          (r) => { r[1].x = [1]; },
          (r) => { r[1].x = new Map(); },
          (r) => { r[1].x = new Map(); },
          (r) => { r[1].x = {}; },
          (r) => { r[1] = { x: r[1].x, n: r[1].n, id: r[1].id }; },
        ];
        for (const change of changes) {
          const rows = S.rows.map((r) => Object.assign({}, r));
          change(rows);
          S.rows = rows;
          await settle();
          assert.deepStrictEqual(texts('rows'), shown(rows), String(change));
        }
        assert.deepStrictEqual(texts('rows'), ['Ap=1', 'c=']);

        // A row changed in place, then replaced by a copy of what it now holds, before the list renders again:
        // the copy matches the changed row, not what the row shows
        S.rows[1].n = 'C';
        S.rows = copy();
        await settle();
        assert.deepStrictEqual(texts('rows'), ['Ap=1', 'C=']);

        // A value every row reads, replaced by a copy (the same), then by a different one
        S.picked = [2];
        await settle();
        S.picked = [3];
        await settle();
        assert.deepStrictEqual(texts('rows'), ['Ap=1', 'C=*']);

        // Items used whole: from nothing into a map, from a map into nothing, from one string into another
        S.odd = [{ k: 0, v: 'm' }, 'w'];
        await settle();
        assert.deepStrictEqual(texts('odd'), ['m', 'w']);
        S.odd = [{ k: 0, v: 'm' }, 'w'];
        await settle();
        S.odd = [null, 'v'];
        await settle();
        assert.deepStrictEqual(texts('odd'), ['', 'v']);
        assert.strictEqual(errors.length, 0);
        JS;

    // Shared state reaches the markup through its proxies: a change made through them shows in the row
    private const KEEP_SHARED = <<<'JS'
        const texts = () => $('ul[class="shared"]').children.map((li) => li.textContent);
        S.items[1].n = 'Q';
        await settle();
        assert.deepStrictEqual(texts(), ['p', 'Q']);
        S.items.push({ id: 3, n: 'r' });
        await settle();
        S.items[0].n = 'P';
        await settle();
        assert.deepStrictEqual(texts(), ['P', 'Q', 'r']);
        assert.strictEqual(errors.length, 0);
        JS;

    // What a component returns from if/else branches that read state: the browser switches between them
    private const IF_RETURN = <<<'JS'
        const root = () => $('[data-pe-id]');
        const rows = () => $('ul').children.map((li) => li.textContent);
        assert.deepStrictEqual(rows(), ['a', 'b']);
        $('ul').querySelectorAll('button')[1].click();
        await settle();
        assert.strictEqual($('p[class="log"]').textContent, 'b', 'the handlers of the markup the server sent run');
        $('button[class="clear"]').click();
        await settle();
        assert.strictEqual($('ul'), null);
        assert.strictEqual($('p[class="empty"]').textContent, 'nothing for annback', 'another return takes over, with the props it reads');
        $('p[class="empty"]').querySelector('button').click();
        await settle();
        assert.deepStrictEqual(rows(), ['a', 'b'], 'and back');
        assert.strictEqual($('p[class="log"]').textContent, 'b');
        S.items = [];
        await settle();
        assert.ok($('p[class="empty"]'), 'a condition on another state');
        S.mode = 'text';
        await settle();
        assert.ok($('p[class="empty"]'), 'an earlier if decides first');
        S.items = ['x'];
        await settle();
        assert.strictEqual(root().textContent, 'just text ann', 'a return of text');
        S.mode = 'none';
        await settle();
        assert.strictEqual(root().textContent, '', 'a return of nothing');
        S.mode = 'list';
        S.items = ['c', 'd'];
        await settle();
        assert.deepStrictEqual(rows(), ['c', 'd']);
        $('ul').querySelectorAll('button')[0].click();
        await settle();
        assert.strictEqual($('p[class="log"]').textContent, 'b,c', 'the handlers of markup the browser built run');
        assert.strictEqual(errors.length, 0);
        JS;

    private const TAGS_FROM_DATA = <<<'JS'
        // A port's island whose blocks take their tag names from state
        const tpl = JSON.stringify({ tree: ['div', {}, ['SCRIPT', {}, 'window.ran = true'], ['b', {}, 0]], parts: [[[1, 0], 2, null]] });
        window.__lyn.register('Port', {
          blocks: {
            0: (s) => __pe.h(s.tag, null, s.text),
            1: (s) => __pe.frag(__pe.h('b', null, 'before'), __pe.h(s.tag, null, s.text), __pe.h('i', null, 'after')),
            2: (s) => (s.on ? __pe.t(tpl, null, [s.text]) : null),
            3: (s) => __pe.h(s.svgTag, { r: '1' }, s.text),
          },
        });
        const island = $('[data-pe-comp="Port"]');
        const P = island.__peState;
        const reports = () => errors.map((e) => e.component + ': ' + e.where);
        const tags = (node = island) => node.childNodes.filter((n) => n.nodeType === 1)
          .flatMap((el) => [el.tagName.toLowerCase(), ...tags(el)]);
        assert.ok(P, 'the island hydrated');
        assert.deepStrictEqual(tags(), ['p', 'b', 'p', 'i', 'svg', 'circle']);

        P.tag = 'script';
        P.text = 'window.ran = true';
        await settle();
        assert.deepStrictEqual(tags(), ['b', 'i', 'svg', 'circle'], 'a <script> from data renders nothing; what is around it stays');
        assert.deepStrictEqual(reports(), ['Port: rendering <script>'], 'reported once');
        for (const tag of ['SCRIPT', 'ScRiPt']) {
          P.tag = tag;
          P.text = 'window.ran = "' + tag + '"';
          await settle();
          assert.deepStrictEqual(tags(), ['b', 'i', 'svg', 'circle'], 'in any case');
        }
        assert.strictEqual(errors.length, 1, 'still reported once');

        P.tag = 'base';
        P.text = '';
        await settle();
        assert.deepStrictEqual(tags(), ['b', 'i', 'svg', 'circle'], 'nor a <base>');
        P.tag = '#node';
        await settle();
        P.tag = 42;
        await settle();
        assert.deepStrictEqual(tags(), ['b', 'i', 'svg', 'circle'], 'nor what is not a tag name');

        // In an <svg>, where a script is an SVG element that runs as well
        P.svgTag = 'script';
        await settle();
        P.svgTag = 'svg:script';
        await settle();
        assert.deepStrictEqual(tags(), ['b', 'i', 'svg']);

        // A template that holds one: it keeps its shape, with an inert <template> where the script was
        P.on = true;
        P.text = 'hole';
        await settle();
        const div = island.querySelector('div');
        assert.deepStrictEqual(div.childNodes.map((n) => n.tagName.toLowerCase()), ['template', 'b']);
        assert.strictEqual(div.querySelector('b').textContent, 'hole', "the template's values still go where they belong");

        // The island goes on working
        P.tag = 'p';
        P.text = 'back';
        P.svgTag = 'circle';
        await settle();
        assert.deepStrictEqual(tags(), ['p', 'b', 'p', 'i', 'div', 'template', 'b', 'svg', 'circle']);
        assert.strictEqual(island.querySelector('p').textContent, 'back');
        assert.ok(!made.includes('script') && !made.includes('base') && !made.includes('svg:script'), 'no such element was ever made: ' + made.join(','));
        assert.strictEqual(window.ran, undefined);
        assert.deepStrictEqual(reports(), [
          'Port: rendering <script>', 'Port: rendering <base>', 'Port: rendering <#node>', 'Port: rendering <42>', 'Port: rendering <svg:script>',
        ], 'each refused name once (any case)');
        assert.ok(/could run data as code/.test(errors[0].error.message));
        assert.ok(/not a tag name/.test(errors[2].error.message));
        JS;

    // <textarea value={...}> in blocks: the server wrote the value as its text, which is all that shows it
    private const FILLED = <<<'JS'
        const area = (name) => $('textarea[class="' + name + '"]');
        const values = () => ['value', 'lines', 'empty', 'child', 'both', 'own', 'row1', 'row2', 'beside', 'hole', 'holechild'].map((name) => area(name).value);
        const served = ['saved text', '\nsecond\nthird', '', 'saved text', 'saved text', 'its own', 'one', 'two', 'saved text', 'saved text', 'saved text'];
        const field = area('value');
        assert.deepStrictEqual(values(), served, 'hydrated');
        assert.deepStrictEqual([$('select[class="pick"]').value, $('select[class="mark"]').querySelectorAll('option')[1].getAttribute('selected')], ['b', '']);
        assert.strictEqual(field.dirty, false, 'nothing set the value: a form can still reset it');
        assert.strictEqual(area('hole').defaultValue, 'saved text', 'so it can in markup that is built again');
        S.n = 1;
        await settle();
        assert.deepStrictEqual(values(), served, 'rendered again');
        assert.strictEqual(area('value'), field, 'the same element');
        S.t = 'new';
        S.lines = null;
        S.none = 'x';
        S.own = 'also';
        await settle();
        assert.deepStrictEqual(values(), ['new', '', 'x', 'new', 'new', 'also', 'one', 'two', 'new', 'new', 'new'], 'changed');
        assert.deepStrictEqual([field.defaultValue, area('hole').defaultValue], ['new', 'new'], 'what a reset brings back, as with an <input>');
        S.own = null;
        S.n = 2;
        await settle();
        assert.strictEqual(area('own').value, 'child 2', 'without a value, the children are its text again');
        S.n = 3;
        await settle();
        assert.strictEqual(area('own').value, 'child 3');
        S.own = 'back';
        await settle();
        assert.strictEqual(area('own').value, 'back');
        S.open = false;
        await settle();
        S.open = true;
        await settle();
        assert.deepStrictEqual([area('value').value, area('both').value, area('both').textContent], ['new', 'new', ''], 'made in the browser');
        assert.strictEqual(errors.length, 0);
        JS;

    private const TYPE_BEFORE = <<<'JS'
        for (const area of $$('textarea')) area.value = 'typed';
        JS;

    private const TYPED_BEFORE = <<<'JS'
        const typed = (name) => $('textarea[class="' + name + '"]').value;
        assert.deepStrictEqual(['value', 'lines', 'empty', 'child', 'both', 'row1', 'beside', 'hole', 'holechild'].map(typed), Array(9).fill('typed'), 'kept, as outside a block');
        const area = $('textarea[class="value"]');
        area.value = 'typed on';
        area.dispatchEvent({ type: 'input' });
        await settle();
        assert.strictEqual(S.t, 'typed on');
        assert.deepStrictEqual([area.value, typed('both'), typed('hole')], ['typed on', 'typed on', 'typed on']);
        JS;

    // Values and markup assigned in the branches of if/else chains that read state
    private const IF_VALUES = <<<'JS'
        const p = () => $('p');
        assert.strictEqual(p().className, 'cold');
        assert.strictEqual(p().textContent, 'none');
        assert.strictEqual($('div[class="panel"]'), null);
        $('button[class="inc"]').click();
        await settle();
        assert.deepStrictEqual([p().className, p().textContent], ['warm', 'some'], 'an elseif branch');
        S.n = 6;
        await settle();
        assert.deepStrictEqual([p().className, p().textContent], ['hot', 'many'], 'an if branch');
        $('button[class="open"]').click();
        await settle();
        assert.strictEqual($('div[class="panel"]').textContent, 'manyclose', 'markup assigned in a branch');
        S.n = 0;
        await settle();
        assert.strictEqual($('div[class="panel"]').textContent, 'noneclose', 'the value assigned before the if when no branch assigns it');
        $('div[class="panel"]').querySelector('button').click();
        await settle();
        assert.strictEqual($('div[class="panel"]'), null, 'its handler runs');
        assert.strictEqual(errors.length, 0);
        JS;

    private function runScenario(string $nodeBin, string $dir, string $name, string $html, string $before, string $scenario, string $afterRuntime = ''): void
    {
        $fakeDom = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $componentsJs = json_encode("{$dir}/components.js");
        $htmlJson = json_encode($html);
        $script = <<<JS
            const assert = require('assert');
            const { install, settle } = require({$fakeDom});
            const { \$, \$\$, errors } = install({$htmlJson});
            console.error = () => {};
            {$before}
            require({$runtime});
            {$afterRuntime}
            require({$componentsJs});
            const S = \$('[data-pe-id]').__peState;
            (async () => {
            {$scenario}
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
        $file = "{$dir}/scenario_" . preg_replace('/\W+/', '_', $name) . '.js';
        file_put_contents($file, $script);
        $out = [];
        exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "blocks scenario '{$name}' failed:\n" . implode("\n", $out) . "\n\nServer HTML:\n{$html}");
    }
}

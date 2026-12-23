<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;

final class CompilerTest
{
    public function run(): void
    {
        $this->testCapitalizedVsLowercaseFunctions();
        $this->testComparisonsNotConfusedWithJsx();
        $this->testApostropheInNestedJsxText();
        $this->testArrowParametersAreNotComponentVariables();
        $this->testNamesThatClashWithPhp();
        $this->testNavigateOptions();
        $this->testBrowserValuesInHandlers();
        $this->testLocalArraysHandedOverWithoutCopy();
        $this->testFixedMarkupBecomesTemplates();
        $this->testListRowsListWhatTheyRead();
        $this->testReactiveIf();
        $this->testReactiveStateAndEventsCompilation();
        $this->testStaticComponentProducesZeroJs();
        $this->testReactiveBlockAndArrayHelpers();
        $this->testHandlersCaptureLocalsAndProps();
        $this->testFileFunctionsUsedInMarkupBecomeBrowserHelpers();
        $this->testFunctionsCalledFromHandlersBecomeServerFunctions();
        $this->testMarkupCallsWhatCantRunInTheBrowserOnTheServer();
        $this->testOperatorsKeepPhpSemantics();
        $this->testStatementsStayOnTheirLines();
    }

    /** An error names a line of the .lyn file: what the compiler adds or takes away moves no statement. */
    private function testStatementsStayOnTheirLines(): void
    {
        $src = <<<'PHP'
<?php
namespace Lines;

function add(int $by): int
{
    return $by + 1; // mark
}

function Counter(
    int $from = 0,
    string $label = 'x',
): mixed
{
    $n = state($from);
    $before = strlen($label); // mark
    $list = [1, 2]; // mark
    $icon = <span
        class="icon"
    >
        *
    </span>;
    $after = $before + 1; // mark
    if ($after > 100) {
        return <p>
            {$label}
        </p>;
    }
    $last = $after; // mark
    return <main>
        {$icon}
        <ul>
            {array_map(fn($i) => <li>
                {$i}
            </li>, $list)}
        </ul>
        <button onClick={() => $n = add($n)}>
            {$n > 3
                ? 'many'
                : $n}
        </button>
    </main>;
}

function between(): string { return 'y'; } // mark

function Plain(): mixed { return <b>
    fixed
</b>; }

final class After { const X = 1; } // mark
PHP;
        foreach ([$src, str_replace("\n", "\r\n", $src)] as $source) {
            $lines = explode("\n", $source);
            $compiled = explode("\n", Lyn::compileSource($source)->phpCode);
            $marked = 0;
            foreach ($lines as $i => $line) {
                if (str_contains($line, '// mark')) {
                    $marked++;
                    Assert::same(trim($line), trim($compiled[$i] ?? ''), 'line ' . ($i + 1));
                }
            }
            Assert::same(7, $marked);
        }
    }

    private function testCapitalizedVsLowercaseFunctions(): void
    {
        $src = <<<'PHP'
<?php
function helperLower(string $s): string {
    return strtoupper($s);
}

function Greeting(string $name): mixed {
    return <h1>Hello {helperLower($name)}</h1>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::same(['Greeting'], $compiled->componentNames, 'Only capitalized function is a component');
        Assert::contains("ComponentRegistry::register('Greeting'", $compiled->phpCode);
        Assert::notContains("ComponentRegistry::register('helperLower'", $compiled->phpCode);
    }

    private function testComparisonsNotConfusedWithJsx(): void
    {
        $src = <<<'PHP'
<?php
function Compare(int $a, int $b): mixed {
    $isLess = $a < $b;
    $check = ($a < 10 && $b > 2);
    return <div class={$isLess ? 'lt' : 'gte'}>{$check ? 'ok' : 'no'}</div>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains('$isLess = $a < $b;', $compiled->phpCode);
        Assert::contains('($a < 10 && $b > 2)', $compiled->phpCode);
        Assert::contains("return new \\Lyn\\Runtime\\RawHtml('<div' . \\Lyn\\Runtime\\Html::attribute('class', (\$isLess ? 'lt' : 'gte')) . '>' . \\Lyn\\Runtime\\Html::child((\$check ? 'ok' : 'no')) . '</div>');", $compiled->phpCode, 'markup is one string, its static parts written out');
    }

    private function testApostropheInNestedJsxText(): void
    {
        $src = <<<'PHP'
<?php
function Hint(string $panel, int $a, int $b): mixed {
    return <div>
        {$panel === 'edit' ? (
            <form><div class="hint">Edits in the first 5 minutes don't create a revision.</div></form>
        ) : null}
        {$a < $b ? <span>it's less</span> : <span>"more"</span>}
    </div>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains("don&#039;t create a revision.", $compiled->phpCode, 'An apostrophe in nested JSX text is text');
        Assert::contains("it&#039;s less", $compiled->phpCode);
        Assert::contains("'<span>&quot;more&quot;</span>'", $compiled->phpCode);
        Assert::contains('$a < $b', $compiled->phpCode, 'A comparison inside {...} stays a comparison');

        $bad = "<?php\nfunction Bad(string \$x): mixed {\n    return <p>{\$x === 'a ? 1 : 2}</p>;\n}\n";
        try {
            Lyn::compileSource($bad);
            Assert::true(false, 'An unclosed string inside {...} is an error');
        } catch (\Throwable $e) {
            Assert::contains('Unclosed string', $e->getMessage());
        }
    }

    private function testArrowParametersAreNotComponentVariables(): void
    {
        $src = <<<'PHP'
<?php
function Finder(array $items): mixed {
    $q = state('');
    $matches = array_filter($items, fn($t) => str_starts_with($t, $q));
    $sorted = array_map(function ($u) use ($q) { $v = $u . $q; return $v; }, $items);
    return <div>
        <input onInput={(e) => { $t = e.target.value; $u = $t; $v = $u; $q = $v; }} />
        <p>{count($matches)} {count($sorted)}</p>
    </div>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains('let $t', $compiled->jsCode, 'A handler local may reuse an arrow function parameter name');
    }

    private function testNamesThatClashWithPhp(): void
    {
        Assert::throws(
            fn () => Lyn::compileSource("<?php\nfunction New(): mixed {\n    return <p>new</p>;\n}\n"),
            "'New' is a reserved word in PHP",
        );
        Assert::throws(
            fn () => Lyn::compileSource("<?php\nfunction list(): array {\n    return [];\n}\n"),
            "'list' is a reserved word in PHP",
        );

        $board = "<?php\nnamespace App\\Pages;\n\nuse function App\\Data\\leaderboard;\n\nfunction Leaderboard(): mixed {\n    return <p>{count(leaderboard())}</p>;\n}\n";
        Assert::throws(fn () => Lyn::compileSource($board), "Leaderboard() can't be declared in this file: it imports App\\Data\\leaderboard()");
        Assert::throws(fn () => Lyn::compileSource($board), 'Line 6, column 10', 'The error points at the declaration');
        $aliased = str_replace(['leaderboard;', 'count(leaderboard())'], ['leaderboard as leaderboardData;', 'count(leaderboardData())'], $board);
        Assert::contains('App\\Data\\leaderboard', Lyn::compileSource($aliased)->phpCode, 'An aliased import is fine');

        $clock = <<<'PHP'
<?php
namespace App;

function Time(int $ts): mixed {
    return <time>{date('H:i', $ts)}</time>;
}

function Clock(): mixed {
    $now = time();
    return <p><Time ts={$now} /></p>;
}
PHP;
        Assert::throws(fn () => Lyn::compileSource($clock), "time() here calls the component Time, not PHP's time()");
        Assert::throws(fn () => Lyn::compileSource($clock), 'Line 9, column 12', 'The error points at the call');

        // \time() is PHP's, and a method named like a keyword is fine
        $ok = str_replace('$now = time();', '$now = \\time();', $clock);
        Lyn::compileSource($ok);
        Lyn::compileSource("<?php\nclass Repo { public function list(): array { return []; } }\nfunction Rows(): mixed {\n    return <p>{count((new Repo())->list())}</p>;\n}\n");
    }

    private function testNavigateOptions(): void
    {
        $src = <<<'PHP'
<?php
function SignIn(): mixed {
    $email = state('');
    return <div>
        <button onClick={() => navigate('/home?u=' . urlencode($email), reload: true)}>in</button>
        <button onClick={() => navigate('/out', replace: true)}>out</button>
        <button onClick={() => navigate('?tab=billing', shallow: true, title: 'Billing')}>tab</button>
    </div>;
}
PHP;
        $js = Lyn::compileSource($src)->jsCode;
        Assert::contains(', {reload: true})', $js);
        Assert::contains('window.__lyn.navigate("/out", {replace: true})', $js);
        Assert::contains('window.__lyn.navigate("?tab=billing", {shallow: true, title: "Billing"})', $js);
        Assert::throws(
            fn () => Lyn::compileSource(str_replace('reload: true', 'reloads: true', $src)),
            "navigate() has no option 'reloads'",
        );
    }

    private function testBrowserValuesInHandlers(): void
    {
        $src = <<<'PHP'
<?php
function Editor(): mixed {
    $n = state(0);
    return <div>
        <textarea id="ta" onKeyUp={() => { $el = document.getElementById('ta'); $el->classList->add('open'); $n = $el->selectionStart; }}></textarea>
        <button onClick={() => { document.getElementById('ta').value = ''; document.body.className = 'dark'; }}>clear</button>
        <p>{$n}</p>
    </div>;
}
PHP;
        $js = Lyn::compileSource($src)->jsCode;
        Assert::contains("\$el.classList.add(\"open\")", $js, 'Methods on a handler variable holding a browser value');
        Assert::contains("document.getElementById(\"ta\").value = \"\"", $js, 'Assigning to a browser API chain');
        Assert::contains("document.body.className = \"dark\"", $js);
        Assert::throws(
            fn () => Lyn::compileSource(str_replace('$el->selectionStart', '$el.selectionStart', $src)),
            'In PHP, $el.selectionStart joins strings; to use a property or method of a browser value write $el->selectionStart',
        );
    }

    private function testLocalArraysHandedOverWithoutCopy(): void
    {
        $src = <<<'PHP'
<?php
function Lists(): mixed {
    $rows = state([]);
    $other = state([]);
    return <div>
        <button onClick={() => { $fresh = []; for ($i = 0; $i < 3; $i++) { $fresh[] = $i; } $rows = $fresh; }}>last</button>
        <button onClick={() => { $kept = [1]; $rows = $kept; $kept[] = 2; $other = $kept; }}>kept</button>
        <button onClick={() => { $loop = [1]; for ($i = 0; $i < 2; $i++) { $rows = $loop; $loop[] = $i; } }}>loop</button>
        <button onClick={() => { $seen = [1]; $f = fn() => count($seen); $rows = $seen; $other = [$f()]; }}>closure</button>
        <p>{count($rows)} {count($other)}</p>
    </div>;
}
PHP;
        $js = Lyn::compileSource($src)->jsCode;
        Assert::contains('s.rows = $fresh;', $js, 'A local array nothing reads afterwards is handed over as it is');
        Assert::contains('s.rows = __pe.php.copy($kept);', $js, 'A local array changed afterwards is copied');
        Assert::contains('s.other = $kept;', $js);
        Assert::contains('s.rows = __pe.php.copy($loop);', $js, "A loop's next pass reads it again");
        Assert::contains('s.rows = __pe.php.copy($seen);', $js, 'A closure may read it later');
    }

    private function testFixedMarkupBecomesTemplates(): void
    {
        $src = <<<'PHP'
<?php
function Rows(): mixed {
    $rows = state([]);
    return <table><tbody>{array_map(fn($r) => <tr key={$r['id']}><td class="id">{$r['id']}</td><td><a onClick={() => $rows = []}>{$r['label']}</a></td></tr>, $rows)}</tbody>
        <tfoot>{array_map(fn($r) => <tr><td class="id">{$r['id']}</td><td>{$r['label']}</td></tr>, $rows)}</tfoot>
        <ul>{array_map(fn($r) => <li><input value={$r['label']} /></li>, $rows)}</ul></table>;
}
PHP;
        $js = Lyn::compileSource($src)->jsCode;
        Assert::contains('__pe.l("{\"tree\":[\"tr\",{},[\"td\",{\"class\":\"id\"},0],[\"td\",{},[\"a\",{},0]]]', $js, 'A keyed row of fixed shape compiles to a delegated list template');
        Assert::contains('\"events\":[[[1,0],\"click\"]]}",s.rows,($r)=>($r["id"]),', $js, 'Keyed list separates row values from delegated handlers');
        Assert::contains('__pe.t("{\"tree\":[\"tr\",{},[\"td\",{\"class\":\"id\"},0],[\"td\",{},0]]', $js, 'A non-keyed element of fixed shape is built once and cloned');
        Assert::contains('__pe.h("li", null, __pe.h("input"', $js, 'Form fields stay out of templates, so the first render keeps what the user typed');
    }

    /**
     * A keyed list tells the browser what its rows read from outside themselves, so a row whose item and those
     * values are unchanged keeps its nodes; a row that can show something else for the same values has no list.
     */
    private function testListRowsListWhatTheyRead(): void
    {
        $src = <<<'PHP'
<?php
function fmt(string $s): string { return '<' . $s . '>'; }

function Rows(string $unit): mixed {
    $rows = state([]);
    $sel = state(0);
    $picked = state([]);
    $prefix = state('#');
    $col = state('n');
    $label = strtoupper($prefix);
    return <div>
        <ul class="a">{array_map(fn($r) => <li key={$r['id']} class={$r['id'] === $sel ? 'on' : ''} onClick={() => $picked[] = $r['id']}>{$r['n']}</li>, $rows)}</ul>
        <ul class="b">{array_map(fn($r) => <li key={$r['id']}>{$label}{$unit}{count($rows)}{in_array($r['id'], $picked) ? 'y' : 'n'}</li>, $rows)}</ul>
        <ul class="c">{array_map(fn($r) => <li key={$r['id']}>{implode(',', array_map(fn($t) => strtoupper($t), $r['tags']))}</li>, $rows)}</ul>
        <ul class="d">{array_map(fn($r) => <li key={$r['id']}><b>row</b></li>, $rows)}</ul>
        <ul class="e">{array_map(fn($r) => <li key={$r['id']}>{fmt($r['n'])}</li>, $rows)}</ul>
        <ul class="f">{array_map(fn($r) => <li key={$r['id']}>{mt_rand(1, 6)}</li>, $rows)}</ul>
        <ul class="g">{array_map(fn($r) => <li key={$r['id']}>{$r['on'] ? <b>{$r['n']}</b> : ''}</li>, $rows)}</ul>
        <ul class="h">{array_map(fn($r) => <li key={$r['id']}>{array_map(fn($t) => <i key={$t}>{$t}{$r['n']}</i>, $r['tags'])}</li>, $rows)}</ul>
        <ul class="i">{array_map(fn($r) => <li key={$r['id']}>{$r['x']['y']}{$r[0]}{isset($r['z']) ? 1 : 0}</li>, $rows)}</ul>
        <ul class="j">{array_map(fn($r) => <li key={$r['id']}>{$unit}</li>, $rows)}</ul>
        <ul class="k">{array_map(fn($r) => <li key={$r['id']}>{$r['n']}{count($r)}</li>, $rows)}</ul>
        <ul class="l">{array_map(fn($r) => <li key={$r['id']}>{implode(',', array_map(fn($r) => $r * 2, $r['nums']))}</li>, $rows)}</ul>
        <ul class="m">{array_map(fn($r) => <li key={$r['id']}>{$r[$col]}</li>, $rows)}</ul>
    </div>;
}
PHP;
        $js = Lyn::compileSource($src)->jsCode;
        Assert::contains(<<<'JS'
            ($r,__lv,__lo)=>{__lv[__lo]=(__pe.php.same($r["id"], s.sel) ? "on" : "");__lv[__lo+1]=$r["n"]},[(s, p, e, $r) => {
            JS, $js, "A row's class reads \$sel");
        Assert::matches('/s\.picked = __pe\.php\.append\(s\.picked, __pe\.php\.copy\(\$r\["id"\]\)\);\s*\}\],\(\)=>\[s\.sel\],/', $js, "Its handler's reads are not the row's");
        Assert::contains('()=>[s.sel],(a,b)=>(a["id"]===b["id"]||__pe.eq(a["id"],b["id"]))&&(a["n"]===b["n"]||__pe.eq(a["n"],b["n"])))', $js, 'A copy of an item keeps its row when it has the same values where the row reads it');
        Assert::contains(',null,()=>[s.prefix,p.unit,s.rows,s.picked],(a,b)=>(a["id"]===b["id"]', $js, 'A derived value is read through the state it comes from, then a prop, the list itself and another array');
        Assert::contains('$r["tags"]))},null,()=>[],(a,b)=>(a["tags"]===b["tags"]||__pe.eq(a["tags"],b["tags"])))', $js, "A closure's own parameter is not read from outside");
        Assert::contains('(a,b)=>(a["x"]?.["y"]===b["x"]?.["y"]||__pe.eq(a["x"]?.["y"],b["x"]?.["y"]))&&(a[0]===b[0]||__pe.eq(a[0],b[0]))&&(a["z"]===b["z"]||__pe.eq(a["z"],b["z"])))', $js, 'Paths go as deep as the row reads, with numeric keys and isset() too');
        Assert::contains('__lv[__lo]=p.unit},null,()=>[p.unit],(a,b)=>true)', $js, 'A row that reads nothing of its item keeps its nodes for any copy');
        Assert::contains('__pe.php.count($r)},null,()=>[])', $js, 'A row that uses its whole item compares all of it');
        Assert::contains('__lv[__lo]=__pe.php.at($r, s.col)},null,()=>[s.col])', $js, 'So does a row that reads its item at a key it computes (its own keys only)');
        Assert::contains('__pe.php.array_map(($r) => (($r * 2)), $r["nums"]))},null,()=>[],(a,b)=>(a["nums"]===b["nums"]', $js, 'A closure parameter with the same name is not the item');
        Assert::contains('s.rows,($r)=>($r["id"]),null,null)', $js, 'A row without values has nothing to keep');
        Assert::contains('__pe.fn.fmt($r["n"])},null)', $js, 'A function from a .lyn file can read the time or a random number: its rows are patched every time');
        Assert::contains('__pe.php.rand(1, 6)},null)', $js, 'So can rand()');
        Assert::contains('__pe.h("b", null, $r["n"]) : "")},null)', $js, 'Markup in a row is patched every time');
        Assert::contains('($t,__lv,__lo)=>{__lv[__lo]=$t;__lv[__lo+1]=$r["n"]},null,()=>[$r])},null)', $js, "A list inside a row reads the outer row's item from outside, and the outer rows are patched every time");
    }

    private function testReactiveIf(): void
    {
        $js = static fn (string $src): string => Lyn::compileSource("<?php\n" . $src)->jsCode;
        $php = static fn (string $src): string => Lyn::compileSource("<?php\n" . $src)->phpCode;

        // Returns chosen by an if on state become one block; the browser gets them as ?:
        $src = <<<'PHP'
function A(string $who = 'x'): mixed {
    $open = state(false);
    if ($open) {
        return <p onClick={() => $open = false}>{$who}</p>;
    } elseif ($who === 'y') return;
    $n = 1;
    if ($n > 0) { echo ''; }
}
PHP;
        $out = $php($src);
        Assert::contains("return \$__pe->reactiveBlock(0, ( new \\Lyn\\Runtime\\RawHtml('<p>' . \\Lyn\\Runtime\\Html::child((\$who)) . '</p>')), ['if:1' => (\$__pe->decisions[1] ?? \$__pe->decide(1, @(\$who === 'y'))), 'who' => \$who]);", $out);
        Assert::contains("return \$__pe->reactiveBlock(0, (null), ['if:1' => (\$__pe->decisions[1] ?? \$__pe->decide(1, @(\$who === 'y'))), 'who' => \$who]);", $out, 'an empty return');
        Assert::contains("return \$__pe->reactiveBlock(0, null, ['if:1' => (\$__pe->decisions[1] ?? \$__pe->decide(1, @(\$who === 'y'))), 'who' => \$who ?? null]);\n}", $out, 'the end of the body, when it can be reached');
        Assert::notContains('data-pe-e', $out, 'the browser attaches the handlers of the markup it renders');
        Assert::contains('0: (s, p) => ((__pe.php.bool(s.open) ? __pe.h("p", { "onClick"', $js($src));
        Assert::contains(': (p["if:1"] ? null : null)))', $js($src));

        // A ?: that reads state at the top of a return
        Assert::contains('blocks: {', $js('function B() { $on = state(true); return $on ? <b>on</b> : <i>off</i>; }'));
        // Returns that props alone choose stay as they are
        Assert::notContains('blocks', $js('function C(bool $big = false) { $n = state(0); if ($big) { return <b>{$n}</b>; } return <i>{$n}</i>; }'));

        // Values assigned in the branches of if/else chains, braced or not, nested, with or without a value before
        $src = <<<'PHP'
function D(bool $compact = false): mixed {
    $n = state(0);
    $label = 'none';
    if ($n > 5) $label = 'many';
    elseif ($n > 0) { $label = 'some'; }
    if ($compact) { if ($n > 2) { $c = "big"; } else { $c = "small"; } } else { $c = "full"; }
    $panel = null;
    if ($n > 9) { $panel = <b onClick={() => $n = 0}>{$label}</b>; }
    return <p class={$c}>{$label}{$panel}</p>;
}
PHP;
        $out = $js($src);
        // (s.n could be null or a string: compared as PHP compares them, not with JS's >)
        Assert::contains('((__pe.php.cmp(s.n, 5) > 0) ? "many" : ((__pe.php.cmp(s.n, 0) > 0) ? "some" : "none"))', $out);
        Assert::contains('(p["if:1"] ? ((__pe.php.cmp(s.n, 2) > 0) ? "big" : "small") : "full")', $out);
        Assert::contains('blocks: {', $out, 'a value holding markup re-renders as a block');
        Assert::contains("\$panel = new \\Lyn\\Runtime\\RawHtml('<b>' . \\Lyn\\Runtime\\Html::child((\$label)) . '</b>');", $php($src), 'and the server renders it as the browser does');

        // Statements around them that the browser doesn't need are passed over
        $src = <<<'PHP'
function S(int $start = 0): mixed {
    $n = state(0);
    ;
    {
        if ($n > 1) { $word = 'big'; } else if ($n > 0) { $word = 'one'; } else { $word = 'none'; }
    }
    if ($start > 0): $x = 1; endif;
    if ($n > 7): $size = 'L'; if ($n > 8): $size = 'XL'; endif; elseif ($n > 6): $size = 'M'; else: $size = 'S'; endif;
    foreach ([1] as $i): foreach ([2] as $j): if ($i): endif; endforeach; endforeach;
    foreach ([1] as $i) echo '';
    do { $k = 1; } while (false);
    try { $t = 1; } catch (\Exception $e) { $t = 2; } finally { $t = 3; }
    function sInner(): int { return 1; }
    if ($n > 3) { $start = 1; }
    if ($n > 5) return <b>{$word}</b>;
    return <i>{$word}{$size}</i>;
}
PHP;
        $out = $js($src);
        Assert::contains('((__pe.php.cmp(s.n, 1) > 0) ? "big" : ((__pe.php.cmp(s.n, 0) > 0) ? "one" : "none"))', $out, 'else if, in a block');
        Assert::contains('((__pe.php.cmp(s.n, 7) > 0) ? ((__pe.php.cmp(s.n, 8) > 0) ? "XL" : "L") : ((__pe.php.cmp(s.n, 6) > 0) ? "M" : "S"))', $out, 'if: elseif: else: endif;');
        Assert::contains('blocks: {', $out);
        Assert::throws(fn () => $js(str_replace('<i>{$word}{$size}</i>', '<i>{$start}</i>', $src)), '$start depends on state', 'a parameter assigned in an if on state');
        Assert::contains('if ($n) }', $php('function T() { $n = state(0); if ($n) }'), 'an if with nothing after it is left for PHP to report');
        Assert::contains('foreach ([1] as $i): }', $php('function U() { $n = state(0); foreach ([1] as $i): }'));

        // What can't be followed
        Assert::throws(fn () => $js('function E() { $n = state(0); foreach ([1] as $i) { return <p>x</p>; } if ($n) { return <b>y</b>; } return null; }'), 'but this return is inside a loop, a switch or a try');
        Assert::throws(fn () => $js('function F(string $s = "") { $n = state(0); if ($n) { return <b>y</b>; } $up = strtoupper($s); return <i>{$up}</i>; }'), '$up is computed after this return');
        Assert::throws(fn () => $js('function G() { $n = state(0); $a = "x"; $b = $a; if ($n) { $a = "y"; } return <i>{$a}{$b}</i>; }'), 'or read between two of its assignments');
        Assert::throws(fn () => $js('function H() { $n = state(0); $a = "x"; if ($n) { $a .= "y"; } return <i>{$a}</i>; }'), 'with an operator like .= or ++');
        Assert::throws(fn () => $js('function I() { $n = state(0); if ($n) { $a = "y"; } else { $a = "z"; } $a = $a . "!"; return <i>{$a}</i>; }'), 'or read between two of its assignments');
    }

    private function testReactiveStateAndEventsCompilation(): void
    {
        $src = <<<'PHP'
<?php
function Counter(int $initial = 0): mixed {
    $count = state($initial);
    $doubled = $count * 2;
    return (
        <div>
            <span>{$count} / {$doubled}</span>
            <button onClick={() => $count++} disabled={$count <= 0}>+</button>
        </div>
    );
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains("\$__pe->state('count', \$initial)", $compiled->phpCode);
        Assert::contains('$__pe->reactiveText(0', $compiled->phpCode);
        Assert::contains('$__pe->reactiveText(1', $compiled->phpCode);
        Assert::contains("window.__lyn.register(\"Counter\"", $compiled->jsCode);
        Assert::contains("s.count = __pe.php.inc(s.count)", $compiled->jsCode, "++ as PHP counts: null, strings");
        Assert::contains("0: (s, p) => (s.count)", $compiled->jsCode);
        Assert::contains("1: (s, p) => ((s.count * 2))", $compiled->jsCode);
        Assert::contains("attr: \"disabled\"", $compiled->jsCode);
    }

    private function testStaticComponentProducesZeroJs(): void
    {
        $src = <<<'PHP'
<?php
function Badge(string $text, string $tone = 'info'): mixed {
    return <span class={"badge badge-{$tone}"}>{$text}</span>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::same('', $compiled->jsCode, 'Static component should emit zero JS');
    }

    private function testReactiveBlockAndArrayHelpers(): void
    {
        $src = <<<'PHP'
<?php
function Todo(): mixed {
    $draft = state('');
    $items = state(['a']);
    return (
        <div>
            <input value={$draft} onInput={(e) => $draft = e.target.value} />
            <button onClick={() => { $items[] = trim($draft); $draft = ''; }}>Add</button>
            <ul>
                {array_map(fn($item) => <li>{$item}</li>, $items)}
            </ul>
        </div>
    );
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains('$__pe->reactiveBlock(0', $compiled->phpCode);
        Assert::contains('s.draft = e.target.value', $compiled->jsCode);
        Assert::contains('s.items = __pe.php.append(s.items, __pe.php.trim(s.draft));', $compiled->jsCode);
        Assert::contains('__pe.php.array_map(($item) => (__pe.h("li", null, $item)), s.items)', $compiled->jsCode);
    }

    private function testHandlersCaptureLocalsAndProps(): void
    {
        $src = <<<'PHP'
<?php
function Reset(int $initial, string $label): mixed {
    $count = state($initial);
    $step = $initial > 10 ? 5 : 1;
    return <div>
        <button onClick={() => $count = $initial}>{$label}</button>
        <button onClick={() => $count += $step}>+</button>
        <p>{$count}</p>
    </div>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains("\$__pe->elementAttribute(0, ['initial' => \$initial])", $compiled->phpCode, 'Only what the handler reads is captured');
        Assert::contains("\$__pe->elementAttribute(1, ['step' => \$step])", $compiled->phpCode);
        Assert::notContains("'label' =>", $compiled->phpCode, 'Static props are not sent to the browser');
        Assert::contains('s.count = p.initial;', $compiled->jsCode);
        Assert::contains('s.count = __pe.php.add(s.count, p.step);', $compiled->jsCode);
    }

    private function testFileFunctionsUsedInMarkupBecomeBrowserHelpers(): void
    {
        $src = <<<'PHP'
<?php
function label(int $n): string {
    return $n === 1 ? 'item' : 'items';
}
function Cart(): mixed {
    $n = state(1);
    return <p>{$n} {label($n)}</p>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains('__pe.fn.label = ', $compiled->jsCode);
        Assert::contains('__pe.fn.label(s.n)', $compiled->jsCode);
        Assert::same([], $compiled->serverFunctions, 'A function only used in markup is not exposed over HTTP');
        Assert::notContains('ServerRegistry::register', $compiled->phpCode);
    }

    private function testFunctionsCalledFromHandlersBecomeServerFunctions(): void
    {
        $src = <<<'PHP'
<?php
function saveNote(string $text): string {
    return 'saved ' . $text;
}
function secretHelper(): string {
    return 'never exposed';
}
function Notes(): mixed {
    $text = state('');
    $status = state('');
    return <div>
        <input value={$text} onInput={(e) => $text = e.target.value} />
        <button onClick={() => $status = saveNote($text)}>Save</button>
        <p>{$status}</p>
    </div>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::same(['saveNote'], $compiled->serverFunctions);
        Assert::contains("\\Lyn\\Runtime\\ServerRegistry::register('saveNote', \\saveNote(...));", $compiled->phpCode);
        Assert::notContains("'secretHelper'", $compiled->phpCode);
        Assert::contains('fn: async (s, p, e) => {', $compiled->jsCode, 'Handlers that call the server are async');
        Assert::contains('s.status = (await window.__lyn.callServer("saveNote", [s.text]));', $compiled->jsCode);
        Assert::notContains('__pe.fn.saveNote', $compiled->jsCode, 'A server function is not shipped to the browser');
    }

    private function testMarkupCallsWhatCantRunInTheBrowserOnTheServer(): void
    {
        $src = <<<'PHP'
<?php
function now(): string { return date('H'); }
function tag(string $s, string $wrap = 'b'): string { return file_exists('/x') ? '' : "<{$wrap}>{$s}"; }
function twice(int $n): int { return $n * 2; }
function Demo(): mixed
{
    $n = state(1);
    $all = array_map(tag(...), ['a']);
    $o = new ArrayObject([]);
    $c = $o->count();
    return <p>{now() . $n}{tag(s: 'x' . $n, wrap: 'i')}{twice($n)}{implode(',', $all)}</p>;
}
PHP;
        $c = Lyn::compileSource($src);
        Assert::contains('window.__lyn.serverValue("now", [], "now#', $c->jsCode, 'date() keeps now() on the server');
        Assert::contains('window.__lyn.serverValue("tag", {"s": ("x" + __pe.php.strval(s.n)), "wrap": "i"}, "tag#', $c->jsCode, 'named arguments');
        Assert::contains('__pe.fn.twice(s.n)', $c->jsCode, 'what can run in the browser does');
        Assert::contains("\\Lyn\\Runtime\\ComponentRegistry::remember('now', now(...), )", $c->phpCode);
        Assert::contains("\\Lyn\\Runtime\\ComponentRegistry::remember('tag', tag(...), s: 'x' . \$n, wrap: 'i')", $c->phpCode);
        Assert::contains('$all = array_map(tag(...), [\'a\']);', $c->phpCode, 'a first-class callable stays as it is');
        Assert::contains('$c = $o->count();', $c->phpCode);
        Assert::contains("ServerRegistry::register('now', \\now(...));", $c->phpCode, 'reachable from the browser');
        Assert::notContains("register('twice'", $c->phpCode);
    }

    private function testOperatorsKeepPhpSemantics(): void
    {
        $src = <<<'PHP'
<?php
function Ops(): mixed {
    $a = state('5');
    return <p title={$a . 'px'}>{$a + 1} {$a == 5 ? 'loose' : 'no'} {$a ?: 'empty'}</p>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains('__pe.php.add(s.a, 1)', $compiled->jsCode);
        Assert::contains('__pe.php.eq(s.a, 5)', $compiled->jsCode);
        Assert::contains('__pe.php.strval(s.a)', $compiled->jsCode);
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\Client\Parser;
use Lyn\Compiler\CompileError;
use Lyn\Compiler\FileCompiler;
use Lyn\Compiler\JsMinifier;
use Lyn\Compiler\Project\CompileSession;
use Lyn\Compiler\Project\SourceUnit;
use Lyn\Compiler\Project\SymbolTable;
use Lyn\Lyn;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Runtime\ComponentRegistry;
use RuntimeException;

/**
 * The compiler for code that runs in the browser (src/Compiler/Client): the PHP subset it parses, the mistakes it
 * reports, and the JavaScript it emits, run in Node and compared with what PHP does with the same code.
 *
 * In the sources below, ‸ marks where an error must point; it is taken out before compiling.
 */
final class ClientCompilerTest
{
    private const MARK = '‸';

    private string $node = '';

    public function run(): void
    {
        $this->node = Os::node();

        $this->testParserErrors();
        $this->testTruncatedCode();
        $this->testEmitterErrors();
        $this->testHelperErrorsNameTheFunction();
        $this->testStaleSymbolTable();
        if ($this->node === '') {
            echo "  (ClientCompilerTest: Node checks skipped, node not found)\n";
            return;
        }
        $this->testFunctionsBehaveLikePhp();
        $this->testHandlersBehaveLikePhp();
        $this->testBrowserApisInHandlers();
        $this->testMarkupRendersLikePhp();
    }

    // ---------------------------------------------------------------------------------------------
    // Mistakes, reported where they are

    /** A component with state ($n, $items) whose markup re-renders {$expr}. */
    private static function markup(string $expr, string $before = ''): string
    {
        return "<?php\n{$before}function C(): mixed {\n    \$n = state(0);\n    \$items = state([1, 2]);\n    return <p>{{$expr}}</p>;\n}\n";
    }

    /** A component whose button runs $body as its click handler. */
    private static function handler(string $body, string $before = ''): string
    {
        return "<?php\n{$before}function C(): mixed {\n    \$n = state(0);\n    \$items = state([1, 2]);\n    return <button onClick={() => { {$body} }}>{\$n}</button>;\n}\n";
    }

    private function testParserErrors(): void
    {
        $this->assertErrors([
            [self::markup('$n‸; $n'), "Unexpected ';': only a single expression is allowed here"],
            [self::markup('$n ‸$n'), "Unexpected '\$n'"],
            [self::markup('$n + ‸)'), "Unexpected ')'"],
            [self::markup('$n +‸ '), 'Expected an expression but the code ended'],
            [self::markup('$n->‸'), 'Unexpected end of code'],
            [self::markup('max($n, 2‸'), "Expected ',' or ')' but the code ended"],
            [self::markup('max($n ‸2)'), "Expected ',' or ')' but found '2'"],
            [self::markup('($n‸'), "Expected ')' but the code ended"],
            [self::markup('[$n,‸'), "Missing ']'"],
            [self::markup('[$n,‸, 1]'), 'Empty array elements are not supported'],
            [self::markup('[‸&$n]'), 'References (&) are not supported in browser code'],
            [self::markup('‸&$n'), 'References (&) are not supported in browser code'],
            [self::markup('‸isset() ? $n : 1'), 'isset() needs at least one argument'],
            [self::markup('isset($n ‸1)'), "Expected ',' or ')' but found '1'"],
            [self::markup('strlen(‸...) . $n'), 'First-class callable syntax (fn(...)) is not supported in browser code'],
            [self::markup('1 ‸= $n'), 'Cannot assign to this expression'],
            [self::markup('$n ? 1 : 2 ‸? 3 : 4'), 'Nested ternary operators need parentheses'],
            [self::markup('$n ‸instanceof Foo'), "'instanceof' is not supported in browser code"],
            [self::markup('‸--1 . $n'), "'--' needs a variable"],
            [self::markup('max($n, 1)‸++'), "Unexpected '++'"],
            [self::markup('‸(object) $n'), 'The (object) cast is not supported in browser code'],
            [self::markup('‸(unset) $n'), 'The (unset) cast is not supported in browser code'],
            [self::markup('‸clone $n'), "'clone' is not supported in browser code"],
            [self::markup('‸print $n'), "'print' does not work in the browser"],
            [self::markup('‸include $n'), "'include' is not available in the browser"],
            [self::markup('‸new Foo($n)'), "'new' is only supported for exceptions in browser code"],
            [self::markup('‸$$n'), 'Variable variables ($$name) are not supported in browser code'],
            [self::markup('‸`ls $n`'), 'Shell commands (backticks) are not available in the browser'],
            [self::markup('list(‸$a) = $n'), 'Assignments are not allowed in markup that updates in the browser'],
            [self::markup('$n‸::X'), 'Static access (::) is not available in the browser'],
            [self::markup('‸Foo::bar($n)'), 'Static access (Foo::...) is not available in the browser'],
            [self::markup('‸\Foo\BAR . $n'), "Namespaced name '\\Foo\\BAR' is not available in the browser"],
            [self::markup('‸__LINE__ . $n'), 'Magic constant __LINE__ is not available in the browser'],
            [self::markup('‸static . $n'), "'static' is not available in the browser"],
            [self::markup('$items->‸$n'), 'Dynamic property names are not supported in browser code'],
            [self::markup('"‸${n}" . $n'), 'The "${var}" interpolation syntax is not supported in browser code; use "{$var}"'],
            [self::markup('"$items[‸" . $n'), 'Unsupported array key in string interpolation'],
            [self::markup('"$items[-‸x]" . $n'), "Expected a number but found 'x'"],
            [self::markup('implode(\',\', array_map(\'f\', $items)) . $n', "function f() { ‸?>hi<?php return 1; }\n"), 'PHP open/close tags are not allowed here'],
            [self::markup('implode(\',\', array_map(\'f\', $items)) . $n', "function f() { return ‸<<<T\n    x\n    T; }\n"), 'Heredoc and nowdoc strings are not supported in browser code'],
            [self::handler('‸echo $n;'), "'echo' does not work in the browser; render values in markup or update state instead"],
            [self::handler('‸global $x;'), "'global' variables are not available in the browser"],
            [self::handler('‸static $x = 1;'), "'static' variables are not available in the browser"],
            [self::handler('‸function save() {}'), 'Named functions cannot be declared here'],
            [self::handler('‸class A {}'), 'Classes cannot be declared here'],
            [self::handler('‸const X = 1;'), "'const' is not supported in browser code"],
            [self::handler('$n++ ‸$n++'), "Expected ';' but found '\$n'"],
            [self::handler('if ($n)‸: $n++; endif;'), "The alternative syntax 'if (...):' is not supported in browser code; use braces"],
            [self::handler('while (true) { ‸break 2; }'), "'break 2' is not supported in browser code"],
            [self::handler('foreach ($items as ‸&$v) {}'), 'foreach by reference (&$value) is not supported in browser code'],
            [self::handler('foreach ($items as [$k] => ‸$v) {}'), 'A foreach key must be a $variable'],
            [self::handler('for ($i = 0 ‸$j; ;) {}'), "Expected ',' or ';' but found '\$j'"],
            [self::handler('switch ($n) { ‸$n++; }'), "Expected 'case' or 'default' but found '\$n'"],
            [self::handler('switch ($n) { case 1 ‸$n++; }'), "Expected ':' but found '\$n'"],
            [self::handler('try { $n++; } catch (\Exception $e) {} ‸catch (\Error $e) {}'), 'Only one catch block is supported in browser code'],
            [self::handler('try { $n++; } catch (‸1) {}'), 'Expected an exception class name'],
            [self::handler('try { $n++; } ‸$n++;'), "'try' needs a catch or finally block"],
            [self::handler('$a = ‸&$n;'), 'Assignment by reference (=&) is not supported in browser code'],
            [self::handler('[...‸$a] = [1, 2];'), 'Spread (...) is not allowed when destructuring'],
            [self::handler("[\$a, 'k' => ‸\$b] = [1, 2];"), 'Cannot mix keyed and unkeyed items when destructuring'],
            [self::handler('[$a, $b] ‸+= [1, 2];'), "Destructuring takes '=', not '+='"],
            [self::handler('[‸$a + 1] = [1];'), 'Only variables and array items can be assigned when destructuring'],
            [self::handler('$f = fn‸&($x) => $x;'), 'Returning by reference is not supported in browser code'],
            [self::handler('$f = function ‸&() { return 1; };'), 'Returning by reference is not supported in browser code'],
            [self::handler('$f = fn(‸&$x) => $x;'), 'By-reference parameters (&$x) are not supported in browser code'],
            [self::handler('$f = fn(‸1) => 1;'), "Expected a parameter name but found '1'"],
        ]);
    }

    /**
     * Code that ends too soon, which the parser meets only when given code directly (a file's functions and markup
     * always close their braces).
     */
    private function testTruncatedCode(): void
    {
        $cases = [
            'function () { $a = 1;' => "Missing '}'",
            'function () { $a = 1' => "Missing '}'",
            'function () { if ($a)' => "Missing '}'",
            'function () { switch ($a) {' => "Missing '}' after switch",
            'function () { switch ($a) { case 1: $a = 1;' => "Missing '}' after switch",
            'function () { try { $a = 1; }' => "'try' needs a catch or finally block",
        ];
        foreach ($cases as $code => $message) {
            try {
                (new Parser($code, static fn (int $pos): int => $pos))->parseExpressionOnly();
                Assert::true(false, "{$code}: expected a CompileError");
            } catch (CompileError $e) {
                Assert::same($message, $e->reason, $code);
                Assert::same(strlen($code), $e->offset, "{$code}: points at the end of the code");
            }
        }
    }

    private function testEmitterErrors(): void
    {
        $card = "function Card(string \$t): mixed { return <b>{\$t}</b>; }\n";
        $save = "function save(int \$id = 0, string \$name = ''): array { return []; }\n";
        $this->assertErrors([
            // Handlers
            ['<?php function C(): mixed { $n = state(0); return <button onClick={‸(a, b) => $n++}>x</button>; }', 'onClick handlers receive one argument (the event), but this one declares 2'],
            ['<?php function C(): mixed { $n = state(0); return <button onClick={(‸e = 1) => $n++}>x</button>; }', 'The event parameter cannot have a default value or be variadic'],
            [self::handler('$x = ‸<p>hi</p>;'), 'JSX cannot be used inside an event handler; render markup from state instead'],
            [self::handler('‸$items[][\'x\'] = 1;'), 'Cannot assign to an append ([]) target'],
            [self::handler('‸max(1, 2)[\'x\'] = 1;'), 'Cannot assign to this expression'],
            [self::handler('‸$_GET[\'x\'] = 1;'), '$_GET is not available in the browser'],
            [self::handler('‸$items[] .= \'x\';'), "'.=' cannot be used with [] (append)"],
            [self::handler('unset(‸$items[]);'), 'unset() needs a variable, array element or property'],
            [self::handler('‸foreach ($items as $n) {}'), 'foreach cannot use the state variable $n as its loop variable'],
            [self::handler('$el = document.body; $x = $el.‸style.color;'), 'In PHP, $el.style joins strings; to use a property or method of a browser value write $el->style'],
            [self::handler('navigate(...‸$items);'), 'navigate() takes a URL, then reload:, replace:, shallow: or title:'],
            [self::handler("navigate('/a', ‸'/b');"), 'navigate() takes one URL; name the options: navigate($url, reload: true)'],
            [self::handler('‸navigate(reload: true);'), 'navigate() needs the URL to go to'],
            [self::handler('alert(msg: ‸1);'), 'Named arguments are not supported for alert() in browser code'],
            [self::handler('‸state(1);'), 'state() can only be used as $name = state(...) at the top level of a component'],
            [self::handler("‸context('theme');"), 'context() can only be used as $name = context(...) at the top level of a component'],
            [self::handler("‸date('Y');"), "PHP's date() is not available in the browser. Event handlers can call functions declared in .lyn files"],
            [self::handler('save(id: 1, ‸2);', $save), 'Positional arguments cannot follow named arguments'],
            [self::handler("‸save(1, name: 'x');", $save), 'Mixing positional and named arguments is not supported when calling save() from the browser'],
            [self::handler('try { $n++; } catch (\Exception $e) { $x = ‸$e->getLine(); }'), 'Only getMessage() and getCode() can be called on a caught error in the browser'],
            [self::handler('$x = ‸async;'), "Unknown name 'async' (did you mean \$async?)"],
            [self::handler('‸await save(1);', "function save(int \$n): int { return \$n; }\n"), "'await' is not supported in Lyn"],
            [self::handler('$f = ‸async fn() => 1;'), "'async' is not supported in Lyn"],
            [self::handler('$f = ‸async (e) => 1;'), "'async' is not supported in Lyn"],
            [self::handler('$f = ‸async e => 1;'), "'async' is not supported in Lyn"],
            [self::handler('$f = ‸async function () { return 1; };'), "'async' is not supported in Lyn"],
            // Markup that re-renders
            [self::markup('‸await $n'), "'await' is not supported in Lyn"],
            [self::markup('$n . ‸/*__PE_JSX_99__*/'), 'Internal error: unknown JSX placeholder'],
            [self::markup('array_map(fn($x) => ‸/*__PE_JSX_99__*/, $items)'), 'Internal error: unknown JSX placeholder'],
            [self::markup('‸$this . $n'), '$this is not available in the browser'],
            [self::markup('‸$items[] . $n'), '[] can only be used to append, as in $items[] = $value'],
            [self::markup('‸$_GET[\'x\'] . $n'), '$_GET is not available in the browser; read it on the server and pass the value down'],
            [self::markup('‸$nope . $n'), 'Undefined variable $nope in <C>'],
            [self::markup('‸document.title . $n'), "'document' is a browser API and can only be used in event handlers"],
            [self::markup('‸FOO . $n'), 'Constant FOO is not available in the browser; assign it to a variable in the component and use the variable'],
            [self::markup('array_map(fn($r) => <li key={$r}>{‸$r = 1}</li>, $items)'), 'Assignments are not allowed in markup that updates in the browser'],
            [self::markup('‸$n = 1'), 'State $n can only change in event handlers, not in markup that updates in the browser'],
            [self::markup('(‸$x = 1) . $n'), 'Assignments are not allowed in markup that updates in the browser'],
            [self::markup('array_map(‸(x) => x, $items)'), 'Use fn($x) => ... for arrow functions here; (x) => ... is only allowed in event handlers'],
            [self::markup('‸Card($n)', $card), 'Card is a component; render it with <Card /> in markup instead of calling it'],
            [self::markup('‸alert($n)'), 'alert() is a browser API and can only be used in event handlers'],
            [self::markup('‸fromat($n)', "function format(\$x) { return \$x; }\n"), 'Function fromat() is not defined. Did you mean format()?'],
            [self::markup('‸nosuchfn($n)'), 'Function nosuchfn() is not defined. Markup that updates in the browser can call functions declared in .lyn files'],
            [self::markup('strlen(string: ‸$n)'), 'Named arguments are not supported for strlen() in browser code'],
            [self::markup('‸strlen($n, 1)'), 'strlen() takes 1 argument, 2 given'],
            [self::markup('‸str_pad($n)'), 'str_pad() takes 2 to 4 arguments, 1 given'],
            [self::markup('‸max() . $n'), 'max() takes at least 1 argument, 0 given'],
            [self::markup("array_map(‸'nope', \$items)"), "'nope' cannot be used as a callback in browser code; pass fn(\$x) => ... instead"],
            [self::markup('‸$items->count()'), 'Method calls on PHP values (->count()) are not available in the browser'],
            [self::markup('array_map(fn(x) => ‸x->focus(), $items)'), 'Method calls can only be used in event handlers'],
            // Derived values
            ["<?php function C(): mixed { \$n = state(0); \$a = ‸\$a + \$n; return <p>{\$a}</p>; }", '$a is defined in terms of itself'],
            ["<?php function C(): mixed { \$n = state(0); \$d = \$n * 2; return <button onClick={() => ‸\$d = 1}>{\$d}</button>; }", '$d is computed from state, so it can\'t be changed directly'],
        ]);
    }

    /** A file function compiled for markup reports its own mistakes, and names itself. */
    private function testHelperErrorsNameTheFunction(): void
    {
        $this->assertErrors([
            [self::markup('f() . $n', "function f() { return ‸\$y; }\n"), 'f() is called from markup that updates in the browser, so it is compiled to JavaScript, but: Undefined variable $y'],
        ]);
    }

    /**
     * @param list<array{0: string, 1: string}> $cases source with ‸ where the error points, and its message
     */
    private function assertErrors(array $cases): void
    {
        $failures = [];
        foreach ($cases as [$marked, $fragment]) {
            $at = strpos($marked, self::MARK);
            Assert::true($at !== false, "No ‸ in {$marked}");
            $source = str_replace(self::MARK, '', $marked);
            Assert::$assertions++;
            try {
                Lyn::compileSource($source);
                $failures[] = "No error, expected '{$fragment}', from:\n{$marked}";
                continue;
            } catch (CompileError $e) {
                $message = $e->getMessage();
            }
            [$line, $column] = CompileError::lineColumn($source, $at);
            if (!str_contains($message, $fragment) || !str_starts_with($message, "Line {$line}, column {$column}: ")) {
                $failures[] = "Expected 'Line {$line}, column {$column}: ...{$fragment}...'\n    got '{$message}'\n    from:\n{$marked}";
            }
        }
        if ($failures !== []) {
            throw new RuntimeException(count($failures) . " error(s) not reported as expected:\n  - " . implode("\n  - ", $failures));
        }
    }

    /** A function another file declares, gone from that file since the project's symbols were read. */
    private function testStaleSymbolTable(): void
    {
        $page = SourceUnit::parse("<?php\nfunction Page(): mixed {\n    \$n = state(1);\n    return <p>{fmt(\$n)}</p>;\n}\n", '/app/page.lyn');
        $before = SourceUnit::parse("<?php\nfunction fmt(\$x) { return \$x; }\n", '/app/fmt.lyn');
        $after = SourceUnit::parse("<?php\nfunction format(\$x) { return \$x; }\n", '/app/fmt.lyn');
        $session = new CompileSession(SymbolTable::of([...$page->symbols(), ...$before->symbols()]), static fn (string $path): SourceUnit => $after);
        try {
            (new FileCompiler())->compileUnit($page, $session);
            Assert::true(false, 'Expected a CompileError for a function that is gone');
        } catch (CompileError $e) {
            Assert::same('fmt() could not be found in /app/fmt.lyn', $e->reason);
            Assert::same(strpos($page->source, 'fmt('), $e->offset, 'points at the call');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // JavaScript that does what PHP does

    /** File functions compiled for markup, each run by PHP and, compiled, by Node. */
    private function testFunctionsBehaveLikePhp(): void
    {
        $bodies = [
            // Statements
            '{ $a = 1; } return $a;',
            '$r = []; foreach ([1, 2, 3, 4] as $i) { if ($i === 1) { $r[] = "one"; } elseif ($i === 2) { $r[] = "two"; } else if ($i === 3) $r[] = "three"; else { $r[] = "many"; } } return $r;',
            '$i = 0; do { $i++; } while ($i < 3); return $i;',
            '$r = []; for ($i = 0, $j = 10; $i < 3, $j > 8; $i++, $j--) { $r[] = $i . $j; } return $r;',
            '$i = 0; for (;;) { if (++$i > 3) { break; } } return $i;',
            '$i = 0; $r = []; while (true) { $i++; if ($i === 2) continue 1; if ($i > 4) break 1; $r[] = $i; } return $r;',
            '$r = ""; switch ("b") { default: $r .= "d"; case "a"; $r .= "a"; break; case "b": $r .= "b"; } return $r;',
            '$r = ""; switch ("z") { default: $r .= "d"; case "a": $r .= "a"; break; } return $r;',
            '$f = function () { return; }; return [$f()];',
            '$a = 1; unset($a); return isset($a);',
            '$m = ["a" => 1, "b" => 2, "c" => 3]; unset($m["a"], $m["c"]); return $m;',
            // Exceptions
            '$log = []; try { try { throw new \RuntimeException("inner", 7); } finally { $log[] = "finally"; } } catch (\Exception $e) { $log[] = $e->getMessage() . $e->getCode(); } return $log;',
            'try { throw new \LogicException(); } catch (\LogicException) { return "caught without a variable"; }',
            'try { try { throw new \Exception("x"); } catch (\Exception $e) { throw $e; } } catch (\Exception $e2) { return "outer " . $e2->getMessage(); }',
            '$v = null; try { $x = $v ?? throw new \InvalidArgumentException(code: 3, message: "none"); } catch (\Exception $e) { return [$e->getMessage(), $e->getCode()]; }',
            'try { throw new \Exception("m", 0, null); } catch (\Exception $e) { $e = "replaced"; return $e; }',
            '$e = new \RuntimeException("made", 2); try { throw $e; } catch (\Exception $c) { return [$c->getMessage(), $c->getCode()]; }',
            // Arrays
            'return [2, "5" => "five", "six", 7 => "seven", "eight", "x" => 1];',
            '$k = "dyn"; return [$k => 1, "n" => 2];',
            'return array(1, "a" => array(2));',
            '$a = 1; $b = null; return [isset($a, $b), isset($a)];',
            '$xs = [3, 9, 4]; return max(...$xs);',
            '$a = ["x" => [1, 2]]; foreach ($a["x"] as $v) { $a["x"][] = $v * 10; } return $a;',
            '$f = function ($xs) { $xs[] = 2; return $xs; }; $a = [1]; $b = $f($a); return [$a, $b];',
            '$rows = [[1], [2]]; foreach ($rows as $r) { $r[] = 0; } return $rows;',
            // Operators
            '$x = null; $x ??= 5; $y = 10; $y -= 3; $y *= 2; $y /= 4; $z = 7; $z %= 4; $p = 2; $p **= 3; $b = 6; $b &= 3; $b |= 8; $b ^= 1; $b <<= 2; $b >>= 1; return [$x, $y, $z, $p, $b];',
            'return [1 != 2, "a" <> "a", 1 != "1"];',
            'return [true and false, false or true, true xor false];',
            'return @strlen("abc");',
            'return [0x1F, 0b101, 0o17, 0755, 1_000, .5];',
            'return [(integer) "7", (double) "1.5", (boolean) 1, (binary) 5];',
            'return match(2) { 1, 2, => "low", default => "high", };',
            // Strings
            '$a = ["01" => "s", 1 => "i", "k" => "v", -1 => "neg", "-0" => "negzero"]; $k = "k"; return "$a[01] $a[1] $a[k] $a[$k] $a[-1] $a[-0] {$a["k"]}";',
            // Closures
            '$f = static fn($x) => $x * 2; $g = static function ($x) { return $x + 1; }; return [$f(2), $g(2)];',
            '$a = 1; $b = 2; $f = function () use ($a, $b) { return $a + $b; }; return $f();',
            '$c = 0; $inc = function () use (&$c) { $c++; }; $inc(); $inc(); return $c;',
            // What a closure does to the variables it sees stays inside it, and it sees them as they were when made
            '$a = 1; $f = function () use ($a) { $a++; return $a; }; $r = $f(); return [$r, $a, $f()];',
            '$a = 1; $f = fn() => ++$a; return [$f(), $f(), $a];',
            '$a = 1; $f = function () { $a = 5; return $a; }; return [$f(), $a];',
            '$a = 1; $f = fn() => $a; $a = 2; return $f();',
            '$x = 1; $f = fn($x) => $x * 2; return [$f(5), $x];',
            '$a = 1; $f = function () use ($a) { unset($a); return isset($a); }; return [$f(), $a];',
            '$xs = [1]; $f = fn() => count($xs); $xs[] = 2; return $f();',
            '$xs = [1]; $f = function () use ($xs) { $xs[] = 2; return $xs; }; return [$f(), $f(), $xs];',
            '$f = fn($x) => $y = $x * 2; return $f(3);',
            '$f = fn($xs) => [sort($xs), $xs][1]; $a = [3, 1]; return [$f($a), $a];',
            '$f = fn(int ...$xs): int => array_sum($xs); return $f(1, 2, 3);',
        ];
        $this->assertFunctionsMatchPhp($bodies);
    }

    /** @param list<string> $bodies */
    private function assertFunctionsMatchPhp(array $bodies): void
    {
        $expected = [];
        $level = error_reporting(E_ALL & ~E_DEPRECATED); // (integer) and the like are deprecated, not gone
        try {
            foreach ($bodies as $i => $body) {
                $expected[$i] = self::normalize((eval("return function () { {$body} };"))());
            }
        } finally {
            error_reporting($level);
        }

        $src = "<?php\n";
        foreach ($bodies as $i => $body) {
            $src .= "function cc{$i}() { {$body} }\n";
        }
        $src .= "function Fns(): mixed {\n    \$tick = state(0);\n    return <div>"
            . implode('', array_map(static fn (int $i): string => "<p>{\$tick . json_encode(cc{$i}())}</p>", array_keys($bodies)))
            . "</div>;\n}\n";
        $js = BrowserRuntime::withComponents(JsMinifier::minify(Lyn::compileSource($src)->jsCode));
        $out = $this->runNode(
            'global.window = global; global.document = { readyState: "complete", querySelectorAll: () => [] };'
            . 'require(' . json_encode(BrowserRuntime::path()) . ");\n{$js}\n"
            . 'const out = []; for (let i = 0; i < ' . count($bodies) . '; i++) { try { out.push({ ok: true, v: JSON.stringify(__pe.fn["cc" + i]()) ?? "null" }); } catch (e) { out.push({ ok: false, v: String(e && e.message) }); } }'
            . 'console.log(JSON.stringify(out));',
        );
        $this->compareWithPhp($bodies, $expected, $out);
    }

    /**
     * Click handlers, each run in Node on a state of its own, and the same code run by PHP: $out is the result.
     */
    private function testHandlersBehaveLikePhp(): void
    {
        $bodies = [
            '$out = []; foreach (["a" => 1, "b" => 2] as $k => $v) { $out[] = $k . $v; }',
            'try { throw new \DomainException("d", 4); } catch (\Exception $e) { $e = "replaced"; $out = $e; }',
            '$s = "x"; $s .= 1; $m = []; $m["k"] = "v"; unset($m["k"]); $out = [$s, $m, 7 <=> 3];',
            '$t = 0; $i = 0; do { $t += $i; } while (++$i < 4); $out = $t;',
        ];
        $expected = [];
        foreach ($bodies as $i => $body) {
            $expected[$i] = self::normalize((eval("return function () { \$out = null; {$body} return \$out; };"))());
        }
        $out = $this->runHandlers(array_map(static fn (string $b): string => "() => { {$b} }", $bodies));
        $this->compareWithPhp($bodies, $expected, $out);
    }

    /** What only the browser has: its APIs, await, server functions and navigation. */
    private function testBrowserApisInHandlers(): void
    {
        $save = "function save(int \$id = 0, string \$name = ''): array { return []; }\n";
        $cases = [
            ['() => $out = Math.max(1, 2) . "-" . parseInt("42px") . JSON.stringify([1])', '"2-42[1]"'],
            ['() => { $f = fn() => 1; $g = (e) => 2; $h = e => 3; $k = function () { return 4; }; $out = [$f(), $g(1), $h(1), $k()]; $out = count($out); }', '4'],
            ['e => $out = e.type', '"click"'],
            ['(e): void => $out = e.target.value', '"typed"'],
            ['($ev) => { $ev = "mine"; $out = $ev; }', '"mine"'],
            ['() => { ;; static fn() => 1; function () {}; $out = "statements that do nothing"; }', '"statements that do nothing"'],
            ['(e) => { $el = e.target; $out = "$el->value/$el?->value/{$el->value}"; }', '"typed/typed/typed"'],
            ['() => { $el = document.body; $el->foo = 1; unset($el->foo); $out = $el->foo ?? "gone"; }', '"gone"'],
            ['() => $out = save(id: 1, name: "x")', '{"name":"save","args":{"id":1,"name":"x"}}'],
            ['() => { $run = () => save(2); $out = $run(); }', '{"name":"save","args":[2]}'],
            ['() => { try { save(404); } catch (\Exception $e) { $out = [$e->getMessage(), $e->getCode()]; } }', '["not found",404]'],
            ['() => { navigate("/next", replace: true); $out = $navigated; }', '[["/next",{"replace":true}]]'],
            ['() => { navigate("?tab=2", shallow: true, replace: true, title: "Tab 2"); $out = $navigated[$navigated ? count($navigated) - 1 : 0]; }', '["?tab=2",{"shallow":true,"replace":true,"title":"Tab 2"}]'],
        ];
        $out = $this->runHandlers(array_column($cases, 0), $save, <<<'JS'
            window.__lyn.callServer = async (name, args) => {
              if (args[0] === 404) { const e = new Error('not found'); e.status = 404; throw e; }
              return { name, args };
            };
            window.__lyn.navigate = (url, options) => navigated.push([url, options]);
            JS);
        foreach ($cases as $i => [$handler, $json]) {
            Assert::true($out[$i]['ok'], "{$handler} threw: {$out[$i]['v']}");
            Assert::same($json, $out[$i]['v'], $handler);
        }
    }

    /**
     * Runs click handlers on a component with state $out (and $n), each on a fresh state, and returns what $out ends
     * up holding, as JSON.
     *
     * @param list<string> $handlers
     * @return list<array{ok: bool, v: string}>
     */
    private function runHandlers(array $handlers, string $before = '', string $setup = ''): array
    {
        $buttons = implode("\n        ", array_map(static fn (string $h): string => "<button onClick={{$h}}>x</button>", $handlers));
        $src = "<?php\n{$before}function Handlers(): mixed {\n    \$out = state(null);\n    \$n = state(0);\n    \$navigated = state([]);\n    return <div>\n        {$buttons}\n        <p>{\$n}</p>\n    </div>;\n}\n";
        $js = BrowserRuntime::withComponents(JsMinifier::minify(Lyn::compileSource($src)->jsCode));
        $out = $this->runNode(
            'global.window = global; global.document = { readyState: "complete", querySelectorAll: () => [], body: {} };'
            . 'require(' . json_encode(BrowserRuntime::path()) . ");\n"
            . 'const defs = {}; window.__lyn.register = (name, def) => { defs[name] = def; };' . "\n{$js}\n{$setup}\n"
            . '(async () => { const out = [];'
            . ' for (const ev of defs.Handlers.events) {'
            . '   const navigated = []; window.navigated = navigated;'
            . '   const s = { out: null, n: 0, navigated };'
            . '   try { await ev.fn(s, {}, { type: "click", target: { value: "typed" }, preventDefault() {} }); out.push({ ok: true, v: JSON.stringify(s.out) ?? "null" }); }'
            . '   catch (e) { out.push({ ok: false, v: String(e && e.stack) }); }'
            . ' }'
            . ' console.log(JSON.stringify(out)); })();',
        );
        Assert::same(count($handlers), count($out), 'one result per handler');
        return $out;
    }

    // ---------------------------------------------------------------------------------------------
    // Markup that re-renders in the browser

    /**
     * Each component renders once on the server; Node hydrates it and clicks its button, which changes $v; what the
     * browser then shows must be what the server renders for the new $v.
     */
    private function testMarkupRendersLikePhp(): void
    {
        $cases = [
            // name => [markup, value before, value after]
            'Frag' => ['<div class="out">{$v ? <>a<b>b</b></> : null}</div>', 0, 1],
            'BoolAttr' => ['<div class="out">{$v ? <input disabled /> : <span>none</span>}</div>', 1, 0],
            'KeyedTemplate' => ['<div class="out">{$v ? <div key="k" hidden><p>{$v}</p><i>i</i></div> : null}</div>', 0, 2],
            'ExprKeyTemplate' => ['<div class="out">{$v ? <div key={$v}><p>{$v}</p><i>i</i></div> : null}</div>', 1, 2],
            'Eol' => ['<p class="out">{$v ? ($v) : PHP_EOL}</p>', 0, 3],
            'Paren' => ['<p class="out">{1 + ($v)}</p>', 0, 3],
            // array_map that can't become a keyed row template renders all the same
            'ThreeArgs' => ['<ul class="out">{array_map(fn($x, $y) => <li key={$x}>{$x}{$y}</li>, range(1, $v), range(1, $v))}</ul>', 1, 3],
            'DefaultParam' => ['<ul class="out">{array_map(fn($x = 0) => <li key={$x}>{$x}</li>, range(1, $v))}</ul>', 1, 3],
            'Closure' => ['<ul class="out">{array_map(function ($x) { return <li key={$x}><b>{$x}</b></li>; }, range(1, $v))}</ul>', 1, 3],
            'ClosureUse' => ['<ul class="out">{array_map(function ($x) use ($label) { return <li key={$x}>{$label}{$x}</li>; }, range(1, $v))}</ul>', 1, 3],
            'NotJsx' => ['<p class="out">{implode(",", array_map(fn($x) => $x * 2, range(1, $v)))}</p>', 1, 3],
            'NoKey' => ['<ul class="out">{array_map(fn($x) => <li>{$x}</li>, range(1, $v))}</ul>', 1, 3],
            'StaticRow' => ['<ul class="out">{array_map(fn($x) => <li key={$x}>row</li>, range(1, $v))}</ul>', 1, 3],
            'StringCallback' => ['<p class="out">{implode(",", array_map(\'ClientCompilerRender\\twice\', range(1, $v)))}</p>', 1, 3],
            'Recursive' => ['<p class="out">{fact($v)}</p>', 1, 5],
            'SharedHelpers' => ['<p class="out">{wrap($v) . wrapTwice($v)}</p>', 1, 2],
        ];
        $functions = <<<'PHP'
            function twice($x) { return $x * 2; }
            function fact($n) { return $n <= 1 ? 1 : $n * fact($n - 1); }
            function brackets($s) { return "[" . $s . "]"; }
            function wrap($s) { return brackets($s); }
            function wrapTwice($s) { return brackets(brackets($s)); }
            PHP;
        $src = "<?php\nnamespace ClientCompilerRender;\n{$functions}\n";
        foreach ($cases as $name => [$markup]) {
            // The button sets $v to the value after, a prop
            $src .= "function {$name}(int \$init = 0, int \$next = 0): mixed {\n    \$v = state(\$init);\n    \$label = 'L';\n"
                . "    return <div>\n        <button class=\"go\" onClick={() => \$v = \$next}>go</button>\n        {$markup}\n    </div>;\n}\n";
        }
        // A row's handler changes its row: a copy, as PHP's closures get, so the state stays as it was
        $src .= <<<'PHP'
            function RowCopy(): mixed {
                $rows = state([['id' => 1, 'n' => 1]]);
                $picked = state('');
                return <div>
                    <ul>{array_map(fn($r) => <li key={$r['id']}><button onClick={() => { $r['n'] = 9; $picked = $r['n'] . '/' . $rows[0]['n']; }}>{$r['n']}</button></li>, $rows)}</ul>
                    <p class="picked">{$picked}</p>
                </div>;
            }
            PHP;

        ComponentRegistry::reset();
        $compiled = Lyn::compileSource($src);
        $dir = sys_get_temp_dir() . '/lyn_client_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents("{$dir}/components.php", $compiled->phpCode);
            file_put_contents("{$dir}/components.js", BrowserRuntime::withComponents(JsMinifier::minify($compiled->jsCode)));
            require "{$dir}/components.php";
            foreach ($cases as $name => [, $before, $after]) {
                $component = "ClientCompilerRender\\{$name}";
                $html = (string) ComponentRegistry::render($component, ['init' => $before, 'next' => $after]);
                $expected = json_encode((string) ComponentRegistry::render($component, ['init' => $after, 'next' => $after]));
                // Elements and text only: the markers hydration uses differ between the server's HTML and the DOM
                $this->runScenario($dir, $name, $html, <<<JS
                    const shape = (node) => {
                      if (node.nodeType === 3) return node.nodeValue;
                      if (node.nodeType !== 1) return '';
                      const attrs = node.attributes.filter((a) => !a.name.startsWith('data-pe')).map((a) => a.name + '=' + a.value).sort();
                      return '<' + node.tagName.toLowerCase() + (attrs.length ? ' ' + attrs.join(' ') : '') + '>' + node.childNodes.map(shape).join('') + '</>';
                    };
                    const out = (root) => shape(root.querySelector('[class="out"]'));
                    const want = out(parseHtml({$expected}, new FakeElement('body')));
                    \$('button[class="go"]').click();
                    await settle();
                    const got = out(document.body);
                    if (got !== want) throw new Error('browser: ' + got + '\\nserver:  ' + want);
                    JS);
            }
            $this->runScenario($dir, 'RowCopy', (string) ComponentRegistry::render('ClientCompilerRender\\RowCopy', []), <<<'JS'
                $('li').querySelectorAll('button')[0].click();
                await settle();
                if ($('p[class="picked"]').textContent !== '9/1') throw new Error('picked: ' + $('p[class="picked"]').textContent);
                if ($('li').textContent !== '1') throw new Error('the row in state changed: ' + $('li').textContent);
                JS);
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    /** Runs $body (async; has $, settle, parseHtml, FakeElement) on the page $html, hydrated in Node. */
    private function runScenario(string $dir, string $name, string $html, string $body): void
    {
        $fakeDom = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js');
        $runtime = json_encode(BrowserRuntime::path());
        $componentsJs = json_encode("{$dir}/components.js");
        $htmlJson = json_encode($html);
        $script = <<<JS
            const { install, parseHtml, settle, FakeElement } = require({$fakeDom});
            const { \$, errors } = install({$htmlJson});
            console.error = () => {};
            require({$runtime});
            require({$componentsJs});
            (async () => {
            {$body}
              if (errors.length) throw new Error('lyn:error ' + JSON.stringify(errors));
              console.log('ok');
            })().catch((e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
        $file = "{$dir}/scenario_{$name}.js";
        file_put_contents($file, $script);
        exec(escapeshellarg($this->node) . ' ' . escapeshellarg($file) . ' 2>&1', $lines, $rc);
        Assert::same(0, $rc, "<{$name}> in the browser:\n" . implode("\n", $lines) . "\n\nServer HTML:\n{$html}");
    }

    // ---------------------------------------------------------------------------------------------
    // Node

    /** @return list<array{ok: bool, v: string}> what the script prints, as JSON */
    private function runNode(string $script): array
    {
        $file = tempnam(sys_get_temp_dir(), 'lyn_client_') . '.js';
        file_put_contents($file, $script);
        try {
            exec(escapeshellarg($this->node) . ' ' . escapeshellarg($file) . ' 2>&1', $lines, $rc);
        } finally {
            @unlink($file);
        }
        Assert::same(0, $rc, "Node failed:\n" . implode("\n", $lines));
        $out = json_decode(implode("\n", $lines), true);
        Assert::true(is_array($out), 'Node printed no JSON: ' . implode("\n", $lines));
        return $out;
    }

    /**
     * @param list<string> $labels
     * @param array<int, mixed> $expected PHP's results
     * @param list<array{ok: bool, v: string}> $out Node's
     */
    private function compareWithPhp(array $labels, array $expected, array $out): void
    {
        $failures = [];
        foreach ($labels as $i => $label) {
            if (!$out[$i]['ok']) {
                $failures[] = "{$label}\n      PHP: " . json_encode($expected[$i]) . "\n      JS threw: {$out[$i]['v']}";
                continue;
            }
            $js = self::normalize(json_decode($out[$i]['v'], true));
            Assert::$assertions++;
            if ($js !== $expected[$i]) {
                $failures[] = "{$label}\n      PHP: " . json_encode($expected[$i], JSON_UNESCAPED_UNICODE) . "\n      JS:  " . json_encode($js, JSON_UNESCAPED_UNICODE);
            }
        }
        if ($failures !== []) {
            throw new RuntimeException(count($failures) . " mismatch(es) between PHP and the browser:\n  - " . implode("\n  - ", $failures));
        }
    }

    /** Integral floats as ints, as JSON from Node gives them. */
    private static function normalize(mixed $v): mixed
    {
        if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) < 1e15) {
            return (int) $v;
        }
        if (is_array($v)) {
            return array_map(self::normalize(...), $v);
        }
        return $v;
    }
}

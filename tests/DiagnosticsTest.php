<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\CompileError;
use Lyn\Lyn;

/**
 * Mistakes in .lyn files are reported as CompileError with the line and column of the culprit and a fix.
 */
final class DiagnosticsTest
{
    /** name => [source, line, column, fragment of the message] */
    private const CASES = [
        'PHP function the browser lacks, in reactive markup' => [
            "<?php\nfunction C(): mixed {\n    \$n = state(1);\n    return <p>{date(\"Y\", \$n)}</p>;\n}",
            4, 16, "PHP's date() is not available in the browser",
        ],
        'file function given as a callback that cannot be compiled to JS' => [
            "<?php\nfunction fmt(\$n) { return date(\"Y\") . \$n; }\nfunction C(): mixed {\n    \$n = state([1]);\n    return <p>{implode(',', array_map('fmt', \$n))}</p>;\n}",
            2, 27, 'fmt() is called from markup that updates in the browser',
        ],
        'assigning a server-rendered value in a handler' => [
            "<?php\nfunction C(): mixed {\n    \$n = state(1);\n    \$year = 5;\n    return <button onClick={() => \$year = 3}>{\$n}</button>;\n}",
            5, 35, "\$year was computed on the server",
        ],
        'state-dependent value appended to in an if' => [
            "<?php\nfunction C(): mixed {\n    \$n = state(1);\n    \$cls = \"a\";\n    if (\$n > 0) { \$cls .= \"b\"; }\n    return <p class={\$cls}>{\$n}</p>;\n}",
            6, 22, "\$cls depends on state",
        ],
        'shared state changed in the component body' => [
            "<?php\nfunction C(): mixed {\n    \$n = context('n', 1);\n    \$n++;\n    return <p>{\$n}</p>;\n}",
            4, 5, 'can only be changed in event handlers',
        ],
        'state() inside an if' => [
            "<?php\nfunction C(bool \$x): mixed {\n    if (\$x) { \$n = state(1); }\n    return <p>hi</p>;\n}",
            3, 20, 'state() can only be used at the top level',
        ],
        'handler that is not a function' => [
            "<?php\nfunction C(): mixed {\n    \$n = state(1);\n    return <button onClick={\$n++}>{\$n}</button>;\n}",
            4, 29, 'onClick must be an arrow function',
        ],
        'handler outside a component' => [
            "<?php\nfunction row() { return <button onClick={() => alert(1)}>x</button>; }",
            2, 33, 'Event handlers only work inside components',
        ],
        'component inside a reactive list that the browser cannot render' => [
            "<?php\nfunction Item(string \$t): mixed { \$u = \$_SERVER['X'] ?? ''; return <li>{\$t}{\$u}</li>; }\nfunction C(): mixed {\n    \$items = state([\"a\"]);\n    return <ul>{array_map(fn(\$t) => <Item t={\$t} />, \$items)}</ul>;\n}",
            2, 40, '<Item> is inside markup that re-renders in the browser, so the browser renders it, but: $_SERVER is not available in the browser',
        ],
        'server call inside a function given to array_map() in a handler' => [
            "<?php\nfunction bump(int \$x): int { return \$x + 1; }\nfunction C(): mixed {\n    \$xs = state([1]);\n    return <button onClick={() => \$xs = array_map(fn(\$x) => bump(\$x), \$xs)}>+</button>;\n}",
            5, 61, 'bump() runs on the server, and a handler waits for it, but a function given to a PHP function (array_map(), usort()...) is called at once and can\'t wait',
        ],
        'old server keyword' => [
            "<?php\nserver function save() {}",
            2, 1, "The 'server' keyword is no longer needed",
        ],
        'mismatched closing tag' => [
            "<?php\nfunction C(): mixed {\n    return <div><p>hi</div>;\n}",
            3, null, '</div>',
        ],
        'duplicate attribute' => [
            "<?php\nfunction C(): mixed {\n    return <p class=\"a\" class=\"b\">hi</p>;\n}",
            3, null, 'class',
        ],
        'unknown prop, with a suggestion' => [
            "<?php\nfunction Card(string \$title): mixed { return <h2>{\$title}</h2>; }\nfunction P(): mixed {\n    return <Card titel=\"x\" />;\n}",
            4, null, "<Card> has no prop 'titel'. Did you mean 'title'?",
        ],
        'missing required prop' => [
            "<?php\nfunction Card(string \$title, string \$tone = 'a'): mixed { return <h2>{\$title}</h2>; }\nfunction P(): mixed {\n    return <Card tone=\"b\" />;\n}",
            4, 12, "<Card> is missing the required prop 'title'",
        ],
        'unknown component' => [
            "<?php\nfunction Card(string \$title): mixed { return <h2>{\$title}</h2>; }\nfunction P(): mixed {\n    return <Crad title=\"x\" />;\n}",
            4, 12, 'Did you mean <Card>',
        ],
        'handler prop forwarded inside reactive markup' => [
            "<?php\nfunction B(?\\Lyn\\Runtime\\Handler \$onClick = null): mixed {\n    \$on = state(false);\n    return <div>{\$on ? <i onClick={\$onClick}>x</i> : ''}</div>;\n}",
            4, 36, 'onClick={$onClick} passes on a handler received as a prop',
        ],
        'handler prop called from the child\'s own handler' => [
            "<?php\nfunction T(?\\Lyn\\Runtime\\Handler \$onChange = null): mixed {\n    \$on = state(false);\n    return <button onClick={() => { \$on = !\$on; \$onChange(); }}>x</button>;\n}",
            4, 49, '$onChange is an event handler passed in as a prop',
        ],
        'spread attributes' => [
            "<?php\nfunction C(array \$a): mixed {\n    return <p {...\$a}>hi</p>;\n}",
            3, null, 'pread',
        ],
    ];

    public function run(): void
    {
        foreach (self::CASES as $name => [$src, $line, $column, $fragment]) {
            try {
                Lyn::compileSource($src);
                Assert::true(false, "{$name}: expected a CompileError");
            } catch (CompileError $e) {
                Assert::contains($fragment, $e->getMessage(), $name);
                Assert::same($line, $e->sourceLine, "{$name}: line (message: {$e->getMessage()})");
                if ($column !== null) {
                    Assert::same($column, $e->sourceColumn, "{$name}: column (message: {$e->getMessage()})");
                }
                Assert::true(str_starts_with($e->getMessage(), "Line {$line}, column "), "{$name}: message starts with the location");
            }
        }

        $this->testFileCompilePutsPathInMessage();
        $this->testValidCodeStillCompiles();
    }

    private function testFileCompilePutsPathInMessage(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_diag_' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = "{$dir}/broken.lyn";
        file_put_contents($file, "<?php\nfunction C(): mixed {\n    \$n = context('n', 1);\n    \$n++;\n    return <p>{\$n}</p>;\n}\n");
        try {
            Lyn::compileFile($file, "{$dir}/cache");
            Assert::true(false, 'expected a CompileError');
        } catch (CompileError $e) {
            Assert::same($file, $e->sourcePath);
            Assert::true(str_starts_with($e->getMessage(), "{$file}:4:5: "), 'message is path:line:col: ' . $e->getMessage());
            Assert::true($e->offset !== null, 'the byte offset is kept for editors');
        } finally {
            @unlink($file);
            array_map('unlink', glob("{$dir}/cache/*") ?: []);
            @rmdir("{$dir}/cache");
            @rmdir($dir);
        }
    }

    private function testValidCodeStillCompiles(): void
    {
        // Comparisons, heredocs and generics-looking code next to JSX must not be mistaken for tags.
        $src = <<<'PHP'
<?php
function cmp(int $a, int $b): bool { return $a < $b && $b > 0; }
function text(): string {
    return <<<TXT
    <not-jsx> {$a}
    TXT;
}
function C(): mixed {
    $n = state(0);
    $big = $n > 3;
    return <div>
        {/* a comment */}
        <p class={$big ? 'big' : 'small'}>{$n < 10 ? 'single' : 'double'} digits</p>
        <button onClick={() => $n++}>+</button>
    </div>;
}
PHP;
        $compiled = Lyn::compileSource($src);
        Assert::same(['C'], $compiled->componentNames);
        Assert::contains('function cmp(int $a, int $b): bool { return $a < $b && $b > 0; }', $compiled->phpCode);
        Assert::contains('<not-jsx> {$a}', $compiled->phpCode);
    }
}

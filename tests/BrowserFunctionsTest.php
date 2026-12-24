<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\Client\Builtins;
use Lyn\Lyn;
use Lyn\Runtime\BrowserFunctions;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Runtime\ComponentRegistry;

/**
 * A page gets only the PHP functions its browser code calls, and the ones those call; lyn.js has none. The same
 * for the runtime's modules (blocks, context, server calls) and parts (navigation, hot reloading).
 */
final class BrowserFunctionsTest
{
    public function run(): void
    {
        $this->everyFunctionHasOneImplementation();
        $this->pagesGetWhatTheyCall();
        $this->theCodeRuns();
        $this->modulesComeWithTheComponentsThatUseThem();
        $this->theBuildIsCurrent();
        $this->componentCodeIsMinified();
    }

    private function componentCodeIsMinified(): void
    {
        $min = \Lyn\Compiler\JsMinifier::minify(...);
        Assert::same('let x=a- -b;s.n=c+ ++d;', $min("let x = a - -b;\n  s.n = c + ++d;"), 'signs that would merge keep a space');
        Assert::same('return s.a in p;', $min("return s.a  in  p;"), 'and words');
        Assert::same('f("a  b\\"  c",\'x  y\');', $min('f("a  b\\"  c", \'x  y\');'), 'strings are kept as they are');
        Assert::same('x=1 .toString();', $min('x = 1 .toString();'));

        $js = Lyn::compileSource('<?php function M(): mixed { $n = state(0); return <button onClick={() => $n++}>{$n}</button>; }')->jsCode;
        Assert::true(!str_contains($js, 'attrs:') && !str_contains($js, 'blocks:'), 'empty register() entries are left out');
        ComponentRegistry::resetRenderSession();
        $file = sys_get_temp_dir() . '/lyn_min_' . bin2hex(random_bytes(4)) . '.lyn';
        file_put_contents($file, "<?php\nfunction BfMin(): mixed { \$n = state(0); return <button onClick={() => \$n++}>Clicked {\$n} times</button>; }\n");
        try {
            Lyn::loadFile($file);
        } finally {
            @unlink($file);
        }
        ComponentRegistry::render('BfMin');
        $scripts = ComponentRegistry::collectScripts();
        Assert::true(!str_contains($scripts, "\n") && !str_contains($scripts, '  '), 'pages get it minified: ' . $scripts);
        ComponentRegistry::resetRenderSession();
    }

    /** Whether minified code defines the PHP function $name (as a method, or name:(...)=>, in the object returned). */
    private static function defines(string $code, string $name): bool
    {
        return preg_match('/[{,]\s*' . $name . '(?:\\(|:)/', $code) === 1;
    }

    /** runtime/dist is what pages get: built from the sources, and as new as them. */
    private function theBuildIsCurrent(): void
    {
        $sources = dirname(__DIR__) . '/runtime';
        $manifest = json_decode((string) file_get_contents($sources . '/dist/manifest.json'), true);
        foreach (['lyn', 'nav', 'hmr', 'blocks', 'components', 'context', 'server', 'php'] as $name) {
            Assert::same(
                $manifest['sources'][$name . '.js'] ?? null,
                hash_file('sha256', "{$sources}/{$name}.js"),
                "runtime/dist is older than runtime/{$name}.js: run `npm run build`",
            );
        }
        Assert::true(str_starts_with((string) file_get_contents($sources . '/dist/lyn.js'), '/*! Lyn runtime |'), 'minified, with its license line');
        Assert::same(BrowserFunctions::names(), array_keys(json_decode((string) file_get_contents(BrowserFunctions::path()), true)['functions']));
    }

    private function modulesComeWithTheComponentsThatUseThem(): void
    {
        $core = (string) file_get_contents(dirname(__DIR__) . '/runtime/lyn.js'); // the source: names are kept
        foreach (['function toNodes(', 'function bindContexts(', 'callServer', 'function startNavigation(', 'function hotSwap('] as $code) {
            Assert::true(!str_contains($core, $code), "the core runtime doesn't carry {$code}");
        }

        $compile = static function (string $body): string {
            return Lyn::compileSource("<?php\nfunction save(int \$n): int { return \$n; }\n" . $body)->jsCode;
        };
        $counter = $compile('function C(): mixed { $n = state(0); return <button onClick={() => $n++}>{$n}</button>; }');
        Assert::same([], BrowserRuntime::modulesFor($counter), 'a counter needs only the core');
        Assert::same($counter, BrowserRuntime::withComponents($counter));

        $list = $compile('function L(): mixed { $xs = state([1, 2]); return <ul>{array_map(fn($x) => <li>{$x}</li>, $xs)}</ul>; }');
        Assert::same(['blocks'], BrowserRuntime::modulesFor($list), 'a list brings blocks');
        Assert::true(str_starts_with(BrowserRuntime::withComponents($list), rtrim((string) file_get_contents(BrowserRuntime::path('blocks')))), 'before the components');
        Assert::true(!str_starts_with((string) file_get_contents(dirname(__DIR__) . '/runtime/dist/blocks.js'), '/*!'), 'without a license line');

        $nested = $compile('function Row(int $x): mixed { $on = state(false); return <li onClick={() => $on = !$on}>{$x}</li>; } function N(): mixed { $xs = state([1]); return <ul>{array_map(fn($x) => <Row x={$x} />, $xs)}</ul>; }');
        Assert::same(['blocks', 'components'], BrowserRuntime::modulesFor($nested), 'components in such markup bring their module, after blocks');

        $shared = $compile('function S(): mixed { $c = context(\'cart\', []); return <p>{count($c)}</p>; }');
        Assert::same(['context'], BrowserRuntime::modulesFor($shared));
        $calls = $compile('function V(): mixed { $n = state(0); return <button onClick={() => $n = save($n)}>{$n}</button>; }');
        Assert::same(['server'], BrowserRuntime::modulesFor($calls));

        Assert::same([], BrowserRuntime::parts(false, false));
        Assert::same(['nav'], BrowserRuntime::parts(true, false));
        Assert::same(['nav', 'hmr'], BrowserRuntime::parts(false, true), 'hot reloading swaps pages with nav');
        Assert::true(BrowserRuntime::isPart(null) && BrowserRuntime::isPart('nav') && !BrowserRuntime::isPart('blocks'), 'modules are not served as files');
    }

    private function everyFunctionHasOneImplementation(): void
    {
        $core = ['strval', 'intval', 'floatval', 'boolval']; // in lyn.js: compiled operators use them
        $allowed = array_values(array_unique(array_map(Builtins::jsName(...), Builtins::names())));
        $implemented = BrowserFunctions::names();
        Assert::same([], array_values(array_diff($allowed, $implemented, $core)), 'every function browser code may call is in runtime/php.js');
        Assert::same([], array_values(array_diff($implemented, $allowed)), 'and runtime/php.js has nothing the compiler would refuse');

        $runtime = (string) file_get_contents(dirname(__DIR__) . '/runtime/lyn.js');
        foreach (['array_chunk(', 'number_format(', 'str_pad(', 'function sprintf('] as $code) {
            Assert::true(!str_contains($runtime, $code), "lyn.js doesn't carry {$code}");
        }
    }

    private function pagesGetWhatTheyCall(): void
    {
        Assert::same('', BrowserFunctions::for('__pe.php.strval(x) + __pe.php.cmp(a, b)'), 'core functions need nothing');

        $one = BrowserFunctions::for('h("p", null, __pe.php.strlen(s.name))');
        Assert::true(self::defines($one, 'strlen'), 'what it calls');
        Assert::true(!self::defines($one, 'array_chunk'), 'nothing it does not call');

        $format = BrowserFunctions::for('__pe.php.number_format(s.total, 2)');
        Assert::contains('function phpRound(', $format, 'helpers come with the functions that use them');
        Assert::true(!str_contains($format, 'function sprintf('), 'and only those helpers');

        $nested = BrowserFunctions::for('__pe.php.stripos(s.title, s.q)');
        Assert::true(self::defines($nested, 'strpos'), 'functions a function calls come with it');
        Assert::true(self::defines($nested, 'strtolower'));

        ComponentRegistry::resetRenderSession();
        $file = sys_get_temp_dir() . '/lyn_bf_' . bin2hex(random_bytes(4)) . '.lyn';
        file_put_contents($file, <<<'PHP'
            <?php
            function BfShout(): mixed
            {
                $words = state(['a', 'b']);
                return <p onClick={() => $words[] = 'c'}>{implode(' ', array_map('strtoupper', $words))}</p>;
            }
            PHP);
        try {
            Lyn::loadFile($file);
        } finally {
            @unlink($file);
        }
        ComponentRegistry::render('BfShout');
        $scripts = ComponentRegistry::collectScripts();
        Assert::true(str_starts_with($scripts, '__pe.php.extend('), 'the functions come before the components');
        Assert::true(self::defines($scripts, 'implode'));
        Assert::true(self::defines($scripts, 'strtoupper'), 'a function named as a string callback counts too');
        Assert::true(!self::defines($scripts, 'array_chunk'), 'and nothing else');
        ComponentRegistry::resetRenderSession();
    }

    /** The selected code runs, also when a page brings functions the browser already has. */
    private function theCodeRuns(): void
    {
        $node = Os::node();
        if ($node === '') {
            echo "  (browser functions run check skipped: node not found)\n";
            return;
        }
        $code = 'global.window = global; global.document = { readyState: "complete", querySelectorAll: () => [] };'
            . 'require(' . json_encode(BrowserRuntime::path()) . ");\n"
            . BrowserFunctions::for('__pe.php.number_format(1, 2)') . "\n"
            . BrowserFunctions::for('__pe.php.number_format(1, 2) + __pe.php.str_pad("a", 3)') . "\n"
            . 'console.log(JSON.stringify([__pe.php.number_format(1234.5, 2), __pe.php.str_pad("7", 3, "0", 0), typeof __pe.php.array_chunk]));';
        $tmp = tempnam(sys_get_temp_dir(), 'lyn_bf_') . '.js';
        file_put_contents($tmp, $code);
        exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
        @unlink($tmp);
        Assert::same(0, $rc, implode("\n", $out));
        Assert::same(['["1,234.50","007","undefined"]'], $out);
    }
}

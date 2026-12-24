<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Runtime\ComponentContext;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\RawHtml;

/**
 * Fixes from feedback 3 in the compiler and what it sends to the page: values handlers read are sent only as far
 * as browser code reads them (#14), bad UTF-8 in state doesn't fail the page (#24), onclick={...} is a compile
 * error (#13), and debug source maps carry only the code the browser runs (#26).
 */
final class Feedback3CompilerTest
{
    private const SOURCE = <<<'PHP'
<?php
function Fb3cRows(): mixed
{
    $rows = [
        ['id' => 1, 'name' => 'Ann', 'password_hash' => 'hash-ann'],
        ['id' => 2, 'name' => 'Bob', 'password_hash' => 'hash-bob'],
    ];
    $user = ['name' => 'Zoe', 'api_token' => 'tok-zoe'];
    $sel = state(0);
    return <div>
        <ul>{array_map(fn($r) => <li class={'r' . $r['id']} onClick={() => $sel = $r['id']}>{$r['name']}</li>, $rows)}</ul>
        <p class="sel">{$sel} {$sel === 0 ? $user['name'] : 'picked'}</p>
    </div>;
}

function Fb3cKeyed(): mixed
{
    $rows = [
        ['id' => 1, 'name' => 'Ann', 'email' => 'ann@x.test', 'role' => 'admin'],
        ['id' => 2, 'name' => 'Bob', 'email' => 'bob@x.test', 'role' => 'staff'],
    ];
    $sel = state(1);
    $found = state('');
    return <div>
        <ul>{array_map(fn($r) => <li key={$r['id']} class={'k' . $r['id']} onClick={() => $sel = $r['id']}>{$r['name']}</li>, $rows)}</ul>
        <p class="count">{count($rows)} rows, picked {$rows[$sel - 1]['name']}</p>
        <button class="find" onClick={() => { foreach ($rows as $r) { if ($r['id'] === $sel) { $found = $r['email']; } } }}>find</button>
        <p class="found">{$found}</p>
    </div>;
}

function Fb3cWhole(): mixed
{
    $user = ['name' => 'Ann', 'token' => 'tok-whole'];
    $rows = [['id' => 1, 'secret' => 'row-secret']];
    $on = state(false);
    return <div>
        <p class="all">{$on ? implode(',', $user) : 'off'}</p>
        <ul>{array_map(fn($r) => <li class="w" onClick={() => { $r['seen'] = true; $on = !$on; }}>{$r['id']}</li>, $rows)}</ul>
    </div>;
}

function Fb3cQuery(string $q = ''): mixed
{
    $shown = state($q);
    return <p onClick={() => $shown = ''}>{$shown}</p>;
}
PHP;

    private const SCENARIOS = [
        'Fb3cRows' => <<<'JS'
            assert.strictEqual($('p[class="sel"]').textContent, '0 Zoe');
            $('li[class="r2"]').click();
            await settle();
            assert.strictEqual($('p[class="sel"]').textContent, '2 picked', 'the handler reads the id it was sent');
            assert.strictEqual($('li[class="r1"]').textContent, 'Ann', 'the list re-renders from what it was sent');
        JS,
        'Fb3cKeyed' => <<<'JS'
            assert.strictEqual($('p[class="count"]').textContent, '2 rows, picked Ann');
            $('li[class="k2"]').click();
            await settle();
            assert.strictEqual($('p[class="count"]').textContent, '2 rows, picked Bob', 'count() and a key known in the browser');
            $('button[class="find"]').click();
            await settle();
            assert.strictEqual($('p[class="found"]').textContent, 'bob@x.test', 'a foreach in a handler');
        JS,
        'Fb3cWhole' => <<<'JS'
            $('li[class="w"]').click();
            await settle();
            assert.strictEqual($('p[class="all"]').textContent, 'Ann,tok-whole', 'a value used whole is sent whole');
        JS,
    ];

    public function run(): void
    {
        $this->testOnlyWhatBrowserCodeReadsIsSent();
        $this->testProjection();
        $this->testInvalidUtf8InState();
        $this->testInvalidUtf8InRpcResult();
        $this->testLowercaseEventAttributes();
        $this->testSourceMapsCarryOnlyBrowserCode();
    }

    /** #24, for server functions: a result with bad UTF-8 (a latin-1 row, say) answers, with U+FFFD */
    private function testInvalidUtf8InRpcResult(): void
    {
        \Lyn\Runtime\ServerRegistry::register('fb3c_latin1', static fn (): array => ['name' => "Caf\xe9"]);
        try {
            $resp = \Lyn\Runtime\ServerRegistry::dispatch('{"fn":"fb3c_latin1","args":[]}');
            Assert::same(200, $resp['status'], 'bad UTF-8 in a result is not a 500');
            Assert::same("Caf\u{FFFD}", json_decode(\Lyn\Runtime\ServerRegistry::encodeBody($resp), true)['result']['name']);
        } finally {
            \Lyn\Runtime\ServerRegistry::reset();
        }
    }

    /** #14: a handler reading $r['id'] in a loop over $rows sends the ids, not every column of every row. */
    private function testOnlyWhatBrowserCodeReadsIsSent(): void
    {
        ComponentRegistry::reset();
        $compiled = Lyn::compileSource(self::SOURCE);
        $dir = sys_get_temp_dir() . '/lyn_fb3c_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents("{$dir}/components.php", $compiled->phpCode);
            file_put_contents("{$dir}/components.js", \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
            require "{$dir}/components.php";

            $html = [];
            foreach (array_keys(self::SCENARIOS) as $name) {
                $html[$name] = (string) ComponentRegistry::render($name, []);
            }

            $props = self::props($html['Fb3cRows']);
            Assert::same(['rows' => [['id' => 1, 'name' => 'Ann'], ['id' => 2, 'name' => 'Bob']], 'user' => ['name' => 'Zoe']], $props, 'only the keys browser code reads');
            Assert::notContains('hash-ann', $html['Fb3cRows']);
            Assert::notContains('tok-zoe', $html['Fb3cRows']);
            Assert::contains('<li class="r1">Ann</li>', $html['Fb3cRows'], 'the server renders from the whole value');

            $props = self::props($html['Fb3cKeyed']);
            Assert::same([['id' => 1, 'name' => 'Ann', 'email' => 'ann@x.test'], ['id' => 2, 'name' => 'Bob', 'email' => 'bob@x.test']], $props['rows'], 'a keyed list, count(), $rows[$i] and foreach');
            Assert::notContains('admin', $html['Fb3cKeyed']);

            $props = self::props($html['Fb3cWhole']);
            Assert::same(['name' => 'Ann', 'token' => 'tok-whole'], $props['user'], 'implode() reads all of it');
            Assert::same([['id' => 1, 'secret' => 'row-secret']], $props['rows'], 'a row changed in place is sent whole');

            $nodeBin = Os::node();
            if ($nodeBin === '') {
                echo "  (Feedback3CompilerTest: browser scenarios skipped, node not found)\n";
                return;
            }
            foreach (self::SCENARIOS as $name => $scenario) {
                $this->runScenario($nodeBin, $dir, $name, $html[$name], $scenario);
            }

            // #24 end to end: a prop cut in the middle of a character renders, with U+FFFD
            $page = (string) ComponentRegistry::render('Fb3cQuery', ['q' => "Zo\xC3"]);
            Assert::contains('"state":{"shown":"Zo' . "\u{FFFD}" . '"}', $page, 'bad UTF-8 becomes U+FFFD in the state');
            Assert::contains('<!--pe:t:0-->Zo' . "\u{FFFD}" . '<!--/pe:t:0-->', $page, 'as the HTML has it');
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    /** #14: what ComponentContext sends of a value the compiler says is read only in part. */
    private function testProjection(): void
    {
        $model = new class implements \JsonSerializable {
            public function jsonSerialize(): array
            {
                return ['name' => 'n', 'password_hash' => 'h'];
            }
        };
        $ctx = new ComponentContext('P', 'pe-p', true);
        $ctx->capture([
            'model' => $model,
            'obj' => (object) ['a' => 1, 'b' => 2],
            'list' => ['x', 'y', 'z'],
            'map' => ['k' => 'v', 0 => 'zero'],
            'nested' => ['a' => ['tags' => ['t'], 'x' => 1], 'b' => ['x' => 2]],
            'counted' => ['p', 'q'],
            'str' => 'abc',
            'other' => ['whole' => true],
        ], [
            'model' => ['keys' => ['name' => true]],
            'obj' => ['keys' => ['a' => true, 'missing' => true]],
            'list' => ['keys' => [1 => true]],
            'map' => ['keys' => [0 => true]],
            'nested' => ['each' => ['keys' => ['tags' => true]]],
            'counted' => ['each' => []],
            'str' => ['keys' => [0 => true]],
        ]);
        $html = (string) $ctx->wrapOutput(new RawHtml('<div>x</div>'));
        Assert::true(preg_match('#<script type="application/json" data-pe-state="pe-p">(.*?)</script>#', $html, $m) === 1, $html);
        Assert::same(
            '{"model":{"name":"n"},"obj":{"a":1},"list":{"1":"y"},"map":{"0":"zero"},"nested":{"a":{"tags":["t"]},"b":{}},"counted":[null,null],"str":"abc","other":{"whole":true}}',
            json_encode(json_decode($m[1])->props),
            'a JsonSerializable as its JSON, an object stays one, a map stays a map, a list keeps only the keys read',
        );
    }

    /** #24: state with bad UTF-8 (a ?q=%FF, a substr() through a character) renders with U+FFFD instead of failing. */
    private function testInvalidUtf8InState(): void
    {
        $ctx = new ComponentContext('U', 'pe-u', true);
        $ctx->state('q', "\xFFx");
        $ctx->capture(['label' => "caf\xC3"]);
        $html = (string) $ctx->wrapOutput(new RawHtml('<div>x</div>'));
        Assert::contains("\"state\":{\"q\":\"\u{FFFD}x\"},\"props\":{\"label\":\"caf\u{FFFD}\"}", $html);

        $plain = new ComponentContext('U', 'pe-v', false, plain: true);
        $plain->state('q', "\xFFx");
        $html = (string) $plain->wrapOutput(new RawHtml('<div>x</div>'));
        Assert::contains('data-pe-s="{&quot;q&quot;:&quot;' . "\u{FFFD}" . 'x&quot;}"', $html, 'a component the browser takes over');
    }

    /** #13: onclick={...} on an element would be inline JavaScript, not a handler. */
    private function testLowercaseEventAttributes(): void
    {
        $compile = static fn (string $jsx): mixed => Lyn::compileSource("<?php\nfunction Ev(string \$x = ''): mixed {\n    \$n = state(0);\n    return {$jsx};\n}\n");
        Assert::throws(fn () => $compile('<button onclick={$x}>b</button>'), "'onclick={...}' on <button> isn't an event handler: write onClick={...}");
        Assert::throws(fn () => $compile('<a ONCLICK={() => $n++}>b</a>'), 'write onClick={...}');
        Assert::throws(fn () => $compile('<img onerror={$x} />'), 'write onError={...}');
        Assert::throws(fn () => $compile('<my-el onfocus={$x}></my-el>'), 'write onFocus={...}');

        // Still fine: the handler, a quoted value (the author's own code), and a component's prop
        $compile('<button onClick={() => $n++}>b</button>');
        $compile('<button onclick="history.back()">b</button>');
        $compiled = Lyn::compileSource("<?php\nfunction Status(bool \$online): mixed {\n    return <i>{\$online ? 'on' : 'off'}</i>;\n}\nfunction Uses(): mixed {\n    return <Status online={true} />;\n}\n");
        Assert::same(['Status', 'Uses'], $compiled->componentNames);
    }

    /** #26: the debug source map of a component carries its own code, not the server functions beside it. */
    private function testSourceMapsCarryOnlyBrowserCode(): void
    {
        $src = <<<'PHP'
<?php
function fb3c_secret_query(): array
{
    return ['SELECT password FROM users'];
}

function Fb3cAlpha(): mixed
{
    $n = state(0);
    return <p onClick={() => $n++}>{$n} é😀</p>;
}

function Fb3cBeta(): mixed
{
    $m = state(0);
    $hidden = 'beta-only';
    return <i onClick={() => $m++}>{$m}</i>;
}
PHP;
        $php = Lyn::compileSource($src)->phpCode;
        Assert::true(preg_match_all('#sourceMappingURL=data:application/json;charset=utf-8;base64,(\S+)#', $php, $m) === 2, 'a map for each component');
        [$alpha, $beta] = array_map(static fn (string $b): string => json_decode(base64_decode($b), true)['sourcesContent'][0], $m[1]);
        foreach ([$alpha, $beta] as $content) {
            Assert::notContains('SELECT password', $content, 'a server function is left out');
            Assert::same(substr_count($src, "\n"), substr_count($content, "\n"), 'lines are kept');
            $utf16 = static fn (string $s): int => strlen((string) mb_convert_encoding($s, 'UTF-16LE', 'UTF-8'));
            Assert::same($utf16($src), $utf16($content), 'and columns, as JavaScript counts them');
        }
        Assert::contains("function Fb3cAlpha(): mixed\n{\n    \$n = state(0);", $alpha);
        Assert::notContains('beta-only', $alpha, 'another component is left out');
        Assert::contains("\$hidden = 'beta-only';", $beta);
        Assert::notContains('Fb3cAlpha', $beta);
    }

    /** @return array<string, mixed> the values sent to the browser with the island in $html */
    private static function props(string $html): array
    {
        Assert::true(preg_match('#<script type="application/json" data-pe-state="[^"]+">(.*?)</script>#', $html, $m) === 1, $html);
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR)['props'];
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
            global.fetch = async () => { throw new Error('unexpected server call'); };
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

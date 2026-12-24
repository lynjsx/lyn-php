<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Http\App;
use Lyn\Http\Response;
use Lyn\Http\UploadedFile;
use Lyn\Lsp\Analyzer;
use Lyn\Lsp\Server;
use Lyn\Project;
use Lyn\Testing\AppTester;
use Lyn\Testing\TestResponse;

/**
 * Targeted coverage for LSP Analyzer/Server edge cases and the Testing harness
 * (TestResponse assertions/errors, AppTester HTTP verbs & uploads, BrowserSession steps).
 */
final class LspAndTestingCoverageTest
{
    public function run(): void
    {
        $this->testLspAnalyzer();
        $this->testLspServer();
        $this->testResponseAssertions();
        $this->testAppTesterAndBrowserSession();
    }

    private function testLspAnalyzer(): void
    {
        // Windows URI/path conversions
        Assert::same('C:/proj/App.lyn', Analyzer::uriToPath('file:///C:/proj/App.lyn'));
        Assert::same('file:///C:/proj/App.lyn', Analyzer::pathToUri('C:\\proj\\App.lyn'));

        $tmp = sys_get_temp_dir() . '/lyn_lsp_cov_' . bin2hex(random_bytes(4));
        mkdir("{$tmp}/ui", 0777, true);
        mkdir("{$tmp}/broken", 0777, true);

        try {
            file_put_contents("{$tmp}/lyn.json", json_encode([
                'sources' => ['ui' => 'LspCov\\Ui'],
            ], JSON_THROW_ON_ERROR));

            $cardPath = "{$tmp}/ui/Card.lyn";
            $cardCode = <<<'PHP'
                <?php
                namespace LspCov\Ui;

                function Card(string $title, mixed $children = null): mixed
                {
                    return <section><h2>{$title}</h2>{$children}</section>;
                }

                function variadic_helper(string &$buf, int ...$nums): int
                {
                    $buf .= '!';
                    return count($nums);
                }
                PHP;
            file_put_contents($cardPath, $cardCode);

            $pagePath = "{$tmp}/ui/Page.lyn";
            $pageCode = <<<'PHP'
                <?php
                namespace LspCov\Ui;

                use Lyn\Route;

                #[Route('/api/ping')]
                function ping(): array
                {
                    $x = 1;
                    $x = 2;
                    $y = strtoupper('a');
                    return ['x' => $x, 'y' => $y];
                }

                function Main(): mixed
                {
                    $a = variadic_helper($s, 1, 2);
                    return <Card  title="hi" />;
                }
                PHP;
            file_put_contents($pagePath, $pageCode);

            $analyzer = new Analyzer(enablePhpLint: true);
            $pageUri = Analyzer::pathToUri($pagePath);

            // Clean diagnostics with PHP lint enabled (hits phpLint success branch)
            Assert::same([], $analyzer->diagnostics($pageUri, $pageCode));

            // Token length fallback (punctuation at CompileError offset)
            $punctErr = $analyzer->diagnostics('file:///nonexistent_dir_xyz/bad.lyn', "<?php\nfunction Bad(): mixed { return <div = />; }\n");
            Assert::true($punctErr !== []);

            // Missing namespace hits CompileError with null offset (line 255), then valid namespace warms cache
            mkdir("{$tmp}/broken/ui", 0777, true);
            file_put_contents("{$tmp}/broken/lyn.json", json_encode(['sources' => ['ui' => 'LspBroken\\Ui']], JSON_THROW_ON_ERROR));
            $brokenFile = "{$tmp}/broken/ui/A.lyn";
            $validBroken = "<?php\nnamespace LspBroken\\Ui;\nfunction Broken(): mixed { return <p>x</p>; }\n";
            file_put_contents($brokenFile, $validBroken);
            $brokenUri = Analyzer::pathToUri($brokenFile);
            $noNsDiags = $analyzer->diagnostics($brokenUri, "<?php\nfunction Broken(): mixed { return <p>x</p>; }\n");
            Assert::contains('declares no namespace', (string) ($noNsDiags[0]['message'] ?? ''));
            Assert::same([], $analyzer->diagnostics($brokenUri, $validBroken));
            // Corrupt file inside project so components()/serverFunctions() fail inside try-catch
            file_put_contents("{$tmp}/broken/ui/B.lyn", "<?php\nnamespace LspBroken\\Ui;\nfunction Bad(): mixed { return <div>; }\n");
            $brokenComp = $analyzer->completions($brokenUri, "<?php\nnamespace LspBroken\\Ui;\nfunction Broken(): mixed { return <", 2, 35);
            Assert::true(is_array($brokenComp));
            $brokenGen = $analyzer->completions($brokenUri, "<?php\nnamespace LspBroken\\Ui;\nfunction Broken(): mixed { return 1; }", 2, 30);
            Assert::true(is_array($brokenGen));

            // Component attribute completions skip `$children`
            $cardTagLine = 17; // `    return <Card  title="hi" />;`
            $attrItems = $analyzer->completions($pageUri, $pageCode, $cardTagLine, 17);
            $labels = array_column($attrItems, 'label');
            Assert::true(in_array('title', $labels, true));
            Assert::true(!in_array('children', $labels, true));

            // General completions deduplicate local `$x` and discover standalone local functions
            $genItems = $analyzer->completions($pageUri, $pageCode, 10, 4);
            $xCount = count(array_filter($genItems, static fn (array $it): bool => $it['label'] === '$x'));
            Assert::same(1, $xCount);

            $standaloneCode = "<?php\nfunction local_fn(): int { return 1; }\nfunction UseIt(): mixed { return <p>{local_fn()}</p>; }\n";
            $standaloneUri = 'file:///nonexistent_dir_xyz/standalone.lyn';
            $standaloneItems = $analyzer->completions($standaloneUri, $standaloneCode, 2, 10);
            Assert::true(in_array('local_fn', array_column($standaloneItems, 'label'), true));

            // Hover: whitespace -> null, browser builtin -> markdown, unknown -> null, byRef+variadic signature
            Assert::same(null, $analyzer->hover($pageUri, $pageCode, 0, 0));
            $strHover = $analyzer->hover($pageUri, $pageCode, 10, 12); // `strtoupper`
            Assert::true($strHover !== null);
            Assert::contains('strtoupper', (string) ($strHover['contents']['value'] ?? ''));
            Assert::same(null, $analyzer->hover($standaloneUri, "<?php\n\$z = unknown_symbol_zzz;\n", 1, 8));

            $varHover = $analyzer->hover($pageUri, $pageCode, 16, 12); // `variadic_helper`
            Assert::true($varHover !== null);
            Assert::contains('&$buf', (string) ($varHover['contents']['value'] ?? ''));
            Assert::contains('...$nums', (string) ($varHover['contents']['value'] ?? ''));

            // Definition: whitespace -> null, standalone local fallback -> uri, unknown -> null
            Assert::same(null, $analyzer->definition($pageUri, $pageCode, 0, 0));
            $localDef = $analyzer->definition($standaloneUri, $standaloneCode, 2, 40);
            Assert::true($localDef !== null);
            Assert::same($standaloneUri, $localDef['uri']);
            Assert::same(1, $localDef['range']['start']['line']);
            Assert::same(null, $analyzer->definition($standaloneUri, "<?php\n\$z = nope_symbol;\n", 1, 8));

            // Document symbols: #[Route] detail formatting
            $syms = $analyzer->documentSymbols($pageCode);
            $pingSym = array_values(array_filter($syms, static fn (array $s): bool => $s['name'] === 'ping'));
            Assert::same(1, count($pingSym));
            Assert::contains("Route('/api/ping')", (string) $pingSym[0]['detail']);
        } finally {
            Os::remove($tmp);
        }
    }

    private function testLspServer(): void
    {
        $server = new Server(new Analyzer(enablePhpLint: false));

        // Empty-URI / missing-field guard clauses across handlers
        Assert::same([], $server->handleMessage(['jsonrpc' => '2.0', 'method' => 'textDocument/didOpen', 'params' => []]));
        Assert::same([], $server->handleMessage(['jsonrpc' => '2.0', 'method' => 'textDocument/didChange', 'params' => []]));
        Assert::same([], $server->handleMessage([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/didChange',
            'params' => ['textDocument' => ['uri' => 'file:///a.lyn'], 'contentChanges' => [['range' => []]]],
        ]));
        Assert::same([], $server->handleMessage(['jsonrpc' => '2.0', 'method' => 'textDocument/didSave', 'params' => []]));
        Assert::same([], $server->handleMessage(['jsonrpc' => '2.0', 'method' => 'textDocument/didClose', 'params' => []]));

        $compEmpty = $server->handleMessage(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'textDocument/completion', 'params' => []]);
        Assert::same([], $compEmpty[0]['result']['items']);
        $hoverEmpty = $server->handleMessage(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'textDocument/hover', 'params' => []]);
        Assert::same(null, $hoverEmpty[0]['result']);
        $defEmpty = $server->handleMessage(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'textDocument/definition', 'params' => []]);
        Assert::same(null, $defEmpty[0]['result']);
        $symEmpty = $server->handleMessage(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'textDocument/documentSymbol', 'params' => []]);
        Assert::same([], $symEmpty[0]['result']);

        // didSave with explicit text AND with fallback to open buffer
        $saveUri = 'file:///nonexistent_dir_xyz/saved.lyn';
        $save1 = $server->handleMessage([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/didSave',
            'params' => ['textDocument' => ['uri' => $saveUri], 'text' => "<?php\nfunction Ok(): mixed { return <p>hi</p>; }\n"],
        ]);
        Assert::same('textDocument/publishDiagnostics', $save1[0]['method']);
        Assert::same([], $save1[0]['params']['diagnostics']);

        $save2 = $server->handleMessage([
            'jsonrpc' => '2.0',
            'method' => 'textDocument/didSave',
            'params' => ['textDocument' => ['uri' => $saveUri]],
        ]);
        Assert::same('textDocument/publishDiagnostics', $save2[0]['method']);

        // serve() over php://memory with leading blank line before Content-Length header
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        Assert::true(is_resource($in) && is_resource($out));
        fwrite($in, "\r\n\r\n"); // hits blank-line continue before Content-Length
        $msg = json_encode(['jsonrpc' => '2.0', 'id' => 10, 'method' => 'initialize', 'params' => []], JSON_THROW_ON_ERROR);
        fwrite($in, 'Content-Length: ' . strlen($msg) . "\r\n\r\n" . $msg);
        $shut = json_encode(['jsonrpc' => '2.0', 'id' => 11, 'method' => 'shutdown'], JSON_THROW_ON_ERROR);
        fwrite($in, 'Content-Length: ' . strlen($shut) . "\r\n\r\n" . $shut);
        rewind($in);
        Assert::same(0, $server->serve($in, $out));
        rewind($out);
        $first = Server::readMessage($out);
        Assert::same(10, $first['id'] ?? null);
        fclose($in);
        fclose($out);
    }

    private function testResponseAssertions(): void
    {
        $r200 = new TestResponse(new Response(200, ['X-One' => 'alpha'], '{"ok":true,"result":{"n":42},"nested":{"k":"v"}}'));
        Assert::same(null, $r200->header('X-Missing'));
        $r200->assertOk()->assertHeader('X-One', 'alp')->assertSee('nested')->assertDontSee('absent')->assertJsonPath('nested.k', 'v')->assertRpcOk();

        // Status shorthand helpers
        (new TestResponse(new Response(201, [], '')))->assertCreated();
        (new TestResponse(new Response(204, [], '')))->assertNoContent();
        (new TestResponse(new Response(401, [], '')))->assertUnauthorized();
        (new TestResponse(new Response(403, [], '')))->assertForbidden();
        (new TestResponse(new Response(404, [], '')))->assertNotFound();

        // Redirect assertions
        $r302 = new TestResponse(new Response(302, ['Location' => '/login'], ''));
        $r302->assertRedirect('/login');
        Assert::throws(static fn () => $r200->assertRedirect(), 'Expected 3xx redirect');
        Assert::throws(static fn () => $r302->assertRedirect('/other'), "Expected redirect to '/other'");

        // Failure branches
        $badJson = new TestResponse(new Response(200, [], 'not-json'));
        Assert::throws(static fn () => $badJson->json(), 'not valid JSON');

        $rpcErr = new TestResponse(new Response(400, [], '{"ok":false,"error":"bad input"}'));
        Assert::throws(static fn () => $rpcErr->rpcResult(), 'RPC call failed (400): bad input');
        $rpcErr->assertRpcError('bad');
        Assert::throws(static fn () => $rpcErr->assertRpcError('nope'), "Expected RPC error containing 'nope'");
        Assert::throws(static fn () => $r200->assertRpcError(), 'Expected RPC call to fail');

        Assert::throws(static fn () => $r200->assertStatus(201), 'Expected HTTP 201, got 200');
        Assert::throws(static fn () => $r200->assertHeader('X-Missing'), "header 'X-Missing' to be present");
        Assert::throws(static fn () => $r200->assertHeader('X-One', 'beta'), "header 'X-One' to contain 'beta'");
        Assert::throws(static fn () => $r200->assertSee('missing'), "body to contain 'missing'");
        Assert::throws(static fn () => $r200->assertDontSee('nested'), "Did not expect response body to contain 'nested'");
        Assert::throws(static fn () => $r200->assertJsonPath('nested.missing', 1), "JSON path 'nested.missing' does not exist");
        Assert::throws(static fn () => $r200->assertJsonPath('nested.k', 'wrong'), "JSON path 'nested.k' mismatch");
    }

    private function testAppTesterAndBrowserSession(): void
    {
        $tmp = sys_get_temp_dir() . '/lyn_tester_cov_' . bin2hex(random_bytes(4));
        mkdir("{$tmp}/ui/Pages", 0777, true);
        mkdir("{$tmp}/cache", 0777, true);

        try {
            file_put_contents("{$tmp}/ui/api.lyn", <<<'PHP'
                <?php
                namespace TstCov\Ui;

                use Lyn\Http\Request;
                use Lyn\Route;

                #[Route('/api/items', method: 'POST')]
                function create_item(string $name, Request $req): array
                {
                    return ['name' => $name, 'hdr' => $req->header('x-token'), 'h2' => $req->header('x-extra')];
                }

                #[Route('/api/items/{id}', method: 'PUT')]
                function replace_item(int $id, string $name): array
                {
                    return ['method' => 'PUT', 'id' => $id, 'name' => $name];
                }

                #[Route('/api/items/{id}', method: 'PATCH')]
                function patch_item(int $id, string $name): array
                {
                    return ['method' => 'PATCH', 'id' => $id, 'name' => $name];
                }

                #[Route('/api/items/{id}', method: 'DELETE')]
                function delete_item(int $id): array
                {
                    return ['deleted' => $id];
                }

                #[Route('/api/upload', method: 'POST')]
                function upload_files(Request $req): array
                {
                    return [
                        'title' => $req->input('title'),
                        'one' => $req->file('avatar')?->name,
                        'many' => count($req->files('docs')),
                    ];
                }
                PHP);

            file_put_contents("{$tmp}/ui/Pages/Index.lyn", <<<'PHP'
                <?php
                namespace TstCov\Ui\Pages;

                function Index(): mixed
                {
                    $count = state(0);
                    $dropped = state('waiting');
                    return <div>
                        <span data-cnt="1">{$count}</span>
                        <button data-inc="1" onClick={() => $count++}>Inc</button>
                        <div data-src="1" draggable="true" onDragStart={(e) => { $e->dataTransfer->setData('text/plain', 'card-1'); }}>Drag</div>
                        <div data-dst="1" onDragOver={(e) => { $e->preventDefault(); }} onDrop={(e) => { $dropped = 'got:' . $e->dataTransfer->getData('text/plain'); }}>{$dropped}</div>
                    </div>;
                }
                PHP);

            $project = new Project(["{$tmp}/ui" => 'TstCov\\Ui'], "{$tmp}/cache", $tmp, pages: "{$tmp}/ui/Pages");
            $tester = AppTester::fromApp(new App($project))
                ->withHeader('X-Token', 'tok-1')
                ->withHeaders(['X-Extra' => 'ext-2']);

            $tester->postJson('/api/items', ['name' => 'Widget'])
                ->assertOk()
                ->assertJsonPath('name', 'Widget')
                ->assertJsonPath('hdr', 'tok-1')
                ->assertJsonPath('h2', 'ext-2');

            $tester->putJson('/api/items/7', ['name' => 'Replaced'])
                ->assertOk()
                ->assertJsonPath('method', 'PUT')
                ->assertJsonPath('id', 7);

            $tester->patchJson('/api/items/7', ['name' => 'Patched'])
                ->assertOk()
                ->assertJsonPath('method', 'PATCH');

            $tester->delete('/api/items/7')
                ->assertOk()
                ->assertJsonPath('deleted', 7);

            $tester->upload(
                '/api/upload',
                [
                    'avatar' => UploadedFile::fake('me.txt', 'hello', 'text/plain'),
                    'docs' => [
                        UploadedFile::fake('a.txt', 'aaa', 'text/plain'),
                        UploadedFile::fake('b.txt', 'bbb', 'text/plain'),
                    ],
                ],
                ['title' => 'My Upload'],
            )
                ->assertOk()
                ->assertJsonPath('title', 'My Upload')
                ->assertJsonPath('one', 'me.txt')
                ->assertJsonPath('many', 2);

            // BrowserSession: wait, click, dragAndDrop, assertText, and failing step error branch
            $snap = $tester->browser('/')
                ->wait(10)
                ->click('[data-inc="1"]')
                ->assertText('[data-cnt="1"]', '1')
                ->dragAndDrop('[data-src="1"]', '[data-dst="1"]')
                ->assertText('[data-dst="1"]', 'got:card-1')
                ->run();
            Assert::contains('got:card-1', $snap['bodyText']);

            Assert::throws(static function () use ($tester): void {
                $tester->browser('/')->assertSee('Text That Does Not Exist')->run();
            }, 'BrowserSession failed on /');
        } finally {
            Os::remove($tmp);
        }
    }
}

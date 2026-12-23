<?php

declare(strict_types=1);

namespace Lyn\Tests;

use LogicException;
use Lyn\Compiler\CompileError;
use Lyn\Lyn;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\RpcRequest;
use Lyn\Runtime\ServerRegistry;
use Throwable;

/**
 * Server functions: a lowercase function in the same file that an event handler calls runs on the server.
 */
final class ServerFunctionTest
{
    private const SOURCE = <<<'PHP'
<?php
function addNumbers(int $a, int $b = 10): int
{
    return $a + $b;
}

function explode_loudly(): string
{
    throw new \RuntimeException('database password is hunter2');
}

function rejectPolitely(string $name): string
{
    throw new \Lyn\Runtime\RpcError("Name '{$name}' is taken", 409);
}

function notCalledByAnyHandler(): string
{
    return 'internal';
}

function AdderWidget(): mixed
{
    $sum = state(0);
    $msg = state('');
    return (
        <div>
            <span>{$sum} {$msg}</span>
            <button onClick={() => $sum = addNumbers(5, 7)}>Run</button>
            <button onClick={() => { $msg = explode_loudly(); }}>Boom</button>
            <button onClick={() => $msg = rejectPolitely('ann')}>Reject</button>
        </div>
    );
}
PHP;

    public function run(): void
    {
        $this->testHandlerCallsBecomeServerFunctions();
        $this->testServerKeywordIsRejected();
        $this->testDispatchValidatesArguments();
        $this->testErrorsAreHiddenUnlessDebug();
        $this->testGuardCanRefuseCalls();
        $this->testTransportChecks();
        $this->testRegisterRejectsParametersTheBrowserCantSend();
        $this->testJsClientCallServer();
        ServerRegistry::reset();
    }

    private function load(string $src): void
    {
        ComponentRegistry::reset();
        ServerRegistry::reset();
        ServerRegistry::configure(logger: static function (): void {
        });
        $compiled = Lyn::compileSource($src);
        $tmp = tempnam(sys_get_temp_dir(), 'lyn_srv_test_');
        file_put_contents($tmp, $compiled->phpCode);
        try {
            require $tmp;
        } finally {
            @unlink($tmp);
        }
    }

    private function loadOnce(): void
    {
        static $loaded = false;
        if (!$loaded) {
            $this->load(self::SOURCE);
            $loaded = true;
            return;
        }
        // Functions are already declared; re-register them on a clean registry.
        ServerRegistry::reset();
        ServerRegistry::configure(logger: static function (): void {
        });
        foreach (['addNumbers', 'explode_loudly', 'rejectPolitely'] as $name) {
            ServerRegistry::register($name, $name(...));
        }
    }

    private function testHandlerCallsBecomeServerFunctions(): void
    {
        $compiled = Lyn::compileSource(self::SOURCE);
        Assert::same(['addNumbers', 'explode_loudly', 'rejectPolitely'], $compiled->serverFunctions);
        Assert::same(['AdderWidget'], $compiled->componentNames);
        Assert::contains('(await window.__lyn.callServer("addNumbers", [5, 7]))', $compiled->jsCode);

        $this->loadOnce();
        Assert::true(ServerRegistry::has('addNumbers'));
        Assert::true(!ServerRegistry::has('notCalledByAnyHandler'), 'Functions no handler calls must not be callable over HTTP');
        Assert::same(12, ServerRegistry::invoke('addNumbers', [5, 7]));
    }

    private function testServerKeywordIsRejected(): void
    {
        $src = <<<'PHP'
<?php
server function save(string $s): string { return $s; }
function Form(): mixed { return <p>x</p>; }
PHP;
        try {
            Lyn::compileSource($src);
            Assert::true(false, '`server function` should be a compile error');
        } catch (CompileError $e) {
            Assert::contains("remove", strtolower($e->getMessage()));
            Assert::same(2, $e->sourceLine);
        }
    }

    private function testDispatchValidatesArguments(): void
    {
        $this->loadOnce();
        $ok = ServerRegistry::dispatch('{"fn":"addNumbers","args":[1,2]}');
        Assert::same(200, $ok['status']);
        Assert::same(['ok' => true, 'result' => 3], $ok['body']);

        $default = ServerRegistry::dispatch('{"fn":"addNumbers","args":[1]}');
        Assert::same(11, $default['body']['result'], 'Default parameter values apply');

        $named = ServerRegistry::dispatch('{"fn":"addNumbers","args":{"b":1,"a":2}}');
        Assert::same(3, $named['body']['result'], 'Named arguments are supported');

        $cases = [
            '{"fn":"addNumbers","args":["1","2"]}' => 400,
            '{"fn":"addNumbers","args":[]}' => 400,
            '{"fn":"addNumbers","args":[1,2,3]}' => 400,
            '{"fn":"addNumbers","args":{"zzz":1}}' => 400,
            '{"fn":"notCalledByAnyHandler","args":[]}' => 404,
            '{"fn":"system","args":["ls"]}' => 404,
            '{"fn":"../../etc","args":[]}' => 404,
            '{"fn":"addNumbers","args":"nope"}' => 400,
            'not json' => 400,
            '[]' => 400,
        ];
        foreach ($cases as $body => $status) {
            $res = ServerRegistry::dispatch($body);
            Assert::same($status, $res['status'], "Status for {$body}");
            Assert::same(false, $res['body']['ok']);
        }
    }

    private function testErrorsAreHiddenUnlessDebug(): void
    {
        $this->loadOnce();
        $logged = [];
        ServerRegistry::configure(debug: false, logger: static function (Throwable $e, string $fn) use (&$logged): void {
            $logged[] = $fn . ': ' . $e->getMessage();
        });
        $res = ServerRegistry::dispatch('{"fn":"explode_loudly","args":[]}');
        Assert::same(500, $res['status']);
        Assert::notContains('hunter2', $res['body']['error'], 'Exception messages must not leak outside debug mode');
        Assert::same(['explode_loudly: database password is hunter2'], $logged, 'The real error goes to the logger');

        ServerRegistry::configure(debug: true);
        $res = ServerRegistry::dispatch('{"fn":"explode_loudly","args":[]}');
        Assert::contains('hunter2', $res['body']['error'], 'Debug mode shows the message');

        ServerRegistry::configure(debug: false);
        $res = ServerRegistry::dispatch('{"fn":"rejectPolitely","args":["ann"]}');
        Assert::same(409, $res['status']);
        Assert::same("Name 'ann' is taken", $res['body']['error'], 'RpcError messages are meant for the user');
    }

    private function testGuardCanRefuseCalls(): void
    {
        $this->loadOnce();
        $seen = [];
        ServerRegistry::configure(guard: static function (string $fn, array $args) use (&$seen): bool {
            $seen[] = $fn;
            return $fn !== 'addNumbers';
        });
        $res = ServerRegistry::dispatch('{"fn":"addnumbers","args":[1,2]}');
        Assert::same(403, $res['status']);
        Assert::same(['addNumbers'], $seen, 'The guard sees the declared name');

        ServerRegistry::configure(guard: static function (): bool {
            throw new RpcError('Please sign in', 401);
        });
        $res = ServerRegistry::dispatch('{"fn":"addNumbers","args":[1,2]}');
        Assert::same(401, $res['status']);
        Assert::same('Please sign in', $res['body']['error']);

        ServerRegistry::configure(resetGuard: true);
        Assert::same(200, ServerRegistry::dispatch('{"fn":"addNumbers","args":[1,2]}')['status']);
    }

    private function testTransportChecks(): void
    {
        $this->loadOnce();
        $body = '{"fn":"addNumbers","args":[1,2]}';
        $good = [
            'content-type' => 'application/json; charset=utf-8',
            'x-lyn-rpc' => '1',
            'host' => 'app.test',
            'origin' => 'http://app.test',
            'sec-fetch-site' => 'same-origin',
        ];
        $status = static fn (string $method, array $headers, string $b = '{"fn":"addNumbers","args":[1,2]}'): int
            => ServerRegistry::handle(new RpcRequest($method, $headers, $b))['status'];

        Assert::same(200, $status('POST', $good));
        Assert::same(200, $status('POST', ['host' => 'localhost:8000', 'origin' => 'http://localhost:8000'] + $good));
        Assert::same(405, $status('GET', $good));
        Assert::same(415, $status('POST', ['content-type' => 'text/plain'] + $good), 'Simple form/text posts (CSRF) are refused');
        Assert::same(403, $status('POST', array_diff_key($good, ['x-lyn-rpc' => 1])), 'The custom header is required');
        Assert::same(403, $status('POST', ['origin' => 'http://evil.test'] + $good));
        Assert::same(403, $status('POST', ['host' => 'app.test:80', 'origin' => 'https://app.test'] + $good), 'Scheme mismatch changes the port');
        Assert::same(403, $status('POST', ['origin' => 'http://app.test.evil.com'] + $good));
        Assert::same(403, $status('POST', ['sec-fetch-site' => 'cross-site'] + $good));
        Assert::same(200, $status('POST', array_diff_key($good, ['origin' => 1, 'sec-fetch-site' => 1])), 'Old clients without Origin still work');

        ServerRegistry::configure(maxBodyBytes: 10);
        Assert::same(413, $status('POST', $good));
        ServerRegistry::configure(maxBodyBytes: 1048576);

        $whole = '{"fn":"addNumbers","args":[1,2]}';
        Assert::same(200, $status('POST', $good + ['content-length' => (string) strlen($whole)], $whole));
        Assert::same(400, $status('POST', $good + ['content-length' => (string) (strlen($whole) + 1)], $whole), 'The connection ended before the whole body was there');

        $res = ServerRegistry::handle(new RpcRequest('POST', $good, $body));
        Assert::same('{"ok":true,"result":3}', ServerRegistry::encodeBody($res));
    }

    private function testRegisterRejectsParametersTheBrowserCantSend(): void
    {
        $bad = [
            static fn (\DateTimeInterface $d): string => '',
            static fn (array &$ref): string => '',
        ];
        foreach ($bad as $i => $fn) {
            try {
                ServerRegistry::register("bad{$i}", $fn);
                Assert::true(false, "bad{$i} should be refused");
            } catch (LogicException $e) {
                Assert::contains("bad{$i}()", $e->getMessage());
            }
        }
        ServerRegistry::register('fine', static fn (int $a, ?string $b = null, int|float $c = 0, mixed $d = null, bool ...$rest): int => 1);
        Assert::true(ServerRegistry::has('fine'));
    }

    private function testJsClientCallServer(): void
    {
        $nodeBin = trim((string) shell_exec('which node 2>/dev/null'));
        if ($nodeBin === '') {
            return;
        }

        $script = <<<'JS'
const assert = require('assert');
global.window = global;
global.document = {
  readyState: 'loading',
  addEventListener: () => {},
  querySelectorAll: () => [],
  querySelector: (sel) => sel === 'meta[name="lyn-rpc"]' ? { getAttribute: () => '/api/rpc' } : null
};
let next = null;
let captured = null;
global.fetch = async (url, opts) => {
  captured = { url, opts };
  return next();
};
const reply = (status, body) => () => ({ ok: status >= 200 && status < 300, status, text: async () => body });
require(__RUNTIME_JS__);
require(__SERVER_JS__);
(async () => {
  next = reply(200, '{"ok":true,"result":"pong: hello"}');
  assert.strictEqual(await window.__lyn.callServer('pingServer', ['hello']), 'pong: hello');
  assert.strictEqual(captured.url, '/api/rpc', 'uses the URL from <meta name="lyn-rpc">');
  assert.strictEqual(captured.opts.method, 'POST');
  assert.strictEqual(captured.opts.headers['X-Lyn-Rpc'], '1');
  assert.strictEqual(captured.opts.headers['Content-Type'], 'application/json');
  assert.deepStrictEqual(JSON.parse(captured.opts.body), { fn: 'pingServer', args: ['hello'] });

  next = reply(200, '{"ok":true}');
  assert.strictEqual(await window.__lyn.callServer('nothing', []), null, 'a void function resolves to null');

  next = reply(409, '{"ok":false,"error":"Name taken"}');
  await assert.rejects(window.__lyn.callServer('save', []), (e) => e.message === 'Name taken' && e.status === 409 && e.fn === 'save');

  next = reply(502, '<html>Bad gateway</html>');
  await assert.rejects(window.__lyn.callServer('save', []), (e) => /save\(\) failed \(HTTP 502\)/.test(e.message));

  next = () => { throw new TypeError('network down'); };
  await assert.rejects(window.__lyn.callServer('save', []), (e) => e.status === 0 && /Could not reach the server/.test(e.message));

  window.__lyn.rpcUrl = '/custom';
  next = reply(200, '{"ok":true,"result":1}');
  await window.__lyn.callServer('x', []);
  assert.strictEqual(captured.url, '/custom', 'window.__lyn.rpcUrl overrides the meta tag');
})().catch((e) => { console.error(e); process.exit(1); });
JS;
        $script = str_replace(['__RUNTIME_JS__', '__SERVER_JS__'], [json_encode(\Lyn\Runtime\BrowserRuntime::path()), json_encode(\Lyn\Runtime\BrowserRuntime::path('server'))], $script);
        $tmpJs = tempnam(sys_get_temp_dir(), 'lyn_rpc_js_') . '.js';
        file_put_contents($tmpJs, $script);
        try {
            exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($tmpJs) . ' 2>&1', $out, $rc);
            Assert::same(0, $rc, 'JS callServer test failed: ' . implode("\n", $out));
        } finally {
            @unlink($tmpJs);
        }
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Http\App;
use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Runtime\Loader;

/**
 * Tests reactive `[$data, $status, $error, $loading, $run, $progress, $errorData, $code] = call(...)` across SSR,
 * compiler diagnostics, BrowserRuntime bundling, and live browser execution (URL fetches,
 * callbacks, server functions, error paths, latest-wins race protection, and unmount abort).
 */
final class CallTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $this->testPhpHelperAndBundling();
            $this->testCompilerVariants();
            $this->testCompileErrors();
            $node = Os::node();
            if ($node !== '') {
                $this->testBrowserExecution($node);
            }
        } finally {
            Loader::use(null);
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    private function testPhpHelperAndBundling(): void
    {
        [$data, $status, $error, $loading, $run] = call('https://api.example.com/items', initial: ['a']);
        Assert::same(['a'], $data);
        Assert::same('idle', $status);
        Assert::same(null, $error);
        Assert::same(false, $loading);
        Assert::same(null, $run());
        $all = call('/api/x');
        Assert::same(8, count($all), 'call() gives 8 values');
        Assert::same(0, $all[7], '$code is 0 outside a component');

        $plain = Lyn::compileSource("<?php\nfunction Plain(): mixed { \$n = state(0); return <button onClick={() => \$n++}>{\$n}</button>; }\n");
        Assert::true(!in_array('call', BrowserRuntime::modulesFor($plain->jsCode), true), 'non-call pages bundle 0 bytes of call.js');

        $withCall = Lyn::compileSource("<?php\nfunction UsesCall(): mixed { [\$d, \$s, \$e, \$l, \$r] = call('/api/x', initial: []); return <button onClick={\$r}>{\$s}</button>; }\n");
        Assert::true(in_array('call', BrowserRuntime::modulesFor($withCall->jsCode), true), 'call pages bundle call.js');
    }

    private function testCompilerVariants(): void
    {
        $src = <<<'PHP'
            <?php
            namespace CallDemo;
            function saveNote(string $text): string { return 'ok:' . $text; }
            function ChildBtn(mixed $onClick): mixed { return <button onClick={$onClick}>Go</button>; }
            function Panel(string $token, string $method = 'POST'): mixed
            {
                [$items, $st1, $err1, $load1, $reload] = call('/api/items', initial: []);
                [$dyn, , $err2, $load2, $sendDyn] = call('/api/dyn', method: $method, headers: ['Authorization' => 'Bearer ' . $token]);
                [$cb1, $st3] = call(fn () => fetch('/api/fn'), lazy: true);
                [$cb2, $st4, $err4, $load4, $runCb2] = call(function ($a, $b = 1) { return saveNote($a . $b); });
                [$cb3, $st5, $err5, $load5, $runCb3] = call(x => saveNote($x));
                [$cb4, $st6, $err6, $load6, $runCb4] = call(($a, $opts = ['x' => 1]): mixed => saveNote($a));
                return <div>
                    <span>{$st1}{$st3}{$st4}{$st5}{$st6}{$err1}{$err2}{$err4}{$err5}{$err6}{$load1}{$load2}{$load4}{$load5}{$load6}{count($items)}{$dyn}{$cb1}{$cb2}{$cb3}{$cb4}</span>
                    <button onClick={$reload}>Reload</button>
                    <button onClick={() => $sendDyn(['k' => 1])}>Send</button>
                    <button onClick={() => $runCb2('hi', 2)}>Cb2</button>
                    <button onClick={() => $runCb3('yo')}>Cb3</button>
                    <button onClick={() => $runCb4('z')}>Cb4</button>
                    <ChildBtn onClick={$reload} />
                </div>;
            }
            PHP;
        $compiled = Lyn::compileSource($src);
        Assert::contains('calls: [', $compiled->jsCode);
        Assert::contains('s.__call(0)', $compiled->jsCode);
        Assert::contains('s.__call(1, {"k": 1})', $compiled->jsCode);
        Assert::contains('s.__call(3, "hi", 2)', $compiled->jsCode);
        Assert::contains('!["GET","HEAD"].includes', $compiled->jsCode, 'dynamic method checks GET/HEAD at runtime');
        Assert::contains('$__pe->call(', $compiled->phpCode);
        Assert::contains('p.token', $compiled->jsCode, 'server local captured from headers');

        // The 8th value, $code: a state slot the runtime sets, 0 on the server
        $withCode = Lyn::compileSource(<<<'PHP'
            <?php
            function CodeDemo(): mixed
            {
                [$d, , , , $go, , $errs, $code] = call('/api/notes', method: 'POST');
                return <div><p>{$code}</p><p>{json_encode($errs)}</p><button onClick={$go}>Go</button></div>;
            }
            PHP);
        Assert::contains('"errorData":"errs","code":"code"', $withCode->jsCode, 'the runtime is told which state holds the code');
        Assert::contains("'code' => 'code'", $withCode->phpCode, 'the server render gets the slot');
    }

    private function testCompileErrors(): void
    {
        $cases = [
            "function C(): mixed { if (true) { [\$d] = call('/x'); } return <p>{\$d}</p>; }"
                => 'at the top level of a component, not inside conditions or loops',
            "function C(): mixed { \$d = call('/x'); return <p>{\$d}</p>; }"
                => 'call() can only be used as [$data, $status, $error, $loading, $run] = call(...)',
            "function C(): mixed { return <button onClick={() => call('/x')}>x</button>; }"
                => 'call() can only be used as [$data, $status, $error, $loading, $run] = call(...)',
            "function C(): mixed { [] = call('/x'); return <p>x</p>; }"
                => 'call() needs at least one destructured variable',
            "function C(): mixed { [\$a, \$b, \$c, \$d, \$e, \$f, \$g, \$h, \$i] = call('/x'); return <p>{\$a}</p>; }"
                => 'call() returns at most 8 values: [$data, $status, $error, $loading, $run, $progress, $errorData, $code]',
            "function C(): mixed { ['k' => \$a] = call('/x'); return <p>{\$a}</p>; }"
                => 'call() destructuring expects variable names',
            "function C(): mixed { [\$a, \$a] = call('/x'); return <p>{\$a}</p>; }"
                => 'Duplicate variable $a in call() destructuring',
            "function C(): mixed { [\$a] = call(); return <p>{\$a}</p>; }"
                => 'call() requires a URL or callback as its first argument',
            "function C(): mixed { [\$a] = call(initial: 1); return <p>{\$a}</p>; }"
                => 'The first argument to call() must be a positional URL or callback',
            "function C(): mixed { [\$a] = call('/x', 'POST'); return <p>{\$a}</p>; }"
                => 'Additional arguments to call() must be named options',
            "function C(): mixed { [\$a] = call('/x', timeout: 5); return <p>{\$a}</p>; }"
                => "call() has no option 'timeout'",
            "function C(): mixed { [\$a] = call('/x', lazy:); return <p>{\$a}</p>; }"
                => "Option 'lazy:' in call() needs a value",
            "function C(): mixed { [\$a] = call(async () => 1); return <p>{\$a}</p>; }"
                => "'async' is not supported in Lyn",
            "function C(): mixed { [\$a] = call(() => 1, method: 'POST'); return <p>{\$a}</p>; }"
                => "Option 'method:' only applies when call() is given a URL string",
            "function C(): mixed { [\$a, \$b, \$c, \$d, \$run] = call('/x'); \$run = 1; return <p>{\$a}</p>; }"
                => '$run is a call() trigger and cannot be reassigned',
            "function C(): mixed { [\$a, \$b, \$c, \$d, \$run] = call('/x'); return <p>{\$run}</p>; }"
                => '$run is a call() trigger and can only be called in event handlers',
            "function C(): mixed { [\$a, \$b, \$c, \$d, \$run] = call('/x'); return <p>{\$run()}</p>; }"
                => '$run() can only be called in event handlers',
        ];
        foreach ($cases as $code => $expected) {
            Assert::throws(
                static fn () => Lyn::compileSource("<?php\n" . $code),
                $expected,
                $code,
            );
        }
    }

    private function testBrowserExecution(string $node): void
    {
        $app = new App($this->project([
            'ui/Pages/Layout.lyn' => <<<'PHP'
                <?php
                namespace Cl\Ui\Pages;
                function Layout(mixed $children = null): mixed
                {
                    return <div class="app"><main>{$children}</main></div>;
                }
                PHP,
            'ui/Pages/Index.lyn' => <<<'PHP'
                <?php
                namespace Cl\Ui\Pages;

                function save_note(string $text): array
                {
                    return ['saved' => $text];
                }

                function Index(): mixed
                {
                    $token = 'tok-123';
                    $q = state('init');

                    // 1. Auto-run GET URL on mount
                    [$users, $uStatus, $uErr, $uLoad, $reloadUsers, , , $uCode] = call(
                        'https://ext.test/users?q=' . urlencode($q),
                        initial: [],
                        headers: ['X-Token' => $token, 'X-Skip' => null],
                        credentials: 'include',
                    );

                    // 2. Lazy POST URL (default lazy for POST); the 7th value is what a failed response carries, the
                    // 8th the HTTP status of the last response
                    [$created, $cStatus, $cErr, $cLoad, $createPost, , $cErrData, $cCode] = call(
                        'https://ext.test/posts',
                        method: 'POST',
                        headers: ['X-Token' => $token],
                        body: ['default' => true],
                    );

                    // 3. Callback calling fetch() directly (Response auto-unwrapped)
                    [$custom, $fStatus, $fErr, $fLoad, $runCustom] = call(
                        () => fetch('https://ext.test/custom'),
                        lazy: true,
                    );

                    // 4. Callback calling browser Promise API (non-Response, supports slow race test)
                    [$clip, $clStatus, $clErr, $clLoad, $readClip] = call(
                        ($mode = 'fast') => navigator.clipboard.readText($mode),
                        lazy: true,
                    );

                    // 5. Callback calling a Lyn server function (lazy because 1 param, zero async/await)
                    [$saved, $sStatus, $sErr, $sLoad, $save, , $sErrData, $sCode] = call(
                        ($text) => save_note($text),
                    );

                    // 6. Slow endpoint for latest-wins race + unmount abort test
                    [$slow, $slStatus, $slErr, $slLoad, $loadSlow, , , $slCode] = call(
                        'https://ext.test/slow',
                        lazy: true,
                    );

                    // 7. A response that arrives after a newer one (its fetch ignores the abort): stale, so not shown
                    [$stale, , , , $loadStale, , , $staleCode] = call(
                        'https://ext.test/stale',
                        lazy: true,
                    );

                    $path = \Lyn\Page::path();

                    return <section onMount={() => {
                        window.__rootMounted = (window.__rootMounted || 0) + 1;
                        return fn () => { window.__rootUnmounted = (window.__rootUnmounted || 0) + 1; };
                    }}>
                        <p class="path">{$path}</p>
                        <p class="users">{$uStatus}|{$uLoad ? '1' : '0'}|{$uErr ?? ''}|{json_encode($users)}</p>
                        <p class="created">{$cStatus}|{$cLoad ? '1' : '0'}|{$cErr ?? ''}|{json_encode($created)}</p>
                        <p class="created-data">{json_encode($cErrData)}</p>
                        <p class="custom">{$fStatus}|{$fErr ?? ''}|{json_encode($custom)}</p>
                        <p class="clip">{$clStatus}|{$clErr ?? ''}|{$clip ?? ''}</p>
                        <p class="saved">{$sStatus}|{$sErr ?? ''}|{json_encode($saved)}</p>
                        <p class="slow">{$slStatus}|{$slLoad ? '1' : '0'}|{$slow ?? ''}</p>
                        <p class="saved-data">{json_encode($sErrData)}</p>
                        <p class="stale">{$stale ?? ''}</p>
                        <p class="codes">{$uCode}|{$cCode}|{$sCode}|{$slCode}|{$staleCode}</p>

                        <button class="reload" onClick={$reloadUsers}>reload</button>
                        <button class="load-text" onClick={() => $reloadUsers('https://ext.test/plain')}>plain</button>
                        <button class="load-204" onClick={() => $reloadUsers('https://ext.test/empty')}>204</button>
                        <button class="err-json" onClick={() => $reloadUsers('https://ext.test/err-json')}>ej</button>
                        <button class="err-msg" onClick={() => $reloadUsers('https://ext.test/err-msg')}>em</button>
                        <button class="err-badjson" onClick={() => $reloadUsers('https://ext.test/err-badjson')}>eb</button>
                        <button class="err-text" onClick={() => $reloadUsers('https://ext.test/err-text')}>et</button>
                        <button class="err-net" onClick={() => $reloadUsers('https://ext.test/err-net')}>en</button>

                        <button class="post-obj" onClick={() => $createPost(['title' => 'Hi'])}>post</button>
                        <button class="post-422" onClick={() => $createPost('https://ext.test/invalid', ['title' => ''])}>422</button>
                        <button class="post-errors" onClick={() => $createPost('https://ext.test/invalid-errors', ['title' => ''])}>errors</button>
                        <button class="post-raw" onClick={() => $createPost('https://ext.test/raw', 'raw-body')}>raw</button>
                        <button class="run-custom" onClick={$runCustom}>custom</button>
                        <button class="run-clip" onClick={$readClip}>clip</button>
                        <button class="run-clip-slow" onClick={() => $readClip('slow')}>cs</button>
                        <button class="run-nohdr" onClick={() => $reloadUsers('https://ext.test/nohdr')}>nh</button>
                        <button class="run-save" onClick={() => $save('hello')}>save</button>
                        <button class="slow-1" onClick={() => $loadSlow('https://ext.test/slow?v=1')}>s1</button>
                        <button class="slow-2" onClick={() => $loadSlow('https://ext.test/slow?v=2')}>s2</button>
                        <button class="run-save-invalid" onClick={() => $save('invalid')}>si</button>
                        <button class="run-save-denied" onClick={() => $save('denied')}>sd</button>
                        <button class="run-save-offline" onClick={() => $save('offline')}>so</button>
                        <button class="stale-1" onClick={() => $loadStale('https://ext.test/stale?v=1')}>st1</button>
                        <button class="stale-2" onClick={() => $loadStale('https://ext.test/stale?v=2')}>st2</button>
                    </section>;
                }
                PHP,
            'ui/Pages/Other.lyn' => <<<'PHP'
                <?php
                namespace Cl\Ui\Pages;
                function Other(): mixed { return <h1>Other</h1>; }
                PHP,
        ]));

        $pages = [];
        foreach (['/', '/other'] as $uri) {
            $res = $app->handle('GET', $uri);
            Assert::same(200, $res->status, "{$uri} renders: {$res->body}");
            $pages[$uri] = ['status' => $res->status, 'headers' => $res->headers, 'body' => $res->body];
        }

        // SSR rendered idle state without executing external fetches
        Assert::contains('idle', $pages['/']['body']);
        Assert::true(
            preg_match('/<p class="codes">(.*?)<\/p>/s', $pages['/']['body'], $codes) === 1
                && preg_replace('/<!--.*?-->/s', '', $codes[1]) === '0|0|0|0|0',
            'the server render gives 0 for each $code: ' . ($codes[1] ?? ''),
        );
        Assert::true(preg_match('/__lyn\.extend\(["\']call["\']/', $pages['/']['body']) === 1, 'call module bundled inline');

        $jsonPages = json_encode($pages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $browser = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-browser.js', JSON_UNESCAPED_SLASHES);
        $runtime = json_encode(BrowserRuntime::path(), JSON_UNESCAPED_SLASHES);

        $script = <<<JS
            'use strict';
            const assert = require('node:assert');
            const { installBrowser } = require({$browser});
            const pages = {$jsonPages};
            const b = installBrowser(pages, '/');
            console.error = () => {};

            const extReqs = [];
            let abortedCount = 0;
            const pageFetch = global.fetch;
            Object.defineProperty(global, 'navigator', {
              value: {
                clipboard: {
                  readText: (mode) => mode === 'slow'
                    ? new Promise((r) => setTimeout(() => r('stale-clip'), 40))
                    : Promise.resolve('pasted-value'),
                },
              },
              configurable: true,
            });
            global.fetch = (url, opts) => {
              const s = String(url);
              if (s === '/_lyn/rpc') {
                const body = JSON.parse(opts.body);
                const rpc = (status, payload) => Promise.resolve({
                  ok: status >= 200 && status < 300,
                  status,
                  headers: { get: () => 'application/json' },
                  text: async () => JSON.stringify(payload),
                });
                // A server function's failures: validate()'s 422, an RpcError's 403, and no answer at all
                if (body.args[0] === 'invalid') return rpc(422, { ok: false, error: 'Check the form', data: { errors: { text: ['Too short'] } } });
                if (body.args[0] === 'denied') return rpc(403, { ok: false, error: 'Forbidden' });
                if (body.args[0] === 'offline') return Promise.reject(new TypeError('Failed to fetch'));
                return rpc(200, { ok: true, result: { saved: body.args[0] } });
              }
              if (!s.startsWith('https://ext.test/')) {
                return pageFetch(url, opts);
              }
              extReqs.push({ url: s, opts });
              const mk = (status, body, ct) => ({
                ok: status >= 200 && status < 300,
                status,
                headers: { get: (k) => (k.toLowerCase() === 'content-type' ? ct : null) },
                text: async () => body,
              });
              if (s.includes('/users')) return Promise.resolve(mk(200, '["Ada","Linus"]', 'application/json'));
              if (s.endsWith('/plain')) return Promise.resolve(mk(200, 'hello plain', 'text/plain'));
              if (s.endsWith('/nohdr')) return Promise.resolve({ ok: true, status: 200, text: async () => 'no-headers' });
              if (s.endsWith('/empty')) return Promise.resolve(mk(204, '', ''));
              if (s.endsWith('/err-json')) return Promise.resolve(mk(401, '{"error":"Invalid token"}', 'application/json'));
              if (s.endsWith('/err-msg')) return Promise.resolve(mk(429, '{"message":"Rate limited"}', 'application/json'));
              if (s.endsWith('/err-badjson')) return Promise.resolve(mk(500, 'not-json', 'application/json'));
              if (s.endsWith('/err-text')) return Promise.resolve(mk(403, 'Forbidden text', 'text/plain'));
              if (s.endsWith('/err-net')) return Promise.reject('offline');
              if (s.endsWith('/posts')) return Promise.resolve(mk(201, JSON.stringify({ id: 9, got: JSON.parse(opts.body) }), 'application/json'));
              if (s.endsWith('/invalid')) return Promise.resolve(mk(422, '{"error":"Validation failed","data":{"errors":{"title":["The title field is required."]}}}', 'application/json'));
              if (s.endsWith('/invalid-errors')) return Promise.resolve(mk(422, '{"message":"Invalid","errors":{"title":["Required"]}}', 'application/json'));
              if (s.endsWith('/raw')) return Promise.resolve(mk(200, JSON.stringify({ raw: opts.body }), 'application/json'));
              if (s.endsWith('/custom')) return Promise.resolve(mk(200, '{"custom":true}', 'application/json'));
              if (s.includes('/stale')) {
                // Ignores the abort, so the first (slow) answer still arrives, after the second
                const first = s.includes('v=1');
                return new Promise((resolve) => setTimeout(() => resolve(first ? mk(202, 'stale', 'text/plain') : mk(200, 'fresh', 'text/plain')), first ? 40 : 5));
              }
              if (s.includes('/slow')) {
                const delay = s.includes('v=1') ? 60 : 5;
                return new Promise((resolve, reject) => {
                  const t = setTimeout(() => resolve(mk(200, s.includes('v=1') ? 'first' : 'second', 'text/plain')), delay);
                  if (opts && opts.signal) {
                    opts.signal.addEventListener('abort', () => {
                      abortedCount++;
                      clearTimeout(t);
                      const e = new Error('aborted');
                      e.name = 'AbortError';
                      reject(e);
                    });
                  }
                });
              }
              return Promise.resolve(mk(404, 'nope', 'text/plain'));
            };

            b.start({$runtime});
            const settle = (ms) => new Promise((r) => setTimeout(r, ms));
            const click = (sel) => b.$(sel).dispatchEvent({ type: 'click', button: 0 });
            const txt = (sel) => b.$(sel).textContent;

            (async () => {
              // 1. Auto-run GET on mount completed alongside root onMount + Page::path()
              await settle(25);
              assert.strictEqual(global.window.__rootMounted, 1, 'root onMount ran alongside call() and Page::path()');
              assert.strictEqual(txt('p[class="path"]'), '/', 'Page::path() hydrated cleanly');
              assert.strictEqual(txt('p[class="users"]'), 'success|0||["Ada","Linus"]');
              assert.strictEqual(extReqs[0].opts.headers['X-Token'], 'tok-123');
              assert.strictEqual(extReqs[0].opts.headers['X-Skip'], undefined);
              assert.strictEqual(extReqs[0].opts.credentials, 'include');
              // Lazy POST did NOT run on mount
              assert.strictEqual(txt('p[class="created"]'), 'idle|0||null');
              // \$code: the GET's 200; 0 for the calls that haven't run
              assert.strictEqual(txt('p[class="codes"]'), '200|0|0|0|0');
              const code = (i) => txt('p[class="codes"]').split('|')[i];

              // 2. Plain text & 204 responses via 1-arg URL override
              click('button[class="load-text"]');
              await settle(20);
              assert.strictEqual(txt('p[class="users"]'), 'success|0||"hello plain"');
              click('button[class="load-204"]');
              await settle(20);
              assert.strictEqual(txt('p[class="users"]'), 'success|0||null');
              assert.strictEqual(code(0), '204');

              // 3. Error branches: JSON error, JSON message, invalid JSON, text error, non-Error throw
              click('button[class="err-json"]');
              await settle(20);
              assert.strictEqual(txt('p[class="users"]'), 'error|0|Invalid token|null');
              assert.strictEqual(code(0), '401', "a failed response's status");
              click('button[class="err-msg"]');
              await settle(20);
              assert.strictEqual(txt('p[class="users"]'), 'error|0|Rate limited|null');
              click('button[class="err-badjson"]');
              await settle(20);
              assert.strictEqual(txt('p[class="users"]'), 'error|0|HTTP 500|null');
              assert.strictEqual(code(0), '500');
              click('button[class="err-text"]');
              await settle(20);
              assert.strictEqual(txt('p[class="users"]'), 'error|0|Forbidden text|null');
              click('button[class="err-net"]');
              await settle(20);
              assert.strictEqual(txt('p[class="users"]'), 'error|0|offline|null');
              assert.strictEqual(code(0), '0', 'a network error gives 0');

              // 4. POST with JSON body + 2-arg URL + raw string body
              click('button[class="post-obj"]');
              await settle(20);
              assert.strictEqual(txt('p[class="created"]'), 'success|0||{"id":9,"got":{"title":"Hi"}}');
              assert.strictEqual(code(1), '201', '201 Created, not only success');
              const postReq = extReqs.find((r) => r.url.endsWith('/posts'));
              assert.strictEqual(postReq.opts.headers['Content-Type'], 'application/json');
              click('button[class="post-raw"]');
              await settle(20);
              assert.strictEqual(txt('p[class="created"]'), 'success|0||{"raw":"raw-body"}');
              assert.strictEqual(txt('p[class="created-data"]'), 'null');
              assert.strictEqual(code(1), '200');

              // A failed response's data (a 422's errors per field) in the 7th value; reset by the next call
              click('button[class="post-422"]');
              await settle(20);
              assert.strictEqual(txt('p[class="created"]'), 'error|0|Validation failed|{"raw":"raw-body"}');
              assert.strictEqual(txt('p[class="created-data"]'), '{"errors":{"title":["The title field is required."]}}');
              assert.strictEqual(code(1), '422');
              click('button[class="post-errors"]');
              await settle(20);
              assert.strictEqual(txt('p[class="created-data"]'), '{"errors":{"title":["Required"]}}', 'or its "errors"');
              click('button[class="post-raw"]');
              await settle(20);
              assert.strictEqual(txt('p[class="created-data"]'), 'null', 'a call that succeeds clears it');

              // 5. Callbacks: fetch(), navigator.clipboard (plus non-abortable race), and Lyn server function
              click('button[class="run-custom"]');
              await settle(20);
              assert.strictEqual(txt('p[class="custom"]'), 'success||{"custom":true}');
              click('button[class="run-clip-slow"]');
              click('button[class="run-clip"]');
              await settle(60);
              assert.strictEqual(txt('p[class="clip"]'), 'success||pasted-value', 'stale non-abortable callback ignored');
              click('button[class="run-nohdr"]');
              await settle(20);
              assert.strictEqual(txt('p[class="users"]'), 'success|0||"no-headers"');
              click('button[class="run-save"]');
              await settle(20);
              assert.strictEqual(txt('p[class="saved"]'), 'success||{"saved":"hello"}');
              assert.strictEqual(code(2), '200', 'a server function that succeeded: 200');

              // A server function that fails: its RPC response's status, or 0 when the server can't be reached
              click('button[class="run-save-invalid"]');
              await settle(20);
              assert.strictEqual(txt('p[class="saved"]'), 'error|Check the form|{"saved":"hello"}');
              assert.strictEqual(txt('p[class="saved-data"]'), '{"errors":{"text":["Too short"]}}');
              assert.strictEqual(code(2), '422');
              click('button[class="run-save-denied"]');
              await settle(20);
              assert.strictEqual(txt('p[class="saved"]'), 'error|Forbidden|{"saved":"hello"}');
              assert.strictEqual(code(2), '403');
              click('button[class="run-save-offline"]');
              await settle(20);
              assert.ok(txt('p[class="saved"]').startsWith('error|Could not reach the server to call '), txt('p[class="saved"]'));
              assert.strictEqual(code(2), '0');
              click('button[class="run-save"]');
              await settle(20);
              assert.strictEqual(code(2), '200');

              // 6. Race protection (latest-wins aborts first slow request)
              click('button[class="slow-1"]');
              await settle(5);
              click('button[class="slow-2"]');
              await settle(80);
              assert.strictEqual(txt('p[class="slow"]'), 'success|0|second');
              assert.ok(abortedCount >= 1, 'stale in-flight request was aborted');
              assert.strictEqual(code(3), '200', 'the aborted request leaves the code alone');

              // A stale response (one that still arrives after a newer one) doesn't overwrite the code
              click('button[class="stale-1"]');
              await settle(2);
              click('button[class="stale-2"]');
              await settle(15);
              assert.strictEqual(txt('p[class="stale"]'), 'fresh');
              assert.strictEqual(code(4), '200');
              await settle(50);
              assert.strictEqual(txt('p[class="stale"]'), 'fresh', 'the stale 202 is ignored');
              assert.strictEqual(code(4), '200', "and so is its status");

              // 7. Unmount during SPA navigation aborts in-flight call() request and ignores later triggers
              const homeState = b.$('section').__peState;
              const beforeAbort = abortedCount;
              click('button[class="slow-1"]');
              await settle(5);
              assert.strictEqual(code(3), '0', 'a call that starts resets the code to 0');
              await window.__lyn.navigate('/other');
              await settle(25);
              assert.strictEqual(location.pathname, '/other');
              assert.strictEqual(global.window.__rootUnmounted, 1, 'root onMount cleanup ran alongside call() stop');
              assert.strictEqual(abortedCount, beforeAbort + 1, 'in-flight call aborted on unmount');
              assert.strictEqual(await homeState.__call(0), null, 'calling trigger after unmount is a no-op');
            })().catch((e) => { process.stderr.write((e && e.stack || String(e)) + '\\n'); process.exit(1); });
            JS;

        $file = $this->tempDir() . '/call_scenario.js';
        file_put_contents($file, $script);
        exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "CallTest browser failed:\n" . implode("\n", $out));
    }

    /** @param array<string, string> $files */
    private function project(array $files): Project
    {
        $dir = $this->tempDir();
        foreach ($files as $rel => $content) {
            $path = $dir . '/' . $rel;
            @mkdir(dirname($path), 0777, true);
            file_put_contents($path, $content);
        }
        return new Project([$dir . '/ui' => 'Cl\\Ui'], $dir . '/.lyn-cache', $dir, pages: $dir . '/ui/Pages', navigation: 'spa');
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_call_' . uniqid();
        @mkdir($dir, 0777, true);
        $this->dirs[] = $dir;
        return $dir;
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::rmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Dev\ErrorPage;
use Lyn\Dev\Hmr;
use Lyn\Http\App;
use Lyn\Http\Request;
use Lyn\Http\UploadedFile;
use Lyn\Lyn;
use Lyn\RateLimit;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;
use Lyn\Validation\ValidationError;
use Lyn\Validation\Validator;

/**
 * The server-side findings of the docs-only challenge of 2026-12-17 (feedback/doc-challenge-2026-12-17.md): DC-01
 * ($_SESSION in .lyn functions), DC-03 (integers past PHP_INT_MAX), DC-08 (notices in responses), DC-09 (why a
 * helper runs on the server), DC-10 (uploads over php.ini's limit), DC-16 (405 for GET), DC-17 (429 headers on
 * server functions), DC-06/DC-18 (JSON errors), DC-23 (#[Server]), DC-24 (EventSource without lyn-hmr), DC-25
 * (impossible dates), DC-26 (invalid UTF-8) and DC-28 (CLI). The browser-side ones are in BlocksTest, ParityTest,
 * NavigationTest and CoreRuntimeTest.
 */
final class DocChallengeTest
{
    private string $dir = '';

    /** @var array<string, mixed> */
    private array $server = [];

    private const FILES = [
        'lyn.json' => '{"sources": {"ui": "Dc\\\\Ui"}, "cache": ".lyn-cache", "pages": "ui/Pages"}',
        'ui/Pages/Index.lyn' => <<<'PHP'
            <?php
            namespace Dc\Ui\Pages;

            function bump(): int
            {
                $_SESSION['n'] = ($_SESSION['n'] ?? 0) + 1;
                return $_SESSION['n'];
            }

            function Index(): mixed
            {
                $n = state(0);
                return <button onClick={() => $n = bump()}>{$n}</button>;
            }
            PHP,
        'ui/Pages/Helpers.lyn' => <<<'PHP'
            <?php
            namespace Dc\Ui\Pages;

            function packed(array $a): string { return serialize($a); }

            function Helpers(): mixed
            {
                $a = state([1, 2]);
                return <p onClick={() => $a = [3]}>{packed($a)}</p>;
            }
            PHP,
        'ui/Api.lyn' => <<<'PHP'
            <?php
            namespace Dc\Ui;

            use Lyn\Http\Request;
            use Lyn\Route;

            #[Route('/api/csv', method: 'POST')]
            function csv(string $text): array { return ['lines' => count(explode("\n", $text))]; }

            #[Route('/api/qs')]
            function qs(Request $req, string $single = ''): array { return ['single' => $single]; }

            #[Route('/api/id', method: 'POST')]
            function id(int $i): array { return ['i' => $i]; }

            #[Route('/api/json', method: 'POST')]
            function deep(array $data): array { return ['ok' => true]; }
            PHP,
    ];

    public function run(): void
    {
        $this->dir = sys_get_temp_dir() . '/lyn_dc_' . bin2hex(random_bytes(4));
        $this->server = $_SERVER;
        Session::reset();
        Session::useMemory(true);
        Auth::reset();
        RateLimiter::reset();
        ServerRegistry::reset();
        try {
            foreach (self::FILES as $path => $content) {
                if (!is_dir(dirname("{$this->dir}/{$path}"))) {
                    mkdir(dirname("{$this->dir}/{$path}"), 0777, true);
                }
                file_put_contents("{$this->dir}/{$path}", $content);
            }
            $this->postOnlyEndpointAnswersGetWith405();
            $this->serverFunction429HasTheHeaders();
            $this->jsonErrorsSayWhatIsWrong();
            $this->outOfRangeIntsSaySo();
            $this->invalidUtf8IsA400();
            $this->uploadsOverPhpsLimitSayTooLarge();
            $this->datesMustExist();
            $this->noticesGoToTheTerminal();
            $this->eventSourceWithoutLynHmrPolls();
            $this->serverAttributeIsACompileError();
            $this->cliVersionAndList();
            $this->sessionWorksInLynFunctions();
            $this->deepNestingFailsOneRender();
        } finally {
            $_SERVER = $this->server;
            Session::reset();
            Auth::reset();
            RateLimiter::reset();
            ServerRegistry::reset();
            self::rmDir($this->dir);
        }
    }

    private function app(): App
    {
        return App::fromConfig($this->dir . '/lyn.json');
    }

    /** DC-16: a GET on a URL only other methods answer (and no page has) is a 405 with Allow, as other methods get */
    private function postOnlyEndpointAnswersGetWith405(): void
    {
        $res = $this->app()->handle('GET', '/api/csv');
        Assert::same(405, $res->status, $res->body);
        Assert::same('POST', $res->headers['Allow'] ?? null);
        Assert::same(404, $this->app()->handle('GET', '/api/nothing')->status, 'a URL nothing answers is still a 404');
        Assert::same(200, $this->app()->handle('GET', '/')->status, 'pages are still found');
    }

    /** DC-17: #[RateLimit] on a server function answers 429 with Retry-After and X-RateLimit-*, as endpoints do */
    private function serverFunction429HasTheHeaders(): void
    {
        RateLimiter::reset();
        ServerRegistry::register('dc_limited', #[RateLimit(max: 1, decaySeconds: 60)] static fn (int $i): int => $i);
        $call = fn () => $this->app()->handle('POST', '/_lyn/rpc', ['content-type' => 'application/json', 'x-lyn-rpc' => '1'],
            '{"fn":"dc_limited","args":[1]}');
        Assert::same(200, $call()->status);
        $res = $call();
        Assert::same(429, $res->status, $res->body);
        Assert::true(((int) ($res->headers['Retry-After'] ?? 0)) > 0, 'Retry-After: ' . json_encode($res->headers));
        Assert::same('1', $res->headers['X-RateLimit-Limit'] ?? null);
        Assert::same('0', $res->headers['X-RateLimit-Remaining'] ?? null);
        Assert::true((json_decode($res->body, true)['data']['retryAfter'] ?? 0) > 0, 'the body keeps retryAfter');
        Assert::same(['a' => 1], (new RpcError('x', 400, null, null, ['a' => 1]))->headers, 'RpcError carries headers');
    }

    /** DC-18 and DC-06: a body too deep, or with half a surrogate pair, is a 400 that says so; Request::json() too */
    private function jsonErrorsSayWhatIsWrong(): void
    {
        $deep = str_repeat('[', 70) . '1' . str_repeat(']', 70);
        $json = ['content-type' => 'application/json'];
        $res = $this->app()->handle('POST', '/api/json', $json, '{"data":' . $deep . '}');
        Assert::same(400, $res->status);
        Assert::same(['error' => 'Invalid JSON in request body: it nests deeper than 64 levels'], json_decode($res->body, true));
        $ok = $this->app()->handle('POST', '/api/json', $json, '{"data":' . str_repeat('[', 62) . '1' . str_repeat(']', 62) . '}');
        Assert::same(200, $ok->status, '63 levels are fine: ' . $ok->body);

        $rpc = $this->app()->handle('POST', '/_lyn/rpc', ['content-type' => 'application/json', 'x-lyn-rpc' => '1'],
            '{"fn":"dc_limited","args":["\ud83d"]}');
        Assert::same(400, $rpc->status);
        Assert::same('Invalid JSON in request body: a string holds half of a UTF-16 surrogate pair (\ud800-\udfff) on its own',
            json_decode($rpc->body, true)['error'] ?? null);
        $rpc = $this->app()->handle('POST', '/_lyn/rpc', ['content-type' => 'application/json', 'x-lyn-rpc' => '1'], '{"fn":');
        Assert::same(['ok' => false, 'error' => 'Invalid JSON in request body'], json_decode($rpc->body, true));

        // Request::json() was null for any of these, as for an empty body: now it's the same 400 as the above
        $request = static fn (string $body): Request => new Request('POST', '/x', [], $json, $body);
        Assert::same(null, $request('')->json(), 'an empty body is null');
        Assert::same(['a' => 1], $request('{"a":1}')->json());
        Assert::throws(static fn () => $request('{"a":')->json(), 'Invalid JSON in request body');
        Assert::throws(static fn () => $request($deep)->json(), 'nests deeper than 64 levels');
        try {
            $request('nope')->json();
        } catch (RpcError $e) {
            Assert::same(400, $e->status);
        }
    }

    /** DC-03: JSON integers past PHP_INT_MAX are never rounded, and the 400 says they're out of range */
    private function outOfRangeIntsSaySo(): void
    {
        $res = $this->app()->handle('POST', '/api/id', ['content-type' => 'application/json'], '{"i":99999999999999999999}');
        Assert::same(400, $res->status);
        Assert::same("POST /api/id: argument #1 (\$i) must be of type int, the number 99999999999999999999 given, which is outside an int's range ("
            . PHP_INT_MIN . ' to ' . PHP_INT_MAX . ')', json_decode($res->body, true)['error'] ?? null);
        $res = $this->app()->handle('POST', '/api/id', ['content-type' => 'application/json'], '{"i":9007199254740993}');
        Assert::same(['i' => 9007199254740993], json_decode($res->body, true), 'past 2^53 is exact on the server');
    }

    /** DC-26: text that isn't UTF-8 in a query parameter or form field is a 400 naming it, not a 500 */
    private function invalidUtf8IsA400(): void
    {
        $res = $this->app()->handle('GET', '/api/qs?single=%C0%AF');
        Assert::same(400, $res->status, $res->body);
        Assert::same(['error' => "Query parameter 'single' is not valid UTF-8"], json_decode($res->body, true));
        $res = $this->app()->handle('POST', '/api/csv', ['content-type' => 'application/x-www-form-urlencoded'], 'text=%FFx');
        Assert::same(400, $res->status, $res->body);
        Assert::same(['error' => "Form field 'text' is not valid UTF-8"], json_decode($res->body, true));
        Assert::same(['single' => 'é'], json_decode($this->app()->handle('GET', '/api/qs?single=%C3%A9')->body, true));
    }

    /** DC-10: a file PHP dropped as larger than upload_max_filesize is reported as too large */
    private function uploadsOverPhpsLimitSayTooLarge(): void
    {
        $message = static function (int $error, int $maxBytes): string {
            try {
                (new UploadedFile('a.png', '', 'image/png', 0, $error))->validate(maxBytes: $maxBytes);
            } catch (ValidationError $e) {
                return $e->errors['file'][0];
            }
            return 'valid';
        };
        $ini = (string) ini_get('upload_max_filesize');
        Assert::same("File exceeds the server's maximum upload size ({$ini}, upload_max_filesize in php.ini).",
            $message(UPLOAD_ERR_INI_SIZE, PHP_INT_MAX));
        Assert::same('File exceeds maximum allowed size of 0.5 MB.', $message(UPLOAD_ERR_INI_SIZE, 524_288), 'a smaller maxBytes is the limit');
        Assert::same('File exceeds maximum allowed size of 0.5 MB.', $message(UPLOAD_ERR_FORM_SIZE, 524_288));
        Assert::same('The file was only partly uploaded. Please try again.', $message(UPLOAD_ERR_PARTIAL, 524_288));
        Assert::same('The uploaded file is invalid or incomplete.', $message(UPLOAD_ERR_NO_FILE, 524_288));
    }

    /** DC-25: 'date' refuses a date that doesn't exist, which strtotime() would move to the next month */
    private function datesMustExist(): void
    {
        Assert::same(['d' => '2026-02-28'], Validator::validate(['d' => '2026-02-28'], ['d' => 'date']));
        Assert::same(['d' => 'next monday'], Validator::validate(['d' => 'next monday'], ['d' => 'date']));
        Assert::throws(static fn () => Validator::validate(['d' => '2026-02-30'], ['d' => 'date']), 'must be a valid date');
        Assert::throws(static fn () => Validator::validate(['d' => '2026-13-01'], ['d' => 'date']), 'must be a valid date');
    }

    /** DC-08: in development, notices go to the terminal with the .lyn file, not into the response */
    private function noticesGoToTheTerminal(): void
    {
        $display = ini_get('display_errors');
        $lines = [];
        ErrorPage::logNotices(static fn (string $file): ?string => $file === __FILE__ ? 'ui/Lib/cases.lyn' : null,
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            });
        try {
            ob_start();
            $line = __LINE__ + 1;
            trigger_error('Implicit conversion from float 7.5 to int loses precision', E_USER_DEPRECATED);
            @trigger_error('silenced', E_USER_WARNING);
            $printed = (string) ob_get_clean();
            Assert::same('', $printed, 'nothing goes into the response');
            Assert::same(["[lyn] PHP Deprecated: Implicit conversion from float 7.5 to int loses precision in ui/Lib/cases.lyn:{$line}\n"], $lines);
            Assert::same('0', (string) ini_get('display_errors'));
        } finally {
            restore_error_handler();
            ini_set('display_errors', (string) $display);
        }
    }

    /** DC-24: an EventSource that reaches PHP (no lyn-hmr) gets an event-stream telling it to poll, not JSON */
    private function eventSourceWithoutLynHmrPolls(): void
    {
        $hmr = new Hmr($this->dir);
        $stream = $hmr->response('text/event-stream');
        Assert::same(200, $stream->status);
        Assert::same('text/event-stream; charset=utf-8', $stream->headers['Content-Type']);
        Assert::matches('/^retry: \d+\nevent: poll\ndata: \{"code":"[^"]*","css":"[^"]*"\}\n\n$/', $stream->body);
        $json = $hmr->response('*/*');
        Assert::same('application/json; charset=utf-8', $json->headers['Content-Type'], 'polling still gets JSON');
        Assert::same(json_decode($json->body, true), json_decode(substr(explode("\ndata: ", $stream->body)[1], 0, -2), true));
    }

    /** DC-23: #[Server] (old docs) is a compile error, not an attribute PHP ignores without a word */
    private function serverAttributeIsACompileError(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_dcs_' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/s.lyn", "<?php\n#[Server]\nfunction list_x(): array { return []; }\nfunction DcS(): mixed { return <p>x</p>; }\n");
        try {
            [$code, $out] = self::lyn('check', "{$dir}/s.lyn");
        } finally {
            self::rmDir($dir);
        }
        Assert::same(1, $code);
        Assert::contains('s.lyn:2:', $out);
        Assert::contains('#[Server] is not an attribute of Lyn', $out);
    }

    /** DC-28 and DC-09: lyn version, lyn list without Request parameters, and why a helper runs on the server */
    private function cliVersionAndList(): void
    {
        [$code, $out] = self::lyn('--version');
        Assert::same(0, $code);
        Assert::matches('/^Lyn PHP v?\d+\.\d+\.\d+/', $out);
        Assert::same([0, $out], self::lyn('version'));
        [, $help] = self::lyn('help');
        Assert::contains('lyn new <directory> [--minimal|--api|--saas]', $help);

        [$code, $out] = self::lyn('list', $this->dir);
        Assert::same(0, $code, $out);
        Assert::matches('~GET\s+/api/qs\s+Dc\\\\Ui\\\\qs\(\)\s+\?single\n~', $out, 'the Request parameter is not a query parameter');
        Assert::matches("~Dc\\\\Ui\\\\Pages\\\\packed\\(\\)  ui/Pages/Helpers.lyn:\\d+\n(?:      called from .*\n)*      on the server, as the browser can't run it: PHP's serialize\\(\\) is not available in the browser\\.\n~", $out);
    }

    /**
     * DC-01: under php -S (a new PHP request for each call), a .lyn function that writes $_SESSION keeps what it
     * wrote: the compiler starts the session in a function that uses $_SESSION, as nothing else did.
     */
    private function sessionWorksInLynFunctions(): void
    {
        $compiled = (string) file_get_contents((string) (glob($this->dir . '/.lyn-cache/compiled/*Index*.php') ?: [''])[0]);
        Assert::contains('{ \Lyn\Auth\Session::start();', $compiled, 'the session starts where $_SESSION is used');
        Assert::notContains('function Index(): mixed { \Lyn\Auth\Session::start();', $compiled, 'not in functions without it');

        file_put_contents($this->dir . '/public.php', "<?php\nrequire " . var_export(dirname(__DIR__) . '/src/Autoloader.php', true)
            . ";\n\\Lyn\\Autoloader::register();\n\\Lyn\\Http\\App::fromConfig(" . var_export($this->dir . '/lyn.json', true) . ")->run();\n");
        $port = self::freePort();
        $server = proc_open(
            [Assert::php(), '-S', "127.0.0.1:{$port}", $this->dir . '/public.php'],
            [1 => ['file', Os::NOTHING, 'w'], 2 => ['file', Os::NOTHING, 'w']],
            $pipes,
        );
        try {
            Assert::true(self::waitFor("127.0.0.1:{$port}"), 'php -S starts');
            $cookie = '';
            $results = [];
            for ($i = 0; $i < 3; $i++) {
                $context = stream_context_create(['http' => [
                    'method' => 'POST', 'ignore_errors' => true, 'timeout' => 60,
                    'header' => "Content-Type: application/json\r\nX-Lyn-Rpc: 1" . ($cookie !== '' ? "\r\nCookie: {$cookie}" : ''),
                    'content' => '{"fn":"Dc\\\\Ui\\\\Pages\\\\bump","args":[]}',
                ]]);
                $body = (string) @file_get_contents("http://127.0.0.1:{$port}/_lyn/rpc", false, $context);
                foreach ($http_response_header ?? [] as $line) {
                    if (preg_match('/^set-cookie:\s*([^;]+)/i', $line, $m) === 1) {
                        $cookie = $m[1];
                    }
                }
                $results[] = json_decode($body, true)['result'] ?? $body;
            }
            Assert::same([1, 2, 3], $results, 'each call sees what the one before it wrote');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** Cross-port decision 7: components nested past MAX_DEPTH fail that render with a clear error, not the process */
    private function deepNestingFailsOneRender(): void
    {
        ComponentRegistry::reset();
        // How values render as text (DC-21, docs/components.md#text-value)
        eval(substr(Lyn::compileSource("<?php\nfunction DcText(): mixed { return <p>{'<b>'}|{0.1 + 0.2}|{-0.0}|{1.5e25}|{null}|{true}|{false}|{[1, 2]}</p>; }\n")->phpCode, 5));
        Assert::same('<p>&lt;b&gt;|0.3|-0|1.5E+25||||12</p>', (string) ComponentRegistry::render('DcText'));
        eval(substr(Lyn::compileSource("<?php\nfunction DcDeep(int \$d): mixed { return <i>{\$d > 0 ? <DcDeep d={\$d - 1} /> : 'leaf'}</i>; }\n")->phpCode, 5));
        $max = ComponentRegistry::MAX_DEPTH;
        Assert::same(str_repeat('<i>', $max) . 'leaf' . str_repeat('</i>', $max),
            (string) ComponentRegistry::render('DcDeep', ['d' => $max - 1]), "{$max} levels render");
        Assert::throws(static fn () => ComponentRegistry::render('DcDeep', ['d' => $max]),
            "<DcDeep> is nested more than {$max} components deep");
        Assert::same('<i>leaf</i>', (string) ComponentRegistry::render('DcDeep', ['d' => 0]), 'and the next render works');
        ComponentRegistry::reset();
    }

    /**
     * Runs bin/lyn in a PHP process of its own.
     *
     * @return array{0: int, 1: string} exit code, standard output and error
     */
    private static function lyn(string ...$args): array
    {
        $proc = proc_open([Assert::php(), dirname(__DIR__) . '/bin/lyn', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $out . $err];
    }

    /** A free port of 9200-9209 (the ports these tests may use), else one the system picks. */
    private static function freePort(): int
    {
        for ($port = 9200; $port <= 9209; $port++) {
            $socket = @stream_socket_server("tcp://127.0.0.1:{$port}");
            if ($socket !== false) {
                fclose($socket);
                return $port;
            }
        }
        return \Lyn\Dev\HmrBinary::freePort();
    }

    private static function waitFor(string $address): bool
    {
        for ($i = 0; $i < 200; $i++) {
            $socket = @stream_socket_client("tcp://{$address}", $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return true;
            }
            usleep(50_000);
        }
        return false;
    }

    private static function rmDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}

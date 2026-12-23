<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\Application;
use Lyn\Config\Env;
use Lyn\Dev\ErrorPage;
use Lyn\Dev\HmrBinary;
use Lyn\Dev\Mask;
use Lyn\Http\App;
use Lyn\Http\Request;
use Lyn\Project;
use ReflectionMethod;
use RuntimeException;

/**
 * What an error tells (its message, class, place, code, SQL, headers) reaches only a visitor at the developer's own
 * computer, from every part of a development server that could tell it, and never with a password. The terminal always
 * has it. The servers here run the routers of `lyn serve`.
 */
final class ErrorDetailsTest
{
    /** What none of the answers to somebody else may contain */
    private const DETAILS = ['no route to', 'RuntimeException', 'the-source-line', 'Index.lyn', 'Boom.lyn', 'Broken.lyn', 'fail.lyn', '.php', 'app.lyn'];

    private const PASSWORD = 'S3cr-et@1';

    private string $dir;

    public function run(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/lyn_details_' . bin2hex(random_bytes(6));
        $fail = 'throw new \RuntimeException("no route to mysql://app:" . strrev("1@te-rc3S") . "@db.example/shop"); // the-source-line';
        foreach ([
            'app/ui/pages/Index.lyn' => <<<PHP
                <?php
                namespace Ed\\Ui\\Pages;
                function save(): int { {$fail}
                }
                function Index(): mixed { \$n = state(0); return <main><button onClick={() => \$n = save()}>{\$n}</button></main>; }
                PHP,
            'app/ui/pages/Boom.lyn' => <<<PHP
                <?php
                namespace Ed\\Ui\\Pages;
                function Boom(): mixed {
                    {$fail}
                    return <p>never</p>;
                }
                PHP,
            'broken/ui/pages/Broken.lyn' => <<<'PHP'
                <?php
                namespace EdBroken\Ui\Pages;
                function Broken(): mixed { return <main><p>no route to</main>; }
                PHP,
            'app/ui/api/fail.lyn' => <<<PHP
                <?php
                namespace Ed\\Ui\\Api;
                use Lyn\\Route;
                #[Route('/api/fail')]
                function fail(): array { {$fail}
                }
                #[Route('/api/gone')]
                function gone(): array { throw new \\Lyn\\Runtime\\RpcError('It is sold out', 409); }
                PHP,
            'one/app.lyn' => <<<PHP
                <?php
                namespace EdOne;
                function save(): int { {$fail}
                }
                function Fine(): mixed { \$n = state(0); return <main><button onClick={() => \$n = save()}>{\$n}</button></main>; }
                function Bad(): mixed { {$fail}
                    return <p>never</p>; }
                PHP,
        ] as $path => $source) {
            @mkdir(dirname("{$this->dir}/{$path}"), 0777, true);
            file_put_contents("{$this->dir}/{$path}", $source);
        }
        $server = $_SERVER;
        try {
            $this->testServers();
            $this->testApp();
            $this->testErrorPage();
            $this->testMask();
        } finally {
            $_SERVER = $server;
            \Lyn\Runtime\ServerRegistry::reset();
            \Lyn\Runtime\ComponentRegistry::debug(false);
            Env::reset();
            self::remove($this->dir);
        }
    }

    private function testServers(): void
    {
        $cli = new Application();
        $root = dirname(__DIR__);
        $pages = function (bool $hot, string $app = 'app', string $namespace = 'Ed\Ui') use ($cli, $root): string {
            [$ui, $cache, $base] = array_map(fn (string $dir): string => var_export("{$this->dir}/{$dir}", true), ["{$app}/ui", "cache-{$app}", $app]);
            $project = "new \\Lyn\\Project([{$ui} => " . var_export($namespace, true) . "], {$cache}, {$base})";
            return (new ReflectionMethod($cli, 'pagesRouter'))->invoke($cli, $root, $project, null, $hot);
        };
        $one = fn (string $component): string => (new ReflectionMethod($cli, 'componentRouter'))->invoke($cli, $root, var_export("{$this->dir}/one/app.lyn", true), 'EdOne\\' . $component, 'One', true);
        // Compiled files behind a link, as in a storage folder that releases share, or below macOS's /var: PHP names them by their
        // real path (the servers behind lyn-hmr have their temp folder behind one too)
        foreach (['cache-app', 'tmp'] as $link) {
            mkdir("{$this->dir}/real {$link}", 0700);
            if (!@symlink("{$this->dir}/real {$link}", "{$this->dir}/{$link}")) {
                mkdir("{$this->dir}/{$link}", 0700);
            }
        }
        $servers = [];
        try {
            foreach (['hot' => $pages(true), 'cold' => $pages(false), 'hot-broken' => $pages(true, 'broken', 'EdBroken\Ui'),
                'fine' => $one('Fine'), 'bad' => $one('Bad')] as $name => $router) {
                file_put_contents("{$this->dir}/{$name}.php", $router);
                foreach ([false, true] as $proxied) { // (behind lyn-hmr, a visitor's address is the one it forwards)
                    $servers[$name . ($proxied ? '+hmr' : '')] = $this->serve("{$this->dir}/{$name}.php", $proxied);
                }
            }
            $save = ['method' => 'POST', 'content' => '{"fn":"Ed\\\\Ui\\\\Pages\\\\save","args":[]}', 'headers' => ['Content-Type: application/json', 'X-Lyn-Rpc: 1']];
            $saveOne = ['content' => '{"fn":"EdOne\\\\save","args":[]}'] + $save;
            $json = ['headers' => ['Accept: application/json']];

            // [server, URL, request, what the developer reads, what everybody else reads]
            foreach ([
                ['hot', '/boom', [], ['no route to mysql://' . Mask::TEXT . '@db.example/shop', 'RuntimeException', 'the-source-line', 'Boom.lyn:4', 'function Boom(): mixed'], 'Something went wrong'],
                ['hot', '/boom', $json, ['no route to', 'RuntimeException', 'Boom.lyn'], '{"error":"Internal Server Error"}'],
                ['hot-broken', '/broken', [], ['Compile error: ', 'Broken.lyn'], 'Something went wrong'],
                ['hot', '/_lyn/rpc', $save, ['no route to', 'RuntimeException', 'Index.lyn:3'], 'save() failed'],
                ['hot', '/api/fail', [], ['no route to', 'RuntimeException', 'fail.lyn:5'], 'Internal Server Error'],
                ['cold', '/boom', [], ['no route to', 'RuntimeException', 'Boom.lyn:4'], 'Something went wrong'],
                ['cold', '/_lyn/rpc', $save, ['no route to', 'RuntimeException'], 'save() failed'],
                ['bad', '/', [], ['no route to', 'RuntimeException', 'app.lyn'], 'Something went wrong'],
                ['fine', '/_lyn/rpc', $saveOne, ['no route to', 'RuntimeException'], 'save() failed'],
            ] as [$name, $url, $request, $details, $plain]) {
                $at = "{$name} {$url} " . ($request['headers'][0] ?? '');
                foreach ([$servers[$name], $servers["{$name}+hmr"]] as $server) {
                    [$status, $body] = self::ask($server, $url, $request);
                    Assert::same(500, $status, "{$at}: {$body}");
                    foreach ($details as $detail) {
                        Assert::contains($detail, $body, $at);
                    }
                    Assert::notContains(self::PASSWORD, $body, $at);
                }
                foreach ([
                    'through a tunnel' => [$servers[$name], 'X-Forwarded-For: 192.0.2.7'],
                    'through another' => [$servers[$name], 'CF-Connecting-IP: 192.0.2.7'],
                    'on the network' => [$servers["{$name}+hmr"], 'X-Forwarded-For: 192.0.2.7'],
                ] as $who => [$server, $header]) {
                    [$status, $body] = self::ask($server, $url, ['headers' => [...$request['headers'] ?? [], $header]] + $request);
                    Assert::same(500, $status, "{$at} {$who}: {$body}");
                    Assert::contains($plain, $body, "{$at} {$who}");
                    foreach ([...self::DETAILS, self::PASSWORD] as $detail) {
                        Assert::notContains($detail, $body, "{$at} {$who}");
                    }
                    if ($plain === 'Something went wrong') {
                        Assert::contains('in the terminal of the development server', $body, "{$at} {$who}");
                    }
                }
                Assert::contains(str_contains($url, 'broken') ? 'Broken.lyn' : 'no route to', (string) file_get_contents($servers["{$name}+hmr"][2]), "{$at}: in the terminal");
            }

            // An error made for the visitor is the same for everybody
            foreach ([[], ['headers' => ['X-Forwarded-For: 192.0.2.7']]] as $request) {
                [$status, $body] = self::ask($servers['hot'], '/api/gone', $request);
                Assert::same(409, $status);
                Assert::contains('It is sold out', $body);
            }

            // Source maps carry the .lyn file, the server's code in it included
            foreach (['hot' => 'Index.lyn', 'fine' => 'app.lyn'] as $name => $file) {
                [$status, $body] = self::ask($servers[$name], '/');
                Assert::same(200, $status, $body);
                Assert::contains('sourceMappingURL=', $body, $name);
                [$status, $body] = self::ask($servers[$name], '/', ['headers' => ['X-Forwarded-For: 192.0.2.7']]);
                Assert::same(200, $status, $body);
                Assert::contains('<button', $body, 'the page itself works');
                foreach (['sourceMappingURL', 'sourceURL', $file, 'the-source-line'] as $detail) {
                    Assert::notContains($detail, $body, $name);
                }
            }
        } finally {
            foreach ($servers as [$process]) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    /** App itself, without lyn serve: an entry file of the developer's own with hot(). */
    private function testApp(): void
    {
        $app = (new App(new Project(["{$this->dir}/app/ui" => 'Ed\Ui'], "{$this->dir}/cache-app", "{$this->dir}/app")))->hot();
        $show = static function (string $peer, array $headers = []) use ($app): string {
            $_SERVER['REMOTE_ADDR'] = $peer;
            $response = self::quietly(static fn () => $app->handle('GET', '/boom', $headers));
            Assert::same(500, $response->status);
            return $response->body;
        };
        foreach (['127.0.0.1', '::1', '::ffff:127.0.0.1'] as $peer) {
            Assert::contains('the-source-line', $show($peer), $peer);
        }
        foreach (['192.0.2.7', '', '10.0.0.4', '2001:db8::1'] as $peer) {
            Assert::contains('Something went wrong', $show($peer), $peer);
        }
        Assert::contains('Something went wrong', $show('192.0.2.7', ['x-forwarded-for' => '127.0.0.1']), 'nobody can claim to be local');

        // A proxy the app trusts gives the visitor's address to the app. Here the address that connected counts too
        Request::trustProxies(['192.0.2.7']);
        try {
            Assert::contains('Something went wrong', $show('192.0.2.7', ['x-forwarded-for' => '127.0.0.1']));
        } finally {
            Request::trustProxies([]);
        }

        // run(): a page that doesn't compile
        $app = (new App(new Project(["{$this->dir}/broken/ui" => 'EdBroken\Ui'], "{$this->dir}/cache-broken", "{$this->dir}/broken")))->hot();
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/broken', 'REMOTE_ADDR' => '127.0.0.1'] + $_SERVER;
        Assert::throws(static fn () => self::quietly(static fn () => $app->run()), 'Broken.lyn', 'for the developer PHP or the router shows it');
        $_SERVER['REMOTE_ADDR'] = '192.0.2.7';
        ob_start();
        try {
            self::quietly(static fn () => $app->run());
        } finally {
            $body = (string) ob_get_clean();
            http_response_code(200);
        }
        Assert::contains('Something went wrong', $body);
        Assert::notContains('Broken.lyn', $body);
    }

    /** What the developer's own page leaves out. */
    private function testErrorPage(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        Env::reset();
        file_put_contents("{$this->dir}/.env", "MAIL_PASSWORD=hunter2-mail\n");
        Env::load("{$this->dir}/.env");
        $request = new Request('GET', '/reset?token=url-secret&page=2', ['token' => 'url-secret'], [
            'Cookie' => 'c-secret', 'Set-Cookie' => 's-secret', 'Authorization' => 'Bearer a-secret', 'Proxy-Authorization' => 'Basic p-secret',
            'X-CSRF-Token' => 't-secret', 'X-Api-Key' => 'k-secret', 'Referer' => 'https://app.example/reset?token=r-secret&page=1', 'User-Agent' => 'LynTest/1.0',
        ]);
        $query = ['connection' => 'default', 'bindings' => [], 'durationMs' => 0.1, 'rows' => 0, 'time' => 0.0];
        $project = new Project(["{$this->dir}/app/ui" => 'Ed\Ui'], "{$this->dir}/cache-app", "{$this->dir}/app");
        $page = self::quietly(static fn () => ErrorPage::render(new RuntimeException('login with hunter2-mail failed'), $project, $request,
            [['sql' => "ALTER USER shop SET password = 'q-secret'"] + $query]))->body;
        foreach (['c-secret', 's-secret', 'a-secret', 'p-secret', 't-secret', 'k-secret', 'r-secret', 'url-secret', 'hunter2-mail', 'q-secret'] as $secret) {
            Assert::notContains($secret === 'hunter2-mail' || $secret === 'q-secret' ? "{$secret} failed" : $secret, preg_replace('#<h2>Source</h2>.*?</div>\s*</div>\s*</div>#s', '', $page) ?? '', $secret);
        }
        Assert::contains('login with ' . Mask::TEXT . ' failed', $page);
        Assert::contains('ALTER USER shop SET password = ' . Mask::TEXT, $page);
        Assert::contains('GET /reset?token=' . Mask::TEXT . '&amp;page=2', $page);
        Assert::contains('LynTest/1.0', $page, 'other headers stay');
    }

    private function testMask(): void
    {
        foreach (['cookie', 'Set-Cookie', 'AUTHORIZATION', 'Proxy-Authorization', 'x-csrf-token', 'X-Api-Key', 'X-Client-Secret'] as $name) {
            Assert::same(Mask::TEXT, Mask::header($name, 'v'), $name);
        }
        Assert::same('text/html', Mask::header('Accept', 'text/html'));
        Assert::same('/a?page=1#token=x', Mask::url('/a?page=1#token=x'), 'only a query');
        Assert::same('/a?api_key=' . Mask::TEXT . '&x=1&reset%5Ftoken=' . Mask::TEXT, Mask::url('/a?api_key=1&x=1&reset%5Ftoken=2'));
        Assert::same('/a?token=&b', Mask::url('/a?token=&b'), 'nothing to hide');
        // An address in an address
        foreach (['/x?token=abc', '%2Fx%3Ftoken%3Dabc', '%252Fx%253Fa%253D1%2526token%253Dabc', '/x?a=1%26token=abc'] as $next) {
            Assert::same('/login?next=' . Mask::TEXT . '&b=2', Mask::url("/login?next={$next}&b=2"), $next);
        }
        foreach (['/x?page=2', '%2Fx%3Fpage%3D2', '100%25', 'a%', '%2Ftoken%3Dabc', '/x?token='] as $next) {
            Assert::same("/login?next={$next}&b=2", Mask::url("/login?next={$next}&b=2"), $next);
        }
    }

    /** Runs $work without its log lines among the tests' own. */
    private static function quietly(callable $work): mixed
    {
        $log = ini_set('error_log', '/dev/null');
        try {
            return $work();
        } finally {
            ini_set('error_log', (string) $log);
        }
    }

    /** @return array{0: resource, 1: int, 2: string} the server, its port, and what it wrote to its terminal */
    private function serve(string $router, bool $proxied): array
    {
        $port = HmrBinary::freePort();
        $log = $router . ($proxied ? '.hmr' : '') . '.log';
        $server = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", $router], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, null,
            [HmrBinary::PROXY_ENV => $proxied ? '1' : '0'] + ($proxied ? ['TMPDIR' => "{$this->dir}/tmp"] : []) + getenv());
        Assert::true(is_resource($server));
        for ($i = 0; $i < 200; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $no, $error, 0.1);
            if ($socket !== false) {
                fclose($socket);
                return [$server, $port, $log];
            }
            usleep(50_000);
        }
        throw new RuntimeException('the server did not start: ' . file_get_contents($log));
    }

    /**
     * @param array{0: resource, 1: int, 2: string} $server
     * @param array{method?: string, content?: string, headers?: list<string>} $request
     * @return array{0: int, 1: string}
     */
    private static function ask(array $server, string $url, array $request = []): array
    {
        $body = (string) file_get_contents("http://127.0.0.1:{$server[1]}{$url}", false, stream_context_create(['http' => [
            'method' => $request['method'] ?? 'GET',
            'header' => implode("\r\n", $request['headers'] ?? []),
            'content' => $request['content'] ?? '',
            'ignore_errors' => true,
            'timeout' => 30,
        ]]));
        $head = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
        return [(int) (explode(' ', $head[0] ?? '')[1] ?? 0), $body];
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
                self::remove("{$path}/{$name}");
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Dev\Hmr;
use Lyn\Dev\HmrBinary;
use Lyn\Project;

/**
 * Pushed hot reloading: the lyn-hmr binary in front of `php -S`, as `lyn serve` runs it. Pages and files go
 * through to PHP; /_lyn/hmr streams a new fingerprint as soon as a file is saved.
 *
 * Uses the binary `lyn serve` would find, or builds one with Go; skipped when there is neither.
 */
final class HmrPushTest
{
    private const PAGE = <<<'PHP'
        <?php
        namespace Hp\Ui\Pages;
        function Index(): mixed
        {
            $n = state(0);
            return <main><h1>%s</h1><button onClick={() => $n++}>{$n}</button></main>;
        }
        PHP;

    private string $dir = '';

    public function run(): void
    {
        $this->units();

        $this->dir = sys_get_temp_dir() . '/lyn_push_' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/ui/Pages', 0777, true);
        $this->dir = (string) realpath($this->dir);
        try {
            $this->install();
            $binary = $this->binary();
            if ($binary === null) {
                echo "  (pushed hot reload skipped: no lyn-hmr binary and no Go to build one)\n";
                return;
            }
            $this->scenario($binary);
        } finally {
            self::rmdir($this->dir);
        }
    }

    private function units(): void
    {
        Assert::same('lyn-hmr-windows-amd64.exe', HmrBinary::fileName('windows', 'amd64'));
        Assert::same('lyn-hmr-darwin-arm64', HmrBinary::fileName('darwin', 'arm64'));
        Assert::same('lyn-hmr-linux-arm64', HmrBinary::fileName('linux', 'arm64'));
        Assert::true(in_array(HmrBinary::os() . '-' . HmrBinary::arch(), HmrBinary::PLATFORMS, true), 'this machine has a build');
        $this->proxiedClient();

        // Same size and the same second (two quick saves): the content hash still tells them apart
        $dir = sys_get_temp_dir() . '/lyn_fp_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $page = $dir . '/Page.lyn';
            $now = time();
            file_put_contents($page, '<p>AAA</p>');
            touch($page, $now);
            $fp = new Hmr($page);
            $first = $fp->fingerprint();
            Assert::same($first, (new Hmr($page))->fingerprint(), 'the fingerprint is stable');
            file_put_contents($page, '<p>BBB</p>');
            touch($page, $now);
            $second = (new Hmr($page))->fingerprint();
            Assert::true($first['code'] !== $second['code'], 'an edit that keeps the size within the same second is seen');
            touch($page, $now - 60);
            $old = (new Hmr($page))->fingerprint();
            Assert::same($old, (new Hmr($page))->fingerprint(), 'an older file uses its stored hash');
        } finally {
            @unlink($dir . '/Page.lyn');
            @rmdir($dir);
        }

        $file = dirname(__DIR__) . '/examples/app.lyn';
        $hmr = new Hmr($file, __DIR__, [__DIR__ . '/missing']);
        $command = HmrBinary::command('/bin/lyn-hmr', $hmr, '0.0.0.0:8080', '127.0.0.1:9000', ['php', '-S', '127.0.0.1:9000', 'router.php']);
        Assert::same([
            '/bin/lyn-hmr', '-listen', '0.0.0.0:8080', '-upstream', '127.0.0.1:9000', '-quiet',
            '-code', $file, ...array_merge(...array_map(static fn (string $f): array => ['-code', $f], \Lyn\Runtime\BrowserRuntime::files())),
            '-css', __DIR__,
            '--', 'php', '-S', '127.0.0.1:9000', 'router.php',
        ], $command, 'the binary watches what the fingerprint covers; missing view folders are left out');
    }

    /** `lyn hmr install` from a mirror laid out like GitHub releases: checksum checked, file executable. */
    private function install(): void
    {
        $mirror = $this->dir . '/mirror';
        $name = HmrBinary::fileName('linux', 'arm64');
        foreach (['latest/download', 'download/v9.9.9'] as $dir) {
            mkdir("{$mirror}/{$dir}", 0777, true);
            file_put_contents("{$mirror}/{$dir}/{$name}", "binary {$dir}");
            file_put_contents("{$mirror}/{$dir}/" . HmrBinary::CHECKSUMS, hash('sha256', "binary {$dir}") . "  {$name}\n" . str_repeat('0', 64) . "  lyn-hmr-other\n");
        }
        file_put_contents("{$mirror}/download/v9.9.9/{$name}", 'tampered');
        $port = HmrBinary::freePort();
        $server = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", '-t', $mirror], [1 => ['file', $this->dir . '/mirror.log', 'w'], 2 => ['file', $this->dir . '/mirror.log', 'a']], $pipes);
        $previous = getenv('LYN_HMR_RELEASES');
        putenv("LYN_HMR_RELEASES=http://127.0.0.1:{$port}/");
        try {
            Assert::true(self::waitFor("127.0.0.1:{$port}", 60), 'mirror server starts');
            $path = HmrBinary::install(null, $this->dir . '/bin', 'linux', 'arm64');
            Assert::same($this->dir . '/bin' . DIRECTORY_SEPARATOR . $name, $path);
            Assert::same('binary latest/download', file_get_contents($path));
            if (PHP_OS_FAMILY !== 'Windows') {
                Assert::true(is_executable($path), 'the binary is executable');
            }
            try {
                HmrBinary::install('v9.9.9', $this->dir . '/bin', 'linux', 'arm64');
                Assert::true(false, 'a tampered download is refused');
            } catch (\RuntimeException $e) {
                Assert::contains("doesn't match its checksum", $e->getMessage());
            }
            Assert::same('binary latest/download', file_get_contents($path), 'and the installed one stays');
            try {
                HmrBinary::install('v0.0.1', $this->dir . '/bin', 'linux', 'arm64');
                Assert::true(false, 'a missing release is an error');
            } catch (\RuntimeException $e) {
                Assert::contains('HTTP 404', $e->getMessage());
            }
        } finally {
            putenv($previous === false ? 'LYN_HMR_RELEASES' : "LYN_HMR_RELEASES={$previous}");
            proc_terminate($server);
            proc_close($server);
        }
    }

    private function binary(): ?string
    {
        $found = HmrBinary::find();
        if ($found !== null && HmrBinary::version($found) !== null) {
            return $found;
        }
        $go = trim((string) shell_exec((PHP_OS_FAMILY === 'Windows' ? 'where go' : 'command -v go') . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
        if ($go === '') {
            return null;
        }
        $out = $this->dir . '/lyn-hmr' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        $cmd = 'cd ' . escapeshellarg(dirname(__DIR__) . '/hmr') . ' && ' . escapeshellarg(strtok($go, "\n")) . ' build -o ' . escapeshellarg($out) . ' . 2>&1';
        exec($cmd, $lines, $rc);
        Assert::same(0, $rc, "building lyn-hmr failed:\n" . implode("\n", $lines));
        return $out;
    }

    private function scenario(string $binary): void
    {
        $this->write('ui/Pages/Index.lyn', sprintf(self::PAGE, 'First'), 0);
        $this->write('public/site.css', 'h1 { color: black; }', 0);
        $project = 'new \Lyn\Project([' . var_export($this->dir . '/ui', true) . " => 'Hp\\\\Ui'], " . var_export($this->dir . '/cache', true) . ', ' . var_export($this->dir, true) . ')';
        file_put_contents($this->dir . '/router.php', sprintf(<<<'PHP'
            <?php
            require %s;
            \Lyn\Autoloader::register();
            \Lyn\Dev\HmrBinary::trustProxiedClient();
            if ($_SERVER['REQUEST_URI'] === '/who') {
                echo $_SERVER['REMOTE_ADDR'], ' ', \Lyn\Http\LocalVisitor::isLocal($_SERVER['REMOTE_ADDR'], \Lyn\Runtime\RpcRequest::fromGlobals(1)->headers) ? 'local' : 'remote';
                return true;
            }
            $file = $_SERVER['DOCUMENT_ROOT'] . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            if ($_SERVER['REQUEST_URI'] !== '/' && is_file($file)) {
                return false;
            }
            (new \Lyn\Http\App(%s))->hot(%s)->run();
            return true;
            PHP, var_export(dirname(__DIR__) . '/src/Autoloader.php', true), $project, var_export($this->dir . '/public', true)));

        $front = HmrBinary::freePort();
        $back = HmrBinary::freePort();
        $hmr = new Hmr(new Project([$this->dir . '/ui' => 'Hp\Ui'], $this->dir . '/cache', $this->dir), $this->dir . '/public');
        $command = HmrBinary::command($binary, $hmr, "127.0.0.1:{$front}", "127.0.0.1:{$back}", [
            Assert::php(), '-S', "127.0.0.1:{$back}", '-t', $this->dir . '/public', $this->dir . '/router.php',
        ], quiet: false);
        putenv(HmrBinary::PROXY_ENV . '=1'); // as lyn serve does
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $this->dir . '/out.log', 'w'], 2 => ['file', $this->dir . '/err.log', 'w']], $pipes, $this->dir);
        putenv(HmrBinary::PROXY_ENV);
        Assert::true(is_resource($process), 'lyn-hmr starts');
        $stream = null;
        try {
            Assert::true(self::waitFor("127.0.0.1:{$front}", 60), 'lyn-hmr listens: ' . $this->log());

            [$status, $page] = self::get($front, '/');
            Assert::same(200, $status, 'pages go through to PHP: ' . $this->log());
            Assert::contains('<h1>First</h1>', $page);
            Assert::contains('<meta name="lyn-hmr" content="/_lyn/hmr">', $page);
            Assert::same([200, 'h1 { color: black; }'], self::get($front, '/site.css'), 'so do static files');
            if (HmrBinary::namesVisitors($binary)) { // (an older one, installed here, isn't used by lyn serve)
                Assert::same('127.0.0.1 local', self::get($front, '/who')[1], "the developer's browser");
                foreach (['X-Forwarded-For: 203.0.113.9', 'Forwarded: for=203.0.113.9', 'CF-Connecting-IP: 203.0.113.9', "X_Forwarded_For: 127.0.0.1\r\nX-Real-IP: 203.0.113.9"] as $header) {
                    Assert::same('203.0.113.9 remote', self::get($front, '/who', explode("\r\n", $header))[1], "a visitor of a tunnel on this machine: {$header}");
                }
                Assert::same(' remote', self::get($front, '/who', ['X-Forwarded-Host: evil.ngrok.app'])[1], 'one whose address is hidden');
            }

            [, $json] = self::get($front, '/_lyn/hmr');
            $first = json_decode($json, true);
            Assert::true(is_array($first) && isset($first['code'], $first['css']), 'a plain GET gets the fingerprint: ' . $json);

            $stream = stream_socket_client("tcp://127.0.0.1:{$front}", $errno, $error, 10);
            fwrite($stream, "GET /_lyn/hmr HTTP/1.0\r\nHost: 127.0.0.1\r\nAccept: text/event-stream\r\n\r\n");
            $head = '';
            while (($line = fgets($stream)) !== false && trim($line) !== '') {
                $head .= $line;
            }
            Assert::matches('#Content-Type: text/event-stream#i', $head);
            Assert::same($first, self::event($stream), 'the stream starts with the current fingerprint');

            $this->write('ui/Pages/Index.lyn', sprintf(self::PAGE, 'Second'), 5);
            $edit = self::event($stream);
            Assert::true($edit['code'] !== $first['code'] && $edit['css'] === $first['css'], 'saving a .lyn file pushes a new code fingerprint');
            Assert::same(['ui/Pages/Index.lyn'], $edit['changed']);
            Assert::contains('<h1>Second</h1>', self::get($front, '/')[1], 'and the page shows the change');

            $this->write('public/site.css', 'h1 { color: navy; }', 10);
            $restyle = self::event($stream);
            Assert::true($restyle['css'] !== $edit['css'] && $restyle['code'] === $edit['code'], 'a stylesheet pushes a new css fingerprint');
            Assert::same(['public/site.css'], $restyle['changed']);
            Assert::contains('public/site.css changed: updating 1 page', $this->log());
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            proc_terminate($process, defined('SIGTERM') ? SIGTERM : 15);
            proc_close($process);
        }
        Assert::true(!self::waitFor("127.0.0.1:{$back}", 0), 'stopping lyn-hmr stops the PHP server it started');
    }

    /**
     * Behind the binary, PHP sees every client as 127.0.0.1; lyn serve's router makes the address the binary
     * forwards REMOTE_ADDR, so Lyn Studio's localhost-only check sees who is really asking.
     */
    private function proxiedClient(): void
    {
        $saved = $_SERVER;
        $client = static function (?string $env, string $remote, ?string $forwarded): string {
            putenv($env === null ? HmrBinary::PROXY_ENV : HmrBinary::PROXY_ENV . '=' . $env);
            $_SERVER['REMOTE_ADDR'] = $remote;
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
            if ($forwarded !== null) {
                $_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded;
            }
            HmrBinary::trustProxiedClient();
            return (string) ($_SERVER['REMOTE_ADDR'] ?? '(unset)');
        };
        try {
            Assert::same('192.168.1.50', $client('1', '127.0.0.1', '192.168.1.50'), 'behind the binary, a phone on the network is not local');
            Assert::same('fe80::1', $client('1', '::1', 'fe80::1'), 'IPv6 addresses are forwarded too');
            Assert::same('127.0.0.1', $client('1', '127.0.0.1', '127.0.0.1'), 'the developer\'s own browser stays local');
            Assert::same('127.0.0.1', $client('1', '127.0.0.1', null), 'a local program calling PHP\'s own port stays local');
            Assert::same('192.168.1.50', $client('1', '192.168.1.50', '127.0.0.1'), 'a client on the network can\'t claim to be local');
            Assert::same('', $client('1', '127.0.0.1', '203.0.113.7, 127.0.0.1'), 'a header that isn\'t one address counts as no client, not a local one');
            Assert::same('', $client('1', '127.0.0.1', 'localhost'), 'nor does a name');
            Assert::same('127.0.0.1', $client(null, '127.0.0.1', '192.168.1.50'), 'without the binary, X-Forwarded-For is not trusted');
            Assert::same('127.0.0.1', $client('0', '127.0.0.1', '192.168.1.50'), 'nor with the setting off');

            // What Studio then decides, as lyn serve's App would build the request
            $studio = new \Lyn\Dev\Studio(new Project([], sys_get_temp_dir() . '/lyn_px_' . bin2hex(random_bytes(4))), new \Lyn\Dev\Profiler(sys_get_temp_dir()));
            $ask = static fn (string $ip): int => $studio->handle(new \Lyn\Http\Request('GET', \Lyn\Dev\Studio::PREFIX, [], ['host' => 'localhost:8080'], '', [], $ip))->status;
            Assert::same(403, $ask($client('1', '127.0.0.1', '192.168.1.50')), 'Studio refuses a network client that came through the binary, even as Host: localhost');
            Assert::same(403, $ask($client('1', '127.0.0.1', 'garbage')), 'and a request whose forwarded address is unusable');
            Assert::same(200, $ask($client('1', '127.0.0.1', '127.0.0.1')), 'and still answers the developer\'s own browser');
        } finally {
            putenv(HmrBinary::PROXY_ENV);
            $_SERVER = $saved;
        }
    }

    /** @param resource $stream */
    private static function event($stream): array
    {
        stream_set_timeout($stream, 30);
        while (($line = fgets($stream)) !== false) {
            if (str_starts_with($line, 'data: ')) {
                return json_decode(substr($line, 6), true);
            }
        }
        throw new \RuntimeException('no event within 30s');
    }

    /** @return array{0: int, 1: string} */
    private static function get(int $port, string $path, array $headers = []): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 60, 'header' => $headers]]);
        $body = (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context);
        $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), $body];
    }

    private static function waitFor(string $address, int $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        do {
            $socket = @stream_socket_client("tcp://{$address}", $errno, $error, 1);
            if ($socket !== false) {
                fclose($socket);
                return true;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);
        return false;
    }

    private function log(): string
    {
        return @file_get_contents($this->dir . '/err.log') . @file_get_contents($this->dir . '/out.log');
    }

    private function write(string $path, string $contents, int $age): void
    {
        $file = $this->dir . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        $new = $this->dir . '.new'; // (in one step: the watcher must not see the file before it has its time, and report it twice)
        file_put_contents($new, $contents);
        touch($new, time() + $age);
        rename($new, $file);
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

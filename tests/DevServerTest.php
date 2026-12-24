<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Dev\Hmr;
use Lyn\Dev\HmrBinary;
use Lyn\Http\App;
use Lyn\Runtime\Loader;

/**
 * The development server's PHP side and a framework-less app's entry point: the hot-reload fingerprint on large
 * or unwritable folders, finding, running and installing the lyn-hmr binary when things go wrong, and
 * App::run() answering a request from PHP's globals.
 */
final class DevServerTest
{
    private string $dir = '';

    public function run(): void
    {
        $this->dir = sys_get_temp_dir() . '/lyn_devserver_' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0777, true);
        $this->dir = (string) realpath($this->dir);
        try {
            $this->fingerprintLimits();
            $this->findTheBinary();
            $this->runAMissingBinary();
            $this->installFailures();
            $this->appFromGlobals();
        } finally {
            Loader::use(null);
            self::rmdir($this->dir);
        }
    }

    /** A public folder with more files than the fingerprint reads, and a hash cache that can't be written. */
    private function fingerprintLimits(): void
    {
        $page = $this->dir . '/Page.lyn';
        file_put_contents($page, '<p>x</p>');
        $public = $this->dir . '/public';
        mkdir($public);
        for ($i = 0; $i <= 5000; $i++) {
            file_put_contents("{$public}/s{$i}.css", '');
        }
        $hmr = new Hmr($page, $public);
        $cache = self::cacheFile($hmr);
        try {
            $fp = $hmr->fingerprint();
            Assert::true(strlen($fp['css']) === 16, 'a folder of more than 5000 stylesheets is read up to that many');
            $hashes = json_decode((string) file_get_contents($cache), true);
            $read = array_filter(array_keys($hashes), static fn (string $path): bool => str_starts_with($path, $public . '/'));
            Assert::same(5000, count($read), 'the stylesheets read');
        } finally {
            @unlink($cache);
        }

        // Something else is where the hash cache goes: the fingerprint still works, and leaves no temp file
        $hmr = new Hmr($page);
        $cache = self::cacheFile($hmr);
        mkdir($cache);
        try {
            Assert::same((new Hmr($page))->fingerprint(), $hmr->fingerprint(), 'the same fingerprint without the cache');
            Assert::same([], glob($cache . '.*.tmp'), 'the unsaved cache is cleaned up');
        } finally {
            rmdir($cache);
        }
    }

    /** LYN_HMR_BIN, then the build `lyn hmr install` put in bin/hmr/, then lyn-hmr on the PATH. */
    private function findTheBinary(): void
    {
        $previous = ['LYN_HMR_BIN' => getenv('LYN_HMR_BIN'), 'PATH' => getenv('PATH')];
        $fake = $this->dir . '/lyn-hmr' . (Os::WINDOWS ? '.exe' : '');
        file_put_contents($fake, '');
        try {
            putenv("LYN_HMR_BIN={$fake}");
            Assert::same($fake, HmrBinary::find(), 'LYN_HMR_BIN names the binary');
            putenv("LYN_HMR_BIN={$fake}-missing");
            Assert::same(null, HmrBinary::find(), 'and a wrong LYN_HMR_BIN is not looked past');

            putenv('LYN_HMR_BIN=');
            putenv('PATH=' . PATH_SEPARATOR . $this->dir . '/nothing' . PATH_SEPARATOR . $this->dir);
            $bundled = HmrBinary::installDir() . '/' . HmrBinary::fileName();
            // (with lyn-hmr installed in this checkout, its build wins over the PATH)
            Assert::same(is_file($bundled) ? $bundled : $fake, HmrBinary::find());
            putenv('PATH=' . $this->dir . '/nothing');
            Assert::same(is_file($bundled) ? $bundled : null, HmrBinary::find());
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    private function runAMissingBinary(): void
    {
        try {
            Assert::throws(fn () => HmrBinary::run([$this->dir . '/no-such-binary', '-version']), 'Could not start ' . $this->dir . '/no-such-binary');
        } finally {
            // run() takes Ctrl+C and SIGTERM for the command it waits for: give them back
            if (function_exists('pcntl_signal')) {
                pcntl_signal(SIGINT, SIG_DFL);
                pcntl_signal(SIGTERM, SIG_DFL);
            }
        }
    }

    /** From a mirror laid out like GitHub releases: a release without this build's checksum, folders that can't be written. */
    private function installFailures(): void
    {
        $name = HmrBinary::fileName('linux', 'arm64');
        $mirror = $this->dir . '/mirror';
        mkdir("{$mirror}/latest/download", 0777, true);
        file_put_contents("{$mirror}/latest/download/{$name}", 'binary');
        file_put_contents("{$mirror}/latest/download/" . HmrBinary::CHECKSUMS, hash('sha256', 'binary') . "  *{$name}\n");
        mkdir("{$mirror}/download/v2.0.0", 0777, true);
        file_put_contents("{$mirror}/download/v2.0.0/{$name}", 'binary');
        file_put_contents("{$mirror}/download/v2.0.0/" . HmrBinary::CHECKSUMS, hash('sha256', 'binary') . "  lyn-hmr-darwin-arm64\n");

        $port = HmrBinary::freePort();
        $server = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", '-t', $mirror], [1 => ['file', Os::NOTHING, 'w'], 2 => ['file', Os::NOTHING, 'w']], $pipes);
        $previous = getenv('LYN_HMR_RELEASES');
        putenv("LYN_HMR_RELEASES=http://127.0.0.1:{$port}/");
        try {
            Assert::true(self::waitFor("127.0.0.1:{$port}"), 'the mirror starts');
            Assert::throws(fn () => HmrBinary::install('v2.0.0', $this->dir . '/bin', 'linux', 'arm64'), "The release has no checksum for {$name}");
            Assert::true(!is_dir($this->dir . '/bin'), 'nothing is installed');

            file_put_contents($this->dir . '/file', '');
            Assert::throws(fn () => HmrBinary::install(null, $this->dir . '/file/bin', 'linux', 'arm64'), "Can't create {$this->dir}/file/bin");

            // A folder where the binary goes: it can't be written there
            mkdir($this->dir . "/bin/{$name}", 0777, true);
            Assert::throws(fn () => HmrBinary::install(null, $this->dir . '/bin', 'linux', 'arm64'), "Can't write {$this->dir}/bin/{$name}");
            Assert::same([$name], array_values(array_diff(scandir($this->dir . '/bin'), ['.', '..'])), 'the download is removed');

            Assert::same($this->dir . "/ok/{$name}", HmrBinary::install(null, $this->dir . '/ok', 'linux', 'arm64'), 'a checksum line may mark the file binary (*name)');
        } finally {
            putenv($previous === false ? 'LYN_HMR_RELEASES' : "LYN_HMR_RELEASES={$previous}");
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** public/index.php: App::fromConfig(...)->run() answers the request in PHP's globals. */
    private function appFromGlobals(): void
    {
        mkdir($this->dir . '/site/ui/Pages', 0777, true);
        file_put_contents($this->dir . '/site/lyn.json', '{"sources": {"ui": "Dsv\\\\Ui"}, "cache": "cache"}');
        file_put_contents($this->dir . '/site/ui/Pages/Index.lyn', "<?php\nnamespace Dsv\\Ui\\Pages;\nfunction Index(): mixed { return <h1>Served</h1>; }\n");
        $app = App::fromConfig($this->dir . '/site/lyn.json');
        Assert::same($this->dir . '/site', $app->project()->basePath());

        $saved = $_SERVER;
        // In the CLI the test runner has already written output, so PHP can't send headers: expected here
        set_error_handler(static fn (int $no, string $message): bool => str_contains($message, 'headers already sent'), E_WARNING);
        try {
            unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
            ob_start();
            $app->run();
            $page = (string) ob_get_clean();
            Assert::contains('<h1>Served</h1>', $page, 'no method and URI: GET /');

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REQUEST_URI'] = '/_lyn/rpc?x=1';
            ob_start();
            $app->run();
            $rpc = json_decode((string) ob_get_clean(), true);
            Assert::true(is_array($rpc) && isset($rpc['error']), 'a server function call gets a JSON answer: ' . json_encode($rpc));

            $_SERVER['REQUEST_METHOD'] = 'get';
            $_SERVER['REQUEST_URI'] = '/nowhere';
            ob_start();
            $app->run();
            Assert::same('Not Found', (string) ob_get_clean(), 'an unknown page is not found');
        } finally {
            restore_error_handler();
            $_SERVER = $saved;
        }
    }

    /** Where a fingerprint keeps its file hashes between requests (a file in the temp folder). */
    private static function cacheFile(Hmr $hmr): string
    {
        return (new \ReflectionMethod($hmr, 'hashCacheFile'))->invoke($hmr);
    }

    private static function waitFor(string $address): bool
    {
        $deadline = microtime(true) + 30;
        do {
            $socket = @stream_socket_client("tcp://{$address}", $errno, $error, 1);
            if ($socket !== false) {
                fclose($socket);
                return true;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        return false;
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

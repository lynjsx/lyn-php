<?php

declare(strict_types=1);

namespace Lyn\Dev;

use FilesystemIterator;
use Lyn\Lyn;
use Lyn\Runtime\PrivateDir;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * Compiles and renders a component from a GitHub repository together with its demo, for Studio's Online Explorer.
 *
 * That is somebody else's code, so it never runs in the dev server's process, which holds the app's secrets, database
 * and code. It runs in a PHP process of its own that gets:
 *
 *  - a folder of its own (removed afterwards) with a copy of what Lyn needs to render: open_basedir keeps it inside;
 *  - only the environment variables in ENVIRONMENT: nothing from .env, no keys, no tokens;
 *  - no functions that start programs, open network connections or lift these limits (DISABLED);
 *  - a limit on its time, output, memory and files; the whole process group is killed when it goes over;
 *  - one run at a time per demo.
 *
 * This is not a container: the process runs as the same user, and PHP's own restrictions are one layer, not a wall. So
 * Studio asks before it runs code from a repository other than the default one, and the browser gets the result in a
 * sandboxed frame (HEADERS, and the page's <iframe sandbox="allow-scripts">) with no access to Studio or the app.
 */
final class RemoteDemo
{
    /** Response headers for whatever a demo answers: an opaque origin, also when the URL is opened on its own */
    public const HEADERS = [
        'Cache-Control' => 'no-store',
        'Content-Security-Policy' => "sandbox allow-scripts; frame-ancestors 'self'; form-action 'none'; base-uri 'none'",
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
    ];

    /** The variables the process gets from this one's environment, besides its own TMPDIR and HOME */
    private const ENVIRONMENT = ['LANG', 'LC_ALL', 'TZ', 'SystemRoot', 'PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH'];

    private const DISABLED = [
        // Programs, and code that isn't PHP
        'exec', 'passthru', 'shell_exec', 'system', 'proc_open', 'popen', 'pcntl_exec', 'pcntl_fork', 'pcntl_rfork', 'pcntl_unshare', 'dl',
        'mail', 'mb_send_mail', 'posix_kill', 'proc_nice',
        // The network
        'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_socket_server', 'stream_socket_pair', 'socket_create', 'socket_create_listen',
        'socket_create_pair', 'socket_connect', 'curl_exec', 'curl_multi_exec', 'curl_init', 'curl_multi_init', 'ftp_connect', 'ftp_ssl_connect',
        'gethostbyname', 'gethostbynamel', 'gethostbyaddr', 'dns_get_record', 'dns_check_record', 'checkdnsrr', 'dns_get_mx', 'getmxrr', 'ldap_connect',
        'imap_open', 'mysqli_connect', 'mysqli_real_connect', 'pg_connect', 'pg_pconnect', 'odbc_connect', 'syslog', 'openlog',
        // These limits (and php://fd/N, descriptors that came from the dev server: see child())
        'ini_set', 'ini_alter', 'ini_restore', 'set_time_limit', 'ignore_user_abort', 'stream_wrapper_restore', 'putenv',
        // Links that lead out of the folder, and shared memory
        'symlink', 'link', 'shmop_open', 'shm_attach', 'sem_get', 'msg_get_queue', 'apcu_fetch', 'apcu_store',
        // Who and where this is: the page it makes can send that anywhere
        'posix_getpwuid', 'posix_getpwnam', 'posix_getlogin', 'get_current_user', 'gethostname', 'phpinfo',
    ];

    /** The largest file the process may write, in bytes */
    private const MAX_FILE = 20_000_000;

    /** What in src/ a render never needs */
    private const NOT_COPIED = ['ui', 'Cli', 'Lsp', 'Laravel', 'Integration', 'Admin'];

    public function __construct(
        private readonly float $seconds = 10.0,
        private readonly int $maxBytes = 5_000_000,
        private readonly int $memoryMb = 256,
    ) {
    }

    /**
     * The HTML page of a demo.
     *
     * @param string $component the component's .lyn source
     * @param string $demo the demo's: it declares a component named Demo
     * @throws RuntimeException when it can't be compiled or rendered, or goes over a limit; the message is for Studio
     */
    public function render(string $component, string $demo, string $title): string
    {
        $id = substr(hash('sha256', $component . "\0" . $demo), 0, 16);
        $lock = fopen(PrivateDir::temp('demos') . DIRECTORY_SEPARATOR . substr($id, 0, 2) . '.lock', 'c');
        if ($lock === false || !$this->lock($lock)) {
            throw new RuntimeException('This demo is still running. Try again in a moment.');
        }
        $dir = PrivateDir::ensure(PrivateDir::temp('demos') . DIRECTORY_SEPARATOR . $id . '-' . bin2hex(random_bytes(6)));
        try {
            $dir = (string) realpath($dir);
            PrivateDir::ensure($dir . '/tmp');
            self::copyLyn($dir);
            file_put_contents($dir . '/demo.json', (string) json_encode(['title' => $title], JSON_INVALID_UTF8_SUBSTITUTE));
            file_put_contents($dir . '/demo.lyn', self::source($component, $demo));
            return $this->run($dir);
        } finally {
            self::remove($dir);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Both files as one, in a namespace of their own: the demo uses the component by its name. */
    public static function source(string $component, string $demo): string
    {
        $body = static function (string $source): string {
            $source = (string) preg_replace('/^\s*<\?php\s*/', '', str_replace("\r\n", "\n", $source), 1);
            $source = (string) preg_replace('/^\s*declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;\s*/m', '', $source, 1);
            return trim((string) preg_replace('/^\s*namespace\s+[^;]+;\s*/m', '', $source, 1));
        };
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace LynStudioDemo;\n\n" . $body($component) . "\n\n" . $body($demo) . "\n";
    }

    /** @param resource $lock */
    private function lock($lock): bool
    {
        $until = microtime(true) + $this->seconds;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $until) {
                return false;
            }
            usleep(50_000);
        }
        return true;
    }

    private function run(string $dir): string
    {
        $process = proc_open($this->command($dir), [
            0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
            // Files, not pipes: nothing the process does can block this one
            1 => ['file', $dir . '/out.html', 'w'],
            2 => ['file', $dir . '/err.txt', 'w'],
        ], $pipes, $dir, self::environment($dir));
        if (!is_resource($process)) {
            throw new RuntimeException("The demo's process didn't start");
        }
        $until = microtime(true) + $this->seconds;
        $over = null;
        while (($status = proc_get_status($process))['running']) {
            clearstatcache();
            $over = match (true) {
                microtime(true) >= $until => 'took longer than ' . $this->seconds . ' seconds',
                (int) @filesize($dir . '/out.html') + (int) @filesize($dir . '/err.txt') > $this->maxBytes => 'printed more than ' . number_format($this->maxBytes) . ' bytes',
                default => null,
            };
            if ($over !== null) {
                self::kill($process, $status['pid']);
                break;
            }
            usleep(5_000);
        }
        proc_close($process);
        clearstatcache();
        if ($over === null && (int) @filesize($dir . '/out.html') > $this->maxBytes) {
            $over = 'printed more than ' . number_format($this->maxBytes) . ' bytes';
        }
        if ($over !== null) {
            throw new RuntimeException("The demo was stopped: it {$over}");
        }
        if ($status['exitcode'] !== 0) {
            $why = trim((string) file_get_contents($dir . '/err.txt', length: 4_000));
            throw new RuntimeException("The demo doesn't work: " . ($why !== '' ? str_replace($dir, '', $why) : 'its process ended with code ' . $status['exitcode']));
        }
        return (string) file_get_contents($dir . '/out.html');
    }

    /** @return list<string> */
    private function command(string $dir): array
    {
        $ini = [
            'open_basedir' => $dir,
            'disable_functions' => implode(',', self::DISABLED),
            'memory_limit' => $this->memoryMb . 'M',
            'max_execution_time' => (string) (int) ceil($this->seconds),
            'allow_url_fopen' => '0',
            'allow_url_include' => '0',
            'ffi.enable' => '0',
            'auto_prepend_file' => '',
            'auto_append_file' => '',
            'opcache.enable_cli' => '0',
            'xdebug.mode' => 'off',
            'display_errors' => 'stderr',
            'log_errors' => '0',
            'html_errors' => '0',
        ];
        $command = [self::php()];
        foreach ($ini as $name => $value) {
            array_push($command, '-d', "{$name}={$value}");
        }
        array_push($command, '-r', 'require $argv[1] . "/src/Autoloader.php"; \Lyn\Autoloader::register(); exit(\Lyn\Dev\RemoteDemo::child($argv[1]));', '--', $dir);
        return $command;
    }

    /** The php command: this process's own program, unless it is PHP-FPM, Apache or phpdbg. */
    private static function php(): string
    {
        return in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? PHP_BINARY : PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
    }

    /** @return array<string, string> */
    private static function environment(string $dir): array
    {
        $env = [];
        foreach (self::ENVIRONMENT as $name) {
            $value = getenv($name);
            if (is_string($value)) {
                $env[$name] = $value;
            }
        }
        return ['HOME' => $dir, 'TMPDIR' => $dir . '/tmp', 'TMP' => $dir . '/tmp', 'TEMP' => $dir . '/tmp'] + $env;
    }

    /** @param resource $process */
    private static function kill($process, int $pid): void
    {
        if (function_exists('posix_kill')) {
            posix_kill(-$pid, 9); // its group: child() made it the leader of its own
        }
        proc_terminate($process, 9);
    }

    /** Lyn's own code, a copy per run: open_basedir can't make a folder read-only, and the demo could change Lyn's. */
    private static function copyLyn(string $dir): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['/src', '/runtime/dist'] as $part) {
            $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root . $part, FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $file): bool => !$file->isDir() || !in_array($file->getFilename(), self::NOT_COPIED, true),
            ));
            foreach ($files as $file) {
                $target = $dir . substr($file->getPathname(), strlen($root));
                if (!is_dir(dirname($target))) {
                    mkdir(dirname($target), 0700, true);
                }
                copy($file->getPathname(), $target);
            }
        }
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
            return;
        }
        @chmod($path, 0700); // (the demo may have made it unreadable)
        foreach (array_diff(@scandir($path) ?: [], ['.', '..']) as $name) {
            self::remove($path . DIRECTORY_SEPARATOR . $name);
        }
        @rmdir($path);
    }

    /**
     * What the demo's process does; its exit code.
     *
     * @internal
     */
    public static function child(string $dir): int
    {
        if (function_exists('posix_setsid')) {
            posix_setsid(); // the leader of its own process group, for kill()
        }
        if (function_exists('posix_setrlimit')) { // PHP 8.3; it can't raise them again
            posix_setrlimit(POSIX_RLIMIT_FSIZE, self::MAX_FILE, self::MAX_FILE);
            posix_setrlimit(POSIX_RLIMIT_CORE, 0, 0);
        }
        // php://fd/N would open descriptors that came along from the dev server, such as the socket it listens on
        stream_wrapper_unregister('php');
        ob_start();
        try {
            $html = self::document($dir);
        } catch (Throwable $e) {
            ob_end_clean();
            fwrite(STDERR, $e->getMessage() . "\n");
            return 1;
        }
        ob_end_clean(); // what the demo printed itself would come before the doctype
        echo $html;
        return 0;
    }

    private static function document(string $dir): string
    {
        $demo = json_decode((string) file_get_contents($dir . '/demo.json'), true);
        $html = Lyn::renderPage($dir . '/demo.lyn', 'LynStudioDemo\\Demo', title: (string) ($demo['title'] ?? 'Demo'), inlineRuntime: true);
        // Clean padding inside Studio's frame
        return str_replace('<body>', '<body style="margin:0;padding:16px;background:#f8fafc;font-family:ui-sans-serif,system-ui,sans-serif">', $html);
    }
}

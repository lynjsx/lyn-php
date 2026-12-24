<?php

declare(strict_types=1);

namespace Lyn\Dev;

use FilesystemIterator;
use Lyn\Lyn;
use Lyn\Runtime\Path;
use Lyn\Runtime\PrivateDir;
use Lyn\Runtime\Program;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionExtension;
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
 *  - only the extensions in EXTENSIONS, and none of PHP's functions that start programs, open network connections or
 *    lift these limits (DISABLED). PHP 8.5 can't take classes away any more, so it isn't run at all where one that
 *    connects (SoapClient, mysqli) is part of the php program and the operating system doesn't stop it: see missing();
 *  - no way to write a file, from before its first line runs (PHP 8.3 and later): so there is no library to load either;
 *  - on macOS, the system's own sandbox as well: no network, no programs, only its folder and PHP's own files;
 *  - a limit on its time, output and memory; the whole process group is killed when it goes over;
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
    private const ENVIRONMENT = ['LANG', 'LC_ALL', 'TZ', 'SystemRoot', 'LD_LIBRARY_PATH'];

    /**
     * What a render may use. The functions and classes of any other extension are taken away, whatever this PHP was
     * built with: a list of the harmful ones would always miss some (SoapClient, socket_addrinfo_connect(), SNMP).
     */
    private const EXTENSIONS = ['Core', 'standard', 'date', 'pcre', 'SPL', 'Reflection', 'random', 'json', 'hash', 'filter', 'ctype', 'mbstring',
        'tokenizer', 'intl', 'bcmath', 'gmp', 'calendar', 'session', 'uri', 'lexbor'];

    /** These of ext-posix only: child() and PrivateDir need them, and they give a demo nothing */
    private const POSIX = ['posix_geteuid', 'posix_setsid', 'posix_setrlimit'];

    /** Extensions with classes that open connections by themselves (or, com_dotnet, start any program of Windows) */
    private const CONNECT = ['com_dotnet', 'soap', 'mysqli', 'snmp', 'pdo_mysql', 'pdo_pgsql', 'pdo_dblib', 'PDO_ODBC', 'PDO_Firebird', 'pdo_sqlsrv', 'pdo_oci'];

    /**
     * Classes that PHP can't be without: up to 8.4 it looks for two of XMLReader's methods when it starts, and crashes when
     * they are gone (where the extension is part of php itself, as on Windows and in Docker's images). It reads files and
     * addresses as file_get_contents() does, so open_basedir and allow_url_fopen hold for it.
     */
    private const STAY = ['XMLReader'];

    /** Of the extensions that stay */
    private const DISABLED = [
        // Programs, and code that isn't PHP
        'exec', 'passthru', 'shell_exec', 'system', 'proc_open', 'popen', 'dl', 'mail', 'mb_send_mail', 'proc_nice',
        // The network
        'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_socket_server', 'stream_socket_pair', 'gethostbyname', 'gethostbynamel',
        'gethostbyaddr', 'dns_get_record', 'dns_check_record', 'checkdnsrr', 'dns_get_mx', 'getmxrr', 'net_get_interfaces', 'syslog', 'openlog',
        // These limits (and php://fd/N, descriptors that came from the dev server: see child())
        'ini_set', 'ini_alter', 'ini_restore', 'set_time_limit', 'ignore_user_abort', 'stream_wrapper_restore', 'putenv',
        // Links that lead out of the folder
        'symlink', 'link',
        // Who and where this is: the page it makes can send that anywhere
        'get_current_user', 'gethostname', 'php_uname', 'phpinfo',
    ];

    /**
     * error_log() on Windows, where PHP's own is taken away: to send mail it starts "cmd.exe" by that name alone, whatever
     * sendmail_path says, and Windows looks for it in the current folder too. A demo can write there, so that was any program.
     */
    private const ERROR_LOG = 'function error_log(string $message, int $message_type = 0, ?string $destination = null, ?string $additional_headers = null): bool {
        return match ($message_type) {
            0, 4 => fwrite(STDERR, $message . PHP_EOL) !== false,
            3 => file_put_contents((string) $destination, $message, FILE_APPEND) !== false,
            default => false,
        };
    } ';

    /** The sandbox of macOS, by the program that has always come with it */
    private const MAC_SANDBOX = '/usr/bin/sandbox-exec';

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
        $run = PrivateDir::ensure(PrivateDir::temp('demos') . DIRECTORY_SEPARATOR . $id . '-' . bin2hex(random_bytes(6)));
        try {
            $dir = PrivateDir::ensure(realpath($run) . DIRECTORY_SEPARATOR . 'demo'); // all the process may see
            PrivateDir::ensure($dir . '/tmp');
            self::copyLyn($dir);
            file_put_contents($dir . '/demo.json', (string) json_encode(['title' => $title], JSON_INVALID_UTF8_SUBSTITUTE));
            file_put_contents($dir . '/demo.lyn', self::source($component, $demo));
            return $this->run($dir);
        } finally {
            self::remove($run);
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
        // Pipes, as the process can't write to a file. PHP on Windows can't wait for one with a time limit: files there,
        // beside the folder the demo can reach
        $files = PHP_OS_FAMILY === 'Windows' ? [1 => dirname($dir) . '/out.html', 2 => dirname($dir) . '/err.txt'] : [];
        $process = proc_open($this->command($dir), [
            0 => ['file', $files !== [] ? 'NUL' : '/dev/null', 'r'],
            1 => $files !== [] ? ['file', $files[1], 'w'] : ['pipe', 'w'],
            2 => $files !== [] ? ['file', $files[2], 'w'] : ['pipe', 'w'],
        ], $pipes, $dir, self::environment($dir));
        if (!is_resource($process)) {
            throw new RuntimeException("The demo's process didn't start");
        }
        $said = [1 => '', 2 => ''];
        $size = static function () use (&$said, $files): int {
            clearstatcache();
            return $files !== [] ? (int) @filesize($files[1]) + (int) @filesize($files[2]) : strlen($said[1]) + strlen($said[2]);
        };
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $until = microtime(true) + $this->seconds;
        $over = null;
        do {
            $status = proc_get_status($process); // (first: what is read below is then all there is once it has ended)
            if ($status['running']) {
                self::wait($pipes);
            }
            foreach ($pipes as $n => $pipe) {
                // (no more than one byte over the limit is ever held)
                $said[$n] .= (string) stream_get_contents($pipe, max(1, $this->maxBytes + 1 - $size()));
            }
            $over = match (true) {
                $size() > $this->maxBytes => 'printed more than ' . number_format($this->maxBytes) . ' bytes',
                $status['running'] && microtime(true) >= $until => 'took longer than ' . $this->seconds . ' seconds',
                default => null,
            };
        } while ($status['running'] && $over === null);
        if ($status['running']) {
            self::kill($process, $status['pid']);
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
        if ($over !== null) {
            throw new RuntimeException("The demo was stopped: it {$over}");
        }
        foreach ($files as $n => $file) {
            $said[$n] = (string) file_get_contents($file);
        }
        if ($status['exitcode'] !== 0) {
            $why = trim(substr($said[2], 0, 4_000));
            throw new RuntimeException("The demo doesn't work: " . match (true) {
                $status['signaled'] && $status['termsig'] === 25 => 'it writes to a file, which a demo may not', // SIGXFSZ
                $why !== '' => str_replace([$dir, Path::slashes($dir)], '', $why),
                default => 'its process ended with ' . ($status['signaled'] ? 'signal ' . $status['termsig'] : 'code ' . $status['exitcode']),
            });
        }
        return $said[1];
    }

    /** Until the process says something or ends, but not for long. @param array<int, resource> $pipes */
    private static function wait(array $pipes): void
    {
        $open = array_filter($pipes, static fn ($pipe): bool => !feof($pipe));
        $none = null;
        if ($open === [] || @stream_select($open, $none, $none, 0, 20_000) === false) {
            usleep(5_000);
        }
    }

    /** @return list<string> */
    private function command(string $dir): array
    {
        // -n: no php.ini, so none of the extensions it loads (they are in files on most systems) but the ones here
        $php = [self::php(), '-n'];
        foreach (self::extensionFiles() as $file) {
            array_push($php, '-d', 'extension=' . self::iniValue($file));
        }
        [$functions, $classes] = self::ask($php);
        $ini = [
            'open_basedir' => $dir,
            'disable_functions' => implode(',', $functions),
            // (PHP 8.5 has no such setting any more, and says so only for the ones in php.ini)
            ...(PHP_VERSION_ID < 80500 ? ['disable_classes' => implode(',', $classes)] : []),
            'memory_limit' => $this->memoryMb . 'M',
            'max_execution_time' => (string) (int) ceil($this->seconds),
            'date.timezone' => date_default_timezone_get(),
            'allow_url_fopen' => '0',
            'allow_url_include' => '0',
            'ffi.enable' => '0',
            // error_log() can send mail too (on Windows: see ERROR_LOG)
            'sendmail_path' => 'exit 1',
            'opcache.enable_cli' => '0',
            'display_errors' => 'stderr',
            'log_errors' => '0',
            'html_errors' => '0',
        ];
        $command = [...self::macSandbox($dir), ...$php];
        foreach ($ini as $name => $value) {
            array_push($command, '-d', $name . '=' . ($name === 'open_basedir' ? self::iniValue($value) : $value));
        }
        array_push($command, '-r', (PHP_OS_FAMILY === 'Windows' ? self::ERROR_LOG : '') . 'require $argv[1] . "/src/Autoloader.php"; \Lyn\Autoloader::register(); exit(\Lyn\Dev\RemoteDemo::child($argv[1], $argv[2]));',
            '--', $dir, self::macSandbox($dir) !== [] ? 'sandboxed' : 'php');
        return $command;
    }

    /**
     * What taken() is in the PHP that will run the demo: another program than this one under PHP-FPM or Apache, with
     * extensions this one hasn't (pcntl).
     *
     * @param list<string> $php
     * @return array{list<string>, list<string>}
     */
    private static function ask(array $php): array
    {
        // (what PHP says about an extension it can't load isn't in the answer then)
        $process = proc_open([...$php, '-d', 'display_errors=stderr', '-r', 'require $argv[1]; echo json_encode(Lyn\Dev\RemoteDemo::taken());', '--', __FILE__],
            [1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
        $taken = is_resource($process) ? json_decode((string) stream_get_contents($pipes[1]), true) : null;
        if (!is_array($taken)) {
            throw new RuntimeException("The demo's process didn't start: " . self::php());
        }
        fclose($pipes[1]);
        proc_close($process);
        return $taken;
    }

    /**
     * The functions and classes that are taken away from a demo in this PHP.
     *
     * @return array{list<string>, list<string>}
     * @internal
     */
    public static function taken(): array
    {
        $functions = [...self::DISABLED, ...(PHP_OS_FAMILY === 'Windows' ? ['error_log'] : [])];
        $classes = [];
        foreach (get_loaded_extensions() as $extension) {
            if (!in_array($extension, self::EXTENSIONS, true)) {
                array_push($functions, ...array_diff(get_extension_funcs($extension) ?: [], self::POSIX));
                array_push($classes, ...array_diff((new ReflectionExtension($extension))->getClassNames(), self::STAY));
            }
        }
        // A class before the one it extends: PHP frees a class's properties when it is taken away, and would then read them
        // through each class that inherited them
        $classes = array_reverse($classes);
        return [array_values(array_unique(array_map('strtolower', $functions))), $classes]; // (PHP finds only lower-case names)
    }

    /**
     * What this process could still do that a demo may not, or null: a last look before the demo runs, and classes stay
     * on PHP 8.5.
     *
     * @internal
     */
    public static function missing(bool $sandboxed): ?string
    {
        foreach (get_loaded_extensions() as $extension) {
            if (in_array($extension, self::EXTENSIONS, true)) {
                continue;
            }
            $left = array_values(array_diff(get_extension_funcs($extension) ?: [], self::POSIX));
            if ($left !== []) {
                return "{$left[0]}() of the extension {$extension}";
            }
        }
        return $sandboxed || PHP_VERSION_ID < 80500 ? null : self::classLeft(!function_exists('posix_setrlimit'));
    }

    /**
     * A built-in extension whose classes reach out of the process, where they can't be taken away.
     *
     * @param bool $writes whether a demo can write files: Pdo\Sqlite loads any library it is given
     * @internal
     */
    public static function classLeft(bool $writes): ?string
    {
        foreach ([...self::CONNECT, ...($writes ? ['pdo_sqlite'] : [])] as $extension) {
            if (extension_loaded($extension)) {
                return "the extension {$extension}, whose classes reach beyond it";
            }
        }
        return null;
    }

    /** @return list<string> the files of the extensions a render uses, where they aren't part of the php program */
    private static function extensionFiles(): array
    {
        $folder = (string) ini_get('extension_dir');
        $files = [];
        foreach ([...self::EXTENSIONS, 'posix'] as $name) {
            $file = $folder . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php_' . strtolower($name) . '.dll' : strtolower($name) . '.so');
            if (extension_loaded($name) && is_file($file)) {
                $files[] = (string) realpath($file);
            }
        }
        return $files;
    }

    /** @return list<string> the start of the command that puts it in macOS's sandbox; elsewhere nothing */
    private static function macSandbox(string $dir, string $os = PHP_OS_FAMILY, string $program = self::MAC_SANDBOX): array
    {
        if ($os !== 'Darwin' || !is_executable($program)) {
            return [];
        }
        $quote = static fn (string $path): string => '"' . addcslashes($path, '"\\') . '"';
        $php = (string) realpath(self::php());
        $read = ['/System', '/usr', '/opt', '/Library/Apple', '/private/etc/localtime', '/private/var/db/timezone', '/dev', '/nix/store', dirname($php, 2), dirname($php), (string) ini_get('extension_dir')];
        $folders = implode(' ', array_map(static fn (string $path): string => '(subpath ' . $quote($path) . ')', array_filter($read, static fn (string $path): bool => $path !== '' && $path !== '/')));
        return [$program, '-p', <<<SANDBOX
            (version 1)
            (allow default)
            (deny network*)
            (deny process-fork)
            (deny process-exec*)
            (allow process-exec* (literal {$quote($php)}))
            (deny file-write*)
            (allow file-write* (literal "/dev/null") (subpath {$quote($dir)}))
            (deny file-read-data)
            (allow file-read-data (literal "/") {$folders} (subpath {$quote($dir)}))
            (deny file-map-executable (subpath {$quote($dir)}))
            SANDBOX];
    }

    /**
     * A path as the value of -d: (, ~ and others mean something there, and ' takes the settings after it as well. PHP puts
     * quotes around a value by itself, but not one that starts with a letter (C:\Program Files (x86)\php, C:\Users\O'Neil).
     */
    private static function iniValue(string $path): string
    {
        return str_starts_with($path, '/') || strpbrk($path, '(){}[]&|^~!;=\'') === false ? $path : '"' . addcslashes($path, '"\\') . '"';
    }

    /** The php command: this process's own program, unless it is PHP-FPM, Apache or phpdbg. */
    private static function php(): string
    {
        return Program::php();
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
            // (Windows deletes no file that the demo made read-only)
            @unlink($path) || (PHP_OS_FAMILY === 'Windows' && @chmod($path, 0600) && @unlink($path));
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
    public static function child(string $dir, string $by = ''): int
    {
        if (function_exists('posix_setsid')) {
            posix_setsid(); // the leader of its own process group, for kill()
        }
        $missing = $by === '' ? null : self::missing($by === 'sandboxed');
        if ($missing !== null) {
            fwrite(STDERR, "This PHP can't keep a demo to itself: it has {$missing}. Use one where that is an extension of its own (a .so or .dll file)\n");
            return 1;
        }
        // php://fd/N would open descriptors that came along from the dev server, such as the socket it listens on
        stream_wrapper_unregister('php');
        ob_start();
        try {
            // Compiled before anything of it runs: after this no file can be written
            Lyn::compileFile($dir . '/demo.lyn');
            if ($by !== '' && function_exists('posix_setrlimit')) { // PHP 8.3; it can't raise them again
                foreach ([POSIX_RLIMIT_FSIZE, POSIX_RLIMIT_CORE, POSIX_RLIMIT_NPROC] as $limit) {
                    posix_setrlimit($limit, 0, 0);
                }
            }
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

<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Http\LocalVisitor;
use RuntimeException;

/**
 * The lyn-hmr binary: pushed hot reloading. It runs in front of the dev server on the browser's port, streams
 * each change to open pages the moment a file is saved, and passes every other request to PHP. Builds exist
 * for macOS, Linux and Windows (x64 and ARM); without one, pages poll PHP for changes instead.
 *
 * Looked up in order: the LYN_HMR_BIN environment variable, bin/hmr/ in this package (where
 * `lyn hmr install` puts it), then lyn-hmr on the PATH.
 */
final class HmrBinary
{
    public const RELEASES = 'https://github.com/lynjsx/lyn-php/releases';

    public const CHECKSUMS = 'lyn-hmr-checksums.txt';

    /** The most bytes `lyn hmr install` reads of one file (a build is about 10 MB) */
    private const MAX_DOWNLOAD = 104_857_600;

    /** @var list<string> */
    public const PLATFORMS = ['darwin-arm64', 'darwin-amd64', 'linux-amd64', 'linux-arm64', 'windows-amd64', 'windows-arm64'];

    /** Set to 1 in the environment of a PHP server that `lyn serve` runs behind the binary */
    public const PROXY_ENV = 'LYN_HMR_PROXY';

    /**
     * Behind the binary, PHP sees every request come from 127.0.0.1, so a check for "is this a local client"
     * (Lyn Studio's) would let in anyone who can reach the binary: with `lyn serve --host=0.0.0.0`, the whole
     * network. The binary puts the real client's address in X-Forwarded-For, and drops any X-Forwarded-For
     * the client sent (Go's ReverseProxy with Rewrite and SetXForwarded), so it holds exactly one address. For a
     * tunnel that connects from this computer it is the tunnel's visitor, or "unknown" (hmr/visitor.go).
     * `lyn serve`'s router calls this first, to make that address REMOTE_ADDR.
     *
     * Only a request from loopback is rewritten (a client on the network can't claim to be local by sending
     * the header itself), and only when the server was started behind the binary. A request from loopback
     * without the header is a local program calling PHP's own port, and stays local. A header that isn't one
     * address gets an empty REMOTE_ADDR, which no check counts as local.
     */
    public static function trustProxiedClient(): void
    {
        if (getenv(self::PROXY_ENV) !== '1') {
            return;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($remote !== '127.0.0.1' && $remote !== '::1') {
            return;
        }
        $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
        if (!is_string($forwarded)) {
            return;
        }
        $client = trim($forwarded);
        // X_Forwarded_For and X.Forwarded.For have the same name in $_SERVER and replace the binary's own header, so a
        // client could choose its address (127.0.0.1, which opens Studio). Newer binaries drop them
        foreach (function_exists('getallheaders') ? array_keys(getallheaders()) : [] as $name) {
            if (strtolower((string) $name) !== 'x-forwarded-for' && LocalVisitor::headerName((string) $name) === 'x-forwarded-for') {
                $client = '';
            }
        }
        $_SERVER['REMOTE_ADDR'] = filter_var($client, FILTER_VALIDATE_IP) !== false ? $client : '';
    }

    /** This machine's build, such as lyn-hmr-darwin-arm64 or lyn-hmr-windows-amd64.exe. */
    public static function fileName(?string $os = null, ?string $arch = null): string
    {
        $os ??= self::os();
        $arch ??= self::arch();
        return "lyn-hmr-{$os}-{$arch}" . ($os === 'windows' ? '.exe' : '');
    }

    public static function os(): string
    {
        return ['Darwin' => 'darwin', 'Windows' => 'windows'][PHP_OS_FAMILY] ?? 'linux';
    }

    public static function arch(): string
    {
        $machine = strtolower(php_uname('m'));
        return in_array($machine, ['arm64', 'aarch64', 'armv8', 'armv8l'], true) ? 'arm64' : 'amd64';
    }

    /** Where `lyn hmr install` puts the binary. */
    public static function installDir(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'hmr';
    }

    public static function find(): ?string
    {
        $env = getenv('LYN_HMR_BIN');
        if (is_string($env) && $env !== '') {
            return is_file($env) ? $env : null;
        }
        $bundled = self::installDir() . DIRECTORY_SEPARATOR . self::fileName();
        if (is_file($bundled)) {
            return $bundled;
        }
        $name = self::os() === 'windows' ? 'lyn-hmr.exe' : 'lyn-hmr';
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_file($dir . DIRECTORY_SEPARATOR . $name)) {
                return $dir . DIRECTORY_SEPARATOR . $name;
            }
        }
        return null;
    }

    /**
     * Why `lyn serve` doesn't use the binary, and what to do about it, or null when it does.
     */
    public static function problem(string $binary): ?string
    {
        if (self::isCurrent($binary)) {
            return null;
        }
        $why = self::version($binary) === null
            ? "{$binary} doesn't run on this machine"
            : "{$binary} is older than this Lyn: it doesn't watch .lphp files, or can't tell the visitors of a tunnel from you";
        return $why . ', so it isn\'t used: pages poll for changes. '
            . (getenv('LYN_HMR_BIN') === $binary
                ? 'LYN_HMR_BIN names it: replace that file, or unset LYN_HMR_BIN and run `lyn hmr install`.'
                : 'Update it with `lyn hmr install`.');
    }

    /** The binary's version line ("lyn-hmr v1.2.0 (protocol 1)"), or null if it doesn't run here. */
    public static function version(string $binary): ?string
    {
        $out = [];
        @exec(escapeshellarg($binary) . ' -version 2>&1', $out, $code);
        return $code === 0 && isset($out[0]) ? trim($out[0]) : null;
    }

    /**
     * Whether the binary is new enough for this Lyn: it watches .lphp files too, and tells PHP who a tunnel (ngrok,
     * cloudflared) connects for. Behind an older one, visitors of a tunnel that asks for localhost look like the
     * developer, to whom Lyn Studio is open.
     */
    public static function isCurrent(string $binary): bool
    {
        return preg_match('/\(protocol (\d+)\)/', self::version($binary) ?? '', $m) === 1 && (int) $m[1] >= 3;
    }

    /**
     * The command that serves the browser at $listen, pushes changes to what $hmr watches, and passes other
     * requests to $upstream, after starting $server (the PHP server command) if given.
     *
     * @param list<string> $server
     * @return list<string>
     */
    public static function command(string $binary, Hmr $hmr, string $listen, ?string $upstream, array $server = [], bool $quiet = true): array
    {
        $command = [$binary, '-listen', $listen];
        if ($upstream !== null) {
            array_push($command, '-upstream', $upstream);
        }
        if ($quiet) {
            $command[] = '-quiet';
        }
        foreach ($hmr->watchList() as $kind => $paths) {
            foreach ($paths as $path) {
                array_push($command, '-' . $kind, $path);
            }
        }
        if ($server !== []) {
            $command[] = '--';
            array_push($command, ...$server);
        }
        return $command;
    }

    /** A free TCP port on 127.0.0.1, for the PHP server behind the binary. */
    public static function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException("No free port for the PHP server: {$error}");
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * Runs a command in the foreground with this terminal, and returns its exit code. Ctrl+C reaches the
     * command (which stops its own server); this process waits for it rather than dying first.
     *
     * @param list<string> $command
     */
    public static function run(array $command): int
    {
        $hosts = \Lyn\Config\Env::get('LYN_STUDIO_HOSTS');
        if (is_string($hosts) && $hosts !== '' && getenv('LYN_STUDIO_HOSTS') === false) {
            putenv('LYN_STUDIO_HOSTS=' . $hosts); // from .env: the binary refuses other Host names, and can't read it
        }
        $process = null;
        if (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
            // Ctrl+C (SIGINT) already reaches the whole terminal group; a SIGTERM to this process alone (a
            // process manager) is passed on, so the binary stops the PHP server it started.
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, static function (): void {});
            pcntl_signal(SIGTERM, static function () use (&$process): void {
                if (is_resource($process)) {
                    proc_terminate($process, SIGTERM);
                }
            });
        } elseif (function_exists('sapi_windows_set_ctrl_handler')) {
            @sapi_windows_set_ctrl_handler(static function (): void {}, true);
        }
        // Standard input and output are this terminal's (passing STDOUT would rewind a log file); what the
        // command writes to stderr, the PHP server's log among it, goes through serverLog()
        // A path that isn't an executable fails here on every PHP: before 8.3, proc_open() forks first, so a
        // missing binary still gives a process (exit code 127) instead of an error
        $direct = str_contains($command[0], '/') || str_contains($command[0], DIRECTORY_SEPARATOR);
        $process = $direct && !is_executable($command[0])
            ? false
            : @proc_open($command, [2 => ['pipe', 'w']], $pipes); // (its warning would only repeat the error below)
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start ' . $command[0]);
        }
        $log = $pipes[2];
        stream_set_blocking($log, false);
        $pending = '';
        $pass = static function (string $chunk, bool $end = false) use (&$pending): void {
            $pending .= $chunk;
            $lines = explode("\n", $pending);
            $pending = $end ? '' : (string) array_pop($lines);
            foreach ($lines as $line) {
                $shown = self::serverLog($line);
                if ($shown !== null && ($shown !== '' || !$end)) {
                    fwrite(STDERR, $shown . "\n");
                }
            }
        };
        // Wait in steps rather than in proc_close(), which blocks signal handlers until the command exits
        do {
            $status = proc_get_status($process);
            $read = [$log];
            $none = null;
            if (@stream_select($read, $none, $none, 0, 100_000) > 0) {
                $pass((string) fread($log, 65536));
            }
        } while ($status['running']);
        $pass((string) stream_get_contents($log), true);
        fclose($log);
        proc_close($process);
        return $status['exitcode'];
    }

    /**
     * A line of the dev server's log as it is shown, or null to leave it out: PHP's built-in server reports every
     * connection it accepts and closes, and the private port it listens on behind lyn-hmr, none of which says
     * anything about the app. Requests are shown without the port they came from; anything else as it is.
     */
    public static function serverLog(string $line): ?string
    {
        $date = '\[[^\]]+\]';
        $client = '(?:\[[0-9a-fA-F:.]+\]|[0-9.]+|[0-9a-fA-F:]+):\d+';
        if (preg_match("/^{$date} {$client} (?:Accepted|Closing|Closed without sending a request\b.*)\r?$/", $line) === 1
            || preg_match("/^{$date} PHP \S+ Development Server \(.*\) started\r?$/", $line) === 1) {
            return null;
        }
        return (string) preg_replace("/^({$date}) {$client} (\[\d{3}\]: )/", '$1 $2', $line);
    }

    /**
     * Downloads this machine's build from the project's GitHub releases (or the mirror in LYN_HMR_RELEASES,
     * laid out the same way) and checks it against the release's SHA-256 checksums.
     *
     * @param string|null $release a tag such as v1.2.0; the latest release when null
     * @return string the installed path
     */
    public static function install(?string $release = null, ?string $dir = null, ?string $os = null, ?string $arch = null): string
    {
        $name = self::fileName($os, $arch);
        $releases = rtrim((string) (getenv('LYN_HMR_RELEASES') ?: self::RELEASES), '/'); // a mirror, if set
        $base = $releases . ($release === null ? '/latest/download/' : '/download/' . rawurlencode($release) . '/');
        $sums = self::download($base . self::CHECKSUMS);
        $binary = self::download($base . $name);

        $expected = null;
        foreach (preg_split('/\R/', $sums) ?: [] as $line) {
            if (preg_match('/^([0-9a-f]{64})\s+\*?(\S+)$/i', trim($line), $m) && $m[2] === $name) {
                $expected = strtolower($m[1]);
            }
        }
        if ($expected === null) {
            throw new RuntimeException("The release has no checksum for {$name}");
        }
        if (!hash_equals($expected, hash('sha256', $binary))) {
            throw new RuntimeException("{$name} doesn't match its checksum; not installed");
        }

        $dir ??= self::installDir();
        // (@: PHP's warnings would only repeat these errors)
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException("Can't create {$dir}");
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        $tmp = $path . '.download';
        if (@file_put_contents($tmp, $binary) === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("Can't write {$path}");
        }
        @chmod($path, 0755);
        return $path;
    }

    private static function download(string $url): string
    {
        // GitHub answers a release's download with a redirect to the release's own address, then to where the file is
        // stored. Any other redirect (a repository renamed or taken over, another host) is refused.
        for ($hop = 0, $at = $url; $hop <= 5; $hop++, $at = $next) {
            $context = stream_context_create([
                'http' => ['follow_location' => 0, 'timeout' => 60, 'user_agent' => 'lyn-hmr-installer', 'ignore_errors' => true],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
            ]);
            $body = @file_get_contents($at, false, $context, 0, self::MAX_DOWNLOAD + 1);
            $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
            $status = 0;
            $next = null;
            foreach ($headers ?? [] as $header) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m)) {
                    $status = (int) $m[1];
                } elseif (preg_match('/^Location:\s*(\S+)/i', $header, $m)) {
                    $next = $m[1];
                }
            }
            if ($next === null || !in_array($status, [301, 302, 303, 307, 308], true)) {
                break;
            }
            if (str_starts_with($next, '/') && !str_starts_with($next, '//')) {
                $next = substr($at, 0, strcspn($at, '/', (int) strpos($at, '://') + 3) + (int) strpos($at, '://') + 3) . $next;
            }
            if (!self::sameOwner($at, $next)) {
                throw new RuntimeException("Download failed ({$url} redirects to {$next}, which belongs to someone else)");
            }
        }
        if (is_string($body) && strlen($body) > self::MAX_DOWNLOAD) {
            throw new RuntimeException("Download failed ({$url}: larger than " . self::MAX_DOWNLOAD . ' bytes)');
        }
        if ($body === false || $status !== 200) {
            throw new RuntimeException("Download failed ({$url}" . ($status ? ": HTTP {$status}" : '') . ')');
        }
        return $body;
    }

    /** Whether a redirect from $from to $to stays with the same host (on GitHub, the same owner too) or GitHub's storage. */
    private static function sameOwner(string $from, string $to): bool
    {
        $parts = static function (string $url): array {
            $p = parse_url($url) ?: [];
            return [strtolower(($p['scheme'] ?? '') . '://' . ($p['host'] ?? '') . ':' . ($p['port'] ?? '')), isset($p['user']), explode('/', $p['path'] ?? '/')[1] ?? ''];
        };
        [$fromHost, , $fromOwner] = $parts($from);
        [$toHost, $hasUser, $toOwner] = $parts($to);
        if ($hasUser) {
            return false;
        }
        $github = $fromHost === 'https://github.com:';
        return ($fromHost === $toHost && (!$github || strcasecmp($fromOwner, $toOwner) === 0))
            || ($github && preg_match('#^https://(?:release-assets|objects)\.githubusercontent\.com:$#', $toHost) === 1);
    }
}

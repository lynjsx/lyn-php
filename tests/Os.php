<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Runtime\Program;

/** What differs between the systems the tests run on. On Windows, windows.php is loaded as well. */
final class Os
{
    public const WINDOWS = PHP_OS_FAMILY === 'Windows';

    /** The file that takes everything and has nothing in it. */
    public const NOTHING = self::WINDOWS ? 'NUL' : '/dev/null';

    /** Node's program, or '' when there is none. */
    public static function node(): string
    {
        return (string) Program::find('node');
    }

    /**
     * Runs a command and waits for it.
     *
     * @param list<string>|string $command a list is started without a shell, so nothing in it needs quotes
     * @param array<string, string> $env added to this process's environment
     * @return array{string, int} what it printed (errors too), and its exit code
     */
    public static function run(array|string $command, array $env = [], ?string $in = null): array
    {
        $process = proc_open($command, [['file', self::NOTHING, 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $in, $env + getenv());
        if (!is_resource($process)) {
            return ['', -1];
        }
        $said = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [$said, proc_close($process)];
    }

    /**
     * Runs a PHP script (or, with -r, code) in a process of its own. The coverage report counts the script's lines.
     *
     * @param list<string> $arguments the script and what it gets
     * @param array<string, string> $env
     * @return array{string, int}
     */
    public static function php(array $arguments, array $env = [], ?string $in = null): array
    {
        $counted = (string) getenv('LYN_PHP_COVERAGE') !== '';
        return self::run($counted ? Assert::phpCommand() . ' ' . implode(' ', array_map(escapeshellarg(...), $arguments)) : [Assert::php(), ...$arguments], $env, $in);
    }

    /**
     * Ends a program a test started and the ones that it started itself, and only those: `lyn serve` has a php -S.
     *
     * @param resource $process
     */
    public static function stop($process): void
    {
        if (!is_resource($process)) {
            return; // stopped already
        }
        $status = proc_get_status($process);
        $list = self::WINDOWS ? ['powershell', '-NoProfile', '-Command', "(Get-CimInstance Win32_Process -Filter 'ParentProcessId={$status['pid']}').ProcessId"]
            : ['pgrep', '-P', (string) $status['pid']];
        foreach ($status['running'] ? array_filter(array_map(intval(...), explode("\n", self::run($list)[0]))) : [] as $pid) {
            self::run(self::WINDOWS ? ['taskkill', '/F', '/PID', (string) $pid] : ['kill', (string) $pid]);
        }
        proc_terminate($process);
        proc_close($process);
    }

    /**
     * The variables that make $folder a PHP process's folder for temporary files.
     *
     * @return array{TMPDIR: string, TMP: string, TEMP: string}
     */
    public static function temp(string $folder): array
    {
        return ['TMPDIR' => $folder, 'TMP' => $folder, 'TEMP' => $folder]; // (the last two are Windows's)
    }

    /** What is in the files that $pattern finds, one after the other. */
    public static function contents(string $pattern): string
    {
        return implode('', array_map(file_get_contents(...), glob($pattern) ?: []));
    }

    /**
     * What the other end of a socket sent, when it won't send more.
     *
     * @param resource $socket
     */
    public static function received($socket): string
    {
        stream_set_blocking($socket, false);
        $out = (string) stream_get_contents($socket);
        // (over TCP the last of it may still be on its way)
        for ($quiet = 0; self::WINDOWS && $quiet < 5 && !feof($socket); $quiet = $more === '' ? $quiet + 1 : 0) {
            usleep(10_000);
            $out .= $more = (string) stream_get_contents($socket);
        }
        fclose($socket);
        return $out;
    }

    /** Deletes a folder and everything in it, also what a test made read-only. Never follows a link. */
    public static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            if (!@unlink($path) && self::WINDOWS) {
                @chmod($path, 0666); // (a read-only file isn't deleted there; a link to a folder is a folder)
                @unlink($path) || @rmdir($path);
            }
            return;
        }
        @chmod($path, 0700);
        foreach (array_diff(@scandir($path) ?: [], ['.', '..']) as $name) {
            self::remove($path . '/' . $name);
        }
        @rmdir($path);
    }

    /**
     * Makes a symbolic link; false where this account may not (Windows, without developer mode or an administrator).
     * Anywhere else a link that can't be made is an error.
     */
    public static function link(string $target, string $link): bool
    {
        if (!self::WINDOWS) {
            return symlink($target, $link) ?: throw new \RuntimeException("Can't make the link {$link}");
        }
        return @symlink($target, $link); // (nor one to a file that isn't there: PHP on Windows has to know if it is a folder)
    }

    /**
     * Two sockets that are connected to each other.
     *
     * @return array{resource, resource}
     */
    public static function sockets(): array
    {
        if (!self::WINDOWS) {
            return stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new \RuntimeException('No socket pair');
        }
        // (Windows has them only for TCP, and PHP's stream_socket_pair() fails with these there)
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $one = stream_socket_client('tcp://' . stream_socket_get_name($server, false));
        $other = stream_socket_accept($server, 5);
        fclose($server);
        return [$one, $other];
    }

    /** The mode of a file or folder has to be $mode. Windows has no such bits: who may read is inherited from the folder. */
    public static function assertMode(int $mode, string $path, string $message = ''): void
    {
        clearstatcache(true, $path);
        Assert::true(file_exists($path), "{$path} is there");
        if (!self::WINDOWS) {
            Assert::same(sprintf('%04o', $mode), sprintf('%04o', fileperms($path) & 0777), $message !== '' ? $message : $path);
        }
    }
}

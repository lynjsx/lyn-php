<?php

declare(strict_types=1);

namespace Lyn\Dev;

use InvalidArgumentException;
use Lyn\Project;
use Lyn\Runtime\PrivateDir;
use Lyn\Schedule\Schedule;
use Lyn\Schedule\Task;

/**
 * Lyn Studio's Schedules page: the scheduled tasks with what is known of their runs, and Run now.
 *
 * Run now starts `lyn schedule:run` for one task, a process of its own: the task runs as it does from the scheduler
 * (nobody is signed in, there is no request), one that calls exit() or crashes doesn't take the dev server along, and a
 * long one goes on when Studio has stopped waiting.
 *
 * @internal
 */
final class TaskRuns
{
    /** Seconds Studio waits for the end; php -S answers nobody else in that time, unless it has several workers */
    private const WAIT = 30.0;
    private const WAIT_ALONE = 3.0;

    public function __construct(private readonly ?float $wait = null)
    {
    }

    /**
     * What schedules/run takes: the task's position and name, so that the id of a task that was moved or renamed since
     * finds nothing rather than another one.
     */
    public static function id(int $index, Task $task): string
    {
        return $index . ':' . Text::utf8($task->name);
    }

    public static function find(string $id): ?Task
    {
        foreach (Schedule::all() as $index => $task) {
            if (self::id($index, $task) === $id) {
                return $task;
            }
        }
        return null;
    }

    /** @return list<array<string, mixed>> */
    public static function list(ActivityStore $store): array
    {
        $runs = $store->runs();
        $tasks = Schedule::all();
        $keys = ActivityStore::taskKeys($tasks);
        $out = [];
        foreach ($tasks as $index => $task) {
            $next = null;
            $problem = $task->problem();
            if ($problem === null) {
                try {
                    $next = $task->nextRunDate()->getTimestamp();
                } catch (InvalidArgumentException) {
                    // never, or not within four years
                }
            }
            $out[] = [
                'id' => self::id($index, $task),
                'name' => $task->name,
                'description' => $task->description === '' ? null : $task->description,
                'expression' => $task->expression,
                'timezone' => $task->timezone ?? date_default_timezone_get(),
                'problem' => $problem === null ? null : Mask::message($problem),
                'nextRun' => $next,
                'running' => $runs[$keys[$index]]['running'] ?? false,
                'lastRun' => $runs[$keys[$index]]['last'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * Runs the task and waits for its end, but not for ever.
     *
     * @return array{ok: bool, status: 'ran'|'failed'|'skipped'|'running', durationMs: int|float|null, error: ?string}
     */
    public function run(Project $project, string $id): array
    {
        $config = $project->basePath() . DIRECTORY_SEPARATOR . 'lyn.json';
        if (!is_file($config)) {
            return self::failed('Studio runs a task as `lyn schedule:run` does, and that needs a lyn.json: there is none in ' . $project->basePath());
        }
        $alone = PHP_SAPI === 'cli-server' && (int) getenv('PHP_CLI_SERVER_WORKERS') < 2;
        $until = microtime(true) + ($this->wait ?? ($alone ? self::WAIT_ALONE : self::WAIT));
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < self::WAIT + 30) { // (0 is no limit: a process that has none must not get one)
            @set_time_limit((int) self::WAIT + 30);
        }

        // The id goes in a file and the result comes back in it: a name can have characters that a command line can't
        $folder = PrivateDir::temp('task-runs') . DIRECTORY_SEPARATOR;
        self::removeOld($folder);
        $file = $folder . bin2hex(random_bytes(12)) . '.json';
        file_put_contents($file, (string) json_encode(['id' => $id]));
        $log = fopen('php://stderr', 'w'); // what the task prints is for the server's log
        $null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'];
        $process = function_exists('proc_open')
            ? @proc_open([...self::withoutSockets(), self::php(), dirname(__DIR__, 2) . '/bin/lyn', 'schedule:run', $config, '--studio=' . $file], [$null, $log, $log], $pipes) : false;
        if (!is_resource($process)) {
            @unlink($file);
            return self::failed('php can\'t be started, so the task didn\'t run (is proc_open in disable_functions?)');
        }
        while (($status = proc_get_status($process))['running'] && microtime(true) < $until) {
            usleep(10_000);
        }
        $result = self::collect($file, $status['running']);
        if (is_array($result) && isset($result['status'])) {
            return ['ok' => $result['status'] === 'ran', 'status' => $result['status'], 'durationMs' => $result['durationMs'], 'error' => $result['error']];
        }
        if ($status['running']) {
            return ['ok' => true, 'status' => 'running', 'durationMs' => null, 'error' => null];
        }
        return self::failed('The task ended its process (' . ($status['signaled'] ? 'signal ' . $status['termsig'] : 'exit code ' . $status['exitcode']) . ')');
    }

    /**
     * The files of servers that died while they waited: nobody reads them any more. A server waits half a minute, and a
     * process reads its request before it starts the app.
     */
    private static function removeOld(string $folder): void
    {
        foreach (glob($folder . '*.json') ?: [] as $file) {
            if (@filemtime($file) < time() - 3600) {
                @unlink($file);
            }
        }
    }

    /**
     * What the process of run() said, when Studio stops waiting for it, and the end of the file: a process that goes on
     * finds out that nobody waits for its result. But one that hasn't read yet which task it is for still has to, on a
     * busy computer; it deletes the file then.
     */
    private static function collect(string $file, bool $running): mixed
    {
        $handle = @fopen($file, 'r+');
        if ($handle === false) {
            return null; // the task cleared the folder for temporary files
        }
        flock($handle, LOCK_EX);
        $said = json_decode((string) stream_get_contents($handle), true);
        $unread = $running && isset($said['id']);
        if ($unread) {
            self::write($handle, ['id' => $said['id'], 'alone' => true]);
        }
        fclose($handle);
        $unread || @unlink($file);
        return $said;
    }

    /**
     * The id of the task that the process of run() is for. It is read before the app starts: that can take longer than
     * Studio waits.
     */
    public static function take(string $file): string
    {
        $handle = @fopen($file, 'r+');
        if ($handle === false) {
            return '';
        }
        flock($handle, LOCK_EX);
        $request = json_decode((string) stream_get_contents($handle), true);
        ftruncate($handle, 0); // read
        fclose($handle);
        if (($request['alone'] ?? null) === true) {
            @unlink($file);
        }
        return is_array($request) && is_string($request['id'] ?? null) ? $request['id'] : '';
    }

    /** What the process of run() does for the task that take() gave, after the project's bootstrap file has registered it. */
    public static function child(Project $project, string $file, string $id): void
    {
        $task = self::find($id);
        if ($task === null) {
            self::answer($file, self::failed('`lyn schedule:run` doesn\'t know this task: register it in the file that "bootstrap" in lyn.json names'));
            return;
        }
        // One Run now of a task at a time, also of a task that may overlap: a second click is a mistake
        $lock = fopen(PrivateDir::temp('task-runs') . DIRECTORY_SEPARATOR . sha1($project->basePath() . "\n" . $id) . '.lock', 'ce');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            self::answer($file, ['status' => 'skipped', 'durationMs' => null, 'error' => 'Not run: it is still running']);
            return;
        }
        $result = Schedule::runNow($task, static fn () => fclose($lock));
        self::answer($file, match ($result['status']) {
            'ran' => ['status' => 'ran', 'durationMs' => $result['durationMs'], 'error' => null],
            'failed' => ['status' => 'failed', 'durationMs' => $result['durationMs'], 'error' => ActivityStore::reason($result['error'])],
            default => ['status' => 'skipped', 'durationMs' => null, 'error' => 'Not run: it is still running'],
        });
    }

    /** @param array<string, mixed> $result */
    private static function answer(string $file, array $result): void
    {
        $handle = @fopen($file, 'r+'); // (not made again when Studio has stopped waiting and deleted it)
        if ($handle !== false) {
            flock($handle, LOCK_EX);
            self::write($handle, $result);
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     * @param array<string, mixed> $data what is in the file from now on
     */
    private static function write($handle, array $data): void
    {
        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, (string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return array{ok: false, status: 'failed', durationMs: null, error: string} */
    private static function failed(string $error): array
    {
        return ['ok' => false, 'status' => 'failed', 'durationMs' => null, 'error' => $error];
    }

    /**
     * What to put before a command so that it doesn't get the web server's open sockets. `php -S` hands on the one it
     * listens on: while a long task ran, a restarted `lyn serve` would find its port taken. PHP can't close them, a
     * shell can: bash all of them, some others (dash) only those up to 9. That is where the server's socket is, unless
     * the program that started `lyn serve` left it files of its own.
     *
     * @return list<string>
     */
    private static function withoutSockets(): array
    {
        $shells = PHP_OS_FAMILY === 'Windows' ? [] : array_filter(['/bin/bash', '/usr/bin/bash', '/usr/local/bin/bash', '/bin/sh'], is_executable(...));
        // (a shell that can't close number 10 takes it for a command's name and ends, so that is tried in a ( ) first)
        return $shells === [] ? [] : [reset($shells), '-c', 'for f in 3 4 5 6 7 8 9 /dev/fd/*; do f=${f##*/}; case $f in [3-9]) eval "exec $f>&-";; '
            . '[1-9][0-9]*) (eval "exec $f>&-") 2>/dev/null && eval "exec $f>&-";; esac; done; exec "$@"', 'sh'];
    }

    /** The php command: this process's own program, unless it is PHP-FPM, Apache or phpdbg. */
    private static function php(): string
    {
        return in_array(PHP_SAPI, ['cli', 'cli-server'], true) ? PHP_BINARY : PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Db\Db;
use Lyn\Runtime\RpcError;
use PDO;
use Throwable;

/**
 * Runs a statement of Lyn Studio's SQL runner on a SQLite file in a php process of its own, and stops that process when
 * the statement takes too long.
 *
 * PHP can't interrupt SQLite: max_execution_time is looked at between PHP's own instructions, and a query that never ends
 * has none. Two seconds after the limit PHP then ends the whole process, which is the dev server. A process that only
 * runs the statement can be stopped: SQLite undoes what it had written when the file is opened next.
 *
 * It isn't for a database in memory, one with temporary tables or an open transaction (only this connection has those),
 * nor for a statement that can't be prepared there, such as one with a function the app added to its connection.
 *
 * @internal
 */
final class SqlProcess
{
    /** Seconds a statement may take, as long as PHP's own limit for a request */
    public static float $seconds = 30.0;

    private const LATE = 'too late';

    /** Settings of the connection that change what a statement does */
    private const SETTINGS = ['foreign_keys', 'busy_timeout', 'recursive_triggers', 'trusted_schema', 'query_only'];

    /**
     * The first $keep rows of a read and how many there are, or the rows a write changed; null when it has to run on the
     * app's own connection. Nothing was run then.
     *
     * @return ?array{rows: list<array<string, mixed>>, count: int, open: bool}
     */
    public static function run(string $sql, bool $write, int $keep, string $connection = 'default'): ?array
    {
        if (Db::driver($connection) !== 'sqlite' || !function_exists('proc_open')) {
            return null;
        }
        // Out of WAL mode is only possible while nobody else has the file open, and the app's connection has
        if ($write && preg_match('/^(?:\s|--[^\n]*\n|\/\*.*?\*\/)*PRAGMA\b.*\bjournal_mode\b/is', $sql) === 1) {
            return null;
        }
        $pdo = Db::pdo($connection);
        $files = self::files($pdo);
        if ($files === null || !self::canRunElsewhere($pdo, $write)) {
            return null;
        }
        $settings = [];
        foreach (self::SETTINGS as $name) {
            $value = $pdo->query("PRAGMA {$name}")->fetchColumn();
            if ($value !== false) { // (an SQLite that doesn't know it)
                $settings[$name] = (int) $value;
            }
        }
        $mark = "\n" . bin2hex(random_bytes(12)) . "\n"; // php may print something of its own first
        return self::answer(self::start(serialize([$sql, $write, $keep, $files, $settings, $mark, (string) ini_get('open_basedir')])), $mark);
    }

    /** @return ?array<string, string> the file of each database of the connection by its name; null when one has none */
    private static function files(PDO $pdo): ?array
    {
        $files = [];
        foreach ($pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((string) $row['file'] === '') {
                return null;
            }
            $files[(string) $row['name']] = (string) $row['file'];
        }
        return isset($files['main']) ? $files : null;
    }

    /** Not when a transaction is open on the connection, nor for a write when the app opened the file for reading only. */
    private static function canRunElsewhere(PDO $pdo, bool $write): bool
    {
        try {
            $pdo->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
        } catch (\PDOException $e) {
            return ($e->errorInfo[1] ?? null) === 5; // another process is writing: the statement waits for it as well
        }
        try {
            if ($write) { // (a file opened for reading refuses this and not the BEGIN)
                $pdo->exec('PRAGMA user_version = ' . (int) $pdo->query('PRAGMA user_version')->fetchColumn());
            }
            return true;
        } catch (\PDOException) {
            return false;
        } finally {
            $pdo->exec('ROLLBACK');
        }
    }

    /** @return array{0: string, 1: ?string} what the process printed, and how it ended when that wasn't well */
    private static function start(string $request): array
    {
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0) { // (0 is no limit: a process that has none must not get one)
            @set_time_limit((int) ceil(self::$seconds) + $limit);
        }
        $in = tmpfile();
        $out = tmpfile();
        if ($in === false || $out === false) {
            return ['', null];
        }
        fwrite($in, $request);
        rewind($in);
        // (when the server is stopped meanwhile, hard_timeout ends a statement that nobody waits for any more)
        $process = @proc_open([...TaskRuns::withoutSockets(), TaskRuns::php(), '-d', 'display_errors=stderr', '-d', 'hard_timeout=1',
            '-d', 'memory_limit=' . ini_get('memory_limit'), '-r', 'require $argv[1]; \Lyn\Dev\SqlProcess::main((int) $argv[2]);', '--', __FILE__,
            (string) ((int) ceil(self::$seconds) + 5)], [$in, $out, fopen('php://stderr', 'w')], $pipes);
        if (!is_resource($process)) {
            return ['', null];
        }
        $until = hrtime(true) + (int) (self::$seconds * 1e9);
        for ($wait = 1_000; ($status = proc_get_status($process))['running']; $wait = min(20_000, $wait * 2)) {
            if (hrtime(true) >= $until) {
                proc_terminate($process, 9);
                proc_close($process);
                rewind($out);
                return [(string) stream_get_contents($out), self::LATE];
            }
            usleep($wait);
        }
        proc_close($process);
        rewind($out);
        return [(string) stream_get_contents($out), $status['signaled'] ? "signal {$status['termsig']}" : ($status['exitcode'] === 0 ? null : "exit code {$status['exitcode']}")];
    }

    /**
     * @param array{0: string, 1: ?string} $ended
     * @return ?array{rows: list<array<string, mixed>>, count: int, open: bool}
     */
    private static function answer(array $ended, string $mark): ?array
    {
        $parts = explode($mark, $ended[0], 3);
        $answer = isset($parts[2]) ? @unserialize($parts[2], ['allowed_classes' => false]) : null; // (whole, or stopped while it wrote)
        if (!is_array($answer)) {
            if ($ended[1] === self::LATE) {
                throw new RpcError('Stopped: the statement took longer than ' . self::$seconds . ' seconds. What it wrote is undone', 422);
            }
            if (count($parts) < 2) {
                return null; // it never came to running the statement
            }
            throw new RpcError('The statement ended its process (' . ($ended[1] ?? 'without an answer') . '), see the server\'s log', 500);
        }
        if (isset($answer['error'])) {
            $error = new \PDOException($answer['error'][0]);
            $error->errorInfo = $answer['error'][1];
            throw $error;
        }
        return $answer;
    }

    /**
     * What the process does: the statement on standard input, its answer to standard output. The answer's mark comes once
     * when the statement is about to run, and a second time before what came of it.
     */
    public static function main(int $seconds): void
    {
        set_time_limit($seconds);
        [$sql, $write, $keep, $files, $settings, $mark, $folders] = unserialize((string) stream_get_contents(STDIN), ['allowed_classes' => false]);
        if ((string) ini_get('open_basedir') !== $folders && ini_set('open_basedir', $folders) === false) {
            return; // (one given to the server alone holds for ATTACH too)
        }
        try {
            $pdo = new PDO('sqlite:' . $files['main'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
            foreach (array_diff_key($files, ['main' => '']) as $name => $file) {
                $pdo->exec('ATTACH DATABASE ' . $pdo->quote($file) . ' AS "' . str_replace('"', '""', (string) $name) . '"');
            }
            foreach ($write ? $settings : ['query_only' => 1] + $settings as $name => $value) {
                $pdo->exec("PRAGMA {$name} = {$value}");
            }
            $statement = $pdo->prepare($sql);
        } catch (Throwable) {
            return; // the app's own connection says what is wrong, or can do it
        }
        echo $mark;
        flush();
        try {
            $statement->execute();
            $rows = [];
            $count = $statement->rowCount();
            if (!$write) {
                for ($count = 0; ($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false; $count++) {
                    if ($count < $keep) {
                        $rows[] = $row;
                    }
                }
            }
            $statement->closeCursor();
            $answer = ['rows' => $rows, 'count' => $count, 'open' => self::isOpen($pdo)];
        } catch (Throwable $e) {
            $answer = ['error' => [$e->getMessage(), $e instanceof \PDOException ? $e->errorInfo : null]];
        }
        echo $mark, serialize($answer);
    }

    /** Whether the statement left a transaction open. (inTransaction() doesn't know one that SQL began in every PHP.) */
    public static function isOpen(PDO $pdo): bool
    {
        try {
            $pdo->exec('BEGIN');
        } catch (\PDOException) {
            $pdo->exec('ROLLBACK');
            return true;
        }
        $pdo->exec('ROLLBACK');
        return false;
    }
}

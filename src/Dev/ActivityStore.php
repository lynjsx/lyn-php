<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Config\Env;
use Lyn\Mail\Message;
use Lyn\Runtime\PrivateDir;
use Lyn\Schedule\Task;
use Throwable;

/**
 * What Lyn Studio keeps itself so that its Activity pages have something to show: the last mails, and the last run of
 * each scheduled task. In files in the cache folder (.lyn-cache/studio), because mail is mostly sent by `lyn queue:work`
 * and tasks run in `lyn schedule:work`, which are other processes than the dev server.
 *
 * Mails hold sign-in and reset links and people's addresses, so nothing is kept unless all of this is so:
 *
 *  - it isn't production;
 *  - on.json says so, for this machine and a time that isn't over. The dev server writes it when it starts, and each
 *    request that Studio answers makes it last 24 hours from then. A process without APP_ENV can't tell where it is, and
 *    a folder copied to a server would go on collecting mail there;
 *  - the process is a web server or one of the `lyn` commands (keepIn()), not a test run.
 *
 * Keeping never changes what the app does: every failure here is silent, and no lock is waited for longer than half a second.
 *
 * @internal
 */
final class ActivityStore
{
    private const SECONDS = 86_400;
    private const MAILS = 50;
    private const MAIL_BYTES = 8 * 1024 * 1024;
    private const BODY_BYTES = 256 * 1024;
    private const CHARACTERS = 1000;
    private const ITEMS = 100;

    /** What a kept mail must have to be shown, and its type */
    private const MAIL = [
        'sentAt' => 'is_int', 'from' => '?is_string', 'replyTo' => '?is_string', 'to' => 'is_array', 'cc' => 'is_array',
        'bcc' => 'is_array', 'recipients' => 'is_int', 'subject' => 'is_string', 'transport' => 'is_string',
        'status' => 'is_string', 'error' => '?is_string', 'text' => '?is_string', 'html' => '?is_string', 'cut' => 'is_bool',
        'headers' => 'is_array', 'attachments' => 'is_array',
    ];

    private static ?self $keepIn = null;

    private readonly string $dir;

    public function __construct(string $cacheDir)
    {
        $this->dir = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . 'studio';
    }

    /** From now on this process keeps mails and runs in $cacheDir, as long as keeping() finds that it may. */
    public static function keepIn(?string $cacheDir): void
    {
        self::$keepIn = $cacheDir === null ? null : new self($cacheDir);
    }

    /** The store of this process, or null when it keeps nothing (which includes: any more). */
    public static function keeping(): ?self
    {
        $store = self::$keepIn;
        if ($store === null || Env::isProduction()) {
            return null;
        }
        $on = self::json($store->dir . '/on.json');
        if ($on === null || !is_int($on['until'] ?? null)) {
            return null;
        }
        if ($on['until'] <= time()) {
            $store->clearMails(); // nobody looks at them any more
            return null;
        }
        return ($on['machine'] ?? null) === gethostname() && PrivateDir::isPrivate($store->dir) ? $store : null;
    }

    /** Says that Studio is in use here, for the next 24 hours. */
    public function renew(): void
    {
        if (Env::isProduction()) {
            return;
        }
        $until = time() + self::SECONDS;
        $on = self::json($this->dir . '/on.json');
        if (($on['machine'] ?? null) === gethostname() && is_int($on['until'] ?? null) && abs($on['until'] - $until) < 60) {
            return; // (a page of Studio makes several requests)
        }
        if ($this->folder('') !== null) {
            self::write($this->dir . '/on.json', ['machine' => gethostname(), 'until' => $until]);
        }
    }

    // --------------------------------------------------------------------------------------------- mails

    /**
     * Keeps a message the mailer handed to its transport.
     *
     * @param 'sent'|'logged'|'failed' $status
     */
    public function addMail(Message $message, string $transport, string $status, float $at, ?string $error = null): void
    {
        try {
            $dir = $this->folder('mail');
            if ($dir === null) {
                return;
            }
            $short = static fn (string $text): string => Text::cut(Text::start($text, 4 * self::CHARACTERS)[0], self::CHARACTERS); // (4 bytes at most for each)
            $address = static fn (array $a): string => $short(($a['name'] ?? null) !== null ? "{$a['name']} <{$a['email']}>" : (string) $a['email']);
            $addresses = static fn (array $list): array => array_map($address, array_values(array_slice($list, 0, self::ITEMS)));
            [$text, $textCut] = Text::start((string) $message->text, self::BODY_BYTES);
            [$html, $htmlCut] = Text::start((string) $message->html, self::BODY_BYTES);
            $headers = [];
            foreach (array_slice($message->otherHeaders(), 0, self::ITEMS) as [$name, $value]) {
                $headers[] = ['name' => $short($name), 'value' => $short($value)];
            }
            self::write($dir . '/' . self::stamp($at) . '.json', [
                'sentAt' => (int) $at,
                'from' => $message->from === null ? null : $address($message->from),
                'replyTo' => $message->replyTo === null ? null : $address($message->replyTo),
                'to' => $addresses($message->to),
                'cc' => $addresses($message->cc),
                'bcc' => $addresses($message->bcc),
                'recipients' => count($message->to) + count($message->cc) + count($message->bcc),
                'subject' => $short($message->subject),
                'transport' => $short($transport),
                'status' => $status,
                'error' => $error === null ? null : Mask::message($error),
                'text' => $text === '' ? null : $text,
                'html' => $html === '' ? null : $html,
                'cut' => $textCut || $htmlCut,
                'headers' => $headers,
                'attachments' => array_map(static fn (array $a): array => [
                    'name' => $short($a['name']), 'type' => $short($a['mime']), 'bytes' => strlen($a['content']),
                ], array_values(array_slice($message->attachments, 0, self::ITEMS))),
            ]);
            $this->pruneMails();
        } catch (Throwable) {
            // the mail is on its way all the same
        }
    }

    /**
     * The kept mails, newest first, after those that are too old are gone.
     *
     * @return array<string, array<string, mixed>> id => the mail
     */
    public function mails(): array
    {
        $out = [];
        foreach ($this->pruneMails() as $file) {
            $mail = self::json($file);
            foreach ($mail === null ? [] : self::MAIL as $key => $type) {
                $value = $mail[$key] ?? null;
                if (!($type[0] === '?' ? $value === null || substr($type, 1)($value) : $type($value))) {
                    $mail = null; // not one that this version wrote
                    break;
                }
            }
            if ($mail !== null) {
                $out[basename($file, '.json')] = $mail;
            }
        }
        return $out;
    }

    public function clearMails(): void
    {
        foreach ([...self::files($this->dir . '/mail'), ...self::files($this->dir . '/mail', '.tmp')] as $file) {
            @unlink($file);
        }
    }

    /** @return list<string> the files that stay, newest first */
    public function pruneMails(): array
    {
        foreach (self::files($this->dir . '/mail', '.tmp') as $file) {
            if ((int) @filemtime($file) < time() - 60) {
                @unlink($file); // of a process that died while it wrote
            }
        }
        $keep = [];
        $bytes = 0;
        $oldest = self::stamp(microtime(true) - self::SECONDS, '');
        foreach (array_reverse(self::files($this->dir . '/mail')) as $file) {
            $bytes += (int) @filesize($file);
            if (count($keep) >= self::MAILS || $bytes > self::MAIL_BYTES || strcmp(basename($file), $oldest) < 0) {
                @unlink($file);
            } else {
                $keep[] = $file;
            }
        }
        return $keep;
    }

    // ---------------------------------------------------------------------------------------------- runs

    /**
     * Notes that a task starts. The answer goes to runEnded(); it holds a lock that the system gives back when this
     * process dies, so a run that never ends isn't taken for one that goes on.
     *
     * @return array{lock: resource, file: string, task: string, at: string}|null
     */
    public function runStarted(string $task): ?array
    {
        $dir = $this->folder('runs');
        $at = self::stamp(microtime(true));
        $file = "{$dir}/{$at}-{$task}.run";
        $lock = $dir === null ? false : @fopen($file, 'xe'); // (e: a program that the task starts doesn't get the lock)
        if ($lock === false) {
            return null;
        }
        @chmod($file, 0600);
        flock($lock, LOCK_EX);
        fwrite($lock, '1'); // empty: not locked yet
        fflush($lock);
        return ['lock' => $lock, 'file' => $file, 'task' => $task, 'at' => $at];
    }

    /**
     * Notes how a run ended.
     *
     * @param array{lock: resource, file: string, task: string, at: string}|null $run what runStarted() gave
     * @param 'ran'|'failed' $status
     * @param list<string> $tasks the keys of all tasks there are: others are forgotten
     */
    public function runEnded(?array $run, string $status, float $durationMs, ?string $error, array $tasks): void
    {
        if ($run === null) {
            return;
        }
        $this->remember([$run['task'] => [
            'at' => $run['at'], 'status' => $status, 'durationMs' => round($durationMs, 2), 'error' => $status === 'ran' ? null : self::reason($error),
        ]], $tasks);
        fclose($run['lock']);
        @unlink($run['file']);
    }

    /** Why a task failed, for Studio: its message without secrets, or that it has none. */
    public static function reason(?string $error): string
    {
        return Mask::message($error ?? '') ?: 'The task failed';
    }

    /**
     * What is known of each task's runs.
     *
     * @return array<string, array{running: bool, last: array{startedAt: int, status: string, durationMs: int|float|null, error: ?string}|null}> by key
     */
    public function runs(): array
    {
        [$going, $dead] = $this->marks();
        $out = [];
        foreach (self::newest($this->lastRuns(), $dead) as $task => $run) {
            $out[$task] = ['running' => false, 'last' => [
                'startedAt' => intdiv((int) substr($run['at'], 0, 16), 1_000_000), 'status' => $run['status'], 'durationMs' => $run['durationMs'], 'error' => $run['error'],
            ]];
        }
        foreach ($going as $task) {
            $out[$task] = ['running' => true, 'last' => $out[$task]['last'] ?? null];
        }
        return $out;
    }

    /**
     * A key for each task that stays the same when another one is added or moved: its name, and which one of that name.
     *
     * @param list<Task> $tasks
     * @return list<string>
     */
    public static function taskKeys(array $tasks): array
    {
        $seen = [];
        return array_map(static function (Task $task) use (&$seen): string {
            $seen[$task->name . "\n"] = $number = ($seen[$task->name . "\n"] ?? 0) + 1;
            return sha1($task->name . "\n" . $number);
        }, $tasks);
    }

    /**
     * @param array<string, array{at: string, status: string, durationMs: int|float|null, error: ?string}> $runs
     * @param list<string> $tasks
     */
    private function remember(array $runs, array $tasks): void
    {
        $lock = @fopen($this->dir . '/schedule.lock', 'ce');
        if ($lock === false) {
            return;
        }
        @chmod($this->dir . '/schedule.lock', 0600);
        // By the clock: half a second is enough on a busy computer too, and the task isn't held up for longer
        $till = hrtime(true) + 500_000_000;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (hrtime(true) >= $till) {
                fclose($lock);
                return;
            }
            usleep(5_000);
        }
        [, $dead, $files] = $this->marks();
        self::write($this->dir . '/schedule.json', array_intersect_key(self::newest(self::newest($this->lastRuns(), $dead), $runs), array_flip($tasks)));
        array_map(static fn (string $file): bool => @unlink($file), $files);
        fclose($lock);
    }

    /** @return array<string, array{at: string, status: string, durationMs: int|float|null, error: ?string}> by key; what can't be read isn't there */
    private function lastRuns(): array
    {
        return array_filter(self::json($this->dir . '/schedule.json') ?? [], static fn (mixed $run): bool => is_array($run)
            && is_string($run['at'] ?? null) && preg_match('/^\d{16}-/', $run['at']) === 1 && in_array($run['status'] ?? null, ['ran', 'failed'], true)
            && (is_int($run['durationMs'] ?? 0) || is_float($run['durationMs'])) && array_key_exists('durationMs', $run)
            && array_key_exists('error', $run) && ($run['error'] === null || is_string($run['error'])));
    }

    /**
     * The runs that have a file: those whose process still holds it, and those whose process is gone.
     *
     * @return array{0: list<string>, 1: array<string, array{at: string, status: string, durationMs: null, error: string}>, 2: list<string>}
     *         the tasks that run; the last run of tasks that died; the files of those
     */
    private function marks(): array
    {
        $going = $dead = $files = [];
        foreach (self::files($this->dir . '/runs', '.run') as $file) {
            if (preg_match('/^(\d{16}-[0-9a-f]{8})-([0-9a-f]{40})\.run$/', basename($file), $m) !== 1) {
                continue;
            }
            $handle = @fopen($file, 're');
            if ($handle === false) {
                continue; // it ended just now
            }
            if (!flock($handle, LOCK_SH | LOCK_NB)) {
                $going[] = $m[2];
            } elseif ((int) (fstat($handle)['size'] ?? 0) > 0 && is_file($file)) { // (not one that is about to be locked)
                $dead[$m[2]] = ['at' => $m[1], 'status' => 'failed', 'durationMs' => null, 'error' => 'The task\'s process ended before it finished'];
                $files[] = $file;
            }
            fclose($handle);
        }
        return [$going, $dead, $files];
    }

    /**
     * @param array<string, array{at: string}> $runs
     * @param array<string, array{at: string}> $others
     * @return array<string, array{at: string}> of each task the one that started last
     */
    private static function newest(array $runs, array $others): array
    {
        foreach ($others as $task => $run) {
            if (strcmp($run['at'], $runs[$task]['at'] ?? '') > 0) {
                $runs[$task] = $run;
            }
        }
        return $runs;
    }

    // --------------------------------------------------------------------------------------------- files

    /** A folder of the store that only this user can open, made if needed; null when there can't be one. */
    private function folder(string $name): ?string
    {
        foreach ([$this->dir, $this->dir . ($name === '' ? '' : '/' . $name)] as $dir) {
            if (!is_dir($dir)) {
                @mkdir(dirname($dir), 0775, true);
                @mkdir($dir, 0700);
            }
            if ((@fileperms($dir) & 0077) !== 0 && !is_link($dir)) {
                @chmod($dir, 0700);
            }
            if (!PrivateDir::isPrivate($dir)) {
                return null;
            }
        }
        return $dir;
    }

    /** A name that sorts by time: 16 digits of microseconds, and something that no other has */
    private static function stamp(float $at, ?string $random = null): string
    {
        return sprintf('%016d-', (int) ($at * 1e6)) . ($random ?? bin2hex(random_bytes(4)));
    }

    /**
     * The cache folder can be one of the app's: a .json that has no stamp() is somebody else's.
     *
     * @return list<string> the files of a folder, oldest first
     */
    private static function files(string $dir, string $end = '.json'): array
    {
        $names = array_filter(@scandir($dir) ?: [], static fn (string $name): bool => str_ends_with($name, $end)
            && ($end !== '.json' || preg_match('/\A\d{16}-/', $name) === 1));
        return array_map(static fn (string $name): string => $dir . '/' . $name, array_values($names));
    }

    /** @return array<array-key, mixed>|null */
    private static function json(string $file): ?array
    {
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        return is_array($data) ? $data : null;
    }

    /** Under another name first, so that nobody reads half of it; only this user can read it from its first byte. */
    private static function write(string $file, mixed $data): void
    {
        $new = dirname($file) . '/' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($new, 'xe');
        if ($handle === false) {
            return;
        }
        @chmod($new, 0600);
        $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
        $whole = @fwrite($handle, $json) === strlen($json);
        fclose($handle);
        if (!$whole || !\Lyn\Runtime\Path::move($new, $file)) {
            @unlink($new);
        }
    }
}

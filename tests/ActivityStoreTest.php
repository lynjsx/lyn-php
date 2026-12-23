<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Config\Env;
use Lyn\Dev\ActivityStore;
use Lyn\Dev\Mask;
use Lyn\Dev\Text;
use Lyn\Mail\Message;
use Lyn\Schedule\Schedule;

/**
 * What Studio keeps for its Activity pages: when it keeps anything at all, for how long, who can read the files, and what
 * happens with files that are broken, folders that can't be written, and several processes at once.
 */
final class ActivityStoreTest
{
    /** @var list<string> a test each */
    public const CASES = ['whenItKeeps', 'whenTheTimeIsOver', 'onAnotherMachine', 'modes', 'foldersOfOthers', 'readOnly', 'brokenFiles', 'runs', 'runsAtOnce', 'mailsAtOnce', 'texts', 'secrets'];

    private string $dir = '';

    public function run(): void
    {
        foreach (self::CASES as $case) {
            $this->case($case);
        }
    }

    public function case(string $name): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . "/lyn store's " . bin2hex(random_bytes(5));
        mkdir($this->dir);
        ActivityStore::keepIn(null);
        Schedule::reset();
        self::environment(null);
        try {
            $this->$name();
        } finally {
            ActivityStore::keepIn(null);
            Schedule::reset();
            self::environment(null);
            exec('chmod -R u+rwx ' . escapeshellarg($this->dir) . '; rm -rf ' . escapeshellarg($this->dir));
        }
    }

    private static function environment(?string $name): void
    {
        putenv($name === null ? 'APP_ENV' : "APP_ENV={$name}");
        unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
        if ($name !== null) {
            $_ENV['APP_ENV'] = $name;
        }
        Env::reset();
    }

    private static function add(ActivityStore $store, string $subject = 'Hello', ?float $at = null): void
    {
        $store->addMail(Message::make()->to('ann@x.example')->subject($subject)->text('Hi'), 'log', 'logged', $at ?? microtime(true));
    }

    /** @return list<string> */
    private static function subjects(ActivityStore $store): array
    {
        return array_column($store->mails(), 'subject');
    }

    /** @return array<string, mixed> */
    private function json(string $file): array
    {
        return (array) json_decode((string) file_get_contents("{$this->dir}/studio/{$file}"), true);
    }

    private function on(mixed $contents): void
    {
        file_put_contents($this->dir . '/studio/on.json', is_string($contents) ? $contents : json_encode($contents));
    }

    private function whenItKeeps(): void
    {
        $store = new ActivityStore($this->dir . '/'); // (a slash at the end is the same folder)
        Assert::same(null, ActivityStore::keeping(), 'a process that wasn\'t told to');
        ActivityStore::keepIn($this->dir);
        Assert::same(null, ActivityStore::keeping(), 'nobody has looked at Studio');
        Assert::same([[], [], []], [scandir($this->dir) === ['.', '..'] ? [] : ['made'], $store->mails(), $store->runs()], 'asking makes no folder');
        $store->clearMails();
        $store->renew();
        Assert::true(ActivityStore::keeping() !== null);
        self::environment('production');
        Assert::same(null, ActivityStore::keeping(), 'never in production');
        unlink($this->dir . '/studio/on.json');
        $store->renew();
        Assert::true(!is_file($this->dir . '/studio/on.json'), 'and it isn\'t switched on there');
        self::environment('testing');
        $store->renew();
        Assert::true(ActivityStore::keeping() !== null);
        ActivityStore::keepIn(null);
        Assert::same(null, ActivityStore::keeping());
    }

    private function whenTheTimeIsOver(): void
    {
        $store = new ActivityStore($this->dir);
        $store->renew();
        ActivityStore::keepIn($this->dir);
        $until = $this->json('on.json')['until'];
        Assert::true(abs($until - time() - 86_400) <= 2, 'a day from now');
        // A page of Studio makes several requests: the file is written once a minute at most
        $this->on(['machine' => gethostname(), 'until' => $until - 30]);
        $store->renew();
        Assert::same($until - 30, $this->json('on.json')['until']);
        $this->on(['machine' => gethostname(), 'until' => $until - 90]);
        $store->renew();
        Assert::true($this->json('on.json')['until'] >= $until);
        // Set far in the future (a clock that was wrong): the next request puts it right
        $this->on(['machine' => gethostname(), 'until' => $until + 9_000_000]);
        $store->renew();
        Assert::true($this->json('on.json')['until'] <= $until + 5);

        self::add($store);
        Assert::same(['Hello'], self::subjects($store));
        $this->on(['machine' => gethostname(), 'until' => time()]);
        Assert::same(null, ActivityStore::keeping(), 'nobody looks at them any more');
        Assert::same([], glob($this->dir . '/studio/mail/*'), 'so the mails go');
        // A mail of a day ago, of just under a day, and of the future
        $store->renew();
        self::add($store, 'old', microtime(true) - 86_401);
        self::add($store, 'yesterday', microtime(true) - 86_300);
        self::add($store, 'tomorrow', microtime(true) + 500);
        Assert::same(['tomorrow', 'yesterday'], self::subjects($store));
    }

    /** The project's folder, cache included, copied to a server that has no APP_ENV: nothing may be collected there. */
    private function onAnotherMachine(): void
    {
        $store = new ActivityStore($this->dir);
        $store->renew();
        ActivityStore::keepIn($this->dir);
        self::add($store);
        foreach (['another.example', '', null, 5, [gethostname()]] as $machine) {
            $this->on(['machine' => $machine, 'until' => time() + 1000]);
            Assert::same(null, ActivityStore::keeping(), (string) json_encode($machine));
        }
        Assert::same(['Hello'], self::subjects($store), 'their mails aren\'t its to delete (the folder may be shared)');
        foreach (['', 'x', '[]', '{}', 'null', '{"until":9999999999}', json_encode(['machine' => gethostname()]), json_encode(['machine' => gethostname(), 'until' => (string) (time() + 1000)])] as $broken) {
            $this->on((string) $broken);
            Assert::same(null, ActivityStore::keeping(), 'on.json with ' . $broken);
        }
        $store->renew();
        Assert::true(ActivityStore::keeping() !== null, 'a request of Studio on this machine switches it on again');
    }

    private function modes(): void
    {
        $mask = umask(0);
        try {
            $store = new ActivityStore($this->dir . '/new/cache');
            $store->renew();
            self::add($store);
            $run = $store->runStarted(str_repeat('a', 40));
            $marks = glob($this->dir . '/new/cache/studio/runs/*') ?: [];
            $markModes = array_map(static fn (string $path): string => sprintf('%03o', fileperms($path) & 0777), $marks);
            $store->runEnded($run, 'ran', 1.0, null, [str_repeat('a', 40)]);
        } finally {
            umask($mask);
        }
        $studio = $this->dir . '/new/cache/studio';
        $mode = static fn (string $path): string => sprintf('%03o', fileperms($path) & 0777);
        if (PHP_OS_FAMILY !== 'Windows') {
            Assert::same(['700', '700', '700'], [$mode($studio), $mode("{$studio}/mail"), $mode("{$studio}/runs")]);
            Assert::same(['600'], $markModes, 'the mark of a run');
            foreach ([...glob("{$studio}/mail/*") ?: [], "{$studio}/on.json", "{$studio}/schedule.json", "{$studio}/schedule.lock"] as $file) {
                Assert::same('600', $mode($file), $file);
            }
            // Opened up by somebody (a chmod -R, an archive): closed again before anything more is put in it
            chmod($studio, 0777);
            chmod("{$studio}/mail", 0755);
            ActivityStore::keepIn($this->dir . '/new/cache');
            Assert::same(null, ActivityStore::keeping(), 'others could have changed on.json');
            $store->renew();
            self::add($store, 'second');
            Assert::same(['700', '700'], [$mode($studio), $mode("{$studio}/mail")]);
            Assert::true(ActivityStore::keeping() !== null);
        }
        Assert::same([], [...glob("{$studio}/*.tmp") ?: [], ...glob("{$studio}/*/*.tmp") ?: []], 'nothing is left of the writing');
    }

    /** A link in place of the folder could send the mails anywhere. */
    private function foldersOfOthers(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        mkdir($this->dir . '/elsewhere', 0700);
        symlink($this->dir . '/elsewhere', $this->dir . '/studio');
        $store = new ActivityStore($this->dir);
        $store->renew();
        self::add($store);
        Assert::same(null, $store->runStarted(str_repeat('a', 40)));
        Assert::same(['.', '..'], scandir($this->dir . '/elsewhere'));
        unlink($this->dir . '/studio');
        $store->renew();
        symlink($this->dir . '/elsewhere', $this->dir . '/studio/mail');
        self::add($store);
        Assert::same(['.', '..'], scandir($this->dir . '/elsewhere'), 'nor in place of the mail folder');
    }

    /** A cache folder that can't be written, or is full: the app doesn't notice. */
    private function readOnly(): void
    {
        file_put_contents($this->dir . '/file', '');
        foreach (['/file', '/file/deeper'] as $path) {
            $store = new ActivityStore($this->dir . $path);
            $store->renew();
            self::add($store);
            $run = $store->runStarted(str_repeat('a', 40));
            Assert::same(null, $run);
            $store->runEnded($run, 'ran', 1.0, null, []);
            Assert::same([[], []], [$store->mails(), $store->runs()]);
        }
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            return; // (no such mode, or a user it doesn't hold for)
        }
        $store = new ActivityStore($this->dir);
        $store->renew();
        self::add($store);
        $task = str_repeat('a', 40);
        $store->runEnded($store->runStarted($task), 'ran', 1.0, null, [$task]);
        ActivityStore::keepIn($this->dir);
        $before = [$store->mails(), $store->runs()];
        foreach (['/studio/mail', '/studio/runs', '/studio'] as $folder) {
            chmod($this->dir . $folder, 0500);
        }
        // (folder() puts back the mode of its own folders when it is too open, not when it is too closed)
        self::add($store, 'second');
        $store->runEnded($store->runStarted($task), 'failed', 1.0, 'x', [$task]);
        $store->clearMails();
        $store->renew();
        Assert::same($before, [$store->mails(), $store->runs()], 'as it was, without a word');
        Assert::true(ActivityStore::keeping() !== null);
        chmod($this->dir . '/studio', 0700);
        chmod($this->dir . '/studio/runs', 0700);
        chmod($this->dir . '/studio/schedule.lock', 0400);
        $store->runEnded($store->runStarted($task), 'failed', 1.0, 'x', [$task]);
        Assert::same('ran', $store->runs()[$task]['last']['status'], 'no lock, no change');
    }

    private function brokenFiles(): void
    {
        $store = new ActivityStore($this->dir);
        $store->renew();
        $task = str_repeat('a', 40);
        $store->runEnded($store->runStarted($task), 'ran', 2.5, null, [$task]);
        $good = $this->json('schedule.json')[$task];
        Assert::same(['ran', 2.5, null], [$good['status'], $good['durationMs'], $good['error']]);
        $write = fn (mixed $data): int|false => file_put_contents($this->dir . '/studio/schedule.json', is_string($data) ? $data : json_encode($data));
        foreach (['', '{', 'null', '5', '"x"', '[]'] as $text) {
            $write($text);
            Assert::same([], $store->runs(), $text);
        }
        foreach ([['at' => 'x'], ['at' => 5], ['status' => 'running'], ['status' => null], ['durationMs' => '5'], ['durationMs' => [1]], ['error' => 5], ['error' => []]] as $wrong) {
            $write([$task => $wrong + $good, 'ok' => $good, 'list' => [], 'text' => 'x']);
            Assert::same(['ok'], array_keys($store->runs()), (string) json_encode($wrong));
        }
        foreach (['at', 'status', 'durationMs', 'error'] as $key) {
            $write([$task => array_diff_key($good, [$key => 1])]);
            Assert::same([], $store->runs(), "without {$key}");
        }
        // Something that can't be replaced is in its place: what was to be written doesn't stay beside it
        unlink($this->dir . '/studio/schedule.json');
        mkdir($this->dir . '/studio/schedule.json');
        $store->runEnded($store->runStarted($task), 'ran', 1, null, [$task]);
        Assert::same([[], []], [$store->runs(), glob($this->dir . '/studio/*.tmp')]);
        rmdir($this->dir . '/studio/schedule.json');
        // The next run writes a whole file again
        $store->runEnded($store->runStarted($task), 'failed', 1, 'why', [$task]);
        Assert::same('why', $store->runs()[$task]['last']['error']);
        // Files of another kind in the folders
        foreach (['runs/x.run', 'runs/readme.txt', 'mail/readme.txt', 'runs/' . str_repeat('1', 16) . '-0a0a0a0a-short.run'] as $file) {
            @mkdir(dirname($this->dir . '/studio/' . $file), 0700);
            file_put_contents($this->dir . '/studio/' . $file, 'x');
        }
        Assert::same([[$task], []], [array_keys($store->runs()), $store->mails()]);
        // What a process left that died while it wrote: gone after a minute, not at once (it may still be writing)
        foreach (['new' => 0, 'old' => 90] as $name => $age) {
            touch("{$this->dir}/studio/mail/{$name}.tmp", time() - $age);
        }
        $store->pruneMails();
        Assert::same(['new.tmp', 'readme.txt'], array_values(array_diff(scandir($this->dir . '/studio/mail') ?: [], ['.', '..'])));
        $store->clearMails();
        Assert::same(['readme.txt'], array_values(array_diff(scandir($this->dir . '/studio/mail') ?: [], ['.', '..'])), 'deleting takes all of it');
    }

    private function runs(): void
    {
        $store = new ActivityStore($this->dir);
        $store->renew();
        Schedule::call(static fn (): int => 1, 'a');
        Schedule::call(static fn (): int => 1, 'a');
        Schedule::call(static fn (): int => 1, "a\n2");
        Schedule::call(static fn (): int => 1, '7');
        [$a, $second, $odd, $seven] = $keys = ActivityStore::taskKeys(Schedule::all());
        Assert::same(4, count(array_unique($keys)), 'names that look like another task\'s number aren\'t mixed up');
        $first = $store->runStarted($a);
        $again = $store->runStarted($a);
        Assert::true($first !== null && $again !== null, 'a task that may overlap can run twice');
        Assert::same(['running' => true, 'last' => null], $store->runs()[$a]);
        $store->runEnded($again, 'ran', 12.345, null, $keys);
        Assert::same([true, 'ran', 12.35], [$store->runs()[$a]['running'], $store->runs()[$a]['last']['status'], $store->runs()[$a]['last']['durationMs']], 'one still goes on');
        // The one that started first ends last: the last run is still the one that started last
        $store->runEnded($first, 'failed', 99, 'late', $keys);
        Assert::same([false, 'ran'], [$store->runs()[$a]['running'], $store->runs()[$a]['last']['status']]);
        // Tasks that are gone are forgotten, others kept
        $store->runEnded($store->runStarted($seven), 'ran', 1, null, $keys);
        Assert::same([$a, $seven], array_keys($store->runs()));
        $store->runEnded($store->runStarted($odd), 'ran', 1, null, [$odd, $seven, $second]);
        Assert::same([$seven, $odd], array_keys($store->runs()));
        // A file that isn't locked yet: its process is just starting
        touch($this->dir . '/studio/runs/' . sprintf('%016d', (int) (microtime(true) * 1e6)) . "-0a0a0a0a-{$a}.run");
        Assert::same([$seven, $odd], array_keys($store->runs()));
    }

    /** Several processes end a run in the same moment: none is lost, and none waits for long. */
    private function runsAtOnce(): void
    {
        $store = new ActivityStore($this->dir);
        $store->renew();
        $keys = array_map(sha1(...), array_map(strval(...), range(0, 7)));
        // (each until its run is noted: on a busy computer a lock can take longer than the half a second it is waited for)
        $this->together(8, '
            $keys = array_map(sha1(...), array_map(strval(...), range(0, 7)));
            for ($i = 0; $i < 5 || ($i < 200 && !isset($store->runs()[$keys[$n]]["last"])); $i++) { $run = $store->runStarted($keys[$n]); $store->runEnded($run, "ran", $i, null, $keys); }');
        $runs = $store->runs();
        Assert::same(8, count($runs));
        foreach ($keys as $key) {
            Assert::same([false, 'ran'], [$runs[$key]['running'], $runs[$key]['last']['status']]);
        }
        // Held for a fifth of a second, as on a busy computer: it is waited for
        file_put_contents($this->dir . '/holds.php', '<?php $lock = fopen($argv[1], "c"); flock($lock, LOCK_EX); echo "held\n"; usleep(200_000);');
        $holds = proc_open([Assert::php(), $this->dir . '/holds.php', $this->dir . '/studio/schedule.lock'], [1 => ['pipe', 'w']], $pipes);
        Assert::contains('held', (string) fgets($pipes[1]));
        $store->runEnded($store->runStarted($keys[1]), 'failed', 1, 'late', $keys);
        Assert::same('late', $store->runs()[$keys[1]]['last']['error']);
        proc_close($holds);
        // Held for good by one that hangs: the task isn't held up, and what it did isn't noted
        $lock = fopen($this->dir . '/studio/schedule.lock', 'c');
        flock($lock, LOCK_EX);
        $start = microtime(true);
        $store->runEnded($store->runStarted($keys[0]), 'failed', 1, 'x', $keys);
        Assert::true(microtime(true) - $start < 2, 'half a second at most');
        Assert::same('ran', $store->runs()[$keys[0]]['last']['status']);
        fclose($lock);
    }

    private function mailsAtOnce(): void
    {
        $store = new ActivityStore($this->dir);
        $store->renew();
        $this->together(6, 'for ($i = 0; $i < 20; $i++) { $store->addMail(Lyn\Mail\Message::make()->to("a@x.example")->subject("$n-$i")->text(str_repeat("x", 5000)), "log", "logged", microtime(true)); $store->mails(); }');
        $mails = $store->mails();
        Assert::same(50, count($mails));
        Assert::same(50, count(array_unique(array_column($mails, 'subject'))), 'each its own file');
        Assert::same([], glob($this->dir . '/studio/mail/*.tmp'));
    }

    /** Runs $code in $count processes that start in the same moment, each with its number in $n. */
    private function together(int $count, string $code): void
    {
        $file = $this->dir . '/together.php';
        file_put_contents($file, '<?php require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; Lyn\Autoloader::register();
            $n = (int) $argv[1]; $store = new Lyn\Dev\ActivityStore(' . var_export($this->dir, true) . ');
            echo "ready\n"; fgets(STDIN);' . $code . ' echo "done";');
        $running = [];
        for ($n = 0; $n < $count; $n++) {
            $running[] = [proc_open([Assert::php(), $file, (string) $n], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes), $pipes];
        }
        foreach ($running as [, $pipes]) {
            Assert::contains('ready', (string) fgets($pipes[1]));
        }
        foreach ($running as [, $pipes]) {
            fwrite($pipes[0], "go\n");
        }
        foreach ($running as [$process, $pipes]) {
            Assert::same('done', stream_get_contents($pipes[1]));
            proc_close($process);
        }
    }

    private function texts(): void
    {
        Assert::same(['', 'abc', 'a…', 'é…', '😀', '…'], [Text::cut('', 5), Text::cut('abc', 3), Text::cut('ab', 1), Text::cut('éé', 1), Text::cut('😀', 1), Text::cut('ab', 0)]);
        Assert::same("a\nb…", Text::cut("a\nb\n", 3), 'a line break is a character like others');
        Assert::same(['', 'abc', 'a…', '…', 'é…', '…', '…'], [Text::cutBytes('', 5), Text::cutBytes('abc', 3), Text::cutBytes('ab', 1), Text::cutBytes('éé', 1), Text::cutBytes('éé', 3), Text::cutBytes('😀', 3), Text::cutBytes('a', 0)]);
        Assert::same(['é', "a\0", '�a�', ''], [Text::utf8('é'), Text::utf8("a\0"), Text::utf8("\xffa\xe9"), Text::utf8('')]);
        Assert::same(['ActivityStoreTest', 'custom'], [Text::nameOf($this), Text::nameOf(new class {
        })]);
    }

    private function secrets(): void
    {
        $m = Mask::TEXT;
        foreach ([
            '' => '',
            'nothing to hide: a@x.example' => 'nothing to hide: a@x.example',
            'redis://app:S3cr/et@1@cache:6379/0 is down' => "redis://{$m}@cache:6379/0 is down",
            'redis://app@cache' => "redis://{$m}@cache",
            'REDISS+SRV://u:p@h and mysql://v:q@i' => "REDISS+SRV://{$m}@h and mysql://{$m}@i",
            'https://shop.example/path?x=1' => 'https://shop.example/path?x=1',
            'host=db;password=S3cr;user=x' => "host=db;password={$m};user=x",
            'Password = "a b;c" next' => "Password = {$m} next",
            "pwd='it' x" => "pwd={$m} x",
            'passwd="never closed' => "passwd={$m}",
            '(using password: YES)' => '(using password: YES)',
            "caf\xe9 redis://a:b@c" => "caf� redis://{$m}@c",
            // Without a scheme, as many clients are given it
            'dial app:S3cr/et@1@cache.internal: refused' => "dial {$m}@cache.internal: refused",
            '(app:S3cr/et@1@cache.internal:6379/0)' => "({$m}@cache.internal:6379/0)",
            'dsn=app:S3cr@db/shop,next' => "dsn={$m}@db/shop,next",
            "for ':S3cr@cache'\tand `u:p@h`" => "for '{$m}@cache'\tand `{$m}@h`",
            'jdbc:mysql://u:p@h' => "jdbc:mysql://{$m}@h",
            '{"dsn":"app:S3cr@db","to":"x"}' => "{\"dsn\":\"{$m}@db\",\"to\":\"x\"}",
            '{"to":"ann@x.example"}' => '{"to":"ann@x.example"}',
            // A colon after a closing quote is JSON's
            '{"id":7,"to":"ann@x.example"}' => '{"id":7,"to":"ann@x.example"}',
            '{"id":7,"ok":true,"to":"ann@x.example","cc":"bob@y.example"}' => '{"id":7,"ok":true,"to":"ann@x.example","cc":"bob@y.example"}',
            '{\\"id\\":7,\\"to\\":\\"ann@x.example\\"}' => '{\\"id\\":7,\\"to\\":\\"ann@x.example\\"}',
            '{"full name":7,"to":"ann@x.example"}' => '{"full name":7,"to":"ann@x.example"}',
            '{"url":"app:s3cret@host"}' => "{\"url\":\"{$m}@host\"}",
            '{"id":7,"url":"app:S3cr/et@1@host"}' => "{\"id\":7,\"url\":\"{$m}@host\"}",
            '{"id":7,"url":":S3cr@host"}' => "{\"id\":7,\"url\":\"{$m}@host\"}",
            '{\\"id\\":7,\\"url\\":\\":S3cr@host\\"}' => "{\\\"id\\\":7,\\\"url\\\":\\\"{$m}@host\\\"}",
            'app:S3cr/et@1@host' => "{$m}@host",
            'corp\\:S3cr@host' => "{$m}@host",
            'to: ann@x.example, npm:@scope/x, @1:2, 12:30 @ home, a:b' => 'to: ann@x.example, npm:@scope/x, @1:2, 12:30 @ home, a:b',
        ] as $message => $expected) {
            Assert::same($expected, Mask::message((string) $message), (string) $message);
        }
        // Long words take no time
        $start = hrtime(true);
        foreach ([str_repeat('a:', 32000), str_repeat('a-', 32000) . '@', str_repeat('":"', 21000) . '@', str_repeat('@', 64000), str_repeat('://', 21000) . '@'] as $odd) {
            Mask::message($odd);
        }
        Assert::true(hrtime(true) - $start < 1e9);
        // Cut after it is masked: half a secret would be one too
        $long = Mask::message(str_repeat('x', 985) . ' redis://app:' . str_repeat('s', 50) . '@h');
        Assert::notContains('ss', $long);
        Assert::same(1001, mb_strlen($long));
        // The values of secret settings, also as they are written in an address
        $_ENV['APP_ENV'] = 'local';
        file_put_contents($this->dir . '/.env', "MAIL_PASSWORD=\"hunter 2/x\"\nAPI_TOKEN=abc\nSHOP_NAME=Lynx\nEMPTY_SECRET=\n");
        Env::load($this->dir . '/.env');
        Assert::same("535 {$m} or {$m} refused at Lynx, abc", Mask::message('535 hunter 2/x or hunter%202%2Fx refused at Lynx, abc'), 'one of three letters is in every text');
        // Paths that the shell or the app has under a name like a secret's: every message with a file's name has them
        $_ENV['SSH_AUTH_SOCK'] = '/tmp/agent.42';
        $_ENV['AUTH_DIR'] = $this->dir;
        $_ENV['AUTH_FILE'] = '/no/such/folder';
        try {
            Assert::same("{$this->dir}/app/boot.php: /tmp/agent.42 {$m}", Mask::message("{$this->dir}/app/boot.php: /tmp/agent.42 /no/such/folder"));
        } finally {
            unset($_ENV['SSH_AUTH_SOCK'], $_ENV['AUTH_DIR'], $_ENV['AUTH_FILE']);
        }
    }
}

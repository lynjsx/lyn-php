<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Cache\Cache;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Dev\ActivityStore;
use Lyn\Dev\HmrBinary;
use Lyn\Dev\PortInfo;
use Lyn\Dev\Profiler;
use Lyn\Dev\Studio;
use Lyn\Dev\TaskRuns;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Live\Live;
use Lyn\Live\RedisTransport;
use Lyn\Live\TransportInterface;
use Lyn\Mail\ArrayTransport;
use Lyn\Mail\Mailer;
use Lyn\Mail\Message;
use Lyn\Project;
use Lyn\Queue\Queue;
use Lyn\Runtime\PrivateDir;
use Lyn\Schedule\Schedule;
use RuntimeException;
use Throwable;

/**
 * Studio's Activity: the Live Hub, the scheduled tasks with Run now, and the mail that was sent. What each action answers,
 * who may ask, and what happens with input nobody expects, a store that is down, and a task that never ends.
 */
final class StudioActivityTest
{
    /** @var list<string> a test each */
    public const CASES = [
        'whoMayAsk', 'fieldsOfTheWrongType', 'channelsAndEvents', 'payloadsAsText', 'sendingAnEvent', 'liveWithoutAnything', 'otherTransports', 'liveOnRedis', 'redisThatIsDown',
        'tasksAreListed', 'runNow', 'tasksThatEndTheProcess', 'tasksOfTheSameName', 'twiceAtOnce', 'tasksThatTakeLong', 'anAppThatStartsSlowly', 'aCrashGivesTheLockBack', 'runNowAndTheScheduler', 'nobodyIsSignedInInATask',
        'tasksThatCannotRun', 'aDeadRun', 'mailsAreListed', 'mailsThatFail', 'mailFromAWorker', 'mailFromAPage', 'whatIsKeptOfAMail', 'mailsOfManyMegabytes', 'limitsOfTheList', 'mailIdsAreNoPaths', 'inProduction', 'readsChangeNothing',
        'samples', 'aRealServer',
    ];

    /** A password that a URL's parser stumbles over */
    private const SECRET = 'S3cr/et@1';

    private string $dir = '';
    private string $ns = '';
    private Project $project;
    private ?float $wait = null;
    /** @var array<string, string> headers of the next requests, besides the usual */
    private array $headers = [];

    public function run(): void
    {
        foreach (self::CASES as $case) {
            $this->case($case);
        }
    }

    public function case(string $name): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . "/lyn activity's " . bin2hex(random_bytes(5));
        mkdir($this->dir . '/ui/pages', 0777, true);
        mkdir($this->dir . '/app', 0777, true);
        mkdir($this->dir . '/locks');
        $this->ns = 'At' . bin2hex(random_bytes(4));
        file_put_contents($this->dir . '/lyn.json', (string) json_encode(['name' => 'Shop', 'sources' => ['ui' => $this->ns . '\Ui'], 'bootstrap' => 'app/boot.php']));
        file_put_contents($this->dir . '/ui/pages/Index.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Pages;\nfunction Index(): mixed\n{\n    return <main>Hello</main>;\n}\n");
        self::clear();
        $this->wait = null;
        $this->headers = [];
        try {
            $this->boot('');
            $this->$name();
        } finally {
            self::clear();
            Os::remove($this->dir);
        }
    }

    private static function clear(): void
    {
        foreach (['APP_ENV', 'LYN_ENV', 'REDIS_URL', 'APP_SECRET'] as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
        Db::reset();
        Env::reset();
        Auth::reset();
        Session::reset();
        Queue::reset();
        Live::reset();
        Schedule::reset();
        Mailer::reset();
        Cache::reset();
        ActivityStore::keepIn(null);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    /** The app's bootstrap file: here, and for the processes that run its tasks and jobs. */
    private function boot(string $code): void
    {
        static $number = 0;
        $number++; // a file is only required once
        $dir = var_export($this->dir, true);
        file_put_contents($this->dir . "/app/boot{$number}.php", "<?php\nuse Lyn\\Auth;\nuse Lyn\\Db\\Db;\nuse Lyn\\Live\\Live;\nuse Lyn\\Mail\\Mailer;\nuse Lyn\\Mail\\Message;\nuse Lyn\\Schedule\\Schedule;\n"
            . "Db::connect('sqlite:' . {$dir} . '/app.sqlite');\n\$note = static fn (string \$file, string \$text = 'x') => file_put_contents({$dir} . '/' . \$file, \$text . \"\\n\", FILE_APPEND);\n"
            // For tasks that take as long as the test wants, and not longer than its folder is there
            . "\$waits = static function (): bool { clearstatcache(); return is_dir({$dir}) && !is_file({$dir} . '/go'); };\nSchedule::setLockDir({$dir} . '/locks');\n" . $code . "\n");
        file_put_contents($this->dir . '/lyn.json', (string) json_encode(['name' => 'Shop', 'sources' => ['ui' => $this->ns . '\Ui'], 'bootstrap' => "app/boot{$number}.php"]));
        Schedule::reset();
        Live::reset();
        $this->project = Project::fromConfigFile($this->dir . '/lyn.json');
        $this->project->runBootstrap();
    }

    private function send(string $action, ?string $body, array $query = []): Response
    {
        $studio = new Studio($this->project, new Profiler($this->dir . '/profiler'), taskRuns: new TaskRuns($this->wait));
        return $studio->handle(new Request(
            $body === null ? 'GET' : 'POST',
            '/_lyn/studio/api/' . $action,
            $query,
            array_filter($this->headers + ['host' => '127.0.0.1:8080', 'x-lyn-studio' => '1', 'content-type' => 'application/json'], static fn (string $value): bool => $value !== '-'),
            (string) $body,
            [],
            '127.0.0.1',
        ));
    }

    /** @return array<string, mixed> the answer, and its HTTP status under "http" */
    private function ask(string $action, ?array $body = null, array $query = []): array
    {
        $answer = $this->send($action, $body === null ? null : (string) json_encode((object) $body, JSON_INVALID_UTF8_SUBSTITUTE), $query);
        return ['http' => $answer->status] + (array) json_decode($answer->body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /** What `lyn` prints for a command in the app's folder. */
    private function lyn(string $command): string
    {
        return Os::run([Assert::php(), dirname(__DIR__) . '/bin/lyn', ...explode(' ', $command)], in: $this->dir)[0];
    }

    private function noted(string $file): string
    {
        return is_file("{$this->dir}/{$file}") ? trim((string) file_get_contents("{$this->dir}/{$file}")) : '';
    }

    private static function until(callable $that, string $what, float $seconds = 10): void
    {
        for ($end = microtime(true) + $seconds; !$that();) {
            Assert::true(microtime(true) < $end, "{$what} within {$seconds} s");
            usleep(10_000);
        }
    }

    // ------------------------------------------------------------------------------------------- requests

    private function whoMayAsk(): void
    {
        $guards = [
            'live' => 'call', 'mail' => 'call', 'mail/message' => 'call', 'schedules' => 'read', 'db/connections' => 'read',
            'live/send' => 'mutation', 'schedules/run' => 'mutation', 'mail/clear' => 'mutation',
        ];
        foreach ($guards as $action => $guard) {
            $body = $guard === 'mutation' ? '{}' : null;
            $fine = [200, 400]; // (400: nothing was asked for)
            $answer = $this->send($action, $body);
            Assert::true(in_array($answer->status, $fine, true), "{$action} from Studio's page: {$answer->body}");
            Assert::same('no-store', $answer->headers['Cache-Control'] ?? null, "{$action} isn't kept by a browser or a proxy");
            // Another site's page can send these requests, without the header and with where they come from
            foreach ([['x-lyn-studio' => '-'], ['x-lyn-studio' => '0'], ['x-lyn-studio' => '']] as $headers) {
                $this->headers = $headers;
                Assert::same($guard === 'read', in_array($this->send($action, $body)->status, $fine, true), "{$action} with " . json_encode($headers));
                Assert::true($guard === 'read' || $this->send($action, $body)->status === 403, $action);
            }
            foreach ([['sec-fetch-site' => 'cross-site'], ['origin' => 'https://evil.example'], ['host' => 'evil.example'], ['x-forwarded-for' => '203.0.113.9'], ['host' => "a\0b"], ['origin' => "http://\xff"]] as $headers) {
                $this->headers = $headers;
                Assert::same(403, $this->send($action, $body)->status, "{$action} with " . json_encode($headers, JSON_INVALID_UTF8_SUBSTITUTE));
            }
            $this->headers = ['sec-fetch-site' => 'same-site'];
            Assert::same($guard === 'read' ? 200 : 403, $this->send($action, $body)->status, "{$action} from a neighbour's page");
            $this->headers = [];
            if ($guard === 'mutation') {
                $answer = $this->send($action, null);
                Assert::same([405, 'POST'], [$answer->status, $answer->headers['Allow'] ?? null], "{$action} is a POST");
            }
        }
        // The names of older ports
        foreach (['live/notify', 'schedule', 'mails', 'workflows', 'traces'] as $action) {
            Assert::same(404, $this->send($action, '{}')->status, $action);
        }
    }

    private function fieldsOfTheWrongType(): void
    {
        foreach (['live/send', 'schedules/run', 'mail/clear', 'migrations/run', 'migrations/rollback', 'db/query'] as $action) {
            foreach (['[1]', '"x"', '5', 'null', '{', '{"a":1', "\0"] as $body) {
                $expected = $action === 'mail/clear' ? 200 : 400; // (it takes no fields)
                Assert::same($expected, $this->send($action, $body)->status, "{$action} with {$body}");
            }
        }
        foreach ([[], ['a'], ['a' => 1], true, false] as $wrong) {
            $said = json_encode($wrong);
            foreach ([['live/send', ['channel' => $wrong]], ['live/send', ['channel' => 'orders', 'payload' => $wrong]], ['schedules/run', ['id' => $wrong]],
                ['db/query', ['connection' => $wrong, 'sql' => 'SELECT 1']], ['migrations/run', ['connection' => $wrong]], ['migrations/rollback', ['connection' => $wrong]]] as [$action, $body]) {
                $answer = $this->ask($action, $body);
                Assert::same(422, $answer['http'], "{$action} {$said}");
                Assert::contains('"' . array_key_last(array_diff_key($body, ['sql' => 1])) . '"', $answer['error'], 'it names the field');
            }
        }
        foreach (['mail/message' => 'id', 'db/tables' => 'connection', 'db/rows' => 'connection', 'migrations' => 'connection'] as $action => $field) {
            foreach ([['a'], ['a' => 'b'], []] as $wrong) {
                Assert::same(422, $this->ask($action, null, [$field => $wrong])['http'], "{$action} with a list");
            }
        }
        Assert::same(422, $this->ask('schedules/run', ['id' => 1.5])['http'], 'an id is a whole number or text');
        foreach ([[], ['id' => null], ['id' => ''], ['id' => '  ']] as $none) {
            Assert::same([400, 'An id is required'], array_values($this->ask('schedules/run', $none)), json_encode($none));
        }
        foreach ([0, -1, '0', '9007199254740993', "0:clean-up\0", 'x', '../../.env', '</script>'] as $unknown) {
            Assert::same([404, 'No task has this id'], array_values($this->ask('schedules/run', ['id' => $unknown])), json_encode($unknown));
        }
        foreach ([[], ['channel' => null], ['channel' => ''], ['channel' => ' '], ['payload' => '1']] as $none) {
            Assert::same([400, 'A channel is required'], array_values($this->ask('live/send', $none)), json_encode($none));
        }
        Assert::same([400, 'An id is required'], array_values($this->ask('mail/message')));
        Assert::same([400, 'An id is required'], array_values($this->ask('mail/message', null, ['id' => ''])));
    }

    // ----------------------------------------------------------------------------------------------- live

    private function channelsAndEvents(): void
    {
        Live::channel('orders', static fn (): bool => true);
        Live::channel('orders:{id}', static fn (): bool => true);
        Live::channel('empty', static fn (): bool => true);
        $ids = [];
        for ($i = 1; $i <= 60; $i++) {
            $ids[$i] = Live::publish($i % 2 ? 'orders' : 'job:' . ($i % 4), ['n' => $i], $i === 60 ? 'finished' : 'change');
        }
        $live = $this->ask('live');
        Assert::same(['http' => 200, 'transport' => 'database', 'scope' => 'shared', 'history' => 'all', 'payloads' => true, 'error' => null], array_diff_key($live, ['channels' => 1, 'events' => 1]));
        Assert::same([
            ['name' => 'orders', 'pattern' => false, 'subscribers' => null],
            ['name' => 'orders:{id}', 'pattern' => true, 'subscribers' => null],
            ['name' => 'empty', 'pattern' => false, 'subscribers' => null],
            ['name' => 'job:0', 'pattern' => false, 'subscribers' => null],
            ['name' => 'job:2', 'pattern' => false, 'subscribers' => null],
        ], $live['channels'], 'the registered ones as in the code, then those with events, the latest first');
        Assert::same(50, count($live['events']));
        Assert::same(array_slice(array_reverse($ids), 0, 50), array_column($live['events'], 'id'), 'the newest first');
        Assert::same(['id' => $ids[60], 'channel' => 'job:0', 'event' => 'finished', 'payload' => '{"n":60}'], array_diff_key($live['events'][0], ['createdAt' => 1]));
        Assert::true(abs(time() - $live['events'][0]['createdAt']) < 60, 'Unix seconds');
        // An id that JavaScript has no number for is text
        Db::statement('UPDATE _lyn_live_events SET id = 9007199254740993 WHERE id = ?', [$ids[60]]);
        Assert::same(['9007199254740993', $ids[59]], array_slice(array_column($this->ask('live')['events'], 'id'), 0, 2));
        // More channels than are sent
        for ($i = 0; $i < 250; $i++) {
            Live::channel("c{$i}", static fn (): bool => true);
        }
        $channels = $this->ask('live')['channels'];
        Assert::same([200, 'orders', 'c196'], [count($channels), $channels[0]['name'], $channels[199]['name']]);
    }

    private function payloadsAsText(): void
    {
        $payloads = [
            '{"n":9007199254740993}', '{"n":9223372036854775807}', '"</script><img src=x>"', "\"a\\u0000b\"", '{"b":1,"a":2,"10":3}', '{}', '[]', '"😀 ünï"', '"line\nbreak"', 'null', 'false', '0', '1.5', '{"a":{}}', '{"\u0000k":1}',
        ];
        foreach ($payloads as $json) {
            $sent = $json === '"line\nbreak"' ? "\"line\\nbreak\"" : $json;
            $answer = $this->ask('live/send', ['channel' => 'any', 'payload' => $sent]);
            Assert::same(200, $answer['http'], $sent . ': ' . json_encode($answer));
            Assert::same($sent, $this->ask('live')['events'][0]['payload'], 'the payload comes back as it was sent');
        }
        $this->ask('live/send', ['channel' => 'any', 'payload' => '1.0']);
        Assert::contains('1', $this->ask('live')['events'][0]['payload']);
        // 9 KiB, with a character on the border of the first 8 KiB
        Live::publish('any', str_repeat('x', 8190) . '😀' . str_repeat('y', 1000));
        $long = $this->ask('live')['events'][0]['payload'];
        Assert::same('"' . str_repeat('x', 8190) . '…', $long, 'cut before the character, not in it');
        Live::publish('any', str_repeat('x', 8190));
        Assert::same(8192, strlen($this->ask('live')['events'][0]['payload']), 'exactly 8 KiB is whole');
        // What another program wrote into the table
        Db::table('_lyn_live_events')->insert(['channel' => 'raw', 'event' => 'change', 'payload' => "not json \xff", 'created_at' => 5]);
        Assert::same('not json �', $this->ask('live')['events'][0]['payload']);
    }

    private function sendingAnEvent(): void
    {
        Live::channel('orders', static fn (): bool => false);
        Live::channel('orders:{id}', static fn (): bool => true);
        $send = fn (string $channel, ?string $payload = null): array => array_values($this->ask('live/send', ['channel' => $channel, 'payload' => $payload]));
        Assert::same([200, true, true], $send('orders', '{"id":1}'), 'a channel that nobody is let into is registered too');
        Assert::same([200, true, true], $send(' orders:7 '));
        Assert::same([200, true, false], $send('ordrs'), 'no page can follow this one');
        $events = $this->ask('live')['events'];
        Assert::same([['ordrs', 'change', 'null'], ['orders:7', 'change', 'null'], ['orders', 'change', '{"id":1}']], array_map(static fn (array $e): array => [$e['channel'], $e['event'], $e['payload']], $events));
        Assert::same(1, count(Live::since(['orders'])['events']), 'open pages get it like any other');
        // Refused, with nothing sent
        Assert::same([422, '"orders:{id}" stands for many channels: write the name of one'], $send('orders:{id}'));
        foreach (['{oops', '{"a":1', "'a'", 'undefined', '{"a":1}x', "\"\xff\"", str_repeat('[', 600)] as $bad) {
            $answer = $this->send('live/send', "{\"channel\":\"orders\",\"payload\":" . json_encode($bad, JSON_INVALID_UTF8_IGNORE | JSON_PARTIAL_OUTPUT_ON_ERROR) . '}');
            if ($bad !== "\"\xff\"") {
                Assert::same([422, '"payload" isn\'t valid JSON'], [$answer->status, json_decode($answer->body)->error], $bad);
            }
        }
        // A NUL isn't nothing; 1e400 can be read but not written again, and what is nested deeper no transport can wrap
        foreach (["\0", " \0 ", '1e400', '{"a":[-1e999]}', str_repeat('[', 511) . str_repeat(']', 511)] as $bad) {
            Assert::same([422, '"payload" isn\'t valid JSON'], $send('orders', $bad), substr($bad, 0, 20));
        }
        foreach ([str_repeat('c', 5000), "a\0b", "a b\n", 'a,b'] as $name) {
            $problem = Live::channelProblem(trim($name));
            Assert::same($problem === null ? 200 : 422, $send($name)[0], 'what publish() refuses: ' . substr((string) json_encode($name), 0, 40));
        }
        Assert::true(Live::channelProblem(str_repeat('c', 5000)) !== null);
        // 64 KiB, and one byte more: also when the longer one isn't JSON (it isn't even read then)
        $before = count(Db::table('_lyn_live_events')->get());
        $most = '"' . str_repeat('x', 65534) . '"';
        Assert::same([200, true, true], $send('orders', $most));
        Assert::same([422, '"payload" is longer than 64 KiB'], $send('orders', $most . ' '));
        Assert::same([422, '"payload" is longer than 64 KiB'], $send('orders', str_repeat('{', 65537)));
        Assert::same($before + 1, count(Db::table('_lyn_live_events')->get()));
        foreach (['', '  ', "\n"] as $none) {
            $send('orders', $none);
            Assert::same('null', $this->ask('live')['events'][0]['payload'], 'without a payload');
        }
    }

    private function liveWithoutAnything(): void
    {
        Assert::same([[], [], null], array_values(array_intersect_key($this->ask('live'), ['channels' => 1, 'events' => 1, 'error' => 1])) === [null, [], []] ? [[], [], null] : [], 'no table yet: no events');
        Assert::true(!Schema::hasTable('_lyn_live_events'), 'and looking made none');
        Live::channel('orders', static fn (): bool => true);
        Db::reset();
        $live = $this->ask('live');
        Assert::same([200, null, 'No database is connected, and that is where events are kept', 'orders'], [$live['http'], $live['events'], $live['error'], $live['channels'][0]['name']]);
        Assert::same(500, $this->ask('live/send', ['channel' => 'orders'])['http'], 'an event that can\'t be kept');
        // Live's own connection
        Db::connect('sqlite::memory:', name: 'events');
        Live::useConnection('events');
        $this->ask('live/send', ['channel' => 'orders', 'payload' => '7']);
        Assert::same('7', $this->ask('live')['events'][0]['payload']);
    }

    private function otherTransports(): void
    {
        $plain = new class implements TransportInterface {
            public ?string $fails = null;

            public function publish(string $channel, string $event, mixed $payload = null, ?int $now = null): int
            {
                return $this->fails === null ? 1 : throw new RuntimeException($this->fails);
            }

            public function latestCursor(): int
            {
                return 0;
            }

            public function since(array $channels, int $afterId = 0, int $limit = 50): array
            {
                return ['cursor' => 0, 'events' => []];
            }

            public function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array
            {
                return null;
            }

            public function prune(int $olderThanSeconds = 3600, ?int $now = null): int
            {
                return 0;
            }
        };
        Live::channel('orders', static fn (): bool => true);
        Live::useTransport($plain);
        $live = $this->ask('live');
        Assert::same(['custom', 'process', null, "This transport can't list its events", 'orders'], [$live['transport'], $live['scope'], $live['events'], $live['error'], $live['channels'][0]['name']]);
        $plain->fails = 'redis://app:' . self::SECRET . '@cache.internal said no';
        $answer = $this->ask('live/send', ['channel' => 'orders']);
        Assert::same([500, 'redis://••••••••@cache.internal said no'], array_values($answer), 'an event that didn\'t go out isn\'t called sent');
        Live::useMercure('https://hub.example/.well-known/mercure', str_repeat('p', 32), str_repeat('s', 32));
        $live = $this->ask('live');
        Assert::same(['mercure', 'shared', null, "This transport can't list its events"], [$live['transport'], $live['scope'], $live['events'], $live['error']]);
        Assert::notContains('hub.example', (string) json_encode($live), 'no address');
    }

    private function liveOnRedis(): void
    {
        $dsn = getenv('LYN_TEST_REDIS_DSN');
        $server = null;
        if (!is_string($dsn) || $dsn === '') {
            $port = HmrBinary::freePort();
            $server = proc_open([Assert::php(), __DIR__ . '/redis-server.php', (string) $port], [1 => ['file', Os::NOTHING, 'w'], 2 => ['file', Os::NOTHING, 'w']], $pipes);
            self::until(static fn (): bool => @fsockopen('127.0.0.1', $port) !== false, 'the test server starts');
            $dsn = "redis://127.0.0.1:{$port}/0";
        }
        $prefix = 'lyn[test]*' . bin2hex(random_bytes(4)); // (as a pattern it would find other keys, or none)
        try {
            Live::useRedis($dsn, $prefix, 5);
            $live = $this->ask('live');
            Assert::same(['redis', 'shared', [], [], null], [$live['transport'], $live['scope'], $live['channels'], $live['events'], $live['error']]);
            for ($i = 1; $i <= 60; $i++) {
                Live::publish('c' . $i, ['n' => $i]);
            }
            for ($i = 1; $i <= 8; $i++) {
                Live::publish('busy', ['big' => 9007199254740993, 'empty' => new \stdClass(), 'i' => $i]);
            }
            Live::publish("odd: ' \"x\" *?[]", ["\0k" => 1]);
            $live = $this->ask('live');
            Assert::same([50, null], [count($live['events']), $live['error']]);
            Assert::same(['odd: \' "x" *?[]', 'busy', 'c60', 'c59'], array_slice(array_column($live['channels'], 'name'), 0, 4), 'the latest event first');
            Assert::same(62, count($live['channels']));
            Assert::same('{"\u0000k":1}', $live['events'][0]['payload']);
            Assert::same('{"big":9007199254740993,"empty":{},"i":8}', $live['events'][1]['payload']);
            Assert::same(['busy', 'busy', 'busy', 'busy', 'busy', 'c60'], array_slice(array_column($live['events'], 'channel'), 1, 6), 'the five that are kept of it');
            $ids = array_column($live['events'], 'id');
            $sorted = $ids;
            rsort($sorted);
            Assert::same($sorted, $ids);
            // Redis without its data: the next event is still newer than the last one an open page has seen
            $last = Live::latestCursor();
            (new \Lyn\Redis\Connection($dsn))->cmd(['DEL', "{$prefix}:seq"]);
            (new \Lyn\Redis\Connection($dsn))->cmd(['DEL', "{$prefix}:ch:c1"]);
            Assert::same(0, Live::latestCursor());
            self::until(static fn (): bool => (int) (microtime(true) * 1000) > $last, 'the clock is past the last number');
            $next = Live::publish('c1', ['n' => 1]);
            Assert::true($next > $last, "{$next} after {$last}");
            $new = Live::since(['c1', 'busy'], $last);
            Assert::same([$next, [$next]], [$new['cursor'], array_column($new['events'], 'id')]);
            // Another app's channels on the same server aren't in the list
            Assert::same([], (new RedisTransport($dsn, 'lyn[test]*'))->recent(5)['channels']);
            for ($i = 0; $i < 1000; $i++) {
                (new \ReflectionMethod(Live::transport(), 'cmds'))->invoke(Live::transport(), [['ZADD', "{$prefix}:ch:many{$i}", '1', '{}']]);
            }
            $live = $this->ask('live');
            Assert::same([null, 'More than 1000 channels: too many to list'], [$live['events'], $live['error']]);
        } finally {
            if ($server === null) {
                $redis = new \Lyn\Redis\Connection($dsn);
                foreach ([...array_map(static fn (int $i): string => "c{$i}", range(1, 60)), 'busy', "odd: ' \"x\" *?[]", ...array_map(static fn (int $i): string => "many{$i}", range(0, 999))] as $name) {
                    $redis->cmd(['DEL', "{$prefix}:ch:{$name}"]);
                }
                $redis->cmd(['DEL', "{$prefix}:seq"]);
            } else {
                proc_terminate($server);
                proc_close($server);
            }
        }
    }

    /** No part of a password is in an answer, whatever goes wrong with the address it is in. */
    private function redisThatIsDown(): void
    {
        foreach (['redis://app:' . self::SECRET . '@127.0.0.1:1/0', 'redis://app:' . rawurlencode(self::SECRET) . '@127.0.0.1:1/0', 'redis://:' . self::SECRET . '@[::1]:1', self::SECRET] as $dsn) {
            Live::useRedis($dsn);
            $live = $this->send('live', null);
            $sent = $this->send('live/send', '{"channel":"orders"}');
            Assert::same([200, 500], [$live->status, $sent->status], $dsn);
            $decoded = json_decode($live->body);
            Assert::true($decoded->events === null && is_string($decoded->error) && $decoded->error !== '', $live->body);
            Assert::true(json_decode($sent->body)->error !== '', $sent->body);
            foreach (['S3cr', 'et@1', 'et%40', 'app:'] as $part) {
                Assert::notContains($part, $live->body . $sent->body);
            }
        }
        // The cache's page says it in the same way
        Cache::useStore(new class implements \Lyn\Cache\Store, \Lyn\Cache\Listing {
            public function get(string $key): ?string
            {
                return null;
            }

            public function put(string $key, string $value, ?int $seconds): void
            {
            }

            public function forget(string $key): void
            {
            }

            public function flush(): void
            {
            }

            public function increment(string $key, int $by, ?int $seconds): int
            {
                return $by;
            }

            public function entries(int $limit): array
            {
                throw new RuntimeException('redis://app:S3cr/et@1@cache.internal is down');
            }
        });
        Assert::same('redis://••••••••@cache.internal is down', $this->ask('cache')['error']);
    }

    // ------------------------------------------------------------------------------------------ schedules

    private function tasksAreListed(): void
    {
        $this->boot("
            Schedule::call(fn () => 1, 'clean-up')->dailyAt('03:00')->timezone('Asia/Tokyo')->description('Old files');
            Schedule::call(fn () => 1, '名前 </script> \"é\"')->cron('0 0 31 2 *');
            Schedule::call(fn () => 1, 'leap')->cron('0 0 29 2 *');
            Schedule::call(fn () => 1, 'odd')->expression = 'not a cron';
            Schedule::call(fn () => 1, 'zone')->timezone = 'Mars/Olympus';
            Schedule::call(fn () => 1, 'never due')->when(fn () => throw new RuntimeException('asked'))->skip(fn () => true);
        ");
        $answer = $this->ask('schedules');
        Assert::same([200, 'shared', 6], [$answer['http'], $answer['scope'], count($answer['tasks'])]);
        $tasks = array_column($answer['tasks'], null, 'name');
        $next = new \DateTimeImmutable('today 03:00', new \DateTimeZone('Asia/Tokyo'));
        $next = $next->getTimestamp() > time() ? $next : $next->modify('+1 day');
        Assert::same([
            'id' => '0:clean-up', 'name' => 'clean-up', 'description' => 'Old files', 'expression' => '0 3 * * *', 'timezone' => 'Asia/Tokyo', 'problem' => null,
            'nextRun' => $next->getTimestamp(), 'running' => false, 'lastRun' => null,
        ], $tasks['clean-up']);
        $odd = $tasks['名前 </script> "é"'];
        Assert::same([null, null, null, date_default_timezone_get()], [$odd['description'], $odd['problem'], $odd['nextRun'], $odd['timezone']], '31 February: never, and that is no problem');
        Assert::same('02-29 00:00', date('m-d H:i', (int) $tasks['leap']['nextRun']));
        Assert::contains("'not a cron'", $tasks['odd']['problem']);
        Assert::contains('Mars/Olympus', $tasks['zone']['problem']);
        Assert::same([null, null], [$tasks['odd']['nextRun'], $tasks['zone']['nextRun']], 'one bad task doesn\'t hide the others');
        Assert::true($tasks['never due']['nextRun'] > time() && $tasks['never due']['nextRun'] <= time() + 60, 'the conditions aren\'t asked');
        Schedule::reset();
        Assert::same([], $this->ask('schedules')['tasks']);
    }

    private function runNow(): void
    {
        $secret = self::SECRET;
        $this->boot("
            Schedule::call(function () use (\$note) { \$note('ran'); echo '</script>printed'; Mailer::send(Message::make()->from('a@x.example')->to('b@x.example')->subject('From a task')->text('Hi')); }, 'mails')->dailyAt('03:00');
            Schedule::call(fn () => throw new RuntimeException('redis://app:{$secret}@cache.internal is down'), 'broken')->when(fn () => false)->onOneServer();
            Schedule::call(fn () => throw new RuntimeException(''), 'silent');
            Schedule::call(function () { Db::statement('CREATE TABLE left_open (id INTEGER)'); Db::pdo()->beginTransaction(); Db::statement('INSERT INTO left_open VALUES (1)'); }, 'transaction');
            Schedule::call(fn () => \$note('odd'), 'odd name: </script> \"é\" \$(id) `id`')->expression = 'not a cron';
        ");
        $notes = static fn (): array => glob(PrivateDir::temp('task-runs') . '/*.json') ?: [];
        $before = $notes();
        $answer = $this->ask('schedules/run', ['id' => '0:mails']);
        $new = array_diff($notes(), $before); // (perhaps those of another test on this computer, which go too)
        self::until(static fn (): bool => array_filter($new, is_file(...)) === [], 'the file with the result is gone');
        Assert::same([200, true, 'ran', null], [$answer['http'], $answer['ok'], $answer['status'], $answer['error']]);
        Assert::true(is_numeric($answer['durationMs']) && !str_contains((string) json_encode($answer), 'printed'), 'what it prints isn\'t in the answer');
        Assert::same('x', $this->noted('ran'), 'once');
        Assert::same('0', ini_get('max_execution_time'), 'a process without a time limit doesn\'t get one');
        ini_set('max_execution_time', '20');
        $this->ask('schedules/run', ['id' => '2:silent']);
        Assert::same('60', ini_get('max_execution_time'), 'one that would end while Studio waits gets a longer one');
        ini_set('max_execution_time', '0');
        $last = $this->ask('schedules')['tasks'][0]['lastRun'];
        Assert::same(['ran', null, (float) $answer['durationMs']], [$last['status'], $last['error'], (float) $last['durationMs']]);
        Assert::true(abs(time() - $last['startedAt']) < 60);
        Assert::same(['From a task'], array_column($this->ask('mail')['messages'], 'subject'), 'and the mail it sent is in the list');

        $answer = $this->ask('schedules/run', ['id' => '1:broken']);
        Assert::same([200, false, 'failed', 'redis://••••••••@cache.internal is down'], [$answer['http'], $answer['ok'], $answer['status'], $answer['error']], 'not asked: when(), and who claims the minute');
        Assert::same(['failed', 'redis://••••••••@cache.internal is down'], array_values(array_intersect_key($this->ask('schedules')['tasks'][1]['lastRun'], ['status' => 1, 'error' => 1])));
        Assert::notContains('S3cr', Os::contents($this->dir . '/.lyn-cache/studio/*.json'), 'nor is it kept');
        Assert::same('The task failed', $this->ask('schedules/run', ['id' => '2:silent'])['error']);
        Assert::same('The task failed', $this->ask('schedules')['tasks'][2]['lastRun']['error'], 'the list says the same');

        Assert::same('ran', $this->ask('schedules/run', ['id' => '3:transaction'])['status']);
        Assert::same(0, (int) Db::table('left_open')->count(), 'a transaction it left open is rolled back');
        Assert::same(['ran', 'x'], [$this->ask('schedules/run', ['id' => '4:odd name: </script> "é" $(id) `id`'])['status'], $this->noted('odd')], 'a task the scheduler can\'t run, with a name for a shell');
    }

    private function tasksThatEndTheProcess(): void
    {
        $this->boot("
            Schedule::call(function () { exit(4); }, 'quits');
            Schedule::call(function () { exit; }, 'quits well');
            Schedule::call(function () { require __DIR__ . '/broken-syntax.php'; }, 'syntax');
            Schedule::call(function () { \$x = null; \$x->go(); }, 'error');
            Schedule::call(function () { ini_set('display_errors', '0'); ini_set('log_errors', '0'); ini_set('memory_limit', '20M'); \$a = []; while (true) { \$a[] = str_repeat('x', 1000000); } }, 'memory');
            Schedule::call(function () { posix_kill(getmypid(), SIGKILL); }, 'killed');
            Schedule::call(function () { unlink(substr(end(\$_SERVER['argv']), strlen('--studio='))); }, 'clears the temporary files');
        ");
        file_put_contents($this->dir . '/app/broken-syntax.php', '<?php function (');
        $says = [
            '0:quits' => 'The task ended its process (exit code 4)', '1:quits well' => 'The task ended its process (exit code 0)', '2:syntax' => null, '3:error' => 'Call to a member function go() on null',
            '4:memory' => 'The task ended its process (exit code 255)', '5:killed' => 'The task ended its process (signal 9)',
            '6:clears the temporary files' => 'The task ended its process (exit code 0)', // (its result was in one)
        ];
        foreach ($says as $id => $error) {
            if ($id === '5:killed' && !function_exists('posix_kill')) {
                continue;
            }
            $answer = $this->ask('schedules/run', ['id' => $id]);
            Assert::same([200, false, 'failed'], [$answer['http'], $answer['ok'], $answer['status']], "{$id}: " . json_encode($answer));
            $error === null || Assert::same($error, $answer['error'], $id);
        }
        $runs = array_column($this->ask('schedules')['tasks'], 'lastRun', 'id');
        foreach (['0:quits', '1:quits well', '4:memory'] as $id) {
            Assert::same(['failed', null, "The task's process ended before it finished"], [$runs[$id]['status'], $runs[$id]['durationMs'], $runs[$id]['error']], $id);
        }
    }

    private function tasksOfTheSameName(): void
    {
        $this->boot("
            Schedule::call(fn () => \$note('first'), 'twin');
            Schedule::call(fn () => throw new RuntimeException('second'), 'twin');
        ");
        $this->ask('schedules/run', ['id' => '1:twin']);
        $tasks = $this->ask('schedules')['tasks'];
        Assert::same([null, 'second', ''], [$tasks[0]['lastRun'], $tasks[1]['lastRun']['error'], $this->noted('first')], 'each has its own runs');
        $this->ask('schedules/run', ['id' => '0:twin']);
        Assert::same(['ran', 'failed'], array_map(static fn (array $t): string => $t['lastRun']['status'], $this->ask('schedules')['tasks']));
        // Another task is put before them: their runs move along, and an id from before finds nothing
        $this->boot("
            Schedule::call(fn () => 1, 'new');
            Schedule::call(fn () => \$note('first'), 'twin');
            Schedule::call(fn () => throw new RuntimeException('second'), 'twin');
        ");
        Assert::same([null, 'ran', 'failed'], array_map(static fn (array $t): ?string => $t['lastRun']['status'] ?? null, $this->ask('schedules')['tasks']));
        Assert::same(404, $this->ask('schedules/run', ['id' => '0:twin'])['http']);
        // A task that is gone is forgotten at the next run of another
        $this->boot("Schedule::call(fn () => 1, 'new');");
        $this->ask('schedules/run', ['id' => '0:new']);
        Assert::same(1, count((array) json_decode((string) file_get_contents($this->dir . '/.lyn-cache/studio/schedule.json'), true)));
    }

    private function twiceAtOnce(): void
    {
        $wait = "\$note('started'); while (\$waits()) { usleep(5000); } \$note('effect');";
        $this->boot("
            Schedule::call(function () use (\$note, \$waits) { {$wait} }, 'slow');
            Schedule::call(function () use (\$note) { \$note('other'); }, 'other');
        ");
        $this->ask('schedules'); // Studio is in use
        $first = proc_open([Assert::php(), '-r', '
            require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; Lyn\Autoloader::register();
            $p = Lyn\Project::fromConfigFile(' . var_export($this->dir . '/lyn.json', true) . '); $p->runBootstrap();
            echo json_encode((new Lyn\Dev\TaskRuns())->run($p, "0:slow"));'], [1 => ['pipe', 'w'], 2 => ['file', Os::NOTHING, 'w']], $pipes);
        self::until(fn (): bool => $this->noted('started') !== '', 'the first run starts');
        Assert::same(['ok' => false, 'status' => 'skipped', 'durationMs' => null, 'error' => 'Not run: it is still running'], array_diff_key($this->ask('schedules/run', ['id' => '0:slow']), ['http' => 1]));
        $task = $this->ask('schedules')['tasks'][0];
        Assert::same([true, null], [$task['running'], $task['lastRun']], 'it is still running, and a skip is no run');
        Assert::same('ran', $this->ask('schedules/run', ['id' => '1:other'])['status'], 'another task can run meanwhile');
        touch($this->dir . '/go');
        Assert::same('ran', json_decode((string) stream_get_contents($pipes[1]))->status ?? null);
        proc_close($first);
        Assert::same('x', $this->noted('effect'), 'one effect');
        $task = $this->ask('schedules')['tasks'][0];
        Assert::same([false, 'ran'], [$task['running'], $task['lastRun']['status']]);
        Assert::same('ran', $this->ask('schedules/run', ['id' => '0:slow'])['status'], 'the lock is given back');
    }

    private function tasksThatTakeLong(): void
    {
        $wait = "while (\$waits()) { usleep(5000); }";
        $this->boot("Schedule::call(function () use (\$waits) { {$wait} throw new RuntimeException('at last'); }, 'slow')->withoutOverlapping();");
        $this->wait = 0.4;
        $sockets = array_map(static fn () => stream_socket_server('tcp://127.0.0.1:0'), range(1, 12)); // (more than up to number 9)
        $start = microtime(true);
        $answer = $this->ask('schedules/run', ['id' => '0:slow']);
        Assert::same(['http' => 200, 'ok' => true, 'status' => 'running', 'durationMs' => null, 'error' => null], $answer);
        Assert::true(microtime(true) - $start < 3, 'Studio doesn\'t wait for it');
        self::until(fn (): bool => $this->ask('schedules')['tasks'][0]['running'] === true, 'the list says that it runs');
        // It has none of the sockets that were open here: one that this process stops listening on is free
        foreach ($sockets as $socket) {
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            // (Windows hands every open socket on to the task, and nothing can keep it from that)
            Assert::true(Os::WINDOWS || @stream_socket_client("tcp://{$address}", $code, $message, 1) === false, "nobody listens on {$address} any more");
        }
        touch($this->dir . '/go');
        self::until(fn (): bool => $this->ask('schedules')['tasks'][0]['running'] === false, 'it ends by itself');
        Assert::same(['failed', 'at last'], array_values(array_intersect_key($this->ask('schedules')['tasks'][0]['lastRun'], ['status' => 1, 'error' => 1])), 'and its result is in the list');
    }

    /** Studio says "running" for a task that hasn't begun when it stops waiting: then it must still begin */
    private function anAppThatStartsSlowly(): void
    {
        $this->boot("if (PHP_SAPI === 'cli' && in_array('schedule:run', \$_SERVER['argv'] ?? [], true)) { while (\$waits()) { usleep(5000); } } Schedule::call(fn () => \$note('ran'), 'late');");
        $running = ['http' => 200, 'ok' => true, 'status' => 'running', 'durationMs' => null, 'error' => null];
        $files = static fn (): array => glob(PrivateDir::temp('task-runs') . '/*.json') ?: [];
        $before = $files();
        $new = static fn (): array => array_filter(array_diff($files(), $before), static fn (string $file): bool => str_contains((string) @file_get_contents($file), '0:late'));
        foreach ([[0.0, 'x', "php itself hasn't started"], [0.5, "x\nx", 'the app is starting']] as [$wait, $ran, $what]) {
            $this->wait = $wait;
            Assert::same($running, $this->ask('schedules/run', ['id' => '0:late']), $what);
            touch($this->dir . '/go');
            self::until(fn (): bool => $this->noted('ran') === $ran, "it runs: {$what}");
            self::until(static fn (): bool => $new() === [], 'and its request is gone');
            unlink($this->dir . '/go');
        }
    }

    /** The lock is the process's: it goes with it, also when a program that the task started goes on, and only its own does */
    private function aCrashGivesTheLockBack(): void
    {
        // (cmd.exe can't leave a program running and say its number: there the task only ends)
        $goesOn = Os::WINDOWS ? '' : "exec('sleep 20 > /dev/null 2>&1 & echo $!', \$out); \$note('pid', \$out[0]);";
        $this->boot("
            Schedule::call(function () use (\$note) { \$note('started'); {$goesOn} exit(3); }, 'crashes')->withoutOverlapping();
        ");
        try {
            Assert::same('The task ended its process (exit code 3)', $this->ask('schedules/run', ['id' => '0:crashes'])['error']);
            Assert::same('The task ended its process (exit code 3)', $this->ask('schedules/run', ['id' => '0:crashes'])['error'], 'it can run again');
            // Another run holds the lock: one that didn't get it doesn't give it back
            $held = fopen($this->dir . '/locks/' . sha1('crashes') . '.lock', 'c');
            flock($held, LOCK_EX);
            Assert::same(['skipped', 'skipped'], [$this->ask('schedules/run', ['id' => '0:crashes'])['status'], $this->ask('schedules/run', ['id' => '0:crashes'])['status']]);
            fclose($held);
            Assert::same("x\nx", $this->noted('started'));
        } finally {
            foreach (array_filter(explode("\n", $this->noted('pid'))) as $pid) {
                exec('kill ' . (int) $pid . ' 2>/dev/null');
            }
        }
    }

    /** The scheduler and Run now don't take each other's minute, and do keep each other's lock. */
    private function runNowAndTheScheduler(): void
    {
        $wait = "\$note('started'); while (\$waits()) { usleep(5000); }";
        $this->boot("
            Schedule::call(fn () => \$note('due'), 'due')->everyMinute()->onOneServer();
            Schedule::call(function () use (\$note, \$waits) { {$wait} }, 'alone')->withoutOverlapping();
        ");
        touch($this->dir . '/go');
        ActivityStore::keepIn($this->project->cacheDir());
        Assert::same(200, $this->ask('schedules')['http']);
        Cache::fake();
        Assert::same(['ran', 'ran'], array_column(Schedule::runDue(), 'status'));
        Assert::same(['ran', 'ran'], array_map(static fn (array $t): string => $t['lastRun']['status'], $this->ask('schedules')['tasks']), 'a run of the scheduler is in the list');
        Assert::same('ran', $this->ask('schedules/run', ['id' => '0:due'])['status'], 'in the minute that the scheduler ran it');
        Assert::same("x\nx", $this->noted('due'));
        Cache::reset();
        Cache::fake();
        $this->ask('schedules/run', ['id' => '0:due']);
        Assert::same('ran', Schedule::runDue()[0]['status'], 'and the other way round: it is still due');
        // The same with one cache for both, as servers that share a Redis have
        Cache::fake();
        $at = new \DateTimeImmutable();
        $now = static fn (): string => Schedule::runNow(Schedule::all()[0])['status'];
        Assert::same(['ran', 'ran', 'ran', 'skipped_server', 'ran'], [$now(), $now(), Schedule::runDue($at)[0]['status'], Schedule::runDue($at)[0]['status'], $now()]);
        // While the scheduler runs it
        unlink($this->dir . '/go');
        file_put_contents($this->dir . '/started', '');
        $worker = proc_open([Assert::php(), dirname(__DIR__) . '/bin/lyn', 'schedule:run', $this->dir . '/lyn.json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::until(fn (): bool => $this->noted('started') !== '', 'the scheduler starts it');
        Assert::same(['skipped', 'Not run: it is still running'], array_values(array_intersect_key($this->ask('schedules/run', ['id' => '1:alone']), ['status' => 1, 'error' => 1])));
        Assert::same(true, $this->ask('schedules')['tasks'][1]['running'], 'a run of the scheduler is seen while it goes on');
        touch($this->dir . '/go');
        Assert::contains('alone', (string) stream_get_contents($pipes[1]));
        proc_close($worker);
    }

    private function nobodyIsSignedInInATask(): void
    {
        $this->boot("Schedule::call(fn () => \$note('who', json_encode([Auth::user(), \$_SERVER['HTTP_HOST'] ?? null, \$_POST, PHP_SAPI, getenv('SHOP_REGION'), getcwd()])), 'who');");
        Auth::configure(currentUserResolver: static fn (): array => ['id' => 1, 'name' => 'Ada']);
        putenv('SHOP_REGION=eu');
        $_SERVER['HTTP_HOST'] = 'shop.test';
        try {
            Assert::same('ran', $this->ask('schedules/run', ['id' => '0:who'])['status']);
        } finally {
            putenv('SHOP_REGION');
            unset($_SERVER['HTTP_HOST']);
        }
        Assert::same([null, null, [], 'cli', 'eu', \getcwd()], json_decode($this->noted('who'), true), 'no user, no request; the same environment and folder');
    }

    private function tasksThatCannotRun(): void
    {
        // Registered by something else than the bootstrap file (a page): the command that runs tasks doesn't know it
        Schedule::call(static fn (): int => 1, 'from a page');
        $answer = $this->ask('schedules/run', ['id' => '0:from a page']);
        Assert::same([200, false, 'failed'], [$answer['http'], $answer['ok'], $answer['status']]);
        Assert::contains('"bootstrap" in lyn.json', $answer['error']);
        // A project without a lyn.json (Studio in a Laravel app)
        unlink($this->dir . '/lyn.json');
        $answer = $this->ask('schedules/run', ['id' => '0:from a page']);
        Assert::same('failed', $answer['status']);
        Assert::contains('needs a lyn.json', $answer['error']);
        // What the command answers by itself, to a file with nothing in it
        $file = $this->dir . '/request.json';
        foreach (['', '{}', '{"id":5}', 'x'] as $request) {
            file_put_contents($file, $request);
            TaskRuns::child($this->project, $file, TaskRuns::take($file));
            Assert::same('failed', json_decode((string) file_get_contents($file))->status, $request);
        }
        unlink($file);
        TaskRuns::child($this->project, $file, TaskRuns::take($file));
        Assert::true(!file_exists($file), 'Studio stopped waiting and deleted it: it isn\'t made again');
        file_put_contents($file, '{"id":"0:late","alone":true}');
        Assert::same(['0:late', false], [TaskRuns::take($file), file_exists($file)], 'nobody waits any more: who reads it deletes it');
        // In this process, as the command does it
        Schedule::call(static fn () => throw new RuntimeException("\xff"), 'bytes');
        Schedule::call(static fn (): int => 1, 'fine')->withoutOverlapping();
        foreach (['1:bytes' => ['failed', '�'], '2:fine' => ['ran', null]] as $id => $expected) {
            file_put_contents($file, json_encode(['id' => $id]));
            TaskRuns::child($this->project, $file, TaskRuns::take($file));
            $result = json_decode((string) file_get_contents($file), true);
            Assert::same($expected, [$result['status'], $result['error']], $id);
        }
        $held = fopen($this->dir . '/locks/' . sha1('fine') . '.lock', 'c');
        flock($held, LOCK_EX);
        file_put_contents($file, '{"id":"2:fine"}');
        TaskRuns::child($this->project, $file, TaskRuns::take($file));
        Assert::same(['skipped', 'Not run: it is still running'], array_values(array_diff_key(json_decode((string) file_get_contents($file), true), ['durationMs' => 1])));
        fclose($held);
        // Another Run now of it has not ended (its lock is of the project's and the task's name)
        $held = fopen(\Lyn\Runtime\PrivateDir::temp('task-runs') . '/' . sha1($this->project->basePath() . "\n2:fine") . '.lock', 'c');
        flock($held, LOCK_EX);
        file_put_contents($file, '{"id":"2:fine"}');
        TaskRuns::child($this->project, $file, TaskRuns::take($file));
        Assert::same(['status' => 'skipped', 'durationMs' => null, 'error' => 'Not run: it is still running'], json_decode((string) file_get_contents($file), true));
        fclose($held);
        // As the command it is
        $this->boot("Schedule::call(fn () => \$note('run'), 'fine');");
        file_put_contents($file, '{"id":"0:fine"}');
        ob_start();
        $code = (new \Lyn\Cli\Application())->run(['lyn', 'schedule:run', $this->dir . '/lyn.json', '--studio=' . $file]);
        Assert::same([0, '', 'ran', 'x'], [$code, ob_get_clean(), json_decode((string) file_get_contents($file))->status, $this->noted('run')]);
        // A php that may not start programs
        // (in a file: a command line on Windows loses the quotes in it)
        file_put_contents($script = $this->dir . '/no-programs.php', '<?php
            require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; Lyn\Autoloader::register();
            $p = Lyn\Project::fromConfigFile(' . var_export($this->dir . '/lyn.json', true) . '); $p->runBootstrap();
            echo json_encode((new Lyn\Dev\TaskRuns())->run($p, "0:fine"));');
        $said = shell_exec(escapeshellarg(Assert::php()) . ' -d disable_functions=proc_open ' . escapeshellarg($script));
        Assert::same([false, 'failed', null, "php can't be started, so the task didn't run (is proc_open in disable_functions?)"], array_values((array) json_decode((string) $said, true)));
        Assert::same('x', $this->noted('run'), 'and it wasn\'t run');
    }

    /** A run whose process is gone isn't going on for ever. */
    private function aDeadRun(): void
    {
        $this->boot("Schedule::call(fn () => 1, 'fine'); Schedule::call(function () { sleep(60); }, 'slow');");
        $store = new ActivityStore($this->project->cacheDir());
        $this->ask('schedules');
        $worker = proc_open([Assert::php(), '-r', '
            require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; Lyn\Autoloader::register();
            $p = Lyn\Project::fromConfigFile(' . var_export($this->dir . '/lyn.json', true) . '); $p->runBootstrap();
            Lyn\Dev\ActivityStore::keepIn($p->cacheDir()); Lyn\Schedule\Schedule::runNow(Lyn\Schedule\Schedule::all()[1]);'], [1 => ['file', Os::NOTHING, 'w'], 2 => ['file', Os::NOTHING, 'w']], $pipes);
        self::until(fn (): bool => $this->ask('schedules')['tasks'][1]['running'] === true, 'it runs');
        proc_terminate($worker, 9);
        proc_close($worker);
        $task = $this->ask('schedules')['tasks'][1];
        Assert::same([false, 'failed', null, "The task's process ended before it finished"], [$task['running'], $task['lastRun']['status'], $task['lastRun']['durationMs'], $task['lastRun']['error']]);
        Assert::same(1, count(glob($this->dir . '/.lyn-cache/studio/runs/*.run') ?: []), 'looking changes nothing');
        ActivityStore::keepIn($this->project->cacheDir());
        Schedule::runNow(Schedule::all()[0]);
        Assert::same([], glob($this->dir . '/.lyn-cache/studio/runs/*'), 'the next run tidies up');
        Assert::same('failed', $this->ask('schedules')['tasks'][1]['lastRun']['status'], 'and it is still known');
        Assert::same(true, isset($store->runs()[ActivityStore::taskKeys(Schedule::all())[1]]['last']));
    }

    // ----------------------------------------------------------------------------------------------- mail

    /** From now on this process keeps mails, as a web server does. */
    private function keeping(): ActivityStore
    {
        $store = new ActivityStore($this->project->cacheDir());
        $store->renew();
        ActivityStore::keepIn($this->project->cacheDir());
        return $store;
    }

    private static function message(string $subject = 'Hello'): Message
    {
        return Message::make()->from('shop@x.example', 'Shop')->to('ann@x.example', 'Ann')->subject($subject)->text('Hi');
    }

    private function mailsAreListed(): void
    {
        Assert::same(['http' => 200, 'scope' => 'shared', 'messages' => []], $this->ask('mail'));
        $this->keeping();
        Mailer::configure(new ArrayTransport());
        Mailer::send(self::message('First'));
        Mailer::send(self::message("<b>\"Zoë\" & 😀</b>")->to('bob@x.example')->cc('cy@x.example')->bcc('di@x.example')->replyTo('desk@x.example')->html('<p>Hi</p>')
            ->header('X-Order', '7')->attachData('secret content of the file', 'päper "1".pdf', 'application/pdf'));
        $list = $this->ask('mail')['messages'];
        Assert::same(["<b>\"Zoë\" & 😀</b>", 'First'], array_column($list, 'subject'), 'the newest first');
        Assert::same(['id', 'sentAt', 'to', 'recipients', 'subject', 'transport', 'status', 'error'], array_keys($list[0]));
        Assert::same([['Ann <ann@x.example>', 'bob@x.example'], 4, 'memory', 'logged', null], [$list[0]['to'], $list[0]['recipients'], $list[0]['transport'], $list[0]['status'], $list[0]['error']]);
        Assert::true(is_string($list[0]['id']) && abs(time() - $list[0]['sentAt']) < 60);
        $answer = $this->send('mail/message', null, ['id' => $list[0]['id']]);
        $mail = json_decode($answer->body, true);
        Assert::same(['Date', 'Message-ID', 'MIME-Version', 'X-Order', 'Content-Type'], array_column($mail['headers'], 'name'), 'every header that has no field of its own');
        $mail['headers'] = array_values(array_filter($mail['headers'], static fn (array $h): bool => $h['name'] === 'X-Order'));
        Assert::same([
            'id' => $list[0]['id'], 'sentAt' => $list[0]['sentAt'], 'from' => 'Shop <shop@x.example>', 'replyTo' => 'desk@x.example', 'to' => ['Ann <ann@x.example>', 'bob@x.example'], 'cc' => ['cy@x.example'],
            'bcc' => ['di@x.example'], 'recipients' => 4, 'subject' => "<b>\"Zoë\" & 😀</b>", 'transport' => 'memory', 'status' => 'logged', 'error' => null, 'text' => 'Hi', 'html' => '<p>Hi</p>', 'cut' => false,
            'headers' => [['name' => 'X-Order', 'value' => '7']], 'attachments' => [['name' => 'päper "1".pdf', 'type' => 'application/pdf', 'bytes' => 26]],
        ], $mail);
        Assert::notContains('secret content', $answer->body);
        Assert::notContains('secret content', Os::contents($this->dir . '/.lyn-cache/studio/mail/*'), 'nor is it on the disk');
        $one = json_decode($this->send('mail/message', null, ['id' => $list[1]['id']])->body, true);
        Assert::same([null, null, [], []], [$one['replyTo'], $one['html'], $one['cc'], $one['attachments']]);
        Assert::same(['http' => 200, 'ok' => true], $this->ask('mail/clear', []));
        Assert::same(['http' => 200, 'ok' => true], $this->ask('mail/clear', []), 'an empty list too');
        Assert::same([], $this->ask('mail')['messages']);
        Assert::same([404, 'This mail is no longer kept'], array_values($this->ask('mail/message', null, ['id' => $list[0]['id']])));
        // An own transport's name, none at all, and the log
        Mailer::configure(new class implements \Lyn\Mail\TransportInterface {
            public function send(Message $message): string
            {
                return 'id';
            }
        });
        Mailer::send(self::message());
        Mailer::configure(new Fixtures\PigeonTransport());
        Mailer::send(self::message());
        Mailer::useLog($this->dir . '/mail.log');
        Mailer::send(self::message()->html(''));
        Assert::same([['log', 'logged'], ['PigeonTransport', 'sent'], ['custom', 'sent']], array_map(static fn (array $m): array => [$m['transport'], $m['status']], $this->ask('mail')['messages']));
        $logged = json_decode($this->send('mail/message', null, ['id' => $this->ask('mail')['messages'][0]['id']])->body, true);
        Assert::same(null, $logged['html'], 'an empty HTML is none');
        Assert::true(in_array('Message-ID', array_column($logged['headers'], 'name'), true), 'the headers that went out: ' . json_encode($logged['headers']));
        $id = array_column($logged['headers'], 'value', 'name')['Message-ID'];
        Assert::contains($id, (string) file_get_contents($this->dir . '/mail.log'), 'of this very message, not one made for the list');
        Assert::same([], array_intersect(['From', 'To', 'Subject', 'Cc', 'Bcc', 'Reply-To'], array_column($logged['headers'], 'name')), 'the others are fields of their own');
        // A service with an API writes the headers itself: those of the app are listed, and no key of it is
        foreach (['resend', 'postmark', 'mailgun'] as $provider) {
            Mailer::configure(new \Lyn\Mail\HttpApiTransport($provider, 'key-' . self::SECRET, 'mg.x.example', httpSender: static fn (): array => ['status' => 200, 'body' => '{"id":"1","MessageID":"1"}']));
            Mailer::send(self::message()->header('X-Order', '8'));
            $sent = $this->ask('mail')['messages'][0];
            Assert::same([$provider, 'sent'], [$sent['transport'], $sent['status']]);
            $answer = $this->send('mail/message', null, ['id' => $sent['id']])->body;
            Assert::same([['name' => 'X-Order', 'value' => '8']], json_decode($answer, true)['headers']);
            Assert::notContains('S3cr', $answer);
        }
        // A cache folder that can't be written: the mail goes out all the same
        ActivityStore::keepIn($this->file('a file', '') . '/cache');
        Assert::true(Mailer::send(self::message('Unkept')) !== '');
        $this->keeping();
        chmod($this->dir . '/.lyn-cache/studio/mail', 0500);
        Assert::true(Mailer::send(self::message('Unkept')) !== '');
        chmod($this->dir . '/.lyn-cache/studio/mail', 0700);
        if (!Os::WINDOWS && (!function_exists('posix_geteuid') || posix_geteuid() !== 0)) { // (root writes everywhere, and a mode closes no folder on Windows)
            Assert::notContains('Unkept', (string) json_encode($this->ask('mail')));
        }
        // The app's test helper isn't the app's mail
        Mailer::fake();
        Mailer::send(self::message('Faked'));
        Assert::notContains('Faked', (string) json_encode($this->ask('mail')));
        Mailer::configure(new ArrayTransport());
        Mailer::send(self::message('Again'));
        Assert::same('Again', $this->ask('mail')['messages'][0]['subject']);
    }

    private function mailsThatFail(): void
    {
        $this->keeping();
        Mailer::useSmtp('127.0.0.1', 1, 'app', self::SECRET, 'none');
        Assert::throws(static fn () => Mailer::send(self::message()), '', 'the app gets the error as before');
        Mailer::configure(new Fixtures\PigeonTransport('smtp://app:' . self::SECRET . '@mail.internal: password=' . self::SECRET . ' refused'));
        Assert::throws(static fn () => Mailer::send(self::message()->subject('')), 'refused');
        Env::load($this->file('.env', "APP_ENV=production\n"));
        Mailer::reset();
        Assert::throws(static fn () => Mailer::send(self::message()), 'No mailer is configured');
        Env::reset();
        putenv('APP_ENV');
        unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
        Mailer::configure(new Fixtures\PigeonTransport("\xff bytes"));
        Assert::throws(static fn () => Mailer::send(self::message()), 'bytes');
        $list = $this->ask('mail')['messages'];
        Assert::same(3, count($list), 'those of production aren\'t kept: ' . json_encode($list));
        Assert::same([['PigeonTransport', 'failed', '� bytes'], ['PigeonTransport', 'failed', 'smtp://••••••••@mail.internal: password=•••••••• refused']], array_map(static fn (array $m): array => [$m['transport'], $m['status'], $m['error']], array_slice($list, 0, 2)));
        Assert::same(['smtp', 'failed'], [$list[2]['transport'], $list[2]['status']]);
        Assert::same('', $list[1]['subject']);
        Assert::notContains('S3cr', Os::contents($this->dir . '/.lyn-cache/studio/mail/*'));
    }

    private function file(string $path, string $contents): string
    {
        file_put_contents("{$this->dir}/{$path}", $contents);
        return "{$this->dir}/{$path}";
    }

    /** Mail is mostly sent by `lyn queue:work`, and a list that only has the web server's would stay empty. */
    private function mailFromAWorker(): void
    {
        $this->boot("Mailer::useLog(" . var_export($this->dir . '/mail.log', true) . ", 'shop@x.example'); Mailer::ensureQueueHandler();");
        Mailer::queue(self::message('Queued'));
        Assert::same(200, $this->ask('overview')['http'], 'somebody looks at Studio');
        Assert::same([], $this->ask('mail')['messages'], 'not sent yet');
        $said = $this->lyn('queue:work --queue=mail --once');
        Assert::same(['Queued'], array_column($this->ask('mail')['messages'], 'subject'), $said);
    }

    /** A page's mail is kept where Studio is (the dev server), not in an app that has none. */
    private function mailFromAPage(): void
    {
        file_put_contents($this->dir . '/ui/pages/Send.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Pages;\nuse Lyn\\Mail\\Mailer;\nuse Lyn\\Mail\\Message;\nfunction Send(): mixed\n{\n    Mailer::send(Message::make()->to('ann@x.example')->subject('From a page')->text('Hi'));\n    return <p>Sent</p>;\n}\n");
        $this->boot('Mailer::useLog(' . var_export($this->dir . '/mail.log', true) . ", 'shop@x.example');");
        $this->ask('mail'); // somebody looks at it
        foreach (['' => [], '->studio()' => ['From a page']] as $studio => $kept) {
            $script = $this->file('front.php', '<?php require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; Lyn\Autoloader::register();
                $_SERVER = ["REQUEST_METHOD" => "GET", "REQUEST_URI" => "/send", "HTTP_HOST" => "localhost", "REMOTE_ADDR" => "127.0.0.1"] + $_SERVER;
                Lyn\Http\App::fromConfig(' . var_export($this->dir . '/lyn.json', true) . "){$studio}->run();");
            Assert::contains('Sent', (string) shell_exec(Assert::phpCommand() . ' ' . escapeshellarg($script) . ' 2>&1'), "app{$studio}");
            Assert::same($kept, array_column($this->ask('mail')['messages'], 'subject'), "app{$studio}");
        }
        Assert::same(2, substr_count((string) file_get_contents($this->dir . '/mail.log'), 'SUBJECT='), 'both were sent');
    }

    private function whatIsKeptOfAMail(): void
    {
        $this->keeping();
        Mailer::configure(new ArrayTransport());
        $long = str_repeat('é', 1200);
        $message = self::message($long)->text(str_repeat('x', 262_143) . '😀 the end')->html(str_repeat('h', 300 * 1024));
        for ($i = 0; $i < 120; $i++) {
            $message->bcc("b{$i}@x.example", $i === 0 ? $long : null);
            $message->header("X-H{$i}", $i === 0 ? $long : 'v');
            $message->attachData('x', "f{$i}.txt");
        }
        Mailer::send($message);
        $list = $this->ask('mail')['messages'];
        $mail = $this->ask('mail/message', null, ['id' => $list[0]['id']]);
        $short = str_repeat('é', 1000) . '…';
        Assert::same([true, $short, 121], [$mail['cut'], $mail['subject'], $mail['recipients']]);
        Assert::same(str_repeat('x', 262_143) . '…', $mail['text'], 'cut before a character that doesn\'t fit whole');
        Assert::same(str_repeat('h', 262_144) . '…', $mail['html']);
        Assert::same([100, 100, 100], [count($mail['bcc']), count($mail['headers']), count($mail['attachments'])]);
        $header = array_column($mail['headers'], 'value', 'name')['X-H0'];
        Assert::same([1001, '…'], [mb_strlen($header), mb_substr($header, -1)], 'as it was written into the mail: ' . substr($header, 0, 40));
        Assert::same(1001, mb_strlen($mail['bcc'][0]));
        // Exactly the limit is whole
        Mailer::send(self::message(str_repeat('é', 1000))->text(str_repeat('x', 262_144)));
        $mail = $this->ask('mail/message', null, ['id' => $this->ask('mail')['messages'][0]['id']]);
        Assert::same([false, 262_144, 1000], [$mail['cut'], strlen($mail['text']), mb_strlen($mail['subject'])]);
        // Bytes that aren't UTF-8 don't make the answer empty
        Mailer::send(self::message()->text("caf\xe9 \0")->html("<p>\xff</p>"));
        $mail = $this->ask('mail/message', null, ['id' => $this->ask('mail')['messages'][0]['id']]);
        Assert::same(["caf� \0", '<p>�</p>'], [$mail['text'], $mail['html']]);
        // Every byte becomes three: cut again, and said so
        Mailer::send(self::message(str_repeat("\xff", 5000))->text(str_repeat("\xff", 262_144)));
        $mail = $this->ask('mail/message', null, ['id' => $this->ask('mail')['messages'][0]['id']]);
        Assert::same([true, 262_143 + 3, str_repeat('�', 1000) . '…'], [$mail['cut'], strlen($mail['text']), $mail['subject']]);
        // The files, for nobody else on this computer
        $studio = $this->dir . '/.lyn-cache/studio';
        foreach (['', '/mail'] as $folder) {
            Os::assertMode(0700, $studio . $folder);
        }
        foreach ([...glob($studio . '/mail/*') ?: [], $studio . '/on.json'] as $file) {
            Os::assertMode(0600, $file);
        }
    }

    /**
     * A mail that fits into memory once and not three times goes out, and the process lives on: were it ended here, after
     * the mail was sent, its queue job would send it again.
     */
    private function mailsOfManyMegabytes(): void
    {
        $this->keeping();
        file_put_contents($this->dir . '/big.php', '<?php require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; Lyn\\Autoloader::register(); require ' . var_export(__FILE__, true) . ';
            use Lyn\\Mail\\{ArrayTransport, Mailer, Message};
            Lyn\\Dev\\ActivityStore::keepIn(' . var_export($this->dir . '/.lyn-cache', true) . ');
            Mailer::configure(new Lyn\\Tests\\Fixtures\\PigeonTransport());
            foreach (["text", "html"] as $body) {
                Mailer::send(Message::make()->from("a@x.example")->to("b@x.example")->subject($body)->$body(str_repeat("\\xff", 12_000_000)));
            }
            try {
                Mailer::configure(new Lyn\\Tests\\Fixtures\\PigeonTransport(str_repeat("\\xff", 12_000_000)));
                Mailer::send(Message::make()->from("a@x.example")->to("b@x.example")->subject("fails")->text("x"));
            } catch (RuntimeException) {
                echo "done";
            }');
        $out = (string) shell_exec(escapeshellarg(Assert::php()) . ' -d memory_limit=48M ' . escapeshellarg($this->dir . '/big.php') . ' 2>&1');
        Assert::same('done', $out);
        $list = $this->ask('mail')['messages'];
        Assert::same(['fails', 'html', 'text'], array_column($list, 'subject'));
        Assert::same(1001, mb_strlen($list[0]['error']));
        $mail = $this->ask('mail/message', null, ['id' => $list[1]['id']]);
        Assert::same([true, null, 262_146], [$mail['cut'], $mail['text'], strlen($mail['html'])]);
    }

    private function limitsOfTheList(): void
    {
        $this->keeping();
        Mailer::configure(new ArrayTransport());
        for ($i = 1; $i <= 60; $i++) {
            Mailer::send(self::message("Mail {$i}"));
        }
        $list = $this->ask('mail')['messages'];
        Assert::same([50, 'Mail 60', 'Mail 11'], [count($list), $list[0]['subject'], $list[49]['subject']]);
        Assert::same(50, count(glob($this->dir . '/.lyn-cache/studio/mail/*') ?: []), 'the others are gone from the disk too');
        // 8 MiB in all: the oldest go
        for ($i = 1; $i <= 20; $i++) {
            Mailer::send(self::message("Big {$i}")->text(str_repeat('t', 262_144))->html(str_repeat('h', 262_144)));
        }
        $list = $this->ask('mail')['messages'];
        Assert::same([15, 'Big 20', 'Big 6'], [count($list), $list[0]['subject'], $list[14]['subject']]);
        // Older than a day
        $files = glob($this->dir . '/.lyn-cache/studio/mail/*') ?: [];
        $old = sprintf('%016d', (int) ((microtime(true) - 86_500) * 1e6)) . substr(basename($files[0]), 16);
        rename($files[0], dirname($files[0]) . '/' . $old);
        Assert::same(14, count($this->ask('mail')['messages']));
        Assert::true(!is_file(dirname($files[0]) . '/' . $old));
    }

    private function mailIdsAreNoPaths(): void
    {
        $store = $this->keeping();
        Mailer::configure(new ArrayTransport());
        Mailer::send(self::message());
        $id = $this->ask('mail')['messages'][0]['id'];
        file_put_contents($this->dir . '/.lyn-cache/studio/other.json', file_get_contents(glob($this->dir . '/.lyn-cache/studio/mail/*')[0] ?? ''));
        $this->file('.env', 'APP_SECRET=x');
        foreach (['../other', '../../../.env', '../../.env', '/etc/passwd', "{$id}.json", "{$id}\0", "./{$id}", strtoupper($id) === $id ? 'x' : strtoupper($id), " {$id}", '*', '0', '</script>', "\xff"] as $other) {
            $answer = $this->ask('mail/message', null, ['id' => $other]);
            Assert::same([404, 'This mail is no longer kept'], array_values($answer), json_encode($other, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        Assert::same(200, $this->ask('mail/message', null, ['id' => $id])['http']);
        // Files that aren't mails of this version, or not whole
        $dir = $this->dir . '/.lyn-cache/studio/mail/';
        $good = json_decode((string) file_get_contents($dir . $id . '.json'), true);
        $now = sprintf('%016d', (int) (microtime(true) * 1e6));
        foreach (['', 'x', '[]', '5', '{"sentAt":1}', json_encode(['to' => 'x'] + $good), json_encode(['html' => []] + $good), json_encode(array_diff_key($good, ['cut' => 1]))] as $i => $contents) {
            file_put_contents("{$dir}{$now}-0000000{$i}.json", $contents);
        }
        Assert::same([$id], array_keys($store->mails()), 'they are passed over');
        Assert::same(200, $this->ask('mail')['http']);
    }

    private function inProduction(): void
    {
        $this->keeping();
        Mailer::configure(new ArrayTransport());
        Mailer::send(self::message('Before'));
        putenv('APP_ENV=production');
        $_ENV['APP_ENV'] = 'production';
        Mailer::send(self::message('Real'));
        foreach (['mail' => null, 'mail/message' => null, 'mail/clear' => []] as $action => $body) {
            Assert::same([404, 'Unknown studio endpoint'], array_values($this->ask($action, $body)), "{$action} is no action there");
        }
        Assert::same(array_values(array_diff(PortInfo::STUDIO_FEATURES, ['activity.mail'])), $this->ask('overview')['features'], 'and no section');
        Assert::same(200, $this->ask('live')['http']);
        // Its scheduler keeps nothing for Studio either
        Schedule::call(static fn (): int => 1, 'x');
        Schedule::runNow(Schedule::all()[0]);
        Assert::same(null, $this->ask('schedules')['tasks'][0]['lastRun']);
        putenv('APP_ENV=local');
        $_ENV['APP_ENV'] = 'local';
        Assert::same(['Before'], array_column($this->ask('mail')['messages'], 'subject'));
    }

    /** No read makes a table, changes the journal's mode or writes a row. */
    private function readsChangeNothing(): void
    {
        Db::connect('sqlite:' . $this->dir . '/other.sqlite', name: 'reports');
        Db::statement('CREATE TABLE things (id INTEGER PRIMARY KEY)', [], 'reports');
        Live::channel('orders', static fn (): bool => true);
        $state = static fn (): array => array_map(static fn (string $c): array => [
            Db::select('SELECT type, name, sql FROM sqlite_master ORDER BY name', [], $c), Db::select('PRAGMA journal_mode', [], $c), Db::select('PRAGMA user_version', [], $c), Db::select('PRAGMA data_version', [], $c),
        ], ['default', 'reports']);
        $before = $state();
        $hashes = array_map(sha1_file(...), [$this->dir . '/app.sqlite', $this->dir . '/other.sqlite']);
        foreach (['live', 'schedules', 'mail', 'db/connections', 'overview', 'queue', 'impersonation', 'diagnostics'] as $action) {
            Assert::same(200, $this->ask($action)['http'], $action);
        }
        foreach (['', 'reports'] as $connection) {
            foreach (['db/tables' => [], 'migrations' => [], 'db/rows' => ['table' => 'things']] as $action => $query) {
                $this->ask($action, null, $query + ['connection' => $connection]);
            }
            Assert::same(200, $this->ask('db/query', ['sql' => 'SELECT 1', 'connection' => $connection])['http']);
        }
        Assert::same($before, $state());
        Assert::same($hashes, array_map(sha1_file(...), [$this->dir . '/app.sqlite', $this->dir . '/other.sqlite']), 'not a byte of the files');
    }

    /** The code that the pages and the guides tell people to write. */
    private function samples(): void
    {
        $text = PortInfo::studioText();
        $code = static fn (string $key): string => html_entity_decode(preg_match('#<code>(.*?)</code>#s', $text[$key], $m) === 1 ? $m[1] : '', ENT_QUOTES | ENT_HTML5) . ';';
        $this->boot("function cleanUp(): void { file_put_contents(" . var_export($this->dir . '/cleaned', true) . ", 'x'); }\n" . $code('liveEmpty') . $code('schedulesEmpty'));
        Assert::same([true, false], [Live::canSubscribe('orders', ['id' => 1]), Live::canSubscribe('orders', null)]);
        Assert::same(['clean-up', '0 3 * * *'], [Schedule::all()[0]->name, Schedule::all()[0]->expression]);
        Assert::same(['ran', 'x'], [$this->ask('schedules/run', ['id' => '0:clean-up'])['status'], $this->noted('cleaned')]);
        $this->boot($code('liveEventsEmpty') . '$message = Message::make()->from("s@x.example")->to("a@x.example")->subject("Sample")->text("Hi"); Mailer::configure(new Lyn\Mail\ArrayTransport()); Lyn\Dev\ActivityStore::keepIn(' . var_export($this->project->cacheDir(), true) . ');' . $code('mailEmpty'));
        Assert::same(['orders', '{"id":1}'], [($event = $this->ask('live')['events'][0])['channel'], $event['payload']]);
        Assert::same(['Sample'], array_column($this->ask('mail')['messages'], 'subject'));
        $commandLine = (string) file_get_contents(dirname(__DIR__) . '/src/Cli/Application.php');
        preg_match_all('#<code>lyn ([\w:]+)</code>#', implode($text), $commands);
        Assert::true(count($commands[1]) >= 3);
        foreach (array_unique($commands[1]) as $command) {
            Assert::contains("'{$command}' => ", $commandLine, "lyn {$command} is a command");
        }
        // docs/live.md: a transport of the app's own that can list its events
        preg_match('/```php\n(use Lyn\\\\Live\\\\Listing;.*?)```/s', (string) file_get_contents(dirname(__DIR__) . '/docs/live.md'), $m);
        $methods = 'public function publish(string $channel, string $event, mixed $payload = null, ?int $now = null): int { return 1; }
            public function latestCursor(): int { return 0; } public function since(array $channels, int $afterId = 0, int $limit = 50): array { return ["cursor" => 0, "events" => []]; }
            public function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array { return null; } public function prune(int $olderThanSeconds = 3600, ?int $now = null): int { return 0; }';
        $sample = preg_replace('#^\s*// \.\.\. and the methods of TransportInterface.*$#m', $methods, $m[1] ?? '', -1, $count);
        Assert::same(1, $count);
        require $this->file('app/transport.php', "<?php\nnamespace {$this->ns};\n" . $sample);
        $class = $this->ns . '\\MyTransport';
        Live::useTransport(new $class());
        $live = $this->ask('live');
        Assert::same(['MyTransport', null, 'orders', 7, '{"id":1}'], [$live['transport'], $live['error'], $live['channels'][0]['name'], $live['events'][0]['id'], $live['events'][0]['payload']]);
        // One that promises to, and then can't
        Live::useTransport(new Fixtures\BrokenListing());
        $live = $this->ask('live');
        Assert::same([200, null, 'the list at redis://••••••••@cache.internal is away'], [$live['http'], $live['events'], $live['error']]);
    }

    /** `lyn serve` with everything: what is kept survives a restart, and a long task doesn't hold the port. */
    private function aRealServer(): void
    {
        $this->boot("
            Mailer::useLog(" . var_export($this->dir . '/mail.log', true) . ", 'shop@x.example');
            Schedule::call(function () use (\$note, \$waits) { while (\$waits()) { usleep(5000); } \$note('long'); }, 'long');
            Live::channel('orders', fn () => true);
        ");
        file_put_contents($this->dir . '/ui/pages/Send.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Pages;\nuse Lyn\\Mail\\Mailer;\nuse Lyn\\Mail\\Message;\nfunction Send(): mixed\n{\n    Mailer::send(Message::make()->to('ann@x.example')->subject('From a page')->text('Hi'));\n    return <p>Sent</p>;\n}\n");
        $port = HmrBinary::freePort();
        $serve = function () use ($port) {
            // (without the lyn-hmr binary: php -S itself, which answers one request at a time)
            $server = proc_open([Assert::php(), dirname(__DIR__) . '/bin/lyn', 'serve', $this->dir . '/lyn.json', "--port={$port}"], [1 => ['file', $this->dir . '/serve.log', 'a'], 2 => ['file', $this->dir . '/serve.log', 'a']],
                $pipes, null, ['LYN_HMR_BIN' => '/nowhere'] + array_diff_key(getenv(), ['PHP_CLI_SERVER_WORKERS' => 1]));
            try {
                self::until(static fn (): bool => ($up = @fsockopen('127.0.0.1', $port)) !== false && fclose($up), 'lyn serve starts', 30);
            } catch (Throwable $e) {
                Os::stop($server);
                throw new RuntimeException($e->getMessage() . ': ' . file_get_contents($this->dir . '/serve.log'));
            }
            return $server;
        };
        $ask = static function (string $path, ?array $body = null) use ($port): array {
            $answer = file_get_contents("http://127.0.0.1:{$port}{$path}", false, stream_context_create(['http' => [
                'method' => $body === null ? 'GET' : 'POST', 'header' => "X-Lyn-Studio: 1\r\nContent-Type: application/json", 'content' => $body === null ? '' : json_encode((object) $body), 'ignore_errors' => true, 'timeout' => 20,
            ]]));
            return (array) (json_decode((string) $answer, true) ?? ['text' => $answer]);
        };
        $server = $serve();
        try {
            $sent = (string) ($ask('/send')['text'] ?? '');
            Assert::contains('Sent', $sent, 'lyn serve answers' . (str_contains($sent, 'Sent') ? '' : ' (' . json_encode(proc_get_status($server)) . ', asked again: '
                . json_encode($ask('/send')) . ', it said: ' . file_get_contents($this->dir . '/serve.log') . ')'));
            $messages = $ask('/_lyn/studio/api/mail')['messages'];
            Assert::same([['From a page', 'log', 'logged']], array_map(static fn (array $m): array => [$m['subject'], $m['transport'], $m['status']], $messages), (string) file_get_contents($this->dir . '/serve.log'));
            $start = microtime(true);
            Assert::same('running', $ask('/_lyn/studio/api/schedules/run', ['id' => '0:long'])['status'] ?? null);
            $took = microtime(true) - $start;
            Assert::true($took > 2.5 && $took < 8, "php -S answers nobody else meanwhile, so it isn't kept waiting for long: {$took} s");
            // The dev server is restarted while the task runs: its port is free, and nothing is lost
            Os::stop($server);
            if (Os::WINDOWS) {
                touch($this->dir . '/go'); // (php hands its open port on to the task there, and nothing can keep it from that)
                self::until(fn (): bool => $this->noted('long') !== '', 'the task goes on without the server');
            }
            self::until(static fn (): bool => ($up = @fsockopen('127.0.0.1', $port)) === false || !fclose($up), 'the port is free: the task doesn\'t hold it');
            $server = $serve();
            if (!Os::WINDOWS) {
                Assert::same(true, $ask('/_lyn/studio/api/schedules')['tasks'][0]['running'], 'the task goes on');
                touch($this->dir . '/go');
            }
            self::until(static fn (): bool => ($ask('/_lyn/studio/api/schedules')['tasks'][0]['running'] ?? null) === false, 'and ends');
            Assert::same('ran', $ask('/_lyn/studio/api/schedules')['tasks'][0]['lastRun']['status']);
            Assert::same($messages, $ask('/_lyn/studio/api/mail')['messages'], 'the mails are still there');
            Assert::same(true, $ask('/_lyn/studio/api/live/send', ['channel' => 'orders', 'payload' => '{"id": 1}'])['registered'] ?? null);
            Assert::same('{"id":1}', $ask('/_lyn/studio/api/live')['events'][0]['payload'] ?? null);
        } finally {
            touch($this->dir . '/go');
            Os::stop($server);
        }
    }
}

namespace Lyn\Tests\Fixtures;

use Lyn\Mail\Message;

/** An app's own transport: its class name is what Studio shows. */
final class PigeonTransport implements \Lyn\Mail\TransportInterface
{
    public function __construct(private readonly ?string $fails = null)
    {
    }

    public function send(Message $message): string
    {
        return $this->fails === null ? 'pigeon-1' : throw new \RuntimeException($this->fails);
    }
}

/** A transport that says it can list its events. */
final class BrokenListing implements \Lyn\Live\TransportInterface, \Lyn\Live\Listing
{
    public function recent(int $limit): array
    {
        throw new \RuntimeException('the list at redis://app:S3cr/et@1@cache.internal is away');
    }

    public function publish(string $channel, string $event, mixed $payload = null, ?int $now = null): int
    {
        return 1;
    }

    public function latestCursor(): int
    {
        return 0;
    }

    public function since(array $channels, int $afterId = 0, int $limit = 50): array
    {
        return ['cursor' => 0, 'events' => []];
    }

    public function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array
    {
        return null;
    }

    public function prune(int $olderThanSeconds = 3600, ?int $now = null): int
    {
        return 0;
    }
}

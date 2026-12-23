<?php

declare(strict_types=1);

namespace Lyn\Tests;

use DateTimeImmutable;
use Lyn\Db\Db;
use Lyn\Dev\HmrBinary;
use Lyn\Live\Live;
use Lyn\Live\MercureTransport;
use Lyn\Live\RedisTransport;
use Lyn\Queue\Queue;
use Lyn\Schedule\CronExpression;
use Lyn\Schedule\Schedule;

/**
 * Comprehensive coverage for src/Live/* (Live, MercureTransport, RedisTransport),
 * src/Queue/Queue.php, and src/Schedule/* (Task, CronExpression, Schedule).
 */
final class LiveQueueScheduleCoverageTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $this->testLiveCoreHubAndErrors();
            $this->testMercureTransportAndLoopbackHttp();
            $this->testRedisTransportAndLoopbackRespServer();
            $this->testQueueEdgeCases();
            $this->testScheduleTaskAndCronExpressions();
        } finally {
            Live::reset();
            Queue::reset();
            Schedule::reset();
            Db::reset();
            foreach ($this->dirs as $d) {
                self::rmdir($d);
            }
        }
    }

    private function testLiveCoreHubAndErrors(): void
    {
        Live::reset();
        Db::reset();

        // useRedis & useMercure factories
        $rt = Live::useRedis('redis://127.0.0.1:6379/0');
        Assert::true($rt instanceof RedisTransport);
        $mt = Live::useMercure('http://127.0.0.1:3000/.well-known/mercure', 'pub-secret');
        Assert::true($mt instanceof MercureTransport);
        Live::reset();

        // signToken without secret throws; verifyToken malformed/invalid-json/expired returns null
        Assert::throws(static fn () => Live::signToken(['orders']), 'must be configured with a non-empty secret');
        Live::useHub('http://127.0.0.1:1', 'hub-secret-32-chars-minimum-000000');
        Assert::same(null, Live::verifyToken('nodot'));
        $badJson = rtrim(strtr(base64_encode('not-json'), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $badJson, 'hub-secret-32-chars-minimum-000000', true)), '+/', '-_'), '=');
        Assert::same(null, Live::verifyToken("{$badJson}.{$sig}"));
        $expTok = Live::signToken(['orders'], 10, now: time() - 100);
        Assert::same(null, Live::verifyToken($expTok));

        // watch('') throws; recordRead outside tracking is no-op; since/prune without DB
        Assert::throws(static fn () => Live::watch(''), 'Watched table name cannot be empty');
        Live::recordRead('orders');
        Assert::same(['cursor' => 0, 'events' => []], Live::since([]));
        Assert::same(['cursor' => 0, 'events' => []], Live::since(['orders']));
        Assert::same(0, Live::prune());

        // Start a local loopback HTTP server to receive Live::notifyHub POSTs
        $srvDir = $this->tempDir();
        $logFile = "{$srvDir}/hub.log";
        file_put_contents($logFile, '');
        $router = "{$srvDir}/hub.php";
        file_put_contents($router, "<?php file_put_contents(" . var_export($logFile, true) . ", file_get_contents('php://input') . \"\\n\", FILE_APPEND); echo 'ok'; return true;\n");
        $port = HmrBinary::freePort();
        $proc = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        try {
            Assert::true(self::waitForPort($port), 'live hub server started');
            Live::reset();
            Db::connect('sqlite::memory:');

            // ensureTable inside MySQL transaction: missing table -> throws; existing table -> succeeds
            require_once __DIR__ . '/DbAndOrmCoverageTest.php';
            $myLive = new FakeDriverPdo('mysql');
            $myLive->nextRows = [];
            Db::connect($myLive, name: 'my_live');
            Assert::throws(static function (): void {
                Db::transaction(static function (): void {
                    Live::ensureTable('my_live');
                }, 'my_live');
            }, 'table does not exist yet');

            $myLive->nextRows = [['Tables_in_app' => Live::EVENTS_TABLE]];
            Db::transaction(static function (): void {
                Live::ensureTable('my_live');
            }, 'my_live');

            Live::ensureTable();

            // Hub publish outside tx + inside tx (deferred flush) + watched mapper returning empty & throwing
            Live::useHub("http://127.0.0.1:{$port}", 'hub-sec');
            Live::publish('orders', ['id' => 1], 'created');
            Live::publish('orders', ['id' => 2], 'updated');

            Live::watch('broken_tbl', static function (): array {
                throw new \RuntimeException('mapper boom');
            });
            $failedEvents = [];
            Live::onPublishFailure(static function (string $ch, \Throwable $e) use (&$failedEvents): void {
                $failedEvents[] = $ch;
                throw new \RuntimeException('handler itself throws -> falls back to error_log');
            });
            Live::notifyTable('broken_tbl', 'insert', []);
            Assert::same(['broken_tbl'], $failedEvents);
            Live::onPublishFailure(null);

            Live::watch('items', static fn (): array => ['', 'items:1']);
            Db::transaction(static function (): void {
                Live::notifyTable('items', 'update', ['id' => 1]);
                Live::publish('items:2', ['n' => 2], 'changed');
            });
            // Also call flushDeferred while inside a nested transaction (defers again -> lines 457-458)
            Db::transaction(static function (): void {
                Live::publish('items:3', ['n' => 3], 'changed');
                Live::flushDeferred();
            });

            $logged = (string) file_get_contents($logFile);
            Assert::contains('orders', $logged);
            Assert::contains('items:1', $logged);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    private function testMercureTransportAndLoopbackHttp(): void
    {
        // Validation errors
        Assert::throws(static fn () => new MercureTransport('ftp://bad', 'secret'), 'http:// or https://');
        Assert::throws(static fn () => new MercureTransport('http://127.0.0.1:3000', ''), 'publisherJwtKey cannot be empty');

        // Ring buffer cap (> 200 recent events hits array_shift) + HTTP 500 publish error + since() limit break
        $t = new MercureTransport(
            'http://127.0.0.1:3000/.well-known/mercure',
            'pub-key',
            'sub-key',
            httpSender: static fn (): array => ['status' => 200, 'body' => 'urn:uuid:1'],
        );
        for ($i = 0; $i < 205; $i++) {
            $t->publish('ch', 'ev', ['i' => $i]);
        }
        $got = $t->since(['ch'], 0, 5);
        Assert::same(5, count($got['events']));

        $tErr = new MercureTransport(
            'http://127.0.0.1:3000/.well-known/mercure',
            'pub-key',
            'sub-key',
            httpSender: static fn (): array => ['status' => 500, 'body' => 'hub down'],
        );
        Assert::throws(static fn () => $tErr->publish('ch', 'ev', []), 'Mercure publish failed (HTTP 500)');

        // verifyJwt invalid formats -> null
        Assert::same(null, MercureTransport::verifyJwt('bad.tok', 'sub-key'));
        $hdr = rtrim(strtr(base64_encode('{"alg":"HS256"}'), '+/', '-_'), '=');
        $badPay = rtrim(strtr(base64_encode('not-json'), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', "{$hdr}.{$badPay}", 'sub-key', true)), '+/', '-_'), '=');
        Assert::same(null, MercureTransport::verifyJwt("{$hdr}.{$badPay}.{$sig}", 'sub-key'));
        $expPay = rtrim(strtr(base64_encode(json_encode(['exp' => time() - 10]) ?: ''), '+/', '-_'), '=');
        $expSig = rtrim(strtr(base64_encode(hash_hmac('sha256', "{$hdr}.{$expPay}", 'sub-key', true)), '+/', '-_'), '=');
        Assert::same(null, MercureTransport::verifyJwt("{$hdr}.{$expPay}.{$expSig}", 'sub-key'));

        // Real loopback HTTP POST through MercureTransport::post()
        $srvDir = $this->tempDir();
        file_put_contents("{$srvDir}/mercure.php", "<?php http_response_code(200); echo 'urn:uuid:ok'; return true;\n");
        $port = HmrBinary::freePort();
        $proc = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", "{$srvDir}/mercure.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            Assert::true(self::waitForPort($port), 'mercure test server started');
            $realT = new MercureTransport("http://127.0.0.1:{$port}/.well-known/mercure", 'pub-key');
            $id = $realT->publish('orders', 'ping', ['ok' => true]);
            Assert::true($id > 0);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    private function testRedisTransportAndLoopbackRespServer(): void
    {
        // Invalid DSN, invalid maxEventsPerChannel, invalid hub URL & connection refused
        Assert::throws(static fn () => (new RedisTransport('redis://:invalid:port:dsn'))->latestCursor(), 'Invalid Redis DSN');
        Assert::throws(static fn () => new RedisTransport('redis://127.0.0.1:6379/0', maxEventsPerChannel: 0), 'maxEventsPerChannel must be >= 1');
        $rtHub = new RedisTransport('redis://127.0.0.1:6379/0');
        Assert::throws(static fn () => $rtHub->withHub('ftp://bad', 'sec'), 'http:// or https://');
        $deadPort = HmrBinary::freePort();
        $dead = new RedisTransport("redis://127.0.0.1:{$deadPort}/0");
        Assert::throws(static fn () => $dead->latestCursor(), 'Redis connection failed');

        // Start a tiny PHP loopback RESP server supporting AUTH (1 & 2 arg), SELECT, the script that publishes, ZRANGEBYSCORE, GET
        $srvDir = $this->tempDir();
        $srvScript = "{$srvDir}/redis_mock.php";
        $port = HmrBinary::freePort();
        file_put_contents($srvScript, <<<PHP
            <?php
            \$srv = stream_socket_server('tcp://127.0.0.1:{$port}', \$en, \$es);
            if (!\$srv) exit(1);
            \$seq = 0;
            \$zsets = [];
            while ((\$conn = @stream_socket_accept(\$srv, 5)) !== false) {
                stream_set_timeout(\$conn, 2);
                while (!feof(\$conn)) {
                    \$line = fgets(\$conn);
                    if (\$line === false) break;
                    \$line = rtrim(\$line, "\\r\\n");
                    if (!str_starts_with(\$line, '*')) continue;
                    \$n = (int) substr(\$line, 1);
                    \$args = [];
                    for (\$i = 0; \$i < \$n; \$i++) {
                        \$lenLine = fgets(\$conn);
                        \$len = (int) substr(rtrim((string) \$lenLine, "\\r\\n"), 1);
                        \$val = \$len > 0 ? (string) fread(\$conn, \$len) : '';
                        fread(\$conn, 2);
                        \$args[] = \$val;
                    }
                    \$cmd = strtoupper(\$args[0] ?? '');
                    if (\$cmd === 'AUTH' || \$cmd === 'SELECT') {
                        fwrite(\$conn, "+OK\\r\\n");
                    } elseif (\$cmd === 'EVAL') {
                        \$seq = max(\$seq + 1, (int) \$args[9]);
                        \$zsets[\$args[4]][] = '{"id":' . \$seq . ',' . substr(\$args[6], 1);
                        fwrite(\$conn, ":\$seq\\r\\n");
                    } elseif (\$cmd === 'GET') {
                        if (str_contains((string) (\$args[1] ?? ''), 'eof_bulk')) {
                            fwrite(\$conn, "\$50\\r\\nshort");
                            break;
                        }
                        if (str_contains((string) (\$args[1] ?? ''), 'nil_key')) {
                            fwrite(\$conn, "\$-1\\r\\n");
                        } else {
                            \$v = (string) \$seq;
                            fwrite(\$conn, "\$" . strlen(\$v) . "\\r\\n\$v\\r\\n");
                        }
                    } elseif (\$cmd === 'ZRANGEBYSCORE') {
                        \$items = \$zsets[\$args[1]] ?? [];
                        \$out = '*' . count(\$items) . "\\r\\n";
                        foreach (\$items as \$it) {
                            \$out .= '\$' . strlen(\$it) . "\\r\\n{\$it}\\r\\n";
                        }
                        fwrite(\$conn, \$out);
                    } else {
                        fwrite(\$conn, "+OK\\r\\n");
                    }
                }
                fclose(\$conn);
            }
            PHP);

        $proc = proc_open([Assert::php(), $srvScript], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            Assert::true(self::waitForPort($port), 'mock redis server started');

            // With user + pass + db -> hits AUTH user pass, SELECT db, socket reuse, publish, since with limit slicing
            $r1 = new RedisTransport("redis://alice:secret@127.0.0.1:{$port}/2", prefix: 't1');
            $r1->publish('room', 'msg', ['n' => 1]);
            $r1->publish('room', 'msg', ['n' => 2]);
            $last = $r1->publish('room', 'msg', ['n' => 3]);
            $since = $r1->since(['room'], 0, 2);
            Assert::same(2, count($since['events']));
            Assert::same($last, $r1->latestCursor());
            $r1 = null;

            // With password-only AUTH (no username)
            $r2 = new RedisTransport("redis://:onlypass@127.0.0.1:{$port}/1", prefix: 't2');
            Assert::same($last, $r2->latestCursor());
            $r2 = null;

            // Nil bulk response (`$-1`) -> latestCursor returns 0 & bulk EOF error
            $rNil = new RedisTransport("redis://127.0.0.1:{$port}/0", prefix: 'nil_key');
            Assert::same(0, $rNil->latestCursor());
            $rNil = null;

            $rEof = new RedisTransport("redis://127.0.0.1:{$port}/0", prefix: 'eof_bulk');
            Assert::throws(static fn () => $rEof->latestCursor(), 'Unexpected EOF reading Redis bulk string');
            $rEof = null;
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    private function testQueueEdgeCases(): void
    {
        Db::reset();
        Queue::reset();
        Db::connect('sqlite::memory:');

        // ensureTables() inside MySQL transaction: missing tables -> throws; existing tables with owner -> succeeds
        require_once __DIR__ . '/DbAndOrmCoverageTest.php';
        $myQ = new FakeDriverPdo('mysql');
        $myQ->nextRows = [];
        Db::connect($myQ, name: 'my_q');
        Assert::throws(static function (): void {
            Db::transaction(static function (): void {
                Queue::ensureTables('my_q');
            }, 'my_q');
        }, 'must be created first');

        $myQ2 = new class('mysql') extends \PDO {
            private bool $tx = false;
            public function __construct(private string $drv) { parent::__construct('sqlite::memory:'); }
            public function getAttribute(int $attribute): mixed { return $attribute === \PDO::ATTR_DRIVER_NAME ? $this->drv : parent::getAttribute($attribute); }
            public function beginTransaction(): bool { $this->tx = true; return true; }
            public function commit(): bool { $this->tx = false; return true; }
            public function rollBack(): bool { $this->tx = false; return true; }
            public function inTransaction(): bool { return $this->tx; }
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_starts_with($query, 'SHOW TABLES')) {
                    return new FakeDriverStmt([
                        ['t' => Queue::JOBS_TABLE],
                        ['t' => Queue::UNIQUE_TABLE],
                        ['t' => Queue::FAILED_TABLE],
                        ['t' => Queue::PROGRESS_TABLE],
                    ]);
                }
                return new FakeDriverStmt([['Field' => 'owner', 'Type' => 'varchar', 'Null' => 'YES', 'Default' => null, 'Key' => '']]);
            }
        };
        Db::connect($myQ2, name: 'my_q_ok');
        Db::transaction(static function (): void {
            Queue::ensureTables('my_q_ok');
        }, 'my_q_ok');

        Queue::ensureTables();

        // Empty queue string falls back to ['default'], maxJobs=1 stops cleanly, and delayed job hits sleep branch
        $ran = [];
        Queue::register('q_cov_job', static function (array $p) use (&$ran): void {
            $ran[] = $p['v'] ?? 0;
        });
        Queue::dispatch('q_cov_job', ['v' => 1], queue: 'default', delaySeconds: 1);
        $count = Queue::work('   ', sleepMs: 25, maxJobs: 1, stopWhenEmpty: false);
        Assert::same(1, $count);
        Assert::same([1], $ran);

        // Job class with required constructor arg -> throws on execution
        Queue::dispatch(NeedsArgJob::class, [], queue: 'bad_ctor', maxAttempts: 1);
        Queue::work('bad_ctor', sleepMs: 10, maxJobs: 1, stopWhenEmpty: true);
        $failed = Queue::failed(10);
        Assert::contains('must have a public zero-required-argument constructor', (string) ($failed[0]['error_message'] ?? ''));
    }

    private function testScheduleTaskAndCronExpressions(): void
    {
        Schedule::reset();

        $t = Schedule::call(static fn () => null)->name('custom-name');
        Assert::same('custom-name', $t->name);
        Assert::same('*/5 * * * *', $t->everyFiveMinutes()->expression);
        Assert::same('*/10 * * * *', $t->everyTenMinutes()->expression);
        Assert::same('*/15 * * * *', $t->everyFifteenMinutes()->expression);
        Assert::same('*/30 * * * *', $t->everyThirtyMinutes()->expression);
        Assert::same('0 0 * * *', $t->daily()->expression);
        Assert::same('0 0 * * 0', $t->weekly()->expression);
        Assert::same('30 8 * * 1', $t->weeklyOn(1, '08:30')->expression);
        Assert::same('0 0 1 * *', $t->monthly()->expression);
        Assert::same('0 9 15 * *', $t->monthlyOn(15, '09:00')->expression);
        Assert::same('0 9 15 * 0,6', $t->weekends()->expression);

        // when(false) and skip(true) guards
        $tWhen = Schedule::call(static fn () => null, 'when-false')->everyMinute()->when(static fn (): bool => false);
        Assert::true(!$tWhen->isDue());
        $tSkip = Schedule::call(static fn () => null, 'skip-true')->everyMinute()->skip(static fn (): bool => true);
        Assert::true(!$tSkip->isDue());

        // Invalid HH:MM time strings: the app starts, the task says so when it is asked
        Assert::throws(static fn () => Schedule::call(static fn () => null)->dailyAt('bad')->isDue(), "'bad' isn't a time");
        Assert::throws(static fn () => Schedule::call(static fn () => null)->dailyAt('25:99')->isDue(), "'25:99' isn't a time");

        // CronExpression edge cases: impossible date (Feb 30), empty segment, reversed range, out-of-bounds range, invalid token
        $feb30 = new CronExpression('0 0 30 2 *');
        Assert::throws(static fn () => $feb30->nextRunDate(new DateTimeImmutable('2026-01-01 00:00:00')), 'no run date within 4 years');
        Assert::throws(static fn () => new CronExpression('1,,2 * * * *'), 'Empty');
        Assert::throws(static fn () => new CronExpression('1-a * * * *'), 'Invalid range');
        Assert::throws(static fn () => new CronExpression('0-99 * * * *'), 'Out-of-bounds range');
        Assert::throws(static fn () => new CronExpression('abc * * * *'), 'Invalid token');
    }

    private static function waitForPort(int $port): bool
    {
        for ($i = 0; $i < 60; $i++) {
            $s = @stream_socket_client("tcp://127.0.0.1:{$port}", $en, $es, 0.1);
            if ($s !== false) {
                fclose($s);
                return true;
            }
            usleep(50_000);
        }
        return false;
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_lqscov_' . bin2hex(random_bytes(5));
        mkdir($dir, 0775, true);
        $dir = (string) realpath($dir);
        $this->dirs[] = $dir;
        return $dir;
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

final class NeedsArgJob
{
    public function __construct(public string $required) {}
    public function handle(array $payload): void {}
}

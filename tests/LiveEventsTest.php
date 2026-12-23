<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Closure;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Http\App;
use Lyn\Live\Live;
use Lyn\Live\RedisTransport;
use Lyn\Project;
use Lyn\Queue\Job;
use Lyn\Queue\Queue;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/TestDb.php';

/**
 * No live event is lost, whatever the write that caused it: on another connection, at the end of a long transaction,
 * in one that Lyn didn't begin, in a new database, or while the page that will ask for it is being made.
 * On SQLite, or on the server that LYN_TEST_DB_DSN names (tests/TestDb.php).
 */
final class LiveEventsTest
{
    /** The DSN of the default connection, for a second one to the same database */
    private string $dsn = '';

    /** @var list<string> what onPublishFailure() was told */
    private array $failures = [];

    public function run(): void
    {
        foreach ([
            $this->testAnotherConnection(...),
            $this->testAnotherConnectionInItsTransaction(...),
            $this->testWhileTheEventsConnectionHasATransaction(...),
            $this->testTransactionBegunOnThePdo(...),
            $this->testBeginAsAStatement(...),
            $this->testStoredLastInTheTransaction(...),
            $this->testAnEventIsNotSkippedByALongTransaction(...),
            $this->testNumbersGoOnInANewDatabase(...),
            $this->testFirstEventInsideATransaction(...),
            $this->testTransactionUndoneAfterTheEventWasStored(...),
            $this->testBigImport(...),
            $this->testPushHubIsToldAfterTheCommit(...),
            $this->testOldEventsAreRemovedAfterwards(...),
            $this->testQueueWithItsOwnConnection(...),
            $this->testLimitedDatabaseUser(...),
            $this->testNobodyWaitsForTheTables(...),
            $this->testRedisReadsAllChannelsUpToOneNumber(...),
            $this->testPageHearsOfAChangeWhileItIsMade(...),
            $this->testBeforeCommit(...),
            $this->testOnceNamedCallbacks(...),
        ] as $test) {
            $this->fresh();
            try {
                $test();
            } finally {
                Live::reset();
                Queue::reset();
                TestDb::close();
                Db::reset();
            }
        }
    }

    private function fresh(): void
    {
        Db::reset();
        Live::reset();
        Queue::reset();
        $this->dsn = TestDb::open(sqliteFile: true);
        TestDb::open('erp', sqliteFile: true);
        foreach (['default', 'erp'] as $connection) {
            foreach (['orders', 'notes'] as $table) {
                Schema::create($table, static function (Table $t): void {
                    $t->id();
                    $t->string('title');
                }, connection: $connection);
            }
        }
        Live::watch('orders');
        $this->failures = [];
        Live::onPublishFailure(function (string $channel, Throwable $e): void {
            $this->failures[] = "{$channel}: {$e->getMessage()}";
        });
    }

    /** How many events a page that follows $channel gets */
    private static function heard(string $channel = 'orders', int $since = 0): int
    {
        return count(Live::since([$channel], $since, 200)['events']);
    }

    private static function order(string $title = 'x', string $connection = 'default'): void
    {
        Db::table('orders', $connection)->insert(['title' => $title]);
    }

    /** Runs $work in a transaction that is rolled back at the end. */
    private static function undone(Closure $work, string $connection = 'default'): void
    {
        Assert::throws(static fn () => Db::transaction(static function () use ($work): void {
            $work();
            throw new RuntimeException('undo');
        }, $connection), 'undo');
    }

    private function testAnotherConnection(): void
    {
        self::order('there', 'erp');
        Assert::same(1, self::heard(), 'a write to another database reaches the page');
        Assert::same(false, Schema::hasTable(Live::EVENTS_TABLE, 'erp'), 'and leaves no events table behind there');

        Live::reset();
        Live::watch('orders');
        Live::useConnection('erp');
        self::order('here');
        Assert::same(1, self::heard(), 'also when the other one keeps the events');
        self::order('there', 'erp');
        Assert::same(2, self::heard());
        Assert::same([], $this->failures);
    }

    private function testAnotherConnectionInItsTransaction(): void
    {
        Db::transaction(static function (): void {
            self::order('a', 'erp');
            Assert::same(0, self::heard(), 'nobody asks for a row that isn\'t there yet');
            self::undone(static fn () => self::order('undone', 'erp'), 'erp');
            Db::transaction(static fn () => self::order('b', 'erp'), 'erp');
        }, 'erp');
        Assert::same(2, self::heard(), 'one for each write that was kept');

        self::undone(static fn () => self::order('undone', 'erp'), 'erp');
        self::order('later', 'erp');
        Assert::same(3, self::heard(), 'a rollback drops its events');
        Assert::same([], $this->failures);
    }

    private function testWhileTheEventsConnectionHasATransaction(): void
    {
        // The write is done, whatever becomes of the transaction on the connection with the events
        self::undone(static function (): void {
            self::order('kept', 'erp');
            Assert::same(0, self::heard());
        });
        Live::flushDeferred();
        Assert::same(1, self::heard(), 'a rollback on the events\' connection doesn\'t take it away');

        Db::transaction(static fn () => self::order('kept', 'erp'));
        Assert::same(2, self::heard(), 'after a COMMIT it is there at once');
        Assert::same([], $this->failures);
    }

    private function testTransactionBegunOnThePdo(): void
    {
        Db::pdo()->beginTransaction();
        self::order();
        Assert::same(0, self::heard());
        Db::pdo()->commit();
        Live::flushDeferred();
        Assert::same(1, self::heard(), 'the event of a write in it isn\'t lost');

        // Published by hand, it belongs to the transaction
        Live::ensureTable();
        Db::pdo()->beginTransaction();
        Assert::true(Live::publish('news', ['n' => 1]) > 0);
        Db::pdo()->rollBack();
        Assert::same(0, self::heard('news'));
        Db::pdo()->beginTransaction();
        $id = Live::publish('news', ['n' => 2]);
        Db::pdo()->commit();
        Assert::same([$id], array_column(Live::since(['news'])['events'], 'id'));
        Assert::same([], $this->failures);

        // A lot of them: the first thousand, and then one for each channel
        Live::watch('notes');
        Db::pdo()->beginTransaction();
        foreach (range(1, 1010) as $i) {
            self::order("no. {$i}");
        }
        foreach (range(1, 5) as $i) {
            Db::table('notes')->insert(['title' => "note {$i}"]);
        }
        Db::pdo()->commit();
        Live::flushDeferred();
        Assert::same(1001 + 1, Db::table(Live::EVENTS_TABLE)->where('channel', 'orders')->count());
        Assert::same(1, self::heard('notes'));
    }

    /** `BEGIN` sent as a statement: before PHP 8.4, PDO doesn't notice it on SQLite */
    private function testBeginAsAStatement(): void
    {
        Assert::same(false, Db::inTransaction());
        Db::statement(TestDb::driver() === 'sqlite' ? 'BEGIN IMMEDIATE' : 'BEGIN');
        Assert::same(true, Db::inTransaction());
        Assert::same(true, Db::inTransaction(), 'asking changes nothing');
        self::order();
        Db::statement('COMMIT');
        Assert::same(false, Db::inTransaction());
        Assert::same(1, Db::table('orders')->count());
        Live::flushDeferred();
        Assert::same(1, self::heard());
        Assert::same([], $this->failures);
    }

    private function testStoredLastInTheTransaction(): void
    {
        Live::ensureTable();
        Db::enableQueryLog();
        Db::transaction(static function (): void {
            self::order();
            Assert::same(0, Live::publish('news', ['n' => 1]), 'no number yet');
            Db::table('notes')->insert(['title' => 'the app\'s last statement']);
        });
        $log = array_column(Db::queryLog(), 'sql');
        Db::enableQueryLog(false);
        $inserts = array_values(array_filter($log, static fn (string $sql): bool => str_starts_with($sql, 'INSERT')));
        Assert::same(4, count($inserts));
        Assert::contains('notes', $inserts[1]);
        Assert::contains(Live::EVENTS_TABLE, $inserts[2]);
        Assert::contains(Live::EVENTS_TABLE, $inserts[3]);
        $events = Live::since(['orders', 'news'])['events'];
        Assert::same(['orders', 'news'], array_column($events, 'channel'), 'in the order they came');
        Assert::same(['n' => 1], $events[1]['payload']);

        // One that can't be written down is refused where it is published, not at the COMMIT
        Db::transaction(static function (): void {
            Assert::throws(static fn () => Live::publish('news', NAN), '');
            Assert::throws(static fn () => Live::publish('', 1), 'non-empty');
        });
        Assert::same(1, self::heard('news'));
    }

    private function testAnEventIsNotSkippedByALongTransaction(): void
    {
        if (TestDb::driver() === 'sqlite') {
            return; // one writer at a time
        }
        TestDb::connectAlso($this->dsn, 'other');
        // (so that it fails, not hangs, when one waits for the other)
        Db::statement(TestDb::driver() === 'pgsql' ? "SET lock_timeout = '5s'" : 'SET innodb_lock_wait_timeout = 5', [], 'other');
        Live::ensureTable();
        $cursor = 0;
        Db::transaction(static function () use (&$cursor): void {
            self::order('a long transaction');
            Live::publish('orders', 'by hand');
            // Meanwhile somebody else publishes, and a page asks
            Live::publish('orders', 'quick', connection: 'other');
            $answer = Live::since(['orders'], 0, 50, 'other');
            Assert::same(['quick'], array_column($answer['events'], 'payload'));
            $cursor = $answer['cursor'];
        });
        Assert::same(2, self::heard('orders', $cursor), 'numbered at the end: the page still gets them');
    }

    private function testNumbersGoOnInANewDatabase(): void
    {
        foreach (range(1, 100) as $i) {
            Live::publish('orders', $i);
        }
        $all = Live::since(['orders'], 0, 200);
        $ids = array_column($all['events'], 'id');
        Assert::same(range(1, 100), array_column($all['events'], 'payload'));
        Assert::same($ids, array_values(array_unique($ids)));
        $open = $all['cursor']; // of a page that stays open

        Schema::dropIfExists(Live::EVENTS_TABLE); // a new database
        Live::reset();
        usleep(120_000); // (100 events may have come in fewer than 100 milliseconds)
        Live::publish('orders', 'after it');
        $answer = Live::since(['orders'], $open);
        Assert::same(['after it'], array_column($answer['events'], 'payload'), 'the page hears of it');
        Assert::true($answer['cursor'] > $open);

        // The clock was put back, and all events are removed: still higher
        if (TestDb::driver() === 'sqlite') {
            $ahead = $answer['cursor'] + 86_400_000;
            Db::statement('INSERT INTO ' . Live::EVENTS_TABLE . " (id, channel, created_at) VALUES ({$ahead}, 'orders', 0)");
            Db::table(Live::EVENTS_TABLE)->where('id', '>', 0)->delete();
            Assert::same($ahead + 1, Live::publish('orders'));
        }
    }

    private function testFirstEventInsideATransaction(): void
    {
        // Rolled back: no event, and no table that others believe is there
        self::undone(static function (): void {
            self::order();
            Live::publish('news');
        });
        Assert::same(0, Db::table('orders')->count(), 'nothing was committed on the way');
        Assert::same(false, Schema::hasTable(Live::EVENTS_TABLE));

        Db::transaction(static function (): void {
            self::order();
            Live::publish('news');
            Live::publish('news');
        });
        Assert::same([1, 2], [self::heard(), self::heard('news')], 'the very first events');
        self::order();
        Assert::same(2, self::heard());
        Assert::same([], $this->failures);

        // Made in a transaction that is undone after all: the next one makes it again
        Schema::dropIfExists(Live::EVENTS_TABLE);
        Live::reset();
        Live::watch('orders');
        if (TestDb::driver() === 'mysql') {
            Assert::throws(static fn () => Db::transaction(static fn () => Live::ensureTable()), 'would commit the transaction on MySQL');
        } else {
            self::undone(static function (): void {
                Live::ensureTable();
                Live::ensureTable();
                Assert::same(true, Schema::hasTable(Live::EVENTS_TABLE));
            });
        }
        Assert::same(false, Schema::hasTable(Live::EVENTS_TABLE));
        self::order();
        Assert::same(1, self::heard());
    }

    private function testTransactionUndoneAfterTheEventWasStored(): void
    {
        $last = Live::publish('orders');
        Assert::throws(static fn () => Db::transaction(static function (): void {
            self::order();
            Db::beforeCommit(static function (): void {
                Assert::same(2, self::heard(), 'it is stored by now');
                throw new RuntimeException('no COMMIT');
            });
        }), 'no COMMIT');
        Assert::same(1, self::heard());
        // (with APCu too, which would otherwise know the number of an event that nobody ever sees)
        Assert::same($last, Live::latestCursor());
    }

    private function testBigImport(): void
    {
        Live::watch('notes');
        $import = static function (string $connection): void {
            Db::transaction(static function () use ($connection): void {
                foreach (range(1, 1200) as $i) {
                    self::order("no. {$i}", $connection);
                }
                foreach (range(1, 5) as $i) {
                    Db::table('notes', $connection)->insert(['title' => "note {$i}"]);
                }
            }, $connection);
        };
        foreach (['default', 'erp'] as $connection) {
            $import($connection);
            $count = static fn (string $channel): int => Db::table(Live::EVENTS_TABLE)->where('channel', $channel)->count();
            Assert::same([1001, 1], [$count('orders'), $count('notes')], "on {$connection}");
            Assert::same(0, Db::waiting($connection));
            Db::table(Live::EVENTS_TABLE)->delete();
        }
        Assert::same([], $this->failures);
    }

    private function testPushHubIsToldAfterTheCommit(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'lyn_hub');
        $router = $log . '.php';
        file_put_contents($router, '<?php file_put_contents(' . var_export($log, true) . ', file_get_contents("php://input") . "\n", FILE_APPEND);');
        $port = self::freePort();
        $server = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", $router], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 100 && @stream_socket_client("tcp://127.0.0.1:{$port}", $_, $_, 0.2) === false; $i++) {
                usleep(50_000);
            }
            $told = static fn (): array => array_map(static fn (string $line): array => json_decode($line, true), file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
            Live::useHub("http://127.0.0.1:{$port}");
            Db::transaction(static function () use ($told): void {
                self::order();
                Live::publish('news', ['n' => 1]);
                self::undone(static fn () => self::order('undone'));
                Assert::same([], $told(), 'not before the COMMIT');
            });
            for ($i = 0; $i < 40 && count($told()) < 2; $i++) {
                usleep(50_000);
            }
            Assert::same(['orders', 'news'], array_column($told(), 'channel'));
            Assert::same(array_column(Live::since(['orders', 'news'])['events'], 'id'), array_column($told(), 'id'), 'with their numbers');
        } finally {
            proc_terminate($server);
            proc_close($server);
            array_map(unlink(...), [$log, $router]);
        }
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        return $port;
    }

    private function testOldEventsAreRemovedAfterwards(): void
    {
        Live::publish('orders', 'old', now: time() - 7200);
        Assert::same(1, self::heard());
        Live::setRetention(3600);
        Db::transaction(static function (): void {
            Live::publish('orders', 'new');
        });
        Assert::same(['new'], array_column(Live::since(['orders'])['events'], 'payload'));

        // What goes wrong with that is only logged: the event is stored
        if (TestDb::driver() !== 'sqlite') {
            return;
        }
        Live::reset();
        Db::statement('CREATE TRIGGER keep BEFORE DELETE ON ' . Live::EVENTS_TABLE . " BEGIN SELECT RAISE(ABORT, 'no deleting'); END");
        Live::publish('orders', 'old', now: time() - 7200);
        [$id, $log] = self::logged(static fn (): int => Live::publish('orders', 'stored'));
        Assert::true($id > 0);
        Assert::contains('Live: removing old events failed. PDOException', $log);
        Assert::same(3, self::heard());
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return array{0: T, 1: string} its result, and what went to the error log
     */
    private static function logged(Closure $work): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'lyn_log');
        $before = ini_set('error_log', $file);
        try {
            return [$work(), (string) file_get_contents($file)];
        } finally {
            ini_set('error_log', (string) $before);
            unlink($file);
        }
    }

    private function testQueueWithItsOwnConnection(): void
    {
        Queue::useConnection('erp');
        Live::channel('job:{id}', static fn (): bool => true);
        Queue::register('report', static function (array $payload, Job $job): void {
            Db::transaction(static function () use ($job): void {
                $job->progress(50, 'half');
                Assert::same(0, self::heard("job:{$job->id}"), 'the row that a page would read isn\'t there yet');
            }, 'erp');
            Assert::same(1, self::heard("job:{$job->id}"));
        });
        $id = Queue::dispatch('report');
        Assert::same('processed', Queue::workNext());
        Assert::same(['running', 'completed'], array_map(static fn (array $e): string => $e['payload']['status'], Live::since(["job:{$id}"])['events']));
        Assert::same(false, Schema::hasTable(Live::EVENTS_TABLE, 'erp'));
    }

    /** In production an app's database user often may not make tables: a deployment does that */
    private function testLimitedDatabaseUser(): void
    {
        if (TestDb::driver() !== 'pgsql') {
            return;
        }
        Live::ensureTable();
        Queue::ensureTables();
        $role = 'lyn_t_role_' . getmypid();
        $schema = (string) Db::selectOne('SELECT current_schema() AS name')['name'];
        Db::statement("CREATE ROLE {$role}");
        try {
            Db::statement("GRANT USAGE ON SCHEMA {$schema} TO {$role}");
            Db::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA {$schema} TO {$role}");
            Db::statement("GRANT USAGE ON ALL SEQUENCES IN SCHEMA {$schema} TO {$role}");
            Db::statement("SET ROLE {$role}");
            Assert::throws(static fn () => Db::statement('CREATE TABLE IF NOT EXISTS orders (id INTEGER)'), 'permission denied');
            Live::reset();
            Queue::reset();
            Live::publish('orders');
            Assert::same(1, self::heard());
            Assert::true(Queue::dispatch('report', uniqueKey: 'one') > 0);
        } finally {
            Db::statement('RESET ROLE');
            Db::statement("DROP OWNED BY {$role}");
            Db::statement("DROP ROLE {$role}");
        }
    }

    /** PostgreSQL: CREATE INDEX IF NOT EXISTS waits for every transaction that wrote to the table, index or not */
    private function testNobodyWaitsForTheTables(): void
    {
        if (TestDb::driver() !== 'pgsql') {
            return;
        }
        $define = static function (Table $t): void {
            $t->id();
            $t->string('name', 100);
            $t->index(['name']);
        };
        Schema::create('people', $define);
        Live::ensureTable();
        Queue::ensureTables();
        TestDb::connectAlso($this->dsn, 'other');
        Db::statement("SET lock_timeout = '1s'", [], 'other');
        Db::transaction(static function () use ($define): void {
            Db::table('people')->insert(['name' => 'Ann']);
            Db::table(Live::EVENTS_TABLE)->insert(['channel' => 'x', 'created_at' => 1]);
            Queue::dispatch('report');
            // A request that has just begun, on its own connection
            Live::reset();
            Queue::reset();
            Live::useConnection('other');
            Queue::useConnection('other');
            Live::publish('orders');
            Queue::dispatch('report');
            Schema::create('people', $define, ifNotExists: true, connection: 'other');
        });
        // An index that is missing is still made
        Db::statement('DROP INDEX people_name_idx');
        Schema::create('people', $define, ifNotExists: true);
        Assert::throws(static fn () => Db::statement('CREATE INDEX people_name_idx ON people (name)'), 'already exists');
    }

    private function testRedisReadsAllChannelsUpToOneNumber(): void
    {
        $event = static fn (int $id, string $channel): string => json_encode(['id' => $id, 'channel' => $channel, 'event' => 'change', 'payload' => null, 'createdAt' => 1]);
        // While the channels are read, 11 comes to 'orders', which was already read, and then 12 to 'notes'
        $redis = new RedisTransport(commandHandler: static fn (array $command): mixed => match ($command[0]) {
            'GET' => '10',
            'ZRANGEBYSCORE' => $command[1] === 'lyn:live:ch:orders' ? [$event(10, 'orders')] : [$event(12, 'notes')],
        });
        $answer = $redis->since(['orders', 'notes'], 9);
        Assert::same([10], array_column($answer['events'], 'id'));
        Assert::same(10, $answer['cursor'], 'so the next question is for 11 and 12');

        // Redis that has lost its counter: what there is
        $redis = new RedisTransport(commandHandler: static fn (array $command): mixed => $command[0] === 'GET' ? null : [$event(12, 'notes')]);
        Assert::same(12, $redis->since(['notes'], 9)['cursor']);
    }

    private function testPageHearsOfAChangeWhileItIsMade(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_events_app_' . bin2hex(random_bytes(4));
        mkdir($dir . '/ui/Pages', 0775, true);
        file_put_contents($dir . '/lyn.json', '{"sources": ["ui"], "pages": "ui/Pages", "cache": ".lyn-cache"}');
        file_put_contents($dir . '/ui/Parts.lyn', <<<'LYN'
            <?php
            namespace EventsApp\Pages;

            use Lyn\Db\Db;

            // Somebody orders right after the rows were read
            function list_orders(): array
            {
                $rows = Db::table('orders')->get();
                Db::table('orders')->insert(['title' => 'late']);
                return $rows;
            }

            function Tracked(): mixed
            {
                $orders = live(list_orders());
                return <p>{count($orders)}</p>;
            }

            function Named(): mixed
            {
                $orders = live('orders', list_orders());
                return <p>{count($orders)}</p>;
            }

            function Passed(array $first): mixed
            {
                $orders = live('orders', $first);
                return <p>{count($orders)}</p>;
            }

            function Around(): mixed
            {
                $online = live('online', 0);
                $first = list_orders();
                return <div>{$online}<Passed first={$first} /></div>;
            }
            LYN);
        foreach (['Tracked', 'Named', 'Around'] as $name) {
            file_put_contents("{$dir}/ui/Pages/{$name}Page.lyn", <<<LYN
                <?php
                namespace EventsApp\\Pages;

                #[\\Lyn\\Route('/{$name}')]
                function {$name}Page(): mixed
                {
                    return <main><{$name} /></main>;
                }
                LYN);
        }
        file_put_contents($dir . '/ui/Pages/PlainPage.lyn', <<<'LYN'
            <?php
            namespace EventsApp\Pages;

            #[\Lyn\Route('/plain')]
            function PlainPage(): mixed
            {
                return <p>nothing live</p>;
            }
            LYN);
        try {
            $project = Project::fromConfigFile($dir . '/lyn.json');
            Assert::same([], array_map(static fn (Throwable $e): string => $e->getMessage(), $project->check()));
            $app = new App($project);
            Live::publish('orders', 'before');
            foreach (['Tracked', 'Named', 'Around'] as $name) {
                $before = Live::latestCursor();
                $page = $app->handle('GET', "/{$name}");
                Assert::same(200, $page->status, $page->body);
                Assert::true(preg_match_all('/"cursor":(\d+)/', $page->body, $m) > 0, $page->body);
                Assert::same([(string) $before], array_values(array_unique($m[1])), "{$name}: one number for the page");
                Assert::same(1, self::heard('orders', (int) $m[1][0]), "{$name}: the page is told of the late order");
            }

            // A page without live values doesn't ask for the number
            Db::enableQueryLog();
            Assert::same(200, $app->handle('GET', '/plain')->status);
            Assert::notContains(Live::EVENTS_TABLE, implode("\n", array_column(Db::queryLog(), 'sql')));
            Db::enableQueryLog(false);

            // The events can't be reached: the page is shown, and asks for all of them later
            Live::useRedis('redis://127.0.0.1:1');
            [$page, $log] = self::logged(static fn () => $app->handle('GET', '/Around'));
            Assert::same(200, $page->status);
            Assert::contains('"cursor":0', $page->body);
            Assert::contains('Live: the number of the newest event could not be read. ', $log);
            Assert::same(1, substr_count($log, 'the newest event'), 'said once for a page');
        } finally {
            self::removeDir($dir);
        }
    }

    private static function removeDir(string $dir): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }

    private function testBeforeCommit(): void
    {
        $log = [];
        $note = static function (string $what) use (&$log): Closure {
            return static function () use (&$log, $what): void {
                $log[] = $what . '/' . Db::transactionLevel();
            };
        };
        Db::beforeCommit($note('now'));
        Assert::same(['now/0'], $log, 'outside a transaction at once');

        $log = [];
        Db::transaction(static function () use ($note): void {
            Db::afterCommit($note('after'));
            Db::beforeCommit($note('one'));
            Db::transaction(static fn () => Db::beforeCommit($note('nested')));
            self::undone(static fn () => Db::beforeCommit($note('undone')));
            Db::beforeCommit(static function () use ($note): void {
                Db::beforeCommit($note('added on the way'));
            });
            $note('the work')();
            Assert::same(4, Db::waiting());
        });
        Assert::same(['the work/1', 'one/1', 'nested/1', 'added on the way/1', 'after/0'], $log);

        $log = [];
        self::undone(static fn () => Db::beforeCommit($note('undone')));
        Db::transaction(static fn () => null);
        Assert::same([], $log, 'nothing is left over');

        // One that fails: the transaction is undone, and the others have run
        Assert::throws(static fn () => Db::transaction(static function () use ($note): void {
            self::order();
            Db::beforeCommit(static fn () => throw new RuntimeException('first'));
            Db::beforeCommit($note('second'));
        }), 'first');
        Assert::same(['second/1'], $log);
        Assert::same(0, Db::table('orders')->count());

        // A second try after a lock error begins with none
        $log = [];
        $try = 0;
        Db::transaction(static function () use ($note, &$try): void {
            $try++;
            Db::beforeCommit($note("try {$try}"));
            if ($try === 1) {
                throw new \PDOException('database is locked');
            }
        });
        Assert::same(['try 2/1'], $log);

        // Not without end: 10,000 wait, then they run
        $ran = 0;
        Db::transaction(static function () use (&$ran): void {
            foreach (range(1, 10_000) as $_) {
                Db::beforeCommit(static function () use (&$ran): void {
                    $ran++;
                });
            }
            Assert::same(0, $ran);
            Db::beforeCommit(static function () use (&$ran): void {
                $ran++;
            });
            Assert::same(10_000, $ran);
        });
        Assert::same(10_001, $ran);

        // A new connection of the same name has no transaction, so nothing waits for one
        $log = [];
        Assert::throws(function () use ($note): void {
            Db::transaction(function () use ($note): void {
                Db::beforeCommit($note('lost'));
                Db::afterCommit($note('lost'));
                TestDb::connectAlso($this->dsn, 'default');
                throw new RuntimeException('the connection was lost');
            });
        }, 'was lost');
        Db::transaction(static fn () => null);
        Assert::same([], $log);
    }

    private function testOnceNamedCallbacks(): void
    {
        $log = [];
        $note = static function (string $what) use (&$log): Closure {
            return static function () use (&$log, $what): void {
                $log[] = $what;
            };
        };
        Db::transaction(static function () use ($note): void {
            Db::afterCommit($note('menu'), once: 'menu');
            Db::afterCommit($note('menu again'), once: 'menu');
            Db::afterCommit($note('other'), once: 'other');
            Db::afterCommit($note('a number'), once: '7');
            Db::afterCommit($note('no name'));
            Db::transaction(static function () use ($note): void {
                Db::afterCommit($note('menu, nested'), once: 'menu');
                Db::afterCommit($note('nested'), once: 'nested');
            });
            Db::afterCommit($note('nested again'), once: 'nested');
            // Undone with the nested transaction it was in, so the next one counts
            self::undone(static fn () => Db::afterCommit($note('undone'), once: 'late'));
            Db::afterCommit($note('late'), once: 'late');
        });
        Assert::same(['menu', 'other', 'a number', 'no name', 'nested', 'late'], $log);
        $log = [];
        Db::afterCommit($note('at once'), once: 'menu');
        Db::afterCommit($note('at once'), once: 'menu');
        Assert::same(['at once', 'at once'], $log);
    }
}

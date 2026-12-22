<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Db\Schema;
use Lyn\Dev\Profiler;
use Lyn\Dev\SqlGuard;
use Lyn\Dev\Studio;
use Lyn\Http\Request;
use Lyn\Live\Live;
use Lyn\Project;
use Lyn\Queue\Queue;
use Lyn\Runtime\RpcError;
use PDO;
use RuntimeException;

/**
 * An app with several database connections in Studio: which there are, reading and writing on the chosen one, and
 * migrations on another one than the default, which must never touch the default.
 */
final class StudioConnectionsTest
{
    /** @var list<string> a test each */
    public const CASES = ['theList', 'withoutAny', 'onlyNamed', 'names', 'tablesAndRows', 'queries', 'noReadOnlyMode', 'migrationsElsewhere', 'theQueueInAMigration', 'migrationsThatFail', 'eventsOfAnotherDatabase', 'standIns', 'aServerThatIsAway'];

    private string $dir = '';
    private Project $project;

    public function run(): void
    {
        foreach (self::CASES as $case) {
            $this->case($case);
        }
    }

    public function case(string $name): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/lyn connections ' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/ui', 0777, true);
        mkdir($this->dir . '/database/migrations', 0777, true);
        file_put_contents($this->dir . '/lyn.json', '{"sources": {"ui": "Cn' . bin2hex(random_bytes(4)) . '"}}');
        $this->project = Project::fromConfigFile($this->dir . '/lyn.json');
        Db::reset();
        Live::reset();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        try {
            $this->$name();
        } finally {
            Db::reset();
            Live::reset();
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /** @return array<string, mixed> the answer, and its HTTP status under "http" */
    private function ask(string $action, ?array $body = null, array $query = []): array
    {
        $studio = new Studio($this->project, new Profiler($this->dir . '/profiler'));
        $answer = $studio->handle(new Request($body === null ? 'GET' : 'POST', '/_lyn/studio/api/' . $action, $query, ['host' => '127.0.0.1:8080', 'x-lyn-studio' => '1'],
            $body === null ? '' : (string) json_encode((object) $body), [], '127.0.0.1'));
        return ['http' => $answer->status] + (array) json_decode($answer->body, true, 512, JSON_THROW_ON_ERROR);
    }

    private function open(string ...$names): void
    {
        foreach ($names as $name) {
            Db::register("sqlite:{$this->dir}/{$name}.sqlite", name: $name);
        }
    }

    private function migration(string $name, string $contents): void
    {
        file_put_contents("{$this->dir}/database/migrations/{$name}", $contents);
    }

    /** @return list<string> */
    private static function tables(string $connection = 'default'): array
    {
        return Schema::tables($connection);
    }

    private function theList(): void
    {
        $secret = 'S3cr/et@1';
        Db::register("mysql:host=db.internal;dbname=warehouse;password={$secret}", 'reporter', $secret, name: 'warehouse');
        Db::register('PGSQL:host=10.0.0.9', 'x', $secret, name: 'events');
        $this->open('default', '7', "o'brien </script>");
        Db::register('an-alias-of-php.ini', name: 'alias');
        Db::connect(new PDO('sqlite::memory:'), name: 'given');
        $answer = $this->ask('db/connections');
        Assert::same(['http' => 200, 'default' => 'default', 'connections' => [
            ['name' => 'default', 'driver' => 'sqlite'], ['name' => 'warehouse', 'driver' => 'mysql'], ['name' => 'events', 'driver' => 'pgsql'], ['name' => '7', 'driver' => 'sqlite'],
            ['name' => "o'brien </script>", 'driver' => 'sqlite'], ['name' => 'alias', 'driver' => null], ['name' => 'given', 'driver' => 'sqlite'],
        ]], $answer, 'the default first, the others as they were registered');
        foreach ([$secret, 'S3cr', 'internal', '10.0.0.9', 'reporter', $this->dir] as $private) {
            Assert::notContains($private, (string) json_encode($answer, JSON_UNESCAPED_SLASHES));
        }
        foreach (['default', 'warehouse', 'events', '7', 'alias'] as $name) {
            Assert::true(!Db::isConnected($name), "{$name}: none is opened for it");
        }
        Assert::true(!is_file($this->dir . '/default.sqlite'), 'and no database file is made');
    }

    private function withoutAny(): void
    {
        Assert::same(['http' => 200, 'default' => null, 'connections' => []], $this->ask('db/connections'));
        foreach (['', 'default'] as $name) {
            $expected = $name === '' ? 200 : 404;
            Assert::same($expected, $this->ask('db/tables', null, ['connection' => $name])['http'], $name);
            Assert::same($expected, $this->ask('migrations', null, ['connection' => $name])['http'], $name);
        }
        Assert::same(['http' => 200, 'connected' => false, 'tables' => []], $this->ask('db/tables'));
        Assert::same(['http' => 200, 'connected' => false, 'migrations' => []], $this->ask('migrations'));
        foreach (['db/query' => ['sql' => 'SELECT 1'], 'migrations/run' => [], 'migrations/rollback' => []] as $action => $body) {
            Assert::same([400, 'Database is not connected'], array_values($this->ask($action, $body)), $action);
        }
        Assert::same(400, $this->ask('db/rows', null, ['table' => 'x'])['http']);
    }

    /** An app that has connections, but none called default. */
    private function onlyNamed(): void
    {
        $this->open('shop', 'log');
        Db::statement('CREATE TABLE items (id INTEGER)', [], 'shop');
        Assert::same([null, 'shop', 'log'], [($list = $this->ask('db/connections'))['default'], ...array_column($list['connections'], 'name')]);
        Assert::same(false, $this->ask('db/tables')['connected']);
        Assert::same(false, $this->ask('migrations')['connected']);
        Assert::same('items', $this->ask('db/tables', null, ['connection' => 'shop'])['tables'][0]['name']);
        $this->migration('001_a.php', '<?php use Lyn\Db\Schema; return ["up" => fn () => Schema::create("made", fn ($t) => $t->id()), "down" => fn () => Schema::dropIfExists("made")];');
        Assert::same(['001_a.php'], $this->ask('migrations/run', ['connection' => 'log'])['applied']);
        Assert::same([['_lyn_migrations', 'made'], ['items']], [self::tables('log'), self::tables('shop')]);
        Assert::true(!Db::hasConnection(), 'and there is still no default one');
        Assert::same(['001_a.php'], $this->ask('migrations/rollback', ['connection' => 'log'])['rolledBack']);
    }

    private function names(): void
    {
        $this->open('default', '7', 'Reports');
        foreach (['reports', 'REPORTS', ' Reports', 'Reports ', "Reports\0", '07', '7.0', 'sqlite:/etc/passwd', '../default', '</script>', str_repeat('é', 5000), '0'] as $other) {
            foreach ([['db/tables', null], ['db/rows', null], ['migrations', null], ['db/query', ['sql' => 'SELECT 1']], ['migrations/run', []], ['migrations/rollback', []]] as [$action, $body]) {
                $answer = $body === null ? $this->ask($action, null, ['connection' => $other, 'table' => 'x']) : $this->ask($action, $body + ['connection' => $other]);
                Assert::same([404, 'No connection is called "' . (strlen($other) > 1000 ? str_repeat('é', 100) . '…' : $other) . '"'], array_values($answer), $action);
            }
        }
        Assert::contains('�', $this->ask('db/tables', null, ['connection' => "\xff"])['error'], 'bytes that aren\'t UTF-8 don\'t break the answer');
        // Missing, null and empty are the default; a name of digits comes as text or as a number
        foreach ([[], ['connection' => null], ['connection' => ''], ['connection' => 'default']] as $which) {
            Assert::same(200, $this->ask('db/query', ['sql' => 'SELECT 1'] + $which)['http'], (string) json_encode($which));
        }
        foreach (['7', 7] as $seven) {
            Assert::same(200, $this->ask('db/query', ['sql' => 'CREATE TABLE IF NOT EXISTS seven (id INTEGER)', 'allowWrite' => true, 'connection' => $seven])['http']);
        }
        Assert::same([[], ['seven']], [self::tables(), self::tables('7')]);
    }

    private function tablesAndRows(): void
    {
        $this->open('default', 'reports');
        Db::statement('CREATE TABLE here (id INTEGER)');
        Db::statement('CREATE TABLE there (id INTEGER, note TEXT)', [], 'reports');
        Db::statement("INSERT INTO there VALUES (9007199254740993, 'x'), (2, NULL)", [], 'reports');
        $tables = $this->ask('db/tables', null, ['connection' => 'reports']);
        Assert::same([true, 'sqlite', ['there'], [null]], [$tables['connected'], $tables['driver'], array_column($tables['tables'], 'name'), array_column($tables['tables'], 'rows')], 'nothing is counted there');
        Assert::same([0], array_column($this->ask('db/tables', null, ['connection' => 'default'])['tables'], 'rows'), 'in the default one it is');
        $rows = $this->ask('db/rows', null, ['connection' => 'reports', 'table' => 'there']);
        Assert::same([2, ['9007199254740993', 2], ['id', 'note']], [$rows['total'], array_column($rows['items'], 'id'), array_column($rows['columns'], 'name')]);
        Assert::same([404, 'Unknown table'], array_values($this->ask('db/rows', null, ['connection' => 'reports', 'table' => 'here'])), 'a table of another connection');
        Assert::same(404, $this->ask('db/rows', null, ['table' => 'there'])['http']);
    }

    private function queries(): void
    {
        $this->open('default', 'reports');
        Db::statement('CREATE TABLE t (id INTEGER)', [], 'reports');
        $query = fn (string $sql, array $more = []): array => $this->ask('db/query', ['sql' => $sql, 'connection' => 'reports'] + $more);
        Assert::same(403, $query('INSERT INTO t VALUES (1)')['http']);
        Assert::same(403, $query('INSERT INTO t VALUES (1)', ['allowWrite' => false])['http']);
        Assert::same([200, 1], [($write = $query('INSERT INTO t VALUES (1)', ['allowWrite' => true]))['http'], $write['affected']]);
        Assert::same([['id' => 1]], $query('SELECT * FROM t')['rows']);
        Assert::same(500, $query('SELECT * FROM nowhere')['http']);
        Assert::same([403, 'Not run, because it contains a NUL byte. To run it anyway, enable "Allow write queries"'], array_values($query("SELECT 1 \0 AS a")));
        Assert::same(500, $this->ask('db/query', ['sql' => 'SELECT * FROM t'])['http'], 'the default one has no such table');
        Assert::same(['0', '0'], array_map(static fn (string $c): string => (string) Db::pdo($c)->query('PRAGMA query_only')->fetchColumn(), ['default', 'reports']), 'neither is left read-only');
        // Checked with the rules of its own driver: a \ in a text is just that for SQLite, not for MySQL
        $mysql = Fixtures\PretendDb::open('mysql');
        Db::connect($mysql, name: 'warehouse');
        Assert::same(200, $query("SELECT 'a\\b'")['http']);
        Assert::contains('can be read two ways', $this->ask('db/query', ['sql' => "SELECT 'a\\b'", 'connection' => 'warehouse'])['error']);
        Assert::same(403, $this->ask('db/query', ['sql' => 'DROP TABLE t', 'connection' => 'warehouse'])['http']);
        $mysql->said = [];
        Assert::same(200, $this->ask('db/query', ['sql' => 'SELECT 1 AS one', 'connection' => 'warehouse'])['http']);
        Assert::same(['SET TRANSACTION READ ONLY', 'BEGIN', 'ROLLBACK'], $mysql->said, 'read-only there, not here');
        // In a transaction that is open already, nothing is begun or rolled back
        $mysql->said = [];
        $mysql->beginTransaction();
        SqlGuard::read('SELECT 1', 1, 'warehouse');
        Assert::same([true, ['BEGIN']], [$mysql->inTransaction(), $mysql->said]);
        $mysql->rollBack();
    }

    /** SQL Server and others: a read there is undone, and where not even that is possible it isn't run. */
    private function noReadOnlyMode(): void
    {
        $server = Fixtures\PretendDb::open('sqlsrv');
        Db::connect($server, name: 'sqlsrv');
        Db::statement('CREATE TABLE t (id INTEGER)', [], 'sqlsrv');
        @$server->sqliteCreateFunction( // (PHP 8.5 has another name for it)
            'write_it', static function () use ($server): int {
            $server->query('INSERT INTO t VALUES (1)')->closeCursor(); // what a function in a query can do
            return 1;
        });
        $server->said = [];
        Assert::same([['w' => 1]], $this->ask('db/query', ['sql' => 'SELECT write_it() AS w', 'connection' => 'sqlsrv'])['rows'] ?? null);
        Assert::same([['BEGIN', 'ROLLBACK'], 0], [$server->said, (int) Db::selectOne('SELECT COUNT(*) AS n FROM t', [], 'sqlsrv')['n']], 'undone');
        Assert::same(500, $this->ask('db/query', ['sql' => 'SELECT nope()', 'connection' => 'sqlsrv'])['http']);
        Assert::true(!$server->inTransaction(), 'also after a query that failed');

        $none = Fixtures\PretendDb::open('odbc', transactions: false);
        Db::connect($none, name: 'odbc');
        $answer = $this->ask('db/query', ['sql' => 'SELECT 1 AS one', 'connection' => 'odbc']);
        Assert::same([403, 'Not run, because this database has no read-only mode. To run it anyway, enable "Allow write queries"'], array_values($answer));
        Assert::throws(static fn () => SqlGuard::select('SELECT 1', 'odbc'), 'no read-only mode');
        Assert::same(200, $this->ask('db/query', ['sql' => 'CREATE TABLE x (id INTEGER)', 'connection' => 'odbc', 'allowWrite' => true])['http']);
    }

    private function migrationsElsewhere(): void
    {
        $this->open('default', 'reports');
        Db::statement('CREATE TABLE things (id INTEGER, note TEXT)');
        Db::statement("INSERT INTO things VALUES (1, 'of the app')");
        // Names no connection, names the default one, uses the PDO object, a model's table, and plain SQL
        $this->migration('001_things.php', '<?php
            use Lyn\Db\Db; use Lyn\Db\Schema;
            return [
                "up" => function () {
                    Schema::create("things", function ($t) { $t->id(); $t->string("note"); });
                    Db::table("things")->insert(["note" => Db::driver() . " a"]);
                    Db::table("things", "default")->insert(["note" => "b"]);
                    Db::transaction(fn () => Db::statement("INSERT INTO things (note) VALUES (\'c\')"));
                    Db::pdo()->exec("INSERT INTO things (note) VALUES (\'d\')");
                },
                "down" => fn () => Schema::dropIfExists("things"),
            ];');
        $this->migration('002_more.sql', "CREATE TABLE more (id INTEGER);\n-- down\nDROP TABLE more;");
        $this->migration('003_class.php', '<?php return new class { public function up(): void { Lyn\Db\Schema::create("third", fn ($t) => $t->id()); } public function down(): void { Lyn\Db\Schema::dropIfExists("third"); } };');
        $before = [self::tables(), Db::table('things')->get(), sha1_file($this->dir . '/default.sqlite')];
        $list = $this->ask('migrations', null, ['connection' => 'reports']);
        Assert::same([true, true, ['pending', 'pending', 'pending']], [$list['connected'], $list['runnable'], array_column($list['migrations'], 'status')]);
        Assert::same([], self::tables('reports'), 'looking makes no table');
        $run = $this->ask('migrations/run', ['connection' => 'reports']);
        Assert::same([true, ['001_things.php', '002_more.sql', '003_class.php']], [$run['ok'] ?? null, $run['applied'] ?? $run]);
        Assert::same(['_lyn_migrations', 'more', 'things', 'third'], self::tables('reports'));
        Assert::same(['sqlite a', 'b', 'c', 'd'], array_column(Db::table('things', 'reports')->get(), 'note'));
        Assert::same($before, [self::tables(), Db::table('things')->get(), sha1_file($this->dir . '/default.sqlite')], 'the default database is as it was');
        Assert::same(['pending', 'pending', 'pending'], array_column($this->ask('migrations')['migrations'], 'status'), 'there they are still to run');
        Assert::same([], $this->ask('migrations/run', ['connection' => 'reports'])['applied'], 'a second time there is nothing');
        Assert::same(['003_class.php', '002_more.sql', '001_things.php'], $this->ask('migrations/rollback', ['connection' => 'reports'])['rolledBack']);
        Assert::same([['_lyn_migrations'], []], [self::tables('reports'), $this->ask('migrations/rollback', ['connection' => 'reports'])['rolledBack']]);
        Assert::same($before, [self::tables(), Db::table('things')->get(), sha1_file($this->dir . '/default.sqlite')]);
        Assert::same([], $this->ask('migrations/rollback', [])['rolledBack'], 'nothing was run on the default one');
        Assert::same($before[0], self::tables(), 'and a rollback of nothing makes no table');
    }

    /** The queue and Live remember for which connection they made their tables: that must be the one that was really used. */
    private function theQueueInAMigration(): void
    {
        $this->open('default', 'reports', 'other');
        $this->migration('001_queue.php', '<?php return ["up" => function () { Lyn\\Queue\\Queue::ensureTables(); Lyn\\Live\\Live::ensureTable(); }, "down" => fn () => 1];');
        $jobs = static fn (string $connection): bool => array_values(array_intersect(self::tables($connection), ['_lyn_jobs', '_lyn_live_events'])) === ['_lyn_jobs', '_lyn_live_events'];
        $this->ask('migrations/run', ['connection' => 'reports']);
        Assert::same([true, false], [$jobs('reports'), $jobs('default')]);
        Queue::dispatch('hello');
        Live::publish('hello');
        Assert::true($jobs('default'), 'the default one isn\'t taken for ready');
        Assert::same(['001_queue.php'], $this->ask('migrations/run', ['connection' => 'other'])['applied']);
        Assert::true($jobs('other'), 'nor this one because the default is');
    }

    private function migrationsThatFail(): void
    {
        $this->open('default', 'reports');
        $this->migration('001_ok.php', '<?php return ["up" => fn () => Lyn\Db\Schema::create("first", fn ($t) => $t->id()), "down" => fn () => 1];');
        $this->migration('002_bad.php', '<?php return ["up" => fn () => throw new RuntimeException("mysql://app:S3cr/et@1@db.internal gone"), "down" => fn () => 1];');
        $answer = $this->ask('migrations/run', ['connection' => 'reports']);
        Assert::same(500, $answer['http']);
        Assert::contains('••••••••@db.internal gone', $answer['error']);
        Assert::notContains('S3cr', $answer['error']);
        Assert::same(['_lyn_migrations', 'first'], self::tables('reports'));
        Db::statement('CREATE TABLE after_it (id INTEGER)');
        Assert::same(['after_it'], self::tables(), 'the default connection is itself again');
        Assert::same(['ran', 'pending'], array_column($this->ask('migrations', null, ['connection' => 'reports'])['migrations'], 'status'));
        $this->migration('002_bad.php', '<?php return "nothing";');
        Assert::same(500, $this->ask('migrations/run', ['connection' => 'reports'])['http']);
        Db::statement('CREATE TABLE after_that (id INTEGER)');
        Assert::same(['after_it', 'after_that'], self::tables());
    }

    /** Pages follow the rows of the app's own database: the same table elsewhere is another one. */
    private function eventsOfAnotherDatabase(): void
    {
        $this->open('default', 'reports');
        Schema::create('orders', static fn ($t) => $t->id());
        Live::watch('orders');
        $this->migration('001_orders.php', '<?php return ["up" => function () { Lyn\Db\Schema::create("orders", fn ($t) => $t->id()); Lyn\Db\Db::table("orders")->insert(["id" => 1]); }, "down" => fn () => 1];');
        Live::publish('warm-up');
        $sent = static fn (): int => count(Db::table('_lyn_live_events')->get());
        $before = $sent();
        Assert::same(['001_orders.php'], $this->ask('migrations/run', ['connection' => 'reports'])['applied']);
        Live::flushDeferred();
        Assert::same($before, $sent());
        Assert::same(['_lyn_migrations', 'orders'], self::tables('reports'), 'nor is there a table of events now');
        Db::table('orders')->insert(['id' => 5]);
        Live::flushDeferred();
        Assert::true($sent() > $before, 'and afterwards they are told again');
        Assert::throws(static fn () => Live::withoutTableEvents(static fn () => throw new RuntimeException('x')), 'x');
        $before = $sent();
        Db::table('orders')->insert(['id' => 6]);
        Live::flushDeferred();
        Assert::true($sent() > $before, 'also after work that failed');
    }

    private function standIns(): void
    {
        $this->open('default', 'a', 'b');
        $file = static fn (string $name = 'default'): string => basename((string) (Db::selectOne('PRAGMA database_list', [], $name)['file'] ?? ''), '.sqlite');
        Assert::same(['default', 'a'], [$file(), $file('a')]);
        Assert::same(['a', 'a', 'b', 'a'], Db::standIn('a', static fn (): array => [$file(), $file('default'), $file('b'), $file('a')]));
        Assert::same(['b', 'a'], Db::standIn('a', static fn (): array => [Db::standIn('b', $file), $file()]), 'one inside another');
        Assert::same('a', Db::standIn('a', static fn (): string => Db::standIn('default', $file)), 'the default one is the stand-in there');
        Assert::same(['b', 'default'], Db::standIn('b', static fn (): array => [$file('a'), $file()], 'a'), 'for another name than default');
        Assert::throws(static fn () => Db::standIn('a', static fn () => throw new RuntimeException('stop')), 'stop');
        Assert::same('default', $file(), 'given back in every case');
        Assert::same(['default', 'a'], [Db::real('default'), Db::standIn('a', static fn (): string => Db::real('default'))]);
        Assert::throws(static fn () => Db::standIn('nowhere', $file), 'nowhere');
        // Its transactions are its own
        Db::statement('CREATE TABLE t (id INTEGER)', [], 'a');
        try {
            Db::standIn('a', static fn () => Db::transaction(static function (): void {
                Db::statement('INSERT INTO t VALUES (1)');
                Assert::same(1, (int) Db::table('t')->count());
                throw new RuntimeException('undo');
            }));
        } catch (RuntimeException $e) {
            Assert::same('undo', $e->getMessage());
        }
        Assert::same(0, (int) Db::table('t', 'a')->count());
    }

    /** A server that doesn't answer can't hold Studio up: php -S would answer nobody meanwhile. */
    private function aServerThatIsAway(): void
    {
        $driver = array_values(array_intersect(['mysql', 'pgsql'], PDO::getAvailableDrivers()))[0] ?? null;
        $this->open('default');
        // A program that accepts connections and says nothing
        $silent = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        Assert::true($silent !== false, (string) $message);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($silent, false), ':'), 1);
        $secret = 'S3cr/et@1';
        if ($driver !== null) {
            Db::register("{$driver}:host=127.0.0.1;port=1;dbname=x", 'app', $secret, name: 'closed');
            $answer = $this->ask('db/tables', null, ['connection' => 'closed']);
            Assert::same(500, $answer['http']);
            Assert::true($answer['error'] !== '' && !str_contains($answer['error'], 'S3cr'), $answer['error']);
            Assert::same(200, $this->ask('db/tables')['http'], 'the others work');
        }
        if ($driver === 'pgsql' || in_array('pgsql', PDO::getAvailableDrivers(), true)) {
            Db::register("pgsql:host=127.0.0.1;port={$port};dbname=x", 'app', $secret, name: 'silent');
            $start = microtime(true);
            Assert::same(500, $this->ask('db/tables', null, ['connection' => 'silent'])['http']);
            Assert::true(microtime(true) - $start < 15, 'it gives up after 5 s');
        }
        fclose($silent);
        // The app's own choice stays, and other requests than Studio's wait as long as before
        $options = (new \ReflectionProperty(Db::class, 'openWithin'));
        Assert::same(null, $options->getValue(), 'given back after the request');
    }
}

namespace Lyn\Tests\Fixtures;

/** SQLite that says it is another driver, and notes what it is told about transactions. */
final class PretendDb extends \PDO
{
    /** @var list<string> */
    public array $said = [];
    private string $driver = 'sqlite';
    private bool $transactions = true;

    public static function open(string $driver, bool $transactions = true): self
    {
        $db = new self('sqlite::memory:');
        $db->driver = $driver;
        $db->transactions = $transactions;
        return $db;
    }

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === \PDO::ATTR_DRIVER_NAME ? $this->driver : parent::getAttribute($attribute);
    }

    public function exec(string $statement): int|false
    {
        if (str_starts_with($statement, 'SET ')) {
            $this->said[] = $statement;
            return 0;
        }
        return parent::exec($statement);
    }

    public function beginTransaction(): bool
    {
        $this->transactions || throw new \PDOException('This driver doesn\'t support transactions');
        $this->said[] = 'BEGIN';
        return parent::beginTransaction();
    }

    public function rollBack(): bool
    {
        $this->said[] = 'ROLLBACK';
        return parent::rollBack();
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Cache\Cache;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Dev\Profiler;
use Lyn\Dev\SqlGuard;
use Lyn\Dev\Studio;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;
use Lyn\Queue\Queue;
use Lyn\Ui\RemoteRegistry;
use Lyn\Ui\UiKit;

/**
 * What Studio's actions answer to a request or a database they weren't made for: odd names and values, bodies of the
 * wrong shape, accounts and jobs that aren't there, the same action twice, a project without a database.
 */
final class StudioActionsTest
{
    /** @var list<string> a test each */
    public const CASES = [
        'oddTableNames', 'aTableThatCannotBeRead', 'valuesThatAreNotText', 'pagesOfRows', 'withoutADatabase', 'aDatabaseThatIsDown', 'queriesKeepTheirCount',
        'aReadLeavesTheConnectionAsItWas', 'aReadThatEndsTheScript', 'anEndlessStatement', 'statementsInAProcessOfTheirOwn', 'whatTheProcessSays', 'aStatementStaysInTheServersFolders', 'impersonatingNobody', 'impersonatorWithEveryStore', 'accountsWithTwoIdColumns',
        'errorsOfJobsAreMasked', 'jobIdsComeBackAsTheyWere', 'sameJobTwice', 'bodiesOfTheWrongShape', 'exportWithTheProjectsComponents', 'exportByAnotherCase',
        'migratingTwiceAtOnce', 'readOnlyProject', 'aCacheThatFails', 'callsFromOtherSites', 'refusalsAreMasked',
    ];

    private string $dir = '';
    private string $ns = '';
    private Studio $studio;
    private Project $project;

    public function run(): void
    {
        foreach (self::CASES as $case) {
            $this->case($case);
        }
    }

    public function case(string $name): void
    {
        // A space and quotes in the path, as people have
        $this->dir = (string) realpath(sys_get_temp_dir()) . "/lyn studio's " . bin2hex(random_bytes(5));
        mkdir($this->dir . '/ui/pages', 0777, true);
        mkdir($this->dir . '/ui/components', 0777, true);
        $this->ns = 'Sa' . bin2hex(random_bytes(4));
        $this->file('lyn.json', (string) json_encode(['name' => 'Shop', 'sources' => ['ui' => $this->ns . '\Ui'], 'migrations' => 'database/migrations']));
        $this->file('ui/pages/Index.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Pages;\nuse function {$this->ns}\\Ui\\Components\\Counter;\nfunction Index(): mixed\n{\n    return <main><Counter /></main>;\n}\n");
        $this->file('ui/components/Counter.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Components;\nfunction Counter(): mixed\n{\n    \$n = state(0);\n    return <button onClick={() => \$n++}>{\$n}</button>;\n}\n");
        self::clear();
        Db::connect('sqlite::memory:');
        $this->project = Project::fromConfigFile($this->dir . '/lyn.json');
        $this->studio = new Studio($this->project, new Profiler($this->dir . '/profiler'), migrationsDir: $this->project->migrationsDir());
        try {
            $this->$name();
        } finally {
            self::clear();
            Os::remove($this->dir);
        }
    }

    private static function clear(): void
    {
        Db::reset();
        Env::reset();
        Auth::reset();
        Session::reset();
        Queue::reset();
        Cache::reset();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    private function file(string $path, string $contents): void
    {
        if (!is_dir(dirname("{$this->dir}/{$path}"))) {
            mkdir(dirname("{$this->dir}/{$path}"), 0777, true);
        }
        file_put_contents("{$this->dir}/{$path}", $contents);
    }

    private function send(string $action, ?string $body, array $query = []): Response
    {
        return $this->studio->handle(new Request(
            $body === null ? 'GET' : 'POST',
            '/_lyn/studio/api/' . $action,
            $query,
            ['host' => '127.0.0.1:8080', 'x-lyn-studio' => '1', 'content-type' => 'application/json'],
            (string) $body,
            [],
            '127.0.0.1',
        ));
    }

    /** @return array<string, mixed> the answer, and its status under "status" */
    private function ask(string $action, ?array $body = null, array $query = []): array
    {
        $answer = $this->send($action, $body === null ? null : (string) json_encode((object) $body, JSON_INVALID_UTF8_SUBSTITUTE), $query);
        return ['status' => $answer->status] + (array) json_decode($answer->body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    // ----------------------------------------------------------------------------------------- database

    private function oddTableNames(): void
    {
        $names = ['order-items', 'two words', "it's", 'say "hi"', 'tëst ☕', '東京', 'a.b', 'back`tick', 'select', '[x]', "line\nbreak", '</script><b>'];
        foreach ($names as $i => $name) {
            Db::pdo()->exec('CREATE TABLE ' . self::quoted($name) . ' (id INTEGER PRIMARY KEY, "first name" TEXT, "a-b" INTEGER)');
            Db::pdo()->exec('INSERT INTO ' . self::quoted($name) . " VALUES ({$i}, 'Zoë \"☕\" </script>', 5)");
        }
        Db::statement('CREATE TABLE plain (id INTEGER PRIMARY KEY)');

        $answer = $this->ask('db/tables');
        Assert::same(200, $answer['status'], (string) ($answer['error'] ?? ''));
        $tables = array_column($answer['tables'], null, 'name');
        Assert::same([], array_diff([...$names, 'plain'], array_keys($tables)), 'every table is listed');
        foreach ($names as $i => $name) {
            Assert::same([1, ['id', 'first name', 'a-b']], [$tables[$name]['rows'], array_column($tables[$name]['columns'], 'name')], $name);
            $rows = $this->ask('db/rows', null, ['table' => $name]);
            Assert::same([200, [['id' => $i, 'first name' => 'Zoë "☕" </script>', 'a-b' => 5]]], [$rows['status'], $rows['items'] ?? null], $name);
        }
        Assert::same(0, $tables['plain']['rows']);
        // A name is never SQL
        foreach (['none', 'plain; DROP TABLE plain', '"plain"', '', "plain\0"] as $unknown) {
            Assert::same(404, $this->ask('db/rows', null, ['table' => $unknown])['status'], $unknown);
        }
        Assert::same(404, $this->ask('db/rows', null, ['table' => ['plain']])['status']);
    }

    private static function quoted(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** A table whose module isn't there, or that the app's user may not read, doesn't hide the others */
    private function aTableThatCannotBeRead(): void
    {
        $file = $this->dir . '/app.sqlite';
        Db::reset();
        Db::connect('sqlite:' . $file);
        Db::statement('CREATE TABLE good (id INTEGER PRIMARY KEY)');
        Db::statement('CREATE TABLE broken (id INTEGER PRIMARY KEY)');
        Db::pdo()->exec('PRAGMA writable_schema = ON');
        Db::pdo()->exec("UPDATE sqlite_master SET sql = 'CREATE VIRTUAL TABLE broken USING nosuchmodule(id)', rootpage = 0 WHERE name = 'broken'");
        Db::reset();
        Db::connect('sqlite:' . $file);

        $answer = $this->ask('db/tables');
        Assert::same(200, $answer['status'], (string) ($answer['error'] ?? ''));
        $tables = array_column($answer['tables'], null, 'name');
        Assert::same([0, null], [$tables['good']['rows'], $tables['good']['error'] ?? null]);
        Assert::same([null, []], [$tables['broken']['rows'], $tables['broken']['columns']]);
        Assert::contains('nosuchmodule', $tables['broken']['error']);
        $rows = $this->ask('db/rows', null, ['table' => 'broken']);
        Assert::same(500, $rows['status'], 'it is there, so it isn\'t a 404');
        Assert::contains('nosuchmodule', $rows['error']);
    }

    private function valuesThatAreNotText(): void
    {
        Db::statement('CREATE TABLE things (id INTEGER, big INTEGER, note TEXT, data BLOB, price REAL)'); // no primary key
        Db::table('things')->insert(['id' => 1, 'big' => 9007199254740993, 'note' => null, 'data' => "\xFF\x00\x01", 'price' => 2.0]);
        Db::table('things')->insert(['id' => 2, 'big' => 9007199254740991, 'note' => "a\nb \"q\" 'q' </script> ☕", 'data' => str_repeat("\xFE", 100), 'price' => -0.5]);
        Db::table('things')->insert(['id' => 3, 'big' => PHP_INT_MIN, 'note' => '', 'data' => null, 'price' => null]);
        $rows = $this->ask('db/rows', null, ['table' => 'things']);
        Assert::same(['id' => 1, 'big' => '9007199254740993', 'note' => null, 'data' => 'binary, 3 bytes: 0xff0001', 'price' => 2.0], $rows['items'][0], 'numbers JavaScript would round are text');
        Assert::same([9007199254740991, "a\nb \"q\" 'q' </script> ☕", 'binary, 100 bytes: 0x' . str_repeat('fe', 32) . '...'], [$rows['items'][1]['big'], $rows['items'][1]['note'], $rows['items'][1]['data']]);
        Assert::same(['-9223372036854775808', '', null], [$rows['items'][2]['big'], $rows['items'][2]['note'], $rows['items'][2]['data']]);
        $query = $this->ask('db/query', ['sql' => 'SELECT big, data FROM things WHERE id = 1']);
        Assert::same([['big' => '9007199254740993', 'data' => 'binary, 3 bytes: 0xff0001']], $query['rows'], 'the SQL Runner shows the same');
    }

    private function pagesOfRows(): void
    {
        Db::statement('CREATE TABLE empty_one (id INTEGER PRIMARY KEY)');
        $none = $this->ask('db/rows', null, ['table' => 'empty_one']);
        Assert::same([200, [], 0, ['id']], [$none['status'], $none['items'], $none['total'], array_column($none['columns'], 'name')]);
        Db::statement('CREATE TABLE many (id INTEGER PRIMARY KEY)');
        Db::pdo()->exec('INSERT INTO many WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 250) SELECT i FROM n');
        $page = $this->ask('db/rows', null, ['table' => 'many', 'page' => '3', 'perPage' => '100']);
        Assert::same([50, 250, 3, 3, 100], [count($page['items']), $page['total'], $page['page'], $page['lastPage'], $page['perPage']]);
        foreach ([['page' => '-1', 'perPage' => '9999'], ['page' => 'x', 'perPage' => '100'], ['page' => ['1'], 'perPage' => '100']] as $query) {
            Assert::same(100, count($this->ask('db/rows', null, ['table' => 'many'] + $query)['items']));
        }
    }

    private function withoutADatabase(): void
    {
        Db::reset();
        Assert::same(['status' => 200, 'connected' => false, 'tables' => []], $this->ask('db/tables'));
        Assert::same(false, $this->ask('migrations')['connected']);
        Assert::same(false, $this->ask('queue')['connected']);
        Assert::same([200, null, []], [$this->ask('impersonation')['status'], $this->ask('impersonation')['currentUser'], $this->ask('impersonation')['accounts']]);
        Assert::same(400, $this->ask('db/rows', null, ['table' => 'x'])['status']);
        foreach (['db/query' => ['sql' => 'SELECT 1'], 'migrations/run' => [], 'migrations/rollback' => [], 'queue/work' => [], 'queue/retry' => ['id' => 1], 'queue/forget' => ['id' => 1]] as $action => $body) {
            $answer = $this->ask($action, $body);
            Assert::same([400, 'Database is not connected'], [$answer['status'], $answer['error'] ?? null], $action);
        }
        foreach (['overview', 'routes', 'graph', 'middlewares', 'cache', 'profiler', 'diagnostics', 'ui/catalog', 'services'] as $action) {
            Assert::same(200, $this->ask($action)['status'], $action);
        }
    }

    /** Studio's first tab shows what it can; what needs the database says what is wrong */
    private function aDatabaseThatIsDown(): void
    {
        Db::reset();
        Db::register('sqlite:' . $this->dir . '/lyn.json/none.sqlite'); // (in a file, which is no folder)
        $overview = $this->ask('overview');
        Assert::same([200, false, 'sqlite', 0], [$overview['status'], $overview['dbConnected'], $overview['dbDriver'], $overview['tablesCount']], (string) json_encode($overview['error'] ?? null));
        Assert::same([1, 2, 'Lyn PHP'], [$overview['pagesCount'], $overview['componentsCount'], $overview['framework']['name']], 'the rest is there');
        foreach (['db/tables' => null, 'db/rows' => null, 'migrations' => null, 'queue' => null, 'db/query' => ['sql' => 'SELECT 1'], 'migrations/run' => [], 'migrations/rollback' => [], 'queue/work' => [], 'queue/retry' => ['id' => 1], 'queue/forget' => ['id' => 1]] as $action => $body) {
            $answer = $this->ask($action, $body, $body === null ? ['table' => 'users'] : []);
            Assert::same(500, $answer['status'], $action);
            Assert::true(is_string($answer['error']) && $answer['error'] !== '', $action);
        }
        foreach (['routes', 'graph', 'middlewares', 'cache', 'profiler', 'diagnostics', 'services', 'db/connections'] as $action) {
            Assert::same(200, $this->ask($action)['status'], $action);
        }
        $catalog = $this->ask('ui/catalog');
        Assert::same([200, []], [$catalog['status'], $catalog['tables'] ?? null], 'components can be added without it');
        Assert::true($catalog['catalog'] !== []);
        // It is asked again: a server that is back is used
        unlink($this->dir . '/lyn.json');
        mkdir($this->dir . '/lyn.json');
        Assert::same([true, 0], [($now = $this->ask('overview'))['dbConnected'], $now['tablesCount']]);
    }

    private function queriesKeepTheirCount(): void
    {
        $sql = 'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 1234) SELECT i FROM n';
        $answer = $this->ask('db/query', ['sql' => $sql]);
        Assert::same([200, 200, 1234, ['i' => 200]], [$answer['status'], count($answer['rows']), $answer['count'], $answer['rows'][199]]);
        Assert::same(1234, count(SqlGuard::select($sql)), 'select() gives them all');
        Assert::same(['rows' => [], 'count' => 0], SqlGuard::read('SELECT 1 AS x WHERE 1 = 0', 5));
        $bad = $this->ask('db/query', ['sql' => 'SELECT * FROM nothing_here']);
        Assert::same(500, $bad['status']);
        Assert::contains('nothing_here', $bad['error']);
        // The tables it reads can have any name
        Db::statement('CREATE TABLE "order-items" (id INTEGER)');
        Assert::same(0, $this->ask('db/query', ['sql' => 'SELECT * FROM "order-items"'])['count']);
        Assert::same(403, $this->ask('db/query', ['sql' => 'DELETE FROM "order-items"'])['status']);
        Assert::same([200, 'statement'], [$this->ask('db/query', ['sql' => 'INSERT INTO "order-items" VALUES (1)', 'allowWrite' => true])['status'], 'statement']);
        Assert::same(1, $this->ask('db/query', ['sql' => 'SELECT * FROM "order-items"'])['count']);
    }

    private function aReadLeavesTheConnectionAsItWas(): void
    {
        Db::statement('CREATE TABLE t (id INTEGER)');
        foreach (['SELECT 1 AS x', 'SELECT * FROM missing', 'SELECT abs(-9223372036854775808)'] as $sql) {
            $this->ask('db/query', ['sql' => $sql]);
            Db::statement('INSERT INTO t VALUES (1)');
        }
        Assert::same(3, Db::table('t')->count(), 'the app can write after a read, one that failed too');
        // An app that keeps its connection read-only keeps it so
        Db::pdo()->exec('PRAGMA query_only = ON');
        $this->ask('db/query', ['sql' => 'SELECT 1 AS x']);
        Assert::same(1, (int) Db::pdo()->query('PRAGMA query_only')->fetchColumn());
        Db::pdo()->exec('PRAGMA query_only = OFF');
        // In a transaction of the app's own, a read doesn't end it
        Db::pdo()->beginTransaction();
        SqlGuard::read('SELECT 1 AS x', 1);
        Assert::same(true, Db::pdo()->inTransaction());
        Db::pdo()->rollBack();
    }

    /** Stopped inside the query, out of time or memory: a persistent connection lives on, and must not stay read-only */
    private function aReadThatEndsTheScript(): void
    {
        $root = dirname(__DIR__);
        file_put_contents($this->dir . '/stops.php', '<?php error_reporting(E_ALL & ~E_DEPRECATED); require ' . var_export($root . '/src/Autoloader.php', true) . '; \Lyn\Autoloader::register();
            \Lyn\Db\Db::connect("sqlite::memory:");
            $pdo = \Lyn\Db\Db::pdo();
            $pdo->exec("CREATE TABLE t (id INTEGER)");
            $pdo->sqliteCreateFunction("stop_here", static function () { exit(3); });
            register_shutdown_function(static function () use ($pdo) {
                register_shutdown_function(static fn () => print("\nquery_only=" . $pdo->query("PRAGMA query_only")->fetchColumn()));
            });
            echo "reading";
            \Lyn\Dev\SqlGuard::read("SELECT stop_here() AS x", 1);');
        // (php itself: phpdbg, which measures coverage, runs no shutdown functions after an exit() in a callback)
        exec(escapeshellarg(Assert::php()) . ' ' . escapeshellarg($this->dir . '/stops.php') . ' 2>&1', $out);
        Assert::same("reading\nquery_only=0", implode("\n", $out));
    }

    /** PHP can't interrupt SQLite and ended the whole dev server two seconds after max_execution_time */
    private function anEndlessStatement(): void
    {
        $endless = 'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n)';
        $file = $this->dir . '/shop.sqlite';
        (new \PDO('sqlite:' . $file))->exec('CREATE TABLE t (i INTEGER); INSERT INTO t VALUES (1)');
        // A php -S of its own, with the limit that would end it after 1 + 1 seconds
        $this->file('router.php', '<?php error_reporting(E_ALL & ~E_DEPRECATED); require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; \Lyn\Autoloader::register();
            \Lyn\Dev\SqlProcess::$seconds = 1.5;
            \Lyn\Db\Db::register(' . var_export('sqlite:' . $file, true) . ');
            $project = \Lyn\Project::fromConfigFile(__DIR__ . "/lyn.json");
            $studio = new \Lyn\Dev\Studio($project, new \Lyn\Dev\Profiler(__DIR__ . "/profiler"));
            $answer = $studio->handle(new \Lyn\Http\Request("POST", "/_lyn/studio/api/db/query", [], ["host" => "127.0.0.1:8080", "x-lyn-studio" => "1", "content-type" => "application/json"], (string) file_get_contents("php://input"), [], "127.0.0.1"));
            echo json_encode(["status" => $answer->status, "pid" => getmypid()] + json_decode($answer->body, true));');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open([Assert::php(), '-d', 'max_execution_time=1', '-d', 'hard_timeout=1', '-S', $address, $this->dir . '/router.php'], [1 => ['file', Os::NOTHING, 'w'], 2 => ['file', $this->dir . '/server.log', 'w']], $pipes);
        $ask = static fn (string $sql, bool $write): array => (array) json_decode((string) @file_get_contents("http://{$address}/", false, stream_context_create(['http' => [
            'method' => 'POST', 'content' => json_encode(['sql' => $sql, 'allowWrite' => $write]), 'timeout' => 20, 'ignore_errors' => true]])), true);
        try {
            for ($i = 0; $i < 100 && ($first = $ask('SELECT i FROM t', false)) === []; $i++) {
                usleep(50_000);
            }
            Assert::same([200, [['i' => 1]]], [$first['status'] ?? null, $first['rows'] ?? null], (string) @file_get_contents($this->dir . '/server.log'));
            foreach ([[$endless . ' SELECT count(*) FROM n', false], ["INSERT INTO t {$endless} SELECT i FROM n", true], ["UPDATE t SET i = ({$endless} SELECT count(*) FROM n)", true]] as [$sql, $write]) {
                $start = microtime(true);
                $answer = $ask($sql, $write);
                Assert::same([422, 'Stopped: the statement took longer than 1.5 seconds. What it wrote is undone', $first['pid']], [$answer['status'] ?? null, $answer['error'] ?? null, $answer['pid'] ?? null], $sql);
                Assert::same(true, microtime(true) - $start < 10, 'in time');
                // The server goes on, nothing is left of it and the next one may write
                Assert::same([200, [['i' => 1]]], [($after = $ask('SELECT i FROM t', false))['status'] ?? null, $after['rows'] ?? null], $sql);
                Assert::same([200, 1], [($after = $ask('UPDATE t SET i = 1', true))['status'] ?? null, $after['affected'] ?? null], $sql);
            }
        } finally {
            proc_terminate($server, 9);
            proc_close($server);
        }
    }

    /** What such a process has to know of the app's connection, and the statements it can't run */
    private function statementsInAProcessOfTheirOwn(): void
    {
        $file = $this->dir . "/the 'shop'.sqlite";
        Db::connect('sqlite:' . $file);
        $pdo = Db::pdo();
        $elsewhere = static fn (string $sql, bool $write = false): bool => \Lyn\Dev\SqlProcess::run($sql, $write, 200) !== null;
        $write = fn (string $sql): array => $this->ask('db/query', ['sql' => $sql, 'allowWrite' => true]);
        $read = fn (string $sql): mixed => ($a = $this->ask('db/query', ['sql' => $sql]))['rows'] ?? [$a['status'], $a['error']];

        // Values come back as they were
        Assert::same([200, 0], [($a = $write('CREATE TABLE t (id INTEGER PRIMARY KEY, v)'))['status'], $a['affected'] ?? $a['error']]);
        Assert::same([200, 4], [($a = $write("INSERT INTO t VALUES (1, 9223372036854775807), (2, 1.5), (3, x'00ff'), (4, NULL)"))['status'], $a['affected'] ?? $a['error']]);
        Assert::same(true, $elsewhere('SELECT 1'));
        $there = \Lyn\Dev\SqlProcess::run('SELECT v FROM t ORDER BY id', false, 3);
        Assert::same([PHP_INT_MAX, 1.5, "\0\xff"], array_column($there['rows'], 'v'));
        Assert::same(4, $there['count'], 'all are counted');
        Assert::same(SqlGuard::read('SELECT v FROM t ORDER BY id', 3), ['rows' => $there['rows'], 'count' => 4]);
        // A mistake is the database's message, a failed write changes nothing
        Assert::contains('nothing_here', $read('SELECT * FROM nothing_here')[1]);
        $bad = $write('INSERT INTO t VALUES (5, 1), (1, 1)');
        Assert::same(500, $bad['status']);
        Assert::contains('UNIQUE', $bad['error']);
        Assert::same([['n' => 4]], $read('SELECT count(*) AS n FROM t'));
        Assert::same(500, $this->ask('db/query', ['sql' => 'SELECT abs(-9223372036854775808)'])['status']);
        // A read can't write there either
        try {
            \Lyn\Dev\SqlProcess::run('DELETE FROM t', false, 1);
            Assert::same(true, false, 'a read wrote');
        } catch (\PDOException $e) {
            Assert::contains('readonly', $e->getMessage());
        }
        // The connection's settings and the files attached to it
        $write('CREATE TABLE child (t INTEGER REFERENCES t (id))');
        Assert::contains('FOREIGN KEY', $write('INSERT INTO child VALUES (99)')['error'] ?? '');
        $pdo->exec('PRAGMA foreign_keys = OFF');
        Assert::same(200, $write('INSERT INTO child VALUES (99)')['status']);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('ATTACH DATABASE ' . $pdo->quote($this->dir . '/two.sqlite') . ' AS "the ""second"""');
        Assert::same(200, $write('CREATE TABLE "the ""second""".other AS SELECT 7 AS n')['status']);
        Assert::same(true, $elsewhere('SELECT n FROM "the ""second""".other'));
        Assert::same([['n' => 7]], $read('SELECT n FROM "the ""second""".other'));
        // A transaction it leaves open is undone, and the page is told
        foreach (['BEGIN', 'BEGIN IMMEDIATE', 'SAVEPOINT a'] as $begin) {
            $answer = $write($begin);
            Assert::same(422, $answer['status'], $begin);
            Assert::contains('left a transaction open', $answer['error']);
            Assert::same(false, Db::inTransaction());
        }
        Assert::same(500, $write('COMMIT')['status'], 'none is open');
        // Another process can't take the file out of WAL mode while the app has it open
        foreach (['WAL', 'DELETE'] as $mode) {
            Assert::same(200, ($a = $write("/* as a server */ PRAGMA journal_mode = {$mode}"))['status'], $a['error'] ?? '');
            Assert::same([['journal_mode' => strtolower($mode)]], $read('PRAGMA journal_mode'));
        }
        // Only the app's connection has its functions, its transaction and its temporary tables
        @$pdo->sqliteCreateFunction('twice', static fn (int $n): int => $n * 2, 1);
        Assert::same(false, $elsewhere('SELECT twice(4) AS n'));
        Assert::same([['n' => 8]], $read('SELECT twice(4) AS n'));
        Assert::same(200, $write('UPDATE t SET v = twice(id)')['status']);
        Assert::same([['v' => 8]], $read('SELECT v FROM t WHERE id = 4'));
        $pdo->beginTransaction();
        $pdo->exec('DELETE FROM t WHERE id = 4');
        Assert::same([false, false], [$elsewhere('SELECT 1'), $elsewhere('DELETE FROM t', true)]);
        Assert::same([['n' => 3]], $read('SELECT count(*) AS n FROM t'));
        Assert::same(200, $write('DELETE FROM t WHERE id = 3')['status']);
        Assert::same(true, $pdo->inTransaction(), 'the app\'s own transaction stays open');
        $pdo->rollBack();
        Assert::same([['n' => 4]], $read('SELECT count(*) AS n FROM t'));
        // A file the app reads only isn't written to by another process
        if (defined('PDO::SQLITE_OPEN_READONLY')) {
            Db::connect('sqlite:' . $file, options: [\PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY]);
            Assert::same([true, false], [$elsewhere('SELECT 1'), $elsewhere('DELETE FROM t', true)]);
            Assert::contains('readonly', $write('DELETE FROM t')['error'] ?? '');
        }
        Db::connect('sqlite:' . $file);
        Db::pdo()->exec('CREATE TEMP TABLE mine AS SELECT 3 AS n');
        Assert::same([['n' => 3]], $read('SELECT n FROM mine'));
        Db::connect('sqlite::memory:');
        Assert::same(false, $elsewhere('SELECT 1'));
        Assert::same(422, $write('BEGIN')['status'], 'in memory too');
        Assert::same(false, Db::inTransaction());
    }

    /** The process itself, started so that the coverage counts it: what it answers, and when it leaves the statement to the app. */
    private function whatTheProcessSays(): void
    {
        $file = $this->dir . "/the 'shop'.sqlite";
        $two = $this->dir . '/two.sqlite';
        (new \PDO('sqlite:' . $file))->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v); INSERT INTO t VALUES (1, 1.5), (2, NULL), (3, 9223372036854775807)');
        (new \PDO('sqlite:' . $two))->exec('CREATE TABLE other (n); INSERT INTO other VALUES (7)');
        $script = $this->dir . '/process.php';
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__) . '/src/Dev/SqlProcess.php', true) . '; \Lyn\Dev\SqlProcess::main(20);');
        // The answer; false when it was stopped before the statement was to run
        $say = function (string $sql, bool $write = false, array $files = [], array $settings = ['foreign_keys' => 1], ?string $folders = null) use ($file, $script): mixed {
            $in = $this->dir . '/request';
            file_put_contents($in, serialize([$sql, $write, 2, $files + ['main' => $file], $settings, "\nMARK\n", $folders ?? (string) ini_get('open_basedir')]));
            $parts = explode("\nMARK\n", (string) shell_exec(Assert::phpCommand() . ' ' . escapeshellarg($script) . ' < ' . escapeshellarg($in)));
            return isset($parts[2]) ? unserialize($parts[2]) : isset($parts[1]);
        };
        Assert::same(['rows' => [['v' => 1.5], ['v' => null]], 'count' => 3, 'open' => false], $say('SELECT v FROM t ORDER BY id'), 'the first two, and how many there are');
        Assert::same(['rows' => [], 'count' => 3, 'open' => false], $say('UPDATE t SET v = 0', true));
        Assert::same(true, $say('BEGIN', true)['open']);
        Assert::contains('readonly', $say('DELETE FROM t')['error'][0]);
        Assert::same([1, 'UNIQUE'], [preg_match('/UNIQUE/', $said = $say('INSERT INTO t VALUES (1, 1)', true)['error'][0], $m), $m[0] ?? $said]);
        Assert::same([['n' => 7]], $say('SELECT n FROM "the ""second""".other', false, ['the "second"' => $two])['rows']);
        // Nothing was run: a table that isn't there, a file that can't be opened
        Assert::same(false, $say('SELECT * FROM nothing_here'));
        Assert::same(false, $say('SELECT 1', false, ['main' => $this->dir . '/no folder/x.sqlite']));
        // The server's own folders hold here as well: this one lets it open neither the file nor another
        Assert::same(false, $say('SELECT 1', false, [], [], $this->dir . '/inside'));
        Assert::same(3, (int) (new \PDO('sqlite:' . $file))->query('SELECT count(*) FROM t WHERE v = 0')->fetchColumn(), 'only the update was kept');
    }

    /** An open_basedir that only the server has (php -d, or a pool's php_admin_value) holds for the statement too */
    private function aStatementStaysInTheServersFolders(): void
    {
        $outside = $this->dir . '/outside.sqlite';
        (new \PDO('sqlite:' . $outside))->exec('CREATE TABLE secrets (s); INSERT INTO secrets VALUES (42)');
        mkdir($this->dir . '/inside');
        $code = 'error_reporting(E_ALL & ~E_DEPRECATED); require $argv[1] . "/src/Autoloader.php"; \Lyn\Autoloader::register();
            \Lyn\Db\Db::connect("sqlite:" . $argv[2] . "/inside/shop.sqlite");
            $said = [];
            foreach (["CREATE TABLE t (i)", "ATTACH DATABASE \'" . $argv[2] . "/outside.sqlite\' AS o"] as $sql) {
                try { $said[] = \Lyn\Dev\SqlProcess::run($sql, true, 0) !== null; } catch (\PDOException $e) { $said[] = $e->getMessage(); }
            }
            echo json_encode($said);';
        $php = [Assert::php(), '-d', 'open_basedir="' . implode(PATH_SEPARATOR, [dirname(__DIR__), $this->dir . '/inside', '/dev']) . '"',
            '-d', 'sys_temp_dir="' . $this->dir . '/inside"']; // (quotes: PHP puts none around a value that starts with C:, and there is a ' in it)
        $out = explode("\n", trim(Os::run([...$php, '-r', $code, '--', dirname(__DIR__), $this->dir])[0]));
        $said = json_decode((string) end($out), true);
        // (the second one isn't run there: the app's own connection refuses it)
        Assert::same([true, false], $said, implode("\n", $out));
    }

    // ------------------------------------------------------------------------------------------ accounts

    private function users(): void
    {
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('password');
        });
        foreach (['Maya' => 'maya@example.com', 'Zoë' => 'zoe@example.com', 'No mail' => null] as $name => $email) {
            Db::table('users')->insert(['name' => $name, 'email' => $email, 'password' => 'x']);
        }
    }

    private function impersonatingNobody(): void
    {
        $this->users();
        Auth::login(1);
        foreach ([['id' => 999], ['id' => '999'], ['id' => 'abc'], ['id' => '1 OR 1=1'], ['id' => 0], ['id' => -1], ['id' => PHP_INT_MAX], ['email' => 'nobody@example.com'], ['email' => '%']] as $body) {
            $answer = $this->ask('impersonation/start', $body);
            Assert::same(404, $answer['status'], json_encode($body) . ' answered ' . json_encode($answer));
            Assert::contains('No account with', $answer['error']);
            $now = $this->ask('impersonation');
            Assert::same([false, null, 'Maya'], [$now['isImpersonating'], $now['impersonatorId'], $now['currentUser']['name'] ?? null], 'the session stays as it was');
        }
        foreach ([[], ['id' => null], ['id' => ''], ['email' => '  ']] as $body) {
            Assert::same(400, $this->ask('impersonation/start', $body)['status']);
        }
        foreach ([['id' => [2]], ['id' => true], ['id' => 1.5], ['email' => ['zoe@example.com']]] as $body) {
            Assert::same(422, $this->ask('impersonation/start', $body)['status']);
        }
        $answer = $this->ask('impersonation/start', ['email' => 'ZOE@example.com']);
        Assert::same([200, 'Zoë', true, 1], [$answer['status'], $answer['currentUser']['name'] ?? null, $answer['isImpersonating'], $answer['impersonatorId']]);
        $answer = $this->ask('impersonation/start', ['id' => 3]);
        Assert::same([200, 'No mail', 1], [$answer['status'], $answer['currentUser']['name'] ?? null, $answer['impersonatorId']], 'the first account stays the impersonator');
        $answer = $this->ask('impersonation/stop', []);
        Assert::same(['Maya', false, null], [$answer['currentUser']['name'] ?? null, $answer['isImpersonating'], $answer['impersonatorId']]);
        // The 101st account and later are found too, though the list shows 50
        for ($i = 0; $i < 150; $i++) {
            Db::table('users')->insert(['name' => "U{$i}", 'email' => "u{$i}@example.com", 'password' => 'x']);
        }
        Assert::same('U149', $this->ask('impersonation/start', ['email' => 'u149@example.com'])['currentUser']['name'] ?? null);
    }

    /** The accounts have an "id", and another column says who somebody is: the page gets that one, and sends it back */
    private function accountsWithTwoIdColumns(): void
    {
        Db::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, uid TEXT, name TEXT, password TEXT)');
        Db::table('users')->insert(['uid' => 'u-1', 'name' => 'Maya', 'password' => 'x']);
        Db::table('users')->insert(['uid' => 'u-2', 'name' => 'Zoë', 'password' => 'x']);
        Auth::configure(idColumn: 'uid');
        $accounts = $this->ask('impersonation')['accounts'];
        Assert::same([['u-1', 'Maya'], ['u-2', 'Zoë']], array_map(static fn (array $a): array => [$a['id'], $a['name']], $accounts));
        $answer = $this->ask('impersonation/start', ['id' => $accounts[1]['id']]);
        Assert::same([200, 'Zoë', 'u-2'], [$answer['status'], $answer['currentUser']['name'] ?? null, $answer['currentUser']['id'] ?? null]);
        Assert::same(404, $this->ask('impersonation/start', ['id' => 2])['status'], 'the other one is no id here');
        // Two columns of one name in an answer: the last one is there
        Assert::same([['id' => 2]], $this->ask('db/query', ['sql' => 'SELECT 1 AS id, 2 AS id'])['rows']);
    }

    private function impersonatorWithEveryStore(): void
    {
        // Accounts of the app's own, with text ids and another id column
        $accounts = [['key' => 'a-1', 'name' => 'Ann', 'password' => 'x'], ['key' => '007', 'name' => 'James'], 'not an account'];
        Auth::configure(
            userResolver: static fn (int|string $id): ?array => array_column(array_filter($accounts, is_array(...)), null, 'key')[$id] ?? null,
            accountsResolver: static fn (): array => $accounts,
            idColumn: 'key',
        );
        $list = $this->ask('impersonation')['accounts'];
        Assert::same([['a-1', 'Ann'], ['007', 'James']], array_map(static fn (array $a): array => [$a['id'] ?? null, $a['name']], $list));
        Assert::notContains('password', (string) json_encode($list));
        $answer = $this->ask('impersonation/start', ['id' => '007']);
        Assert::same([200, 'James', true, null], [$answer['status'], $answer['currentUser']['name'] ?? null, $answer['isImpersonating'], $answer['impersonatorId']], 'nobody was signed in before');
        Assert::same('007', $answer['currentUser']['id'] ?? null, 'the page finds the account in its list by it');
        Assert::same(404, $this->ask('impersonation/start', ['id' => 7])['status'], '7 is not 007');
        (new Profiler($this->dir . '/profiler'))->recordRequest(new Request('GET', '/', [], [], '', [], '127.0.0.1'), null, 1.0);
        Assert::same(['id' => '007', 'name' => 'James'], $this->ask('profiler')['entries'][0]['context']['user']);

        // The app decides who is signed in (a token): the answer says that Studio can't, not that it did
        Auth::reset();
        Session::reset();
        $this->users();
        Auth::configure(currentUserResolver: static fn (): array => ['id' => 2, 'name' => 'Zoë']);
        $answer = $this->ask('impersonation/start', ['id' => 1]);
        Assert::same(409, $answer['status'], (string) json_encode($answer));
        Assert::contains('impersonateHandler', $answer['error']);
        Assert::same([false, 'Zoë'], [$this->ask('impersonation')['isImpersonating'], $this->ask('impersonation')['currentUser']['name']]);

        // Unless it says how
        $as = null;
        Auth::configure(
            currentUserResolver: static function () use (&$as): array { return $as ?? ['id' => 2, 'name' => 'Zoë']; },
            impersonateHandler: static function (mixed $user) use (&$as): void { $as = is_array($user) ? $user : ['id' => $user]; },
            stopImpersonatingHandler: static function () use (&$as): void { $as = null; },
        );
        $answer = $this->ask('impersonation/start', ['id' => 1]);
        Assert::same([200, 'Maya', true, 2], [$answer['status'], $answer['currentUser']['name'] ?? null, $answer['isImpersonating'], $answer['impersonatorId']]);
        $answer = $this->ask('impersonation/stop', []);
        Assert::same(['Zoë', false, null], [$answer['currentUser']['name'] ?? null, $answer['isImpersonating'], $answer['impersonatorId']]);
    }

    // ------------------------------------------------------------------------------------------- queue

    private function failedJob(string $error = 'boom'): int
    {
        Queue::ensureTables();
        return (int) Db::table(Queue::FAILED_TABLE)->insertGetId([
            'queue' => 'default', 'name' => 'send', 'payload' => '{"to":"a"}', 'attempts' => 1,
            'exception_class' => 'E', 'error_message' => $error, 'failed_at' => time(),
        ]);
    }

    /** A worker's message about a server that is down has its address in it: masked here as on every other page, and not cut */
    private function errorsOfJobsAreMasked(): void
    {
        $error = 'redis://app:S3cr/et@1@cache.internal is down' . str_repeat(' again', 300);
        $id = $this->failedJob($error);
        Db::table(Queue::FAILED_TABLE)->where('id', $id)->update(['trace' => "#0 connect('redis://app:S3cr/et@1@cache.internal')"]);
        $job = Queue::dispatch('send');
        Db::table(Queue::JOBS_TABLE)->where('id', $job)->update(['last_error' => $error]);
        Db::table(Queue::PROGRESS_TABLE)->insert(['job_id' => 5, 'queue' => 'default', 'name' => 'send', 'status' => 'failed', 'progress' => 1, 'message' => $error, 'error' => $error, 'updated_at' => time(), 'expires_at' => time() + 60]);
        $answer = $this->ask('queue');
        Assert::notContains('S3cr', (string) json_encode($answer));
        $masked = 'redis://••••••••@cache.internal is down' . str_repeat(' again', 300);
        Assert::same([$masked, $masked, $masked, $masked], [$answer['failed'][0]['error_message'], $answer['jobs'][0]['lastError'], $answer['progress'][0]['error'], $answer['progress'][0]['message']]);
        Assert::contains('@cache.internal', $answer['failed'][0]['trace']);
        Assert::same('{"to":"a"}', $answer['failed'][0]['payload'], 'the rest is as it is');
    }

    /** A refusal can repeat what a driver said, as a failure does */
    private function refusalsAreMasked(): void
    {
        $says = 'app:S3cr/et@1@cache.internal is down, and redis://app:S3cr/et@1@cache.internal too';
        $masked = '••••••••@cache.internal is down, and redis://••••••••@cache.internal too';
        foreach (['new \\Lyn\\Runtime\\RpcError(%s, 409)' => 409, 'new \\RuntimeException(%s)' => 500] as $throws => $status) {
            // A name of its own each time: OPcache can still have the file that was here a moment ago
            $this->file("database/migrations/{$status}_fails.php", "<?php\nreturn ['up' => static fn () => throw " . sprintf($throws, var_export($says, true)) . ", 'down' => static fn () => null];\n");
            Assert::same(['status' => $status, 'error' => "Migration {$status}_fails.php failed: {$masked}"], $this->ask('migrations/run', []));
            unlink($this->dir . "/database/migrations/{$status}_fails.php");
        }
        RemoteRegistry::reset();
        RemoteRegistry::setFetcher(static fn (): array => throw new \RuntimeException($says));
        try {
            $answer = $this->studio->handle(new Request('GET', '/_lyn/studio/api/ui/remote/demo', ['file' => 'components/A.lyn', 'demo' => 'components/B.lyn'],
                ['host' => '127.0.0.1:8080', 'sec-fetch-site' => 'same-origin'], '', [], '127.0.0.1'));
            Assert::same(500, $answer->status);
            Assert::notContains('S3cr', $answer->body);
            Assert::contains('••••••••@cache.internal', $answer->body);
        } finally {
            RemoteRegistry::reset();
        }
    }

    private function jobIdsComeBackAsTheyWere(): void
    {
        $small = $this->failedJob();
        $id = $this->failedJob("Zoë \"☕\" </script>\n\xFF");
        $big = 9007199254740993; // JavaScript has no number for it
        Db::table(Queue::FAILED_TABLE)->where('id', $id)->update(['id' => $big]);
        $listed = array_column($this->ask('queue')['failed'], null, 'id')[(string) $big] ?? ['id' => null];
        Assert::same('9007199254740993', $listed['id'], 'as text, or the page would send another number back');
        Assert::contains('binary, ', $listed['error_message']);
        $answer = $this->ask('queue/forget', ['id' => $big - 1]);
        Assert::same(404, $answer['status']);
        Assert::same(200, $this->ask('queue/retry', ['id' => $listed['id']])['status']);
        Assert::same(['ok' => true, 'removed' => 1], array_intersect_key($this->ask('queue/forget', ['id' => (string) $small]), ['ok' => 1, 'removed' => 1]));
        Assert::same([], $this->ask('queue')['failed']);
        Assert::same([true, 'integer'], [is_int($this->ask('queue')['jobs'][0]['id']), gettype($this->ask('queue')['jobs'][0]['createdAt'])], 'numbers stay numbers');
    }

    private function sameJobTwice(): void
    {
        $id = $this->failedJob();
        Assert::same([200, 404], [$this->ask('queue/retry', ['id' => $id])['status'], $this->ask('queue/retry', ['id' => $id])['status']]);
        Assert::same(1, count($this->ask('queue')['jobs']), 'it is queued once');
        $id = $this->failedJob();
        Assert::same([200, 404], [$this->ask('queue/forget', ['id' => $id])['status'], $this->ask('queue/forget', ['id' => $id])['status']]);
        foreach (['queue/retry', 'queue/forget'] as $action) {
            Assert::same(400, $this->ask($action, [])['status']);
            foreach ([['id' => 'abc'], ['id' => [1]], ['id' => -3], ['id' => 1.5], ['all' => 'yes']] as $body) {
                Assert::same(422, $this->ask($action, $body)['status'], $action . json_encode($body));
            }
        }
        Assert::same([200, 0], [$this->ask('queue/retry', ['all' => true])['status'], $this->ask('queue/retry', ['all' => true])['retried']]);
        Assert::same([200, 0], [$this->ask('queue/forget', ['all' => true])['status'], $this->ask('queue/forget', ['all' => true])['removed']]);
    }

    // ------------------------------------------------------------------------------------------- bodies

    private function bodiesOfTheWrongShape(): void
    {
        $actions = ['impersonation/start', 'env/reveal', 'db/query', 'queue/work', 'queue/retry', 'queue/forget', 'cache/forget', 'ui/remote/install', 'ui/add', 'ui/crud', 'ui/export', 'ui/install'];
        foreach ($actions as $action) {
            foreach (['{', '[1,2]', '"text"', '7', 'null', "\xFF", str_repeat('[', 600), '{"a":' . str_repeat('[', 600)] as $body) {
                $answer = $this->send($action, $body);
                Assert::same(400, $answer->status, "{$action} with " . substr($body, 0, 20) . ": {$answer->body}");
                Assert::contains('JSON', json_decode($answer->body, true)['error'] ?? '');
            }
        }
        // Lists, objects, numbers and null where text belongs
        foreach (['env/reveal' => 'key', 'db/query' => 'sql', 'cache/forget' => 'key', 'ui/remote/install' => 'file', 'ui/add' => 'name', 'ui/crud' => 'model', 'ui/export' => 'file', 'ui/install' => 'bundle'] as $action => $field) {
            foreach ([['x'], ['a' => 'b'], true] as $value) {
                $answer = $this->ask($action, [$field => $value]);
                Assert::same([422, "\"{$field}\" must be text"], [$answer['status'], $answer['error'] ?? null], $action);
            }
            Assert::same(true, in_array($this->ask($action, [$field => null])['status'], [400, 404, 422], true), "{$action} with null");
        }
        Assert::same(422, $this->ask('ui/add', ['name' => 'Pagination', 'force' => 'false'])['status'], '"false" is not false');
        Assert::same(422, $this->ask('ui/remote/install', ['file' => 'components/A/component/A.lyn', 'commit' => 'main'])['status']);
        // A long one
        $answer = $this->ask('db/query', ['sql' => 'SELECT ' . strlen(str_repeat('x', 2_000_000)) . ' AS n /* ' . str_repeat('y', 2_000_000) . ' */']);
        Assert::same(true, in_array($answer['status'], [200, 403], true), (string) json_encode($answer['error'] ?? ''));
    }

    // --------------------------------------------------------------------------------------------- ui

    private function exportWithTheProjectsComponents(): void
    {
        $answer = $this->ask('ui/export', ['file' => 'ui/pages/Index.lyn']);
        Assert::same(200, $answer['status'], (string) ($answer['error'] ?? ''));
        Assert::same(["{$this->ns}\\Ui\\Components\\Counter"], $answer['bundle']['requires'] ?? null, 'the bundle says what it needs');
        Assert::same(false, isset($this->ask('ui/export', ['file' => 'ui/components/Counter.lyn'])['bundle']['requires']), 'and nothing when it needs nothing');
        foreach (['../lyn.json', '/etc/hosts', 'ui/pages/None.lyn', 'ui', 'lyn.json', ''] as $file) {
            Assert::same(true, in_array($this->ask('ui/export', ['file' => $file])['status'], [400, 404], true), $file);
        }
        $outside = (string) tempnam(sys_get_temp_dir(), 'lyn');
        if (Os::link($outside, $this->dir . '/ui/pages/Link.lyn')) {
            Assert::same(404, $this->ask('ui/export', ['file' => 'ui/pages/Link.lyn'])['status'], 'a link out of the project');
            unlink($this->dir . '/ui/pages/Link.lyn');
        }
        unlink($outside);

        // The same from the command line
        $out = $this->dir . '/dist/Index.lyn-ui.json';
        exec(Assert::phpCommand() . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/lyn') . ' ui:export ' . escapeshellarg($this->dir . '/ui/pages/Index.lyn') . ' --out=' . escapeshellarg($out) . ' 2>&1', $said, $code);
        Assert::same(0, $code, implode("\n", $said));
        $bundle = (string) file_get_contents($out);

        // It installs where that component is, and says what is missing where it isn't
        $card = json_decode(str_replace(['Index', 'Pages'], ['Panel', 'Components'], $bundle), true);
        Assert::same(200, $this->ask('ui/install', ['bundle' => (string) json_encode($card)])['status']);
        Assert::same([], $this->project->check(), 'and the project still builds');
        unlink($this->dir . '/ui/components/Counter.lyn');
        unlink($this->dir . '/ui/components/Panel.lyn');
        unlink($this->dir . '/ui/pages/Index.lyn');
        $answer = $this->ask('ui/install', ['bundle' => (string) json_encode($card)]);
        Assert::same(500, $answer['status']);
        Assert::contains('Panel needs ' . $this->ns . '\\Ui\\Components\\Counter, which this project doesn\'t have', $answer['error']);
        Assert::same(false, file_exists($this->dir . '/ui/components/Panel.lyn'));
        foreach (['{"schema":"lyn-ui/v1","name":["x"],"source":"<?php"}', '{"schema":"lyn-ui/v1","name":"X","source":{"a":1}}', '{"schema":"lyn-ui/v1","name":"X"}', 'nonsense', '[]'] as $bundle) {
            Assert::same(500, $this->ask('ui/install', ['bundle' => $bundle])['status'], $bundle);
        }

        // Twice at once: the second one finds the file, and says so
        Assert::same(200, $this->ask('ui/add', ['name' => 'Pagination'])['status']);
        $answer = $this->ask('ui/add', ['name' => 'Pagination']);
        Assert::same(500, $answer['status']);
        Assert::contains('already exists', $answer['error']);
        Assert::throws(fn () => UiKit::writeNew($this->dir . '/ui/components/Pagination.lyn', 'x', false, 'hint'), 'Component already exists');
        Assert::same(200, $this->ask('ui/add', ['name' => 'Pagination', 'force' => true])['status']);
        foreach (['../Pagination', 'Pagination.lyn', 'Nope', "Pagi\0nation"] as $name) {
            Assert::same(500, $this->ask('ui/add', ['name' => $name])['status'], $name);
        }
    }

    // ---------------------------------------------------------------------------------------- migrations

    /** Two "Run migrations" at once: each migration runs once, and both answer without an error */
    /** As it is typed on a disk where the case doesn't count (macOS, Windows): that is the same file, not a second one */
    private function exportByAnotherCase(): void
    {
        $typed = $this->dir . '/ui/Components/counter.lyn';
        if (!is_file($typed)) {
            return; // the case counts here
        }
        $this->ask('overview');
        Assert::same([$this->ns . '\\Ui\\Components\\Counter'], UiKit::export($typed, null, [], $this->project)['components']);
    }

    private function migratingTwiceAtOnce(): void
    {
        $this->file('app.sqlite', '');
        $this->file('database/migrations/2026_01_01_000001_notes.php', "<?php return ['up' => static function () { usleep(400000); file_put_contents(" . var_export($this->dir . '/ran', true) . ", 'x', FILE_APPEND); \\Lyn\\Db\\Db::statement('CREATE TABLE notes (id INTEGER)'); }, 'down' => static function () { \\Lyn\\Db\\Db::statement('DROP TABLE notes'); }];\n");
        $this->file('migrate.php', '<?php require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; \Lyn\Autoloader::register();
            \Lyn\Db\Db::connect("sqlite:" . __DIR__ . "/app.sqlite");
            $m = new \Lyn\Db\Migrator(__DIR__ . "/database/migrations");
            echo json_encode($argv[1] === "up" ? $m->migrate() : $m->rollback());');
        foreach (['up', 'down'] as $direction) {
            $runs = [];
            foreach ([1, 2] as $_) {
                $process = proc_open([Assert::php(), $this->dir . '/migrate.php', $direction], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
                $runs[] = [$process, $pipes[1]];
            }
            $said = [];
            foreach ($runs as [$process, $pipe]) {
                $said[] = stream_get_contents($pipe);
                Assert::same(0, proc_close($process), implode(' | ', $said));
            }
            sort($said);
            Assert::same(['["2026_01_01_000001_notes.php"]', '[]'], $said, $direction);
        }
        Assert::same('x', file_get_contents($this->dir . '/ran'), 'it ran once');
        // A container whose disk can't be written, with its database elsewhere: no lock, and it migrates all the same
        Assert::same(['["2026_01_01_000001_notes.php"]', 0], Os::run([Assert::php(), $this->dir . '/migrate.php', 'up'], Os::temp($this->dir . '/not there')));
    }

    private function readOnlyProject(): void
    {
        if (Os::WINDOWS || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            return; // root writes anywhere, and on Windows a mode closes no folder
        }
        $this->project->refresh();
        foreach (['ui/components', 'ui/pages', 'ui', ''] as $dir) {
            chmod($this->dir . '/' . $dir, 0555);
        }
        foreach (['ui/add' => ['name' => 'Pagination'], 'ui/crud' => ['model' => 'Task']] as $action => $body) {
            $answer = $this->ask($action, $body);
            Assert::same(500, $answer['status'], $action);
            Assert::contains('Cannot write ' . $this->dir . '/ui/', $answer['error']);
        }
        Assert::same(200, $this->ask('overview')['status']);
        Assert::same(200, $this->ask('diagnostics')['status']);
    }

    private function aCacheThatFails(): void
    {
        Cache::useStore(new class implements \Lyn\Cache\Store, \Lyn\Cache\Listing {
            public function get(string $key): ?string { return null; }
            public function put(string $key, string $value, ?int $seconds): void {}
            public function forget(string $key): void {}
            public function flush(): void {}
            public function increment(string $key, int $by, ?int $seconds): int { return $by; }
            public function entries(int $limit): array { throw new \RuntimeException('Connection refused by "redis" ☕'); }
        });
        $answer = $this->ask('cache');
        Assert::same([200, true, [], 'Connection refused by "redis" ☕'], [$answer['status'], $answer['listed'], $answer['entries'], $answer['error']], 'the page says why it is empty');
    }

    /** A page of another site can't use what Studio may do, whichever way it asks. */
    private function callsFromOtherSites(): void
    {
        $ask = function (string $method, string $action, array $headers): int {
            return $this->studio->handle(new Request($method, '/_lyn/studio/api/' . $action, ['file' => 'x.lyn', 'demo' => 'y.lyn'], $headers + ['host' => 'localhost:8080'], '{}', [], '127.0.0.1'))->status;
        };
        $call = ['x-lyn-studio' => '1'];
        foreach (['cache/flush' => 'POST', 'db/query' => 'POST', 'env/reveal' => 'POST', 'ui/remote' => 'GET', 'ui/remote/preview' => 'GET'] as $action => $method) {
            foreach ([[], ['x-lyn-studio' => '0'], $call + ['sec-fetch-site' => 'cross-site'], $call + ['sec-fetch-site' => 'same-site'], $call + ['origin' => 'https://evil.example'], $call + ['origin' => 'http://localhost:3000']] as $headers) {
                Assert::same(403, $ask($method, $action, $headers), "{$action} " . json_encode($headers));
            }
        }
        foreach (['cache/flush', 'db/query', 'queue/work', 'ui/install', 'migrations/run'] as $action) {
            Assert::same(405, $ask('GET', $action, $call), "{$action} is no link");
        }
        foreach ([[], ['sec-fetch-site' => 'none'], ['sec-fetch-site' => 'same-site'], ['sec-fetch-site' => 'cross-site'], ['sec-fetch-site' => 'same-origin', 'origin' => 'https://evil.example']] as $headers) {
            Assert::same(403, $ask('GET', 'ui/remote/demo', $headers), 'a demo runs only inside Studio: ' . json_encode($headers));
        }
        foreach (['cross-site' => 403, 'nonsense' => 403, 'same-site' => 200, 'same-origin' => 200, 'none' => 200, 'NONE' => 200] as $site => $status) {
            Assert::same($status, $this->studio->handle(new Request('GET', '/_lyn/studio', [], ['host' => 'localhost', 'sec-fetch-site' => $site], '', [], '127.0.0.1'))->status, "the page, {$site}");
        }
        Assert::same(200, $ask('POST', 'cache/flush', $call + ['sec-fetch-site' => 'same-origin', 'origin' => 'http://localhost:8080']));
    }
}

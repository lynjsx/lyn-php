<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Db\Model;
use Lyn\Db\Relation;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Live\Live;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Comprehensive coverage for src/Db/*: Query (joins, null where, pluck with key, upsert dialects
 * including MySQL & SQLSRV & SQLite DO NOTHING, Live read/write tracking), Model (pluralize -es,
 * firstOrCreate/updateOrCreate unique race recovery, delete/forceDelete/restore/refresh edge cases,
 * casts, relationLoaded), ModelQuery (select, distinct, orWhere, whereNotIn, whereNull/NotNull,
 * latest/oldest, firstOrFail, findOrFail, exists, value, pluck, update, delete/softDelete, forceDelete),
 * Relation (empty eager load, unsaved attach, empty detach, nested with, invalid pivot op),
 * Schema (pgsql/mysql/sqlsrv tables & columns), Table (float/default dialects, invalid FK action),
 * Db (PDO connect, auto-mkdir, afterCommit, transaction retries & deadlock detection, query log cap),
 * and Migrator (object migration, invalid migration, missing dir).
 */
final class DbAndOrmCoverageTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $this->testDbCoreAndTransactions();
            $this->testQueryAndDialects();
            $this->testSchemaAndTableDialects();
            $this->testMigratorEdgeCases();
            $this->testModelModelQueryAndRelations();
        } finally {
            Db::reset();
            Live::reset();
            foreach ($this->dirs as $d) {
                self::rmdir($d);
            }
        }
    }

    private function testDbCoreAndTransactions(): void
    {
        Db::reset();

        // Missing connection throws
        Assert::throws(static fn () => Db::pdo('nope'), "Database connection 'nope' is not configured");

        // File-based SQLite auto-creates parent directory
        $dir = $this->tempDir();
        $dbFile = "{$dir}/nested/sub/app.sqlite";
        Db::connect("sqlite:{$dbFile}");
        Assert::true(is_dir(dirname($dbFile)));

        // Direct PDO connect + Db::insert() + Db::isLogging() + Db::disconnect()
        $rawPdo = new PDO('sqlite::memory:');
        Db::connect($rawPdo, name: 'mem');
        Db::statement('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)', [], 'mem');
        $newId = Db::insert('INSERT INTO items (name) VALUES (?)', ['alpha'], 'mem');
        Assert::same('1', $newId);

        // Query log cap (> 500 entries hits array_shift)
        Db::enableQueryLog();
        Assert::true(Db::isQueryLogEnabled());
        for ($i = 0; $i < 505; $i++) {
            Db::select('SELECT 1', [], 'mem');
        }
        Assert::same(500, count(Db::queryLog()));
        Db::enableQueryLog(false);
        Assert::true(!Db::isQueryLogEnabled());

        // afterCommit outside transaction runs immediately; inside transaction defers until outermost commit
        $events = [];
        Assert::same(0, Db::transactionLevel('mem'));
        Db::afterCommit(static function () use (&$events): void {
            $events[] = 'immediate';
        }, 'mem');
        Assert::same(['immediate'], $events);

        Db::transaction(static function () use (&$events): void {
            Assert::same(1, Db::transactionLevel('mem'));
            Db::afterCommit(static function () use (&$events): void {
                $events[] = 'outer';
            }, 'mem');
            Db::transaction(static function () use (&$events): void {
                Assert::same(2, Db::transactionLevel('mem'));
                Db::afterCommit(static function () use (&$events): void {
                    $events[] = 'inner';
                }, 'mem');
            }, 'mem');
            Assert::same(['immediate'], $events);
        }, 'mem');
        Assert::same(['immediate', 'outer', 'inner'], $events);

        // afterCommit throwing propagates first error after running remaining callbacks
        Assert::throws(static function (): void {
            Db::transaction(static function (): void {
                Db::afterCommit(static function (): void {
                    throw new \RuntimeException('cb-fail');
                }, 'mem');
            }, 'mem');
        }, 'cb-fail');

        // Transaction retry on transient deadlock PDOException (using FakeDriverPdo with mysql/sqlite)
        $fake = new FakeDriverPdo('sqlite');
        Db::connect($fake, name: 'retry_conn');
        $attempts = 0;
        $res = Db::transaction(static function () use (&$attempts): string {
            $attempts++;
            if ($attempts === 1) {
                $e = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found');
                throw $e;
            }
            return 'ok-after-retry';
        }, 'retry_conn', attempts: 3);
        Assert::same('ok-after-retry', $res);
        Assert::same(2, $attempts);

        // Non-PDOException is not retried
        $nonPdoAttempts = 0;
        Assert::throws(static function () use (&$nonPdoAttempts): void {
            Db::transaction(static function () use (&$nonPdoAttempts): void {
                $nonPdoAttempts++;
                throw new \RuntimeException('fatal-app-error');
            }, 'retry_conn', attempts: 3);
        }, 'fatal-app-error');
        Assert::same(1, $nonPdoAttempts);

        // MariaDB 1020 errorInfo retry detection via transaction()
        $mAttempts = 0;
        $mRes = Db::transaction(static function () use (&$mAttempts): string {
            $mAttempts++;
            if ($mAttempts === 1) {
                $mariaEx = new PDOException('Record has changed since last read');
                $mariaEx->errorInfo = ['HY000', 1020, 'Record has changed since last read'];
                throw $mariaEx;
            }
            return 'maria-ok';
        }, 'retry_conn', attempts: 2);
        Assert::same('maria-ok', $mRes);
        Assert::same(2, $mAttempts);

        // A deadlock in a nested transaction: MySQL takes back the whole one, so its savepoint is gone. The error of that
        // doesn't take the place of the deadlock's, and all of it is tried again
        $before = Db::table('items', 'mem')->pluck('name');
        $tries = 0;
        Assert::same('second', Db::transaction(static function () use (&$tries): string {
            $tries++;
            Db::table('items', 'mem')->insert(['name' => "try {$tries}"]);
            return Db::transaction(static function () use ($tries): string {
                if ($tries === 1) {
                    Db::pdo('mem')->exec('ROLLBACK');
                    throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found');
                }
                return 'second';
            }, 'mem');
        }, 'mem'));
        Assert::same([...$before, 'try 2'], Db::table('items', 'mem')->pluck('name'));
        // The connection is lost: the first error is told, not that there is nothing to roll back
        $lost = new class ('mysql') extends FakeDriverPdo {
            public function rollBack(): bool
            {
                throw new PDOException('MySQL server has gone away (rollback)');
            }

            public function inTransaction(): bool
            {
                return true;
            }
        };
        Db::connect($lost, name: 'lost');
        Assert::throws(static fn () => Db::transaction(static fn () => throw new PDOException('Lost connection during query'), 'lost'), 'Lost connection during query');
        Assert::same(0, Db::transactionLevel('lost'), 'and a transaction can begin again');

        // Non-SQLite transaction begin/commit/rollback via FakeDriverPdo('pgsql')
        $pgFake = new FakeDriverPdo('pgsql');
        Db::connect($pgFake, name: 'pg_tx');
        Assert::same('done', Db::transaction(static fn (): string => 'done', 'pg_tx'));
        Assert::throws(static function (): void {
            Db::transaction(static function (): void {
                throw new \RuntimeException('rollback-pg');
            }, 'pg_tx');
        }, 'rollback-pg');

        Db::disconnect('mem');
        Assert::true(!Db::hasConnection('mem'));
    }

    private function testQueryAndDialects(): void
    {
        Db::reset();
        Live::reset();
        Db::connect('sqlite::memory:');
        Schema::create('authors', static function (Table $t): void {
            $t->id();
            $t->string('name');
        });
        Schema::create('books', static function (Table $t): void {
            $t->id();
            $t->integer('author_id')->nullable();
            $t->string('code')->unique();
            $t->string('title');
            $t->integer('views')->default(0);
        });
        $a1 = Db::table('authors')->insertGetId(['name' => 'Ada']);
        Db::table('books')->insert(['author_id' => $a1, 'code' => 'B1', 'title' => 'Notes', 'views' => 5]);
        Db::table('books')->insert(['author_id' => null, 'code' => 'B2', 'title' => 'Orphan', 'views' => 2]);

        // where null/not null via '=' and '!='
        Assert::same(1, Db::table('books')->where('author_id', '=', null)->count());
        Assert::same(1, Db::table('books')->where('author_id', '!=', null)->count());

        // joins & leftJoin & validation errors
        $joined = Db::table('books')
            ->select('books.title', 'authors.name')
            ->leftJoin('authors', 'books.author_id', '=', 'authors.id')
            ->orderBy('books.id', 'ASC')
            ->get();
        Assert::same('Ada', $joined[0]['name']);
        Assert::same(null, $joined[1]['name']);

        Assert::throws(static fn () => Db::table('books')->join('authors', 'books.author_id', 'BAD', 'authors.id'), 'Unsupported join operator');
        Assert::throws(static fn () => Db::table('books')->join('authors', 'books.author_id', '=', 'authors.id', 'WEIRD'), 'Unsupported join type');
        Assert::throws(static fn () => Db::table('books')->orderBy('id', 'SIDEWAYS'), 'Order direction must be ASC or DESC');
        Assert::throws(static fn () => Db::table('books')->limit(-1), 'Limit must be non-negative');
        Assert::throws(static fn () => Db::table('books')->offset(-1), 'Offset must be non-negative');

        // value() returning null when empty; pluck() with dotted keyColumn
        Assert::same(null, Db::table('books')->where('code', 'MISSING')->value('title'));
        $plucked = Db::table('books')->pluck('books.title', 'books.code');
        Assert::same(['B1' => 'Notes', 'B2' => 'Orphan'], $plucked);

        // insert/update empty arrays & invalid insert row & empty upsert validation
        Assert::same(0, Db::table('books')->insert([]));
        Assert::throws(static fn () => Db::table('books')->insert([[]]), 'non-empty associative array');
        Assert::same(0, Db::table('books')->where('code', 'B1')->update([]));
        Assert::throws(static fn () => Db::table('books')->upsert([], ['code']), 'Upsert requires non-empty');

        // SQLite upsert with updateColumns=[] -> ON CONFLICT ... DO NOTHING
        Db::table('books')->upsert(['code' => 'B1', 'title' => 'Ignored'], ['code'], []);
        Assert::same('Notes', Db::table('books')->where('code', 'B1')->value('title'));

        // Live tracking on reads, inserts, insertGetId, update, increment, delete
        Live::watch('books');
        [$val, $tracked] = Live::trackReads(static function (): int {
            Db::table('books')->where('code', 'B1')->get();
            return Db::table('books')->where('code', 'B1')->count('id');
        });
        Assert::same(1, $val);
        Assert::true($tracked !== []);

        Db::table('books')->insert(['code' => 'B3', 'title' => 'Live1', 'views' => 0]);
        Db::table('books')->insertGetId(['code' => 'B4', 'title' => 'Live2', 'views' => 0]);
        Db::table('books')->where('code', 'B3')->update(['title' => 'Live1b']);
        Db::table('books')->where('code', 'B3')->increment('views', 3);
        Db::table('books')->where('code', 'B4')->delete();

        // MySQL & SQLSRV dialects via FakeDriverPdo (upsert with update cols, upsert with empty update cols, sqlsrv OFFSET/FETCH without orderBy)
        $mysqlFake = new FakeDriverPdo('mysql');
        Db::connect($mysqlFake, name: 'my_fake');
        Db::table('books', 'my_fake')->upsert(['code' => 'M1', 'title' => 'My'], ['code'], ['title']);
        Db::table('books', 'my_fake')->upsert(['code' => 'M1', 'title' => 'My'], ['code'], []);
        Assert::contains('ON DUPLICATE KEY UPDATE', $mysqlFake->lastSql);

        $sqlsrvFake = new FakeDriverPdo('sqlsrv');
        Db::connect($sqlsrvFake, name: 'ms_fake');
        Db::table('books', 'ms_fake')->upsert(['code' => 'S1', 'title' => 'Ms'], ['code'], ['title']);
        Assert::contains('MERGE INTO', $sqlsrvFake->lastSql);
        $sqlsrvSelect = Db::table('books', 'ms_fake')->limit(10)->offset(5)->toSql();
        Assert::contains('ORDER BY (SELECT NULL)', $sqlsrvSelect[0]);
    }

    private function testSchemaAndTableDialects(): void
    {
        // Table::float(), invalid FK onDelete fallback to CASCADE, default null & string quoting, pgsql/sqlsrv column SQL
        foreach (['sqlite', 'mysql', 'pgsql', 'sqlsrv'] as $drv) {
            Db::connect(new FakeDriverPdo($drv), name: "tbl_{$drv}");
            $t = new Table('widgets', "tbl_{$drv}");
            $t->id();
            $t->float('ratio')->default(null);
            $t->string('tag')->default("o'reilly");
            $t->integer('owner_id');
            $t->foreign('owner_id', 'users', 'id', 'INVALID_ACTION');
            // Also hit unknown type fallback to TEXT / NVARCHAR(MAX) via reflection
            $addRef = new \ReflectionMethod(Table::class, 'add');
            $addRef->invoke($t, 'blob_extra', 'exotic_type');
            $sqls = $t->toSql();
            Assert::true(count($sqls) >= 1);
            Assert::contains('CASCADE', $sqls[0]);
        }

        // Schema::tables() & Schema::columns() across pgsql, mysql, sqlsrv using FakeDriverPdo canned rows
        $pg = new FakeDriverPdo('pgsql');
        $pg->nextRows = [['tablename' => 'users']];
        Db::connect($pg, name: 'sch_pg');
        Assert::same(['users'], Schema::tables('sch_pg'));
        $pg->nextRows = [['column_name' => 'id', 'data_type' => 'integer', 'is_nullable' => 'NO', 'column_default' => null, 'is_pk' => 1]];
        $pgCols = Schema::columns('users', 'sch_pg');
        Assert::same(['id', true], [$pgCols[0]['name'], $pgCols[0]['pk']]);

        $my = new FakeDriverPdo('mysql');
        $my->nextRows = [['Tables_in_app' => 'orders']];
        Db::connect($my, name: 'sch_my');
        Assert::same(['orders'], Schema::tables('sch_my'));
        $my->nextRows = [['Field' => 'id', 'Type' => 'bigint', 'Null' => 'NO', 'Default' => null, 'Key' => 'PRI', 'Column_name' => 'id']];
        $myCols = Schema::columns('orders', 'sch_my');
        Assert::same(true, $myCols[0]['pk']);

        $ms = new FakeDriverPdo('sqlsrv');
        $ms->nextRows = [['TABLE_NAME' => 'invoices']];
        Db::connect($ms, name: 'sch_ms');
        Assert::same(['invoices'], Schema::tables('sch_ms'));
        $ms->nextRows = [['COLUMN_NAME' => 'id', 'DATA_TYPE' => 'int', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => null, 'IS_PK' => 1]];
        $msCols = Schema::columns('invoices', 'sch_ms');
        Assert::same(['id', true], [$msCols[0]['name'], $msCols[0]['pk']]);
        $this->testSqlServerPrimaryKeys();

        $unk = new FakeDriverPdo('unknown_drv');
        Db::connect($unk, name: 'sch_unk');
        Assert::same([], Schema::tables('sch_unk'));
    }

    /**
     * No SQL Server runs in these tests. The statement is plain enough for SQLite, so it runs there for real on
     * stand-ins of the catalog views it reads (their names and columns are those in Microsoft's documentation).
     */
    private function testSqlServerPrimaryKeys(): void
    {
        $db = SqlServerStandIn::open();
        $db->table('orders', ['tenant', 'title', 'nr'], ['nr', 'tenant'], unique: ['title']);
        $db->table('logs', ['id', 'text'], []);
        Db::connect($db, name: 'sch_ms_keys');
        $keys = static fn (string $table): array => array_column(Schema::columns($table, 'sch_ms_keys'), 'pk', 'name');
        Assert::same(['tenant' => true, 'title' => false, 'nr' => true], $keys('orders'), 'a composite key');
        Assert::same(['id' => false, 'text' => false], $keys('logs'), 'no key');
    }

    private function testMigratorEdgeCases(): void
    {
        Db::reset();
        Db::connect('sqlite::memory:');

        // Non-existent directory -> empty status & migrate
        $missingDir = $this->tempDir() . '/does-not-exist';
        $mMissing = new Migrator($missingDir);
        Assert::same([], $mMissing->status());
        Assert::same([], $mMissing->migrate());

        // Object-returning migration with up()/down()
        $migDir = $this->tempDir();
        file_put_contents("{$migDir}/2026_01_01_000001_obj_mig.php", <<<'PHP'
            <?php
            return new class {
                public function up(): void {
                    \Lyn\Db\Db::statement('CREATE TABLE obj_migs (id INTEGER PRIMARY KEY)');
                }
                public function down(): void {
                    \Lyn\Db\Db::statement('DROP TABLE IF EXISTS obj_migs');
                }
            };
            PHP);
        $migrator = new Migrator($migDir);
        Assert::same(['2026_01_01_000001_obj_mig.php'], $migrator->migrate());
        Assert::true(Schema::hasTable('obj_migs'));
        Assert::same(['2026_01_01_000001_obj_mig.php'], $migrator->rollback());

        // Invalid migration returning string
        $badDir = $this->tempDir();
        file_put_contents("{$badDir}/2026_01_01_000001_bad.php", "<?php return 'not-valid';\n");
        Assert::throws(static fn () => (new Migrator($badDir))->migrate(), 'must return an array');

        // The message of one that fails names its file, whichever way it runs
        foreach ([
            '2026_01_01_000001_a.sql' => ['CREATE TABLE a (id INTEGER', ''],
            '2026_01_01_000002_b.php' => ["<?php return ['up' => static fn () => throw new \\LogicException('not today')];", 'not today'],
            '2026_01_01_000003_c.php' => ['<?php return [;', ''],
        ] as $file => [$source, $reason]) {
            $dir = $this->tempDir();
            file_put_contents("{$dir}/{$file}", $source);
            Assert::throws(static fn () => (new Migrator($dir))->migrate(), "{$file} failed: {$reason}");
        }
        $dir = $this->tempDir();
        file_put_contents("{$dir}/2026_01_01_000004_d.php", "<?php return ['up' => static fn () => null, 'down' => static fn () => throw new \\LogicException('stays')];");
        (new Migrator($dir))->migrate();
        Assert::throws(static fn () => (new Migrator($dir))->rollback(), 'Migration 2026_01_01_000004_d.php could not be rolled back: stays');
        Db::table('_lyn_migrations')->where('migration', '2026_01_01_000004_d.php')->delete();

        // Invalid filename guard via ReflectionMethod
        $loadRef = new \ReflectionMethod(Migrator::class, 'safePath');
        Assert::throws(static fn () => $loadRef->invoke($migrator, '../evil'), 'Invalid migration filename');
    }

    private function testModelModelQueryAndRelations(): void
    {
        Db::reset();
        Db::connect('sqlite::memory:');

        Schema::create('cov_boxes', static function (Table $t): void {
            $t->id();
            $t->string('code')->unique();
            $t->string('label')->nullable();
            $t->integer('qty')->default(0);
            $t->float('weight')->default(0.0);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('cov_hard_items', static function (Table $t): void {
            $t->id();
            $t->integer('box_id')->nullable();
            $t->string('name');
        });
        Schema::create('cov_tags', static function (Table $t): void {
            $t->id();
            $t->string('slug');
        });
        Schema::create('cov_box_tag', static function (Table $t): void {
            $t->integer('box_id');
            $t->integer('tag_id');
        });

        // Pluralize ending in 'x' -> 'es'
        Assert::same('cov_boxes', CovBox::tableName());

        // Casts (int, float, string, bool) & Model::where (2-arg & 3-arg) & Model::all()
        $b1 = CovBox::create(['code' => 'X1', 'label' => 123, 'qty' => '7', 'weight' => '2.5', 'active' => 1]);
        $b2 = CovBox::create(['code' => 'X2', 'label' => null, 'qty' => '3', 'weight' => '1.25', 'active' => 0]);
        Assert::same(7, $b1->qty);
        Assert::same(2.5, $b1->weight);
        Assert::same('123', $b1->label);
        Assert::same(2, count(CovBox::all()));
        Assert::same(1, count(CovBox::where('code', 'X1')->get()));
        Assert::same(1, count(CovBox::where('qty', '>', 5)->get()));

        // Model::firstOrCreate & updateOrCreate normal + unique-violation race recovery paths
        $got = CovBox::firstOrCreate(['code' => 'X3'], ['label' => 'Created', 'qty' => 1, 'weight' => 1.0, 'active' => 1]);
        Assert::same('X3', $got->code);
        $uniqRef = new \ReflectionMethod(Model::class, 'isUniqueViolation');
        Assert::true($uniqRef->invoke(null, new PDOException('SQLSTATE[23000]: UNIQUE constraint failed')));

        // Use CovRaceBox to hit exact winner !== null paths in firstOrCreate and updateOrCreate
        CovRaceBox::$missOnce = true;
        $won1 = CovRaceBox::firstOrCreate(['code' => 'X1'], ['label' => 'race']);
        Assert::same('X1', $won1->code);

        CovRaceBox::$missOnce = true;
        $won2 = CovRaceBox::updateOrCreate(['code' => 'X1'], ['qty' => 8]);
        Assert::same(8, $won2->qty);

        // ModelQuery methods: select, distinct, orWhere (2 & 3 arg), whereNotIn, whereNull, whereNotNull, latest, oldest, firstOrFail, findOrFail, exists, value, pluck, update, delete (soft), forceDelete
        $mq = CovBox::query()
            ->select('id', 'code', 'label', 'qty')
            ->distinct()
            ->where('qty', '>', 0)
            ->orWhere('code', 'X2')
            ->orWhere('qty', '>=', 1)
            ->whereNotIn('code', ['NOPE'])
            ->whereNotNull('code')
            ->latest('id')
            ->oldest('qty');
        Assert::true($mq->exists());
        Assert::same(1, CovBox::query()->whereNull('label')->count());
        Assert::true(is_string(CovBox::query()->where('code', 'X1')->value('code')));
        Assert::true(count(CovBox::query()->pluck('code', 'id')) >= 2);

        $foundFail = CovBox::query()->where('code', 'X1')->firstOrFail();
        Assert::same('X1', $foundFail->code);
        Assert::throws(static fn () => CovBox::query()->where('code', 'MISSING')->firstOrFail(), 'not found');
        $byId = CovBox::query()->findOrFail($b1->id);
        Assert::same($b1->id, $byId->id);

        // Bulk update, soft delete via ModelQuery::delete(), forceDelete via ModelQuery::forceDelete()
        Assert::same(1, CovBox::query()->where('code', 'X3')->update(['qty' => 11]));
        Assert::same(1, CovBox::query()->where('code', 'X3')->delete());
        Assert::same(1, CovBox::query()->withTrashed()->where('code', 'X3')->forceDelete());

        // Model lifecycle edge cases: unsaved delete/forceDelete/restore/refresh, updating without PK, hard delete, relationLoaded, toArray with null/scalar relation
        $unsaved = new CovBox(['code' => 'UNSAVED']);
        Assert::same(false, $unsaved->delete());
        Assert::same(false, $unsaved->forceDelete());
        Assert::same(false, $unsaved->restore());
        Assert::same($unsaved, $unsaved->refresh());
        Assert::same(false, $unsaved->relationLoaded('items'));

        // Unsaved update without primary key
        $noPk = new CovBox(['code' => 'NOPK']);
        $existsRef = new \ReflectionProperty(Model::class, 'exists');
        $existsRef->setValue($noPk, true);
        Assert::throws(static fn () => $noPk->save(), 'Cannot update model without primary key value');

        // Hard delete on non-soft-deleting model + soft-delete restore on non-soft-deleting model returns false
        $hi = CovHardItem::create(['box_id' => $b1->id, 'name' => 'Hammer']);
        Assert::same(false, $hi->restore());
        Assert::same(true, $hi->delete());

        // Restore on existing soft-deletable model returns true
        Assert::same(true, $b1->restore());

        // Model::toArray() with hidden field + loaded scalar/null relation
        $b1->setRelation('meta_rel', null);
        $arr = $b1->toArray();
        Assert::same(null, $arr['meta_rel']);

        // Relation edge cases: empty eager load, unsaved parent getResults/attach, non-pivot attach throws, empty detach, invalid relation method return type
        Assert::same([], $unsaved->items()->getResults());
        Assert::same([], $unsaved->tags()->getResults());
        Assert::throws(static fn () => $unsaved->tags()->attach(1), 'Cannot attach pivot rows on an unsaved model');
        Assert::throws(static fn () => $b1->items()->attach(1), 'only available on belongsToMany');
        Assert::same(0, $b1->tags()->detach([]));

        // Eager load on empty parent list & nested with() & belongsToMany with zero matches
        $emptyList = CovBox::query()->where('code', 'NO_SUCH')->with('items', 'tags')->get();
        Assert::same([], $emptyList);
        $withNested = CovBox::query()->where('code', 'X2')->with('items.box', 'tags')->get();
        Assert::same([], $withNested[0]->items);
        Assert::same([], $withNested[0]->tags);

        // Invalid relation method returning non-Relation
        Assert::throws(static fn () => CovBox::query()->with('notARelation')->get(), 'must declare a Lyn\\Db\\Relation return type');

        // Also test ModelQuery::delete() on hard-deleting model
        CovHardItem::create(['box_id' => $b1->id, 'name' => 'Wrench']);
        Assert::same(1, CovHardItem::query()->where('name', 'Wrench')->delete());
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_dbcov_' . bin2hex(random_bytes(5));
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

final class CovBox extends Model
{
    protected static bool $softDeletes = true;
    protected static array $fillable = ['code', 'label', 'qty', 'weight', 'active'];
    protected static array $hidden = ['secret_col'];
    protected static array $casts = ['qty' => 'int', 'weight' => 'float', 'label' => 'string', 'active' => 'bool'];

    public function items(): Relation
    {
        return $this->hasMany(CovHardItem::class, 'box_id');
    }

    public function tags(): Relation
    {
        return $this->belongsToMany(CovTag::class, 'cov_box_tag', 'box_id', 'tag_id');
    }

    public function notARelation(): string
    {
        return 'nope';
    }
}

final class CovRaceBox extends Model
{
    protected static string $table = 'cov_boxes';
    protected static array $fillable = ['code', 'label', 'qty', 'weight', 'active'];
    protected static array $casts = ['qty' => 'int'];
    public static bool $missOnce = false;

    public static function query(): \Lyn\Db\ModelQuery
    {
        $q = parent::query();
        if (self::$missOnce) {
            self::$missOnce = false;
            // Make initial lookup miss so create() runs and hits SQLite UNIQUE constraint on 'code'
            return $q->where('id', -999999);
        }
        return $q;
    }
}

final class CovHardItem extends Model
{
    protected static string $table = 'cov_hard_items';
    protected static bool $timestamps = false;
    protected static array $fillable = ['box_id', 'name'];

    public function box(): Relation
    {
        return $this->belongsTo(CovBox::class, 'box_id');
    }
}

final class CovTag extends Model
{
    protected static string $table = 'cov_tags';
    protected static bool $timestamps = false;
    protected static array $fillable = ['slug'];
}

class FakeDriverPdo extends PDO
{
    public string $lastSql = '';
    /** @var list<array<string, mixed>> */
    public array $nextRows = [];
    private bool $inTx = false;

    public function __construct(private string $driverName)
    {
        parent::__construct('sqlite::memory:');
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_DRIVER_NAME) {
            return $this->driverName;
        }
        return parent::getAttribute($attribute);
    }

    public function beginTransaction(): bool
    {
        $this->inTx = true;
        return true;
    }

    public function commit(): bool
    {
        $this->inTx = false;
        return true;
    }

    public function rollBack(): bool
    {
        $this->inTx = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->lastSql = $query;
        return new FakeDriverStmt($this->nextRows);
    }
}

final class FakeDriverStmt extends PDOStatement
{
    /** @param list<array<string, mixed>> $rows */
    public function __construct(private array $rows = []) {}

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }

    public function rowCount(): int
    {
        return 1;
    }
}

/** SQLite that says it is SQL Server, with the catalog views that Schema::columns() reads. */
final class SqlServerStandIn extends PDO
{
    private int $objects = 0;

    public static function open(): self
    {
        $db = new self('sqlite::memory:');
        foreach (['INFORMATION_SCHEMA', 'sys'] as $schema) {
            $db->exec("ATTACH DATABASE ':memory:' AS {$schema}");
        }
        $db->exec('CREATE TABLE INFORMATION_SCHEMA.COLUMNS (TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_DEFAULT, IS_NULLABLE, DATA_TYPE);
            CREATE TABLE sys.schemas (name, schema_id);
            CREATE TABLE sys.tables (name, object_id, schema_id);
            CREATE TABLE sys.columns (object_id, name, column_id);
            CREATE TABLE sys.indexes (object_id, name, index_id, is_unique, is_primary_key INTEGER);
            CREATE TABLE sys.index_columns (object_id, index_id, index_column_id, column_id, is_included_column);
            INSERT INTO sys.schemas VALUES (\'dbo\', 1)');
        return $db;
    }

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'sqlsrv' : parent::getAttribute($attribute);
    }

    /**
     * @param list<string> $columns
     * @param list<string> $key the primary key's columns, in its order
     * @param list<string> $unique a unique index's columns
     */
    public function table(string $name, array $columns, array $key, array $unique = []): void
    {
        $id = ++$this->objects;
        $this->prepare('INSERT INTO sys.tables VALUES (?, ?, 1)')->execute([$name, $id]);
        foreach ($columns as $i => $column) {
            $this->prepare("INSERT INTO INFORMATION_SCHEMA.COLUMNS VALUES ('dbo', ?, ?, ?, NULL, 'NO', 'nvarchar')")->execute([$name, $column, $i + 1]);
            $this->prepare('INSERT INTO sys.columns VALUES (?, ?, ?)')->execute([$id, $column, $i + 1]);
        }
        foreach ([1 => $key, 2 => $unique] as $index => $of) {
            if ($of !== []) {
                $this->prepare('INSERT INTO sys.indexes VALUES (?, ?, ?, 1, ?)')->execute([$id, "index{$index}", $index, $index === 1 ? 1 : 0]);
            }
            foreach ($of as $i => $column) {
                $this->prepare('INSERT INTO sys.index_columns VALUES (?, ?, ?, ?, 0)')->execute([$id, $index, $i + 1, array_search($column, $columns, true) + 1]);
            }
        }
    }
}

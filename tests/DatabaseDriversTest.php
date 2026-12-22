<?php

declare(strict_types=1);

namespace Lyn\Tests;

require_once __DIR__ . '/TestDb.php';

use Closure;
use DateTimeImmutable;
use LogicException;
use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Db\Model;
use Lyn\Db\Relation;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Live\Live;
use Lyn\Live\TransportInterface;
use Lyn\Queue\Job;
use Lyn\Queue\Queue;
use Lyn\Schedule\Schedule;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Db, Model, Queue, Live and Schedule against a real PostgreSQL or MySQL/MariaDB server: the DDL, dialects,
 * savepoints, locks and error codes that SQLite and a fake PDO can't check. Skipped unless LYN_TEST_DB_DSN is
 * set (see tests/TestDb.php):
 *
 *     LYN_TEST_DB_DSN='pgsql:host=127.0.0.1;port=5432;dbname=lyn_test' LYN_TEST_DB_USER=postgres \
 *         LYN_TEST_DB_PASSWORD=secret php tests/run.php DatabaseDrivers
 */
final class DatabaseDriversTest
{
    private string $driver = '';
    private string $dsn = '';

    public function run(): void
    {
        if (!TestDb::configured()) {
            echo "[SKIP] Lyn\\Tests\\DatabaseDriversTest: set LYN_TEST_DB_DSN (and LYN_TEST_DB_USER, LYN_TEST_DB_PASSWORD) to run it on PostgreSQL or MySQL\n";
            return;
        }
        echo '[INFO] DatabaseDriversTest on ' . TestDb::describe() . "\n";

        Db::reset();
        Queue::reset();
        Live::reset();
        Schedule::reset();
        try {
            $this->dsn = TestDb::open();
            $this->driver = Db::driver();
            Assert::true(in_array($this->driver, ['pgsql', 'mysql'], true), "a server driver, got {$this->driver}");

            $this->testSchemaDdl();
            $this->testPrimaryKeys();
            $this->testQueryBuilder();
            $this->testLockForUpdate();
            $this->testTransactionsAndSavepoints();
            $this->testAfterCommit();
            $this->testModels();
            $this->testMigrator();
            $this->testQueueBasics();
            $this->testQueueRetryAndDeadLetter();
            $this->testQueueUniqueKeys();
            $this->testQueueUniqueKeyRace();
            $this->testQueueOwnerLeaseAndProgress();
            $this->testQueueInTransaction();
            $this->testLive();
            $this->testLiveTransactions();
            $this->testLiveTablesCreatedInsideTransaction();
            $this->testSchedule();
            $this->testRolesAndGroups();
            $this->testStudio();
            $this->testStudioActivity();
            $this->testStudioConnections();
        } catch (Throwable $e) {
            // Say where: CI on a server is the only place some of these fail
            $line = $e->getFile() === __FILE__ ? $e->getLine() : null;
            foreach ($e->getTrace() as $frame) {
                if ($line === null && ($frame['file'] ?? '') === __FILE__) {
                    $line = $frame['line'] ?? null;
                }
            }
            throw new RuntimeException($e->getMessage() . ' [' . get_class($e) . ' at DatabaseDriversTest.php:' . ($line ?? '?') . ']', 0, $e);
        } finally {
            Live::reset();
            Queue::reset();
            Schedule::reset();
            Db::reset();
            TestDb::close();
        }
    }

    // ---- Schema ----

    private function testSchemaDdl(): void
    {
        $define = static function (Table $t): void {
            $t->id();
            $t->string('email', 191)->unique();
            $t->string('name', 100);
            $t->boolean('active')->default(true);
            $t->boolean('admin')->default(false);
            $t->boolean('legacy_flag')->default(1);
            $t->integer('score')->default(0);
            $t->float('ratio')->default(0.5);
            $t->string('role', 32)->default("it's");
            $t->text('bio')->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
            $t->index(['name', 'score']);
            $t->unique(['name', 'role'], 'dd_people_name_role_key');
        };
        Schema::create('dd_people', $define, ifNotExists: true);
        // Again: CREATE TABLE IF NOT EXISTS must cover the indexes too (MySQL 8 has no CREATE INDEX IF NOT EXISTS)
        Schema::create('dd_people', $define, ifNotExists: true);
        Assert::throws(static fn () => Schema::create('dd_people', $define), '', 'a strict CREATE of an existing table fails');

        Assert::true(Schema::hasTable('dd_people'), 'hasTable sees the table in the connection\'s own schema/database');
        Assert::true(in_array('dd_people', Schema::tables(), true), 'tables() lists it');
        $columns = array_column(Schema::columns('dd_people'), null, 'name');
        foreach (['id', 'email', 'active', 'admin', 'score', 'ratio', 'meta', 'created_at', 'updated_at'] as $col) {
            Assert::true(isset($columns[$col]), "columns() lists {$col}");
        }
        Assert::true($columns['bio']['nullable'], 'bio is nullable');
        Assert::same(false, $columns['email']['nullable'], 'email is NOT NULL');

        $indexes = $this->indexNames('dd_people');
        foreach (['dd_people_name_score_idx', 'dd_people_name_role_key'] as $idx) {
            Assert::true(in_array($idx, $indexes, true), "index {$idx} exists, got " . implode(', ', $indexes));
        }

        // Defaults: booleans, numbers, a quoted string, CURRENT_TIMESTAMP
        Db::table('dd_people')->insert(['email' => 'a@x.test', 'name' => 'Ann']);
        $row = Db::table('dd_people')->where('email', 'a@x.test')->first();
        Assert::true($row !== null);
        Assert::same(true, (bool) $row['active'], 'DEFAULT TRUE');
        Assert::same(false, (bool) $row['admin'], 'DEFAULT FALSE');
        Assert::same(true, (bool) $row['legacy_flag'], 'DEFAULT 1 on a boolean');
        Assert::same(0, (int) $row['score']);
        Assert::same(0.5, (float) $row['ratio']);
        Assert::same("it's", $row['role'], 'quoted string default');
        Assert::true($row['created_at'] !== null && $row['created_at'] !== '', 'DEFAULT CURRENT_TIMESTAMP');
        Assert::same(null, $row['updated_at']);

        // PHP booleans as values, both ways, in a boolean column
        Db::table('dd_people')->insert(['email' => 'b@x.test', 'name' => 'Ben', 'active' => false, 'admin' => true]);
        $ben = Db::table('dd_people')->where('email', 'b@x.test')->first();
        Assert::same(false, (bool) $ben['active'], 'false stored as false');
        Assert::same(true, (bool) $ben['admin'], 'true stored as true');
        Assert::same(1, Db::table('dd_people')->where('active', false)->count(), 'where(bool false)');
        Assert::same(1, Db::table('dd_people')->where('admin', true)->count(), 'where(bool true)');
        Db::table('dd_people')->where('email', 'b@x.test')->update(['active' => true]);
        Assert::same(2, Db::table('dd_people')->where('active', true)->count(), 'update to true');

        // JSON column round trip
        Db::table('dd_people')->where('email', 'a@x.test')->update(['meta' => json_encode(['k' => [1, 2]])]);
        Assert::same(['k' => [1, 2]], json_decode((string) Db::table('dd_people')->where('email', 'a@x.test')->value('meta'), true));

        // Unique constraints: column-level and a named composite
        $this->assertUniqueViolation(static fn () => Db::table('dd_people')->insert(['email' => 'a@x.test', 'name' => 'Other']), 'unique email');
        $this->assertUniqueViolation(static fn () => Db::table('dd_people')->insert(['email' => 'c@x.test', 'name' => 'Ann', 'role' => "it's"]), 'unique (name, role)');

        // Foreign key with ON DELETE CASCADE
        Schema::create('dd_notes', static function (Table $t): void {
            $t->id();
            $t->integer('person_id');
            $t->string('body');
            $t->foreign('person_id', 'dd_people', 'id', 'cascade');
        }, ifNotExists: true);
        $annId = (int) $row['id'];
        Db::table('dd_notes')->insert(['person_id' => $annId, 'body' => 'hi']);
        Db::table('dd_people')->where('id', $annId)->delete();
        Assert::same(0, Db::table('dd_notes')->count(), 'ON DELETE CASCADE');

        Schema::dropIfExists('dd_notes');
        Schema::dropIfExists('dd_notes');
        Assert::same(false, Schema::hasTable('dd_notes'), 'dropIfExists');
    }

    /** Which columns are the primary key: one, several, none, odd names, and for a user who may only read. */
    private function testPrimaryKeys(): void
    {
        $pgsql = $this->driver === 'pgsql';
        $q = static fn (string $name): string => $pgsql ? '"' . str_replace('"', '""', $name) . '"' : '`' . $name . '`';
        $tables = [
            // An INCLUDE column is in the key's index, but not in the key
            'dd_pk_one' => ['id BIGINT NOT NULL, title VARCHAR(50) NOT NULL, note VARCHAR(50), PRIMARY KEY (id)' . ($pgsql ? ' INCLUDE (title)' : ''), ['id']],
            // Key columns out of the table's order, with others between them, and a unique key that isn't it
            'dd_pk_two' => ['tenant VARCHAR(20) NOT NULL, title VARCHAR(50) NOT NULL UNIQUE, nr INT NOT NULL, PRIMARY KEY (nr, tenant)', ['tenant', 'nr']],
            'dd_pk_none' => ['id BIGINT NOT NULL UNIQUE, title VARCHAR(50)', []],
            "dd pk 'odd'" => [$q('first name') . ' VARCHAR(20) NOT NULL PRIMARY KEY, ' . $q('Select') . ' INT', ['first name']],
        ];
        $keys = static fn (string $table, string $connection = 'default'): array => array_column(array_filter(Schema::columns($table, $connection), static fn (array $c): bool => $c['pk']), 'name');
        foreach ($tables as $name => [$columns, $expected]) {
            Db::statement('CREATE TABLE ' . $q($name) . " ({$columns})");
        }
        // A table that refers to another: a foreign key is no primary key
        Db::statement('CREATE TABLE dd_pk_ref (one_id BIGINT NOT NULL, FOREIGN KEY (one_id) REFERENCES dd_pk_one (id))');
        $role = null;
        try {
            foreach ($tables as $name => [, $expected]) {
                Assert::same($expected, $keys($name), $name);
            }
            Assert::same([], $keys('dd_pk_ref'));
            Assert::same(['id', 'title', 'note'], array_column(Schema::columns('dd_pk_one'), 'name'), 'every column once, in order');
            if (!$pgsql) {
                return;
            }
            // information_schema's constraints are hidden from a user who may only read; the columns aren't
            $new = 'lyn_t_reader_' . bin2hex(random_bytes(4));
            $password = bin2hex(random_bytes(8));
            $schema = (string) Db::selectOne('SELECT current_schema() AS s')['s'];
            Db::statement("CREATE ROLE {$new} LOGIN PASSWORD '{$password}'");
            $role = $new;
            Db::statement("GRANT USAGE ON SCHEMA \"{$schema}\" TO {$role}");
            Db::statement("GRANT SELECT ON ALL TABLES IN SCHEMA \"{$schema}\" TO {$role}");
            Db::connect($this->dsn, $role, $password, name: 'reader');
            Assert::same([], Db::select('SELECT constraint_name FROM information_schema.table_constraints WHERE table_schema = current_schema()', [], 'reader'), 'what this user sees there');
            foreach ($tables as $name => [, $expected]) {
                Assert::same($expected, $keys($name, 'reader'), "{$name}, for a user who may only read");
            }
        } finally {
            Db::disconnect('reader');
            if ($role !== null) {
                Db::statement("DROP OWNED BY {$role}");
                Db::statement("DROP ROLE {$role}");
            }
            Db::statement('DROP TABLE dd_pk_ref');
            foreach (array_keys($tables) as $name) {
                Db::statement('DROP TABLE ' . $q($name));
            }
        }
    }

    // ---- Query builder ----

    private function testQueryBuilder(): void
    {
        Schema::create('dd_items', static function (Table $t): void {
            $t->id();
            $t->string('category', 32);
            $t->string('name', 64);
            $t->integer('price');
            $t->string('tag', 32)->nullable();
            $t->index('category');
        });
        $rows = [];
        foreach (['a' => 5, 'b' => 3, 'c' => 2] as $cat => $n) {
            for ($i = 1; $i <= $n; $i++) {
                $rows[] = ['category' => $cat, 'name' => "{$cat}{$i}", 'price' => $i * 10, 'tag' => $i === 1 ? 'first' : null];
            }
        }
        Assert::same(10, Db::table('dd_items')->insert($rows), 'multi-row insert');

        $id = Db::table('dd_items')->insertGetId(['category' => 'd', 'name' => 'd1', 'price' => 99]);
        Assert::true(ctype_digit($id) && (int) $id > 10, "insertGetId returns the new id, got '{$id}'");
        Assert::same('d1', Db::table('dd_items')->find((int) $id)['name'] ?? null, 'find(insertGetId)');

        // where / whereIn / OR group / NULL
        $q = Db::table('dd_items')
            ->where('category', 'a')
            ->where(static fn ($q) => $q->where('price', '>=', 40)->orWhere('tag', 'first'))
            ->orderBy('price', 'asc');
        Assert::same(['a1', 'a4', 'a5'], $q->pluck('name'), 'AND (x OR y)');
        Assert::same(3, $q->count(), 'count with an OR group');
        Assert::same(['b1', 'c1', 'c2'], Db::table('dd_items')->whereIn('category', ['b', 'c'])->where('price', '<=', 20)
            ->where(static fn ($q) => $q->whereNotNull('tag')->orWhere('category', 'c'))->orderBy('name')->pluck('name'));
        Assert::same(0, Db::table('dd_items')->whereIn('category', [])->count(), 'whereIn([])');
        Assert::same(11, Db::table('dd_items')->whereNotIn('category', [])->count(), 'whereNotIn([])');
        Assert::same(3, Db::table('dd_items')->whereNotNull('tag')->count());
        Assert::same(3, Db::table('dd_items')->where('tag', '!=', null)->count(), "where(col, '!=', null)");
        Assert::same(8, Db::table('dd_items')->whereNull('tag')->count());
        Assert::same(5, Db::table('dd_items')->where('name', 'LIKE', 'a%')->count(), 'LIKE');
        Assert::same(true, Db::table('dd_items')->where('category', 'd')->exists());
        Assert::same(99, (int) Db::table('dd_items')->where('category', 'd')->value('price'));

        // count() with DISTINCT and GROUP BY counts the rows the query returns
        Assert::same(4, Db::table('dd_items')->select('category')->distinct()->count(), 'count distinct');
        Assert::same(4, Db::table('dd_items')->distinct()->count('category'), 'count(column) distinct');
        Assert::same(4, Db::table('dd_items')->select('category')->groupBy('category')->count(), 'count with groupBy');
        Assert::same(4, Db::table('dd_items')->groupBy('category')->count(), 'count with groupBy and no select');
        Assert::same(3, Db::table('dd_items')->select('category')->groupBy('category')->where('price', '>=', 30)->count(), 'groupBy + where');
        $grouped = Db::table('dd_items')->select('category')->groupBy('category')->orderBy('category')->get();
        Assert::same(['a', 'b', 'c', 'd'], array_column($grouped, 'category'));

        // paginate, including a distinct one
        $page = Db::table('dd_items')->where('category', 'a')->orderBy('id')->paginate(2, 2);
        Assert::same(5, $page['total']);
        Assert::same(3, $page['lastPage']);
        Assert::same(['a3', 'a4'], array_column($page['items'], 'name'));
        Assert::true($page['hasMore']);
        $distinctPage = Db::table('dd_items')->select('category')->distinct()->orderBy('category')->paginate(3, 2);
        Assert::same(4, $distinctPage['total'], 'distinct paginate total');
        Assert::same(['d'], array_column($distinctPage['items'], 'category'));
        $last = Db::table('dd_items')->orderBy('id')->paginate(5, 99);
        Assert::same([], $last['items'], 'a page past the end is empty');

        // join, offset without limit is not portable, limit + offset is
        Schema::create('dd_categories', static function (Table $t): void {
            $t->string('code', 32)->unique();
            $t->string('label', 64);
        });
        Db::table('dd_categories')->insert([['code' => 'a', 'label' => 'Alpha'], ['code' => 'b', 'label' => 'Beta']]);
        $joined = Db::table('dd_items')->select('dd_items.name', 'dd_categories.label')
            ->join('dd_categories', 'dd_items.category', '=', 'dd_categories.code')
            ->where('dd_items.price', 10)->orderBy('dd_items.name')->get();
        Assert::same([['name' => 'a1', 'label' => 'Alpha'], ['name' => 'b1', 'label' => 'Beta']], $joined, 'join');
        $left = Db::table('dd_items')->leftJoin('dd_categories', 'dd_items.category', '=', 'dd_categories.code')
            ->whereNull('dd_categories.code')->count();
        Assert::same(3, $left, 'left join');
        Assert::same(['a2', 'a3'], Db::table('dd_items')->orderBy('id')->limit(2)->offset(1)->pluck('name'));

        // update / increment / decrement / delete report the rows they touched
        Assert::same(5, Db::table('dd_items')->where('category', 'a')->increment('price', 1));
        Assert::same(11, (int) Db::table('dd_items')->where('name', 'a1')->value('price'));
        Assert::same(1, Db::table('dd_items')->where('name', 'a1')->decrement('price', 2));
        Assert::same(9, (int) Db::table('dd_items')->where('name', 'a1')->value('price'));
        Assert::same(2, Db::table('dd_items')->where('category', 'c')->update(['tag' => 'cc']));
        Assert::same(1, Db::table('dd_items')->where('category', 'd')->delete());

        // upsert on a unique column, insert and update paths
        Db::table('dd_categories')->upsert(['code' => 'c', 'label' => 'Gamma'], ['code']);
        Db::table('dd_categories')->upsert(['code' => 'a', 'label' => 'ALPHA'], ['code']);
        Assert::same(['a' => 'ALPHA', 'b' => 'Beta', 'c' => 'Gamma'], Db::table('dd_categories')->orderBy('code')->pluck('label', 'code'));
        // No columns to update: insert if missing, else leave the row alone
        Db::table('dd_categories')->upsert(['code' => 'a', 'label' => 'ignored'], ['code'], []);
        Db::table('dd_categories')->upsert(['code' => 'e', 'label' => 'Epsilon'], ['code'], []);
        Assert::same(['a' => 'ALPHA', 'b' => 'Beta', 'c' => 'Gamma', 'e' => 'Epsilon'], Db::table('dd_categories')->orderBy('code')->pluck('label', 'code'));
    }

    private function testLockForUpdate(): void
    {
        $id = (int) Db::table('dd_items')->where('name', 'a2')->value('id');
        $otherId = (int) Db::table('dd_items')->where('name', 'b2')->value('id');
        TestDb::connectAlso($this->dsn, 'other');
        try {
            if ($this->driver === 'pgsql') {
                Db::statement("SET lock_timeout = '300ms'", [], 'other');
            } else {
                Db::statement('SET SESSION innodb_lock_wait_timeout = 1', [], 'other');
            }

            $seen = Db::transaction(function () use ($id, $otherId): int {
                $row = Db::table('dd_items')->where('id', $id)->lockForUpdate()->first();
                Assert::true($row !== null, 'lockForUpdate()->first() reads the row');
                // The other session can't take the same lock while this transaction holds it
                $this->assertThrowsPdo(static fn () => Db::table('dd_items', 'other')->where('id', $id)->lockForUpdate()->first(), 'a second FOR UPDATE waits and times out');
                // ...but can lock another row (by primary key: InnoDB locks every row a scan reads)
                Assert::true(Db::table('dd_items', 'other')->where('id', $otherId)->lockForUpdate()->first() !== null, 'another row is free');
                Db::table('dd_items')->where('id', $id)->update(['price' => (int) $row['price'] + 1000]);
                return (int) $row['price'];
            });
            // Released at COMMIT
            $after = Db::table('dd_items', 'other')->where('id', $id)->lockForUpdate()->first();
            Assert::same($seen + 1000, (int) ($after['price'] ?? 0), 'the lock is released and the update visible after commit');

            $shared = Db::transaction(static fn () => Db::table('dd_items')->where('id', $id)->sharedLock()->first());
            Assert::true($shared !== null, 'sharedLock() (FOR SHARE) runs');
        } finally {
            Db::disconnect('other');
        }
    }

    // ---- Transactions ----

    private function testTransactionsAndSavepoints(): void
    {
        Schema::create('dd_ledger', static function (Table $t): void {
            $t->id();
            $t->string('entry', 64)->unique();
        });
        $levels = [];
        Db::transaction(function () use (&$levels): void {
            $levels[] = Db::transactionLevel();
            Db::table('dd_ledger')->insert(['entry' => 'outer']);
            try {
                Db::transaction(function () use (&$levels): void {
                    $levels[] = Db::transactionLevel();
                    Db::table('dd_ledger')->insert(['entry' => 'inner-rolled-back']);
                    throw new RuntimeException('undo inner');
                });
            } catch (RuntimeException $e) {
                Assert::same('undo inner', $e->getMessage());
            }
            // A failed statement inside a savepoint: PostgreSQL marks the transaction aborted until ROLLBACK TO
            try {
                Db::transaction(static function (): void {
                    Db::table('dd_ledger')->insert(['entry' => 'outer']); // duplicate
                });
                Assert::true(false, 'the duplicate insert should have failed');
            } catch (PDOException $e) {
                Assert::true(in_array((string) $e->getCode(), ['23000', '23505'], true), 'unique violation: ' . $e->getMessage());
            }
            // ...and the outer transaction carries on
            Db::transaction(function () use (&$levels): void {
                $levels[] = Db::transactionLevel();
                Db::transaction(function () use (&$levels): void {
                    $levels[] = Db::transactionLevel();
                    Db::table('dd_ledger')->insert(['entry' => 'deep']);
                });
            });
            Db::table('dd_ledger')->insert(['entry' => 'after']);
        });
        Assert::same([1, 2, 2, 3], $levels, 'transactionLevel() inside nested transactions');
        Assert::same(0, Db::transactionLevel(), 'level 0 after commit');
        Assert::same(['after', 'deep', 'outer'], Db::table('dd_ledger')->orderBy('entry')->pluck('entry'), 'savepoint rollback kept the rest');

        // A whole rollback
        try {
            Db::transaction(static function (): void {
                Db::table('dd_ledger')->insert(['entry' => 'gone']);
                Db::transaction(static fn () => Db::table('dd_ledger')->insert(['entry' => 'gone-too']));
                throw new RuntimeException('abort');
            });
        } catch (RuntimeException) {
        }
        Assert::same(3, Db::table('dd_ledger')->count(), 'outer rollback undoes released savepoints too');
        Assert::same(false, Db::pdo()->inTransaction());

        // The connection is usable after an error that aborted the outer transaction
        try {
            Db::transaction(static fn () => Db::table('dd_ledger')->insert(['entry' => 'outer']));
        } catch (PDOException) {
        }
        Assert::same(0, Db::transactionLevel());
        Db::table('dd_ledger')->insert(['entry' => 'usable']);
        Assert::same(4, Db::table('dd_ledger')->count());
    }

    private function testAfterCommit(): void
    {
        $log = [];
        Db::afterCommit(static function () use (&$log): void {
            $log[] = 'now';
        });
        Assert::same(['now'], $log, 'outside a transaction afterCommit runs at once');

        $log = [];
        TestDb::connectAlso($this->dsn, 'peek');
        Db::transaction(static function () use (&$log): void {
            Db::afterCommit(static function () use (&$log): void {
                $log[] = 'outer';
            });
            try {
                Db::transaction(static function () use (&$log): void {
                    Db::table('dd_ledger')->insert(['entry' => 'ac-rolled-back']);
                    Db::afterCommit(static function () use (&$log): void {
                        $log[] = 'rolled-back';
                    });
                    throw new RuntimeException('nested rollback');
                });
            } catch (RuntimeException) {
            }
            Db::transaction(static function () use (&$log): void {
                Db::afterCommit(static function () use (&$log): void {
                    $log[] = 'released';
                });
                Db::transaction(static function () use (&$log): void {
                    Db::afterCommit(static function () use (&$log): void {
                        // By now the data is committed: another session sees it
                        $log[] = 'deep:' . Db::table('dd_ledger', 'peek')->where('entry', 'ac-kept')->count();
                    });
                    Db::table('dd_ledger')->insert(['entry' => 'ac-kept']);
                });
            });
            Assert::same([], $log, 'nothing runs before COMMIT');
        });
        Db::disconnect('peek');
        Assert::same(['outer', 'released', 'deep:1'], $log, 'committed callbacks run in order; the rolled-back one is dropped');

        $log = [];
        try {
            Db::transaction(static function () use (&$log): void {
                Db::afterCommit(static function () use (&$log): void {
                    $log[] = 'never';
                });
                throw new RuntimeException('outer rollback');
            });
        } catch (RuntimeException) {
        }
        Assert::same([], $log, 'an outer rollback drops every callback');
        Assert::same(0, Db::transactionLevel());
    }

    // ---- Models ----

    private function testModels(): void
    {
        Schema::create('dd_authors', static function (Table $t): void {
            $t->id();
            $t->string('name', 100);
            $t->string('email', 191)->unique();
            $t->boolean('is_admin')->default(false);
            $t->boolean('verified')->default(false);
            $t->json('settings')->nullable();
            $t->string('password', 100)->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('dd_articles', static function (Table $t): void {
            $t->id();
            $t->integer('dd_author_id');
            $t->string('title', 191);
            $t->timestamps();
        });
        Schema::create('dd_labels', static function (Table $t): void {
            $t->id();
            $t->string('name', 64);
            $t->timestamps();
        });
        Schema::create('dd_article_label', static function (Table $t): void {
            $t->id();
            $t->integer('dd_article_id');
            $t->integer('dd_label_id');
            $t->unique(['dd_article_id', 'dd_label_id']);
        });

        // Mass assignment: only $fillable columns, and a model that lists none refuses
        $ann = DdAuthor::create(['name' => 'Ann', 'email' => 'ann@x.test', 'is_admin' => true, 'verified' => 'false',
            'settings' => ['theme' => 'dark'], 'password' => 'secret']);
        Assert::true(is_int($ann->id) && $ann->id > 0, 'create() sets the id');
        $fresh = DdAuthor::find($ann->id);
        Assert::true($fresh !== null);
        Assert::same(false, $fresh->is_admin, 'is_admin is not fillable: the DEFAULT FALSE stands');
        Assert::same(false, $fresh->verified, "'false' cast to a boolean false");
        Assert::same(['theme' => 'dark'], $fresh->settings, 'json cast round trip');
        Assert::true(!array_key_exists('password', $fresh->toArray()), 'hidden column');
        Assert::throws(static fn () => DdGuarded::create(['name' => 'x']), 'blocks mass assignment');
        try {
            (new DdGuarded())->fill(['name' => 'x']);
            Assert::true(false, 'fill() on a totally guarded model throws');
        } catch (LogicException) {
            Assert::true(true);
        }

        $fresh->verified = true;
        $fresh->save();
        Assert::same(true, DdAuthor::find($ann->id)?->verified, 'bool cast saves true');
        Assert::true(DdAuthor::find($ann->id)?->updated_at !== null, 'updated_at set on save');

        // firstOrCreate / updateOrCreate
        $ben = DdAuthor::firstOrCreate(['email' => 'ben@x.test'], ['name' => 'Ben']);
        Assert::same($ben->id, DdAuthor::firstOrCreate(['email' => 'ben@x.test'], ['name' => 'Other'])->id);
        DdAuthor::updateOrCreate(['email' => 'ben@x.test'], ['name' => 'Benjamin']);
        Assert::same('Benjamin', DdAuthor::find($ben->id)?->name);
        Assert::same(2, DdAuthor::query()->count());
        $this->assertUniqueViolation(static fn () => DdAuthor::create(['name' => 'Dup', 'email' => 'ann@x.test']), 'model unique');

        // Relations: hasMany, belongsTo, belongsToMany, eager loading
        $a1 = DdArticle::create(['dd_author_id' => $ann->id, 'title' => 'First']);
        $a2 = DdArticle::create(['dd_author_id' => $ann->id, 'title' => 'Second']);
        DdArticle::create(['dd_author_id' => $ben->id, 'title' => 'Third']);
        $news = DdLabel::create(['name' => 'news']);
        $tech = DdLabel::create(['name' => 'tech']);
        $a1->labels()->attach([$news->id, $tech->id]);
        $a1->labels()->attach($news->id); // skipped duplicate
        $a2->labels()->sync([$tech->id]);
        Assert::same(3, Db::table('dd_article_label')->count());

        Assert::same(['First', 'Second'], array_map(static fn (Model $m) => $m->title, DdAuthor::findOrFail($ann->id)->articles));
        Assert::same('Ann', DdArticle::find($a2->id)?->author?->name, 'belongsTo');
        $articles = DdArticle::with('author', 'labels')->orderBy('id')->get();
        Assert::same(['Ann', 'Ann', 'Benjamin'], array_map(static fn (Model $m) => $m->author?->name, $articles), 'eager belongsTo');
        Assert::same([['news', 'tech'], ['tech'], []], array_map(
            static fn (Model $m) => array_values(array_map(static fn (Model $l) => $l->name, $m->labels)),
            $articles,
        ), 'eager belongsToMany');
        $authors = DdAuthor::with('articles')->orderBy('id')->get();
        Assert::same([2, 1], array_map(static fn (Model $m) => count($m->articles), $authors), 'eager hasMany');
        Assert::same(1, $a1->labels()->detach($news->id));

        $paged = DdArticle::query()->with('author')->orderBy('id')->paginate(2, 2);
        Assert::same(3, $paged['total']);
        Assert::same('Third', $paged['items'][0]->title);
        Assert::same('Benjamin', $paged['items'][0]->author?->name);

        // Soft deletes
        $ben->delete();
        Assert::same(null, DdAuthor::find($ben->id));
        Assert::same(2, DdAuthor::withTrashed()->count());
        Assert::same(1, DdAuthor::onlyTrashed()->count());
        $trashed = DdAuthor::withTrashed()->find($ben->id);
        $trashed?->restore();
        Assert::same(2, DdAuthor::query()->count());
        $trashed?->forceDelete();
        Assert::same(1, DdAuthor::withTrashed()->count());
    }

    private function testMigrator(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_dd_mig_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents($dir . '/001_create_dd_widgets.php', <<<'PHP'
<?php
use Lyn\Db\Schema;
use Lyn\Db\Table;
return [
    'up' => static fn () => Schema::create('dd_widgets', static function (Table $t): void {
        $t->id();
        $t->string('name', 64)->unique();
        $t->boolean('enabled')->default(true);
    }),
    'down' => static fn () => Schema::dropIfExists('dd_widgets'),
];
PHP);
            file_put_contents($dir . '/002_seed_dd_widgets.sql', "INSERT INTO dd_widgets (name) VALUES ('one');\n-- down\nDELETE FROM dd_widgets;\n");
            $migrator = new Migrator($dir);
            Assert::same(['001_create_dd_widgets.php', '002_seed_dd_widgets.sql'], $migrator->migrate());
            Assert::same([], $migrator->migrate(), 'nothing left to run');
            Assert::same(true, (bool) Db::table('dd_widgets')->where('name', 'one')->value('enabled'));
            Assert::same('ran', $migrator->status()[1]['status']);
            Assert::same(['002_seed_dd_widgets.sql', '001_create_dd_widgets.php'], $migrator->rollback());
            Assert::same(false, Schema::hasTable('dd_widgets'));
        } finally {
            @unlink($dir . '/001_create_dd_widgets.php');
            @unlink($dir . '/002_seed_dd_widgets.sql');
            @rmdir($dir);
        }
    }

    // ---- Queue ----

    private function testQueueBasics(): void
    {
        Queue::reset();
        Queue::setBackoffBase(10);
        Queue::ensureTables();
        Queue::ensureTables(); // idempotent, and the owner-column check finds the column
        foreach ([Queue::JOBS_TABLE, Queue::FAILED_TABLE, Queue::PROGRESS_TABLE, Queue::UNIQUE_TABLE] as $table) {
            Assert::true(Schema::hasTable($table), "{$table} created");
        }
        Assert::true(in_array('owner', array_column(Schema::columns(Queue::JOBS_TABLE), 'name'), true), 'owner column');
        Queue::reset(); // a second process: ensureTables() again on existing tables
        Queue::setBackoffBase(10);
        Queue::ensureTables();

        $ran = [];
        Queue::register('dd_record', static function (array $payload, Job $job) use (&$ran): void {
            $ran[] = $payload['n'];
        });
        $now = 1_800_000_000;
        $low = Queue::dispatch('dd_record', ['n' => 'low'], now: $now);
        $high = Queue::dispatch('dd_record', ['n' => 'high'], priority: 5, now: $now);
        $later = Queue::dispatchAfter(60, 'dd_record', ['n' => 'later'], now: $now);
        Assert::true($low > 0 && $high > $low && $later > $high, 'dispatch returns increasing ids');

        $stats = Queue::stats(now: $now);
        Assert::same(2, $stats['pending']);
        Assert::same(1, $stats['delayed']);
        Assert::same(['default' => 3], $stats['queues']);
        Assert::same([$high, $low, $later], array_map(static fn (Job $j) => $j->id, Queue::list()), 'list() by priority, then time');

        Assert::same('processed', Queue::workNext(now: $now));
        Assert::same('processed', Queue::workNext(now: $now));
        Assert::same('empty', Queue::workNext(now: $now), 'the delayed job is not due yet');
        Assert::same(['high', 'low'], $ran, 'priority first');
        Assert::same('processed', Queue::workNext(now: $now + 61));
        Assert::same(['high', 'low', 'later'], $ran);
        Assert::same(0, Db::table(Queue::JOBS_TABLE)->count(), 'finished jobs are deleted');

        // work() over two queues, the first listed first
        Queue::dispatch('dd_record', ['n' => 'q-low'], queue: 'dd_low');
        Queue::dispatch('dd_record', ['n' => 'q-high'], queue: 'dd_high');
        $ran = [];
        Assert::same(2, Queue::work('dd_high,dd_low', sleepMs: 10, stopWhenEmpty: true));
        Assert::same(['q-high', 'q-low'], $ran);

        // clear()
        Queue::dispatch('dd_record', ['n' => 'x'], queue: 'dd_clear', uniqueKey: 'clear-me');
        Queue::dispatch('dd_record', ['n' => 'y'], queue: 'dd_keep');
        Assert::same(1, Queue::clear('dd_clear'));
        Assert::same(0, Db::table(Queue::UNIQUE_TABLE)->where('queue', 'dd_clear')->count(), 'clear() frees unique keys');
        Assert::same(1, Queue::clear());
    }

    private function testQueueRetryAndDeadLetter(): void
    {
        $now = 1_800_000_000;
        $fail = true;
        $calls = 0;
        Queue::register('dd_flaky', static function () use (&$fail, &$calls): void {
            $calls++;
            if ($fail) {
                throw new RuntimeException('flaky failure #' . $calls);
            }
        });
        $id = Queue::dispatch('dd_flaky', ['p' => 1], maxAttempts: 2, now: $now);
        Assert::same('failed', Queue::workNext(now: $now), 'first attempt fails and is retried');
        $row = Db::table(Queue::JOBS_TABLE)->where('id', $id)->first();
        Assert::same(1, (int) $row['attempts']);
        Assert::same(null, $row['reserved_at'], 'released for retry');
        Assert::same($now + 10, (int) $row['available_at'], 'backoff base 10s');
        Assert::contains('flaky failure #1', (string) $row['last_error']);
        Assert::same('empty', Queue::workNext(now: $now + 5), 'not before the backoff');
        Assert::same('failed', Queue::workNext(now: $now + 10), 'second attempt fails: dead-lettered');
        Assert::same(0, Db::table(Queue::JOBS_TABLE)->count());

        $failed = Queue::failed();
        Assert::same(1, count($failed));
        Assert::same('dd_flaky', $failed[0]['name']);
        Assert::same(2, (int) $failed[0]['attempts']);
        Assert::same(RuntimeException::class, $failed[0]['exception_class']);
        Assert::same(1, Queue::stats(now: $now)['failed']);

        $fail = false;
        $newId = Queue::retry((int) $failed[0]['id'], now: $now + 20);
        Assert::true($newId > $id, 'retry() dispatches a new job');
        Assert::same([], Queue::failed());
        Assert::same('processed', Queue::workNext(now: $now + 20));
        Assert::same(3, $calls);

        // retryAll / forget / flushFailed, on the real clock: work() has no $now
        $fail = true;
        Queue::dispatch('dd_flaky', [], maxAttempts: 1);
        Queue::dispatch('dd_flaky', [], maxAttempts: 1);
        Queue::dispatch('dd_flaky', [], maxAttempts: 1);
        Assert::same(3, Queue::work(stopWhenEmpty: true, sleepMs: 10));
        Assert::same(3, count(Queue::failed()));
        Assert::true(Queue::forget((int) Queue::failed()[0]['id']));
        Assert::same(2, Queue::retryAll());
        Assert::same(2, Queue::work(stopWhenEmpty: true, sleepMs: 10));
        Assert::same(2, Queue::flushFailed());
    }

    private function testQueueUniqueKeys(): void
    {
        $now = 1_800_000_000;
        Queue::register('dd_unique', static function (): void {
        });
        $first = Queue::dispatch('dd_unique', [], uniqueKey: 'report-1', now: $now);
        $again = Queue::dispatch('dd_unique', ['other' => true], uniqueKey: 'report-1', now: $now);
        Assert::same($first, $again, 'a duplicate dispatch returns the pending job');
        $otherQueue = Queue::dispatch('dd_unique', [], queue: 'dd_other', uniqueKey: 'report-1', now: $now);
        Assert::true($otherQueue !== $first, 'keys are per queue');
        Assert::same(1, Db::table(Queue::JOBS_TABLE)->where('unique_key', 'report-1')->where('queue', 'default')->count());
        Assert::same(1, Db::table(Queue::UNIQUE_TABLE)->where('unique_key', 'report-1')->where('queue', 'default')->count());

        Assert::same('processed', Queue::workNext(now: $now));
        Assert::same(0, Db::table(Queue::UNIQUE_TABLE)->where('queue', 'default')->count(), 'the key is freed when the job finishes');
        $next = Queue::dispatch('dd_unique', [], uniqueKey: 'report-1', now: $now);
        Assert::true($next > $first, 'the key can be used again');
        Queue::clear();

        // The unique index decides: a key held by a job the cheap check can't see (no unique_key on its row)
        $holder = (int) Db::table(Queue::JOBS_TABLE)->insertGetId([
            'queue' => 'default', 'name' => 'dd_unique', 'payload' => '{}', 'attempts' => 0, 'max_attempts' => 3,
            'priority' => 0, 'available_at' => $now, 'created_at' => $now,
        ]);
        Db::table(Queue::UNIQUE_TABLE)->insert(['queue' => 'default', 'unique_key' => 'held', 'job_id' => $holder, 'created_at' => $now]);
        $jobsBefore = Db::table(Queue::JOBS_TABLE)->count();
        Assert::same($holder, Queue::dispatch('dd_unique', [], uniqueKey: 'held', now: $now), 'the key holder wins (SQLSTATE 23000/23505 handled)');
        Assert::same($jobsBefore, Db::table(Queue::JOBS_TABLE)->count(), 'the losing insert was removed');

        // Inside a caller's transaction, the failed key insert must not abort it (PostgreSQL)
        Db::transaction(static function () use ($holder, $now): void {
            Db::table('dd_ledger')->insert(['entry' => 'with-dispatch']);
            Assert::same($holder, Queue::dispatch('dd_unique', [], uniqueKey: 'held', now: $now));
            Db::table('dd_ledger')->insert(['entry' => 'after-dispatch']);
        });
        Assert::same(2, Db::table('dd_ledger')->whereIn('entry', ['with-dispatch', 'after-dispatch'])->count(), 'the transaction carried on');

        // A key whose job is gone (deleted outside Queue) is taken over
        Db::table(Queue::UNIQUE_TABLE)->insert(['queue' => 'default', 'unique_key' => 'orphan', 'job_id' => 999999, 'created_at' => $now]);
        $taken = Queue::dispatch('dd_unique', [], uniqueKey: 'orphan', now: $now);
        Assert::true($taken !== 999999 && Db::table(Queue::JOBS_TABLE)->where('id', $taken)->exists(), 'a stale key is freed');
        Assert::same($taken, (int) Db::table(Queue::UNIQUE_TABLE)->where('unique_key', 'orphan')->value('job_id'));
        Queue::clear();
        Db::table(Queue::JOBS_TABLE)->delete();
    }

    /**
     * Two processes dispatching the same unique key at once: the second blocks on the unique index until the
     * first commits, then must find the first's job (a locking read: MySQL's repeatable read would hide it).
     */
    private function testQueueUniqueKeyRace(): void
    {
        $script = sys_get_temp_dir() . '/lyn_dd_race_' . bin2hex(random_bytes(4)) . '.php';
        $root = dirname(__DIR__);
        file_put_contents($script, <<<PHP
<?php
require '{$root}/src/Autoloader.php';
\\Lyn\\Autoloader::register();
use Lyn\\Db\\Db;
use Lyn\\Queue\\Queue;
\$user = getenv('LYN_TEST_DB_USER');
\$password = getenv('LYN_TEST_DB_PASSWORD');
Db::connect((string) getenv('LYN_DD_DSN'), \$user !== false && \$user !== '' ? \$user : null, \$password !== false ? \$password : null);
Queue::ensureTables();
echo "ready\\n";
fgets(STDIN);
Db::enableQueryLog(true);
\$start = microtime(true);
\$id = Queue::dispatch('dd_race', [], uniqueKey: 'race');
\$claimed = false;
foreach (Db::queryLog() as \$q) {
    // It inserted a job of its own: the cheap check didn't see the other one, so the unique index had to decide
    \$claimed = \$claimed || str_starts_with(\$q['sql'], 'INSERT INTO') && str_contains(\$q['sql'], '_lyn_jobs');
}
echo json_encode(['id' => \$id, 'waitedMs' => (int) ((microtime(true) - \$start) * 1000), 'claimTried' => \$claimed, 'sql' => array_column(Db::queryLog(), 'sql')]), "\\n";
PHP);
        $env = getenv();
        $env['LYN_DD_DSN'] = $this->dsn;
        $proc = proc_open(Assert::phpCommand() . ' ' . escapeshellarg($script), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        Assert::true(is_resource($proc), 'started the second process');
        try {
            $ready = trim((string) fgets($pipes[1]));
            if ($ready !== 'ready') {
                fclose($pipes[0]); // the child's stderr is complete only once it exits
                throw new RuntimeException("child not ready: '{$ready}' " . stream_get_contents($pipes[2]));
            }
            $mine = Db::transaction(static function () use ($pipes): int {
                $id = Queue::dispatch('dd_race', [], uniqueKey: 'race');
                fwrite($pipes[0], "go\n");
                fflush($pipes[0]);
                usleep(800_000); // the child inserts its own job and blocks on the key
                return $id;
            });
            $line = trim((string) fgets($pipes[1]));
            $result = json_decode($line, true);
            if (!is_array($result)) {
                throw new RuntimeException("child result: '{$line}' " . stream_get_contents($pipes[2]));
            }
            Assert::same($mine, $result['id'], 'the second dispatch returns the first one\'s job');
            Assert::true($result['claimTried'], 'the second dispatch lost on the unique index: ' . json_encode($result));
            Assert::true($result['waitedMs'] >= 300, "it waited for the first to commit ({$result['waitedMs']} ms)");
            Assert::same(1, Db::table(Queue::JOBS_TABLE)->where('name', 'dd_race')->count(), 'one job, no duplicate');
            Assert::same(1, Db::table(Queue::UNIQUE_TABLE)->where('unique_key', 'race')->count());
        } finally {
            foreach ($pipes as $pipe) {
                @fclose($pipe);
            }
            proc_close($proc);
            @unlink($script);
        }
        Queue::clear();
    }

    private function testQueueOwnerLeaseAndProgress(): void
    {
        $now = 1_800_000_000;
        Queue::setProgressTtl(100);

        // owner + jobGuard
        $owned = Queue::dispatch('dd_owned', ['x' => 1], owner: 42, now: $now);
        Assert::same('42', Queue::ownerOf($owned));
        Assert::true(Queue::isOwner($owned, 42));
        Assert::same(false, Queue::isOwner($owned, 7));
        $guard = Queue::jobGuard();
        Assert::same(true, $guard(['id' => 42], (string) $owned));
        Assert::same(false, $guard(['id' => 7], (string) $owned));
        Assert::same(false, $guard(null, (string) $owned));
        Assert::same('pending', Queue::progress($owned)['status'] ?? null, 'owned jobs get a progress row at dispatch');

        // progress while running, completed after
        $snapshots = [];
        Queue::register('dd_owned', static function (array $p, Job $job) use (&$snapshots): void {
            $job->progress(40, 'reading', ['rows' => 10]);
            $snapshots[] = Queue::progress($job->id);
            $job->progress(80, 'writing');
        });
        Assert::same('processed', Queue::workNext(now: $now));
        Assert::same('running', $snapshots[0]['status']);
        Assert::same(40, $snapshots[0]['progress']);
        Assert::same(['rows' => 10], $snapshots[0]['result']);
        $done = Queue::progress($owned);
        Assert::same('completed', $done['status'] ?? null);
        Assert::same(100, $done['progress'] ?? null);
        Assert::same('writing', $done['message'] ?? null);
        Assert::same($owned, Queue::recentProgress(5)[0]['jobId'] ?? null);
        Assert::same('42', Queue::ownerOf($owned), 'the owner outlives the job in its progress row');
        Assert::true(Queue::pruneProgress(now: $now + 1000) >= 1, 'pruneProgress');
        Assert::same(null, Queue::progress($owned));

        // extendLease, and a worker whose lease ran out can't finish the job another worker took
        $id = Queue::dispatch('dd_lease', [], now: $now);
        $job = Queue::reserve(workerId: 'w1', leaseSeconds: 60, now: $now);
        Assert::same($id, $job?->id);
        Assert::true(Queue::extendLease($job, $now + 30), 'w1 renews its lease');
        Assert::true(Queue::extendLease($job, $now + 30), 'a second renewal in the same second (MySQL reports 0 changed rows)');
        Assert::same(null, Queue::reserve(workerId: 'w2', leaseSeconds: 60, now: $now + 80), 'renewed lease still held');
        $stolen = Queue::reserve(workerId: 'w2', leaseSeconds: 60, now: $now + 91);
        Assert::same($id, $stolen?->id, 'an expired lease is reclaimed');
        Assert::same(2, $stolen?->attempts);
        Assert::same(false, Queue::extendLease($job, $now + 92), 'w1 lost the lease');
        Assert::true(Queue::extendLease($stolen, $now + 92), 'w2 holds it');
        Assert::same(1, Queue::stats(now: $now + 92)['reserved']);

        // Same worker id, older reservation: attempts tells them apart
        $sameName = new Job($stolen->id, $stolen->queue, $stolen->name, [], 1, 3, 0, $now, $now, 'w2', null, null, $now, 'default');
        Assert::same(false, Queue::extendLease($sameName, $now + 93), 'attempts must match too');

        // A handler that loses its lease mid-run: its success isn't recorded and the job stays with the new worker
        Queue::clear();
        $leaseJob = Queue::dispatch('dd_steal', [], now: $now);
        Queue::register('dd_steal', static function () use ($now): void {
            Queue::reserve(workerId: 'thief', leaseSeconds: 60, now: $now + 1000);
        });
        $logFile = sys_get_temp_dir() . '/lyn_dd_log_' . bin2hex(random_bytes(4));
        $previousLog = ini_set('error_log', $logFile);
        try {
            Assert::same('processed', Queue::workNext(workerId: 'w1', leaseSeconds: 60, now: $now));
        } finally {
            ini_set('error_log', (string) $previousLog);
        }
        Assert::contains('after its lease ran out', (string) @file_get_contents($logFile));
        @unlink($logFile);
        $row = Db::table(Queue::JOBS_TABLE)->where('id', $leaseJob)->first();
        Assert::true($row !== null, 'the job was not deleted by the worker that lost it');
        Assert::same('thief', $row['reserved_by']);

        // ...and a failing handler that lost its lease doesn't dead-letter it either
        Queue::clear();
        $failJob = Queue::dispatch('dd_steal_fail', [], maxAttempts: 1, now: $now);
        Queue::register('dd_steal_fail', static function () use ($now): void {
            Queue::reserve(workerId: 'thief', leaseSeconds: 60, now: $now + 1000);
            throw new RuntimeException('boom');
        });
        $previousLog = ini_set('error_log', $logFile);
        try {
            Assert::same('failed', Queue::workNext(workerId: 'w1', leaseSeconds: 60, now: $now));
        } finally {
            ini_set('error_log', (string) $previousLog);
            @unlink($logFile);
        }
        Assert::same(0, count(Queue::failed()), 'not dead-lettered');
        Assert::same('thief', Db::table(Queue::JOBS_TABLE)->where('id', $failJob)->value('reserved_by'));
        Queue::clear();
        Queue::setProgressTtl(3600);
    }

    private function testQueueInTransaction(): void
    {
        $now = 1_800_000_000;
        // A new process (a new request): the tables exist, but this process hasn't checked them yet. On MySQL a
        // CREATE TABLE IF NOT EXISTS here would commit the caller's transaction
        Queue::reset();
        try {
            Db::transaction(static function () use ($now): void {
                Queue::dispatch('dd_tx', [], uniqueKey: 'tx-key', owner: 5, now: $now);
                throw new RuntimeException('roll back the dispatch');
            });
        } catch (RuntimeException) {
        }
        Assert::same(0, Db::table(Queue::JOBS_TABLE)->where('name', 'dd_tx')->count(), 'a rolled-back dispatch leaves no job');
        Assert::same(0, Db::table(Queue::UNIQUE_TABLE)->where('unique_key', 'tx-key')->count(), '...no key');
        Assert::same(0, Db::table(Queue::PROGRESS_TABLE)->where('name', 'dd_tx')->count(), '...no progress row');
        $id = Queue::dispatch('dd_tx', [], uniqueKey: 'tx-key', now: $now);
        Assert::true($id > 0, 'the key is free');
        Queue::clear();

        // No queue tables yet, first dispatch inside a transaction
        foreach ([Queue::JOBS_TABLE, Queue::UNIQUE_TABLE, Queue::FAILED_TABLE, Queue::PROGRESS_TABLE] as $table) {
            Schema::dropIfExists($table);
        }
        Queue::reset();
        $outcome = null;
        try {
            Db::transaction(static function () use ($now, &$outcome): void {
                Db::table('dd_ledger')->insert(['entry' => 'tx-before-tables']);
                $outcome = Queue::dispatch('dd_tx', [], now: $now);
                throw new RuntimeException('roll back');
            });
        } catch (RuntimeException $e) {
            if ($this->driver === 'mysql') {
                Assert::contains('Call Queue::ensureTables() once outside a transaction', $e->getMessage(), 'MySQL refuses the DDL');
            } else {
                Assert::same('roll back', $e->getMessage());
                Assert::true(is_int($outcome), 'PostgreSQL creates the tables in the transaction');
            }
        }
        Assert::same(0, Db::table('dd_ledger')->where('entry', 'tx-before-tables')->count(), 'the rollback undid the write');
        Assert::same(0, Db::transactionLevel());
        Assert::same(false, Schema::hasTable(Queue::JOBS_TABLE), 'no tables left behind (DDL rolled back, or never run)');
        Queue::ensureTables();
        Assert::true(Queue::dispatch('dd_tx', [], now: $now) > 0);
        Queue::clear();
    }

    // ---- Live ----

    private function testLive(): void
    {
        Live::reset();
        Schema::create('dd_orders', static function (Table $t): void {
            $t->id();
            $t->string('title', 64);
            $t->integer('qty')->default(1);
        });
        Schema::dropIfExists(Live::EVENTS_TABLE);
        Assert::same(0, Live::latestCursor(), 'no events table yet');
        Assert::same(['cursor' => 7, 'events' => []], Live::since(['dd_orders'], 7));

        Live::watch('dd_orders');
        Live::channel('dd_orders:{id}', static fn (?array $user, string $id): bool => true);
        $id = (int) Db::table('dd_orders')->insertGetId(['title' => 'Widget']);
        Db::table('dd_orders')->where('id', $id)->update(['title' => 'Widget Pro']);
        Db::table('dd_orders')->where('id', $id)->increment('qty', 2);
        Db::table('dd_orders')->where('id', $id)->delete();

        Assert::true(Schema::hasTable(Live::EVENTS_TABLE), 'the events table is created on first use');
        $all = Live::since(['dd_orders', "dd_orders:{$id}"]);
        Assert::same(['insert', 'update', 'update', 'delete'], array_values(array_map(
            static fn (array $e) => $e['payload']['action'],
            array_filter($all['events'], static fn (array $e) => $e['channel'] === 'dd_orders'),
        )), 'table channel events in order');
        Assert::same(4, count(array_filter($all['events'], static fn (array $e) => $e['channel'] === "dd_orders:{$id}")), 'row channel events');
        Assert::same($all['cursor'], Live::latestCursor());
        Assert::true(!isset($all['events'][1]['payload']['where']), 'WHERE values never reach the payload');

        // since() pages from a cursor, with a limit
        $page = Live::since(['dd_orders'], 0, 2);
        Assert::same(2, count($page['events']));
        $rest = Live::since(['dd_orders'], $page['cursor'], 50);
        Assert::same(2, count($rest['events']));
        Assert::same(['cursor' => $all['cursor'], 'events' => []], Live::since(['dd_orders', "dd_orders:{$id}"], $all['cursor']));

        // Explicit publish and prune
        $old = Live::publish('dd_news', ['n' => 1], 'news', now: time() - 7200);
        $new = Live::publish('dd_news', ['n' => 2], 'news');
        Assert::true($new > $old);
        $news = Live::since(['dd_news']);
        Assert::same([['n' => 1], ['n' => 2]], array_column($news['events'], 'payload'));
        Assert::same('news', $news['events'][0]['event']);
        Assert::true(Live::prune(3600) >= 1, 'prune() deletes old events');
        Assert::same([['n' => 2]], array_column(Live::since(['dd_news'])['events'], 'payload'));

        // Queue progress on a job:{id} channel guarded by the owner
        Live::channel('job:{id}', Queue::jobGuard());
        Queue::register('dd_live_job', static function (array $p, Job $job): void {
            $job->progress(50, 'half');
        });
        $jobId = Queue::dispatch('dd_live_job', [], owner: 'u1');
        Assert::true(Live::canSubscribe("job:{$jobId}", ['id' => 'u1']));
        Assert::same(false, Live::canSubscribe("job:{$jobId}", ['id' => 'u2']));
        Queue::workNext();
        $progress = Live::since(["job:{$jobId}"]);
        Assert::same(['running', 'completed'], array_map(static fn (array $e) => $e['payload']['status'], $progress['events']));
        Assert::same('progress', $progress['events'][0]['event']);
        Queue::clear();
    }

    private function testLiveTransactions(): void
    {
        $cursor = Live::latestCursor();

        // The event is written in the caller's transaction, so a rollback takes it away
        try {
            Db::transaction(static function (): void {
                Db::table('dd_orders')->insert(['title' => 'rolled back']);
                throw new RuntimeException('undo');
            });
        } catch (RuntimeException) {
        }
        Assert::same([], Live::since(['dd_orders'], $cursor)['events'], 'a rolled-back write leaves no event');

        // A nested rollback drops its own event only
        Db::transaction(static function (): void {
            Db::table('dd_orders')->insert(['title' => 'kept']);
            try {
                Db::transaction(static function (): void {
                    Db::table('dd_orders')->insert(['title' => 'inner undone']);
                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
            }
        });
        $events = Live::since(['dd_orders'], $cursor)['events'];
        Assert::same(1, count($events), 'only the kept insert notifies');
        Assert::same(['kept'], Db::table('dd_orders')->pluck('title'));

        // An event insert the database refuses (a channel that isn't valid UTF-8) must not abort the caller's
        // transaction on PostgreSQL: the savepoint around it absorbs the error
        Live::watch('dd_orders', static fn (): array => ["dd_bad_\xff", 'dd_orders']);
        $errors = [];
        Live::onPublishFailure(static function (string $channel, Throwable $e) use (&$errors): void {
            $errors[] = $e->getMessage();
        });
        Db::transaction(static function (): void {
            Db::table('dd_orders')->insert(['title' => 'with a bad channel']);
            Db::table('dd_orders')->insert(['title' => 'and after it']);
        });
        Assert::same(2, count($errors), 'the refused event was reported, not thrown: ' . implode(' | ', $errors));
        Assert::same(3, Db::table('dd_orders')->count(), 'the writes stand');
        Assert::same(3, count(Live::since(['dd_orders'], $cursor)['events']), 'and the good events too');
        Live::watch('dd_orders');
        Live::onPublishFailure(null);

        // Redis/Mercure-style transports hear about a write only after COMMIT, and not after a rollback
        $transport = new DdRecordingTransport();
        Live::useTransport($transport);
        Db::transaction(static function () use ($transport): void {
            Db::table('dd_orders')->insert(['title' => 'pushed']);
            Assert::same([], $transport->published, 'held until commit');
            try {
                Db::transaction(static function (): void {
                    Db::table('dd_orders')->insert(['title' => 'never pushed']);
                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
            }
        });
        Assert::same(['dd_orders'], $transport->published, 'one push, after commit');
        Live::useTransport(null);
    }

    /**
     * The events table and queue tables created for the first time inside a transaction: on MySQL, CREATE TABLE
     * commits the open transaction, which would take the caller's rollback away.
     */
    private function testLiveTablesCreatedInsideTransaction(): void
    {
        $errors = [];
        $collect = static function (string $channel, Throwable $e) use (&$errors): void {
            $errors[] = $e->getMessage();
        };

        // A new process: the events table exists, but this process hasn't checked it yet
        Live::reset();
        Live::watch('dd_orders');
        Live::onPublishFailure($collect);
        $before = Db::table('dd_orders')->count();
        $cursor = Live::latestCursor();
        try {
            Db::transaction(static function (): void {
                Db::table('dd_orders')->insert(['title' => 'rolled back in a new process']);
                throw new RuntimeException('undo');
            });
        } catch (RuntimeException) {
        }
        Assert::same([], $errors);
        Assert::same($before, Db::table('dd_orders')->count(), 'the rollback undoes the write (no CREATE TABLE committed it)');
        Assert::same([], Live::since(['dd_orders'], $cursor)['events'], '...and its event');

        // No events table yet
        Live::reset();
        Live::watch('dd_orders');
        Live::onPublishFailure($collect);
        Schema::dropIfExists(Live::EVENTS_TABLE);
        try {
            Db::transaction(static function (): void {
                Db::table('dd_orders')->insert(['title' => 'first event ever, rolled back']);
                throw new RuntimeException('undo');
            });
        } catch (RuntimeException) {
        }
        Assert::same($before, Db::table('dd_orders')->count(), 'the rollback still undoes the write');
        Assert::same(0, Db::transactionLevel());
        if ($this->driver === 'mysql') {
            Assert::same(1, count($errors), 'MySQL: the event is refused and reported, not created mid-transaction');
            Assert::contains('Call Live::ensureTable() once outside a transaction', $errors[0]);
        } else {
            Assert::same([], $errors, 'PostgreSQL: created inside the transaction, and rolled back with it');
        }
        Assert::same(false, Schema::hasTable(Live::EVENTS_TABLE));
        Db::table('dd_orders')->insert(['title' => 'outside']);
        Assert::same(1, count(Live::since(['dd_orders'])['events']), 'events work afterwards');
        Live::onPublishFailure(null);
    }

    // ---- Schedule ----

    private function testSchedule(): void
    {
        Schedule::reset();
        Queue::clear();
        $lockDir = sys_get_temp_dir() . '/lyn_dd_locks_' . bin2hex(random_bytes(4));
        Schedule::job('dd_scheduled', ['report' => 'daily'], 'dd_sched')->everyMinute()->withoutOverlapping();
        Schedule::call(static fn () => Db::table('dd_ledger')->insert(['entry' => 'scheduled-call']), 'dd-call')->everyMinute();
        $results = Schedule::runDue(new DateTimeImmutable('2030-01-01 10:00:00'), $lockDir);
        Assert::same(['ran', 'ran'], array_column($results, 'status'), 'scheduled tasks ran: ' . json_encode($results));
        $jobs = Queue::list('dd_sched');
        Assert::same(1, count($jobs));
        Assert::same(['report' => 'daily'], $jobs[0]->payload);
        Assert::same(1, Db::table('dd_ledger')->where('entry', 'scheduled-call')->count());
        Queue::clear();
        foreach (glob($lockDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($lockDir);
    }

    // ---- helpers ----

    // ---- Studio ----

    /** Studio's database pages: tables with names that need quotes, without a key, with NULL and binary values. */
    /** @return array{0: string, 1: Closure(string, array<string, mixed>=, array<string, mixed>|null=): array<string, mixed>} a project's folder, and a way to ask its Studio */
    private static function studio(): array
    {
        $dir = sys_get_temp_dir() . '/lyn_drivers_' . bin2hex(random_bytes(5));
        mkdir($dir . '/ui', 0777, true);
        file_put_contents($dir . '/lyn.json', '{"sources": {"ui": "Dd' . bin2hex(random_bytes(4)) . '"}}');
        $studio = new \Lyn\Dev\Studio(\Lyn\Project::fromConfigFile($dir . '/lyn.json'), new \Lyn\Dev\Profiler($dir . '/profiler'));
        return [$dir, static function (string $action, array $query = [], ?array $body = null) use ($studio): array {
            $answer = $studio->handle(new \Lyn\Http\Request($body === null ? 'GET' : 'POST', '/_lyn/studio/api/' . $action, $query, ['host' => 'localhost', 'x-lyn-studio' => '1'], $body === null ? '' : (string) json_encode((object) $body), [], '127.0.0.1'));
            return ['status' => $answer->status] + json_decode($answer->body, true, 512, JSON_THROW_ON_ERROR);
        }];
    }

    /** Roles and groups change in one transaction, with the rows they rest on locked. */
    private function testRolesAndGroups(): void
    {
        \Lyn\Permissions::reset();
        try {
            $role = \Lyn\Permissions::createRole('Viewer', permissions: ['a.view', 'b.view']);
            $group = \Lyn\Permissions::createUserGroup('Ops', roleIds: [$role['id']], memberIds: ['7']);
            // Yes and no, given and by default: PostgreSQL has no number for them
            $system = \Lyn\Permissions::createRole('System', isSystem: true);
            Assert::same(['System' => true, 'Viewer' => false], array_intersect_key(array_column(\Lyn\Permissions::listRoles(), 'isSystem', 'name'), ['Viewer' => 1, 'System' => 1]));
            Assert::same(['a.print', 'Print', true], [($made = \Lyn\Permissions::saveCustomPermission('a.print', 'Print', 'Cards', 'On paper'))['key'], $made['label'], $made['isCustom']]);
            Assert::same('Print it', \Lyn\Permissions::saveCustomPermission('a.print', 'Print it')['label'], 'and once more');
            Db::table(\Lyn\Permissions::TABLE_PERMISSIONS)->insert(['perm_key' => 'b.print']);
            Db::table(\Lyn\Permissions::TABLE_ROLES)->insert(['slug' => 'plain', 'name' => 'Plain']);
            Assert::same([1, 1], array_map(static fn (array $r): int => (int) $r['is_custom'], Db::table(\Lyn\Permissions::TABLE_PERMISSIONS)->get()));
            Assert::same([0], array_map(static fn (array $r): int => (int) $r['is_system'], Db::table(\Lyn\Permissions::TABLE_ROLES)->where('slug', 'plain')->get()));
            Assert::true(\Lyn\Permissions::deleteCustomPermission('a.print') && \Lyn\Permissions::deleteRole($system['id']));
            // What a user may do, also with rows for a group and a role that don't exist
            Db::table(\Lyn\Permissions::TABLE_GROUP_MEMBERS)->insert(['group_id' => 999, 'user_id' => '8']);
            Db::table(\Lyn\Permissions::TABLE_GROUP_ROLES)->insert(['group_id' => 999, 'role_id' => $role['id']]);
            Assert::same([['a.view', 'b.view'], []], [\Lyn\Permissions::effectivePermissions(['id' => 7]), \Lyn\Permissions::effectivePermissions(['id' => 8])]);
            Db::table(\Lyn\Permissions::TABLE_GROUP_ROLES)->where('group_id', 999)->delete();
            Assert::throws(static fn () => \Lyn\Permissions::updateUserGroup($group['id'], 'Renamed', roleIds: [$role['id'], 999], memberIds: []), 'Role #999 not found.');
            Assert::throws(static fn () => \Lyn\Permissions::createUserGroup('Half', roleIds: [999]), 'Role #999 not found.');
            // PostgreSQL: the failed insert aborts the transaction, which must end
            Assert::throws(static fn () => \Lyn\Permissions::setRolePermissions($role['id'], ['c.view', str_repeat('x', 400)]), '');
            Assert::same(['a.view', 'b.view'], \Lyn\Permissions::getRole($role['id'])['permissions']);
            $groups = \Lyn\Permissions::listUserGroups();
            Assert::same([['Ops', [$role['id']], ['7']]], array_map(static fn (array $g): array => [$g['name'], $g['roleIds'], $g['memberIds']], $groups));

            // While the group is being given the role, nobody else can delete the role
            TestDb::connectAlso($this->dsn, 'other');
            Db::statement($this->driver === 'pgsql' ? "SET lock_timeout = '300ms'" : 'SET innodb_lock_wait_timeout = 1', [], 'other');
            Db::transaction(static function () use ($role): void {
                \Lyn\Permissions::requireRoles([$role['id']]);
                Assert::throws(static fn () => Db::table(\Lyn\Permissions::TABLE_ROLES, 'other')->where('id', $role['id'])->delete(), '');
            });
            Assert::true(\Lyn\Permissions::deleteRole($role['id']));
            Assert::same([[]], array_column(\Lyn\Permissions::listUserGroups(), 'roleIds'));
        } finally {
            Db::disconnect('other');
            \Lyn\Permissions::reset();
        }
    }

    private function testStudio(): void
    {
        $quoted = fn (string $name): string => $this->driver === 'mysql' ? '`' . str_replace('`', '``', $name) . '`' : '"' . str_replace('"', '""', $name) . '"';
        $names = ['order-items', 'select', 'two words', "it's", 'tëst ☕', 'a`b"c'];
        $binary = $this->driver === 'mysql' ? 'BLOB' : 'BYTEA';
        foreach ($names as $name) {
            Db::pdo()->exec('CREATE TABLE ' . $quoted($name) . " (n BIGINT, {$quoted('first name')} VARCHAR(50), data {$binary})");
            $insert = Db::pdo()->prepare('INSERT INTO ' . $quoted($name) . ' VALUES (?, ?, ?)');
            foreach ([[9007199254740993, "Zoë \"☕\" </script>", "\xFF\x00\x01"], [2, null, null]] as [$n, $text, $bytes]) {
                $insert->bindValue(1, $n, \PDO::PARAM_INT);
                $insert->bindValue(2, $text);
                $insert->bindValue(3, $bytes, $bytes === null ? \PDO::PARAM_NULL : \PDO::PARAM_LOB);
                $insert->execute();
            }
        }
        [$dir, $ask] = self::studio();
        try {
            $tables = array_column($ask('db/tables')['tables'], null, 'name');
            foreach ($names as $name) {
                Assert::same([2, null], [$tables[$name]['rows'] ?? 'not listed', $tables[$name]['error'] ?? null], $name);
                Assert::same(['n', 'first name', 'data'], array_column($tables[$name]['columns'], 'name'), $name);
                $rows = $ask('db/rows', ['table' => $name]);
                Assert::same([200, 2], [$rows['status'], $rows['total'] ?? null], $name . ': ' . ($rows['error'] ?? ''));
                $byText = array_column($rows['items'], null, 'n');
                Assert::same("Zoë \"☕\" </script>", $byText['9007199254740993']['first name'] ?? null, "{$name}: a number past 2^53 is a text");
                Assert::contains('binary, 3 bytes: 0xff0001', $byText['9007199254740993']['data']);
                Assert::same([null, null], [$byText[2]['first name'], $byText[2]['data']]);
            }
            foreach (['nope', 'order-items; DROP TABLE x', '', "a'b"] as $unknown) {
                Assert::same(404, $ask('db/rows', ['table' => $unknown])['status'], $unknown);
            }
            $read = $ask('db/query', [], ['sql' => 'SELECT COUNT(*) AS n FROM ' . $quoted('order-items')]);
            Assert::same([200, 'select', 1], [$read['status'], $read['type'] ?? null, $read['count'] ?? null], $read['error'] ?? '');
            Assert::same(403, $ask('db/query', [], ['sql' => 'DELETE FROM ' . $quoted('order-items')])['status']);
            // The connection isn't left read-only by the read
            $write = $ask('db/query', [], ['sql' => 'DELETE FROM ' . $quoted('order-items') . ' WHERE n = 2', 'allowWrite' => true]);
            Assert::same([200, 1], [$write['status'], $write['affected'] ?? null], $write['error'] ?? '');
            Assert::same(500, $ask('db/query', [], ['sql' => 'SELECT nothing FROM nowhere'])['status']);
            Assert::same(200, $ask('db/query', [], ['sql' => 'SELECT 1 AS one'])['status'], 'and works after one that failed');
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
            foreach ($names as $name) {
                Db::pdo()->exec('DROP TABLE ' . $quoted($name));
            }
        }
    }

    private function testStudioActivity(): void
    {
        [$dir, $ask] = self::studio();
        Live::reset();
        try {
            Live::channel('dd_studio', static fn (): bool => true);
            foreach (['{"n":9007199254740993}', '"</script> 😀"', '{"b":1,"a":{}}', null] as $payload) {
                Assert::same([200, true], [($sent = $ask('live/send', [], ['channel' => 'dd_studio', 'payload' => $payload]))['status'], $sent['registered'] ?? null], $sent['error'] ?? '');
            }
            $live = $ask('live');
            Assert::same([200, 'database', null], [$live['status'], $live['transport'], $live['error']]);
            Assert::same(['null', '{"b":1,"a":{}}', '"</script> 😀"', '{"n":9007199254740993}'], array_slice(array_column($live['events'], 'payload'), 0, 4), 'as they were sent');
            Assert::true(is_int($live['events'][0]['id']) && abs(time() - $live['events'][0]['createdAt']) < 60);
            Assert::same('dd_studio', $live['channels'][0]['name']);
        } finally {
            Live::reset();
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /** Another database of the app's: read-only reads there too, and migrations that leave the default one alone. */
    private function testStudioConnections(): void
    {
        [$dir, $ask] = self::studio();
        TestDb::open('reports');
        mkdir($dir . '/database/migrations', 0777, true);
        file_put_contents($dir . '/database/migrations/001_dd_made.php', '<?php
            use Lyn\Db\Db; use Lyn\Db\Schema;
            return ["up" => function () {
                Schema::create("dd_made", function ($t) { $t->id(); $t->string("note"); });
                Db::transaction(fn () => Db::table("dd_made")->insert(["note" => "there"]));
            }, "down" => fn () => Schema::dropIfExists("dd_made")];');
        file_put_contents($dir . '/database/migrations/002_dd_plain.sql', "CREATE TABLE dd_plain (id INTEGER);\n-- down\nDROP TABLE dd_plain;");
        try {
            $tables = Schema::tables();
            Assert::same(['default', 'reports'], array_column($ask('db/connections')['connections'], 'name'));
            Assert::same(['pending', 'pending'], array_column($ask('migrations', ['connection' => 'reports'])['migrations'], 'status'));
            Assert::same([], Schema::tables('reports'), 'reading makes no table');
            $run = $ask('migrations/run', [], ['connection' => 'reports']);
            Assert::same([200, ['001_dd_made.php', '002_dd_plain.sql']], [$run['status'], $run['applied'] ?? null], $run['error'] ?? '');
            Assert::same(['_lyn_migrations', 'dd_made', 'dd_plain'], Schema::tables('reports'));
            Assert::same($tables, Schema::tables(), 'the default database is as it was');
            $list = $ask('db/tables', ['connection' => 'reports']);
            Assert::same([$this->driver, [null, null, null]], [$list['driver'], array_column($list['tables'], 'rows')]);
            Assert::same(['there'], array_column($ask('db/rows', ['connection' => 'reports', 'table' => 'dd_made'])['items'], 'note'));
            Assert::same(404, $ask('db/rows', ['table' => 'dd_made'])['status']);
            Assert::same(403, $ask('db/query', [], ['connection' => 'reports', 'sql' => 'DELETE FROM dd_made'])['status']);
            Assert::same(1, $ask('db/query', [], ['connection' => 'reports', 'sql' => 'SELECT * FROM dd_made'])['count'] ?? null);
            $write = $ask('db/query', [], ['connection' => 'reports', 'sql' => "UPDATE dd_made SET note = 'changed'", 'allowWrite' => true]);
            Assert::same([200, 1], [$write['status'], $write['affected'] ?? null], $write['error'] ?? 'not left read-only');
            $back = $ask('migrations/rollback', [], ['connection' => 'reports']);
            Assert::same(['002_dd_plain.sql', '001_dd_made.php'], $back['rolledBack'] ?? $back);
            Assert::same([['_lyn_migrations'], $tables], [Schema::tables('reports'), Schema::tables()]);
        } finally {
            TestDb::close('reports');
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /** @return list<string> */
    private function indexNames(string $table): array
    {
        if ($this->driver === 'pgsql') {
            $rows = Db::select('SELECT indexname AS name FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ?', [$table]);
        } else {
            $rows = array_map(static fn (array $r): array => ['name' => $r['Key_name']], Db::select('SHOW INDEX FROM ' . Db::quoteIdentifier($table)));
        }
        return array_values(array_unique(array_map(static fn (array $r): string => (string) $r['name'], $rows)));
    }

    private function assertUniqueViolation(Closure $fn, string $what): void
    {
        try {
            $fn();
        } catch (PDOException $e) {
            Assert::true(in_array((string) $e->getCode(), ['23000', '23505'], true), "{$what}: SQLSTATE 23000/23505, got {$e->getCode()}: {$e->getMessage()}");
            return;
        }
        throw new RuntimeException("{$what}: expected a unique violation");
    }

    private function assertThrowsPdo(Closure $fn, string $what): void
    {
        try {
            $fn();
        } catch (PDOException $e) {
            Assert::true(true);
            return;
        }
        throw new RuntimeException("{$what}: expected a PDOException");
    }
}

final class DdAuthor extends Model
{
    protected static array $fillable = ['name', 'email', 'verified', 'settings', 'password'];
    protected static array $hidden = ['password'];
    protected static array $casts = ['is_admin' => 'bool', 'verified' => 'bool', 'settings' => 'json'];
    protected static bool $softDeletes = true;

    public function articles(): Relation { return $this->hasMany(DdArticle::class); }
}

final class DdArticle extends Model
{
    protected static array $fillable = ['dd_author_id', 'title'];

    public function author(): Relation { return $this->belongsTo(DdAuthor::class); }
    public function labels(): Relation { return $this->belongsToMany(DdLabel::class, 'dd_article_label'); }
}

final class DdLabel extends Model
{
    protected static array $fillable = ['name'];
}

final class DdGuarded extends Model
{
    protected static string $table = 'dd_authors';
}

final class DdRecordingTransport implements TransportInterface
{
    /** @var list<string> */
    public array $published = [];
    private int $id = 0;

    public function publish(string $channel, string $event, mixed $payload = null, ?int $now = null): int
    {
        $this->published[] = $channel;
        return ++$this->id;
    }

    public function since(array $channels, int $afterId = 0, int $limit = 50): array
    {
        return ['cursor' => $afterId, 'events' => []];
    }

    public function latestCursor(): int
    {
        return $this->id;
    }

    public function prune(int $olderThanSeconds = 3600, ?int $now = null): int
    {
        return 0;
    }

    public function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array
    {
        return null;
    }
}

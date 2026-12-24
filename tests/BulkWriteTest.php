<?php

declare(strict_types=1);

namespace Lyn\Tests;

use InvalidArgumentException;
use Lyn\Db\Db;
use Lyn\Db\Model;
use Lyn\Db\ModelQuery;
use Lyn\Db\Query;
use Lyn\Db\Schema;
use Lyn\Db\Table;

require_once __DIR__ . '/TestDb.php';

/** update(), increment(), decrement() and delete() refuse what they would leave out: limit, offset, join, groupBy. */
final class BulkWriteTest
{
    public function run(): void
    {
        Db::reset();
        TestDb::open();
        try {
            Schema::create('bulk_rows', static function (Table $t): void {
                $t->id();
                $t->string('kind');
                $t->integer('n')->default(1);
                $t->timestamp('deleted_at')->nullable();
            });
            foreach (['a', 'a', 'a', 'b'] as $kind) {
                Db::table('bulk_rows')->insert(['kind' => $kind]);
            }
            $this->tableQuery();
            $this->modelQuery();
            $this->whereStillWorks();
        } finally {
            Db::reset();
            TestDb::close();
        }
    }

    private function tableQuery(): void
    {
        $parts = [
            'limit' => static fn (Query $q): Query => $q->limit(1),
            'offset' => static fn (Query $q): Query => $q->offset(1),
            'join' => static fn (Query $q): Query => $q->join('bulk_rows', 'bulk_rows.id', '=', 'bulk_rows.id'),
            'groupBy' => static fn (Query $q): Query => $q->groupBy('kind'),
        ];
        $writes = [
            'update' => static fn (Query $q): int => $q->update(['n' => 9]),
            'increment' => static fn (Query $q): int => $q->increment('n'),
            'decrement' => static fn (Query $q): int => $q->decrement('n'),
            'delete' => static fn (Query $q): int => $q->delete(),
        ];
        foreach ($parts as $part => $add) {
            foreach ($writes as $method => $write) {
                $this->refused($method, $part, static fn (): int => $write($add(Db::table('bulk_rows')->where('kind', 'a'))));
            }
        }
        $this->refused('delete', 'limit', static fn (): int => Db::table('bulk_rows')->limit(0)->delete());
    }

    private function modelQuery(): void
    {
        $parts = [
            'limit' => static fn (ModelQuery $q): ModelQuery => $q->limit(1),
            'offset' => static fn (ModelQuery $q): ModelQuery => $q->offset(1),
        ];
        foreach ($parts as $part => $add) {
            $this->refused('update', $part, static fn (): int => $add(BulkRow::where('kind', 'a'))->update(['n' => 9]));
            $this->refused('update', $part, static fn (): int => $add(BulkRow::where('kind', 'a'))->delete()); // sets deleted_at
            $this->refused('delete', $part, static fn (): int => $add(BulkRow::where('kind', 'a'))->forceDelete());
        }
    }

    private function whereStillWorks(): void
    {
        $rows = static fn (): Query => Db::table('bulk_rows')->where('kind', 'a');
        Assert::same(3, $rows()->orderBy('id')->update(['n' => 5]), 'an order alone changes nothing');
        Assert::same(3, $rows()->increment('n', 2), 'increment');
        Assert::same(3, $rows()->decrement('n'), 'decrement');
        Assert::same([6, 6, 6], array_map(intval(...), $rows()->pluck('n')), 'the three rows changed');
        $ids = $rows()->orderBy('id')->limit(1)->pluck('id');
        Assert::same(1, Db::table('bulk_rows')->whereIn('id', $ids)->delete(), 'the way the error names');
        Assert::same(2, $rows()->count(), 'one row went');
        Assert::same(2, BulkRow::where('kind', 'a')->delete(), 'a soft delete with where');
        Assert::same(2, $rows()->whereNotNull('deleted_at')->count(), 'both are marked');
        Assert::same(2, BulkRow::onlyTrashed()->forceDelete(), 'emptying the trash takes the two rows in it');
        Assert::same(1, Db::table('bulk_rows')->where('kind', 'b')->count(), 'and leaves the others');
        // An OR stays inside the scope: `a OR b AND deleted_at IS NOT NULL` would take rows that aren't in the trash
        Db::table('bulk_rows')->insert([['kind' => 'c', 'deleted_at' => null], ['kind' => 'd', 'deleted_at' => '2026-01-01 00:00:00']]);
        $either = static fn (ModelQuery $q): ModelQuery => $q->where('kind', 'c')->orWhere('kind', 'd');
        Assert::same(1, $either(BulkRow::query())->count(), 'the deleted row stays out of an OR');
        Assert::same(1, $either(BulkRow::onlyTrashed())->forceDelete(), 'only the one in the trash');
        Assert::same(1, Db::table('bulk_rows')->where('kind', 'c')->count(), 'the other one is still there');
    }

    /** @param callable(): int $write */
    private function refused(string $method, string $part, callable $write): void
    {
        $said = '';
        try {
            $write();
        } catch (InvalidArgumentException $e) {
            $said = $e->getMessage();
        }
        Assert::contains("{$method}() can't follow {$part}()", $said, "{$method} after {$part} is refused");
        Assert::contains('whereIn', $said, 'the error names the way out');
        $rows = Db::table('bulk_rows')->where('kind', 'a')->whereNull('deleted_at')->where('n', 1);
        Assert::same(3, $rows->count(), "{$method} after {$part} changed nothing");
    }
}

final class BulkRow extends Model
{
    protected static array $fillable = ['kind', 'n'];
    protected static bool $softDeletes = true;
    protected static bool $timestamps = false;
}

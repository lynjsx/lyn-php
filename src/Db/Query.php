<?php

declare(strict_types=1);

namespace Lyn\Db;

use Closure;
use InvalidArgumentException;
use Lyn\Live\Live;

/**
 * SQL-injection-hardened fluent query builder.
 *
 * Every table and column identifier is strictly validated; every value is bound via PDO prepared statements.
 */
final class Query
{
    private const OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE', 'ILIKE', 'NOT ILIKE'];

    /** @var list<string> */
    private array $columns = ['*'];

    private bool $distinct = false;

    /** @var list<array{type: string, table: string, first: string, op: string, second: string}> */
    private array $joins = [];

    /** @var list<array{bool: string, sql: string, bindings: list<mixed>}> */
    private array $wheres = [];

    /** @var array<string, int|string> simple AND equality wheres (for live() row-channel tracking) */
    private array $eqWheres = [];

    /** Set once any condition is joined with OR: the equalities above then no longer bound the rows touched. */
    private bool $hasOr = false;

    /** @var list<string> */
    private array $groups = [];

    /** @var list<string> the groupBy() columns as given, unquoted */
    private array $groupNames = [];

    /** @var list<array{column: string, direction: string}> */
    private array $orders = [];

    private ?int $limitValue = null;
    private ?int $offsetValue = null;
    private ?string $lockMode = null;

    /** @param bool $exactName the table is named $table to the letter (see of()): its name isn't checked, only quoted */
    public function __construct(
        private readonly string $table,
        private readonly string $connection = 'default',
        private readonly bool $exactName = false,
    ) {
        $this->from(); // Validate table name immediately
    }

    /**
     * A query on a table that exists, whatever it is called ("order-items", "my.table"): for tools that show every
     * table. The name is quoted, not checked, so take it from Schema::tables().
     *
     * @internal
     */
    public static function of(string $table, string $connection = 'default'): self
    {
        return new self($table, $connection, exactName: true);
    }

    private function from(): string
    {
        return $this->exactName ? Db::quoteName($this->table, $this->connection) : Db::quoteIdentifier($this->table, $this->connection);
    }

    /**
     * @param string|list<string> $columns
     */
    public function select(string|array ...$columns): self
    {
        $list = [];
        foreach ($columns as $col) {
            if (is_array($col)) {
                foreach ($col as $c) {
                    $list[] = $c;
                }
            } else {
                $list[] = $col;
            }
        }
        $clone = clone $this;
        $clone->columns = $list === [] ? ['*'] : $list;
        return $clone;
    }

    public function distinct(): self
    {
        $clone = clone $this;
        $clone->distinct = true;
        return $clone;
    }

    /**
     * Adds a WHERE condition:
     *   ->where('status', 'active')
     *   ->where('age', '>=', 18)
     *   ->where(fn(Query $q) => $q->where('a', 1)->orWhere('b', 2))
     */
    public function where(string|Closure $column, mixed $operator = null, mixed $value = null, string $boolean = 'AND'): self
    {
        $bool = strtoupper($boolean) === 'OR' ? 'OR' : 'AND';
        $clone = clone $this;
        $clone->hasOr = $this->hasOr || $bool === 'OR';

        if ($column instanceof Closure) {
            // A group ANDed on only narrows the rows, so the equalities tracked so far still hold; an ORed
            // group sets hasOr above
            $sub = new self($this->table, $this->connection, $this->exactName);
            $returned = $column($sub);
            if ($returned instanceof self) {
                $sub = $returned;
            }
            if ($sub->wheres !== []) {
                [$subSql, $subBindings] = $sub->compileWheres();
                $clone->wheres[] = ['bool' => $bool, 'sql' => '(' . $subSql . ')', 'bindings' => $subBindings];
            }
            return $clone;
        }

        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }

        $op = strtoupper(trim((string) $operator));
        if (!in_array($op, self::OPERATORS, true)) {
            throw new InvalidArgumentException("Unsupported SQL operator: '{$operator}'");
        }

        $qCol = Db::quoteIdentifier($column, $this->connection);
        if (is_array($value)) {
            // PDO would bind the string "Array" (with a warning) and match nothing, or the wrong rows
            throw new InvalidArgumentException("where('{$column}') was given an array: use whereIn() to match a list of values");
        }
        if ($value === null && ($op === '=' || $op === '!=' || $op === '<>')) {
            $clone->wheres[] = ['bool' => $bool, 'sql' => $qCol . ($op === '=' ? ' IS NULL' : ' IS NOT NULL'), 'bindings' => []];
            return $clone;
        }

        $clone->wheres[] = ['bool' => $bool, 'sql' => "{$qCol} {$op} ?", 'bindings' => [$value]];
        if ($bool === 'AND' && $op === '=' && (is_int($value) || is_string($value))) {
            $colName = str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column;
            $clone->eqWheres[$colName] = $value;
        }
        return $clone;
    }

    /**
     * The same conditions as one group in brackets, so that what is added next holds for all of them:
     * `a OR b AND deleted_at IS NULL` also finds deleted rows with a.
     *
     * @internal
     */
    public function together(): self
    {
        if (!$this->hasOr) {
            return $this;
        }
        [$sql, $bindings] = $this->compileWheres();
        $clone = clone $this;
        $clone->wheres = [['bool' => 'AND', 'sql' => '(' . $sql . ')', 'bindings' => $bindings]];
        return $clone;
    }

    public function orWhere(string|Closure $column, mixed $operator = null, mixed $value = null): self
    {
        if (func_num_args() === 2 && is_string($column)) {
            return $this->where($column, '=', $operator, 'OR');
        }
        return $this->where($column, $operator, $value, 'OR');
    }

    /** @param list<mixed> $values */
    public function whereIn(string $column, array $values, string $boolean = 'AND', bool $not = false): self
    {
        $bool = strtoupper($boolean) === 'OR' ? 'OR' : 'AND';
        $clone = clone $this;
        $clone->hasOr = $this->hasOr || $bool === 'OR';
        $qCol = Db::quoteIdentifier($column, $this->connection);

        if ($values === []) {
            // Safe SQL for empty list: IN () is a syntax error in SQL
            $clone->wheres[] = ['bool' => $bool, 'sql' => $not ? '1 = 1' : '1 = 0', 'bindings' => []];
            return $clone;
        }

        $values = array_values($values);
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $op = $not ? 'NOT IN' : 'IN';
        $clone->wheres[] = ['bool' => $bool, 'sql' => "{$qCol} {$op} ({$placeholders})", 'bindings' => $values];
        return $clone;
    }

    /** @param list<mixed> $values */
    public function whereNotIn(string $column, array $values, string $boolean = 'AND'): self
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    public function whereNull(string $column, string $boolean = 'AND', bool $not = false): self
    {
        $bool = strtoupper($boolean) === 'OR' ? 'OR' : 'AND';
        $clone = clone $this;
        $clone->hasOr = $this->hasOr || $bool === 'OR';
        $qCol = Db::quoteIdentifier($column, $this->connection);
        $clone->wheres[] = ['bool' => $bool, 'sql' => $qCol . ($not ? ' IS NOT NULL' : ' IS NULL'), 'bindings' => []];
        return $clone;
    }

    public function whereNotNull(string $column, string $boolean = 'AND'): self
    {
        return $this->whereNull($column, $boolean, true);
    }

    public function join(string $table, string $first, string $operator, string $second, string $type = 'INNER'): self
    {
        $op = strtoupper(trim($operator));
        if (!in_array($op, self::OPERATORS, true)) {
            throw new InvalidArgumentException("Unsupported join operator: '{$operator}'");
        }
        $type = strtoupper($type);
        if (!in_array($type, ['INNER', 'LEFT', 'RIGHT', 'CROSS'], true)) {
            throw new InvalidArgumentException("Unsupported join type: '{$type}'");
        }
        $clone = clone $this;
        $clone->joins[] = [
            'type' => $type,
            'table' => Db::quoteIdentifier($table, $this->connection),
            'first' => Db::quoteIdentifier($first, $this->connection),
            'op' => $op,
            'second' => Db::quoteIdentifier($second, $this->connection),
        ];
        return $clone;
    }

    public function leftJoin(string $table, string $first, string $operator, string $second): self
    {
        return $this->join($table, $first, $operator, $second, 'LEFT');
    }

    public function groupBy(string ...$columns): self
    {
        $clone = clone $this;
        foreach ($columns as $col) {
            $clone->groups[] = Db::quoteIdentifier($col, $this->connection);
            $clone->groupNames[] = $col;
        }
        return $clone;
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $dir = strtoupper(trim($direction));
        if ($dir !== 'ASC' && $dir !== 'DESC') {
            throw new InvalidArgumentException("Order direction must be ASC or DESC, got '{$direction}'");
        }
        $clone = clone $this;
        $clone->orders[] = ['column' => Db::quoteIdentifier($column, $this->connection), 'direction' => $dir];
        return $clone;
    }

    public function limit(int $limit): self
    {
        if ($limit < 0) {
            throw new InvalidArgumentException('Limit must be non-negative');
        }
        $clone = clone $this;
        $clone->limitValue = $limit;
        return $clone;
    }

    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new InvalidArgumentException('Offset must be non-negative');
        }
        $clone = clone $this;
        $clone->offsetValue = $offset;
        return $clone;
    }

    /**
     * Pessimistic row-level exclusive lock (emits `FOR UPDATE` on MySQL/PostgreSQL;
     * on SQLite pair with `Db::transaction(..., immediate: true)`).
     */
    public function lockForUpdate(): self
    {
        $clone = clone $this;
        $clone->lockMode = 'FOR UPDATE';
        return $clone;
    }

    /**
     * Pessimistic row-level shared lock (emits `FOR SHARE` on PostgreSQL, `LOCK IN SHARE MODE` on MySQL/MariaDB).
     */
    public function sharedLock(): self
    {
        $clone = clone $this;
        $clone->lockMode = 'FOR SHARE';
        return $clone;
    }

    /** @return list<array<string, mixed>> */
    public function get(): array
    {
        if (Live::isTrackingReads()) {
            Live::recordRead($this->table, $this->trackedWheres());
        }
        [$sql, $bindings] = $this->toSql();
        return Db::select($sql, $bindings, $this->connection);
    }

    /** @return array<string, mixed>|null */
    public function first(): ?array
    {
        $rows = $this->limit(1)->get();
        return $rows[0] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function find(int|string $id, string $primaryKey = 'id'): ?array
    {
        return $this->where($primaryKey, $id)->first();
    }

    public function value(string $column): mixed
    {
        $row = $this->select($column)->first();
        if ($row === null) {
            return null;
        }
        $key = str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column;
        return $row[$key] ?? null;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function pluck(string $column, ?string $keyColumn = null): array
    {
        $cols = $keyColumn !== null ? [$column, $keyColumn] : [$column];
        $rows = $this->select($cols)->get();
        $valKey = str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column;
        $idxKey = $keyColumn !== null && str_contains($keyColumn, '.')
            ? substr($keyColumn, strrpos($keyColumn, '.') + 1)
            : $keyColumn;

        $out = [];
        foreach ($rows as $row) {
            if ($idxKey !== null) {
                $out[(string) $row[$idxKey]] = $row[$valKey] ?? null;
            } else {
                $out[] = $row[$valKey] ?? null;
            }
        }
        return $out;
    }

    public function count(string $column = '*'): int
    {
        if (Live::isTrackingReads()) {
            Live::recordRead($this->table, $this->trackedWheres());
        }
        if ($this->distinct || $this->groups !== []) {
            // COUNT(*) on the same FROM would count the rows before DISTINCT or GROUP BY, so paginate() totals
            // came out too high: count the rows the query itself returns instead
            $sub = clone $this;
            $sub->orders = [];
            $sub->limitValue = null;
            $sub->offsetValue = null;
            $sub->lockMode = null;
            if ($this->columns === ['*'] && $this->groups !== []) {
                // SELECT * with GROUP BY is refused by PostgreSQL and MySQL's ONLY_FULL_GROUP_BY: one row per group
                $sub->columns = $this->groupNames;
            } elseif ($column !== '*' && $this->columns === ['*']) {
                $sub->columns = [$column];
            }
            [$subSql, $bindings] = $sub->toSql();
            $sql = 'SELECT COUNT(*) AS _lyn_count FROM (' . $subSql . ') AS ' . Db::quoteIdentifier('_lyn_sub', $this->connection);
        } else {
            $qCol = $column === '*' ? '*' : Db::quoteIdentifier($column, $this->connection);
            [$whereSql, $bindings] = $this->compileWheres();
            $sql = 'SELECT COUNT(' . $qCol . ') AS _lyn_count FROM ' . $this->from();
            $sql .= $this->compileJoins();
            if ($whereSql !== '') {
                $sql .= ' WHERE ' . $whereSql;
            }
        }
        $row = Db::selectOne($sql, $bindings, $this->connection);
        return (int) ($row['_lyn_count'] ?? 0);
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    /**
     * Paginates results safely (clamping page >= 1 and perPage >= 1).
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, lastPage: int, hasMore: bool}
     */
    public function paginate(int $perPage = 15, int $page = 1): array
    {
        $perPage = max(1, min(1000, $perPage));
        // A page past PHP_INT_MAX / perPage would overflow the offset to a float (a TypeError), e.g. ?page=9223372036854775807
        $page = max(1, min($page, intdiv(PHP_INT_MAX, $perPage)));
        $total = $this->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $items = $this->limit($perPage)->offset(($page - 1) * $perPage)->get();

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'lastPage' => $lastPage,
            'hasMore' => $page < $lastPage,
        ];
    }

    /**
     * Inserts one row or a list of rows.
     *
     * @param array<string, mixed>|list<array<string, mixed>> $data
     */
    public function insert(array $data): int
    {
        $affected = $this->insertRows($data);
        if ($affected > 0 && Live::hasWatchers()) {
            Live::notifyTable($this->table, 'insert', ['rows' => $affected], $this->connection);
        }
        return $affected;
    }

    /**
     * Inserts one row and returns its auto-increment ID.
     *
     * @param array<string, mixed> $data
     */
    public function insertGetId(array $data): string
    {
        $this->insertRows($data);
        $id = (string) Db::pdo($this->connection)->lastInsertId();
        if (Live::hasWatchers()) {
            Live::notifyTable($this->table, 'insert', ['id' => $id], $this->connection);
        }
        return $id;
    }

    /** @param array<string, mixed>|list<array<string, mixed>> $data */
    private function insertRows(array $data): int
    {
        if ($data === []) {
            return 0;
        }
        $rows = array_is_list($data) ? $data : [$data];
        $first = $rows[0];
        if (!is_array($first) || $first === []) {
            throw new InvalidArgumentException('Insert data must be a non-empty associative array or list of rows');
        }
        $keys = array_keys($first);
        $qCols = array_map(fn (string $k): string => Db::quoteIdentifier($k, $this->connection), $keys);
        $rowPlaceholder = '(' . implode(', ', array_fill(0, count($keys), '?')) . ')';

        $bindings = [];
        $tuples = [];
        foreach ($rows as $row) {
            $tuples[] = $rowPlaceholder;
            foreach ($keys as $k) {
                $bindings[] = $row[$k] ?? null;
            }
        }

        $sql = 'INSERT INTO ' . $this->from()
            . ' (' . implode(', ', $qCols) . ') VALUES ' . implode(', ', $tuples);
        return Db::statement($sql, $bindings, $this->connection);
    }

    /**
     * Updates matching rows.
     *
     * @param array<string, mixed> $data
     */
    public function update(array $data): int
    {
        $this->onlyWheres('update');
        if ($data === []) {
            return 0;
        }
        $sets = [];
        $bindings = [];
        foreach ($data as $col => $val) {
            $sets[] = Db::quoteIdentifier((string) $col, $this->connection) . ' = ?';
            $bindings[] = $val;
        }
        [$whereSql, $whereBindings] = $this->compileWheres();
        $sql = 'UPDATE ' . $this->from() . ' SET ' . implode(', ', $sets);
        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
        }
        $affected = Db::statement($sql, array_merge($bindings, $whereBindings), $this->connection);
        if ($affected > 0 && Live::hasWatchers()) {
            $ctx = ['rows' => $affected];
            if ($this->trackedWheres() !== []) {
                $ctx['where'] = $this->trackedWheres();
            }
            Live::notifyTable($this->table, 'update', $ctx, $this->connection);
        }
        return $affected;
    }

    public function increment(string $column, int|float $amount = 1): int
    {
        $this->onlyWheres('increment');
        $qCol = Db::quoteIdentifier($column, $this->connection);
        [$whereSql, $whereBindings] = $this->compileWheres();
        $sql = 'UPDATE ' . $this->from() . " SET {$qCol} = {$qCol} + ?";
        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
        }
        $affected = Db::statement($sql, array_merge([$amount], $whereBindings), $this->connection);
        if ($affected > 0 && Live::hasWatchers()) {
            $ctx = ['rows' => $affected];
            if ($this->trackedWheres() !== []) {
                $ctx['where'] = $this->trackedWheres();
            }
            Live::notifyTable($this->table, 'update', $ctx, $this->connection);
        }
        return $affected;
    }

    public function decrement(string $column, int|float $amount = 1): int
    {
        $this->onlyWheres('decrement');
        return $this->increment($column, -$amount);
    }

    public function delete(): int
    {
        $this->onlyWheres('delete');
        [$whereSql, $whereBindings] = $this->compileWheres();
        $sql = 'DELETE FROM ' . $this->from();
        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
        }
        $affected = Db::statement($sql, $whereBindings, $this->connection);
        if ($affected > 0 && Live::hasWatchers()) {
            $ctx = ['rows' => $affected];
            if ($this->trackedWheres() !== []) {
                $ctx['where'] = $this->trackedWheres();
            }
            Live::notifyTable($this->table, 'delete', $ctx, $this->connection);
        }
        return $affected;
    }

    /**
     * Inserts or updates on conflict (SQLite/PostgreSQL ON CONFLICT, MySQL ON DUPLICATE KEY UPDATE).
     *
     * @param array<string, mixed> $data
     * @param list<string> $uniqueBy
     * @param list<string>|null $updateColumns defaults to all non-unique columns
     */
    public function upsert(array $data, array $uniqueBy, ?array $updateColumns = null): int
    {
        if ($data === [] || $uniqueBy === []) {
            throw new InvalidArgumentException('Upsert requires non-empty $data and $uniqueBy columns');
        }
        $keys = array_keys($data);
        $qCols = array_map(fn (string $k): string => Db::quoteIdentifier($k, $this->connection), $keys);
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        $updateCols = $updateColumns ?? array_values(array_diff($keys, $uniqueBy));
        $driver = Db::driver($this->connection);

        if ($driver === 'sqlsrv') {
            $qTable = $this->from();
            $sourceCols = implode(', ', array_map(static fn (string $q): string => "? AS {$q}", $qCols));
            $onClause = implode(' AND ', array_map(function (string $c): string {
                $q = Db::quoteIdentifier($c, $this->connection);
                return "[t].{$q} = [s].{$q}";
            }, $uniqueBy));
            $merge = "MERGE INTO {$qTable} WITH (HOLDLOCK) AS [t] USING (SELECT {$sourceCols}) AS [s] ON ({$onClause})";
            if ($updateCols !== []) {
                $setClause = implode(', ', array_map(function (string $c): string {
                    $q = Db::quoteIdentifier($c, $this->connection);
                    return "[t].{$q} = [s].{$q}";
                }, $updateCols));
                $merge .= " WHEN MATCHED THEN UPDATE SET {$setClause}";
            }
            $srcVals = implode(', ', array_map(static fn (string $q): string => "[s].{$q}", $qCols));
            $merge .= ' WHEN NOT MATCHED THEN INSERT (' . implode(', ', $qCols) . ") VALUES ({$srcVals});";
            return Db::statement($merge, array_values($data), $this->connection);
        }

        $sql = 'INSERT INTO ' . $this->from()
            . ' (' . implode(', ', $qCols) . ") VALUES ({$placeholders})";

        if ($driver === 'mysql') {
            $updates = array_map(function (string $c): string {
                $q = Db::quoteIdentifier($c, $this->connection);
                return "{$q} = VALUES({$q})";
            }, $updateCols);
            if ($updates === []) {
                // Nothing to update, like ON CONFLICT DO NOTHING: MySQL has no such clause, so set a key to itself
                $q = Db::quoteIdentifier($uniqueBy[0], $this->connection);
                $updates = ["{$q} = {$q}"];
            }
            $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);
        } else {
            $qUnique = array_map(fn (string $c): string => Db::quoteIdentifier($c, $this->connection), $uniqueBy);
            if ($updateCols === []) {
                $sql .= ' ON CONFLICT (' . implode(', ', $qUnique) . ') DO NOTHING';
            } else {
                $updates = array_map(function (string $c): string {
                    $q = Db::quoteIdentifier($c, $this->connection);
                    return "{$q} = excluded.{$q}";
                }, $updateCols);
                $sql .= ' ON CONFLICT (' . implode(', ', $qUnique) . ') DO UPDATE SET ' . implode(', ', $updates);
            }
        }

        return Db::statement($sql, array_values($data), $this->connection);
    }

    /**
     * Builds the SELECT SQL and bindings (useful for debugging and tests).
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function toSql(): array
    {
        $driver = Db::driver($this->connection);
        $cols = array_map(fn (string $c): string => Db::quoteIdentifier($c, $this->connection), $this->columns);
        $top = ($driver === 'sqlsrv' && $this->limitValue !== null && $this->offsetValue === null && $this->orders === [])
            ? 'TOP ' . $this->limitValue . ' '
            : '';
        $sql = 'SELECT ' . ($this->distinct ? 'DISTINCT ' : '') . $top . implode(', ', $cols)
            . ' FROM ' . $this->from();
        if ($driver === 'sqlsrv' && $this->lockMode !== null) {
            $sql .= $this->lockMode === 'FOR UPDATE' ? ' WITH (UPDLOCK, ROWLOCK)' : ' WITH (HOLDLOCK, ROWLOCK)';
        }
        $sql .= $this->compileJoins();

        [$whereSql, $bindings] = $this->compileWheres();
        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
        }
        if ($this->groups !== []) {
            $sql .= ' GROUP BY ' . implode(', ', $this->groups);
        }
        if ($this->orders !== []) {
            $parts = array_map(static fn (array $o): string => "{$o['column']} {$o['direction']}", $this->orders);
            $sql .= ' ORDER BY ' . implode(', ', $parts);
        }
        if ($driver === 'sqlsrv') {
            if ($top === '' && ($this->limitValue !== null || $this->offsetValue !== null)) {
                if ($this->orders === []) {
                    $sql .= ' ORDER BY (SELECT NULL)';
                }
                $sql .= ' OFFSET ' . ($this->offsetValue ?? 0) . ' ROWS';
                if ($this->limitValue !== null) {
                    $sql .= ' FETCH NEXT ' . $this->limitValue . ' ROWS ONLY';
                }
            }
        } else {
            if ($this->limitValue !== null) {
                $sql .= ' LIMIT ' . $this->limitValue;
            }
            if ($this->offsetValue !== null) {
                $sql .= ' OFFSET ' . $this->offsetValue;
            }
            if ($this->lockMode !== null && $driver !== 'sqlite') {
                // MariaDB has no FOR SHARE; LOCK IN SHARE MODE works there and on every MySQL
                $sql .= ' ' . ($driver === 'mysql' && $this->lockMode === 'FOR SHARE' ? 'LOCK IN SHARE MODE' : $this->lockMode);
            }
        }

        return [$sql, $bindings];
    }

    /**
     * The column = value pairs that bound every row this query reads or writes, for live() row channels.
     * Empty once an OR is involved: `id = 1 OR id = 2` touches row 2 too, so only the table channel is safe.
     *
     * @return array<string, int|string>
     */
    private function trackedWheres(): array
    {
        return $this->hasOr ? [] : $this->eqWheres;
    }

    private function compileJoins(): string
    {
        if ($this->joins === []) {
            return '';
        }
        $sql = '';
        foreach ($this->joins as $j) {
            $sql .= " {$j['type']} JOIN {$j['table']} ON {$j['first']} {$j['op']} {$j['second']}";
        }
        return $sql;
    }

    /**
     * An UPDATE or DELETE has only the where conditions: a limit, offset, join or group left out without a word
     * would change every matching row.
     */
    private function onlyWheres(string $method): void
    {
        $part = match (true) {
            $this->joins !== [] => 'join',
            $this->groups !== [] => 'groupBy',
            $this->limitValue !== null => 'limit',
            $this->offsetValue !== null => 'offset',
            default => null,
        };
        if ($part !== null) {
            throw new InvalidArgumentException("{$method}() can't follow {$part}(), which it would leave out: "
                . "pick the rows first, for example \$ids = \$query->pluck('id'), then whereIn('id', \$ids)->{$method}()");
        }
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function compileWheres(): array
    {
        if ($this->wheres === []) {
            return ['', []];
        }
        $parts = [];
        $bindings = [];
        foreach ($this->wheres as $i => $w) {
            $parts[] = ($i === 0 ? '' : $w['bool'] . ' ') . $w['sql'];
            foreach ($w['bindings'] as $b) {
                $bindings[] = $b;
            }
        }
        return [implode(' ', $parts), $bindings];
    }
}

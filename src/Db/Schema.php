<?php

declare(strict_types=1);

namespace Lyn\Db;

use Closure;

/**
 * Cross-driver DDL and schema introspection (SQLite, MySQL, PostgreSQL, SQL Server).
 */
final class Schema
{
    /**
     * Creates a table if it does not already exist (or strictly if $ifNotExists is false).
     *
     * @param Closure(Table): void $definition
     */
    public static function create(string $table, Closure $definition, bool $ifNotExists = false, string $connection = 'default'): void
    {
        $blueprint = new Table($table, $connection);
        $definition($blueprint);
        $statements = $blueprint->toSql($ifNotExists);
        Db::statement(array_shift($statements), [], $connection);
        if ($statements === []) {
            return;
        }
        // CREATE INDEX IF NOT EXISTS waits on PostgreSQL for every open transaction that wrote to the table, also when the
        // index is there: an app that says it with each request would stand still behind a long one
        $there = $ifNotExists && Db::driver($connection) === 'pgsql' ? self::indexes($table, $connection) : [];
        foreach ($blueprint->indexNames() as $i => $name) {
            if (!in_array($name, $there, true)) {
                Db::statement($statements[$i], [], $connection);
            }
        }
    }

    /** @return list<string> the names of a table's indexes on PostgreSQL */
    private static function indexes(string $table, string $connection): array
    {
        return array_column(Db::select(
            'SELECT c.relname AS name FROM pg_catalog.pg_index i JOIN pg_catalog.pg_class c ON c.oid = i.indexrelid WHERE i.indrelid = to_regclass(?)',
            [Db::quoteIdentifier($table, $connection)],
            $connection,
        ), 'name');
    }

    public static function dropIfExists(string $table, string $connection = 'default'): void
    {
        $q = Db::quoteIdentifier($table, $connection);
        Db::statement("DROP TABLE IF EXISTS {$q}", [], $connection);
    }

    public static function hasTable(string $table, string $connection = 'default'): bool
    {
        return in_array($table, self::tables($connection), true);
    }

    /**
     * Lists all user tables in the database.
     *
     * @return list<string>
     */
    public static function tables(string $connection = 'default'): array
    {
        $driver = Db::driver($connection);
        $rows = match ($driver) {
            'sqlite' => Db::select(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
                [],
                $connection,
            ),
            // current_schema(): the first schema on the search_path, where CREATE TABLE puts an unqualified table
            'pgsql' => Db::select(
                'SELECT tablename AS name FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename',
                [],
                $connection,
            ),
            'mysql' => Db::select('SHOW TABLES', [], $connection),
            'sqlsrv' => Db::select(
                "SELECT TABLE_NAME AS name FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
                [],
                $connection,
            ),
            default => [],
        };

        $names = [];
        foreach ($rows as $row) {
            $first = reset($row);
            if (is_string($first)) {
                $names[] = $first;
            }
        }
        return $names;
    }

    /**
     * Lists columns of a table (for schema inspection and Lyn Studio). `pk`: part of the primary key, which may have
     * several columns.
     *
     * @return list<array{name: string, type: string, nullable: bool, default: mixed, pk: bool}>
     */
    public static function columns(string $table, string $connection = 'default'): array
    {
        // "schema.table", or a table whose own name has a dot (or anything else) in it
        $q = str_contains($table, '.') && !self::hasTable($table, $connection)
            ? Db::quoteIdentifier($table, $connection) : Db::quoteName($table, $connection);
        $driver = Db::driver($connection);

        if ($driver === 'sqlite') {
            $rows = Db::select("PRAGMA table_info({$q})", [], $connection);
            return array_map(static fn (array $r): array => [
                'name' => (string) $r['name'],
                'type' => (string) $r['type'],
                'nullable' => ((int) $r['notnull']) === 0,
                'default' => $r['dflt_value'],
                'pk' => ((int) $r['pk']) > 0,
            ], $rows);
        }

        if ($driver === 'pgsql') {
            // The key is read from pg_constraint, which everybody may read: information_schema.table_constraints has
            // none of a table's for a user who may only select from it. (conkey leaves out the columns of INCLUDE)
            $rows = Db::select(
                <<<'SQL'
                    SELECT c.column_name, c.data_type, c.is_nullable, c.column_default,
                        CASE WHEN EXISTS (
                            SELECT 1 FROM pg_catalog.pg_constraint k
                            JOIN pg_catalog.pg_class t ON t.oid = k.conrelid
                            JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
                            JOIN pg_catalog.pg_attribute a ON a.attrelid = t.oid AND a.attnum = ANY (k.conkey)
                            WHERE k.contype = 'p' AND n.nspname = c.table_schema AND t.relname = c.table_name AND a.attname = c.column_name
                        ) THEN 1 ELSE 0 END AS is_pk
                    FROM information_schema.columns c
                    WHERE c.table_schema = current_schema() AND c.table_name = ?
                    ORDER BY c.ordinal_position
                    SQL,
                [$table],
                $connection,
            );
            return array_map(static fn (array $r): array => [
                'name' => (string) $r['column_name'],
                'type' => (string) $r['data_type'],
                'nullable' => strtoupper((string) $r['is_nullable']) === 'YES',
                'default' => $r['column_default'],
                'pk' => (int) $r['is_pk'] === 1,
            ], $rows);
        }

        if ($driver === 'sqlsrv') {
            // sys.indexes shows a table's key to whoever has any permission on the table, SELECT too
            $rows = Db::select(
                <<<'SQL'
                    SELECT c.COLUMN_NAME, c.DATA_TYPE, c.IS_NULLABLE, c.COLUMN_DEFAULT,
                        CASE WHEN EXISTS (
                            SELECT 1 FROM sys.indexes i
                            JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
                            JOIN sys.columns k ON k.object_id = ic.object_id AND k.column_id = ic.column_id
                            JOIN sys.tables t ON t.object_id = i.object_id
                            JOIN sys.schemas s ON s.schema_id = t.schema_id
                            WHERE i.is_primary_key = 1 AND s.name = c.TABLE_SCHEMA AND t.name = c.TABLE_NAME AND k.name = c.COLUMN_NAME
                        ) THEN 1 ELSE 0 END AS IS_PK
                    FROM INFORMATION_SCHEMA.COLUMNS c
                    WHERE c.TABLE_NAME = ?
                    ORDER BY c.ORDINAL_POSITION
                    SQL,
                [$table],
                $connection,
            );
            return array_map(static fn (array $r): array => [
                'name' => (string) $r['COLUMN_NAME'],
                'type' => (string) $r['DATA_TYPE'],
                'nullable' => strtoupper((string) $r['IS_NULLABLE']) === 'YES',
                'default' => $r['COLUMN_DEFAULT'],
                'pk' => (int) $r['IS_PK'] === 1,
            ], $rows);
        }

        $rows = Db::select("SHOW COLUMNS FROM {$q}", [], $connection);
        // PRI isn't always the primary key: in a table without one, a unique column that can't be null is shown so
        $key = in_array('PRI', array_column($rows, 'Key'), true)
            ? array_column(Db::select("SHOW KEYS FROM {$q} WHERE Key_name = 'PRIMARY'", [], $connection), 'Column_name') : [];
        return array_map(static fn (array $r): array => [
            'name' => (string) $r['Field'],
            'type' => (string) $r['Type'],
            'nullable' => strtoupper((string) $r['Null']) === 'YES',
            'default' => $r['Default'],
            'pk' => in_array($r['Field'], $key, true),
        ], $rows);
    }
}

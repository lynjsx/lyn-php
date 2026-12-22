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
        foreach ($blueprint->toSql($ifNotExists) as $sql) {
            Db::statement($sql, [], $connection);
        }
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
     * Lists columns of a table (for schema inspection and Lyn Studio).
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
            $rows = Db::select(
                "SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position",
                [$table],
                $connection,
            );
            return array_map(static fn (array $r): array => [
                'name' => (string) $r['column_name'],
                'type' => (string) $r['data_type'],
                'nullable' => strtoupper((string) $r['is_nullable']) === 'YES',
                'default' => $r['column_default'],
                'pk' => false,
            ], $rows);
        }

        if ($driver === 'sqlsrv') {
            $rows = Db::select(
                "SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? ORDER BY ORDINAL_POSITION",
                [$table],
                $connection,
            );
            return array_map(static fn (array $r): array => [
                'name' => (string) $r['COLUMN_NAME'],
                'type' => (string) $r['DATA_TYPE'],
                'nullable' => strtoupper((string) $r['IS_NULLABLE']) === 'YES',
                'default' => $r['COLUMN_DEFAULT'],
                'pk' => false,
            ], $rows);
        }

        $rows = Db::select("SHOW COLUMNS FROM {$q}", [], $connection);
        return array_map(static fn (array $r): array => [
            'name' => (string) $r['Field'],
            'type' => (string) $r['Type'],
            'nullable' => strtoupper((string) $r['Null']) === 'YES',
            'default' => $r['Default'],
            'pk' => strtoupper((string) $r['Key']) === 'PRI',
        ], $rows);
    }
}

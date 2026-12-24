<?php

declare(strict_types=1);

namespace Lyn\Db;

/**
 * Fluent table schema definition passed to Schema::create().
 *
 *     Schema::create('users', function (Table $t): void {
 *         $t->id();
 *         $t->string('email')->unique();
 *         $t->string('password');
 *         $t->string('role')->default('member');
 *         $t->timestamps();
 *     });
 */
final class Table
{
    /** @var list<ColumnDef> */
    private array $columns = [];

    /** @var list<array{columns: list<string>, unique: bool, name: ?string}> */
    private array $indexes = [];

    /** @var list<array{column: string, refTable: string, refColumn: string, onDelete: string}> */
    private array $foreignKeys = [];

    public function __construct(
        private readonly string $name,
        private readonly string $connection = 'default',
    ) {
        Db::quoteIdentifier($name, $connection);
    }

    public function id(string $column = 'id'): ColumnDef
    {
        return $this->add($column, 'id');
    }

    public function string(string $column, int $length = 255): ColumnDef
    {
        return $this->add($column, 'string', $length);
    }

    public function text(string $column): ColumnDef
    {
        return $this->add($column, 'text');
    }

    public function integer(string $column): ColumnDef
    {
        return $this->add($column, 'integer');
    }

    public function float(string $column): ColumnDef
    {
        return $this->add($column, 'float');
    }

    public function boolean(string $column): ColumnDef
    {
        return $this->add($column, 'boolean');
    }

    public function timestamp(string $column): ColumnDef
    {
        return $this->add($column, 'timestamp');
    }

    public function json(string $column): ColumnDef
    {
        return $this->add($column, 'json');
    }

    public function timestamps(): void
    {
        $this->timestamp('created_at')->defaultCurrent();
        $this->timestamp('updated_at')->nullable();
    }

    /** @param string|list<string> $columns */
    public function index(string|array $columns, ?string $name = null): self
    {
        $cols = is_array($columns) ? array_values($columns) : [$columns];
        foreach ($cols as $c) {
            Db::quoteIdentifier($c, $this->connection);
        }
        $this->indexes[] = ['columns' => $cols, 'unique' => false, 'name' => $name];
        return $this;
    }

    /** @param string|list<string> $columns */
    public function unique(string|array $columns, ?string $name = null): self
    {
        $cols = is_array($columns) ? array_values($columns) : [$columns];
        foreach ($cols as $c) {
            Db::quoteIdentifier($c, $this->connection);
        }
        $this->indexes[] = ['columns' => $cols, 'unique' => true, 'name' => $name];
        return $this;
    }

    public function foreign(string $column, string $refTable, string $refColumn = 'id', string $onDelete = 'CASCADE'): self
    {
        Db::quoteIdentifier($column, $this->connection);
        Db::quoteIdentifier($refTable, $this->connection);
        Db::quoteIdentifier($refColumn, $this->connection);
        $action = strtoupper(trim($onDelete));
        if (!in_array($action, ['CASCADE', 'SET NULL', 'RESTRICT', 'NO ACTION'], true)) {
            $action = 'CASCADE';
        }
        $this->foreignKeys[] = [
            'column' => $column,
            'refTable' => $refTable,
            'refColumn' => $refColumn,
            'onDelete' => $action,
        ];
        return $this;
    }

    /**
     * Compiles CREATE TABLE + CREATE INDEX statements for the active PDO driver.
     *
     * @return list<string>
     */
    public function toSql(bool $ifNotExists = false): array
    {
        $driver = Db::driver($this->connection);
        $qTable = Db::quoteIdentifier($this->name, $this->connection);
        $defs = [];

        // On MySQL a foreign key needs the same integer type on both sides, and id() is BIGINT UNSIGNED: an
        // integer() column pointing at an id column gets that type too
        $referencesId = [];
        foreach ($this->foreignKeys as $fk) {
            if ($fk['refColumn'] === 'id') {
                $referencesId[$fk['column']] = true;
            }
        }
        foreach ($this->columns as $col) {
            $defs[] = $col->toSql($driver, $this->connection, isset($referencesId[$col->name]));
        }
        foreach ($this->foreignKeys as $fk) {
            $qCol = Db::quoteIdentifier($fk['column'], $this->connection);
            $qRefTable = Db::quoteIdentifier($fk['refTable'], $this->connection);
            $qRefCol = Db::quoteIdentifier($fk['refColumn'], $this->connection);
            $defs[] = "FOREIGN KEY ({$qCol}) REFERENCES {$qRefTable} ({$qRefCol}) ON DELETE {$fk['onDelete']}";
        }

        // MySQL has no CREATE INDEX IF NOT EXISTS (only MariaDB does): declare the indexes in the table, so
        // CREATE TABLE IF NOT EXISTS covers them too
        $inlineIndexes = $driver === 'mysql';
        if ($inlineIndexes) {
            foreach ($this->indexes as $idx) {
                $qIdx = Db::quoteIdentifier($this->indexName($idx), $this->connection);
                $qCols = array_map(fn (string $c): string => Db::quoteIdentifier($c, $this->connection), $idx['columns']);
                $defs[] = ($idx['unique'] ? 'UNIQUE ' : '') . "INDEX {$qIdx} (" . implode(', ', $qCols) . ')';
            }
        }

        if ($driver === 'sqlsrv' && $ifNotExists) {
            $escaped = str_replace("'", "''", $this->name);
            $createSql = "IF OBJECT_ID(N'{$escaped}', N'U') IS NULL CREATE TABLE {$qTable} (\n  "
                . implode(",\n  ", $defs) . "\n)";
        } else {
            $createSql = 'CREATE TABLE ' . ($ifNotExists ? 'IF NOT EXISTS ' : '') . "{$qTable} (\n  "
                . implode(",\n  ", $defs) . "\n)";
        }

        $sqls = [$createSql];

        foreach ($inlineIndexes ? [] : $this->indexes as $idx) {
            $idxName = $this->indexName($idx);
            $qIdx = Db::quoteIdentifier($idxName, $this->connection);
            $qCols = array_map(fn (string $c): string => Db::quoteIdentifier($c, $this->connection), $idx['columns']);
            $unique = $idx['unique'] ? 'UNIQUE ' : '';
            if ($driver === 'sqlsrv') {
                $escIdx = str_replace("'", "''", $idxName);
                $escTbl = str_replace("'", "''", $this->name);
                $sqls[] = "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'{$escIdx}' AND object_id = OBJECT_ID(N'{$escTbl}')) "
                    . "CREATE {$unique}INDEX {$qIdx} ON {$qTable} (" . implode(', ', $qCols) . ')';
            } else {
                $sqls[] = "CREATE {$unique}INDEX IF NOT EXISTS {$qIdx} ON {$qTable} (" . implode(', ', $qCols) . ')';
            }
        }

        return $sqls;
    }

    /**
     * The indexes' names, in the order in which toSql() makes them after the table.
     *
     * @return list<string>
     * @internal
     */
    public function indexNames(): array
    {
        return array_map($this->indexName(...), $this->indexes);
    }

    /** @param array{columns: list<string>, unique: bool, name?: ?string} $idx */
    private function indexName(array $idx): string
    {
        return $idx['name'] ?? ($this->name . '_' . implode('_', $idx['columns']) . ($idx['unique'] ? '_uniq' : '_idx'));
    }

    private function add(string $column, string $type, ?int $length = null): ColumnDef
    {
        Db::quoteIdentifier($column, $this->connection);
        $def = new ColumnDef($column, $type, $length);
        $this->columns[] = $def;
        return $def;
    }
}

final class ColumnDef
{
    private bool $nullable = false;
    private bool $unique = false;
    private bool $hasDefault = false;
    private mixed $default = null;
    private bool $defaultCurrent = false;

    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly ?int $length = null,
    ) {
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;
        return $this;
    }

    public function unique(bool $unique = true): self
    {
        $this->unique = $unique;
        return $this;
    }

    public function default(mixed $value): self
    {
        $this->hasDefault = true;
        $this->default = $value;
        $this->defaultCurrent = false;
        return $this;
    }

    public function defaultCurrent(): self
    {
        $this->defaultCurrent = true;
        $this->hasDefault = false;
        return $this;
    }

    /** @param bool $referencesId a foreign key from this column to an id() column (see Table::toSql()) */
    public function toSql(string $driver, string $connection, bool $referencesId = false): string
    {
        $qName = Db::quoteIdentifier($this->name, $connection);

        if ($this->type === 'id') {
            return match ($driver) {
                'mysql' => "{$qName} BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY",
                'pgsql' => "{$qName} BIGSERIAL PRIMARY KEY",
                'sqlsrv' => "{$qName} BIGINT IDENTITY(1,1) PRIMARY KEY",
                default => "{$qName} INTEGER PRIMARY KEY AUTOINCREMENT",
            };
        }

        $sqlType = match ($this->type) {
            'string' => match ($driver) {
                'sqlite' => 'TEXT',
                'sqlsrv' => 'NVARCHAR(' . ($this->length ?? 255) . ')',
                default => 'VARCHAR(' . ($this->length ?? 255) . ')',
            },
            'text' => $driver === 'sqlsrv' ? 'NVARCHAR(MAX)' : 'TEXT',
            'integer' => $driver === 'mysql' && $referencesId ? 'BIGINT UNSIGNED' : 'INTEGER',
            'float' => match ($driver) {
                'pgsql' => 'DOUBLE PRECISION',
                'sqlsrv' => 'FLOAT',
                default => 'REAL',
            },
            'boolean' => match ($driver) {
                'pgsql' => 'BOOLEAN',
                'sqlsrv' => 'BIT',
                default => 'INTEGER',
            },
            'timestamp' => match ($driver) {
                'sqlite' => 'TEXT',
                'sqlsrv' => 'DATETIME2',
                default => 'TIMESTAMP',
            },
            'json' => match ($driver) {
                'pgsql' => 'JSONB',
                'mysql' => 'JSON',
                'sqlsrv' => 'NVARCHAR(MAX)',
                default => 'TEXT',
            },
            default => $driver === 'sqlsrv' ? 'NVARCHAR(MAX)' : 'TEXT',
        };

        $parts = [$qName, $sqlType];
        if (!$this->nullable) {
            $parts[] = 'NOT NULL';
        }
        if ($this->unique) {
            $parts[] = 'UNIQUE';
        }
        if ($this->defaultCurrent) {
            $parts[] = 'DEFAULT CURRENT_TIMESTAMP';
        } elseif ($this->hasDefault) {
            $parts[] = 'DEFAULT ' . $this->formatDefault($this->default, $driver);
        }

        return implode(' ', $parts);
    }

    private function formatDefault(mixed $val, string $driver): string
    {
        if ($val === null) {
            return 'NULL';
        }
        if ($this->type === 'boolean' && $driver === 'pgsql' && (is_bool($val) || is_int($val) || is_string($val))) {
            // PostgreSQL's BOOLEAN rejects DEFAULT 1 and DEFAULT 0
            return in_array(strtolower(trim((string) $val)), ['', '0', 'false', 'f', 'off', 'no'], true) ? 'FALSE' : 'TRUE';
        }
        if (is_bool($val)) {
            return $val ? '1' : '0';
        }
        if (is_int($val) || is_float($val)) {
            return (string) $val;
        }
        return "'" . str_replace("'", "''", (string) $val) . "'";
    }
}

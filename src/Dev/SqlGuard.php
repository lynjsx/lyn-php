<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Lyn\Db\Db;
use Lyn\Runtime\RpcError;
use PDO;

/**
 * Keeps Lyn Studio's SQL runner read-only unless "Allow write queries" is on: one statement that starts as a read, no
 * word or function that writes, locks or opens files, and a read-only transaction that is always rolled back.
 *
 * Databases disagree about where comments and quotes end, and a write hides wherever this class and the server
 * disagree, so spellings that could be read two ways are refused instead of guessed.
 *
 * @internal
 */
final class SqlGuard
{
    private const WORDS = 'INSERT UPDATE DELETE MERGE UPSERT CREATE DROP ALTER TRUNCATE RENAME ATTACH DETACH VACUUM REINDEX'
        . ' ANALYZE ANALYSE GRANT REVOKE INTO COPY CALL EXEC EXECUTE DO LOCK UNLOCK SET RESET LOAD HANDLER PREPARE DEALLOCATE'
        . ' LISTEN NOTIFY CHECKPOINT CLUSTER BEGIN COMMIT ROLLBACK SAVEPOINT RELEASE OUTFILE DUMPFILE UESCAPE SHUTDOWN KILL'
        . ' DBCC BACKUP RESTORE DENY RECONFIGURE WAITFOR WRITETEXT UPDATETEXT BULK';

    /** Functions that read or write the server's files, change something, wait, or run SQL given as text */
    private const FUNCTIONS = '/^(?:LOAD_EXTENSION|LOAD_FILE|READFILE|WRITEFILE|EDIT|FTS3_TOKENIZER|LO_.*|LOWRITE|LOREAD|NEXTVAL|SETVAL|LASTVAL'
        . '|SET_CONFIG|SLEEP|BENCHMARK|XP_.*|SP_.*|OPENROWSET|OPENQUERY|OPENDATASOURCE|DBLINK.*|QUERY_TO_XML.*|CURSOR_TO_XML.*|TABLE_TO_XML.*'
        . '|SCHEMA_TO_XML.*|DATABASE_TO_XML.*|GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS|MASTER_.*_WAIT|SOURCE_POS_WAIT|SYS_EXEC|SYS_EVAL'
        . '|PG_(?:READ_|LS_|FILE_|SLEEP|ADVISORY_|TRY_ADVISORY_|LOGICAL_|REPLICATION_|CREATE_|DROP_|COPY_|BACKUP_|START_BACKUP|STOP_BACKUP'
        . '|STAT_RESET|STAT_FILE|WAL_REPLAY_|LOG_|TERMINATE_|CANCEL_|RELOAD_CONF|ROTATE_LOGFILE|SWITCH_WAL|PROMOTE|NOTIFY|EXPORT_SNAPSHOT).*)$/';

    private const PRAGMAS = ['database_list', 'collation_list', 'compile_options', 'function_list', 'module_list', 'pragma_list',
        'table_list', 'user_version', 'schema_version', 'application_id', 'page_count', 'page_size', 'freelist_count', 'encoding',
        'journal_mode', 'foreign_keys', 'data_version', 'auto_vacuum', 'cache_size', 'synchronous', 'busy_timeout', 'query_only',
        ...self::PRAGMAS_OF_A_TABLE];

    /** These take a table's or an index's name in parentheses; for the others, parentheses set the value */
    private const PRAGMAS_OF_A_TABLE = ['table_info', 'table_xinfo', 'index_list', 'index_info', 'index_xinfo', 'foreign_key_list',
        'foreign_key_check', 'integrity_check', 'quick_check'];

    /** Why $sql can't run as a read on a $driver database (sqlite, mysql, pgsql, ...), or null when it can. */
    public static function problem(string $sql, string $driver): ?string
    {
        $tokens = self::tokens($sql, $driver);
        if (is_string($tokens)) {
            return $tokens;
        }
        while ($tokens !== [] && end($tokens)[1] === ';') {
            array_pop($tokens);
        }
        if (in_array(';', array_column($tokens, 1), true)) {
            return 'only one statement at a time';
        }
        $first = $tokens !== [] && $tokens[0][0] === 'word' ? strtoupper($tokens[0][1]) : '';
        if ($first === 'PRAGMA') {
            return self::pragmaProblem(array_slice($tokens, 1));
        }
        if (!in_array($first, ['SELECT', 'WITH', 'VALUES', 'EXPLAIN', 'SHOW', 'DESCRIBE', 'DESC'], true)) {
            return 'a read starts with SELECT, WITH, VALUES, EXPLAIN, SHOW, DESCRIBE or PRAGMA';
        }
        $denied = array_flip(explode(' ', self::WORDS));
        foreach ($tokens as $i => [$kind, $text]) {
            $upper = strtoupper($kind === 'name' ? trim(substr($text, 1, -1)) : $text);
            if ($kind === 'word' && $i > 0 && ($first !== 'SHOW' || $upper === 'INTO')) { // (SHOW CREATE TABLE is a read)
                // Servers read 1.0INTO as 1.0 INTO
                for ($at = 0, $digit = ctype_digit($upper[0]); $at === 0 || ($digit && $at < strlen($upper)); $at++) {
                    if (isset($denied[substr($upper, $at)])) {
                        return substr($upper, $at) . ' is not for reading';
                    }
                }
            }
            if (($kind === 'word' || $kind === 'name') && ($tokens[$i + 1][1] ?? null) === '(' && preg_match(self::FUNCTIONS, $upper) === 1) {
                return "{$upper}() does more than read the database";
            }
        }
        return null;
    }

    /**
     * Runs a statement problem() accepted, in a read-only transaction that is rolled back.
     *
     * @return list<array<string, mixed>>
     */
    public static function select(string $sql, string $connection = 'default'): array
    {
        return self::read($sql, PHP_INT_MAX, $connection)['rows'];
    }

    /**
     * select(), keeping the first $keep rows and only counting the rest: a table of millions doesn't fill the memory.
     *
     * @return array{rows: list<array<string, mixed>>, count: int}
     */
    public static function read(string $sql, int $keep, string $connection = 'default'): array
    {
        $pdo = Db::pdo($connection);
        $driver = Db::driver($connection);
        if ($driver === 'sqlite') {
            // Back to what it was, also when the script ends inside the query (out of time or memory): a persistent
            // connection would otherwise refuse every write from then on
            $before = (int) $pdo->query('PRAGMA query_only')->fetchColumn();
            $open = true;
            $restore = static function () use ($pdo, $before, &$open): void {
                if ($open) {
                    $open = false;
                    $pdo->exec("PRAGMA query_only = {$before}");
                }
            };
            register_shutdown_function($restore);
            $pdo->exec('PRAGMA query_only = ON');
            try {
                return self::rows($pdo, $sql, $keep);
            } finally {
                $restore();
            }
        }
        if ($pdo->inTransaction()) {
            return self::rows($pdo, $sql, $keep);
        }
        if ($driver === 'mysql') {
            $pdo->exec('SET TRANSACTION READ ONLY'); // the next one
        }
        // Other databases (SQL Server) have no read-only transaction: what a function in the query wrote is undone
        try {
            $pdo->beginTransaction();
        } catch (\PDOException) {
            throw new RpcError('Not run, because this database has no read-only mode. To run it anyway, enable "Allow write queries"', 403);
        }
        try {
            if ($driver === 'pgsql') {
                $pdo->exec('SET TRANSACTION READ ONLY');
            }
            return self::rows($pdo, $sql, $keep);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /** @return array{rows: list<array<string, mixed>>, count: int} */
    private static function rows(PDO $pdo, string $sql, int $keep): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute();
        $rows = [];
        for ($count = 0; ($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false; $count++) {
            if ($count < $keep) {
                $rows[] = $row;
            }
        }
        $statement->closeCursor();
        return ['rows' => $rows, 'count' => $count];
    }

    /**
     * @param list<array{0: string, 1: string}> $tokens after PRAGMA
     */
    private static function pragmaProblem(array $tokens): ?string
    {
        if (($tokens[1][1] ?? null) === '.') {
            $tokens = array_slice($tokens, 2); // main.
        }
        $name = strtolower($tokens[0][1] ?? '');
        if (($tokens[0][0] ?? null) !== 'word' || !in_array($name, self::PRAGMAS, true)) {
            return "PRAGMA {$name} is not one of those that only read";
        }
        $rest = array_slice($tokens, 1);
        $ofTable = count($rest) === 3 && $rest[0][1] === '(' && $rest[1][0] !== 'mark' && $rest[2][1] === ')'
            && in_array($name, self::PRAGMAS_OF_A_TABLE, true);
        return $rest === [] || $ofTable ? null : "PRAGMA {$name} would set a value";
    }

    /**
     * $sql as words, quoted names, strings and other marks, without comments; or why it can't be told for sure.
     *
     * @return list<array{0: string, 1: string}>|string
     */
    private static function tokens(string $sql, string $driver): array|string
    {
        if (str_contains($sql, "\0")) {
            return 'it contains a NUL byte';
        }
        $tokens = [];
        for ($i = 0, $n = strlen($sql); $i < $n;) {
            $char = $sql[$i];
            $two = substr($sql, $i, 2);
            if (str_contains(" \t\n\r\f\v", $char)) {
                $i++;
            } elseif ($two === '--') {
                if ($driver === 'mysql' && !str_contains(" \t\r\n", $sql[$i + 2] ?? "\n")) {
                    return 'a -- comment needs a space after the dashes (MySQL reads --1 as arithmetic)';
                }
                $line = substr($sql, $i, strcspn($sql, "\n", $i));
                if (str_contains(rtrim($line, "\r"), "\r")) {
                    return 'a comment contains a carriage return';
                }
                $i += strlen($line);
            } elseif ($two === '/*') {
                $end = strpos($sql, '*/', $i + 2);
                $comment = $end === false ? '' : substr($sql, $i + 2, $end - $i - 1);
                if ($end === false || str_contains($comment, '/*') || preg_match('/^(?:!|\+|M!)/', $comment) === 1) {
                    return 'a comment is nested, not closed, or one that the server runs (/*! */)';
                }
                $i = $end + 2;
            } elseif ($char === '#' && $driver === 'mysql') {
                return 'it has a # comment; use -- instead';
            } elseif ($char === '$' && $driver === 'pgsql' && preg_match('/\G\$(?:[A-Za-z_\x80-\xff][\w\x80-\xff]*)?\$/', $sql, $m, 0, $i) === 1) {
                return 'it has a dollar-quoted string';
            } elseif ($char === "'" || $char === '"' || ($char === '`' && $driver !== 'pgsql') || ($char === '[' && $driver !== 'pgsql' && $driver !== 'mysql')) {
                $close = $char === '[' ? ']' : $char;
                $end = $i;
                do {
                    $end = strpos($sql, $close, $end + 1);
                    if ($end === false) {
                        return 'a quote is not closed';
                    }
                    $doubled = ($sql[$end + 1] ?? '') === $close && ($close !== ']' || $driver === 'sqlsrv');
                    $end += $doubled ? 1 : 0;
                } while ($doubled);
                $text = substr($sql, $i, $end - $i + 1);
                if ($driver !== 'sqlite' && $char !== '[' && str_contains($text, '\\')) {
                    return 'a backslash inside quotes can be read two ways';
                }
                $tokens[] = [$char === "'" ? 'string' : 'name', $text];
                $i = $end + 1;
            } elseif (preg_match('/\G[\w\x80-\xff][\w$\x80-\xff]*/', $sql, $m, 0, $i) === 1) {
                if (preg_match('/[\xC2\xE1-\xE3]/', $m[0]) === 1 && preg_match('/[\p{Z}\x{85}]/u', $m[0]) !== 0) {
                    return 'it has a space outside quotes that is not an ordinary one';
                }
                if ($driver === 'pgsql' && ctype_digit($m[0][0]) && str_contains($m[0], '$')) {
                    return 'it has a dollar-quoted string';
                }
                $tokens[] = ['word', $m[0]];
                $i += strlen($m[0]);
            } else {
                $tokens[] = ['mark', $char];
                $i++;
            }
        }
        return $tokens;
    }
}

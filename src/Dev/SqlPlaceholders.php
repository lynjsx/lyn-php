<?php

declare(strict_types=1);

namespace Lyn\Dev;

use OverflowException;

/**
 * Tells which columns the placeholders of a statement belong to: those a value is stored in or compared with. The
 * profiler hides the values of sensitive ones. It reads the statement's words, not its grammar: a value belongs to every
 * column of its expression, on both sides of the `=` (`COALESCE(token, '') = ?`), and to all those of a comparison of
 * several (`(token, id) = (?, ?)`). Where it can't tell, it says so (UNKNOWN), and the value is treated as one that could
 * be a secret.
 *
 * @internal
 */
final class SqlPlaceholders
{
    /** Stands for a column whose name the statement doesn't tell, as in `INSERT INTO users VALUES (?, ?)`. */
    public const UNKNOWN = '?';

    /** Longer statements aren't read: a request must not wait for its profile. */
    private const LONGEST = 200_000;

    /** Nor are those with more brackets in one another. */
    private const DEEPEST = 500;

    /** A longer text isn't looked at for the name of a secret. */
    private const LONGEST_NAME = 200;

    /** An expression with more columns than this has UNKNOWN for the rest. */
    private const MOST = 50;

    private const TOKENS = <<<'REGEX'
        ~(?<skip>\s++|--[^\n]*+|/\*(?:[^*]++|\*(?!/))*+(?:\*/|\z))
        |(?<text>%s|\$(?<tag>(?:[A-Za-z_]\w*+)?)\$.*?\$\k<tag>\$)
        |(?<quoted>"(?:[^"]++|"")*+"|`(?:[^`]++|``)*+`|\[[^]?:',]{1,512}+\])
        |(?<open>['"`]|\$(?:[A-Za-z_]\w*+)?\$)
        |(?<word>[A-Za-z_\x80-\xff][\w$\#\x80-\xff]*+)
        |(?<named>(?<!:):[A-Za-z_]\w*+)
        |(?<mark>\?(?!\?)\d*+|\?\?(?<other>))
        |(?<rest>\d[\w.]*+|::|.)~xsA
        REGEX;

    /**
     * Words that aren't columns. Those with a value begin another expression: 'any' anywhere; 'query' only as a part of a
     * query, not in `EXTRACT(YEAR FROM token)`; 'tables' as that, and what follows is where the rows come from.
     */
    private const WORDS = [
        'AND' => 'any', 'OR' => 'any', 'WHERE' => 'any', 'ON' => 'any', 'HAVING' => 'any', 'SELECT' => 'any', 'LIMIT' => 'any', 'OFFSET' => 'any',
        'FETCH' => 'any', 'ORDER' => 'any', 'GROUP' => 'any', 'PARTITION' => 'any', 'RETURNING' => 'any', 'UNION' => 'any', 'INTERSECT' => 'any',
        'EXCEPT' => 'any', 'MINUS' => 'any', 'UPDATE' => 'any', 'DELETE' => 'any', 'VALUES' => 'any', 'WHEN' => 'any', 'THEN' => 'any', 'ELSE' => 'any',
        'SET' => 'query', 'WINDOW' => 'query', 'FROM' => 'tables', 'JOIN' => 'tables', 'USING' => 'tables', 'WITH' => 'tables',
        'LIKE' => '', 'ILIKE' => '', 'IN' => '', 'BETWEEN' => '', 'IS' => '', 'REGEXP' => '', 'RLIKE' => '', 'GLOB' => '', 'MATCH' => '', 'SIMILAR' => '',
        'NOT' => '', 'NULL' => '', 'ALL' => '', 'ANY' => '', 'SOME' => '', 'DISTINCT' => '', 'AS' => '', 'TO' => '', 'BINARY' => '', 'TRUE' => '',
        'FALSE' => '', 'DEFAULT' => '', 'ESCAPE' => '', 'COLLATE' => '', 'BY' => '', 'FOR' => '', 'ASC' => '', 'DESC' => '', 'ARRAY' => '', 'ROW' => '',
        'RECURSIVE' => '', 'END' => '',
    ];

    /** The words between INSERT and the table. */
    private const BEFORE_TABLE = ['OR', 'REPLACE', 'IGNORE', 'ROLLBACK', 'ABORT', 'FAIL', 'LOW_PRIORITY', 'HIGH_PRIORITY', 'DELAYED', 'INTO'];

    /** @var list<string> what each token is, and in $texts what it says (two lists: an array for each would take ten times the memory) */
    private array $types = [];

    /** @var list<string> */
    private array $texts = [];

    /** @var list<?string> the name of each placeholder */
    private array $names = [];

    /** @var array<int, int> which value each `?` stands for, from 1: SQLite's `?2` is the second, a `?` the one after the highest */
    private array $numbers = [];

    private int $highest = 0;

    private bool $numbered = false;

    /** @var array<int, int> the expression each placeholder is in */
    private array $places = [];

    /**
     * The expressions that hold a placeholder or a bracket. `names`: its columns, and which bracket in it they are from
     * (0: none, they are its own; -1: several). `in`: the expression its bracket is a part of. `bracket`: that bracket's
     * number. `sees`: what it takes over from there, 'all' or the columns from other 'brackets' only.
     *
     * @var list<array{names: array<string, int>, in: ?int, bracket: int, sees: string}|null>
     */
    private array $expressions = [];

    /** @var array<string, int> the expressions that are alike: a statement may have 65,535 placeholders */
    private array $alike = [];

    /**
     * The open brackets, the statement itself first. Of the bracket: `is` what opened it (`(`, `[`, `CASE`, `VALUES`),
     * `number`, `in` the expression it is a part of, `source` when it is one of a query's tables (the word before them),
     * `query` whether it is a query, whose commas end an expression, `given` the columns whose values it stands for,
     * `into` the columns that the SELECT in it is stored in, `list` and `item` those of a row's values (or their place in $later) and which comes now,
     * `kept` the expression that the WHENs of `CASE a WHEN …` are compared with.
     * Of the expression that is read now: `names`, `places`, `at` its number if it has one, `between` whether the next AND
     * is BETWEEN's, `gives` whether its columns are among `given`, `tables` as `source`, `fresh` when a SELECT can follow.
     *
     * @var list<array<string, mixed>>
     */
    private array $open = [];

    private int $brackets = 0;

    /** Whether something is where it can't be: a bracket or CASE that ends without a beginning or the other way round, or a query's word in a CASE */
    private bool $broken = false;

    /** @var list<list<string>> the columns that are told after the rows: `(VALUES (?, ?)) AS source (id, token)` */
    private array $later = [];

    /** @var array<string, array<string, int>> the columns that another name stands for: `SELECT token AS t` */
    private array $aliases = [];

    /**
     * The columns of each placeholder, in order. A named one (`:token`) has its name with it.
     *
     * @param int|null $positional how many `?` have a value, if that is known: a statement that has another number of
     *                             them was misread, or is wrong, and then nothing is said about any of them
     * @return list<array{name: ?string, columns: list<string>}>
     */
    public static function columns(string $sql, ?int $positional = null): array
    {
        // Whether \' ends a text depends on the server (it doesn't in MySQL): where both can be, each says something
        $readings = [];
        foreach (["'(?:[^']++|'')*+'", "'(?:[^'\\\\]++|\\\\.|'')*+'"] as $text) {
            $reader = new self();
            try {
                $found = $reader->read($sql, $text);
            } catch (OverflowException) {
                break;
            }
            if ($found !== null && ($positional === null || $positional === count(array_filter($found, static fn (array $p): bool => $p['name'] === null)))) {
                $readings[] = $found;
            }
            if (!str_contains($sql, "\\'")) {
                break;
            }
        }
        if ($readings !== []) {
            return isset($readings[1]) && $readings[0] !== $readings[1] ? self::either(...$readings) : $readings[0];
        }
        return array_fill(0, $positional ?? 0, ['name' => null, 'columns' => [self::UNKNOWN]]);
    }

    /**
     * Two readings in one: the columns that a value has in either.
     *
     * @param list<array{name: ?string, columns: list<string>}> $one
     * @param list<array{name: ?string, columns: list<string>}> $other
     * @return list<array{name: ?string, columns: list<string>}>
     */
    private static function either(array $one, array $other): array
    {
        $named = static fn (array $p): bool => $p['name'] !== null;
        $marks = static fn (array $found): array => array_values(array_filter($found, static fn (array $p): bool => $p['name'] === null));
        $others = $marks($other);
        $both = array_values([...array_filter($one, $named), ...array_filter($other, $named)]);
        foreach ($marks($one) as $i => ['columns' => $columns]) {
            $both[] = ['name' => null, 'columns' => array_values(array_unique([...$columns, ...$others[$i]['columns'] ?? [self::UNKNOWN]]))];
        }
        return $both;
    }

    /** @return list<array{name: ?string, columns: list<string>}>|null */
    private function read(string $sql, string $text): ?array
    {
        if (strlen($sql) > self::LONGEST) {
            return null;
        }
        $pattern = sprintf(self::TOKENS, $text);
        for ($at = 0; $at < strlen($sql); $at += strlen($m[0])) { // (all at once would take a lot of memory)
            if (preg_match($pattern, $sql, $m, PREG_UNMATCHED_AS_NULL, $at) !== 1 || $m['open'] !== null) {
                return null; // (more than PCRE can take, or a text without an end)
            }
            foreach (['text', 'quoted', 'word', 'named', 'mark', 'rest'] as $type) {
                if ($m[$type] !== null) {
                    $this->types[] = $m['other'] !== null ? 'rest' : $type;
                    $this->texts[] = $type === 'quoted' ? self::unquoted($m[$type]) : $m[$type];
                }
            }
        }
        $this->push('');
        for ($i = 0, $count = count($this->types); $i < $count; $i++) {
            $i = $this->token($i);
        }
        if ($this->broken || count($this->open) > 1) {
            return null;
        }
        $this->endOfExpression();
        return $this->result();
    }

    /** Reads token $i and returns the last one that was read with it. */
    private function token(int $i): int
    {
        [$type, $text] = [$this->types[$i], $this->texts[$i]];
        $top = &$this->open[count($this->open) - 1];
        if ($type === 'named' || $type === 'mark') {
            $top['places'][] = count($this->names);
            if ($type === 'mark') {
                $number = $text === '?' ? $this->highest + 1 : (int) substr($text, 1);
                $this->numbers[count($this->names)] = $number;
                $this->numbered = $this->numbered || $text !== '?';
                $this->highest = max($this->highest, $number);
            }
            $this->names[] = $type === 'named' ? substr($text, 1) : null;
        } elseif ($type === 'quoted' || $type === 'word') {
            return $this->word($i, strtoupper($text), $type === 'quoted');
        } elseif ($type === 'text') {
            // The key of a secret in JSON: data->>'token' = ?, json_set(data, '$.token', ?)
            if (strlen($text) <= self::LONGEST_NAME && Profiler::isSensitiveKey($text)) {
                self::add($top['names'], $text, 0);
            }
        } elseif ($text === '(' || $text === '[') {
            $this->push($text);
        } elseif ($text === ')' || ($text === ']' && $top['is'] === '[')) {
            $this->broken = $this->broken || count($this->open) === 1;
            $this->pop();
        } elseif ($text === ',' && $top['query']) {
            $this->endOfExpression();
            $top['item']++;
        } elseif ($text === ';') {
            $this->broken = $this->broken || count($this->open) > 1;
            $this->clause('');
            $top['into'] = null;
        } elseif ($text === '*' && ($this->is($i - 1, '.') || $this->is($i - 1, ',') || $this->is($i - 1, 'SELECT') || $this->is($i - 1, 'DISTINCT') || $this->is($i - 1, 'ALL'))) {
            self::add($top['names'], self::UNKNOWN, 0); // (SELECT * FROM t) = ?
            $top['list'] = $top['list'] === null ? null : []; // SELECT u.*, ?: how many columns come before it isn't known
        }
        return $i;
    }

    private function word(int $i, string $word, bool $quoted): int
    {
        $top = &$this->open[count($this->open) - 1];
        $does = $quoted ? null : (self::WORDS[$word] ?? null);
        if (!$quoted && ($word === 'INSERT' || $word === 'REPLACE')) {
            return $this->insert($i);
        }
        if ($does !== null && $word === 'VALUES' && ($this->is($i + 1, '(') || $this->is($i + 1, 'ROW'))) {
            return $this->values($i);
        }
        if (!$quoted && $word === 'CASE') {
            $this->push('CASE');
            // CASE a WHEN …: what a is compared with is one expression with it
            $this->open[count($this->open) - 1]['kept'] = $this->is($i + 1, 'WHEN') ? null : [];
        } elseif (!$quoted && $word === 'END' && $top['is'] === 'CASE') {
            $this->pop();
        } elseif ($does === null || $does === '') {
            $top['between'] = $top['between'] || $does !== null && $word === 'BETWEEN';
            if ($word === 'TABLE' && !$quoted && $this->is($i - 1, '(')) {
                self::add($top['names'], self::UNKNOWN, 0); // (TABLE t) = ?
            }
            // (a name before a bracket is a function's, one before a dot a table's, one after :: a type's)
            if ($does === null && !$this->is($i + 1, '(') && !$this->is($i + 1, '.') && !$this->is($i - 1, '::')) {
                if ($top['query'] && $top['tables'] === null && $top['names'] !== [] && $this->is($i - 1, 'AS')) {
                    $this->aliases[$word] ??= [];
                    foreach ($top['names'] as $name => $_) {
                        self::add($this->aliases[$word], (string) $name, 0);
                    }
                }
                self::add($top['names'], $this->texts[$i], 0);
                $top['fresh'] = false;
            } elseif ($does === null && $this->is($i + 1, '(') && Profiler::isSensitiveKey($this->texts[$i])) {
                self::add($top['names'], $this->texts[$i], 0); // set_password(?, ?)
            }
        } elseif ($word === 'AND' && $top['between']) {
            $top['between'] = false; // BETWEEN ? AND ?
        } elseif ($top['is'] === 'CASE' && ($word === 'WHEN' || $word === 'THEN' || $word === 'ELSE')) {
            $this->when($word);
        } elseif ($word === 'AND' || $word === 'OR') {
            $this->endOfExpression();
        } elseif (($does === 'any' || $top['query']) && !(($word === 'FROM' || $word === 'ON') && $this->is($i - 1, 'DISTINCT'))
            && ($word !== 'WITH' || ($top['names'] === [] && $top['places'] === [])) || ($word === 'WITH' && $top['fresh'])) {
            $this->clause($word);
        }
        return $i;
    }

    /** What begins with one of a query's words. */
    private function clause(string $word): void
    {
        $this->endOfExpression();
        $top = &$this->open[count($this->open) - 1];
        $this->broken = $this->broken || $top['is'] === 'CASE';
        $top['query'] = $top['query'] || in_array($word, ['SELECT', 'WITH', 'UPDATE', 'DELETE', 'VALUES'], true);
        $top['gives'] = $word === 'SELECT' || $word === 'VALUES' || !$top['query'];
        $top['list'] = $word === 'SELECT' ? $top['into'] : null;
        $top['item'] = 0;
        $top['tables'] = (self::WORDS[$word] ?? '') === 'tables' ? $word : null;
        $top['fresh'] = in_array($word, ['UNION', 'INTERSECT', 'EXCEPT', 'MINUS'], true);
    }

    /** CASE [a] WHEN … THEN … ELSE …: its value is one after THEN or ELSE, the others are only looked at. */
    private function when(string $word): void
    {
        $top = &$this->open[count($this->open) - 1];
        $kept = $top['kept'];
        if ($kept === null) {
            $this->endOfExpression();
        } elseif ($word === 'WHEN' && $kept !== []) {
            $this->endOfExpression();
            [$top['names'], $top['places'], $top['at']] = $kept;
            $top['kept'] = [];
        } elseif ($word !== 'WHEN' && !$top['gives']) {
            $top['kept'] = [$top['names'], $top['places'], $top['at']];
            [$top['names'], $top['places'], $top['at']] = [[], [], null];
        } elseif ($word !== 'WHEN') {
            $this->endOfExpression();
        }
        $top['gives'] = $word !== 'WHEN';
    }

    /** @param array<string, int> $names */
    private static function add(array &$names, string $name, int $bracket): void
    {
        if (!isset($names[$name]) && count($names) >= self::MOST) {
            $name = self::UNKNOWN;
        }
        $names[$name] = !isset($names[$name]) || $names[$name] === $bracket ? $bracket : -1;
    }

    /** @param array<int, string>|int|null $list the columns of a row's values, as rows() has them */
    private function push(string $is, array|int|null $list = null): void
    {
        if (count($this->open) > self::DEEPEST) {
            throw new OverflowException('Too many open brackets');
        }
        $in = $source = $into = null;
        if ($this->open !== []) {
            $top = &$this->open[count($this->open) - 1];
            $in = $top['at'] ??= array_push($this->expressions, null) - 1;
            $source = $top['tables'] ?? ($top['query'] && $list === null ? null : $top['source']);
            $into = $is === '(' && $top['fresh'] ? $top['into'] : null;
        }
        $this->open[] = [
            'is' => $is, 'number' => ++$this->brackets, 'in' => $in, 'source' => $source, 'query' => $is === '' || $list !== null, 'given' => [],
            'into' => $into, 'list' => $list, 'item' => 0, 'kept' => null,
            'names' => [], 'places' => [], 'at' => null, 'between' => false, 'gives' => $is === '(' || $is === '[', 'tables' => null, 'fresh' => $is === '(',
        ];
    }

    private function pop(): void
    {
        if (count($this->open) > 1) {
            $this->endOfExpression();
            $closed = &$this->open[count($this->open) - 1];
            if (($closed['kept'] ?? []) !== []) {
                [$closed['names'], $closed['places'], $closed['at']] = $closed['kept'];
                $closed['gives'] = false;
                $this->endOfExpression();
            }
            ['given' => $given, 'number' => $number] = $closed;
            unset($closed);
            array_pop($this->open);
            foreach ($given as $name => $_) { // LOWER(token) = ?
                self::add($this->open[count($this->open) - 1]['names'], (string) $name, $number);
            }
            $this->open[count($this->open) - 1]['fresh'] = false;
        }
    }

    private function endOfExpression(): void
    {
        $top = &$this->open[count($this->open) - 1];
        if ($top['gives']) {
            foreach ($top['names'] as $name => $_) {
                self::add($top['given'], (string) $name, 0);
            }
        }
        if ($top['places'] !== [] || $top['at'] !== null) {
            $names = $top['names'];
            if ($top['tables'] !== null && $top['at'] !== null) {
                $names[self::UNKNOWN] = 0; // FROM unnest(?, ?) AS new (id, t)
            }
            // A value of a query that is one of the tables of another: where that puts it isn't followed. MERGE's USING calls
            // its values what the table does
            $value = $top['source'] !== null && $top['query'] && ($top['list'] !== null || $top['gives']);
            if ($value && ($top['source'] !== 'USING' || $names === [] && $top['list'] === null)) {
                $names = [self::UNKNOWN => 0] + $names;
            }
            if ($top['list'] !== null) {
                $names = [is_int($top['list']) ? "\0{$top['list']} {$top['item']}" : $top['list'][$top['item']] ?? self::UNKNOWN => 0] + $names;
            }
            $in = $top['source'] !== null && $top['query'] && !$value ? null : $top['in'];
            $expression = ['names' => $names, 'in' => $in, 'bracket' => $top['given'] === [] && $top['is'] !== 'CASE' ? 0 : $top['number'], 'sees' => $value ? 'brackets' : 'all'];
            if ($top['at'] !== null) {
                $this->expressions[$top['at']] = $expression;
            } else {
                $key = "{$in} {$expression['bracket']} {$expression['sees']}\0" . implode("\0", array_keys($names));
                $top['at'] = $this->alike[$key] ??= array_push($this->expressions, $expression) - 1;
            }
            foreach ($top['places'] as $place) {
                $this->places[$place] = $top['at'];
            }
        }
        $top['names'] = $top['places'] = [];
        $top['at'] = null;
        $top['between'] = $top['fresh'] = false;
    }

    /** @return list<array{name: ?string, columns: list<string>}> */
    private function result(): array
    {
        $around = $columns = $alike = [];
        foreach ($this->expressions as $at => ['names' => $names, 'in' => $in, 'bracket' => $bracket, 'sees' => $sees]) {
            if ($in === null) {
                $around[$at] = [];
            } else { // (what a bracket is in has a lower number, so it is known by now)
                $outer = $this->expressions[$in]['names'];
                $bracket = in_array($bracket, $outer, true) ? $bracket : 0;
                $around[$at] = $alike["{$in} {$bracket} {$sees}"] ??= self::around($around[$in], $outer, $bracket, $sees);
            }
            $columns[$at] = $this->told(array_keys($around[$at] + $names));
        }
        if ($this->numbered) {
            return $this->byNumber($columns);
        }
        $out = [];
        foreach ($this->names as $place => $name) {
            $out[] = $alike["{$name}?{$this->places[$place]}"] ??= ['name' => $name, 'columns' => $columns[$this->places[$place]]];
        }
        return $out;
    }

    /**
     * The same with SQLite's numbers: the named ones first, then one for each number, which can stand in several places.
     *
     * @param array<int, list<string>> $columns
     * @return list<array{name: ?string, columns: list<string>}>
     */
    private function byNumber(array $columns): array
    {
        if ($this->highest > self::LONGEST) {
            throw new OverflowException('Too high a number');
        }
        $named = [];
        $numbered = $this->highest > 0 ? array_fill(1, $this->highest, []) : [];
        foreach ($this->names as $place => $name) {
            if ($name !== null) {
                $named[] = ['name' => $name, 'columns' => $columns[$this->places[$place]]];
            } else { // (a number may stand in thousands of places)
                foreach ($columns[$this->places[$place]] as $column) {
                    $numbered[$this->numbers[$place]][$column] = $column;
                }
            }
        }
        $used = array_flip($this->numbers);
        foreach ($numbered as $number => $all) {
            $named[] = ['name' => null, 'columns' => isset($used[$number]) ? array_values($all) : [self::UNKNOWN]];
        }
        return $named;
    }

    /**
     * The columns that an expression has from those around it: without what they have from its own bracket. In
     * `(a = ? OR token = ?)` the first value isn't the token.
     *
     * @param array<string, int> $around
     * @param array<string, int> $names
     * @return array<string, int>
     */
    private static function around(array $around, array $names, int $bracket, string $sees): array
    {
        foreach ($names as $name => $from) {
            if (($bracket === 0 || $from !== $bracket) && ($sees === 'all' || $from !== 0)) {
                self::add($around, (string) $name, 0);
            }
        }
        return $around;
    }

    /**
     * The names as texts, and those that came after the rows in their place.
     *
     * @param list<int|string> $names
     * @return list<string>
     */
    private function told(array $names): array
    {
        $told = [];
        foreach ($names as $name) {
            if (preg_match('/\A\0(\d+) (\d+)\z/', (string) $name, $m) === 1) {
                $name = $this->later[(int) $m[1]][(int) $m[2]] ?? self::UNKNOWN;
            }
            $told[(string) $name] = 0;
        }
        for ($i = 0, $all = array_keys($told); $i < count($all) && $this->aliases !== []; $i++) {
            foreach ($this->aliases[strtoupper((string) $all[$i])] ?? [] as $name => $_) {
                if (!isset($told[$name])) {
                    self::add($told, (string) $name, 0);
                    if (isset($told[self::UNKNOWN]) && count($told) >= self::MOST) {
                        break 2; // (full: any more would say the same)
                    }
                    $all = array_keys($told);
                }
            }
        }
        return array_map(strval(...), array_keys($told));
    }

    /** INSERT [OR …|IGNORE] INTO table [AS alias] [(columns)], then VALUES (…), (…), or SELECT …, or SET column = … */
    private function insert(int $at): int
    {
        $i = $at + 1;
        if ($this->is($i, '(')) {
            // Either MERGE's INSERT (columns) VALUES (…), or the function INSERT(…) or REPLACE(…)
            [$columns, $i] = $this->names($i) ?? [[], $i];
            return $this->is($i, 'VALUES') ? $this->rows($i + 1, $columns) : $at;
        }
        while (isset($this->types[$i]) && $this->types[$i] === 'word' && in_array(strtoupper($this->texts[$i]), self::BEFORE_TABLE, true)) {
            $i++;
        }
        for ($i++; $this->is($i, '.'); $i += 2); // schema.table
        $i += $this->is($i, 'AS') ? 2 : 0;
        [$columns, $i] = $this->names($i) ?? [[], $i];
        $top = &$this->open[count($this->open) - 1];
        $top['query'] = true;
        $top['source'] = $top['in'] = null; // (WITH x AS (INSERT …): the values are stored, whatever x is used for)
        // What may come first: OUTPUT (SQL Server), OVERRIDING … VALUE (PostgreSQL)
        while (isset($this->types[$i]) && !$this->is($i, 'VALUES') && !$this->is($i + 1, '(') && !$this->is($i, 'SELECT') && !$this->is($i, 'SET') && !$this->is($i, 'WITH') && !$this->is($i, '(')) {
            $i++;
        }
        if ($this->is($i, 'VALUES') || $this->is($i, 'VALUE')) { // (MySQL has both)
            return $this->rows($i + 1, $columns);
        }
        $this->clause('');
        $top['fresh'] = true;
        $top['into'] = $columns;
        return $i - 1;
    }

    /**
     * Rows of values from token $i on.
     *
     * @param array<int, string>|int $columns their columns, or the place in $later where these will be
     * @return int the last token
     */
    private function rows(int $i, array|int $columns): int
    {
        $this->clause('VALUES');
        $depth = count($this->open);
        while (true) {
            $i += $this->is($i, 'ROW') ? 1 : 0;
            if (!$this->is($i, '(')) {
                return $i - 1;
            }
            $this->push('VALUES', $columns);
            for ($i++; isset($this->types[$i]) && !($this->is($i, ')') && count($this->open) === $depth + 1); $i++) {
                $i = $this->token($i);
            }
            $this->broken = $this->broken || !isset($this->types[$i]);
            $this->pop();
            if (!$this->is($i + 1, ',')) {
                return $i;
            }
            $i += 2;
        }
    }

    /** VALUES that aren't an INSERT's: `(VALUES (?, ?)) AS source (id, token)`, and MySQL's VALUES(column). */
    private function values(int $i): int
    {
        if ($this->is($i + 3, ')') && $this->types[$i + 2] !== 'mark' && $this->types[$i + 2] !== 'named') {
            return $i;
        }
        $top = $this->open[count($this->open) - 1];
        if ($top['into'] !== null) {
            return $this->rows($i + 1, $top['into']);
        }
        $number = count($this->later);
        $this->later[] = [];
        $end = $this->rows($i + 1, $number);
        $at = $end + 1;
        if ($this->is($at, ')')) {
            $at += $this->is($at + 1, 'AS') ? 3 : 2;
            $names = $this->names($at);
            if ($names !== null) {
                [$this->later[$number], $after] = $names;
                $this->pop();
                return $after - 1;
            }
        }
        return $end;
    }

    /** @return array{array<int, string>, int}|null the names in the bracket at $i, and what comes after it; null when it isn't a list of names */
    private function names(int $i): ?array
    {
        if (!$this->is($i, '(')) {
            return null;
        }
        $names = [];
        $item = 0;
        for ($i++; isset($this->types[$i]) && !$this->is($i, ')'); $i++) {
            if (in_array($this->types[$i], ['word', 'quoted'], true) && !isset($names[$item])) {
                $names[$item] = $this->texts[$i];
            } elseif ($this->is($i, ',')) {
                $item++;
            } else {
                return null;
            }
        }
        return [$names, $i + 1];
    }

    /** Whether token $i is this word or sign (not in quotes). */
    private function is(int $i, string $text): bool
    {
        return isset($this->types[$i]) && !in_array($this->types[$i], ['quoted', 'text'], true) && strcasecmp($this->texts[$i], $text) === 0;
    }

    private static function unquoted(string $name): string
    {
        $quote = $name[0];
        return $quote === '[' ? substr($name, 1, -1) : str_replace($quote . $quote, $quote, substr($name, 1, -1));
    }
}

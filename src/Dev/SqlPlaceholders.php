<?php

declare(strict_types=1);

namespace Lyn\Dev;

use OverflowException;

/**
 * Tells which columns the placeholders of a statement belong to: those a value is stored in or compared with. The
 * profiler hides the values of sensitive ones. It reads the statement's words, not its grammar: where it can't tell,
 * it says so (UNKNOWN), and the value is treated as one that could be a secret.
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

    private const TOKENS = <<<'REGEX'
        ~(?<skip>\s++|--[^\n]*+|/\*(?:[^*]++|\*(?!/))*+(?:\*/|\z))
        |(?<text>%s|\$(?<tag>(?:[A-Za-z_]\w*+)?)\$.*?\$\k<tag>\$)
        |(?<quoted>"(?:[^"]++|"")*+"|`(?:[^`]++|``)*+`|\[[^]?:',]{1,512}+\])
        |(?<word>[A-Za-z_\x80-\xff][\w$\#\x80-\xff]*+)
        |(?<named>(?<!:):[A-Za-z_]\w*+)
        |(?<mark>\?(?!\?)|\?\?(?<other>))
        |(?<compare><=>|<>|!=|<=|>=|:=|=|<|>)
        |(?<rest>\d[\w.]*+|::|.)~xsA
        REGEX;

    /** Words that aren't columns. The value says what they do: 'end' an expression, 'compare' as `=` does, or nothing. */
    private const WORDS = [
        'AND' => 'end', 'OR' => 'end', 'WHERE' => 'end', 'SET' => 'end', 'ON' => 'end', 'HAVING' => 'end', 'SELECT' => 'end', 'FROM' => 'end',
        'LIMIT' => 'end', 'OFFSET' => 'end', 'FETCH' => 'end', 'BY' => 'end', 'RETURNING' => 'end', 'UNION' => 'end', 'UPDATE' => 'end',
        'USING' => 'end', 'VALUES' => 'end', 'WHEN' => 'end', 'THEN' => 'end', 'ELSE' => 'end', 'JOIN' => 'end',
        'LIKE' => 'compare', 'ILIKE' => 'compare', 'IN' => 'compare', 'BETWEEN' => 'compare', 'IS' => 'compare', 'REGEXP' => 'compare',
        'RLIKE' => 'compare', 'GLOB' => 'compare', 'MATCH' => 'compare', 'SIMILAR' => 'compare',
        'NOT' => '', 'NULL' => '', 'ALL' => '', 'ANY' => '', 'SOME' => '', 'DISTINCT' => '', 'AS' => '', 'TO' => '', 'BINARY' => '', 'TRUE' => '',
        'FALSE' => '', 'DEFAULT' => '', 'ESCAPE' => '', 'COLLATE' => '',
    ];

    /** The words between INSERT and the table. */
    private const BEFORE_TABLE = ['OR', 'REPLACE', 'IGNORE', 'ROLLBACK', 'ABORT', 'FAIL', 'LOW_PRIORITY', 'HIGH_PRIORITY', 'DELAYED', 'INTO'];

    /** @var list<string> what each token is, and in $texts what it says (two lists: an array for each would take ten times the memory) */
    private array $types = [];

    /** @var list<string> */
    private array $texts = [];

    /** @var list<array{name: ?string, columns: list<string>}> */
    private array $found = [];

    /** @var array<string, array{name: ?string, columns: list<string>}> */
    private array $alike = [];

    /**
     * The open brackets. `outer`: the column that the whole bracket belongs to. `column`: the one its current
     * expression does. `last`: the last name in it. `waiting`: placeholders of this expression that nothing is known
     * of yet (`? = token`). `list`: in a row of values, the columns they go to. `is`: what opened it, `(`, `[` or `CASE`.
     *
     * @var list<array{outer: ?string, column: ?string, last: ?string, waiting: list<int>, between: bool, list: ?list<string>, item: int, query: bool, is: string}>
     */
    private array $open = [];

    /** @var array{depth: int, columns: list<string>}|null the INSERT whose SELECT comes, and how many brackets are open there */
    private ?array $into = null;

    /**
     * The columns of each placeholder, in order. A named one (`:token`) has its name with it.
     *
     * @param int|null $positional how many `?` have a value, if that is known: a statement that has another number of
     *                             them was misread, or is wrong, and then nothing is said about any of them
     * @return list<array{name: ?string, columns: list<string>}>
     */
    public static function columns(string $sql, ?int $positional = null): array
    {
        // Whether \' ends a text depends on the server (it doesn't in MySQL)
        foreach (["'(?:[^']++|'')*+'", "'(?:[^'\\\\\\\\]++|\\\\\\\\.|'')*+'"] as $text) {
            $reader = new self();
            try {
                $found = $reader->read($sql, $text);
            } catch (OverflowException) {
                break;
            }
            if ($found !== null && ($positional === null || $positional === count(array_filter($found, static fn (array $p): bool => $p['name'] === null)))) {
                return $found;
            }
        }
        return array_fill(0, $positional ?? 0, ['name' => null, 'columns' => [self::UNKNOWN]]);
    }

    /** @return list<array{name: ?string, columns: list<string>}>|null */
    private function read(string $sql, string $text): ?array
    {
        if (strlen($sql) > self::LONGEST) {
            return null;
        }
        $pattern = sprintf(self::TOKENS, $text);
        for ($at = 0; $at < strlen($sql); $at += strlen($m[0])) { // (all at once would take a lot of memory)
            if (preg_match($pattern, $sql, $m, PREG_UNMATCHED_AS_NULL, $at) !== 1) {
                return null; // (more than PCRE can take)
            }
            foreach (['text', 'quoted', 'word', 'named', 'mark', 'compare', 'rest'] as $type) {
                if ($m[$type] !== null) {
                    $this->types[] = $m['other'] !== null ? 'rest' : $type;
                    $this->texts[] = $type === 'quoted' ? self::unquoted($m[$type]) : $m[$type];
                }
            }
        }
        $this->push();
        for ($i = 0, $count = count($this->types); $i < $count; $i++) {
            $i = $this->token($i);
        }
        return $this->found;
    }

    /** Reads token $i and returns the last one that was read with it. */
    private function token(int $i): int
    {
        [$type, $text] = [$this->types[$i], $this->texts[$i]];
        $top = &$this->open[count($this->open) - 1];
        if ($type === 'named' || $type === 'mark') {
            $this->placeholder($type === 'named' ? substr($text, 1) : null);
        } elseif ($type === 'compare') {
            $top['column'] = $top['last'] ?? $top['column'];
        } elseif ($text === '(' || $text === '[') {
            $this->push($top['column'] ?? $top['outer'], is: $text);
        } elseif ($text === ')' || ($text === ']' && $top['is'] === '[')) {
            $this->pop();
        } elseif ($text === ',') {
            $this->endOfExpression(next: true);
        } elseif ($text === ';') {
            $this->endOfExpression();
            $this->into = null;
        } elseif ($type === 'quoted' || $type === 'word') {
            return $this->word($i, strtoupper($text), $type === 'quoted');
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
        if (!$quoted && $word === 'VALUES' && ($this->is($i + 1, '(') || $this->is($i + 1, 'ROW'))) {
            return $this->values($i);
        }
        if (!$quoted && $word === 'SELECT' && $this->into !== null && $this->into['depth'] === count($this->open)) {
            return $this->selected($i);
        }
        if (!$quoted && $word === 'CASE') {
            $this->push($top['column'] ?? $top['outer'], is: 'CASE');
        } elseif (!$quoted && $word === 'END' && $top['is'] === 'CASE') {
            $this->pop();
        } elseif ($does === 'compare') {
            $top['column'] = $top['last'] ?? $top['column'];
            $top['between'] = $word === 'BETWEEN';
        } elseif ($word === 'AND' && $top['between'] && !$quoted) {
            $top['between'] = false; // BETWEEN ? AND ?
        } elseif ($does === 'end') {
            $this->endOfExpression();
            $top['query'] = $top['query'] || $word === 'SELECT';
        } elseif ($does === null && !$this->is($i + 1, '(')) { // (a name before a bracket is a function's)
            $top['last'] = $this->texts[$i];
            foreach ($top['waiting'] as $at) {
                $this->found[$at]['columns'][] = $top['last'];
            }
        }
        return $i;
    }

    private function placeholder(?string $name): void
    {
        $columns = [];
        foreach ($this->open as $bracket) {
            array_push($columns, ...array_filter([$bracket['outer'], $bracket['column']], is_string(...)));
        }
        // (one array for all that are alike: a statement may have 65,535)
        $this->found[] = $this->alike[$name . '?' . implode("\0", $columns)] ??= ['name' => $name, 'columns' => array_values(array_unique($columns))];
        if ($columns === []) {
            $this->open[count($this->open) - 1]['waiting'][] = count($this->found) - 1;
        }
    }

    /** @param list<string>|null $list */
    private function push(?string $outer = null, ?array $list = null, string $is = '('): void
    {
        if (count($this->open) > self::DEEPEST) {
            throw new OverflowException('Too many open brackets');
        }
        $this->open[] = ['outer' => $list === null ? $outer : $list[0] ?? self::UNKNOWN, 'column' => null, 'last' => null, 'waiting' => [], 'between' => false, 'list' => $list, 'item' => 0, 'query' => false, 'is' => $is];
    }

    private function pop(): void
    {
        if (count($this->open) > 1) {
            $closed = array_pop($this->open);
            $top = &$this->open[count($this->open) - 1];
            $top['last'] = $closed['last'] ?? $top['last']; // LOWER(token) = ?
            if (!$closed['query']) {
                array_push($top['waiting'], ...$closed['waiting']);
            }
        }
    }

    private function endOfExpression(bool $next = false): void
    {
        $top = &$this->open[count($this->open) - 1];
        $top['column'] = $top['last'] = null;
        $top['waiting'] = [];
        $top['between'] = false;
        if ($next && $top['list'] !== null) {
            $top['outer'] = $top['list'][++$top['item']] ?? self::UNKNOWN;
        }
    }

    /** INSERT [OR …|IGNORE] INTO table [AS alias] [(columns)], then VALUES (…), (…), or SELECT …, or SET column = … */
    private function insert(int $at): int
    {
        $i = $at + 1;
        if ($this->is($i, '(')) {
            // Either MERGE's INSERT (columns) VALUES (…), or the function INSERT(…) or REPLACE(…)
            [$columns, $i] = $this->names($i);
            return $this->is($i, 'VALUES') ? $this->rows($i + 1, $columns)[0] : $at;
        }
        while (isset($this->types[$i]) && $this->types[$i] === 'word' && in_array(strtoupper($this->texts[$i]), self::BEFORE_TABLE, true)) {
            $i++;
        }
        for ($i++; $this->is($i, '.'); $i += 2); // schema.table
        $i += $this->is($i, 'AS') ? 2 : 0;
        $columns = [];
        if ($this->is($i, '(') && !$this->is($i + 1, 'SELECT') && !$this->is($i + 1, 'WITH')) {
            [$columns, $i] = $this->names($i);
        }
        $this->endOfExpression();
        // What may come first: OUTPUT (SQL Server), OVERRIDING … VALUE (PostgreSQL)
        while (isset($this->types[$i]) && !$this->is($i, 'VALUES') && !$this->is($i + 1, '(') && !$this->is($i, 'SELECT') && !$this->is($i, 'SET') && !$this->is($i, 'WITH') && !$this->is($i, '(')) {
            $i++;
        }
        if ($this->is($i, 'VALUES') || $this->is($i, 'VALUE')) { // (MySQL has both)
            return $this->rows($i + 1, $columns)[0];
        }
        $this->into = ['depth' => count($this->open) + ($this->is($i, '(') ? 1 : 0), 'columns' => $columns];
        return $i - 1;
    }

    /** The values of INSERT INTO table (columns) SELECT …, … */
    private function selected(int $i): int
    {
        $depth = count($this->open);
        $this->push(list: $this->into['columns'] ?? []);
        for ($i++; isset($this->types[$i]); $i++) {
            if (count($this->open) === $depth + 1 && ($this->is($i, 'FROM') || $this->is($i, 'WHERE') || $this->is($i, 'UNION') || $this->is($i, 'ON') || $this->is($i, ')'))) {
                break;
            }
            $i = $this->token($i);
        }
        $this->open = array_slice($this->open, 0, $depth);
        $this->endOfExpression();
        return $i - 1;
    }

    /**
     * Rows of values from token $i on.
     *
     * @param list<string> $columns
     * @return array{int, list<array{int, int}>} the last token, and which value of its row each placeholder is in
     */
    private function rows(int $i, array $columns): array
    {
        $items = [];
        $depth = count($this->open);
        while (true) {
            $i += $this->is($i, 'ROW') ? 1 : 0;
            if (!$this->is($i, '(')) {
                return [$i - 1, $items];
            }
            $this->push(list: $columns);
            for ($i++; isset($this->types[$i]) && !($this->is($i, ')') && count($this->open) === $depth + 1); $i++) {
                $before = count($this->found);
                $i = $this->token($i);
                for (; $before < count($this->found); $before++) {
                    $items[] = [$before, $this->open[$depth]['item']];
                }
            }
            $this->pop();
            $this->endOfExpression();
            if (!$this->is($i + 1, ',')) {
                return [$i, $items];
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
        [$end, $items] = $this->rows($i + 1, []);
        $at = $end + 1;
        if ($this->is($at, ')')) {
            $at += $this->is($at + 1, 'AS') ? 3 : 2;
            if ($this->is($at, '(')) {
                [$columns] = $this->names($at);
                foreach ($items as [$placeholder, $item]) {
                    $known = array_diff($this->found[$placeholder]['columns'], [self::UNKNOWN]);
                    $this->found[$placeholder]['columns'] = [...$known, $columns[$item] ?? self::UNKNOWN];
                }
            }
        }
        return $end;
    }

    /** @return array{list<string>, int} the names in the bracket at $i, and what comes after it */
    private function names(int $i): array
    {
        $names = [];
        $item = 0;
        for ($i++; isset($this->types[$i]) && !$this->is($i, ')'); $i++) {
            $item += $this->is($i, ',') ? 1 : 0;
            if (in_array($this->types[$i], ['word', 'quoted'], true)) {
                $names[$item] = $this->texts[$i];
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

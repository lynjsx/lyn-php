<?php

declare(strict_types=1);

namespace Lyn\Compiler\Client;

use Closure;
use Lyn\Compiler\Ast\JsxAttributeNode;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Captures;
use Lyn\Compiler\CompileError;
use Lyn\Compiler\Decisions;

/**
 * The part of a condition in markup or a handler that the server knows: `$may` in `{$may && $n < 5 ? $code : ''}`.
 * State can't change what it says, so a value it refuses isn't sent (see Captures and Decisions): known() finds these
 * parts, gives each a number as the analyzer does for the conditions of a component's ifs, and the browser gets the
 * answer instead of what the condition reads.
 *
 * In a list, `$row['open']` in `$row['open'] && $n < 5 ? $code : ''` is known for each row. The browser asks each row
 * itself; $code is sent when the server finds one row that allows it (see inRow()).
 */
trait ServerParts
{
    /** Numbers after those of the analyzer, so a component's ifs are asked first */
    private int $nextPart = Decisions::PARTS;

    private int $nextQuestion = Decisions::STATE + Decisions::PARTS;

    /** @var array<string, int> the numbers of the parts of what is being compiled, by their code */
    private array $partIds = [];

    /** @var \ArrayObject<int, array{code: string, vars: list<string>}> by number, for Captures */
    private \ArrayObject $parts;

    /** @var array<int, array{code: string, vars: list<string>, rows: array<int, true>}> parts that depend on a row */
    private array $rowParts = [];

    /** @var array<string, array{0: int, 1: bool}> conditions on state that ask the same have one number (see Decisions) */
    private array $questions = [];

    /**
     * The rows being compiled, innermost last, of lists whose rows the server knows: over is the PHP code of what they
     * come from, one for each of params, and filtered whether that leaves out rows.
     *
     * @var list<array{id: int, scope: Scope, names: array<string, true>, params: list<string>, over: list<string>, filtered: bool, vars: list<string>, rows: array<int, true>}>
     */
    private array $rows = [];

    private int $nextRow = 0;

    /** @var array<string, mixed>|null the rows (see $rows) the next function compiled is called with */
    private ?array $pendingRows = null;

    /** @var array<string, true> derived names being looked through */
    private array $lookedThrough = [];

    /**
     * A condition with the parts the server knows marked, as ifCond() and Decisions::may() take it.
     *
     * @param array<string, mixed> $n
     * @return array<string, mixed>
     */
    private function known(array $n, Scope $scope): array
    {
        if (!$this->serverKnows() || in_array($n['k'], ['decided', 'none', 'all', 'num', 'str', 'null'], true)) {
            return $n;
        }
        if ($n['k'] === 'bool') {
            return $n + ['may' => ['const' => $n['v']]];
        }
        $part = $this->serverPart($n, $scope);
        if ($part !== null && ($part['k'] === 'decided' || !in_array($n['k'], ['not', 'bin', 'tern'], true))) {
            return $part;
        }
        $more = static fn (array $tree): array => $n + ['may' => $tree];
        switch ($n['k']) {
            case 'not':
                $x = $this->known($n['x'], $scope);
                if (self::isDecided($x)) {
                    return ['k' => 'none', 'not' => $x, 'p' => $n['p']];
                }
                return self::isFollowed($x) ? $more(['not' => $x]) : $n;
            case 'bin':
                $op = ['&&' => '&&', 'and' => '&&', '||' => '||', 'or' => '||'][$n['op']] ?? null;
                if ($op !== null) {
                    $terms = [$this->known($n['l'], $scope), $this->known($n['r'], $scope)];
                    if (self::isDecided($terms)) {
                        return ['k' => 'all', 'op' => $op, 'terms' => $terms, 'p' => $n['p']];
                    }
                    return self::isFollowed($terms[0]) || self::isFollowed($terms[1]) ? $more(['op' => $op, 'terms' => $terms]) : $n;
                }
                // $show === true, false != $show
                foreach ([['l', 'r'], ['r', 'l']] as [$word, $of]) {
                    if ($n[$word]['k'] === 'bool' && in_array($n['op'], ['===', '!==', '==', '!='], true)) {
                        $x = $this->known($n[$of], $scope);
                        if (!self::isFollowed($x) || (strlen($n['op']) === 3 && !$this->isBoolean($n[$of], $scope))) {
                            break;
                        }
                        return $more($n[$word]['v'] === ($n['op'][0] === '=') ? $x : ['not' => $x]);
                    }
                }
                break;
            case 'tern':
            case 'if':
                $tree = ['cond' => $this->known($n['c'], $scope), 'then' => $this->known($n['t'], $scope), 'else' => $this->known($n['f'], $scope)];
                return array_filter($tree, self::isFollowed(...)) !== [] ? $more($tree) : $n;
            case 'elvis':
                return $more(['op' => '||', 'terms' => [$this->known($n['x'], $scope), $this->known($n['f'], $scope)]]);
            case 'match':
                $tree = ['expr' => ''];
                foreach (array_reverse($this->arms($n, $scope)) as [$cond, $arm]) {
                    $value = $this->known($arm['x'], $scope);
                    $tree = $cond === null ? $value : ['cond' => $cond, 'then' => $value, 'else' => $tree];
                }
                return $more($tree);
            case 'cast':
                $x = $n['type'] === 'bool' ? $this->known($n['x'], $scope) : $n;
                return self::isFollowed($x) ? $more($x) : $n;
            case 'var':
                $tree = $this->throughDerived($n, $scope, fn (array $ast): array => $this->known($ast, new Scope()));
                if ($tree !== null && self::isFollowed($tree)) {
                    return $more($tree);
                }
                break;
        }
        if ($part !== null) {
            return $part;
        }
        $question = $this->question($n, $scope);
        return $question === null ? $n : $n + ['asks' => $question];
    }

    /** Whether code compiled now runs on a page the server renders, which it can leave values out of. */
    private function serverKnows(): bool
    {
        return $this->captureStack !== [] && $this->component !== null && !$this->component->browser;
    }

    /** @param array<mixed> $tree whether something in it is the server's to decide */
    private static function isDecided(array $tree): bool
    {
        if (isset($tree['decide'])) {
            return true;
        }
        foreach ($tree as $key => $sub) {
            if (is_array($sub) && (is_int($key) || in_array($key, ['may', 'cond', 'then', 'else', 'not', 'terms'], true)) && self::isDecided($sub)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $tree whether Decisions::may() has something to go by */
    private static function isFollowed(array $tree): bool
    {
        return isset($tree['decide']) || isset($tree['terms']) || isset($tree['not']) || isset($tree['cond']) || isset($tree['may']) || isset($tree['asks']);
    }

    /**
     * $n as a decision of the server's; null when it isn't one. The browser gets the answer, but asks itself for what
     * depends on a row, and for permissions: it knows them (see Permissions), also after a visitor signs in.
     *
     * @param array<string, mixed> $n
     * @return array<string, mixed>|null
     */
    private function serverPart(array $n, Scope $scope): ?array
    {
        $found = $this->serverCode($n, $scope);
        if ($found === null) {
            return null;
        }
        $id = $this->part($found);
        $tree = ['decide' => $id, 'as' => [$id, true]];
        $asks = $found['rows'] !== [] || preg_match('/\bis_?allowed\(/i', $found['code']) === 1;
        return !$asks ? ['k' => 'decided', 'p' => $n['p']] + $tree : $n + ['may' => $tree];
    }

    /** @param array{code: string, vars: list<string>, rows: array<int, true>} $found */
    private function part(array $found): int
    {
        $id = $this->partIds[$found['code']] ??= $this->nextPart++;
        if ($found['rows'] === []) {
            $this->parts[$id] = $found;
        } else {
            $this->rowParts[$id] = $found;
        }
        return $id;
    }

    /**
     * What a condition on state asks, the same for all that always have the same answer, and whether it is true when
     * the answer is yes; null when its answer may change while the code runs.
     *
     * @param array<string, mixed> $n
     * @return array{0: int, 1: bool}|null
     */
    private function question(array $n, Scope $scope): ?array
    {
        if ($this->mode() !== 'render') {
            return null;
        }
        $found = $this->serverCode($n, $scope, true);
        if ($found === null || $found['rows'] !== []) {
            return null;
        }
        $same = true;
        if ($n['k'] === 'bin' && in_array($n['op'], ['!==', '!='], true)) {
            $same = false;
            $found = $this->serverCode(['op' => $n['op'] === '!==' ? '===' : '=='] + $n, $scope, true);
        }
        [$id, $way] = $this->questions[$found['code']] ??= [$this->nextQuestion++, true];
        return [$id, $way === $same];
    }

    /**
     * The conditions of a match's arms, in their order: [condition (null for default), arm]. Each says that the arm's
     * own test is met; that no arm before it was is for who asks them in order.
     *
     * @param array<string, mixed> $n
     * @return list<array{0: array<string, mixed>|null, 1: array<string, mixed>}>
     */
    private function arms(array $n, Scope $scope): array
    {
        $out = [];
        $default = null;
        foreach ($n['arms'] as $arm) {
            if ($arm['conds'] === null) {
                $default = [null, $arm];
                continue;
            }
            $terms = [];
            foreach ($arm['conds'] as $cond) {
                if ($n['subject']['k'] === 'bool' && $this->isBoolean($cond, $scope)) {
                    $terms[] = $n['subject']['v'] ? $this->known($cond, $scope) : ['not' => $this->known($cond, $scope)];
                } else {
                    $terms[] = $this->known(['k' => 'bin', 'op' => '===', 'l' => $n['subject'], 'r' => $cond, 'p' => $cond['p']], $scope);
                }
            }
            $out[] = [count($terms) === 1 ? $terms[0] : ['op' => '||', 'terms' => $terms], $arm];
        }
        return $default === null ? $out : [...$out, $default];
    }

    /** @param array<string, mixed> $n whether it is true or false, and nothing else that counts as one of them */
    private function isBoolean(array $n, Scope $scope): bool
    {
        return match ($n['k']) {
            'bool', 'not', 'isset', 'empty', 'decided', 'none', 'all' => true,
            'cast' => $n['type'] === 'bool',
            'bin' => in_array($n['op'], ['&&', 'and', '||', 'or', 'xor', '==', '!=', '===', '!==', '<', '>', '<=', '>='], true),
            'call' => (Builtins::get(strtolower(ltrim($n['name'], '\\')))[2] ?? null) === 'bool' && $this->env->resolve($n['name']) === null,
            'tern', 'if' => $this->isBoolean($n['t'], $scope) && $this->isBoolean($n['f'], $scope),
            'var' => $this->throughDerived($n, $scope, fn (array $ast): bool => $this->isBoolean($ast, new Scope())) ?? false,
            default => false,
        };
    }

    /**
     * What $look gives for the code of a name that is computed from state; null for any other.
     *
     * @template T
     * @param array<string, mixed> $n
     * @param Closure(array<string, mixed>): T $look
     * @return T|null
     */
    private function throughDerived(array $n, Scope $scope, Closure $look): mixed
    {
        $name = $n['name'];
        if ($scope->lookup($name) !== null || !isset($this->component->derived[$name]) || isset($this->component->states[$name]) || isset($this->lookedThrough[$name]) || isset($this->derivedActive[$name])) {
            return null;
        }
        $this->derivedAst[$name] ??= $this->treeAst($this->component->derived[$name]);
        $this->lookedThrough[$name] = true;
        $this->pushFrame('render', false);
        try {
            return $look($this->derivedAst[$name]);
        } finally {
            array_pop($this->frames);
            unset($this->lookedThrough[$name]);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Code that the server runs to answer

    /**
     * The PHP of an expression that has one value while the page is shown, the variables it reads and the rows (see
     * $rows) it depends on; null for one that reads state, the time or anything of the browser's. With $state, state
     * may be read, and nothing may be called that isn't PHP's own.
     *
     * @param array<string, mixed> $n
     * @return array{code: string, vars: list<string>, rows: array<int, true>}|null
     */
    private function serverCode(array $n, Scope $scope, bool $state = false): ?array
    {
        $vars = $rows = [];
        $code = $this->code($n, $scope, [], $state, $vars, $rows);
        return $code === null ? null : ['code' => $code, 'vars' => array_keys($vars), 'rows' => $rows];
    }

    /**
     * @param array<string, mixed> $n
     * @param array<string, true> $own parameters of functions inside the expression
     * @param array<string, true> $vars
     * @param array<int, true> $rows
     */
    private function code(array $n, Scope $scope, array $own, bool $state, array &$vars, array &$rows): ?string
    {
        $of = function (array $x) use ($scope, $own, $state, &$vars, &$rows): ?string {
            return $this->code($x, $scope, $own, $state, $vars, $rows);
        };
        $all = static function (array $xs) use ($of): ?array {
            $out = array_map($of, $xs);
            return in_array(null, $out, true) ? null : $out;
        };
        switch ($n['k']) {
            case 'num':
                return $n['php'] ?? $n['v'];
            case 'str':
                return var_export($n['v'], true);
            case 'bool':
                return $n['v'] ? 'true' : 'false';
            case 'null':
                return 'null';
            case 'ident':
                return isset(Builtins::CONSTANTS[$n['name']]) && $scope->lookup($n['name']) === null ? '\\' . $n['name'] : null;
            case 'tpl':
                $parts = $all($n['parts']);
                return $parts === null ? null : "('' . " . implode(' . ', [...$parts, "''"]) . ')';
            case 'var':
                return $this->varCode($n['name'], $scope, $own, $state, $vars, $rows);
            case 'idx':
            case 'prop':
                $obj = $of($n['obj']);
                $key = $n['k'] === 'prop' ? $n['name'] : ($n['index'] === null ? null : $of($n['index']));
                if ($obj === null || $key === null) {
                    return null;
                }
                if (!in_array($n['obj']['k'], ['var', 'idx', 'prop', 'call'], true)) {
                    $obj = "({$obj})";
                }
                return $n['k'] === 'idx' ? "{$obj}[{$key}]" : $obj . ($n['nullsafe'] ? '?->' : '->') . $key;
            case 'arr':
                $items = [];
                foreach ($n['items'] as $item) {
                    $key = $item['key'] === null ? '' : $of($item['key']);
                    $value = $item['x']['k'] === 'skip' ? null : $of($item['x']);
                    if ($key === null || $value === null) {
                        return null;
                    }
                    $items[] = ($item['spread'] ? '...' : '') . ($key === '' ? '' : "{$key} => ") . $value;
                }
                return '[' . implode(', ', $items) . ']';
            case 'not':
                $x = $of($n['x']);
                return $x === null ? null : "(!{$x})";
            case 'unary':
                $x = $of($n['x']);
                return $x === null ? null : "({$n['op']} {$x})";
            case 'cast':
                $x = $of($n['x']);
                return $x === null ? null : "(({$n['type']}) {$x})";
            case 'bin':
                $sides = $all([$n['l'], $n['r']]);
                return $sides === null || $n['op'] === 'instanceof' ? null : "({$sides[0]} {$n['op']} {$sides[1]})";
            case 'tern':
                $parts = $all([$n['c'], $n['t'], $n['f']]);
                return $parts === null ? null : "({$parts[0]} ? {$parts[1]} : {$parts[2]})";
            case 'elvis':
                $sides = $all([$n['x'], $n['f']]);
                return $sides === null ? null : "({$sides[0]} ?: {$sides[1]})";
            case 'isset':
                $xs = $all($n['xs']);
                return $xs === null ? null : '((' . implode(' ?? null) !== null && (', $xs) . ' ?? null) !== null)';
            case 'empty':
                $x = $of($n['x']);
                return $x === null ? null : "(!({$x} ?? null))";
            case 'match':
                $subject = $of($n['subject']);
                $arms = [];
                foreach ($n['arms'] as $arm) {
                    $conds = $arm['conds'] === null ? ['default'] : $all($arm['conds']);
                    $value = $of($arm['x']);
                    if ($conds === null || $value === null) {
                        return null;
                    }
                    $arms[] = implode(', ', $conds) . " => {$value}";
                }
                return $subject === null ? null : "match ({$subject}) { " . implode(', ', $arms) . ' }';
            case 'lambda':
                if ($n['style'] !== 'php' || $n['expr'] === null || $n['async'] || $state) {
                    return null;
                }
                $params = [];
                foreach ($n['params'] as $param) {
                    $default = $param['default'] === null ? '' : $of($param['default']);
                    if ($default === null) {
                        return null;
                    }
                    $own[$param['name']] = true;
                    $params[] = ($param['variadic'] ? '...' : '') . '$' . $param['name'] . ($default === '' ? '' : " = {$default}");
                }
                $body = $this->code($n['expr'], $scope, $own, $state, $vars, $rows);
                return $body === null ? null : 'fn (' . implode(', ', $params) . ") => {$body}";
            case 'call':
                if (!$this->serverMayCall($n, $state)) {
                    return null;
                }
                $args = [];
                foreach ($n['args'] as $arg) {
                    $x = $of($arg['x']);
                    if ($x === null) {
                        return null;
                    }
                    $args[] = ($arg['spread'] ? '...' : '') . ($arg['name'] === null ? '' : "{$arg['name']}: ") . $x;
                }
                return $n['name'] . '(' . implode(', ', $args) . ')';
        }
        return null; // markup, assignments, methods, Page::path(): not for the server to know
    }

    /**
     * @param array<string, true> $own
     * @param array<string, true> $vars
     * @param array<int, true> $rows
     */
    private function varCode(string $name, Scope $scope, array $own, bool $state, array &$vars, array &$rows): ?string
    {
        if (isset($own[$name])) {
            return '$' . $name;
        }
        $owner = $scope->owner($name);
        if ($owner !== null) {
            foreach ($this->rows as $row) {
                if ($row['scope'] === $owner && isset($row['names'][$name])) {
                    $rows[$row['id']] = true;
                    foreach ($row['rows'] as $outer => $_) {
                        $rows[$outer] = true;
                    }
                    return self::rowVar($row['id'], $name);
                }
            }
            return null;
        }
        $c = $this->component;
        if (isset($c->states[$name])) {
            return $state ? '$' . $name : null;
        }
        if (isset($c->callTriggers[$name]) || isset($c->derived[$name]) || isset($c->dependents[$name]) || $name === 'this' || in_array($name, self::SUPERGLOBALS, true)
            || (!isset($c->locals[$name]) && !in_array($name, $c->paramNames, true))) {
            return null;
        }
        $vars[$name] = true;
        return '$' . $name;
    }

    /** A row's variable where the server asks each row: rows of lists in lists can have the same names. */
    private static function rowVar(int $row, string $name): string
    {
        return "\$__row{$row}_{$name}";
    }

    /**
     * Whether the server can call a function to answer: PHP's own that give the same for the same arguments, and a
     * function of a .lyn file in markup, unless the browser runs it and it reads the time or a random number there.
     *
     * @param array<string, mixed> $n
     */
    private function serverMayCall(array $n, bool $state): bool
    {
        $lower = strtolower(ltrim($n['name'], '\\'));
        $symbol = $this->env->resolve($n['name']);
        if ($symbol === null) {
            $builtin = str_contains($lower, '\\') ? null : Builtins::get($lower);
            if (in_array($lower, ['is_allowed', 'isallowed'], true)) {
                return !$state;
            }
            return $builtin !== null && !$builtin[4] && !in_array($lower, Builtins::IMPURE, true);
        }
        if ($state || $symbol->isComponent() || $this->mode() !== 'render') {
            return false; // (a handler's call runs when it is clicked)
        }
        if (!$this->env->compilesToJs($symbol, $n['p'])) {
            return true;
        }
        $js = implode("\n", $this->env->helperClosure([$symbol->key()]));
        return preg_match('/__pe\.php\.(?:rand|random_int|time|z_index_\w+)\(/', $js) !== 1;
    }

    // ---------------------------------------------------------------------------------------------
    // Lists

    /**
     * The rows a function given to array_map() or array_filter() is called with; null when the server can't tell.
     *
     * @param array<string, mixed> $lambda
     * @param list<array<string, mixed>> $lists
     * @return array<string, mixed>|null
     */
    private function rowsOf(array $lambda, array $lists, Scope $scope): ?array
    {
        if (!$this->serverKnows()) {
            return null;
        }
        $written = self::writtenVars($lambda['stmts'] ?? $lambda['expr']);
        $row = ['names' => [], 'params' => [], 'over' => [], 'filtered' => false, 'vars' => [], 'rows' => []];
        foreach ($lists as $i => $list) {
            $param = $lambda['params'][$i] ?? null;
            if ($param === null) {
                break;
            }
            $over = $param['variadic'] || !$param['php'] ? null : $this->listCode($list, $scope);
            if ($over === null || (count($lists) > 1 && !$over['exact'])) {
                if ($i === 0) {
                    return null;
                }
                continue; // (what it is stays the browser's to know)
            }
            if (!isset($written[$param['name']])) {
                $row['names'][$param['name']] = true;
            }
            $row['params'][] = $param['name'];
            $row['over'][] = $over['code'];
            $row['filtered'] = $row['filtered'] || $over['filtered'];
            $row['vars'] = [...$row['vars'], ...$over['vars']];
            $row['rows'] += $over['rows'];
        }
        return $row['over'] === [] ? null : $row;
    }

    /**
     * The PHP of a list with every row that $n can have, whatever the state becomes: $n itself where it reads no
     * state (exact), $rows for array_slice($rows, 0, $shown), the rows the server's part of a filter leaves (filtered).
     *
     * @param array<string, mixed> $n
     * @return array{code: string, vars: list<string>, rows: array<int, true>, exact: bool, filtered: bool}|null
     */
    private function listCode(array $n, Scope $scope): ?array
    {
        $found = $this->serverCode($n, $scope);
        if ($found !== null) {
            return $found + ['exact' => true, 'filtered' => false];
        }
        $join = function (array $lists) use ($scope): ?array {
            $out = ['code' => '', 'vars' => [], 'rows' => [], 'exact' => false, 'filtered' => false];
            $codes = [];
            foreach ($lists as $list) {
                $one = $this->listCode($list, $scope);
                if ($one === null) {
                    return null;
                }
                $codes[] = "...\\array_values({$one['code']} ?: [])";
                $out['vars'] = [...$out['vars'], ...$one['vars']];
                $out['rows'] += $one['rows'];
                $out['filtered'] = $out['filtered'] || $one['filtered'];
            }
            return ['code' => '[' . implode(', ', $codes) . ']'] + $out;
        };
        switch ($n['k']) {
            case 'var':
                return $this->throughDerived($n, $scope, fn (array $ast): ?array => $this->listCode($ast, new Scope()));
            case 'tern':
            case 'if':
                return $join([$n['t'], $n['f']]);
            case 'elvis':
                return $join([$n['x'], $n['f']]);
            case 'bin':
                return $n['op'] === '??' ? $join([$n['l'], $n['r']]) : null;
            case 'call':
                $lower = strtolower(ltrim($n['name'], '\\'));
                $args = array_column($n['args'], 'x');
                if ($args === [] || $this->env->resolve($n['name']) !== null || array_filter($n['args'], static fn (array $a): bool => $a['spread'] || $a['name'] !== null) !== []) {
                    return null;
                }
                if (in_array($lower, ['array_values', 'array_reverse', 'array_slice', 'array_unique', 'array_diff', 'array_intersect'], true)) {
                    $of = $this->listCode($args[0], $scope);
                    return $of === null ? null : ['exact' => false] + $of;
                }
                if ($lower === 'array_merge') {
                    return $join($args);
                }
                return $lower === 'array_filter' ? $this->filteredCode($args, $scope) : null;
        }
        return null;
    }

    /**
     * The rows of array_filter($rows, fn($row) => $row['open'] && $n < 5) that $row['open'] leaves.
     *
     * @param list<array<string, mixed>> $args
     * @return array{code: string, vars: list<string>, rows: array<int, true>, exact: bool, filtered: bool}|null
     */
    private function filteredCode(array $args, Scope $scope): ?array
    {
        $of = $this->listCode($args[0], $scope);
        $keep = $args[1] ?? null;
        if ($of === null || $keep === null || $keep['k'] !== 'lambda' || $keep['expr'] === null || count($keep['params']) !== 1) {
            return $of === null ? null : ['exact' => false] + $of;
        }
        $row = $this->rowsOf($keep, [$args[0]], $scope);
        if ($row === null) {
            return ['exact' => false] + $of;
        }
        $inner = $scope->child();
        $inner->declare($keep['params'][0]['name'], 'php', Scope::phpVar($keep['params'][0]['name']));
        $row = ['id' => $this->nextRow++, 'scope' => $inner] + $row;
        $this->rows[] = $row;
        try {
            $path = Decisions::visible(Decisions::may($this->known($keep['expr'], $inner), true));
        } finally {
            array_pop($this->rows);
        }
        if ($path === true) {
            return ['exact' => false] + $of;
        }
        $vars = $of['vars'];
        $rows = $of['rows'];
        $code = $this->pathCode($path, $vars, $rows);
        unset($rows[$row['id']]);
        $param = self::rowVar($row['id'], $keep['params'][0]['name']);
        return ['code' => "\\array_filter({$of['code']} ?: [], fn ({$param}) => {$code})", 'vars' => $vars, 'rows' => $rows, 'exact' => false, 'filtered' => true];
    }

    /**
     * Compiles a function that is called with each of $rows. What it reads behind a condition on the row is read when
     * the server finds a row the condition allows.
     *
     * @template T
     * @param array<string, mixed>|null $row see rowsOf()
     * @param Closure(): T $compile
     * @return T
     */
    private function inRow(?array $row, Scope $scope, Closure $compile): mixed
    {
        if ($row === null) {
            return $compile();
        }
        $row = ['id' => $this->nextRow++, 'scope' => $scope] + $row;
        $this->rows[] = $row;
        $this->captureStack[] = $this->newCaptures();
        try {
            $out = $compile();
        } finally {
            array_pop($this->rows);
            $read = array_pop($this->captureStack);
        }
        $outer = $this->captureStack[count($this->captureStack) - 1];
        foreach ($read->paths() as $at) {
            $outer->add($this->forAnyRow($at['path'], $row), $at);
        }
        return $out;
    }

    /**
     * When $path can be reached in one of the rows at least.
     *
     * @param bool|array<int, mixed> $path
     * @param array<string, mixed> $row
     * @return bool|array<int, mixed>
     */
    private function forAnyRow(bool|array $path, array $row): bool|array
    {
        $vars = $row['vars'];
        $rows = [];
        $code = $this->pathCode($path, $vars, $rows);
        if (!isset($rows[$row['id']]) && !$row['filtered']) {
            return $path;
        }
        unset($rows[$row['id']]);
        $params = implode(', ', array_map(static fn (string $p): string => self::rowVar($row['id'], $p), $row['params']));
        $id = $this->part([
            'code' => "\\Lyn\\Runtime\\ComponentContext::anyRow(fn ({$params}) => {$code}, " . implode(', ', $row['over']) . ')',
            'vars' => array_values(array_unique($vars)),
            'rows' => $rows + $row['rows'],
        ]);
        return Decisions::both(Decisions::visible($this->path), [$id, true, false]);
    }

    /**
     * @param bool|array<int, mixed> $path
     * @param list<string> $vars
     * @param array<int, true> $rows
     */
    private function pathCode(bool|array $path, array &$vars, array &$rows): string
    {
        return Decisions::code($path, function (int $id) use (&$vars, &$rows): string {
            $part = $this->rowParts[$id] ?? $this->parts[$id] ?? null;
            if ($part !== null) {
                $vars = [...$vars, ...$part['vars']];
            }
            if (isset($this->rowParts[$id])) {
                $rows += $part['rows'];
                return "((bool) {$part['code']})";
            }
            return Captures::ask($id, $part['code'] ?? $this->component->decisions[$id]['expr'], '@');
        });
    }

    private function newCaptures(): Captures
    {
        return new Captures($this->component->decisions ?? [], $this->parts);
    }

    // ---------------------------------------------------------------------------------------------
    // Where a condition leads

    /**
     * Compiles $compile where $cond came out as $value.
     *
     * @template T
     * @param array<string, mixed> $cond from known()
     * @param Closure(): T $compile
     * @return T
     */
    private function where(array $cond, bool $value, Closure $compile): mixed
    {
        $outer = $this->path;
        $this->path = $this->after($cond, $value);
        try {
            return $compile();
        } finally {
            $this->path = $outer;
        }
    }

    /**
     * Compiles an element where the visitor has the permissions it asks for.
     *
     * @template T
     * @param list<string> $keys permissions as JavaScript strings
     * @param Closure(): T $compile
     * @return T
     */
    private function wherePermitted(JsxElementNode $node, array $keys, bool $own, Scope $scope, Closure $compile): mixed
    {
        $asked = array_map(static fn (string $key): array => ['k' => 'str', 'v' => (string) json_decode($key), 'p' => $node->offset], $keys);
        foreach ($node->attributes as $attr) {
            if ($own && $attr->name === 'permission' && $attr->kind !== JsxAttributeNode::KIND_BOOL) {
                $asked[] = $attr->expr === null ? ['k' => 'str', 'v' => (string) $attr->value, 'p' => $node->offset] : $this->parse($attr->expr)->parseExpressionOnly();
            }
        }
        foreach ($asked as $key) {
            $inner = $compile;
            $cond = $this->known(['k' => 'call', 'name' => '\\is_allowed', 'args' => [['name' => null, 'x' => $key, 'spread' => false]], 'p' => $node->offset], $scope);
            $compile = fn (): mixed => $this->where($cond, true, $inner);
        }
        return $compile();
    }

    /**
     * Whether what comes after these statements isn't reached from them.
     *
     * @param list<array<string, mixed>> $stmts
     */
    private static function leaves(array $stmts): bool
    {
        $last = $stmts === [] ? null : $stmts[count($stmts) - 1];
        return match ($last['k'] ?? null) {
            'return', 'throw', 'break', 'continue' => true,
            'block' => self::leaves($last['body']),
            'if' => $last['else'] !== null && self::leaves($last['then']) && self::leaves($last['else'])
                && array_filter($last['elifs'], static fn (array $elif): bool => !self::leaves($elif[1])) === [],
            default => false,
        };
    }

    /**
     * The path after an if statement: from its branches that go on.
     *
     * @param array<string, mixed> $s
     * @return bool|array<int, mixed>
     */
    private function pathAfterIf(array $s, Scope $scope): bool|array
    {
        $outer = $this->path;
        $on = false;
        try {
            foreach ([[$s['c'], $s['then']], ...$s['elifs']] as [$c, $body]) {
                $cond = $this->known($c, $scope);
                if (!self::leaves($body)) {
                    $on = Decisions::either($on, $this->after($cond, true));
                }
                $this->path = $this->after($cond, false);
            }
            if ($s['else'] === null || !self::leaves($s['else'])) {
                $on = Decisions::either($on, $this->path);
            }
        } finally {
            $this->path = $outer;
        }
        return Decisions::bounded($on);
    }
}

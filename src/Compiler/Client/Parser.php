<?php

declare(strict_types=1);

namespace Lyn\Compiler\Client;

use Closure;
use Lyn\Compiler\CompileError;

/**
 * Parses the PHP that Lyn runs in the browser (markup expressions, event handlers, helper bodies)
 * into a small array-based AST. It accepts the PHP expression and statement subset the browser supports,
 * plus the JS-flavoured parts of event handlers: (e) => ..., e.target.value, async and await.
 *
 * Anything outside that subset is a CompileError pointing at the offending source position, so
 * nothing unsupported ever reaches the browser silently.
 *
 * AST nodes are arrays with 'k' (kind) and 'p' (offset in the .lyn source).
 */
final class Parser
{
    private const PLACEHOLDER = '/^\/\*__PE_JSX_(\d+)__\*\/$/';

    /** Infix binding powers: [left bp, right bp]. Right bp lower than left means right-associative. */
    private const INFIX = [
        'or' => [1, 2], 'xor' => [3, 4], 'and' => [5, 6],
        '??' => [10, 10],
        '||' => [11, 12], '&&' => [13, 14],
        '|' => [15, 16], '^' => [17, 18], '&' => [19, 20],
        '==' => [21, 22], '!=' => [21, 22], '===' => [21, 22], '!==' => [21, 22], '<=>' => [21, 22],
        '<' => [23, 24], '>' => [23, 24], '<=' => [23, 24], '>=' => [23, 24],
        '.' => [25, 26],
        '<<' => [27, 28], '>>' => [27, 28],
        '+' => [29, 30], '-' => [29, 30],
        '*' => [31, 32], '/' => [31, 32], '%' => [31, 32],
        'instanceof' => [37, 38],
        '**' => [42, 41],
    ];
    private const TERNARY_BP = 8;
    private const NOT_BP = 35;
    private const UNARY_BP = 39;
    private const ASSIGN_BP = 7;

    private const ASSIGN_OPS = ['=', '+=', '-=', '*=', '/=', '.=', '%=', '**=', '??=', '&=', '|=', '^=', '<<=', '>>='];

    /** @var list<array{t: int|string, v: string, p: int}> */
    private array $toks = [];
    private int $i = 0;
    private int $n = 0;

    /** When > 0, a bare identifier followed by => is not an arrow function (array keys, match arms). */
    private int $noBareArrow = 0;
    /** Numbers the temporaries of destructuring assignments (see destructure()) */
    private int $destructures = 0;

    /**
     * @param Closure(int): int $sourceOffset maps a byte position in $code to an offset in the .lyn source
     */
    public function __construct(
        private readonly string $code,
        private readonly Closure $sourceOffset,
    ) {
        $this->tokenize();
    }

    /** @return array<string, mixed> */
    public function parseExpressionOnly(): array
    {
        $expr = $this->parseExpr(0);
        if ($this->i < $this->n) {
            $tok = $this->toks[$this->i];
            if ($tok['t'] === ';') {
                throw $this->errorAt("Unexpected ';': only a single expression is allowed here", $tok);
            }
            throw $this->errorAt("Unexpected '{$tok['v']}'", $tok);
        }
        return $expr;
    }

    // ---------------------------------------------------------------------------------------------
    // Tokens

    private function tokenize(): void
    {
        $raw = token_get_all('<?php ' . $this->code);
        $pos = -6;
        foreach ($raw as $idx => $tok) {
            $text = is_array($tok) ? $tok[1] : $tok;
            $start = $pos;
            $pos += strlen($text);
            if ($idx === 0) {
                continue; // <?php
            }
            if (is_array($tok)) {
                $id = $tok[0];
                if ($id === T_WHITESPACE || $id === T_DOC_COMMENT) {
                    continue;
                }
                if ($id === T_COMMENT) {
                    if (preg_match(self::PLACEHOLDER, $text)) {
                        $this->toks[] = ['t' => 'JSX', 'v' => $text, 'p' => $start];
                    }
                    continue;
                }
                if ($id === T_CLOSE_TAG || $id === T_INLINE_HTML || $id === T_OPEN_TAG || $id === T_OPEN_TAG_WITH_ECHO) {
                    throw $this->error('PHP open/close tags are not allowed here', $start);
                }
                // PHP 8.1 tells & before a variable (a reference: &$x, fn(&$x)) from other & (fn&(), $a & $b);
                // both are '&' here, as before
                if ($id === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG || $id === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG) {
                    $id = '&';
                }
                $this->toks[] = ['t' => $id, 'v' => $text, 'p' => $start];
            } else {
                $this->toks[] = ['t' => $text, 'v' => $text, 'p' => $start];
            }
        }
        $this->n = count($this->toks);
    }

    /** @return array{t: int|string, v: string, p: int}|null */
    private function peek(int $k = 0): ?array
    {
        return $this->toks[$this->i + $k] ?? null;
    }

    private function is(int|string $type, int $k = 0): bool
    {
        $tok = $this->toks[$this->i + $k] ?? null;
        return $tok !== null && $tok['t'] === $type;
    }

    /** @return array{t: int|string, v: string, p: int} */
    private function next(): array
    {
        $tok = $this->toks[$this->i] ?? null;
        if ($tok === null) {
            throw $this->error('Unexpected end of code', strlen($this->code));
        }
        $this->i++;
        return $tok;
    }

    /** @return array{t: int|string, v: string, p: int} */
    private function expect(int|string $type, string $what): array
    {
        $tok = $this->toks[$this->i] ?? null;
        if ($tok === null) {
            throw $this->error("Expected {$what} but the code ended", strlen($this->code));
        }
        if ($tok['t'] !== $type) {
            throw $this->errorAt("Expected {$what} but found '{$tok['v']}'", $tok);
        }
        $this->i++;
        return $tok;
    }

    private function pos(): int
    {
        $tok = $this->toks[$this->i] ?? null;
        return $tok === null ? strlen($this->code) : $tok['p'];
    }

    private function src(int $pos): int
    {
        return ($this->sourceOffset)($pos);
    }

    private function error(string $message, int $pos): CompileError
    {
        return new CompileError($message, $this->src($pos));
    }

    /** @param array{t: int|string, v: string, p: int} $tok */
    private function errorAt(string $message, array $tok): CompileError
    {
        return $this->error($message, $tok['p']);
    }

    /**
     * Operator text of a token, normalized (case-insensitive keywords lowercased).
     *
     * @param array{t: int|string, v: string, p: int} $tok
     */
    private function opText(array $tok): string
    {
        return match ($tok['t']) {
            T_LOGICAL_OR => 'or',
            T_LOGICAL_AND => 'and',
            T_LOGICAL_XOR => 'xor',
            T_INSTANCEOF => 'instanceof',
            T_IS_NOT_EQUAL => '!=', // also <>
            default => is_string($tok['t']) ? $tok['t'] : $tok['v'],
        };
    }

    private static function isIdentifierText(string $text): bool
    {
        return (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $text);
    }

    // ---------------------------------------------------------------------------------------------
    // Statements

    /** @return array<string, mixed>|null */
    private function parseStatement(): ?array
    {
        $tok = $this->peek();
        if ($tok === null) {
            return null;
        }
        $p = $this->src($tok['p']);

        switch ($tok['t']) {
            case ';':
                $this->i++;
                return null;
            case '{':
                $this->i++;
                $body = $this->parseBlockBody();
                return ['k' => 'block', 'body' => $body, 'p' => $p];
            case T_IF:
                return $this->parseIf();
            case T_FOREACH:
                return $this->parseForeach();
            case T_FOR:
                return $this->parseFor();
            case T_WHILE:
                $this->i++;
                $this->expect('(', "'(' after while");
                $cond = $this->parseExpr(0);
                $this->expect(')', "')'");
                $body = $this->parseBody('while');
                return ['k' => 'while', 'c' => $cond, 'body' => $body, 'p' => $p];
            case T_DO:
                $this->i++;
                $body = $this->parseBody('do');
                $this->expect(T_WHILE, "'while' after do { ... }");
                $this->expect('(', "'('");
                $cond = $this->parseExpr(0);
                $this->expect(')', "')'");
                $this->endStatement();
                return ['k' => 'dowhile', 'c' => $cond, 'body' => $body, 'p' => $p];
            case T_SWITCH:
                return $this->parseSwitch();
            case T_RETURN:
                $this->i++;
                $value = null;
                if (!$this->is(';') && !$this->is('}') && $this->peek() !== null) {
                    $value = $this->parseExpr(0);
                }
                $this->endStatement();
                return ['k' => 'return', 'x' => $value, 'p' => $p];
            case T_BREAK:
            case T_CONTINUE:
                $this->i++;
                if ($this->is(T_LNUMBER)) {
                    $levels = (int) $this->next()['v'];
                    if ($levels !== 1) {
                        throw $this->errorAt("'{$tok['v']} {$levels}' is not supported in browser code", $tok);
                    }
                }
                $this->endStatement();
                return ['k' => $tok['t'] === T_BREAK ? 'break' : 'continue', 'p' => $p];
            case T_TRY:
                return $this->parseTry();
            case T_THROW:
                $this->i++;
                $value = $this->parseExpr(0);
                $this->endStatement();
                return ['k' => 'throw', 'x' => $value, 'p' => $p];
            case T_UNSET:
                $this->i++;
                $this->expect('(', "'(' after unset");
                $targets = [];
                while (!$this->is(')')) {
                    $targets[] = $this->parseExpr(0);
                    if (!$this->is(')')) {
                        $this->expect(',', "',' or ')'");
                    }
                }
                $this->i++;
                $this->endStatement();
                return ['k' => 'unset', 'xs' => $targets, 'p' => $p];
            case T_ECHO:
            case T_PRINT:
                throw $this->errorAt("'{$tok['v']}' does not work in the browser; render values in markup or update state instead", $tok);
            case T_GLOBAL:
                throw $this->errorAt("'global' variables are not available in the browser", $tok);
            case T_STATIC:
                if (!$this->is(T_FN, 1) && !$this->is(T_FUNCTION, 1) && !$this->is(T_DOUBLE_COLON, 1)) {
                    throw $this->errorAt("'static' variables are not available in the browser", $tok);
                }
                break;
            case T_FUNCTION:
                if ($this->peek(1) !== null && $this->peek(1)['t'] === T_STRING) {
                    throw $this->errorAt('Named functions cannot be declared here', $tok);
                }
                break;
            case T_CLASS:
            case T_INTERFACE:
            case T_TRAIT:
            case T_ENUM:
                throw $this->errorAt('Classes cannot be declared here', $tok);
            case T_GOTO:
            case T_DECLARE:
            case T_NAMESPACE:
            case T_USE:
            case T_CONST:
                throw $this->errorAt("'{$tok['v']}' is not supported in browser code", $tok);
        }

        $expr = $this->parseExpr(0);
        $this->endStatement();
        return ['k' => 'expr', 'x' => $expr, 'p' => $p];
    }

    private function endStatement(): void
    {
        if ($this->is(';')) {
            $this->i++;
            return;
        }
        // The last statement of a block or of a whole handler may omit its ';'
        if ($this->peek() === null || $this->is('}')) {
            return;
        }
        $tok = $this->peek();
        throw $this->errorAt("Expected ';' but found '{$tok['v']}'", $tok);
    }

    /** @return list<array<string, mixed>> statements up to and including the closing '}' */
    private function parseBlockBody(): array
    {
        $stmts = [];
        while (!$this->is('}')) {
            if ($this->peek() === null) {
                throw $this->error("Missing '}'", strlen($this->code));
            }
            $stmt = $this->parseStatement();
            if ($stmt !== null) {
                $stmts[] = $stmt;
            }
        }
        $this->i++;
        return $stmts;
    }

    /** @return list<array<string, mixed>> */
    private function parseBody(string $keyword): array
    {
        if ($this->is(':')) {
            throw $this->errorAt("The alternative syntax '{$keyword} (...):' is not supported in browser code; use braces", $this->peek());
        }
        if ($this->is('{')) {
            $this->i++;
            return $this->parseBlockBody();
        }
        $stmt = $this->parseStatement();
        return $stmt === null ? [] : [$stmt];
    }

    /** @return array<string, mixed> */
    private function parseIf(): array
    {
        $p = $this->src($this->next()['p']);
        $this->expect('(', "'(' after if");
        $cond = $this->parseExpr(0);
        $this->expect(')', "')'");
        $then = $this->parseBody('if');
        $elifs = [];
        $else = null;
        while (true) {
            if ($this->is(T_ELSEIF)) {
                $this->i++;
                $this->expect('(', "'(' after elseif");
                $c = $this->parseExpr(0);
                $this->expect(')', "')'");
                $elifs[] = [$c, $this->parseBody('elseif')];
                continue;
            }
            if ($this->is(T_ELSE)) {
                $this->i++;
                if ($this->is(T_IF)) {
                    $this->i++;
                    $this->expect('(', "'(' after else if");
                    $c = $this->parseExpr(0);
                    $this->expect(')', "')'");
                    $elifs[] = [$c, $this->parseBody('else if')];
                    continue;
                }
                $else = $this->parseBody('else');
            }
            break;
        }
        return ['k' => 'if', 'c' => $cond, 'then' => $then, 'elifs' => $elifs, 'else' => $else, 'p' => $p];
    }

    /** @return array<string, mixed> */
    private function parseForeach(): array
    {
        $p = $this->src($this->next()['p']);
        $this->expect('(', "'(' after foreach");
        $subject = $this->parseExpr(0);
        $this->expect(T_AS, "'as'");
        $first = $this->parseForeachTarget();
        $key = null;
        $value = $first;
        if ($this->is(T_DOUBLE_ARROW)) {
            $this->i++;
            if (!is_string($first)) {
                throw $this->errorAt('A foreach key must be a $variable', $this->peek());
            }
            $key = $first;
            $value = $this->parseForeachTarget();
        }
        $this->expect(')', "')'");
        $body = $this->parseBody('foreach');
        // foreach ($rows as [$a, $b]): the loop gets a variable of its own, destructured first thing in the body
        if (is_array($value)) {
            $var = '__lynf' . ($this->destructures++);
            array_unshift($body, ['k' => 'expr', 'x' => $this->destructure($value, ['k' => 'var', 'name' => $var, 'p' => $value['p']]), 'p' => $value['p']]);
            $value = $var;
        }
        return ['k' => 'foreach', 'subject' => $subject, 'key' => $key, 'val' => $value, 'body' => $body, 'p' => $p];
    }

    /** @return string|array<string, mixed> a variable's name, or the 'arr' pattern of [$a, $b] and list($a, $b) */
    private function parseForeachTarget(): string|array
    {
        if ($this->is('&')) {
            throw $this->errorAt('foreach by reference (&$value) is not supported in browser code; assign through the array key instead', $this->peek());
        }
        if ($this->is('[') || $this->is(T_LIST)) {
            $tok = $this->next();
            if ($tok['t'] === T_LIST) {
                $this->expect('(', "'(' after list");
            }
            return $this->parseArrayLiteral($tok['t'] === T_LIST ? ')' : ']', $this->src($tok['p']));
        }
        $tok = $this->expect(T_VARIABLE, 'a $variable');
        return substr($tok['v'], 1);
    }

    /** @return array<string, mixed> */
    private function parseFor(): array
    {
        $p = $this->src($this->next()['p']);
        $this->expect('(', "'(' after for");
        $parts = [];
        foreach ([';', ';', ')'] as $end) {
            $exprs = [];
            while (!$this->is($end)) {
                $exprs[] = $this->parseExpr(0);
                if (!$this->is($end)) {
                    $this->expect(',', "',' or '{$end}'");
                }
            }
            $this->i++;
            $parts[] = $exprs;
        }
        $body = $this->parseBody('for');
        return ['k' => 'for', 'init' => $parts[0], 'cond' => $parts[1], 'step' => $parts[2], 'body' => $body, 'p' => $p];
    }

    /** @return array<string, mixed> */
    private function parseSwitch(): array
    {
        $p = $this->src($this->next()['p']);
        $this->expect('(', "'(' after switch");
        $subject = $this->parseExpr(0);
        $this->expect(')', "')'");
        $this->expect('{', "'{'");
        $cases = [];
        while (!$this->is('}')) {
            if ($this->is(T_CASE)) {
                $this->i++;
                $test = $this->parseExpr(0);
            } elseif ($this->is(T_DEFAULT)) {
                $this->i++;
                $test = null;
            } else {
                $tok = $this->peek();
                if ($tok === null) {
                    throw $this->error("Missing '}' after switch", strlen($this->code));
                }
                throw $this->errorAt("Expected 'case' or 'default' but found '{$tok['v']}'", $tok);
            }
            if (!$this->is(':') && !$this->is(';')) {
                $this->expect(':', "':'");
            }
            $this->i++;
            $body = [];
            while (!$this->is(T_CASE) && !$this->is(T_DEFAULT) && !$this->is('}')) {
                if ($this->peek() === null) {
                    throw $this->error("Missing '}' after switch", strlen($this->code));
                }
                $stmt = $this->parseStatement();
                if ($stmt !== null) {
                    $body[] = $stmt;
                }
            }
            $cases[] = ['test' => $test, 'body' => $body];
        }
        $this->i++;
        return ['k' => 'switch', 'subject' => $subject, 'cases' => $cases, 'p' => $p];
    }

    /** @return array<string, mixed> */
    private function parseTry(): array
    {
        $p = $this->src($this->next()['p']);
        $this->expect('{', "'{' after try");
        $body = $this->parseBlockBody();
        $catchVar = null;
        $catch = null;
        $finally = null;
        while ($this->is(T_CATCH)) {
            $catchTok = $this->next();
            if ($catch !== null) {
                throw $this->errorAt('Only one catch block is supported in browser code; catch \\Throwable and check the error inside it', $catchTok);
            }
            $this->expect('(', "'(' after catch");
            // Exception types: Name | Name ...
            do {
                $type = $this->next();
                if (!in_array($type['t'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    throw $this->errorAt('Expected an exception class name', $type);
                }
            } while ($this->is('|') && $this->next());
            if ($this->is(T_VARIABLE)) {
                $catchVar = substr($this->next()['v'], 1);
            }
            $this->expect(')', "')'");
            $this->expect('{', "'{'");
            $catch = $this->parseBlockBody();
        }
        if ($this->is(T_FINALLY)) {
            $this->i++;
            $this->expect('{', "'{' after finally");
            $finally = $this->parseBlockBody();
        }
        if ($catch === null && $finally === null) {
            throw $this->error("'try' needs a catch or finally block", $this->pos());
        }
        return ['k' => 'try', 'body' => $body, 'catchVar' => $catchVar, 'catch' => $catch, 'finally' => $finally, 'p' => $p];
    }

    // ---------------------------------------------------------------------------------------------
    // Expressions

    /** @return array<string, mixed> */
    private function parseExpr(int $minBp): array
    {
        $left = $this->parsePrefix();

        while (true) {
            $tok = $this->peek();
            if ($tok === null) {
                break;
            }
            $op = $this->opText($tok);

            // Assignment binds to the nearest lvalue regardless of precedence, as in PHP ($a && $b = 1)
            if (in_array($op, self::ASSIGN_OPS, true) && self::isLvalue($left)) {
                $this->i++;
                if ($op === '=' && $this->is('&')) {
                    throw $this->errorAt('Assignment by reference (=&) is not supported in browser code', $this->peek());
                }
                $value = $this->parseExpr(self::ASSIGN_BP);
                $left = ['k' => 'assign', 'op' => $op, 'target' => $left, 'value' => $value, 'p' => $left['p']];
                continue;
            }
            if ($op === '=' && $left['k'] === 'arr') {
                $this->i++;
                if ($this->is('&')) {
                    throw $this->errorAt('Assignment by reference (=&) is not supported in browser code', $this->peek());
                }
                $left = $this->destructure($left, $this->parseExpr(self::ASSIGN_BP));
                continue;
            }
            if (in_array($op, self::ASSIGN_OPS, true)) {
                if ($left['k'] === 'arr') {
                    throw $this->errorAt("Destructuring takes '=', not '{$op}'", $tok);
                }
                throw $this->errorAt("Cannot assign to this expression", $tok);
            }

            if ($op === '?') {
                if (self::TERNARY_BP < $minBp) {
                    break;
                }
                $this->i++;
                if ($this->is(':')) {
                    $this->i++;
                    $else = $this->parseExpr(self::TERNARY_BP + 1);
                    $left = ['k' => 'elvis', 'x' => $left, 'f' => $else, 'p' => $left['p']];
                } else {
                    $then = $this->parseExpr(0);
                    $this->expect(':', "':' in the ternary operator");
                    $else = $this->parseExpr(self::TERNARY_BP + 1);
                    $left = ['k' => 'tern', 'c' => $left, 't' => $then, 'f' => $else, 'p' => $left['p']];
                }
                if ($this->is('?')) {
                    throw $this->errorAt('Nested ternary operators need parentheses', $this->peek());
                }
                continue;
            }

            if (!isset(self::INFIX[$op])) {
                break;
            }
            [$lbp, $rbp] = self::INFIX[$op];
            if ($lbp < $minBp) {
                break;
            }
            $this->i++;
            if ($op === 'instanceof') {
                throw $this->errorAt("'instanceof' is not supported in browser code", $tok);
            }
            $right = $this->parseExpr($rbp);
            $left = ['k' => 'bin', 'op' => $op, 'l' => $left, 'r' => $right, 'p' => $left['p']];
        }

        return $left;
    }

    /**
     * [$a, 'k' => $b, [$c, $d]] = $value (and list(...) = $value), as a 'destructure' node: the value in a temporary,
     * then one plain assignment for each target, of a 'pick' of the temporary (its item at that key), so the passes
     * that look for assignments see these too. Items without a key take the keys 0, 1, 2...; an empty item skips one.
     *
     * @param array<string, mixed> $pattern an 'arr' node
     * @param array<string, mixed> $value
     * @return array<string, mixed>
     */
    private function destructure(array $pattern, array $value): array
    {
        $tmp = '__lynd' . ($this->destructures++);
        $assigns = [];
        $next = 0;
        $keyed = null;
        foreach ($pattern['items'] as $item) {
            if ($item['spread']) {
                throw new CompileError('Spread (...) is not allowed when destructuring', $item['x']['p']);
            }
            if ($keyed !== null && $keyed !== ($item['key'] !== null)) {
                throw new CompileError('Cannot mix keyed and unkeyed items when destructuring', $item['x']['p']);
            }
            $keyed = $item['key'] !== null;
            $key = $item['key'] ?? ['k' => 'num', 'v' => (string) $next++, 'p' => $item['x']['p']];
            if ($item['x']['k'] === 'skip') {
                continue;
            }
            $pick = ['k' => 'pick', 'tmp' => $tmp, 'key' => $key, 'p' => $item['x']['p']];
            if ($item['x']['k'] === 'arr') {
                $assigns[] = $this->destructure($item['x'], $pick);
            } elseif (self::isLvalue($item['x'])) {
                $assigns[] = ['k' => 'assign', 'op' => '=', 'target' => $item['x'], 'value' => $pick, 'p' => $item['x']['p']];
            } else {
                throw new CompileError('Only variables and array items can be assigned when destructuring', $item['x']['p']);
            }
        }
        return ['k' => 'destructure', 'tmp' => $tmp, 'value' => $value, 'assigns' => $assigns, 'p' => $pattern['p']];
    }

    /** @param array<string, mixed> $node */
    private static function isLvalue(array $node): bool
    {
        return in_array($node['k'], ['var', 'idx', 'prop'], true);
    }

    /** @return array<string, mixed> */
    private function parsePrefix(): array
    {
        $tok = $this->peek();
        if ($tok === null) {
            throw $this->error('Expected an expression but the code ended', strlen($this->code));
        }
        $p = $this->src($tok['p']);
        $t = $tok['t'];

        switch (true) {
            case $t === '!':
                $this->i++;
                return ['k' => 'not', 'x' => $this->parseExpr(self::NOT_BP), 'p' => $p];
            case $t === '-' || $t === '+' || $t === '~':
                $this->i++;
                return ['k' => 'unary', 'op' => $t, 'x' => $this->parseExpr(self::UNARY_BP), 'p' => $p];
            case $t === '@':
                $this->i++;
                return $this->parseExpr(self::UNARY_BP);
            case $t === '&':
                throw $this->errorAt('References (&) are not supported in browser code', $tok);
            case $t === T_INC || $t === T_DEC:
                $this->i++;
                $target = $this->parseExpr(self::UNARY_BP);
                if (!self::isLvalue($target)) {
                    throw $this->errorAt("'{$tok['v']}' needs a variable", $tok);
                }
                return ['k' => 'incdec', 'op' => $tok['v'], 'prefix' => true, 'x' => $target, 'p' => $p];
            case in_array($t, [T_INT_CAST, T_DOUBLE_CAST, T_STRING_CAST, T_BOOL_CAST, T_ARRAY_CAST, T_OBJECT_CAST, T_UNSET_CAST], true):
                $this->i++;
                $type = strtolower(trim($tok['v'], "() \t"));
                $type = match ($type) {
                    'integer' => 'int',
                    'double', 'real' => 'float',
                    'boolean' => 'bool',
                    'binary' => 'string',
                    default => $type,
                };
                if (!in_array($type, ['int', 'float', 'string', 'bool', 'array'], true)) {
                    throw $this->errorAt("The ({$type}) cast is not supported in browser code", $tok);
                }
                return ['k' => 'cast', 'type' => $type, 'x' => $this->parseExpr(self::UNARY_BP), 'p' => $p];
            case $t === T_STRING && strtolower($tok['v']) === 'await' && $this->peek(1) !== null && !in_array($this->peek(1)['t'], [';', ')', ',', T_DOUBLE_ARROW], true):
                throw $this->errorAt(
                    "'await' is not supported in Lyn: server functions are awaited automatically, and external browser calls use [\$data, \$status, \$error, \$loading, \$run] = call(...)",
                    $tok,
                );
            case $t === T_NEW:
                return $this->parseNew();
            case $t === T_CLONE:
                throw $this->errorAt("'clone' is not supported in browser code", $tok);
            case $t === T_PRINT || $t === T_ECHO:
                throw $this->errorAt("'{$tok['v']}' does not work in the browser", $tok);
            case $t === T_THROW:
                $this->i++;
                return ['k' => 'throwexpr', 'x' => $this->parseExpr(0), 'p' => $p];
            case in_array($t, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL, T_EXIT, T_YIELD, T_YIELD_FROM], true):
                throw $this->errorAt("'{$tok['v']}' is not available in the browser", $tok);
        }

        return $this->parsePostfix($this->parsePrimary());
    }

    /** @return array<string, mixed> */
    private function parseNew(): array
    {
        $tok = $this->next();
        $class = $this->peek();
        if ($class !== null && in_array($class['t'], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)) {
            $short = ltrim(strrchr('\\' . $class['v'], '\\'), '\\');
            if (preg_match('/(Exception|Error)$/', $short)) {
                $this->i++;
                $args = $this->is('(') ? $this->parseArgs() : [];
                return ['k' => 'newerror', 'cls' => $short, 'args' => $args, 'p' => $this->src($tok['p'])];
            }
        }
        throw $this->errorAt("'new' is only supported for exceptions in browser code (throw new \\RuntimeException('...'))", $tok);
    }

    /** @return array<string, mixed> */
    private function parsePrimary(): array
    {
        $tok = $this->next();
        $p = $this->src($tok['p']);
        $t = $tok['t'];

        if ($t === T_VARIABLE) {
            $name = substr($tok['v'], 1);
            return ['k' => 'var', 'name' => $name, 'p' => $p];
        }
        if ($t === '$') {
            throw $this->errorAt('Variable variables ($$name) are not supported in browser code', $tok);
        }
        if ($t === T_LNUMBER || $t === T_DNUMBER) {
            return ['k' => 'num', 'v' => self::numberLiteral($tok['v'], $t === T_DNUMBER), 'php' => $tok['v'], 'p' => $p];
        }
        if ($t === T_CONSTANT_ENCAPSED_STRING) {
            return ['k' => 'str', 'v' => self::decodeStringLiteral($tok['v']), 'p' => $p];
        }
        if ($t === '"') {
            return $this->parseInterpolated($tok);
        }
        if ($t === T_START_HEREDOC) {
            throw $this->errorAt('Heredoc and nowdoc strings are not supported in browser code', $tok);
        }
        if ($t === '`') {
            throw $this->errorAt('Shell commands (backticks) are not available in the browser', $tok);
        }
        if ($t === '[') {
            return $this->parseArrayLiteral(']', $p);
        }
        if ($t === T_ARRAY) {
            $this->expect('(', "'(' after array");
            return $this->parseArrayLiteral(')', $p);
        }
        if ($t === T_LIST) {
            // list($a, $b) = ...: the same as [$a, $b] = ... (an 'arr' node is only ever assigned to when it isn't a value)
            $this->expect('(', "'(' after list");
            $pattern = $this->parseArrayLiteral(')', $p);
            if (!$this->is('=')) {
                throw $this->errorAt('list() can only be assigned to', $this->peek() ?? $tok);
            }
            return $pattern;
        }
        if ($t === T_ISSET) {
            $this->expect('(', "'(' after isset");
            $items = [];
            while (!$this->is(')')) {
                $items[] = $this->parseExpr(0);
                if (!$this->is(')')) {
                    $this->expect(',', "',' or ')'");
                }
            }
            $this->i++;
            if ($items === []) {
                throw $this->errorAt('isset() needs at least one argument', $tok);
            }
            return ['k' => 'isset', 'xs' => $items, 'p' => $p];
        }
        if ($t === T_EMPTY) {
            $this->expect('(', "'(' after empty");
            $x = $this->parseExpr(0);
            $this->expect(')', "')'");
            return ['k' => 'empty', 'x' => $x, 'p' => $p];
        }
        if ($t === T_MATCH) {
            return $this->parseMatch($p);
        }
        if ($t === 'JSX') {
            preg_match(self::PLACEHOLDER, $tok['v'], $m);
            return ['k' => 'jsx', 'id' => (int) $m[1], 'p' => $p];
        }
        if ($t === '(') {
            // JS-style arrow function: (a, b) => ...
            if ($this->isArrowAfterParen($this->i - 1)) {
                $this->i--;
                return $this->parseArrowFunction(false, $p);
            }
            $inner = $this->parseExpr(0);
            $this->expect(')', "')'");
            $inner['paren'] = true;
            return $inner;
        }
        if ($t === T_FN) {
            $this->i--;
            return $this->parseArrowFunction(false, $p);
        }
        if ($t === T_FUNCTION) {
            $this->i--;
            return $this->parseClosure(false, $p);
        }
        if ($t === T_STATIC && ($this->is(T_FN) || $this->is(T_FUNCTION))) {
            return $this->is(T_FN) ? $this->parseArrowFunction(false, $p) : $this->parseClosure(false, $p);
        }
        if ($t === T_STRING && strtolower($tok['v']) === 'async') {
            if ($this->is(T_FN) || $this->is('(') && $this->isArrowAfterParen($this->i) || $this->is(T_STRING) && $this->is(T_DOUBLE_ARROW, 1) || $this->is(T_FUNCTION)) {
                throw $this->errorAt(
                    "'async' is not supported in Lyn: server functions run asynchronously automatically, and external browser calls use [\$data, \$status, \$error, \$loading, \$run] = call(...)",
                    $tok,
                );
            }
        }
        if ($t === T_STRING && $this->noBareArrow === 0 && $this->is(T_DOUBLE_ARROW)) {
            // JS-style single-parameter arrow: e => ...
            $this->i--;
            return $this->parseArrowFunction(false, $p);
        }
        if ($t === T_STRING || $t === T_NAME_FULLY_QUALIFIED || $t === T_NAME_QUALIFIED || $t === T_NAME_RELATIVE) {
            $name = $tok['v'];
            if ($t === T_NAME_FULLY_QUALIFIED) {
                $name = substr($name, 1);
            }
            if ($this->is(T_DOUBLE_COLON)) {
                $this->next(); // ::
                if ($this->peek() === null || !self::isIdentifierText($this->peek()['v']) || !$this->is('(', 1)) {
                    throw $this->errorAt("Static access ({$name}::...) is not available in the browser", $tok);
                }
                $method = $this->next()['v'];
                $args = $this->parseArgs();
                return ['k' => 'scall', 'class' => $tok['v'], 'method' => $method, 'args' => $args, 'p' => $p];
            }
            if (str_contains($tok['v'], '\\') && !$this->is('(')) {
                throw $this->errorAt("Namespaced name '{$tok['v']}' is not available in the browser", $tok);
            }
            $lower = strtolower($name);
            if ($lower === 'true' || $lower === 'false') {
                return ['k' => 'bool', 'v' => $lower === 'true', 'p' => $p];
            }
            if ($lower === 'null') {
                return ['k' => 'null', 'p' => $p];
            }
            if ($this->is('(')) {
                $args = $this->parseArgs();
                // Keep the name as written (with a leading backslash if fully qualified) for name resolution
                return ['k' => 'call', 'name' => $tok['v'], 'args' => $args, 'p' => $p];
            }
            return ['k' => 'ident', 'name' => $name, 'p' => $p];
        }
        if ($t === T_STATIC) {
            throw $this->errorAt("'static' is not available in the browser", $tok);
        }
        if (in_array($t, [T_LINE, T_FILE, T_DIR, T_CLASS_C, T_FUNC_C, T_METHOD_C, T_NS_C, T_TRAIT_C], true)) {
            throw $this->errorAt("Magic constant {$tok['v']} is not available in the browser", $tok);
        }

        throw $this->errorAt("Unexpected '{$tok['v']}'", $tok);
    }

    /** Whether the '(' at token index $parenIdx starts a JS arrow function: (...) => */
    private function isArrowAfterParen(int $parenIdx): bool
    {
        $depth = 0;
        for ($k = $parenIdx; $k < $this->n; $k++) {
            $t = $this->toks[$k]['t'];
            if ($t === '(' || $t === '[' || $t === '{') {
                $depth++;
            } elseif ($t === ')' || $t === ']' || $t === '}') {
                $depth--;
                if ($depth === 0) {
                    $next = $this->toks[$k + 1] ?? null;
                    if ($next === null) {
                        return false;
                    }
                    if ($next['t'] === T_DOUBLE_ARROW) {
                        return true;
                    }
                    // (Type $x): ReturnType => ...
                    return $next['t'] === ':' && $this->toks[$parenIdx + 1]['t'] !== ')' && $this->returnTypeThenArrow($k + 1);
                }
            }
        }
        return false;
    }

    private function returnTypeThenArrow(int $colonIdx): bool
    {
        for ($k = $colonIdx + 1; $k < $this->n; $k++) {
            $t = $this->toks[$k]['t'];
            if ($t === T_DOUBLE_ARROW) {
                return true;
            }
            if (!in_array($t, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_STATIC, '?', '|', T_CALLABLE], true)) {
                return false;
            }
        }
        return false;
    }

    /**
     * Arrow functions: fn($x) => expr, (e) => expr, e => expr, (e) => { statements }.
     *
     * @return array<string, mixed>
     */
    private function parseArrowFunction(bool $async, int $p): array
    {
        $style = 'js';
        if ($this->is(T_FN)) {
            $this->i++;
            $style = 'php';
            if ($this->is('&')) {
                throw $this->errorAt('Returning by reference is not supported in browser code', $this->peek());
            }
        }
        if ($this->is(T_STRING)) {
            $param = $this->next();
            $params = [['name' => $param['v'], 'php' => false, 'default' => null, 'variadic' => false, 'p' => $this->src($param['p'])]];
        } else {
            $params = $this->parseParams();
        }
        $this->skipReturnType();
        $this->expect(T_DOUBLE_ARROW, "'=>'");
        if ($this->is('{')) {
            $this->i++;
            $body = $this->parseBlockBody();
            return ['k' => 'lambda', 'params' => $params, 'stmts' => $body, 'expr' => null, 'async' => $async, 'style' => $style, 'uses' => null, 'p' => $p];
        }
        $saved = $this->noBareArrow;
        $this->noBareArrow = 0;
        $expr = $this->parseExpr(self::ASSIGN_BP);
        $this->noBareArrow = $saved;
        return ['k' => 'lambda', 'params' => $params, 'stmts' => null, 'expr' => $expr, 'async' => $async, 'style' => $style, 'uses' => null, 'p' => $p];
    }

    /** @return array<string, mixed> */
    private function parseClosure(bool $async, int $p): array
    {
        $this->expect(T_FUNCTION, "'function'");
        if ($this->is('&')) {
            throw $this->errorAt('Returning by reference is not supported in browser code', $this->peek());
        }
        $params = $this->parseParams();
        $uses = [];
        if ($this->is(T_USE)) {
            $this->i++;
            $this->expect('(', "'(' after use");
            while (!$this->is(')')) {
                $byRef = $this->is('&');
                if ($byRef) {
                    $this->i++;
                }
                $v = $this->expect(T_VARIABLE, 'a $variable in use (...)');
                $uses[] = ['name' => substr($v['v'], 1), 'byRef' => $byRef, 'p' => $this->src($v['p'])];
                if (!$this->is(')')) {
                    $this->expect(',', "',' or ')'");
                }
            }
            $this->i++;
        }
        $this->skipReturnType();
        $this->expect('{', "'{'");
        $body = $this->parseBlockBody();
        return ['k' => 'lambda', 'params' => $params, 'stmts' => $body, 'expr' => null, 'async' => $async, 'style' => 'php', 'uses' => $uses, 'p' => $p];
    }

    private function skipReturnType(): void
    {
        if (!$this->is(':')) {
            return;
        }
        $this->i++;
        while ($this->peek() !== null && in_array($this->peek()['t'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_STATIC, T_CALLABLE, '?', '|', '(', ')', '&'], true)) {
            $this->i++;
        }
    }

    /** @return list<array{name: string, php: bool, default: array<string, mixed>|null, variadic: bool, p: int}> */
    private function parseParams(): array
    {
        $this->expect('(', "'('");
        $params = [];
        while (!$this->is(')')) {
            // Skip type declarations (int, ?string, Foo|Bar, attributes are not expected here)
            while ($this->peek() !== null && in_array($this->peek()['t'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_ARRAY, T_CALLABLE, T_STATIC, '?', '|'], true)
                && !($this->peek()['t'] === T_STRING && in_array($this->peek(1)['t'] ?? null, [',', ')', '='], true))) {
                $this->i++;
            }
            if ($this->is('&')) {
                throw $this->errorAt('By-reference parameters (&$x) are not supported in browser code', $this->peek());
            }
            $variadic = false;
            if ($this->is(T_ELLIPSIS)) {
                $this->i++;
                $variadic = true;
            }
            $tok = $this->next();
            if ($tok['t'] === T_VARIABLE) {
                $name = substr($tok['v'], 1);
                $php = true;
            } elseif ($tok['t'] === T_STRING) {
                $name = $tok['v'];
                $php = false;
            } else {
                throw $this->errorAt("Expected a parameter name but found '{$tok['v']}'", $tok);
            }
            $default = null;
            if ($this->is('=')) {
                $this->i++;
                $default = $this->parseExpr(self::ASSIGN_BP);
            }
            $params[] = ['name' => $name, 'php' => $php, 'default' => $default, 'variadic' => $variadic, 'p' => $this->src($tok['p'])];
            if (!$this->is(')')) {
                $this->expect(',', "',' or ')'");
            }
        }
        $this->i++;
        return $params;
    }

    /** @return list<array{name: string|null, x: array<string, mixed>, spread: bool}> */
    private function parseArgs(): array
    {
        $this->expect('(', "'('");
        $args = [];
        $saved = $this->noBareArrow;
        $this->noBareArrow = 0;
        while (!$this->is(')')) {
            if ($this->is(T_ELLIPSIS)) {
                $ell = $this->next();
                if ($this->is(')') && $args === []) {
                    throw $this->errorAt('First-class callable syntax (fn(...)) is not supported in browser code', $ell);
                }
                $args[] = ['name' => null, 'x' => $this->parseExpr(0), 'spread' => true];
            } elseif ($this->peek() !== null && self::isIdentifierText($this->peek()['v']) && $this->is(':', 1) && !$this->is(T_DOUBLE_COLON, 1)) {
                $nameTok = $this->next();
                $this->i++; // ':'
                $args[] = ['name' => $nameTok['v'], 'x' => $this->parseExpr(0), 'spread' => false];
            } else {
                $args[] = ['name' => null, 'x' => $this->parseExpr(0), 'spread' => false];
            }
            if (!$this->is(')')) {
                $this->expect(',', "',' or ')'");
            }
        }
        $this->i++;
        $this->noBareArrow = $saved;
        return $args;
    }

    /** @return array<string, mixed> */
    private function parseArrayLiteral(string $closer, int $p): array
    {
        $items = [];
        $this->noBareArrow++;
        try {
            while (!$this->is($closer)) {
                if ($this->peek() === null) {
                    throw $this->error("Missing '{$closer}'", strlen($this->code));
                }
                if ($this->is(',')) {
                    // [, $b] = ...: a slot destructuring skips; in a value, an error (see the 'skip' node)
                    $items[] = ['key' => null, 'x' => ['k' => 'skip', 'p' => $this->src($this->peek()['p'])], 'spread' => false];
                    $this->i++;
                    continue;
                }
                if ($this->is(T_ELLIPSIS)) {
                    $this->i++;
                    $items[] = ['key' => null, 'x' => $this->parseExpr(0), 'spread' => true];
                } else {
                    if ($this->is('&')) {
                        throw $this->errorAt('References (&) are not supported in browser code', $this->peek());
                    }
                    $first = $this->parseExpr(0);
                    if ($this->is(T_DOUBLE_ARROW)) {
                        $this->i++;
                        $items[] = ['key' => $first, 'x' => $this->parseExpr(0), 'spread' => false];
                    } else {
                        $items[] = ['key' => null, 'x' => $first, 'spread' => false];
                    }
                }
                if (!$this->is($closer)) {
                    $this->expect(',', "',' or '{$closer}'");
                }
            }
            $this->i++;
        } finally {
            $this->noBareArrow--;
        }
        return ['k' => 'arr', 'items' => $items, 'p' => $p];
    }

    /** @return array<string, mixed> */
    private function parseMatch(int $p): array
    {
        $this->expect('(', "'(' after match");
        $subject = $this->parseExpr(0);
        $this->expect(')', "')'");
        $this->expect('{', "'{'");
        $arms = [];
        $this->noBareArrow++;
        try {
            while (!$this->is('}')) {
                $conds = [];
                if ($this->is(T_DEFAULT)) {
                    $this->i++;
                    $conds = null;
                } else {
                    while (true) {
                        $conds[] = $this->parseExpr(0);
                        if ($this->is(',') && !$this->is(T_DOUBLE_ARROW, 1)) {
                            $this->i++;
                            continue;
                        }
                        if ($this->is(',')) {
                            $this->i++;
                        }
                        break;
                    }
                }
                $this->expect(T_DOUBLE_ARROW, "'=>' in match");
                $this->noBareArrow--;
                $value = $this->parseExpr(0);
                $this->noBareArrow++;
                $arms[] = ['conds' => $conds, 'x' => $value];
                if (!$this->is('}')) {
                    $this->expect(',', "',' or '}'");
                }
            }
            $this->i++;
        } finally {
            $this->noBareArrow--;
        }
        return ['k' => 'match', 'subject' => $subject, 'arms' => $arms, 'p' => $p];
    }

    /**
     * @param array<string, mixed> $left
     * @return array<string, mixed>
     */
    private function parsePostfix(array $left): array
    {
        while (true) {
            $tok = $this->peek();
            if ($tok === null) {
                return $left;
            }
            $t = $tok['t'];

            if ($t === '[') {
                $this->i++;
                if ($this->is(']')) {
                    $this->i++;
                    $left = ['k' => 'idx', 'obj' => $left, 'index' => null, 'p' => $left['p']];
                    continue;
                }
                $saved = $this->noBareArrow;
                $this->noBareArrow = 0;
                $index = $this->parseExpr(0);
                $this->noBareArrow = $saved;
                $this->expect(']', "']'");
                $left = ['k' => 'idx', 'obj' => $left, 'index' => $index, 'p' => $left['p']];
                continue;
            }

            if ($t === T_OBJECT_OPERATOR || $t === T_NULLSAFE_OBJECT_OPERATOR) {
                $this->i++;
                $nameTok = $this->next();
                if (!self::isIdentifierText($nameTok['v'])) {
                    throw $this->errorAt('Dynamic property names are not supported in browser code', $nameTok);
                }
                $nullsafe = $t === T_NULLSAFE_OBJECT_OPERATOR;
                if ($this->is('(')) {
                    $args = $this->parseArgs();
                    $left = ['k' => 'mcall', 'obj' => $left, 'name' => $nameTok['v'], 'args' => $args, 'nullsafe' => $nullsafe, 'p' => $left['p']];
                } else {
                    $left = ['k' => 'prop', 'obj' => $left, 'name' => $nameTok['v'], 'nullsafe' => $nullsafe, 'p' => $left['p']];
                }
                continue;
            }

            // JS-style member access on JS values: e.target.value, e.preventDefault()
            if ($t === '.' && self::isJsValue($left)) {
                $nameTok = $this->peek(1);
                if ($nameTok !== null && self::isIdentifierText($nameTok['v']) && !in_array($nameTok['t'], [T_VARIABLE, T_CONSTANT_ENCAPSED_STRING], true)) {
                    $this->i += 2;
                    if ($this->is('(')) {
                        $args = $this->parseArgs();
                        $left = ['k' => 'mcall', 'obj' => $left, 'name' => $nameTok['v'], 'args' => $args, 'nullsafe' => false, 'js' => true, 'p' => $left['p']];
                    } else {
                        $left = ['k' => 'prop', 'obj' => $left, 'name' => $nameTok['v'], 'nullsafe' => false, 'js' => true, 'p' => $left['p']];
                    }
                    continue;
                }
            }

            if ($t === '(') {
                $args = $this->parseArgs();
                $left = ['k' => 'ccall', 'callee' => $left, 'args' => $args, 'p' => $left['p']];
                continue;
            }

            if ($t === T_INC || $t === T_DEC) {
                if (!self::isLvalue($left)) {
                    return $left;
                }
                $this->i++;
                $left = ['k' => 'incdec', 'op' => $tok['v'], 'prefix' => false, 'x' => $left, 'p' => $left['p']];
                continue;
            }

            if ($t === T_DOUBLE_COLON) {
                throw $this->errorAt('Static access (::) is not available in the browser', $tok);
            }

            return $left;
        }
    }

    /** @param array<string, mixed> $node */
    private static function isJsValue(array $node): bool
    {
        if (!empty($node['paren'])) {
            return false;
        }
        return match ($node['k']) {
            // PHP constants (PHP_EOL . 'x') concatenate; everything else (e.target, Math.max, JSON.stringify) is a JS value
            'ident' => !preg_match('/^(PHP_|M_|E_|SORT_|COUNT_|JSON_|ARRAY_|STR_|MB_|ENT_)[A-Z0-9_]*$/', $node['name']),
            'prop', 'mcall' => !empty($node['js']),
            default => false,
        };
    }

    /** @return array<string, mixed> */
    /** @param array{t: int|string, v: string, p: int} $openTok */
    private function parseInterpolated(array $openTok): array
    {
        $parts = [];
        $p = $this->src($openTok['p']);
        while (true) {
            $tok = $this->next();
            $t = $tok['t'];
            if ($t === '"') {
                break;
            }
            if ($t === T_ENCAPSED_AND_WHITESPACE) {
                $parts[] = ['k' => 'str', 'v' => self::decodeDoubleQuoted($tok['v']), 'p' => $this->src($tok['p'])];
                continue;
            }
            if ($t === T_VARIABLE) {
                $node = ['k' => 'var', 'name' => substr($tok['v'], 1), 'p' => $this->src($tok['p'])];
                // Simple syntax: "$a[0]", "$a[key]", "$a->b"
                if ($this->is('[')) {
                    $this->i++;
                    $keyTok = $this->next();
                    $key = match ($keyTok['t']) {
                        T_NUM_STRING => self::interpolatedNumberKey($keyTok['v'], $this->src($keyTok['p'])),
                        T_STRING => ['k' => 'str', 'v' => $keyTok['v'], 'p' => $this->src($keyTok['p'])],
                        T_VARIABLE => ['k' => 'var', 'name' => substr($keyTok['v'], 1), 'p' => $this->src($keyTok['p'])],
                        '-' => self::interpolatedNumberKey('-' . $this->expect(T_NUM_STRING, 'a number')['v'], $this->src($keyTok['p'])),
                        default => throw $this->errorAt('Unsupported array key in string interpolation', $keyTok),
                    };
                    $this->expect(']', "']'");
                    $node = ['k' => 'idx', 'obj' => $node, 'index' => $key, 'p' => $node['p']];
                } elseif ($this->is(T_OBJECT_OPERATOR) || $this->is(T_NULLSAFE_OBJECT_OPERATOR)) {
                    $nullsafe = $this->next()['t'] === T_NULLSAFE_OBJECT_OPERATOR;
                    $nameTok = $this->expect(T_STRING, 'a property name');
                    $node = ['k' => 'prop', 'obj' => $node, 'name' => $nameTok['v'], 'nullsafe' => $nullsafe, 'p' => $node['p']];
                }
                $parts[] = $node;
                continue;
            }
            if ($t === T_CURLY_OPEN) {
                $parts[] = $this->parseExpr(0);
                $this->expect('}', "'}'");
                continue;
            }
            // "${var}", the one thing left that PHP's tokenizer puts in a string
            throw $this->errorAt('The "${var}" interpolation syntax is not supported in browser code; use "{$var}"', $tok);
        }
        return ['k' => 'tpl', 'parts' => $parts, 'p' => $p];
    }

    /**
     * The key of "$a[12]": an integer only when written as PHP writes integers, so "$a[01]" and "$a[-0]" read the
     * string keys '01' and '-0', as in PHP.
     *
     * @return array<string, mixed>
     */
    private static function interpolatedNumberKey(string $text, int $p): array
    {
        return (string) (int) $text === $text ? ['k' => 'num', 'v' => $text, 'p' => $p] : ['k' => 'str', 'v' => $text, 'p' => $p];
    }

    // ---------------------------------------------------------------------------------------------
    // Literals

    public static function numberLiteral(string $text, bool $isFloat): string
    {
        $clean = str_replace('_', '', $text);
        if ($isFloat) {
            return $clean[0] === '.' ? '0' . $clean : $clean;
        }
        $lower = strtolower($clean);
        if (str_starts_with($lower, '0x') || str_starts_with($lower, '0b') || str_starts_with($lower, '0o')) {
            return $lower;
        }
        if (strlen($clean) > 1 && $clean[0] === '0') {
            return '0o' . substr($clean, 1); // legacy octal 0755
        }
        return $clean;
    }

    public static function decodeStringLiteral(string $literal): string
    {
        $q = $literal[0];
        $inner = substr($literal, 1, -1);
        if ($q === "'") {
            return strtr($inner, ['\\\\' => '\\', "\\'" => "'"]);
        }
        return self::decodeDoubleQuoted($inner);
    }

    public static function decodeDoubleQuoted(string $s): string
    {
        return (string) preg_replace_callback(
            '/\\\\(?:([nrtvef\\\\$"])|([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|u\{([0-9A-Fa-f]+)\})/',
            static function (array $m): string {
                if (($m[1] ?? '') !== '') {
                    return match ($m[1]) {
                        'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'e' => "\e", 'f' => "\f",
                        '\\' => '\\', '$' => '$', '"' => '"',
                    };
                }
                if (($m[2] ?? '') !== '') {
                    return chr(octdec($m[2]) & 0xFF);
                }
                if (($m[3] ?? '') !== '') {
                    return chr(hexdec($m[3]));
                }
                return mb_chr((int) hexdec($m[4]), 'UTF-8') ?: '';
            },
            $s,
        );
    }
}

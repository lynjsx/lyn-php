<?php

declare(strict_types=1);

namespace Lyn\Compiler;

/**
 * What the server's decisions (the conditions that read no state, see ComponentAnalyzer::condition()) leave open: the
 * server keeps a value off the page when the browser code that reads it can't run there, whatever the state becomes.
 *
 * An answer is true, false, or depends on a decision: [its number, the answer when it went true, the answer when it
 * went false]. The lowest number comes first, so the same answer always looks the same, and a condition is only asked
 * after the ones before it in the source (`if (!$user) ... elseif ($user->isAdmin())`).
 *
 * A condition that reads state has a number from STATE up: the browser evaluates a tree with one state, so in
 * `if ($open && !$admin) ... elseif ($open) ...` both `$open`s are the same. visible() leaves those out again.
 *
 * @phpstan-type Answer bool|array{0: int, 1: mixed, 2: mixed}
 */
final class Decisions
{
    public const STATE = 1_000_000;

    /** The numbers from here to STATE are of conditions in markup and handlers (see Client\ServerParts) */
    public const PARTS = 500_000;

    /** An answer bigger than this forgets how conditions on state hang together, so more may be sent */
    private const FOLLOWED = 200;

    /**
     * Whether a condition can come out as $value on this page.
     *
     * @param array<string, mixed> $cond a condition() of a tree
     * @return Answer
     */
    public static function may(array $cond, bool $value): bool|array
    {
        if (isset($cond['const'])) {
            return $cond['const'] === $value;
        }
        if (isset($cond['decide'])) {
            [$id, $same] = $cond['as'];
            return [$id, $same === $value, $same !== $value];
        }
        if (isset($cond['cond'])) {
            return self::bounded(self::either(
                self::both(self::may($cond['cond'], true), self::may($cond['then'], $value)),
                self::both(self::may($cond['cond'], false), self::may($cond['else'], $value)),
            ));
        }
        if (isset($cond['not'])) {
            return self::may($cond['not'], !$value);
        }
        if (isset($cond['terms'])) {
            $all = ($cond['op'] === '&&') === $value;
            $out = $all;
            foreach ($cond['terms'] as $term) {
                $out = self::bounded(self::join($all, $out, self::may($term, $value)));
            }
            return $out;
        }
        if (isset($cond['may'])) {
            return self::may($cond['may'], $value);
        }
        if (isset($cond['asks'])) {
            [$id, $same] = $cond['asks'];
            return [$id, $same === $value, $same !== $value];
        }
        return true;
    }

    /**
     * When an answer can be true whatever the state becomes: what the server has to go by.
     *
     * @param Answer $f
     * @return Answer
     */
    public static function visible(bool|array $f): bool|array
    {
        if (is_bool($f)) {
            return $f;
        }
        if ($f[0] >= self::STATE) {
            return true; // (the conditions on state come last, and an answer that is never true is false)
        }
        $t = self::visible($f[1]);
        $e = self::visible($f[2]);
        return $t === $e ? $t : [$f[0], $t, $e];
    }

    /**
     * @param Answer $f
     * @return Answer
     */
    public static function bounded(bool|array $f): bool|array
    {
        return self::size($f) > self::FOLLOWED ? self::visible($f) : $f;
    }

    /**
     * @param Answer $a
     * @param Answer $b
     * @return Answer
     */
    public static function both(bool|array $a, bool|array $b): bool|array
    {
        return self::join(true, $a, $b);
    }

    /**
     * @param Answer $a
     * @param Answer $b
     * @return Answer
     */
    public static function either(bool|array $a, bool|array $b): bool|array
    {
        return self::join(false, $a, $b);
    }

    /**
     * An answer as PHP code.
     *
     * @param Answer $f
     * @param \Closure(int): string $decision the code of a decision
     */
    public static function code(bool|array $f, \Closure $decision): string
    {
        if (is_bool($f)) {
            return $f ? 'true' : 'false';
        }
        [$id, $t, $e] = $f;
        $d = $decision($id);
        return match (true) {
            $t === true && $e === false => $d,
            $t === false && $e === true => "!{$d}",
            $t === true => "({$d} || " . self::code($e, $decision) . ')',
            $e === true => "(!{$d} || " . self::code($t, $decision) . ')',
            $e === false => "({$d} && " . self::code($t, $decision) . ')',
            $t === false => "(!{$d} && " . self::code($e, $decision) . ')',
            default => "({$d} ? " . self::code($t, $decision) . ' : ' . self::code($e, $decision) . ')',
        };
    }

    /** @param Answer $f */
    public static function size(bool|array $f): int
    {
        return is_bool($f) ? 0 : 1 + self::size($f[1]) + self::size($f[2]);
    }

    /**
     * Numbers the decisions in a list of trees again, by where they are in the source.
     *
     * @param array<mixed> $trees
     * @param array<int, int> $numbers
     * @param array<int, array{0: int, 1: bool}> $as by the old numbers: the new number of the first decision that asks
     *        the same, and whether it goes the same way
     * @return array<mixed>
     */
    public static function renumber(array $trees, array $numbers, array $as): array
    {
        if (isset($trees['decide']) && is_int($trees['decide'])) {
            $trees['as'] = $as[$trees['decide']];
            $trees['decide'] = $numbers[$trees['decide']];
            return $trees;
        }
        foreach ($trees as $key => $value) {
            if (is_array($value)) {
                $trees[$key] = self::renumber($value, $numbers, $as);
            }
        }
        return $trees;
    }

    /**
     * @param Answer $a
     * @param Answer $b
     * @return Answer
     */
    private static function join(bool $and, bool|array $a, bool|array $b): bool|array
    {
        if (is_bool($a)) {
            return $a === $and ? $b : $a;
        }
        if (is_bool($b)) {
            return $b === $and ? $a : $b;
        }
        if ($a === $b) {
            return $a;
        }
        $id = min($a[0], $b[0]);
        [$at, $ae] = $a[0] === $id ? [$a[1], $a[2]] : [$a, $a];
        [$bt, $be] = $b[0] === $id ? [$b[1], $b[2]] : [$b, $b];
        $t = self::join($and, $at, $bt);
        $e = self::join($and, $ae, $be);
        return $t === $e ? $t : [$id, $t, $e];
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Runtime\ComponentRegistry;

/**
 * A value behind a condition that the server refuses isn't on the page, also when the condition reads state as well
 * (`{$may && $n < 5 ? $code : ''}`): state can't change what the server's part says. Each component here is rendered
 * for a visitor who may and for one who may not, the second one's whole page is searched, and in both the browser has
 * to show after each click what the server shows for that state.
 */
final class RefusedValuesTest
{
    private const ROWS = '$rows = [["id" => 1, "open" => $may, "own" => "row-1"], ["id" => 2, "open" => $may, "own" => "row-2"]];';
    private const OPEN = '$rows = [["id" => 1, "open" => true, "own" => "row-1"], ["id" => 2, "open" => false, "own" => "row-2"]];';

    /**
     * What stands before the return, and in the element that a click on updates. $n counts the clicks. The secrets:
     * $a, $b and $c, of which SECRET-B may be shown to anyone.
     */
    private const FORMS = [
        // Conditions in markup
        'may first' => ['', '{$may && $n < 2 ? $a : ""}'],
        'state first' => ['', '{$n < 2 && $may ? $a : ""}'],
        'refused first' => ['', '{!$may || $n > 1 ? null : $a}'],
        'nested' => ['', '{$n < 2 ? ($may ? $a : "no") : null}'],
        'nested the other way' => ['', '{$may ? ($n < 2 ? $a : "late") : "no"}'],
        'attribute' => ['', '<b title={$may && $n < 2 ? $a : ""}>x</b>'],
        'handler' => ['', '{$may && $n < 2 ? <b onMount={() => $m = $a}>x</b> : null}<i>{$m}</i>'],
        'markup' => ['', '{$n < 2 && $may ? <b title={$a}>{$n}{$a}</b> : null}'],
        'part of the markup' => ['', '{$n < 2 ? <p>{$n}{$may ? $a : "no"}</p> : null}'],
        'match' => ['', '{$n < 2 ? match ($kind) { "one" => $a, "two" => $b, default => $c } : null}'],
        'match on true' => ['', '{match (true) { $n > 1 => "late", !$may => "no", default => $a }}'],
        'match on true, mixed' => ['', '{match (true) { $may && $n < 2 => $a, $n < 2 => "no", default => "late" }}'],
        'match on state' => ['', '{match ($n) { 0 => $may ? $a : "no", 1 => $may && $kind === "two" ? $a : "one", default => "late" }}'],
        'else' => ['', '{$n < 2 && !$may ? "no" : ($n < 2 ? $a : "late")}'],
        'and' => ['', '{$may && $n < 2 && $a}'],
        'or' => ['', '{!$may || $n > 1 || strlen($a) > 99 ? "no" : "yes"}'],
        'elvis' => ['', '{$n < 2 ? ($open ?: $a) : ""}', '$open = $may ? "" : "shown";'],
        'coalesce' => ['', '{$n < 2 ? ($open ?? $a) : ""}', '$open = $may ? null : "shown";'],
        'computed' => ['', '{$user["role"] === "admin" && $n < 2 ? $a : ""}', '$user = ["role" => $may ? "admin" : "guest"];'],
        'a function of the app' => ['', '{rvMay($may) && $n < 2 ? $a : ""}'],
        'a function of the server' => ['', '{rvServerMay($may) && $n < 2 ? $a : ""}'],
        'in text' => ['', '{"code " . ($may && $n < 2 ? $a : "none") . "!"}'],
        'in an array' => ['', '{implode(",", [$n, ...($may && $n < 2 ? [$a] : [])])}'],

        // Names that hold a condition
        'a name' => ['$show = $may && $n < 2;', '{$show ? $a : ""}'],
        'a name of a name' => ['$show = $n < 2 && $may; $also = !$show;', '{$also ? "" : $a}'],
        'a name in steps' => ['$show = $n < 2; if (!$may) $show = false;', '{$show === true ? $a : ""}'],
        'a name with a value' => ['$x = $may && $n < 2 ? $a : "none";', '{$x}'],
        'the same question' => ['if ($n < 2 && !$may) { $w = "no"; } else { $w = "yes"; }', '{$n < 2 && $w === "yes" ? "y" : "n"}{$n < 2 && !$may ? "no" : ($n < 2 ? $a : "late")}'],

        // Handlers
        'if in a handler' => ['', '<b onMount={() => { if ($may && $n < 2) { $m = $a; } else { $m = "no"; } }}>x</b><i>{$m}</i>'],
        'early return in a handler' => ['', '<b onMount={() => { if (!$may) { $m = "no"; return; } $m = $a; }}>x</b><i>{$m}</i>'],
        'switch in a handler' => ['', '<b onMount={() => { switch ($kind) { case "one": $m = $a; break; case "two": $m = $b; break; default: $m = $c; } }}>x</b><i>{$m}</i>'],

        // Lists
        'the row refuses' => [self::ROWS, '{array_map(fn($r) => $r["open"] && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the row refuses, keyed' => [self::ROWS, '{array_map(fn($r) => <li key={$r["id"]}>{$r["own"]}{$r["open"] && $n < 2 ? $a : "no"}</li>, $rows)}'],
        'one row allows' => [self::OPEN, '{array_map(fn($r) => $r["open"] && $n < 2 ? <b>{$may ? $a : "no"}</b> : null, $rows)}'],
        'the server refuses in a list' => [self::OPEN, '{array_map(fn($r) => $r["open"] && $may && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the server refuses in a list, keyed' => [self::OPEN, '{array_map(fn($r) => <li key={$r["id"]} title={$n < 2 && $may ? $a : ""}>{$r["own"]}</li>, $rows)}'],
        'part of a list' => [self::ROWS, '{array_map(fn($r) => $r["open"] ? <b>{$a}</b> : <i>no</i>, array_slice($rows, 0, $n + 1))}'],
        'a filter' => [self::ROWS, '{array_map(fn($r) => <b>{$a}{$r["own"]}</b>, array_filter($rows, fn($x) => $x["open"] && $n < 2))}'],
        'a filter with a name' => [self::ROWS . ' $some = array_filter($rows, fn($x) => $x["id"] > $n);', '{array_map(fn($r) => $r["open"] ? <b>{$a}</b> : <i>{$r["id"]}</i>, $some)}'],
        'a list in a list' => ['', '{array_map(fn($g) => <p>{$g["name"]}{array_map(fn($r) => $r["open"] && $g["on"] && $n < 2 ? <b>{$a}</b> : null, $g["rows"])}</p>, $groups)}',
            self::ROWS . ' $groups = [["name" => "x", "on" => !$may, "rows" => [["open" => false]]], ["name" => "y", "on" => true, "rows" => $rows]];'],
        'lists with one name' => ['', '{array_map(fn($r) => $r["open"] && $n < 2 ? array_map(fn($r) => <b>{$r}{$a}</b>, [1, 2]) : null, $rows)}', self::ROWS],
        'two lists' => ['', '{array_map(fn($r, $i) => $i > 0 && $r["open"] && $n < 2 ? <b>{$a}</b> : <i>{$i}</i>, $rows, array_keys($rows))}', self::ROWS],
        'a function with use' => [self::ROWS, '{array_map(function ($r) use ($a, $n) { if (!$r["open"]) { return null; } return $n < 2 ? <b>{$a}</b> : null; }, $rows)}'],
        'a function with use, keyed' => [self::ROWS, '{array_map(function ($r) use ($a, $n) { return <li key={$r["id"]}>{$r["open"] && $n < 2 ? $a : "no"}</li>; }, $rows)}'],
        // Every way to ask about the row
        'the row, compared with true' => [self::ROWS, '{array_map(fn($r) => $r["open"] === true && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the row in a text' => [self::ROWS, '{array_map(fn($r) => "is {$r["open"]}!" === "is 1!" && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the row in a list of values' => [self::ROWS, '{array_map(fn($r) => in_array($r["open"], [true, ...[1], "k" => 1], true) && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the row, isset and empty' => [self::ROWS, '{array_map(fn($r) => isset($r["open"], $r["id"]) && !empty($r["open"]) && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the row, a cast and a sign' => [self::ROWS, '{array_map(fn($r) => (int) $r["open"] > -1 + 1 && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the row, a constant' => [self::ROWS, '{array_map(fn($r) => ($r["open"] ? 1 : PHP_INT_MAX) < PHP_INT_MAX && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the row, elvis and null' => [self::ROWS, '{array_map(fn($r) => ($r["open"] ?: null) !== null && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the row, match' => [self::ROWS, '{array_map(fn($r) => match ($r["open"]) { true => "y", default => "n" } === "y" && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the row, a function in it' => [self::ROWS, '{array_map(fn($r) => count(array_filter([$r["open"]], fn($x, $more = 1) => $x && $more)) > 0 && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'the row, an object' => ['', '{array_map(fn($r) => $r->open && $r?->id > 0 && $n < 2 ? <b>{$a}</b> : null, $rows)}', '$rows = [(object) ["id" => 1, "open" => $may]];'],

        // Lists that are chosen or put together
        'one of two lists' => ['', '{array_map(fn($r) => $r["open"] && $n < 2 ? <b>{$a}</b> : null, $may ? $rows : $none)}', self::ROWS . ' $none = [["id" => 3, "open" => false]];'],
        'a list or another' => ['', '{array_map(fn($r) => $r["open"] && $n < 2 ? <b>{$a}</b> : null, $rows ?: $none)}', self::ROWS . ' $none = [["id" => 3, "open" => false]];'],
        'a list that may be missing' => ['', '{array_map(fn($r) => $r["open"] && $n < 2 ? <b>{$a}</b> : null, $rows ?? $none)}', self::ROWS . ' $none = [["id" => 3, "open" => false]];'],
        'lists put together' => ['', '{array_map(fn($r) => $r["open"] && $n < 2 ? <b>{$a}</b> : null, array_merge($rows, array_reverse($none)))}', self::ROWS . ' $none = [["id" => 3, "open" => false]];'],
        'a filter without a question' => ['', '{array_map(fn($r) => $r["open"] && $n < 2 ? <b>{$a}</b> : null, array_filter($rows))}', self::ROWS],
        'a filter by a function' => ['', '{array_map(fn($r) => $r["open"] && $n < 2 ? <b>{$a}</b> : null, array_filter($rows, "is_array"))}', self::ROWS],
        'more parameters than lists' => [self::ROWS, '{array_map(fn($r, $x = 1) => $r["open"] && $x && $n < 2 ? <b>{$a}</b> : null, $rows)}'],

        // Yes and no, written out
        'is true' => ['', '{($may && $n < 2) === true ? $a : ""}'],
        'is not false' => ['', '{false !== ($may && $n < 2) ? $a : ""}'],
        'is false' => ['', '{($n > 1 || !$may) == false ? $a : ""}'],
        'not both' => ['', '{!($may && $n < 2) ? "" : $a}'],
        'not one kind' => ['', '{$kind !== "two" && $n < 2 ? $c : ($may && $n < 2 ? $a : "")}'],
        'a cast to bool' => ['', '{(bool) ($may && $n < 2) ? $a : ""}'],
        'an elvis of questions' => ['', '{(($may && $n < 2) ?: false) ? $a : ""}'],
        'a question of questions' => ['', '{(($n < 2 ? $may : false) == true) ? $a : ""}'],
        'a question of isset' => ['', '{(isset($user["code"]) === true && $n < 2) ? $a : ""}', '$user = $may ? ["code" => 1] : [];'],

        'a name that turns a question round' => ['$show = !($may && $n < 2); $yes = !$show;', '{$yes ? $a : ""}'],
        'a match as a question' => ['', '{(match ($kind) { "one" => true, default => $may && $n < 2 }) ? ($may ? $a : "no") : ""}'],
        'a match on true as a question' => ['', '{(match (true) { !$may, $n > 1 => false, default => true }) ? $a : ""}'],
        'a call, compared' => ['', '{(is_string($word) === true && $n < 2) ? $a : ""}', '$word = $may ? "x" : null;'],
        'a cast, compared' => ['', '{((bool) $may === true && $n < 2) ? $a : ""}'],
        'one question both ways' => ['if ($n < 2) { $w = $kind === "two" ? "2" : "1"; } else { $w = $kind !== "two" ? "one" : "two"; }', '{$w}{$kind !== "two" ? $c : ""}{$n < 2 && $kind !== "two" ? $c : ""}{$may && $n < 2 ? $a : ""}'],

        // Lists that state chooses
        'state chooses the list' => ['', '{array_map(fn($r) => $r["open"] ? <b>{$a}</b> : <i>no</i>, $n < 2 ? $rows : $none)}', self::ROWS . ' $none = [["id" => 3, "open" => false]];'],
        'state empties the list' => ['', '{array_map(fn($r) => $r["open"] ? <b>{$a}</b> : <i>no</i>, ($n < 2 ? $rows : []) ?: $none)}', self::ROWS . ' $none = [["id" => 3, "open" => false]];'],
        'state takes the list away' => ['', '{array_map(fn($r) => $r["open"] ? <b>{$a}</b> : <i>no</i>, ($n < 2 ? $rows : null) ?? $none)}', self::ROWS . ' $none = [["id" => 3, "open" => false]];'],
        'state in one of the lists put together' => ['', '{array_map(fn($r) => $r["open"] ? <b>{$a}</b> : <i>no</i>, array_merge($none, array_filter($rows, fn($x) => $x["id"] > $n)))}', self::ROWS . ' $none = [["id" => 3, "open" => false]];'],
        'state in the second list' => [self::ROWS, '{array_map(fn($r, $x) => $r["open"] && $x < 2 ? <b>{$a}</b> : null, $rows, [$n, $n])}'],
        'more lists than parameters' => [self::ROWS, '{array_map(fn($r) => $r["open"] && $n < 2 ? <b>{$a}</b> : null, $rows, [1, 2])}'],
        'the row, a value written there' => [self::ROWS, '{array_map(fn($r) => ["y" => $r["open"]]["y"] && $n < 2 ? <b>{$a}</b> : null, $rows)}'],
        'a list in a handler' => ['', '<b onMount={() => { $m = $may ? implode(",", array_map(fn($r) => $r["own"] . $a, $rows)) : "no"; }}>x</b><i>{$m}</i>', self::ROWS],

        // A handler that leaves in more than one way
        'both ways leave in a handler' => ['', '<b onMount={() => { if (!$may) { if ($n < 2) { { return; } } else { return; } } $m = $a; }}>x</b><i>{$m}</i>'],
        'three ways leave in a handler' => ['', '<b onMount={() => { if (!$may) { if ($n < 1) { return; } elseif ($n < 2) { throw new \\Exception("x"); } else { return; } } $m = $a; }}>x</b><i>{$m}</i>'],
        'a handler in a row' => [self::ROWS, '{array_map(fn($r) => $r["open"] && $n < 2 ? <b onMount={() => $m = $a}>x</b> : null, $rows)}<i>{$m}</i>'],
    ];

    /** Conditions that only state decides, or that the server allows: these send the value to anyone. */
    private const SENT = [
        'state' => '{$n < 2 ? "" : $a}',
        'state or the server' => '{$may || $n > 1 ? $a : ""}',
        'one row allows' => '{array_map(fn($r) => $r["id"] === 2 && $n > 1 ? <b>{$a}</b> : null, [["id" => 1], ["id" => 2]])}',
        'state and the server, compared strictly' => '{($n < 2 ? $may : false) === true || $n > 1 ? $a : ""}',
        'rows the browser makes' => '{array_map(fn($r) => $r > 1 ? <b>{$a}</b> : <i>{$r}</i>, array_map(fn($x) => $x + $n, [0]))}',
        // The server doesn't look into these
        'a filter of what the browser makes' => '{array_map(fn($r) => $r ? null : <b>{$a}</b>, array_filter(array_map(fn($x) => $x + $n, [0]), fn($x) => $x > 9))}',
        'the row and state in one question' => '{array_map(fn($r) => in_array($r["id"], [$n, 9]) || [1, 2, 3, 4][$n] === $r["id"] || match ($r["id"]) { $n => true, default => false } ? <b>{$a}</b> : null, [["id" => 1], ["id" => 2]])}',
        'a function with state in a row' => '{array_map(fn($r) => count(array_filter([$r["id"]], fn($x, $y = 0) => $x > $n + $y)) > 0 ? <b>{$a}</b> : null, [["id" => 1], ["id" => 2]])}',
        'match on state' => '{match ($n) { 0 => "none", 1 => "one", default => $a }}',
    ];

    public function run(): void
    {
        $this->testForms();
        $this->testOperands();
        $this->testNothingIsAskedTooEarly();
        $this->testAskedOnce();
        $this->testPermissions();
        $this->testManyArms();
        $this->testGuide();
    }

    private function testForms(): void
    {
        $src = "<?php\nfunction rvMay(bool \$may): bool { return \$may; }\nfunction rvServerMay(bool \$may): bool { return \$may && getenv('HOME') !== null; }\n";
        $at = fn (int $i, string $setup, string $body, string $first = ''): string => "function Rv{$i}(bool \$may, int \$at = 0): mixed\n{\n    \$n = state(\$at); \$m = state('');\n"
            . "    \$kind = 'two'; \$a = 'SECRET-' . 'A'; \$b = 'SECRET-' . 'B'; \$c = 'SECRET-' . 'C';\n    {$first}\n    {$setup}\n"
            . "    return <main onClick={() => \$n++}>{\$n}<div>{$body}</div></main>;\n}\n";
        $names = [];
        foreach (self::FORMS as $name => $form) {
            $src .= $at(count($names), $form[0], $form[1], $form[2] ?? '');
            $names[] = $name;
        }
        foreach (self::SENT as $name => $body) {
            $src .= $at(count($names), '', $body);
            $names[] = "sent: {$name}";
        }
        $this->inFolder($src, function (string $dir) use ($names): void {
            $pages = [];
            foreach ($names as $i => $name) {
                foreach ([false, true] as $may) {
                    $html = (string) ComponentRegistry::render("Rv{$i}", ['may' => $may]);
                    if (str_starts_with($name, 'sent: ')) {
                        Assert::contains('SECRET-A', $html, $name);
                    } elseif (!$may) {
                        Assert::notContains('SECRET-A', $html, "{$name}: a value the server refused");
                        Assert::notContains('SECRET-C', $html, "{$name}: a case that doesn't apply");
                    } elseif (!in_array($name, ['and', 'or', 'match', 'switch in a handler'], true)) {
                        Assert::contains('SECRET-A', $html, "{$name}: allowed");
                    } elseif (!in_array($name, ['and', 'or'], true)) { // (these show a yes or no)
                        Assert::contains('SECRET-B', $html, "{$name}: the case that applies");
                    }
                    // What the server shows after 1, 2 and 3 clicks
                    $shown = [];
                    for ($n = 1; $n <= 3; $n++) {
                        $shown[] = self::shown((string) ComponentRegistry::render("Rv{$i}", ['may' => $may, 'at' => $n]));
                    }
                    $pages[] = ['name' => $name . ($may ? ' (may)' : ' (may not)'), 'html' => $html, 'shown' => $shown, 'mounts' => str_contains($html, 'onMount') || str_contains($name, 'handler')];
                }
            }
            $this->click($dir, $pages);
        });
    }

    /** The browser gets the answer, not what the server answers it from. */
    private function testOperands(): void
    {
        $js = static fn (string $body): string => Lyn::compileSource("<?php\nfunction A(array \$user, int \$pay) { \$n = state(0); return <p onClick={() => \$n++}>{$body}</p>; }")->jsCode;
        Assert::notContains('p.user', $js('{$user["role"] === "admin" && $n < 2 ? "x" : ""}'));
        Assert::notContains('p.pay', $js('{$n < 2 && $pay > 1000 ? "rich" : ""}'));
        Assert::contains('p.pay', $js('{$pay > $n ? "x" : ""}'), 'compared with state');

        // The time and chance are the browser's: what they choose is sent
        Assert::contains('__pe.php.time(', $js('{time() > $pay && $n < 2 ? "x" : ""}'));

        // Only state: nothing for the server to answer
        Assert::notContains('if:', $js('{$n < 2 && $n > 0 ? "x" : ""}'));
    }

    /**
     * A part the markup hasn't come to yet is asked when the page is made, where what the rest of the condition keeps
     * out may be missing: no warning, no error, and the answer is no.
     */
    private function testNothingIsAskedTooEarly(): void
    {
        $src = '<?php function RvLate(?array $user, ?string $text) { $n = state(0); $a = "SECRET-" . "A";'
            . ' return <p onClick={() => $n++}>{$n > 0 && $user["role"]["x"] === "admin" ? $a : "-"}{$n > 0 && rvLength($text) > 1 ? $a : "-"}{$user !== null && $n > 0 && $user["name"] !== "" ? $user["name"] : "-"}</p>; }'
            . ' function rvLength(string $text): int { return strlen($text); }';
        $this->inFolder($src, function (string $dir): void {
            $old = set_error_handler(static function (int $no, string $message): bool {
                if ((error_reporting() & $no) !== 0) {
                    throw new \ErrorException($message, 0, $no);
                }
                return true;
            });
            try {
                $html = (string) ComponentRegistry::render('RvLate', ['user' => null, 'text' => null]);
                Assert::contains('---', strip_tags($html));
                Assert::notContains('SECRET-A', $html);
                Assert::contains('SECRET-A', (string) ComponentRegistry::render('RvLate', ['user' => null, 'text' => 'long']));
                Assert::contains('Ann', (string) ComponentRegistry::render('RvLate', ['user' => ['name' => 'Ann', 'role' => []], 'text' => null]));
            } finally {
                set_error_handler($old);
            }
        });
    }

    /** A function that only the server can run is asked once, not again for what the page may carry. */
    private function testAskedOnce(): void
    {
        $src = '<?php function rvCount(int $id): bool { $GLOBALS["rvCalls"][] = $id; return $id === 7; }'
            . ' function RvOnce(int $id) { $n = state(0); $a = "SECRET-" . "A"; return <p onClick={() => $n++} title={rvCount($id + 0) && $n < 2 ? $a : ""}>{rvCount($id) && $n < 2 ? $a : ""}</p>; }';
        $this->inFolder($src, function (): void {
            $GLOBALS['rvCalls'] = [];
            Assert::contains('SECRET-A', (string) ComponentRegistry::render('RvOnce', ['id' => 7]));
            Assert::same([7, 7], $GLOBALS['rvCalls']);
            Assert::notContains('SECRET-A', (string) ComponentRegistry::render('RvOnce', ['id' => 8]));
            Assert::same([7, 7, 8, 8], $GLOBALS['rvCalls']);
            unset($GLOBALS['rvCalls']);
        });
    }

    /** permission="..." is a condition of the server's too. */
    private function testPermissions(): void
    {
        $src = '<?php function RvBox(mixed $children) { return <b>{$children}</b>; }'
            . ' function RvPermission() { $n = state(0); $a = "SECRET-" . "A";'
            . ' return <p onClick={() => $n++}>{$n < 2 ? <u><i permission="staff.pay">{$a}</i></u> : null}{$n < 2 ? <RvBox permission="staff.pay">{$a}</RvBox> : null}{is_allowed("staff.pay") && $n < 2 ? $a : ""}</p>; }';
        $this->inFolder($src, function (): void {
            Assert::notContains('SECRET-A', (string) ComponentRegistry::render('RvPermission'));
        });
    }

    /** A long match on a value of the server's, and one with more arms than conditions can be followed. */
    private function testManyArms(): void
    {
        $arms = implode(' ', array_map(static fn (int $i): string => "'k{$i}' => \$a . {$i},", range(1, 90)));
        $src = '<?php function RvMany(string $kind) { $n = state(0); $a = "SECRET-" . "A"; $c = "SECRET-" . "C";'
            . " return <p onClick={() => \$n++}>{\$n < 2 ? match (\$kind) { {$arms} default => \$c } : ''}</p>; }";
        $this->inFolder($src, function (): void {
            $html = (string) ComponentRegistry::render('RvMany', ['kind' => 'k7']);
            Assert::contains('SECRET-A7', $html);
            Assert::notContains('SECRET-C', $html);
            $html = (string) ComponentRegistry::render('RvMany', ['kind' => 'other']);
            Assert::contains('SECRET-C', $html);
            Assert::notContains('SECRET-A', $html);
        });
    }

    /** The example of docs/components.md. */
    private function testGuide(): void
    {
        $guide = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__) . '/docs/components.md'));
        $from = strpos($guide, 'function Account(array $user');
        Assert::same(true, $from !== false, 'the guide has the example');
        $code = '<?php ' . substr($guide, (int) $from, strpos($guide, "\n}\n", (int) $from) + 3 - (int) $from);
        $this->inFolder($code, function (): void {
            $page = static fn (string $role, bool $paid): string => (string) ComponentRegistry::render('Account', [
                'user' => ['role' => $role], 'orders' => [['id' => 1, 'paid' => false], ['id' => 2, 'paid' => $paid]], 'code' => 'SECRET-A', 'file' => 'SECRET-B',
            ]);
            Assert::contains('SECRET-A', $page('buyer', false));
            Assert::notContains('SECRET-B', $page('buyer', false));
            Assert::notContains('SECRET-A', $page('guest', true));
            Assert::contains('SECRET-B', $page('guest', true));
        });
    }

    /** What a page shows: its text and titles. */
    private static function shown(string $html): string
    {
        $html = (string) preg_replace(['/<script\b.*?<\/script>/s', '/<!--.*?-->/s'], '', $html);
        preg_match_all('/ title="([^"]*)"/', $html, $m);
        return html_entity_decode(strip_tags($html), ENT_QUOTES) . '|' . implode(',', array_map(html_entity_decode(...), $m[1]));
    }

    private function inFolder(string $src, \Closure $test): void
    {
        ComponentRegistry::reset();
        $dir = sys_get_temp_dir() . '/lyn_rv_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $compiled = Lyn::compileSource($src);
            file_put_contents("{$dir}/components.php", $compiled->phpCode);
            file_put_contents("{$dir}/components.js", \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
            require "{$dir}/components.php";
            $test($dir);
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    /** @param list<array{name: string, html: string, shown: list<string>, mounts: bool}> $pages */
    private function click(string $dir, array $pages): void
    {
        $node = Os::node();
        if ($node === '') {
            echo "  (RefusedValuesTest: browser scenarios skipped, node not found)\n";
            return;
        }
        $fakeDom = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $componentsJs = json_encode("{$dir}/components.js");
        foreach ($pages as $i => $page) {
            $json = json_encode($page, JSON_UNESCAPED_UNICODE);
            file_put_contents("{$dir}/{$i}.js", <<<JS
                const assert = require('assert');
                const { install, settle } = require({$fakeDom});
                const page = {$json};
                const { \$, \$\$, errors } = install(page.html);
                require({$runtime});
                require({$componentsJs});
                (async () => {
                  const shown = [];
                  await settle();
                  for (let k = 0; k < 3; k++) {
                    \$('main').click();
                    await settle();
                    // (what a handler sets stays; the server knows the page only as it is without it)
                    shown.push(\$('main').textContent + '|' + \$\$('[title]').map((e) => e.getAttribute('title')).join(','));
                  }
                  if (page.mounts) {
                    assert.strictEqual(/SECRET-[AB]/.test(shown[2]), page.name.endsWith('(may)') || /^switch/.test(page.name), shown.join(' / '));
                    assert.ok(!/undefined|null/.test(shown.join()), shown.join(' / '));
                  } else {
                    assert.deepStrictEqual(shown, page.shown);
                  }
                  assert.strictEqual(errors.length, 0);
                })().then(() => console.log('ok'), (e) => { console.log(page.name + ': ' + (e && e.stack || e)); process.exit(1); });
                JS);
            $out = [];
            exec(escapeshellarg($node) . ' ' . escapeshellarg("{$dir}/{$i}.js") . ' 2>&1', $out, $code);
            Assert::same('ok', implode("\n", $out), $page['name']);
        }
    }
}

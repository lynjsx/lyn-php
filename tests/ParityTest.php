<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;

/**
 * Differential test: each expression is evaluated by PHP and, compiled to JavaScript by Lyn, by Node.
 * The results must match. This checks the parser, the emitter and the __pe.php runtime together against
 * PHP itself.
 */
final class ParityTest
{
    /** Expressions over literals; each runs as `return <expr>;` in a file function compiled for the browser. */
    private const EXPRESSIONS = [
        // Strings and concatenation
        '"Total: " . 3 . " items"',
        '"a" . null . true . false . 1.5',
        '"x" . 10 / 4',
        '"$a and {$b}"',
        '\'single $not interpolated\\n\'',
        '"tab\\tnewline\\n\\x41\\u{1F600}"',
        'strlen("héllo")',
        'mb_strlen("héllo")',
        'strtoupper("abc-é")',
        'ucfirst("hello world")',
        '("a" . 1)',
        '1 > 0 ? ("n=" . 2 . "!") : ""',
        '"x" . ("y" . "z") . 3',
        'urlencode("a b&c=d/é~!*\'()")',
        'rawurlencode("a b&c=d/é~!*\'()")',
        'http_build_query(["q" => "a b&c", "page" => 2, "on" => true, "off" => false, "skip" => null, "tags" => ["x", "y z"], "f" => ["k" => "v"]])',
        'mb_strpos("héllo wörld", "w")',
        'mb_strpos("héllo héllo", "é", 3)',
        'mb_strpos("héllo", "z")',
        'ucwords("hello big-world")',
        'trim("  x  ")',
        'trim("xxhixx", "x")',
        'str_pad("7", 3, "0", STR_PAD_LEFT)',
        'str_pad("ab", 7, "-=", STR_PAD_BOTH)',
        'str_repeat("ab", 3)',
        'substr("abcdef", -3, 2)',
        'substr("abc", 5)',
        'strpos("hello", "l")',
        'strpos("hello", "z")',
        'str_replace("a", "o", "banana")',
        'str_replace(["a", "n"], ["1", "2"], "banana")',
        'implode(", ", [1, 2.5, "x", true, null])',
        'explode(",", "a,b,,c")',
        'explode(",", "a,b,c", 2)',
        'explode(",", "a,b,c", -1)',
        'sprintf("%05.1f|%-4s|%3d|%x|%%|%\'*6s", 3.14159, "ab", 42, 255, "r")',
        'sprintf(\'%2$s %1$s\', "world", "hello")',
        'number_format(1234567.891, 2)',
        'number_format(1234.5)',
        'number_format(0.5)',
        'number_format(-1234.567, 2, ",", ".")',
        'htmlspecialchars("<a href=\'x\'>&</a>")',
        'str_contains("haystack", "st")',
        'str_starts_with("haystack", "hay")',
        'strrev("abc")',
        'json_encode(["a" => 1, "b" => [1, 2], "c" => "é/"])',
        'json_encode([1, 2, 3])',
        // Numbers
        '7 + 3 * 2',
        '"5" + 3',
        '"1.5" + 1',
        '10 / 4',
        '10 % 3',
        '-7 % 3',
        '2 ** 10',
        '2 ** -1',
        'intdiv(7, 2)',
        'intdiv(-7, 2)',
        'round(2.5)',
        'round(-2.5)',
        'round(1.955, 2)',
        'round(1234.5678, -2)',
        'floor(-1.5)',
        'abs(-3)',
        'max(1, "5", 3)',
        'min([4, 2, 8])',
        'max("apple", "banana")',
        '(int) "12abc"',
        '(int) 3.99',
        '(float) "1e3"',
        '(string) 1.0',
        '(string) 0.1 + 0.2',
        '(bool) "0"',
        '(bool) []',
        '(bool) "0.0"',
        'intval("0x1A", 16)',
        'intval("012", 0)',
        'is_numeric("1e5")',
        'is_numeric(" 5")',
        'is_numeric("5 ")',
        'is_numeric("abc")',
        // Comparison
        '1 == "1"',
        '"abc" == 0',
        'null == false',
        'null == "0"',
        '0 == "a"',
        '"5" + 1',
        '"a" . 1',
        '"1e3" == "1000"',
        '"abc" == 0',
        '"1" == "01"',
        '"10" == "1e1"',
        '100 == "1e2"',
        '"abc" == "ABC"',
        '[] == false',
        '[1, 2] == [1, 2]',
        '[1, 2] === [1, 2]',
        '["a" => 1, "b" => 2] == ["b" => 2, "a" => 1]',
        '["a" => 1, "b" => 2] === ["b" => 2, "a" => 1]',
        '"10" < "9"',
        '"abc" < "abd"',
        '"10" < 9',
        '1 <=> 2',
        '"b" <=> "a"',
        '[1, 2, 3] <=> [1, 2, 4]',
        'null ?? "default"',
        '0 ?: "fallback"',
        '"0" ?: "fallback"',
        '"x" ?: "fallback"',
        'true && "0"',
        'false || []',
        'true xor true',
        '!"0"',
        '!""',
        '!"a"',
        // Arrays
        'count([1, 2, 3])',
        'count(["a" => [1, 2], "b" => 3], COUNT_RECURSIVE)',
        'array_sum([1, "2", 3.5])',
        'array_map(fn($x) => $x * 2, [1, 2, 3])',
        'array_map(fn($x) => strtoupper($x), ["a" => "x", "b" => "y"])',
        'array_values(array_filter([1, 0, 2, null, 3]))',
        'array_filter(["a" => 1, "b" => 0, "c" => 2])',
        'array_values(array_filter([1, 2, 3, 4], fn($n) => $n % 2 === 0))',
        'array_keys(["a" => 1, "b" => 2])',
        'array_merge([1, 2], [3])',
        'array_merge(["a" => 1, "b" => "x"], ["a" => 2, "c" => "y"])',
        'array_merge([5 => "x", 9 => "z"], ["y"])',
        'array_values(array_filter([1, 0, 2, null, 3]))',
        'count(array_filter([1, 0, 2, null, 3]))',
        'array_filter([1, 0, 2, null, 3])',
        'array_filter(["a" => 1, "b" => 0])',
        'array_slice([1, 2, 3, 4, 5], 1, 3)',
        'array_slice([1, 2, 3, 4, 5], -2)',
        'array_reverse([1, 2, 3])',
        'array_unique([1, "1", 2, 2.0, "a", "a"])',
        'array_search("2", [1, 2, 3])',
        'array_search("x", [1, 2, 3])',
        'in_array("1e1", [10])',
        'in_array("1e1", [10], true)',
        'in_array(0, ["a"])',
        'array_key_exists("b", ["a" => 1, "b" => null])',
        'isset(["a" => 1, "b" => null]["b"])',
        'array_column([["id" => 1, "n" => "a"], ["id" => 2, "n" => "b"]], "n", "id")',
        'array_chunk([1, 2, 3, 4, 5], 2)',
        'array_combine(["a", "b"], [1, 2])',
        'array_flip(["a", "b"])',
        'array_fill(0, 3, "x")',
        'range(1, 5)',
        'range(10, 0, 5)',
        'range("a", "e")',
        'array_diff([1, 2, 3, 4], [2, 4])',
        'array_intersect([1, 2, 3, 4], [2, 4, 6])',
        'array_reduce([1, 2, 3], fn($carry, $x) => $carry + $x, 10)',
        'array_key_last(["a" => 1, "b" => 2])',
        'array_is_list([1, 2])',
        'array_is_list(["a" => 1])',
        '[1, 2] + [5, 6, 7]',
        '[...[1, 2], ...[3]]',
        '["a" => 1, ...["b" => 2]]',
        'empty([])',
        'empty("0")',
        'empty(["x" => 0]["x"])',
        // match, closures
        'match(3) { 1, 2 => "low", 3, 4 => "mid", default => "high" }',
        'match(true) { 5 > 10 => "a", 5 > 1 => "b", default => "c" }',
        '(fn($a, $b = 10) => $a + $b)(5)',
        '(function ($x) { $y = $x * 2; return $y + 1; })(4)',
        'array_map(fn($x, $y) => $x . $y, ["a", "b", "c"], [1, 2])',
        'array_map(null, [1, 2], ["x" => "a", "y" => "b"])',
    ];

    /** Statement bodies compiled for the browser; each must return a value. */
    private const BODIES = [
        '$out = []; foreach (["a" => 1, "b" => 2] as $k => $v) { $out[] = $k . $v; } return implode(",", $out);',
        '$t = 0; for ($i = 0; $i < 5; $i++) { if ($i === 3) { continue; } $t += $i; } return $t;',
        '$s = ""; $i = 0; while ($i < 3) { $s .= $i; $i++; } return $s;',
        '$x = 5; switch ($x) { case "5": $r = "loose"; break; default: $r = "none"; } return $r;',
        '$items = [3, 1, 2]; sort($items); return $items;',
        '$items = ["b", "a", "c"]; rsort($items); return $items;',
        '$items = [[2, "b"], [1, "a"]]; usort($items, fn($a, $b) => $a[0] <=> $b[0]); return $items;',
        '$stack = [1, 2, 3]; $last = array_pop($stack); array_push($stack, 9, 8); array_unshift($stack, 0); return [$last, $stack];',
        '$m = ["a" => 1]; $m["b"] = 2; unset($m["a"]); $m["c"] ??= 3; $m["b"] ??= 99; return $m;',
        '$n = null; $n[] = "x"; $n[] = "y"; return $n;',
        '$s = "a"; $s .= "b" . 1; return $s;',
        'try { throw new \RuntimeException("boom"); } catch (\Throwable $e) { return "caught " . $e->getMessage(); }',
        '$a = ["x" => ["y" => 5]]; return $a["x"]["y"] ?? 0;',
        '$a = ["x" => null]; return $a["x"]["y"] ?? "deep default";',
        '$total = 0; foreach ([1, 2, 3] as $n) { $total += $n * 2; } return $total;',
        '$f = fn($x) => fn($y) => $x . $y; return $f("a")("b");',
        '$list = ["b" => 2, "a" => 1]; $keys = []; foreach ($list as $k => $_) { $keys[] = $k; } return $keys;',
        // Arrays are values: a copy changes on its own
        '$a = [["n" => "x"]]; $b = $a[0]; $b["n"] = "y"; return [$a, $b];',
        '$a = ["k" => [1]]; $b = $a; $b["k"][] = 2; $b["k"][0]++; return [$a, $b];',
        '$rows = [["n" => 1], ["n" => 2]]; foreach ($rows as $r) { $r["n"] = 0; } return $rows;',
        '$rows = [["n" => 1]]; $row = ["n" => 5]; $rows[] = $row; $row["n"] = 6; return [$rows, $row];',
        // Spreading an array that isn't a list into a literal with only positional items (doc-challenge DC-02)
        '$x = [1 => "a"]; return parity_keys([...$x]);',
        '$x = array_filter([1, 0, 2]); return parity_keys([...$x, 9]);',
        '$x = [0 => "a", "k" => "b"]; return parity_keys([...$x, 9]);',
        '$x = [5 => "a"]; return parity_keys([...$x, "b" => 1]);',
        '$t = [["id" => 1], ["id" => 2], ["id" => 3]]; $t = array_filter($t, fn($r) => $r["id"] !== 2); $t = [...$t, ["id" => 4]]; return parity_keys($t);',
        '$a = ["x" => [1, 2]]; unset($a["x"][0]); return parity_keys([...$a["x"], ...[7]]);',
        // Destructuring compiles for the browser (DC-09), instead of turning the function into a server function
        '[$x, $y] = [1, 2]; [$x, $y] = [$y, $x]; return [$x, $y];',
        '["k" => $z, "m" => [$p, $q]] = ["k" => "v", "m" => [3, 4]]; list(, $b) = [5, 6]; return [$z, $p, $q, $b];',
        '$out = []; foreach ([[1, 2], [3, 4]] as [$a, $b]) { $out[] = $a + $b; } foreach (["r" => ["x" => 9]] as $i => ["x" => $x]) { $out[] = $i . $x; } return $out;',
        '[$a, [$b, $c]] = [1, [2, 3]]; $r = [$a, $b, $c]; [$r[0], $r[2]] = [$r[2], $r[0]]; @[$m, $n] = [1]; return [$r, $m, $n];',
        '$pair = ["a", "b"]; [$first] = $pair; $first .= "!"; list("x" => $v) = ["x" => [1]]; $v[] = 2; return [$first, $pair, $v];',
        // % works on the integer parts of its operands; ++ counts on in strings (DC-05)
        'return [@(7.5 % 2), -6 % 3, "7" % "2", -7 % 3, 7 % -3, @(-7.9 % 2)];',
        '$n = 7.5; @$n %= 2; return $n;',
        '$s = "a9"; @$s++; $t = "Zz"; @$t++; $u = "a-z"; @$u++; $z = "z"; @++$z; $e = ""; @$e++; $v = "5"; $v++; $f = "1.5"; $f++; $q = "Az9"; @$q++; return [$s, $t, $u, $z, $e, $v, $f, $q];',
        '$n = null; $n++; $m = null; @$m--; $d = "5"; $d--; $x = "abc"; @$x--; return [$n, $m, $d, $x];',
        '$a = []; @$a["k"]++; $a["k"]++; $i = 0; $j = $i++; $k = ++$i; return [$a, $i, $j, $k];',
        'try { return 5 % 0; } catch (\DivisionByZeroError $e) { return "caught " . $e->getMessage(); }',
        // Strings as PHP counts them (DC-12): str_pad in bytes, trim() ranges, json_decode("-0")
        'return [str_pad("日本", 8, "*"), str_pad("é", 4, "-", STR_PAD_LEFT), str_pad("x", 5, "é"), str_pad("ab", 6, "-=", STR_PAD_BOTH)];',
        'return [trim("abcHELLOcba", "a..c"), ltrim("0012", "0..9"), rtrim("x\t\n", "\x00..\x20"), trim("a..b", ".")];',
        'return [parity_type(json_decode("-0")), parity_type(json_decode("-0.0")), json_decode("[-0, \"-0\"]")];',
        'return [array_keys([1, 2, 1, "1"], 1), array_keys(["a" => 1, "b" => "1"], "1", true), mb_str_split("añ😀b"), mb_str_split("abcde", 2)];',
        // The TaskBoard example's next id (docs/components.md, DC-22): unique after a removal, and for an empty list
        '$t = [["id" => 1], ["id" => 3]]; $e = []; return [max([0, ...array_column($t, "id")]) + 1, max([0, ...array_column($e, "id")]) + 1];',
        'return [mb_substr("añbc", 1, 2), mb_substr("a😀bc", 1, 2), mb_strlen("añ"), mb_strlen("😀a"), mb_substr("abc", -2)];',
        '$f = function ($xs) { $xs["z"] = 1; sort($xs); return $xs; }; $a = [3, 1]; $b = $f($a); return [$a, $b];',
        '$a = [2, 1]; $b = $a; sort($b); unset($b[0]); return [$a, $b];',
        '$m = ["x" => ["y" => 1]]; $g = fn($v) => $v; $c = $g($m); $c["x"]["y"] = 2; return [$m, $c];',
        // A list given a string key is a map from then on
        '$xs = []; $xs["z"] = 1; return [(bool) $xs, $xs ? "yes" : "no", count($xs), array_values($xs), array_map(fn($v) => $v + 1, $xs)];',
        '$xs = [1]; $xs["z"] = 2; return [count($xs), array_values($xs), array_filter($xs)];',
        '$xs = [1, 2]; $xs[5] = 3; $xs[] = 4; return [$xs, count($xs)];',
        '$c = []; foreach (["a", "b", "a"] as $w) { $c[$w] ??= 0; $c[$w] = $c[$w] + 1; } return $c;',
        '$m = []; $m["k"]["n"] = 1; $m["k"]["s"] = "x"; $m["k"]["s"] .= "y"; $m["k"]["n"] += 2; return $m;',
        '$m = ["b" => 2, "a" => 1, "c" => 3]; sort($m); $r = ["x" => 1, "y" => 2]; rsort($r); return [$m, $r];',
        // Array keys, as parity_keys() lists them: each one's type and place. JSON would hide both ('1' and 1 are
        // the same key there, and a JS object lists integer keys first).
        '$a = []; $a["1"] = "x"; $a["01"] = "y"; $a["1.5"] = "z"; $a[true] = "t"; $a[3.0] = "f"; $a["-2"] = "m"; $a["-0"] = "z0"; return parity_keys($a);',
        '$a = ["x" => 1]; $a[1] = 2; $a["1"] = 3; return [count($a), parity_keys($a), $a[1]];',
        'return parity_keys(["1" => "a", "2" => "b", "007" => "c", -5 => "d", "-6" => "e"]);',
        'return parity_keys(array_flip(["10", "x", "2"]));',
        '$a = ["b" => 1]; $a[10] = 2; $a[2] = 3; $a["a"] = 4; return parity_keys($a);',
        '$a = ["b" => 1]; $a[10] = 2; $a[2] = 3; $out = ""; foreach ($a as $k => $v) { $out .= $k . "=" . $v . ";"; } return $out;',
        '$a = ["z" => 1, "5" => 2, "1" => 3]; return [array_key_first($a), array_key_last($a), array_keys($a), array_values($a)];',
        '$a = [3 => "c", 1 => "a", 2 => "b"]; return [parity_keys($a), json_encode($a), implode(",", $a)];',
        '$k = 9; $a = ["x" => 1, $k => 2, 1 => 3, ...["s" => 4, 5]]; return parity_keys($a);',
        '$a = ["b" => 1, 10 => 2]; $b = $a; $b[2] = 3; $c = $a + [0 => "z"]; return [parity_keys($a), parity_keys($b), parity_keys($c)];',
        '$a = ["b" => 1]; $a[10] = 2; $a[2] = 3; unset($a[10]); $a[10] = 4; return parity_keys($a);',
        'return json_encode(["b" => 1, "10" => 2, "2" => 3]);',
        'return [json_encode([1 => "a", 2 => "b"]), json_encode([]), json_encode(["0" => "x"]), json_encode([0 => "a", 2 => "b"]), json_encode(["a" => [2 => "x", 1 => "y"]])];',
        '$a = json_decode("{\"b\":1,\"10\":2,\"2\":3}", true); return [parity_keys($a), json_encode($a)];',
        '$a = ["0" => "a", "1" => "b"]; return [array_is_list($a), json_encode($a)];',
        // The key $a[] = ... takes
        '$a = [5 => "a", "x" => "b"]; $a[] = "c"; return parity_keys($a);',
        '$a = [1, 2, 3]; unset($a[2]); $a[] = 4; return parity_keys($a);',
        '$a = [1, 2, 3]; unset($a[2]); return [array_is_list($a), json_encode($a), count($a)];',
        '$a = [5 => "a", "x" => "b", 6 => "c"]; unset($a[6]); $a[] = "d"; return parity_keys($a);',
        '$a = [1, 2, 3]; array_pop($a); $a[] = 9; return parity_keys($a);',
        '$a = [0 => "a", 5 => "b"]; array_pop($a); $a[] = "c"; return parity_keys($a);',
        '$a = array_filter([1, 0, 2]); $a[] = 9; return parity_keys($a);',
        '$a = ["9" => "a"]; $a[] = "b"; array_push($a, "c"); return parity_keys($a);',
        '$a = [-5 => "a"]; $a["k"] = "b"; return parity_keys($a);',
        // Functions that renumber integer keys, and those that keep them
        'return parity_keys(array_merge(["5" => "a"], ["x" => "b"], [7 => "c"]));',
        'return [parity_keys(array_slice(["a" => 1, 5 => 2, 9 => 3], 1)), parity_keys(array_slice(["a" => 1, 5 => 2, 9 => 3], 0, 2)), parity_keys(array_slice(["a" => 1, 5 => 2, 9 => 3], 1, null, true))];',
        'return [parity_keys(array_reverse([5 => "a", "x" => "b", 9 => "c"])), parity_keys(array_reverse([5 => "a", "x" => "b", 9 => "c"], true))];',
        '$a = [3 => "x", "k" => "y", 8 => "z"]; array_shift($a); $a[] = "w"; return parity_keys($a);',
        '$a = ["k" => "y", 8 => "z"]; array_unshift($a, "u"); return parity_keys($a);',
        '$a = ["b" => 3, 10 => 1, 2 => 2]; sort($a); $a[] = 0; return parity_keys($a);',
        'return parity_keys(array_unique(["a" => 1, "b" => "1", 0 => 2, 1 => 2]));',
        'return parity_keys([3 => "a"] + ["3" => "b", 4 => "c", "z" => "d"]);',
        'return array_search(1, ["a" => "1", "b" => 1]);',
        'return [parity_keys(array_count_values(["1", 1, "a", "1.0", "a"])), array_count_values(["x", "y", "x"])];',
        'return parity_keys(array_column([["id" => 10, "n" => "a"], ["id" => 2, "n" => "b"], ["n" => "c"]], "n", "id"));',
        'return parity_keys(array_combine(["b", "10", "2"], [1, 2, 3]));',
        'return parity_keys(array_map(fn($v) => $v * 2, ["b" => 1, 10 => 2, 2 => 3]));',
        'return parity_keys(array_filter(["b" => 1, 10 => 0, 2 => 3]));',
        '$a = [1 => "one", "" => "empty"]; $b = []; $b[1.7] = "x"; $b[false] = "y"; return [$a[true], $a[1.9], $a[""], parity_keys($b)];',
        'return [array_key_exists("1", [1 => "a"]), array_key_exists(1, ["1" => "a"]), isset(["x" => 1]["x"]), array_key_exists(true, [1 => "a"])];',
        // Types: what JS can tell apart. (An integral float, as round(2) or 5.0 + 3, is a number like any other in
        // JS: is_float() can't tell it from an int, so those aren't compared here.)
        'return [parity_type(10 / 2), parity_type(10 / 4), parity_type(7 % 3), parity_type(2 ** 3), parity_type(2 ** -1), parity_type("5" + 3), parity_type(intdiv(9, 3)), parity_type(-0.0), parity_type(1e20), parity_type("1.5" + 1)];',
        'return [(string) 1e20, (string) 0.00001, (string) -0.0, (string) 2.5e-5, (string) (0.1 + 0.7) * 10, (int) ((0.1 + 0.7) * 10)];',
        // Comparison with mixed types (PHP 8)
        'return [in_array("abc", [0]), "1" == "1.0", "" == null, "0" == false, " 1" == 1, "1 " == 1, "1abc" == 1, null < -1, -1 > null, "Z" < "a", "abc" == "abc ", 0 == "", "0.0" == false, [] == null, "1" === "01"];',
        'return ["a" > 1, "abc" < 1, 1 < "abc", true > 10, [1] > 5, 2 <= "10", "10" < "9a", null >= 0, false < -1];',
        'return [max("10", "9"), max("abc", 0), min("abc", 0), max([1, 2], [1, 3]), max("1e1", "9")];',
        'return [null <=> false, [] <=> false, "abc" <=> "abcd", [1, 2] <=> [1], 1.5 <=> 1.5, "a" <=> "A"];',
        '$x = ["10", 9, "9a", 1.5, "1e1"]; sort($x); return $x;',
        '$x = ["b" => "10", "a" => "9", "c" => "x"]; sort($x); return $x;',
        '$x = 5; switch ($x) { case "5abc": $r = "matched"; break; default: $r = "none"; } return $r;',
        'return [(bool) "0.0", (bool) 0.0, (bool) "  ", (bool) [0], (int) "1e3", (int) " 42", (int) "42 ", (float) ".5", (int) true, (int) null, (string) false, (string) true];',
        'return [intval("  12  "), intval("1e2"), floatval("1.5abc"), is_numeric("1e"), is_numeric("."), is_numeric("-.5"), is_numeric("0x1A"), is_numeric(" 1 ")];',
    ];

    public function run(): void
    {
        $nodeBin = Os::node();
        if ($nodeBin === '') {
            echo "  (ParityTest skipped: node not found)\n";
            return;
        }

        $cases = [];
        foreach (self::EXPRESSIONS as $expr) {
            $cases[] = ['label' => $expr, 'body' => "\$a = 'A'; \$b = 'B'; return {$expr};"];
        }
        foreach (self::BODIES as $body) {
            $cases[] = ['label' => $body, 'body' => $body];
        }

        // Helpers the cases call, on both sides
        $helpers = <<<'PHP'
            function parity_type($v) { return is_int($v) ? "int" : (is_float($v) ? "float" : (is_string($v) ? "string" : (is_bool($v) ? "bool" : (is_null($v) ? "null" : "array")))); }
            function parity_keys($a) { $out = []; foreach ($a as $k => $v) { $out[] = parity_type($k) . ":" . $k . "=" . (is_array($v) ? "[" . implode(",", parity_keys($v)) . "]" : json_encode($v)); } return $out; }
            PHP;
        if (!function_exists('parity_keys')) {
            eval($helpers);
        }

        // PHP results
        $phpResults = [];
        foreach ($cases as $i => $case) {
            $fn = eval('return function () { ' . $case['body'] . ' };');
            $phpResults[$i] = self::normalize($fn());
        }

        // Compile every case as a file function used by reactive markup
        $src = "<?php\n" . $helpers . "\n";
        $calls = [];
        foreach ($cases as $i => $case) {
            $src .= "function t{$i}() { {$case['body']} }\n";
            $calls[] = "{json_encode(t{$i}())}";
        }
        $src .= "function Parity(): mixed {\n    \$tick = state(0);\n    return <div data-tick={\$tick}>" . implode('', array_map(
            static fn (int $i): string => "<p>{\$tick . json_encode(t{$i}())}</p>",
            array_keys($cases),
        )) . "</div>;\n}\n";
        $compiled = Lyn::compileSource($src);

        $script = 'global.window = global; global.document = { readyState: "complete", querySelectorAll: () => [] };'
            . 'require(' . json_encode(\Lyn\Runtime\BrowserRuntime::path()) . ');' . "\n"
            . \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)) . "\n" // minified, with only what it uses, as a page gets
            . 'const out = [];'
            . 'for (let i = 0; i < ' . count($cases) . '; i++) { try { out.push({ ok: true, v: __pe.php.json(__pe.fn["t" + i]()) ?? "null" }); } catch (e) { out.push({ ok: false, v: String(e && e.message) }); } }'
            . 'console.log(JSON.stringify(out));';
        $tmp = tempnam(sys_get_temp_dir(), 'lyn_parity_') . '.js';
        file_put_contents($tmp, $script);
        try {
            exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($tmp) . ' 2>&1', $lines, $rc);
        } finally {
            @unlink($tmp);
        }
        Assert::same(0, $rc, "Node failed running the parity script:\n" . implode("\n", $lines));
        $jsResults = json_decode(implode("\n", $lines), true);
        Assert::true(is_array($jsResults), 'Parity output is not JSON: ' . implode("\n", $lines));

        $failures = [];
        foreach ($cases as $i => $case) {
            $js = $jsResults[$i];
            if (!$js['ok']) {
                $failures[] = "{$case['label']}\n      PHP: " . json_encode($phpResults[$i]) . "\n      JS threw: {$js['v']}";
                continue;
            }
            $jsValue = self::normalize(json_decode($js['v'], true));
            Assert::$assertions++;
            if ($jsValue !== $phpResults[$i]) {
                $failures[] = "{$case['label']}\n      PHP: " . json_encode($phpResults[$i], JSON_UNESCAPED_UNICODE) . "\n      JS:  " . json_encode($jsValue, JSON_UNESCAPED_UNICODE);
            }
        }
        if ($failures !== []) {
            throw new \RuntimeException(count($failures) . " parity mismatch(es) between PHP and the browser:\n  - " . implode("\n  - ", $failures));
        }
    }

    /** Makes PHP and JSON-decoded JS values comparable: integral floats become ints, lists stay lists. */
    private static function normalize(mixed $v): mixed
    {
        if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) < 1e15) {
            return (int) $v;
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $item) {
                $out[$k] = self::normalize($item);
            }
            return $out;
        }
        return $v;
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;

/**
 * runtime/php.js, function by function, against PHP itself: each case runs in PHP and, compiled by Lyn, in Node,
 * and the two must agree, errors included (the same message). Where the result can't be the same (rand(),
 * time()), the case returns what both must say about it. ParityTest checks the language; this checks the
 * functions, with the edge cases PHP's documentation lists.
 */
final class PhpFunctionsTest
{
    /** Each runs as `return <expr>;` in a file function compiled for the browser. */
    private const EXPRESSIONS = [
        // sprintf: flags, conversions, PHP's rounding (ties to even), 64-bit unsigned views of negatives
        'sprintf("%+d|%+d|%05d|%+05d|% 5d|%-5d|%-05d|", 5, -5, -12, 12, 3, 7, 12)',
        'sprintf("%u|%u|%x|%X|%o|%b|%c", 5, -1, -1, 255, -8, -1, 65)',
        'sprintf("%f|%+f|%.1f|%.0f|%.0f|%.2f|%.2f|%.1f", -1.5, 1.5, 2.25, 2.5, 3.5, 1.005, 0.125, -0.01)',
        'sprintf("%.2f|%.1f|%.3F|%.0f", 1e21, -1e22, 123.4567, 1e23)',
        'sprintf("%e|%.2E|%.1e|%.0e|%+.1e|%e|%.3e", 1234.5, 0.000123, 2.25, 2.5, 3.0, 0, 2.0005)',
        'sprintf("%g|%g|%g|%g|%g|%g|%g|%.3g|%.0g|%+g|%g", 0.00001234, 1234567.0, 1.5, 100000, 1000000, 0, -0.0001, 3.14159, 5.5, 2, 0.0123)',
        'sprintf("%G|%G|%g|%g|%g", 1e20, 0.000001234, 1e100, 123456, 12.5)',
        'sprintf("%.1s|%5s|%-5s|%\'*-6s|%\'#6s|%05s", "abc", "ab", "ab", "ab", "ab", "ab")',
        'sprintf("%5.1f|%-7.2f|%07.2f|%08.3e", -2.345, 3.14159, -1.5, 1234.5)',
        'array_map(fn($x) => sprintf("%.0f %.1f %.2f %.1e %.3e %g %.2g %G", $x, $x, $x, $x, $x, $x, $x, $x), [0.5, 1.5, 2.5, 0.25, 0.75, 1.125, 2.675, 1.005, 0.045, 1e-5, 123456789.0, 9.995, 99.95, 0.99999, -2.5, 1e15, 5e-7, 0.1 + 0.2])',
        'sprintf("%d %d", 1)',
        'sprintf(\'%2$s\', "a")',
        'sprintf("%d%%", 50)',
        // Strings
        'strtolower("ÀBC Déf")',
        'mb_strtolower("ÀBC Déf")',
        'mb_strtoupper("àbc déf")',
        'lcfirst("Hello")',
        'lcfirst("")',
        'ucfirst("élan")',
        'ucwords("hello_world-foo bar", "_-")',
        'ucwords("hello\tworld\nnew")',
        'ltrim("  xx  ")',
        'rtrim("xxhixx", "x")',
        'str_ends_with("haystack", "stack")',
        'str_ends_with("haystack", "hay")',
        'str_replace("a", "b", ["k" => "aa", "j" => "ca"])',
        'str_replace(["a", "b"], "x", ["ab", "ba"])',
        'str_replace(["", "a"], "x", "banana")',
        'str_replace(["a", "n"], ["1"], "banana")',
        'str_pad("ab", 5)',
        'str_pad("abcdef", 3, "-")',
        'str_pad("ab", 5, "")',
        'str_pad("ab", 6, "xy", STR_PAD_RIGHT)',
        'str_split("abcde")',
        'str_split("abcde", 2)',
        'str_split("")',
        'str_split("abc", 0)',
        'substr("abcdef", 1, null)',
        'substr("abcdef", 1, -2)',
        'substr("abcdef", 4, -3)',
        'substr("abcdef", -10, 2)',
        'mb_substr("héllo wörld", 1, 4)',
        'mb_substr("héllo wörld", -5)',
        'mb_substr("héllo", 1, -1)',
        'mb_substr("héllo", 3, -3)',
        'mb_substr("héllo", -10, null)',
        'strpos("hello hello", "l", 4)',
        'strpos("hello hello", "l", -3)',
        'mb_strpos("héllo héllo", "l", -3)',
        'stripos("HeLLo", "ll")',
        'stripos("HeLLo", "x")',
        'strcmp("a", "b")',
        'strcmp("b", "a")',
        'strcmp("a", "a")',
        'strcasecmp("HELLO", "hello")',
        'strcasecmp("apple", "Banana")',
        'substr_count("hello hello", "ll")',
        'substr_count("hello", "")',
        'implode(["a", "b", "c"])',
        'implode(",", "x")',
        'implode("x")',
        'join("-", [1, 2])',
        'explode("", "abc")',
        'explode(",", "a,b,c", 5)',
        'explode(",", "a,b,c", 0)',
        'nl2br("a\nb\r\nc\rd")',
        // JSON and types
        'json_encode(["a" => "x/y"], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)',
        'json_encode(["é", "/"], JSON_UNESCAPED_UNICODE)',
        'json_encode([1, [2, 3]], JSON_PRETTY_PRINT)',
        'json_encode(null)',
        'json_encode((function () {})())',
        'json_encode([fn() => 1, "f" => fn() => 2])',
        'json_decode("{\"a\": [1, 2, {\"b\": null}]}", true)',
        'json_decode("[1, 2")',
        'json_decode("\"text\"")',
        'is_string("x") && !is_string(1)',
        'is_int(3) && !is_int(3.5) && !is_int("3")',
        'is_float(3.5) && !is_float(3) && !is_float("3.5")',
        'is_bool(false) && !is_bool(0)',
        'is_array([]) && is_array(["a" => 1]) && !is_array("a")',
        'is_null(null) && !is_null(0)',
        'is_scalar(1) && is_scalar("a") && is_scalar(true) && !is_scalar(null) && !is_scalar([])',
        'is_numeric(5) && is_numeric(1.5) && is_numeric("-1.5e3") && !is_numeric(null)',
        // Arrays
        'count([[1, 2], [3, [4, 5]]], COUNT_RECURSIVE)',
        'count("abc")',
        'count(5)',
        'array_map(null, ["a" => 1, "b" => 2])',
        'array_map(null, [3, 4])',
        'array_filter([1, 2, 3])',
        'array_filter(["a" => 1, "b" => 2], fn($v) => $v > 1)',
        'array_reduce([1, 2, 3], fn($c, $x) => $c + $x)',
        'array_reduce([], fn($c, $x) => $c + $x)',
        'array_values(["x" => "a", "y" => "b"])',
        'array_values([1, 2])',
        'array_slice([1, 2, 3, 4, 5], 1, -1)',
        'array_slice([1, 2, 3, 4, 5], 2, 2, true)',
        'array_slice(["a" => 1, "b" => 2, "c" => 3], 1)',
        'array_slice([1, 2, 3], 2, -5)',
        'array_reverse([1, 2, 3], true)[2]', // ["2" => 3, ...]: keys a JS object can't keep in that order
        'array_reverse(["a" => 1, "b" => 2])',
        'array_product([2, "3", 4])',
        'array_product([])',
        'array_key_exists(1, [5, 6])',
        'array_key_exists(2, [5, 6])',
        'array_key_exists("a", "abc")',
        'array_column([["id" => 1, "n" => "a"], ["id" => 2], ["id" => 3, "n" => "c"]], "n")',
        'array_column([["id" => 1, "n" => "a"], ["n" => "b"]], "n", "id")',
        'array_column([["id" => 1, "n" => "a"], ["id" => 2, "n" => "b"]], null, "id")',
        'array_column([["id" => 7]], "id")',
        'array_column([["n" => 1], "x", 5, null, ["n" => 2]], "n")',
        'array_fill(5, 3, "x")',
        'array_fill(-3, 2, 0)',
        'array_chunk([1, 2, 3], 0)',
        'array_chunk(["a" => 1, "b" => 2, "c" => 3], 2, true)',
        'array_flip(["1", "2"])',
        'array_flip(["x" => "1", "y" => "-2", "z" => "03"])',
        'array_combine(["a", "b"], [1])',
        'array_combine(["5", "x"], ["a", "b"])',
        'array_key_first([])',
        'array_key_last([])',
        'array_key_first(["x" => 1, "y" => 2])',
        'range(1, 2, 0)',
        'range("e", "a")',
        'range("a", "i", 3)',
        'range(5, 1, 2)',
        'range(0, 1, 0.25)',
        'min([])',
        'max([])',
        'max([1, 9, 3])',
        'min(3, 1, 2)',
        // Math
        'ceil(4.1)',
        'ceil(-4.1)',
        'ceil("2.5")',
        'intdiv(1, 0)',
        'fmod(10, 3)',
        'fmod(-7.5, 2)',
        'sqrt(16)',
        'sqrt("2.25")',
        'pow(2, 8)',
        'pow("3", 2)',
        'pow(2, -2)',
        'pi()',
        'round(pi(), 4)',
        'M_PI === pi()',
        // Random numbers and the time: what both must say about them
        'rand() >= 0 && rand() <= 2147483647',
        'array_map(fn($i) => rand(1, 3) >= 1 && rand(1, 3) <= 3, [1, 2, 3])',
        'rand("2", "2")',
        'mt_rand(4, 4)',
        'random_int(1, 1)',
        'random_int(-3, 3) >= -3',
        'array_map(fn($i) => random_int(0, 2 ** 40) <= 2 ** 40, [1, 2, 3])',
        'random_int("5", "9") <= 9',
        'random_int(5, 1)',
        'time() > 1700000000 && time() < 4000000000',
    ];

    /** Statement bodies compiled for the browser; each must return a value. */
    private const BODIES = [
        // Functions that change their first argument
        // (a JS object keeps integer keys before the others, so maps with both are compared key by key)
        '$m = ["a" => 1, "b" => 2]; $n = array_push($m, "x", "y"); return [$n, $m[0], $m[1], $m["b"]];',
        '$m = [3 => "c", 5 => "five"]; array_push($m, "six"); return $m;',
        '$m = [-5 => "a"]; array_push($m, "x"); return $m;',
        '$s = "x"; return array_push($s, 1);',
        '$m = ["a" => 1, "b" => 2]; $v = array_pop($m); return [$v, $m];',
        '$m = []; $v = array_pop($m); return [$v, $m];',
        '$m = ["a" => 1]; $v = array_pop($m); $w = array_pop($m); return [$v, $w, $m];',
        '$s = 5; return array_pop($s);',
        '$m = ["a" => 1, "b" => 2]; $v = array_shift($m); return [$v, $m];',
        '$m = [1, 2]; $v = array_shift($m); return [$v, $m];',
        '$m = []; $v = array_shift($m); return [$v, $m];',
        '$m = ["a" => 1]; $v = array_shift($m); $w = array_shift($m); return [$v, $w, $m];',
        '$s = "x"; return array_shift($s);',
        '$m = [1, 2]; $n = array_unshift($m, 0); return [$n, $m];',
        '$m = ["a" => 1, "b" => 2]; $n = array_unshift($m, 0); return [$n, $m[0], $m["a"]];',
        '$m = [3 => "c", "k" => "v", 7 => "d"]; $n = array_unshift($m, "y", "z"); return [$n, $m[0], $m[1], $m[2], $m[3], $m["k"]];',
        '$m = [5 => "a", 9 => "b", "k" => "c"]; $v = array_shift($m); return [$v, $m];',
        '$m = array_filter([0, ""]); $v = array_shift($m); return [$v, $m];',
        '$s = 1; return array_unshift($s, 0);',
        '$s = "x"; return sort($s);',
        '$s = "x"; return rsort($s);',
        '$s = "x"; return usort($s, fn($a, $b) => 0);',
    ];

    public function run(): void
    {
        $nodeBin = Os::node();
        if ($nodeBin === '') {
            echo "  (PhpFunctionsTest skipped: node not found)\n";
            return;
        }

        $cases = [];
        foreach (self::EXPRESSIONS as $expr) {
            $cases[] = ['label' => $expr, 'body' => "return {$expr};"];
        }
        foreach (self::BODIES as $body) {
            $cases[] = ['label' => $body, 'body' => $body];
        }

        // PHP's results, errors as their message
        $phpResults = [];
        foreach ($cases as $i => $case) {
            $fn = eval('return function () { ' . $case['body'] . ' };');
            try {
                $phpResults[$i] = ['ok' => true, 'v' => self::normalize($fn())];
            } catch (\Throwable $e) {
                $phpResults[$i] = ['ok' => false, 'v' => $e->getMessage()];
            }
        }

        // Each case as a file function used by reactive markup, so that it is compiled for the browser
        $src = "<?php\n";
        foreach ($cases as $i => $case) {
            $src .= "function t{$i}() { {$case['body']} }\n";
        }
        $src .= "function PhpFunctions(): mixed {\n    \$tick = state(0);\n    return <div>" . implode('', array_map(
            static fn (int $i): string => "<p>{\$tick . json_encode(t{$i}())}</p>",
            array_keys($cases),
        )) . "</div>;\n}\n";
        $compiled = Lyn::compileSource($src);

        $script = 'global.window = global; global.document = { readyState: "complete", querySelectorAll: () => [] };'
            . 'require(' . json_encode(\Lyn\Runtime\BrowserRuntime::path()) . ');' . "\n"
            . \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)) . "\n"
            . 'const out = [];'
            . 'for (let i = 0; i < ' . count($cases) . '; i++) { try { out.push({ ok: true, v: JSON.stringify(__pe.fn["t" + i]()) ?? "null" }); } catch (e) { out.push({ ok: false, v: String(e && e.message) }); } }'
            . 'console.log(JSON.stringify(out));';
        $tmp = tempnam(sys_get_temp_dir(), 'lyn_phpfn_') . '.js';
        file_put_contents($tmp, $script);
        try {
            exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg($tmp) . ' 2>&1', $lines, $rc);
        } finally {
            @unlink($tmp);
        }
        Assert::same(0, $rc, "Node failed running the script:\n" . implode("\n", $lines));
        $jsResults = json_decode(implode("\n", $lines), true);
        Assert::true(is_array($jsResults), 'The output is not JSON: ' . implode("\n", $lines));

        $failures = [];
        foreach ($cases as $i => $case) {
            $php = $phpResults[$i];
            $js = $jsResults[$i];
            if ($js['ok']) {
                $js['v'] = self::normalize(json_decode($js['v'], true));
            }
            Assert::$assertions++;
            // An error must be the same one: the same message, or (as the wording changes between PHP versions)
            // the same function's
            $sameError = !$php['ok'] && !$js['ok'] && preg_match('/^\w+\(\): /', $php['v'], $fn) === 1 && str_starts_with($js['v'], $fn[0]);
            if ($js !== $php && !$sameError) {
                $show = static fn (array $r): string => ($r['ok'] ? '' : 'threw ') . json_encode($r['v'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $failures[] = "{$case['label']}\n      PHP: {$show($php)}\n      JS:  {$show($js)}";
            }
        }
        if ($failures !== []) {
            throw new \RuntimeException(count($failures) . " mismatch(es) between PHP and the browser:\n  - " . implode("\n  - ", $failures));
        }
    }

    /** Makes PHP and JSON-decoded JS values comparable: integral floats become ints. */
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

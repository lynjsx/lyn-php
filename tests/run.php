<?php

declare(strict_types=1);

/*
 * Runs the tests: every tests/*Test.php, a class of the same name in Lyn\Tests with a run() method.
 *
 *   php tests/run.php                   # all of them
 *   php tests/run.php Compiler Parity   # those whose names contain one of these words
 *   php tests/run.php QueueTest         # the same as Queue
 */

require_once dirname(__DIR__) . '/src/Autoloader.php';
\Lyn\Autoloader::register();

require_once __DIR__ . '/Assert.php';
require_once __DIR__ . '/Os.php';
if (PHP_OS_FAMILY === 'Windows') {
    require_once __DIR__ . '/windows.php';
}

use Lyn\Tests\Assert;

// The suites that ran first before they were found by name: kept in that order, new ones after them
$order = ['Compiler', 'Runtime', 'BuildCli', 'JsRuntime', 'ServerFunction', 'Parity', 'Diagnostics', 'JsIsland',
    'Project', 'Integration', 'Routing', 'Endpoint', 'Hmr', 'HmrPush', 'BrowserFunctions'];
$names = array_map(static fn(string $f): string => basename($f, 'Test.php'), glob(__DIR__ . '/*Test.php') ?: []);
usort($names, static function (string $a, string $b) use ($order): int {
    $ia = array_search($a, $order, true);
    $ib = array_search($b, $order, true);
    return [$ia === false ? PHP_INT_MAX : $ia, $a] <=> [$ib === false ? PHP_INT_MAX : $ib, $b];
});
$only = array_values(array_filter(array_slice($argv ?? [], 1), static fn(string $a): bool => !str_starts_with($a, '-')));
// A full suite name works too: DatabaseDriversTest selects DatabaseDrivers (names here have no Test suffix)
$only = array_map(static fn(string $a): string => preg_replace('/(?<=.)Test$/', '', $a) ?? $a, $only);
if ($only !== []) {
    $names = array_values(array_filter($names, static function (string $name) use ($only): bool {
        foreach ($only as $word) {
            if (stripos($name, $word) !== false) {
                return true;
            }
        }
        return false;
    }));
}

$failed = 0;
foreach ($names as $name) {
    require_once __DIR__ . "/{$name}Test.php";
    $class = "Lyn\\Tests\\{$name}Test";
    try {
        (new $class())->run();
        echo "[PASS] {$class}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "[FAIL] {$class}: {$e->getMessage()}\n";
    }
    if (isset($afterSuite)) { // tests/coverage.php
        $afterSuite();
    }
}

echo "\nAssertions: " . Assert::$assertions . "\n";
if (defined('LYN_COVERAGE')) {
    return $failed; // tests/coverage.php records what ran after this, which phpdbg skips after an exit()
}
exit($failed > 0 ? 1 : 0);

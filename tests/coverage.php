<?php

declare(strict_types=1);

/*
 * Runs the tests and reports what they cover: every line of src/ (PHP) and runtime/ (the browser runtime).
 *
 *   php tests/coverage.php              # the report: each file's coverage, then the lines no test runs
 *   php tests/coverage.php --summary    # only each file's coverage
 *   php tests/coverage.php Compiler --only=src/Compiler/Client
 *       # only the suites whose names contain Compiler (as tests/run.php takes them), and only the files
 *       # under src/Compiler/Client in the report
 *
 * PHP's coverage comes from phpdbg, which ships with PHP (no Xdebug or PCOV needed): the tests are run again
 * under it. The runtime's comes from V8, through tests/js/coverage-hook.js in every Node process the tests
 * start, which run a plain (not minified) build of the runtime so its lines can be found again.
 *
 * PHP scripts the tests run on their own count when they are started with Assert::phpCommand() and end
 * normally (phpdbg skips what runs after an exit()); PHP servers the tests start (php -S) don't count.
 *
 *   php tests/coverage.php --min=100    # also fails (exit code 1) below 100%, or if a file is never loaded
 */

$root = dirname(__DIR__);
const PHPDBG_FLAGS = '-d memory_limit=-1 -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.revalidate_freq=0 -d opcache.optimization_level=0';

if (PHP_SAPI !== 'phpdbg') {
    $phpdbg = PHP_BINDIR . '/phpdbg';
    if (!is_file($phpdbg)) {
        fwrite(STDERR, "phpdbg is not installed next to php ({$phpdbg})\n");
        exit(1);
    }
    $work = sys_get_temp_dir() . '/lyn_coverage_' . getmypid();
    mkdir($work . '/js', 0777, true);
    mkdir($work . '/php', 0777, true);
    passthru('node ' . escapeshellarg($root . '/runtime/build.mjs') . ' --plain ' . escapeshellarg($work . '/runtime') . ' > /dev/null', $rc);
    if ($rc !== 0) {
        exit($rc);
    }
    $env = [
        'LYN_RUNTIME_DIR' => $work . '/runtime',
        'LYN_JS_COVERAGE' => $work . '/js',
        'LYN_COVERAGE_OUT' => $work . '/php.json',
        'LYN_PHP_COVERAGE' => $work . '/php',
        'LYN_PHP' => PHP_BINARY,
        'LYN_PHPDBG' => escapeshellarg($phpdbg) . ' ' . PHPDBG_FLAGS,
        'NODE_OPTIONS' => trim((getenv('NODE_OPTIONS') ?: '') . ' --require ' . $root . '/tests/js/coverage-hook.js'),
    ];
    $prefix = '';
    foreach ($env as $k => $v) {
        $prefix .= $k . '=' . escapeshellarg($v) . ' ';
    }
    $suites = array_filter(array_slice($argv, 1), static fn(string $a): bool => !str_starts_with($a, '-'));
    // Opcache on: phpdbg's line recording crashes ("zend_mm_heap corrupted") after a file is included again
    // (Project's manifest, the runtime version) once PHP has freed its compiled code; opcache keeps it. Lyn
    // invalidates opcache when it rewrites those files, as it does in production. phpdbg may still crash as
    // it shuts down, after the report is saved: the tests' result is in the report, not the exit code.
    passthru($prefix . escapeshellarg($phpdbg) . ' ' . PHPDBG_FLAGS . ' -qrr ' . escapeshellarg(__FILE__)
        . ' -- ' . implode(' ', array_map('escapeshellarg', $suites)), $testsFailed);

    $php = is_file($work . '/php.json') ? json_decode((string) file_get_contents($work . '/php.json'), true) : null;
    $testsFailed = is_array($php) ? (int) ($php['failed'] ?? 1) : 1;
    unset($php['failed']);
    $js = json_decode((string) shell_exec('node ' . escapeshellarg($root . '/tests/js/coverage-report.js') . ' '
        . escapeshellarg($work . '/js') . ' ' . escapeshellarg($work . '/runtime')), true);
    exec('rm -rf ' . escapeshellarg($work));
    if (!is_array($php) || !is_array($js)) {
        fwrite(STDERR, "No coverage was recorded\n");
        exit(1);
    }
    $report = $php + $js;
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--only=')) {
            $prefix = substr($arg, 7);
            $report = array_filter($report, static fn(string $file): bool => str_starts_with($file, $prefix), ARRAY_FILTER_USE_KEY);
        }
    }
    $pct = coverageReport($report, in_array('--summary', $argv, true));
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--min=') && $pct < (float) substr($arg, 6)) {
            printf("\nCoverage is %.2f%%, under the %s%% asked for\n", floor($pct * 100) / 100, substr($arg, 6));
            exit(1);
        }
    }
    exit($testsFailed > 0 ? 1 : 0);
}

// Under phpdbg: run the tests, record the lines they run
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() === 'php') {
        $files[] = $file->getPathname();
    }
}
sort($files);

define('LYN_COVERAGE', true);
$ran = [];
/** phpdbg keeps every single instruction that ran until its log is ended: gigabytes for all suites, so each ends its own */
$afterSuite = static function () use (&$ran): void {
    foreach (phpdbg_end_oplog() ?? [] as $file => $lines) {
        $ran[$file] = ($ran[$file] ?? []) + $lines;
    }
    phpdbg_start_oplog();
};
phpdbg_start_oplog();
$failed = require $root . '/tests/run.php';
$afterSuite();
$executable = phpdbg_get_executable();
// What the PHP scripts the tests ran on their own recorded (tests/coverage-prepend.php)
foreach (glob(getenv('LYN_PHP_COVERAGE') . '/sub-*.json') ?: [] as $sub) {
    $data = json_decode((string) file_get_contents($sub), true);
    foreach (['ran' => &$ran, 'executable' => &$executable] as $key => &$into) {
        foreach ($data[$key] ?? [] as $file => $lines) {
            $into[$file] = ($into[$file] ?? []) + $lines;
        }
    }
    unset($into);
}
$report = [];
foreach ($files as $file) {
    $lines = file($file, FILE_IGNORE_NEW_LINES);
    if (!isset($executable[$file])) {
        // Never loaded: every line with code on it counts, as phpdbg can only tell for loaded files
        $report[substr($file, strlen($root) + 1)] = ['lines' => 0, 'missed' => [], 'unloaded' => true];
        continue;
    }
    $code = 0;
    $missed = [];
    foreach (array_keys($executable[$file]) as $line) {
        $text = trim($lines[$line - 1] ?? '');
        // phpdbg counts a function's closing brace (its implicit return) and a few lines of syntax alone:
        // nothing a test could run
        if ($text === '' || preg_match('/^[\])};,{]+$/', $text) || preg_match('/^(?:\}\s*)?(?:else|try|finally|default:?)\s*\{?$/', $text)
            || preg_match('/^case\s.*:$/', $text)) { // (a switch on texts jumps past its labels)
            continue;
        }
        $code++;
        if (!isset($ran[$file][$line])) {
            $missed[] = $line;
        }
    }
    sort($missed);
    $report[substr($file, strlen($root) + 1)] = ['lines' => $code, 'missed' => $missed];
}
file_put_contents((string) getenv('LYN_COVERAGE_OUT'), json_encode($report + ['failed' => $failed]));
exit($failed > 0 ? 1 : 0);

/**
 * Prints the report; returns the coverage in percent (0 when a file is never loaded).
 *
 * @param array<string, array{lines: int, missed: list<int>, unloaded?: bool}> $report
 */
function coverageReport(array $report, bool $summaryOnly): float
{
    $unloaded = false;
    ksort($report);
    $total = 0;
    $missed = 0;
    $width = max(array_map('strlen', array_keys($report)));
    echo "\nCoverage\n\n";
    foreach ($report as $file => $r) {
        if (!empty($r['unloaded'])) {
            printf("  %-{$width}s  not loaded by any test\n", $file);
            $unloaded = true;
            continue;
        }
        $total += $r['lines'];
        $missed += count($r['missed']);
        $pct = $r['lines'] === 0 ? 100.0 : 100 * ($r['lines'] - count($r['missed'])) / $r['lines'];
        printf("  %-{$width}s  %6.2f%%  %5d lines%s\n", $file, floor($pct * 100) / 100, $r['lines'], $r['missed'] ? sprintf(', %d missed', count($r['missed'])) : '');
    }
    $pct = $total === 0 ? 100.0 : 100 * ($total - $missed) / $total;
    printf("\n  %-{$width}s  %6.2f%%  %5d lines, %d missed\n", 'Total', floor($pct * 100) / 100, $total, $missed);
    $result = $unloaded ? 0.0 : $pct;
    if ($summaryOnly || $missed === 0) {
        return $result;
    }
    echo "\nMissed lines\n\n";
    foreach ($report as $file => $r) {
        if ($r['missed']) {
            echo "  {$file}: " . implode(', ', ranges($r['missed'])) . "\n";
        }
    }
    return $result;
}

/** @param list<int> $lines @return list<string> 3, 4, 5, 9 as 3-5, 9 */
function ranges(array $lines): array
{
    $out = [];
    $start = $prev = null;
    foreach ($lines as $line) {
        if ($prev !== null && $line === $prev + 1) {
            $prev = $line;
            continue;
        }
        if ($start !== null) {
            $out[] = $start === $prev ? (string) $start : "{$start}-{$prev}";
        }
        $start = $prev = $line;
    }
    if ($start !== null) {
        $out[] = $start === $prev ? (string) $start : "{$start}-{$prev}";
    }
    return $out;
}

<?php

declare(strict_types=1);

/*
 * TEMPORARY: finds out in one run of the Windows job why the preview of UI kit components (src/Dev/RemoteDemo.php) crashes
 * its process there, and why a statement of Studio's SQL runner isn't run in a process of its own under open_basedir.
 * It is no test: it prints, and always ends well. Delete it and its step in tests.yml when both are known.
 *
 *   php tests/windows-diagnosis.php
 */

require dirname(__DIR__) . '/src/Autoloader.php';
\Lyn\Autoloader::register();

use Lyn\Dev\RemoteDemo;
use Lyn\Dev\SqlProcess;

/** @param list<string> $command @return array{int, string} */
function ended(array $command, ?string $in = null, ?array $env = null): array
{
    $file = tempnam(sys_get_temp_dir(), 'diag'); // (a file: a process that hangs must not keep a pipe open)
    $process = @proc_open($command, [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['file', $file, 'w'], ['file', $file, 'a']], $pipes, $in, $env);
    if (!is_resource($process)) {
        return [-1, 'not started: ' . (error_get_last()['message'] ?? '')];
    }
    for ($until = microtime(true) + 30; ($status = proc_get_status($process))['running'] && microtime(true) < $until;) {
        usleep(5_000);
    }
    if ($status['running']) {
        proc_terminate($process, 9);
    }
    proc_close($process);
    $said = trim((string) file_get_contents($file));
    @unlink($file);
    return $status['running'] ? [-2, 'took longer than 30 s'] : [$status['signaled'] ? -$status['termsig'] : $status['exitcode'], $said];
}

function crashed(int $code): bool
{
    return $code < 0 || $code > 255;
}

function say(string $what, int $code, string $said = ''): void
{
    printf("  %-62s %s%s\n", $what, $code === 0 ? 'ok' : sprintf('EXIT %d (0x%08X)', $code, $code & 0xFFFFFFFF), $said === '' || $code === 0 ? '' : ': ' . substr(str_replace(["\r", "\n"], ['', ' | '], $said), 0, 400));
    flush();
}

/**
 * The smallest part of $all that still crashes (ddmin): without any one of what is left, it doesn't.
 *
 * @param list<string> $all
 * @param callable(list<string>): bool $crashes
 * @return list<string>
 */
function smallest(array $all, callable $crashes): array
{
    for ($parts = 2; count($all) > 1;) {
        $chunks = array_chunk($all, (int) ceil(count($all) / $parts));
        $next = null;
        foreach ($chunks as $i => $chunk) {
            $rest = array_merge(...array_values(array_diff_key($chunks, [$i => 0])) ?: [[]]);
            foreach ($parts === 2 ? [$chunk] : [$chunk, $rest] as $less) {
                if ($less !== [] && $crashes($less)) {
                    $next = [$less, $less === $chunk ? 2 : max(2, $parts - 1)];
                    break 2;
                }
            }
        }
        if ($next !== null) {
            [$all, $parts] = $next;
        } elseif ($parts < count($all)) {
            $parts = min(count($all), $parts * 2);
        } else {
            break;
        }
    }
    return $all;
}

function inside(string|object $of, string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod($of, $method))->invoke(is_object($of) ? $of : null, ...$arguments);
}

function preview(): void
{
    $demo = new RemoteDemo(seconds: 30);
    $dir = rtrim(str_replace('\\', '/', (string) realpath(sys_get_temp_dir())), '/') . '/lyn-diagnosis-' . getmypid();
    mkdir($dir . '/tmp', 0700, true);
    $dir = (string) realpath($dir);
    inside(RemoteDemo::class, 'copyLyn', $dir);
    file_put_contents($dir . '/demo.json', '{"title":"Diagnosis"}');
    file_put_contents($dir . '/demo.lyn', RemoteDemo::source("<?php\nnamespace A;\nfunction Badge(): mixed { return <b>works</b>; }\n", "<?php\nnamespace A;\nfunction Demo(): mixed { return <main><Badge /></main>; }\n"));
    $environment = inside(RemoteDemo::class, 'environment', $dir);

    // The command, taken apart: what comes before the settings, the settings, and what it runs
    $command = inside($demo, 'command', $dir);
    $from = (int) array_search('-n', $command, true) - 1; // (macOS puts its sandbox before it)
    $to = (int) array_search('-r', $command, true);
    [$before, $settings, $real] = [[$command[$from], '-n'], [], array_slice($command, $to)];
    for ($i = $from + 2; $i < $to; $i += 2) {
        [$name, $value] = explode('=', $command[$i + 1], 2);
        str_starts_with($name, 'extension') ? array_push($before, '-d', $command[$i + 1]) : $settings[$name] = $value;
    }
    $real[count($real) - 1] = 'php';
    $small = ['-r', 'echo "started";'];
    $run = static function (array $settings, array $what, ?array $php = null) use ($before, $dir, $environment): array {
        $command = $php ?? $before;
        foreach ($settings as $name => $value) {
            array_push($command, '-d', "{$name}={$value}");
        }
        return ended([...$command, ...$what], $dir, $environment);
    };

    echo "The php of the preview\n";
    echo '  ', implode(' ', $before), "\n";
    [, $said] = $run([], ['-r', 'echo PHP_VERSION, PHP_ZTS ? " ZTS" : " NTS", PHP_DEBUG ? " debug" : "", " ", PHP_OS, " ", php_uname("m"), " | ", implode(" ", get_loaded_extensions()), " | opcache ", json_encode(function_exists("opcache_get_status")), " | pcre.jit ", ini_get("pcre.jit");']);
    echo '  ', $said, "\n\nThe preview as it is\n";
    [$whole, $said] = $run($settings, $real);
    say('the whole command', $whole, $said);
    [$starts, $said] = $run($settings, $small);
    say('only started, with every setting', $starts, $said);
    say('with no setting', ...$run([], $small));
    say('with the php.ini (no -n), every setting', ...$run($settings, $small, [$before[0]]));

    echo "\nOne setting left out (the whole command)\n";
    foreach (array_keys($settings) as $name) {
        say("without {$name}", ...$run(array_diff_key($settings, [$name => 0]), $real));
    }
    echo "\nOne setting alone (only started)\n";
    $alone = [];
    foreach ($settings as $name => $value) {
        [$alone[$name], $said] = $run([$name => $value], $small);
        say("only {$name}", $alone[$name], $said);
    }
    foreach (['pcre.jit' => '0', 'opcache.enable' => '0', 'opcache.jit' => 'disable', 'memory_limit' => '-1', 'zend.enable_gc' => '0'] as $name => $value) {
        say("the whole command, {$name}={$value}", ...$run([$name => $value] + $settings, $real));
    }

    // The lists, down to the names that crash it
    foreach (['disable_classes', 'disable_functions'] as $name) {
        if (!isset($settings[$name])) {
            echo "\n{$name} isn't set in this PHP\n";
            continue;
        }
        $all = explode(',', $settings[$name]);
        echo "\n{$name}: ", count($all), " names\n";
        foreach (['only started' => $small, 'the whole command' => $real] as $how => $what) {
            $others = $what === $real ? array_diff_key($settings, [$name => 0]) : [];
            $crashes = static fn (array $names): bool => crashed($run([$name => implode(',', $names)] + $others, $what)[0]);
            if (!$crashes($all)) {
                echo "  {$how}: no crash\n";
                continue;
            }
            if ($crashes([])) {
                echo "  {$how}: crashes with an empty list as well, so something else does it\n";
                continue;
            }
            // (every smallest set, not just the first: one that is known is left out and the rest looked at again)
            for ($left = $all, $n = 0; $n < 10 && $left !== [] && $crashes($left); $n++) {
                $found = smallest($left, $crashes);
                echo "  {$how}: CRASHES with ", implode(',', $found), "\n";
                $left = array_values(array_diff($left, $found));
            }
            echo "  {$how}: ", $crashes($left) ? 'still crashes' : 'no crash', ' without them (', count($left), " names left)\n";
        }
    }

    echo "\nWhat crashed PHP 8.4 with these extensions on another system\n";
    say('disable_classes=XMLReader (in xmlreader_fixup_temporaries)', ...$run(['disable_classes' => 'XMLReader'], $small));
    if (isset($settings['disable_classes'])) {
        say('a parent before its child (in zend_disable_class)', ...$run(['disable_classes' => implode(',', array_reverse(explode(',', $settings['disable_classes'])))], $small));
    }
    inside(RemoteDemo::class, 'remove', $dir);
}

function sqlRunner(): void
{
    $root = dirname(__DIR__);
    $dir = str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/lyn-diagnosis-sql-' . getmypid();
    mkdir($dir . '/inside', 0700, true);
    $code = <<<'PHP'
        error_reporting(E_ALL & ~E_DEPRECATED);
        require $argv[1] . '/src/Autoloader.php';
        \Lyn\Autoloader::register();
        $show = static function (string $what, callable $do): void {
            error_clear_last();
            try {
                $got = json_encode($do(), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            } catch (\Throwable $e) {
                $got = get_class($e) . ': ' . $e->getMessage();
            }
            $last = error_get_last();
            echo "  {$what}: ", substr((string) $got, 0, 500), $last !== null ? "  [{$last['message']}]" : '', "\n";
        };
        $inside = static fn (string $name, ...$with) => (new \ReflectionMethod(\Lyn\Dev\SqlProcess::class, $name))->invoke(null, ...$with);
        $folders = (string) ini_get('open_basedir');
        if (isset($argv[3])) { // what SqlProcess::main() does with the folders, in a php that got none
            $show('ini_set()', static fn () => ini_set('open_basedir', $argv[3]));
            $show('then open_basedir is', static fn () => ini_get('open_basedir'));
            foreach (explode(PATH_SEPARATOR, $argv[3]) as $folder) {
                $show("is_dir({$folder})", static fn () => is_dir($folder));
            }
            $show('new PDO', static fn () => (new \PDO('sqlite:' . $argv[2] . '/inside/shop.sqlite', null, null, [\PDO::ATTR_TIMEOUT => 5]))->query('SELECT 1')->fetchColumn());
            return;
        }
        \Lyn\Db\Db::connect('sqlite:' . $argv[2] . '/inside/shop.sqlite');
        $pdo = \Lyn\Db\Db::pdo();
        $show('open_basedir', static fn () => $folders);
        $show('tmpfile()', static fn () => is_resource(tmpfile()));
        $show('php', static fn () => \Lyn\Dev\TaskRuns::php());
        $show('files()', static fn () => $inside('files', $pdo));
        $show('canRunElsewhere()', static fn () => $inside('canRunElsewhere', $pdo, true));
        $show('BEGIN IMMEDIATE', static fn () => $pdo->exec('BEGIN IMMEDIATE'));
        $show('PRAGMA user_version = 0', static fn () => $pdo->exec('PRAGMA user_version = 0'));
        $show('ROLLBACK', static fn () => $pdo->exec('ROLLBACK'));
        $show('start(), with the folders', static fn () => $inside('start', serialize(['SELECT 1 AS x', false, 1, ['main' => $argv[2] . '/inside/shop.sqlite'], [], "\nMARK\n", $folders])));
        $show('start(), without them', static fn () => $inside('start', serialize(['SELECT 1 AS x', false, 1, ['main' => $argv[2] . '/inside/shop.sqlite'], [], "\nMARK\n", ''])));
        $show('run()', static fn () => \Lyn\Dev\SqlProcess::run('CREATE TABLE IF NOT EXISTS t (i)', true, 0));
        PHP;
    foreach (['as the test had it' => [$root, $dir . '/inside', '/dev'], 'without /dev' => [$root, $dir . '/inside'], 'with backslashes' => [str_replace('/', DIRECTORY_SEPARATOR, $root), str_replace('/', DIRECTORY_SEPARATOR, $dir . '/inside')]] as $what => $folders) {
        $folders = implode(PATH_SEPARATOR, $folders);
        echo "\nThe SQL runner under open_basedir, {$what}\n";
        echo '  ', str_replace("\n", "\n  ", ended([PHP_BINARY, '-d', 'open_basedir="' . $folders . '"', '-d', 'sys_temp_dir=' . $dir . '/inside', '-r', $code, '--', $root, $dir])[1]), "\n";
        echo " its process\n  ", str_replace("\n", "\n  ", ended([PHP_BINARY, '-r', $code, '--', $root, $dir, $folders])[1]), "\n";
    }
    inside(RemoteDemo::class, 'remove', $dir);
}

foreach (['preview', 'sqlRunner'] as $part) {
    try {
        $part();
    } catch (Throwable $e) {
        echo "\n{$part} stopped: ", get_class($e), ': ', $e->getMessage(), ' at ', basename($e->getFile()), ':', $e->getLine(), "\n";
    }
    echo "\n";
}

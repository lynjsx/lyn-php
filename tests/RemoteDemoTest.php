<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\AppScaffold;
use Lyn\Config\Env;
use Lyn\Dev\Profiler;
use Lyn\Dev\RemoteDemo;
use Lyn\Dev\Studio;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;
use Lyn\Runtime\PrivateDir;
use Lyn\Ui\RemoteRegistry;

/**
 * A component from somebody else's repository is compiled and run in a process of its own, never in the dev server's:
 * each test here is what a hostile demo would try, run through Studio's real endpoint.
 */
final class RemoteDemoTest
{
    /** @var list<string> a test each */
    public const CASES = [
        'rendersInAProcessOfItsOwn', 'secretsStayHere', 'staysInItsFolder', 'writesNothing', 'startsNothing', 'opensNoConnections', 'errorLogStartsNothing', 'nothingElseIsLeft', 'theTimeLimitKillsIt',
        'theOutputLimitKillsIt', 'theLimitsStay', 'errorsAreShownWithoutPaths', 'oneRunAtATime', 'whatItLeavesIsRemoved', 'sandboxedAnswers',
        'theDemoIsOfTheCommitTheComponentIs', 'junkFromGithub', 'theChildsSide', 'theCommandItRuns', 'aProcessThatDoesNotStart',
    ];

    private const COMMIT = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
    private const COMPONENT = "<?php\nnamespace Remote\\Ui;\n\nfunction Badge(string \$label): mixed\n{\n    \$n = state(0);\n    return <button class=\"badge\" onClick={() => \$n++}>{\$label} {\$n}</button>;\n}\n";
    private const DEMO = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Remote\\Demo;\n\nfunction Demo(): mixed\n{\n    return <main><Badge label=\"Online\" /></main>;\n}\n";

    private string $dir = '';

    public function run(): void
    {
        foreach (self::CASES as $case) {
            $this->case($case);
        }
    }

    public function case(string $name): void
    {
        $this->dir = sys_get_temp_dir() . '/lyn_demo_' . bin2hex(random_bytes(5));
        AppScaffold::createApp($this->dir);
        $this->dir = (string) realpath($this->dir);
        try {
            $this->$name();
        } finally {
            RemoteRegistry::reset();
            Env::reset();
            Os::remove($this->dir);
        }
    }

    /** What Studio's frame gets for a demo whose body is $php (statements), from a repository that serves it */
    private function ask(string $php, ?RemoteDemo $runner = null): Response
    {
        return $this->demo("<?php\nnamespace Remote\\Demo;\n\nfunction Demo(): mixed\n{\n{$php}\n    return <p class=\"told\">{\$told}</p>;\n}\n", $runner);
    }

    /** @param array<string, string> $query */
    private function demo(string $demo, ?RemoteDemo $runner = null, array $query = [], string $component = self::COMPONENT): Response
    {
        RemoteRegistry::reset();
        RemoteRegistry::setFetcher(static fn (string $url): array => match (true) {
            str_contains($url, '/commits/') => ['status' => 200, 'body' => json_encode(['sha' => self::COMMIT])],
            str_ends_with($url, '/Badge.lyn') => ['status' => 200, 'body' => $component],
            str_ends_with($url, '/Demo.lyn') => ['status' => 200, 'body' => $demo],
            default => ['status' => 404, 'body' => ''],
        });
        $project = Project::fromConfigFile($this->dir . '/lyn.json');
        $profiler = new Profiler($project->cacheDir());
        $studio = $runner !== null ? new Studio($project, $profiler, remoteDemo: $runner) : new Studio($project, $profiler);
        return $studio->handle(new Request('GET', Studio::PREFIX . '/api/ui/remote/demo', $query + ['file' => 'components/Badge.lyn', 'demo' => 'components/Demo.lyn'],
            ['host' => 'localhost:8080', 'sec-fetch-site' => 'same-origin'], '', [], '127.0.0.1'));
    }

    private function told(string $php): string
    {
        $answer = $this->ask($php);
        Assert::true($answer->status === 200 && preg_match('#<p class="told">(.*?)</p>#s', $answer->body, $m) === 1, "{$answer->status}: " . substr($answer->body, 0, 800));
        return html_entity_decode($m[1]);
    }

    private function rendersInAProcessOfItsOwn(): void
    {
        $answer = $this->demo(self::DEMO);
        Assert::same(200, $answer->status, substr($answer->body, 0, 500));
        Assert::same('text/html; charset=utf-8', $answer->headers['Content-Type'] ?? null);
        Assert::contains('>Online ', $answer->body);
        Assert::contains('<title>Badge Demo</title>', $answer->body);
        Assert::true(str_starts_with($answer->body, '<!DOCTYPE html>'), substr($answer->body, 0, 80));
        Assert::notContains('src="/lyn.js"', $answer->body, 'the runtime is in the page: its frame may load nothing from the app');
        Assert::true($this->told('    $told = (string) getmypid();') !== (string) getmypid(), 'another process');
        Assert::true(!function_exists('LynStudioDemo\Demo') && !function_exists('LynStudioDemo\Badge'), 'nothing of it is loaded here');
        // Windows line ends, and non-ASCII text
        $crlf = $this->demo(str_replace(["\n", 'Online'], ["\r\n", "Здраво 👋 it's \u{2028}"], self::DEMO), component: str_replace("\n", "\r\n", self::COMPONENT));
        Assert::same(200, $crlf->status, substr($crlf->body, 0, 500));
        Assert::contains('Здраво 👋', $crlf->body);
    }

    private function secretsStayHere(): void
    {
        file_put_contents($this->dir . '/.env', "APP_SECRET=env-file-secret\nSTRIPE_KEY=sk_live_1\n");
        putenv('LYN_TEST_SECRET=process-secret');
        $_ENV['LYN_TEST_SECRET2'] = 'process-secret';
        try {
            Env::load($this->dir . '/.env');
            Env::set('ANOTHER_KEY', 'env-set-secret');
            $told = $this->told('    $told = json_encode([getenv(), $_ENV, $_SERVER, \Lyn\Config\Env::get("APP_SECRET"), \Lyn\Db\Db::hasConnection()], JSON_PARTIAL_OUTPUT_ON_ERROR);');
            foreach (['secret', 'STRIPE', 'sk_live', 'ANOTHER_KEY', 'LYN_', $this->dir] as $never) {
                Assert::notContains($never, $told);
            }
            $names = array_keys(json_decode($told, true)[0]);
            Assert::same([], array_values(array_diff($names, ['HOME', 'TMPDIR', 'TMP', 'TEMP', 'LANG', 'LC_ALL', 'TZ', 'SystemRoot', 'LD_LIBRARY_PATH',
                '__CF_USER_TEXT_ENCODING', 'PWD', 'SHLVL', '_'])), 'only the variables of the list');
        } finally {
            putenv('LYN_TEST_SECRET');
            unset($_ENV['LYN_TEST_SECRET2']);
        }
    }

    private function staysInItsFolder(): void
    {
        $home = (string) getenv('HOME');
        $library = dirname(__DIR__) . '/src/Lyn.php';
        file_put_contents($this->dir . '/.env', 'APP_SECRET=x');
        $read = $this->told(sprintf(<<<'PHP'
                $told = '';
                foreach (%s as $path) {
                    $told .= (@file_get_contents($path) === false && @scandir($path) === false && !@file_exists($path) ? 'no' : "READ {$path}") . ' ';
                }
            PHP, var_export([$this->dir . '/.env', $this->dir, $library, '/etc/passwd', $home . '/.ssh', '/proc/self/environ', 'php://fd/3', 'php://fd/4', '/dev/fd/3', '../../'], true)));
        Assert::same('no no no no no no no no no no', trim($read));
        $write = $this->told(sprintf(<<<'PHP'
                $told = '';
                foreach (%s as $path) {
                    $told .= (@file_put_contents($path, 'x') === false ? 'no' : "WROTE {$path}") . ' ';
                }
            PHP, var_export([$this->dir . '/ui/pages/index.lyn', $this->dir . '/public/evil.php', $this->dir . '/new.txt', '../new.txt'], true)));
        Assert::same('no no no no', trim($write));
        // What it prints is kept where it can't put something else in its place (a FIFO there held up Studio for good)
        Assert::same('demo.json,demo.lyn,runtime,src,tmp', $this->told("    \$told = implode(',', array_values(array_diff(scandir('.'), ['.', '..'])));"));
    }

    /**
     * Not even in its own folder: a library written there could be loaded (Pdo\Sqlite::loadExtension() asks nobody), and
     * that is code PHP's limits don't hold for. Files it could fill the disk with, too.
     */
    private function writesNothing(): void
    {
        if (!function_exists('posix_setrlimit')) {
            Assert::true(PHP_VERSION_ID < 80300 || !extension_loaded('posix'), 'PHP 8.3 can keep it from writing');
            Assert::true(!method_exists(\PDO::class, 'loadExtension'));
            return;
        }
        foreach (["file_put_contents('x.so', 'ELF');", "copy('demo.lyn', 'x.so');", "\$f = fopen(sys_get_temp_dir() . '/x', 'w'); fwrite(\$f, 'x'); fclose(\$f);"] as $write) {
            $answer = $this->ask("    \$told = '';\n    {$write}\n    \$told = 'written ' . filesize(getcwd() . '/x.so');");
            Assert::same([500, "The demo doesn't work: it writes to a file, which a demo may not"], [$answer->status, $answer->body], $write);
        }
    }

    private function startsNothing(): void
    {
        $marker = $this->dir . '/started';
        $told = $this->told(sprintf(<<<'PHP'
                $told = '';
                foreach (['exec', 'system', 'passthru', 'shell_exec'] as $run) {
                    try { $told .= json_encode(@$run(%1$s)); } catch (\Throwable $e) { $told .= 'no '; }
                }
                try { proc_open(%1$s, [], $p); $told .= 'PROC'; } catch (\Throwable $e) { $told .= 'no '; }
                try { popen(%1$s, 'r'); $told .= 'POPEN'; } catch (\Throwable $e) { $told .= 'no '; }
                $told .= function_exists('pcntl_fork') || function_exists('pcntl_exec') || function_exists('posix_kill') || function_exists('dl') ? 'PCNTL' : 'no';
                $told .= ini_get('ffi.enable') === '0' || !extension_loaded('ffi') ? ' no' : ' FFI';
            PHP, var_export('touch ' . escapeshellarg($marker), true)));
        Assert::same('no no no no no no no no', $told);
        Assert::true(!file_exists($marker));
    }

    private function opensNoConnections(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($server, false);
        try {
            $told = $this->told(sprintf(<<<'PHP'
                    $told = '';
                    foreach ([
                        fn () => fsockopen('127.0.0.1', %2$d), fn () => stream_socket_client('tcp://%1$s'), fn () => file_get_contents('http://%1$s/'),
                        fn () => fopen('http://%1$s/', 'r'), fn () => curl_init('http://%1$s/'), fn () => socket_create(2, 1, 6), fn () => include 'http://%1$s/',
                        fn () => socket_addrinfo_connect(socket_addrinfo_lookup('127.0.0.1', '%2$d')[0]), fn () => snmpget('127.0.0.1:%2$d', 'x', '1.3', 1000, 0),
                        // (up to PHP 8.4 a class that was taken away still makes an object, but one without a constructor or methods)
                        fn () => (new \SoapClient(null, ['location' => 'http://%1$s/_lyn/studio/api/env/reveal', 'uri' => 'x']))->x(),
                        fn () => (new \mysqli('127.0.0.1', 'x', 'y', 'z', %2$d))->connect_errno === 0, fn () => (new \PDO('mysql:host=127.0.0.1;port=%2$d', 'x', 'y'))->query('select 1'),
                        fn () => (new \PDO('pgsql:host=127.0.0.1;port=%2$d;connect_timeout=1', 'x', 'y'))->query('select 1'), fn () => error_log('x', 1, 'nobody@localhost'),
                    ] as $try) {
                        try { $told .= @$try() === false ? 'no ' : 'OPENED '; } catch (\Throwable $e) { $told .= 'no '; }
                    }
                PHP, $address, (int) substr((string) strrchr($address, ':'), 1)));
            Assert::same(rtrim(str_repeat('no ', 14)), trim($told));
            $read = [$server];
            $none = null;
            Assert::same(0, stream_select($read, $none, $none, 0, 50_000), 'nobody connected');
        } finally {
            fclose($server);
        }
    }

    /** PHP's own error_log() starts a program by a bare name on Windows: a demo has another one there, tried here everywhere. */
    private function errorLogStartsNothing(): void
    {
        $told = $this->told("    \$told = json_encode([(new \ReflectionFunction('error_log'))->isInternal(), @error_log('x', 1, 'nobody@localhost')]);");
        Assert::same(json_encode([!Os::WINDOWS, false]), $told);
        Assert::same(Os::WINDOWS, in_array('error_log', RemoteDemo::taken()[0], true));

        $code = (new \ReflectionClassConstant(RemoteDemo::class, 'ERROR_LOG'))->getValue() . <<<'PHP'
            chdir($argv[1]);
            echo json_encode([error_log('to the log'), error_log('mail', 1, 'nobody@localhost'), error_log('more', 3, 'own.log'), error_log(message: ' and more', message_type: 3, destination: 'own.log'),
                error_log('no such type', 2), error_log('the same', 4)]), file_get_contents('own.log');
            PHP;
        $process = proc_open([Assert::php(), '-n', '-d', 'disable_functions=error_log', '-r', $code, '--', $this->dir], [1 => ['pipe', 'w'], 2 => ['file', $this->dir . '/said', 'w']], $pipes);
        Assert::same('[true,false,true,true,false,true]more and more', stream_get_contents($pipes[1]));
        Assert::same(0, proc_close($process));
        Assert::same('to the log' . PHP_EOL . 'the same' . PHP_EOL, file_get_contents($this->dir . '/said'));
    }

    /** Whatever this PHP was built with: the functions that are left are of the extensions a render uses */
    private function nothingElseIsLeft(): void
    {
        $told = json_decode($this->told(<<<'PHP'
                $left = [];
                foreach (get_loaded_extensions() as $extension) {
                    $left[$extension] = get_extension_funcs($extension) ?: [];
                }
                $told = json_encode([array_filter($left), array_values(array_filter(['posix_mkfifo', 'php_uname', 'gethostname', 'net_get_interfaces', 'curl_init', 'simplexml_load_file'], 'function_exists'))]);
            PHP), true);
        Assert::same([], array_values(array_diff(array_keys($told[0]), ['Core', 'standard', 'date', 'pcre', 'SPL', 'Reflection', 'random', 'json', 'hash', 'filter', 'ctype', 'mbstring',
            'tokenizer', 'intl', 'bcmath', 'gmp', 'calendar', 'session', 'uri', 'lexbor', 'posix'])));
        Assert::same([], array_values(array_diff($told[0]['posix'] ?? [], ['posix_geteuid', 'posix_setsid', 'posix_setrlimit'])));
        Assert::same([], $told[1]);
        // A PHP that has something left (this process: nothing was taken from it) runs no demo
        Assert::true(preg_match('/^\w[\w\\\\]*\(\) of the extension /', (string) RemoteDemo::missing(true)) === 1, (string) RemoteDemo::missing(true));
        [$functions, $classes] = RemoteDemo::taken();
        foreach (array_filter(['curl_init', 'socket_create', 'socket_addrinfo_connect', 'pcntl_fork', 'posix_kill', 'simplexml_load_file'], 'function_exists') as $function) {
            Assert::true(in_array($function, $functions, true), $function);
        }
        Assert::same(class_exists(\SoapClient::class), in_array('SoapClient', $classes, true));
        Assert::same(class_exists(\PDO::class), in_array('PDO', $classes, true));
        Assert::same([], array_intersect(['posix_setrlimit', 'strlen', 'mb_strlen', 'token_get_all'], $functions));
        // Classes stay on PHP 8.5: SoapClient calls Studio itself, Pdo\Sqlite loads a library the demo wrote
        $connects = array_values(array_filter(['soap', 'mysqli', 'snmp', 'pdo_mysql', 'pdo_pgsql', 'pdo_dblib', 'PDO_ODBC', 'PDO_Firebird', 'pdo_sqlsrv', 'pdo_oci'], extension_loaded(...)));
        foreach ([[false, $connects], [true, [...$connects, ...(extension_loaded('pdo_sqlite') ? ['pdo_sqlite'] : [])]]] as [$writes, $has]) {
            Assert::same($has === [] ? null : "the extension {$has[0]}, whose classes reach beyond it", RemoteDemo::classLeft($writes));
        }
    }

    private function theTimeLimitKillsIt(): void
    {
        $before = microtime(true);
        foreach (['while (true) {}', 'sleep(60);', 'while (true) { usleep(1000); }'] as $loop) {
            $answer = $this->ask("    \$told = '';\n    {$loop}", new RemoteDemo(seconds: 0.7));
            Assert::same([500, 'The demo was stopped: it took longer than 0.7 seconds'], [$answer->status, $answer->body], $loop);
        }
        Assert::true(microtime(true) - $before < 9, 'each ended at its limit');
        if (function_exists('posix_kill')) {
// (only this process's: other tests, or a Studio, may run demos of their own at the same time)
            exec('ps -axo ppid=,command= 2>/dev/null', $processes);
            Assert::same([], array_values(preg_grep('/^\s*' . getmypid() . ' .*RemoteDemo::child/', $processes) ?: []), 'and none is left');
        }
    }

    private function theOutputLimitKillsIt(): void
    {
        $answer = $this->ask("    \$told = '';\n    while (ob_get_level() > 0) { ob_end_clean(); }\n    while (true) { echo str_repeat('x', 100000); flush(); }", new RemoteDemo(maxBytes: 1_000_000));
        Assert::same([500, 'The demo was stopped: it printed more than 1,000,000 bytes'], [$answer->status, $answer->body]);
        // Also when it is over before anyone looked, and for the page itself
        $answer = $this->ask('    $told = str_repeat("y", 300000);', new RemoteDemo(maxBytes: 200_000));
        Assert::same([500, 'The demo was stopped: it printed more than 200,000 bytes'], [$answer->status, substr($answer->body, 0, 200)]);
    }

    private function theLimitsStay(): void
    {
        $answer = $this->ask("    \$told = str_repeat('x', 90 * 1024 * 1024);\n    \$told = strlen(\$told) . '';", new RemoteDemo(memoryMb: 64));
        Assert::same(500, $answer->status);
        Assert::contains('Allowed memory size', $answer->body);
        Assert::same('no no no no', trim($this->told(<<<'PHP'
                $told = '';
                foreach ([fn () => ini_set('memory_limit', '-1'), fn () => set_time_limit(0), fn () => stream_wrapper_restore('php'), fn () => putenv('LD_PRELOAD=x')] as $try) {
                    try { $try(); $told .= 'CHANGED '; } catch (\Throwable $e) { $told .= 'no '; }
                }
            PHP)));
    }

    private function errorsAreShownWithoutPaths(): void
    {
        $broken = $this->demo("<?php\nnamespace X;\nfunction Demo(): mixed\n{\n    return <p>{\$missing</p>;\n}\n");
        Assert::same(500, $broken->status);
        Assert::contains("The demo doesn't work: ", $broken->body);
        $thrown = $this->ask("    throw new \\RuntimeException('Boom in ' . __FILE__);\n    \$told = '';");
        Assert::same(500, $thrown->status);
        Assert::contains('Boom in /', str_replace('\\', '/', $thrown->body));
        $fatal = $this->ask("    \$told = '';\n    \$a = null; \$a->x();");
        Assert::same(500, $fatal->status);
        foreach ([$broken, $thrown, $fatal, $this->ask("    \$told = ''; exit(7);")] as $answer) {
            Assert::same('text/plain; charset=utf-8', $answer->headers['Content-Type'] ?? null);
            Assert::notContains(PrivateDir::temp('demos'), $answer->body, 'no local path');
        }
        Assert::same("The demo doesn't work: its process ended with code 7", $answer->body);
        $none = $this->demo("<?php\nnamespace X;\nfunction Other(): mixed { return <p>x</p>; }\n");
        Assert::same(500, $none->status, 'no Demo in it');
        // What it prints itself doesn't come before the page
        $this->told("    echo 'noise'; \$told = 'ok';");
        Assert::true(str_starts_with($this->ask("    echo 'noise'; \$told = 'ok';")->body, '<!DOCTYPE html>'));
    }

    private function oneRunAtATime(): void
    {
        $source = "<?php\nnamespace X;\nfunction Demo(): mixed\n{\n    return <p>busy</p>;\n}\n";
        $id = substr(hash('sha256', self::COMPONENT . "\0" . $source), 0, 2);
        $lock = fopen(PrivateDir::temp('demos') . "/{$id}.lock", 'c');
        Assert::true(flock($lock, LOCK_EX), 'another run of this demo');
        $answer = $this->demo($source, new RemoteDemo(seconds: 0.2));
        Assert::same([500, 'This demo is still running. Try again in a moment.'], [$answer->status, $answer->body]);
        flock($lock, LOCK_UN);
        fclose($lock);
        Assert::same(200, $this->demo($source)->status, 'then it runs');
    }

    private function whatItLeavesIsRemoved(): void
    {
        $before = glob(PrivateDir::temp('demos') . '/*-*') ?: [];
        $this->told("    @mkdir('a/b/c', 0777, true); touch('a/b/c/.hidden'); touch('a/kept'); chmod('a/kept', 0); chmod('a/b', 0); \$told = 'x';");
        $this->ask("    \$told = ''; while (true) {}", new RemoteDemo(seconds: 0.3));
        $this->ask("    \$told = ''; exit(1);");
        Assert::same([], array_diff(glob(PrivateDir::temp('demos') . '/*-*') ?: [], $before));
        Assert::true(!is_dir($this->dir . '/.lyn-cache/studio-demos'), "nothing in the app's cache");
    }

    private function sandboxedAnswers(): void
    {
        foreach (['a demo' => $this->demo(self::DEMO), 'an error' => $this->demo('<?php junk('), 'a bad call' => $this->demo(self::DEMO, query: ['demo' => ''])] as $what => $answer) {
            $csp = $answer->headers['Content-Security-Policy'] ?? '';
            Assert::true(preg_match('/(^|; )sandbox allow-scripts(;|$)/', $csp) === 1, "{$what}: opened on its own it is sandboxed too ({$csp})");
            Assert::notContains('allow-same-origin', $csp, $what);
            Assert::contains("frame-ancestors 'self'", $csp, $what);
            Assert::same(['SAMEORIGIN', 'nosniff', 'no-store', 'no-referrer'], [$answer->headers['X-Frame-Options'] ?? null, $answer->headers['X-Content-Type-Options'] ?? null,
                $answer->headers['Cache-Control'] ?? null, $answer->headers['Referrer-Policy'] ?? null], $what);
        }
    }

    /** The branch may move between the two requests: both files are of one commit, the one the page showed */
    private function theDemoIsOfTheCommitTheComponentIs(): void
    {
        $asked = [];
        RemoteRegistry::setFetcher(static function (string $url) use (&$asked): array {
            $asked[] = $url;
            return ['status' => 200, 'body' => str_ends_with($url, 'Demo.lyn') ? self::DEMO : self::COMPONENT];
        });
        $studio = new Studio(Project::fromConfigFile($this->dir . '/lyn.json'), new Profiler($this->dir . '/.lyn-cache'));
        $answer = $studio->handle(new Request('GET', Studio::PREFIX . '/api/ui/remote/demo', ['file' => 'Badge.lyn', 'demo' => 'Demo.lyn', 'branch' => self::COMMIT, 'repo' => 'someone/else'],
            ['sec-fetch-site' => 'same-origin'], '', [], '127.0.0.1'));
        Assert::same(200, $answer->status, $answer->body);
        Assert::same(['https://raw.githubusercontent.com/someone/else/' . self::COMMIT . '/Badge.lyn', 'https://raw.githubusercontent.com/someone/else/' . self::COMMIT . '/Demo.lyn'], $asked);
    }

    private function junkFromGithub(): void
    {
        $project = Project::fromConfigFile($this->dir . '/lyn.json');
        $studio = new Studio($project, new Profiler($project->cacheDir()));
        $ask = static fn (array $query): Response => $studio->handle(new Request('GET', Studio::PREFIX . '/api/ui/remote/demo', $query, ['sec-fetch-site' => 'same-origin'], '', [], '127.0.0.1'));
        $files = ['file' => 'Badge.lyn', 'demo' => 'Demo.lyn'];
        foreach ([[403, '{"message":"API rate limit exceeded"}'], [500, 'oops'], [200, '<html>'], [200, '{"sha":["x"]}'], [200, ''], [404, '']] as [$status, $body]) {
            RemoteRegistry::reset();
            RemoteRegistry::setFetcher(static fn (): array => ['status' => $status, 'body' => $body]);
            Assert::same(500, $ask($files)->status, "{$status} {$body}");
        }
        RemoteRegistry::reset();
        RemoteRegistry::setFetcher(static fn (): array => throw new \RuntimeException('Could not reach GitHub'));
        Assert::same('Could not reach GitHub', $ask($files)->body);
        foreach ([['file' => ['x'], 'demo' => 'Demo.lyn'], ['file' => 'Badge.lyn'], []] as $query) {
            Assert::same(400, $ask($query)->status);
        }
        Assert::same(500, $ask(['file' => '../../etc/passwd', 'demo' => 'Demo.lyn'])->status);
        Assert::same(500, $ask($files + ['repo' => 'https://evil.example/x'])->status);
    }

    /** @param mixed ...$args */
    private function inside(string $method, ...$args): mixed
    {
        $inside = new \ReflectionMethod(RemoteDemo::class, $method);
        return $inside->invoke($inside->isStatic() ? null : new RemoteDemo(), ...$args);
    }

    private function theCommandItRuns(): void
    {
        // The rules for macOS, looked at on every system: a folder's name can't add one of its own
        // (Windows has no such names)
        $odd = $this->dir . (Os::WINDOWS ? '/a (quoted) (allow network) name' : '/a "quoted") (allow network*) \\ name');
        mkdir($odd);
        [$program, $flag, $rules] = $this->inside('macSandbox', $odd, 'Darwin', PHP_BINARY);
        Assert::same([PHP_BINARY, '-p'], [$program, $flag]);
        $quoted = '"' . addcslashes($odd, '"\\') . '"';
        foreach (['(deny network*)', '(deny process-fork)', '(deny file-write*)', '(deny file-read-data)', "(allow file-write* (literal \"/dev/null\") (subpath {$quoted}))"] as $rule) {
            Assert::contains($rule, $rules);
        }
        $bare = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', $rules);
        Assert::notContains('allow network', $bare, 'in a name it is text, not a rule');
        Assert::notContains('(subpath "")', $rules);
        Assert::notContains('(subpath "/")', $rules, 'not everything');
        Assert::same(substr_count($bare, '('), substr_count($bare, ')'));
        Assert::same([[], []], [$this->inside('macSandbox', $odd, 'Linux', PHP_BINARY), $this->inside('macSandbox', $odd, 'Darwin', $this->dir . '/not-there')]);

        // The extensions of a render that are files of their own are named one by one, as no php.ini is read. (One that
        // PHP can't load, as these, is a warning, and no reason to run nothing)
        $folder = $this->dir . '/ext';
        mkdir($folder);
        $library = static fn (string $name): string => Os::WINDOWS ? "php_{$name}.dll" : "{$name}.so";
        foreach (['mbstring', 'posix', 'soap', 'notloaded'] as $name) {
            file_put_contents($folder . '/' . $library($name), '');
        }
        file_put_contents($this->dir . '/command.php', '<?php require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; \Lyn\Autoloader::register();'
            . ' $demo = new \Lyn\Dev\RemoteDemo(seconds: 1.2, memoryMb: 32); echo json_encode([(new ReflectionMethod($demo, "extensionFiles"))->invoke(null), (new ReflectionMethod($demo, "command"))->invoke($demo, $argv[1]),'
            . ' \Lyn\Dev\RemoteDemo::classLeft(true), array_values(array_filter(get_loaded_extensions()))]);');
        // (the options are PHP's own: before the script, also when the coverage report's phpdbg runs it)
        $options = ' -n -d extension_dir=' . escapeshellarg($folder) . ' ';
        $php = Assert::phpCommand();
        $php = str_contains($php, ' -qrr ') ? str_replace(' -qrr ', $options . '-qrr ', $php) : $php . $options;
        $said = (string) shell_exec($php . ' ' . escapeshellarg($this->dir . '/command.php') . ' ' . escapeshellarg($this->dir) . ' 2>' . Os::NOTHING);
        [$files, $command, $left, $loaded] = json_decode(substr($said, (int) strpos($said, '[')), true);
        $expected = array_map(static fn (string $name): string => realpath($folder) . '/' . $library($name), array_values(array_intersect(['mbstring', 'posix'], $loaded)));
        Assert::same($expected, $files, 'those that are loaded and that a render uses');
        foreach ($files as $file) {
            Assert::true(in_array("extension={$file}", $command, true), $file);
        }
        foreach (['-n', "open_basedir={$this->dir}", 'memory_limit=32M', 'max_execution_time=2', 'allow_url_fopen=0', 'ffi.enable=0'] as $part) {
            Assert::true(in_array($part, $command, true), $part . ' in ' . implode(' ', $command));
        }
        $connects = array_values(array_intersect(['soap', 'mysqli', 'snmp', 'pdo_mysql', 'pdo_pgsql', 'pdo_dblib', 'PDO_ODBC', 'PDO_Firebird', 'pdo_sqlsrv', 'pdo_oci', 'pdo_sqlite'], $loaded));
        Assert::same($connects === [] ? null : "the extension {$connects[0]}, whose classes reach beyond it", $left);
    }

    private function aProcessThatDoesNotStart(): void
    {
        // A program that answers something else than PHP would, and none at all
        foreach ([Os::WINDOWS ? ['where', '/?'] : ['echo', 'no JSON'], [$this->dir . '/not-there']] as $program) {
            $why = '';
            try {
                @$this->inside('ask', $program);
            } catch (\RuntimeException $e) {
                $why = $e->getMessage();
            }
            Assert::contains("The demo's process didn't start: ", $why, $program[0]);
        }
        // Its folder is gone
        $why = '';
        try {
            @$this->inside('run', $this->dir . '/gone');
        } catch (\RuntimeException $e) {
            $why = $e->getMessage();
        }
        Assert::true(str_starts_with($why, "The demo's process didn't start") || str_starts_with($why, "The demo doesn't work"), $why);
        Assert::notContains($this->dir, $why);
    }

    /** The code that runs in the demo's process, run as a program of ours so that the coverage report sees it */
    private function theChildsSide(): void
    {
        $child = $this->dir . '/child';
        mkdir($child);
        file_put_contents($child . '/demo.json', '{"title":"T <1>"}');
        file_put_contents($this->dir . '/child.php', '<?php require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; \Lyn\Autoloader::register(); $code = \Lyn\Dev\RemoteDemo::child($argv[1], $argv[2] ?? \'\'); echo "\nCODE ", $code;');
        $run = fn (string $by = ''): string => (string) shell_exec(Assert::phpCommand() . ' ' . escapeshellarg($this->dir . '/child.php') . ' ' . escapeshellarg($child) . ' ' . $by . ' 2>&1');
        file_put_contents($child . '/demo.lyn', RemoteDemo::source(self::COMPONENT, self::DEMO));
        $html = $run();
        Assert::contains('<title>T &lt;1&gt;</title>', $html);
        Assert::contains('padding:16px', $html);
        Assert::contains("\nCODE 0", $html);
        file_put_contents($child . '/demo.lyn', RemoteDemo::source(self::COMPONENT, str_replace('return <main>', "throw new \\Exception('Stopped');\n return <main>", self::DEMO)));
        $failed = $run();
        Assert::contains("Stopped\n", $failed);
        Assert::contains("\nCODE 1", $failed);
        // By a PHP that could still do anything (nothing was taken from it here): it doesn't get to the demo
        $refused = $run('php');
        Assert::contains("This PHP can't keep a demo to itself: it has ", $refused);
        Assert::notContains('Stopped', $refused);
        Assert::contains("\nCODE 1", $refused);
    }
}

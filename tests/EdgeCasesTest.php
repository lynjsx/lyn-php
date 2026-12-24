<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Admin\AdminPanel;
use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Cli\AppScaffold;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Dev\Studio;
use Lyn\Http\App;
use Lyn\Http\Response;
use Lyn\Project;
use Lyn\Ui\RemoteRegistry;

require_once __DIR__ . '/SharedUiFixture.php';

/**
 * Studio, the Admin Console, the generators and lyn.json where things aren't as usual: folders with odd names, links,
 * Windows line ends, a port somebody has, two installs at once, production, sessions that are over.
 */
final class EdgeCasesTest
{
    public const CASES = [
        'aNewAppInAnyFolder', 'newWhereSomethingIs', 'thePortIsTaken', 'windowsLineEnds', 'aProjectBehindALink', 'foldersOutsideTheProject',
        'installsAtTheSameTime', 'aBigBundle', 'namesWithNulAndNewlines', 'inProduction', 'sessionsThatAreOver', 'gitHubIsDown',
    ];

    private string $dir = '';
    private string $ns = '';

    public function run(): void
    {
        foreach (self::CASES as $case) {
            $this->case($case);
        }
    }

    public function case(string $name): void
    {
        SharedUiFixture::clear();
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/lyn_edge_' . bin2hex(random_bytes(5));
        $this->ns = 'Ec' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        try {
            $this->$name();
        } finally {
            SharedUiFixture::clear();
            Os::remove($this->dir);
        }
    }

    /** @param array<string, string> $files */
    private function files(array $files, string $in = 'app'): string
    {
        foreach ($files + ['lyn.json' => (string) json_encode(['name' => 'Shop', 'sources' => ['ui' => $this->ns . '\Ui']])] as $path => $contents) {
            $file = "{$this->dir}/{$in}/{$path}";
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, $contents);
        }
        return "{$this->dir}/{$in}";
    }

    /** @return array<string, string> a page with a component and an endpoint */
    private function app(string $newline = "\n"): array
    {
        return array_map(static fn (string $text): string => str_replace("\n", $newline, $text), [
            'ui/pages/Index.lyn' => "<?php\n\nnamespace {$this->ns}\\Ui\\Pages;\n\nuse function {$this->ns}\\Ui\\Components\\Counter;\n\nfunction Index(): mixed\n{\n    \$text = 'one\ntwo';\n    return (\n        <main>\n            <Counter />\n            <p>{\$text}</p>\n        </main>\n    );\n}\n",
            'ui/components/Counter.lyn' => "<?php\n\nnamespace {$this->ns}\\Ui\\Components;\n\n/** Counts */\nfunction Counter(): mixed\n{\n    \$n = state(0);\n    return <button onClick={() => \$n++}>{\$n}</button>;\n}\n",
            'ui/api/Things.lyn' => "<?php\n\nnamespace {$this->ns}\\Ui\\Api;\n\nuse Lyn\\Admin;\nuse Lyn\\Route;\n\n/**\n * Every thing\n */\n#[Admin(group: 'Things', type: Admin::TABLE)]\n#[Route('/api/things')]\nfunction things(int \$page = 1): array\n{\n    return ['items' => [['id' => \$page]]];\n}\n",
        ]);
    }

    private function ask(App $app, string $action, ?array $body = null): Response
    {
        return $app->handle($body === null ? 'GET' : 'POST', Studio::PREFIX . '/api/' . $action, ['Host' => 'localhost', 'X-Lyn-Studio' => '1', 'Content-Type' => 'application/json'],
            $body === null ? '' : (string) json_encode((object) $body));
    }

    private function open(string $dir): App
    {
        return (new App(Project::fromConfigFile($dir . '/lyn.json')))->hot();
    }

    /** @return array{0: int, 1: string} the exit code, and what it printed */
    private static function lyn(string $in, string ...$args): array
    {
        [$out, $code] = Os::php([dirname(__DIR__) . '/bin/lyn', ...$args], in: $in);
        return [$code, rtrim($out)];
    }

    /** `lyn new` in a folder with spaces, quotes and other letters: the name is right everywhere, and the app runs. */
    private function aNewAppInAnyFolder(): void
    {
        // (a name on Windows can't have \" or \\)
        foreach (Os::WINDOWS ? ["Zoë's big shop ☕ & %PATH%", 'plain', '$HOME #1 (x86)', '東京'] : ["Zoë's \"big\" shop ☕", 'plain', '$HOME #1 \\n', '東京'] as $folder) {
            SharedUiFixture::clear();
            [$code, $said] = self::lyn($this->dir, 'new', $folder, '--minimal');
            Assert::same(0, $code, $said);
            $dir = $this->dir . '/' . $folder;
            // PHP keeps functions for the whole process: a namespace per app
            $ns = $this->ns . substr(md5($folder), 0, 6);
            foreach (self::tree($dir) as $file) {
                if (preg_match('/\.(lyn|json)$/', $file) === 1) {
                    file_put_contents($file, str_replace(['App\\Ui', 'App\\\\Ui'], [$ns . '\\Ui', $ns . '\\\\Ui'], (string) file_get_contents($file)));
                }
            }
            $project = Project::fromConfigFile($dir . '/lyn.json');
            Assert::same([], array_map(static fn (\Throwable $e): string => $e->getMessage(), $project->check()), $folder);
            Assert::true((string) $project->name() !== '', "{$folder}: it has a name");
            Env::load($dir . '/.env');
            Assert::same($project->name(), Env::get('APP_NAME'), "{$folder}: .env and lyn.json have the same name");
            $app = $this->open($dir);
            Assert::same(200, $app->handle('GET', '/', ['Host' => 'localhost'])->status, $folder);
            Assert::same($project->name() . ' Admin', json_decode($app->handle('GET', AdminPanel::PREFIX . '/api/schema', ['Host' => 'localhost', 'X-Lyn-Admin' => '1'])->body)->title);
        }
    }

    private function newWhereSomethingIs(): void
    {
        file_put_contents($this->dir . '/file', 'mine');
        mkdir($this->dir . '/full');
        file_put_contents($this->dir . '/full/notes.txt', 'mine');
        mkdir($this->dir . '/empty');
        mkdir($this->dir . '/repo/.git', 0777, true);
        file_put_contents($this->dir . '/repo/.gitignore', "node_modules\n");

        [$code, $said] = self::lyn($this->dir, 'new', 'full');
        Assert::same(1, $code);
        Assert::contains("Directory 'full' already exists and is not empty.", $said);
        Assert::same(['notes.txt'], array_values(array_diff(scandir($this->dir . '/full') ?: [], ['.', '..'])), 'nothing was added');
        [$code, $said] = self::lyn($this->dir, 'new', 'file');
        Assert::same([1, 'mine'], [$code, file_get_contents($this->dir . '/file')], $said);
        Assert::contains("'file' is a file", $said);
        Assert::notContains('Warning', $said);
        foreach (['empty', 'repo', 'deep/er/app'] as $dir) {
            [$code, $said] = self::lyn($this->dir, 'new', $dir, '--minimal');
            Assert::same([0, true], [$code, is_file("{$this->dir}/{$dir}/lyn.json")], $said);
        }
        Assert::contains("node_modules\n", (string) file_get_contents($this->dir . '/repo/.gitignore'));
        Assert::contains("\n.env\n", (string) file_get_contents($this->dir . '/repo/.gitignore'));
        [$code, $said] = self::lyn($this->dir, 'new', 'empty', '--minimal');
        Assert::same(1, $code, 'the second time it is not empty: ' . $said);
        Assert::throws(static fn (): array => AppScaffold::createApp('/', 'minimal'), 'Name a directory');
        $file = $this->dir . '/file';
        Assert::throws(static fn (): array => AppScaffold::createApp($file, 'minimal'), 'is a file, not a folder');
        Assert::same('mine', file_get_contents($file));
    }

    private function thePortIsTaken(): void
    {
        $dir = $this->files($this->app());
        $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        Assert::true($server !== false, (string) $message);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        foreach ([["--port={$port}"], ["--port={$port}", '--no-hot'], []] as $flags) {
            if ($flags === []) { // from lyn.json
                file_put_contents($dir . '/lyn.json', (string) json_encode(['sources' => ['ui' => $this->ns . '\Ui'], 'port' => $port]));
            }
            [$code, $said] = self::lyn($dir, 'serve', ...$flags);
            Assert::same(1, $code, $said);
            Assert::contains("Port {$port} is already in use on 127.0.0.1", $said);
            Assert::contains('--port=' . ($port + 1), $said);
            Assert::notContains('running at', $said, 'it does not say it runs');
        }
        $taken = new \ReflectionMethod(\Lyn\Cli\Application::class, 'portIsTaken');
        Assert::same(true, $taken->invoke(null, '127.0.0.1', (string) $port));
        fclose($server);
        foreach ([(string) $port, '0', '99999', 'http', '-1', ''] as $free) {
            Assert::same(false, $taken->invoke(null, '127.0.0.1', $free), "'{$free}' is not taken");
        }
    }

    /** Files saved on Windows: \r\n everywhere */
    private function windowsLineEnds(): void
    {
        $crlf = static fn (string $text): string => str_replace("\n", "\r\n", $text);
        $dir = $this->files($this->app("\r\n") + [
            'lyn.json' => $crlf("{\n  \"name\": \"Shop\",\n  \"sources\": {\"ui\": \"{$this->ns}\\\\Ui\"}\n}\n"),
            '.env' => $crlf("# settings\nAPP_NAME=\"Big shop\"\nAPI_TOKEN=abc123\n\nEMPTY=\n"),
            'database/migrations/2026_01_01_000001_things.php' => $crlf("<?php\nreturn new class {\n    public function up(): void { \\Lyn\\Db\\Db::statement('CREATE TABLE things (id INTEGER PRIMARY KEY, name TEXT)'); }\n    public function down(): void { \\Lyn\\Db\\Db::statement('DROP TABLE things'); }\n};\n"),
        ]);
        Env::load($dir . '/.env');
        Assert::same(['Big shop', 'abc123'], [Env::get('APP_NAME'), Env::get('API_TOKEN')], 'no \r in a value');
        Db::connect('sqlite::memory:');
        $app = $this->open($dir);
        Assert::same([], json_decode($this->ask($app, 'diagnostics')->body)->problems);
        $page = $app->handle('GET', '/', ['Host' => 'localhost']);
        Assert::same(200, $page->status);
        Assert::contains('<button', $page->body);

        $graph = json_decode($this->ask($app, 'graph')->body, true);
        $byName = array_column($graph['components'], null, 'name');
        Assert::same([7, 'page', 13], [$byName['Index']['line'], $byName['Index']['kind'], $byName['Index']['renders'][0]['line']], 'lines are counted once');
        Assert::same(['ok' => true, 'applied' => ['2026_01_01_000001_things.php']], array_slice(json_decode($this->ask($app, 'migrations/run', [])->body, true), 0, 2));
        Assert::same(200, $this->ask($app, 'ui/crud', ['model' => 'Thing'])->status);
        $bundle = json_decode($this->ask($app, 'ui/export', ['file' => 'ui/components/Counter.lyn'])->body, true)['bundle'];
        $bundle['name'] = 'Counter2';
        $bundle['source'] = str_replace('Counter', 'Counter2', $bundle['source']);
        Assert::same(200, $this->ask($app, 'ui/install', ['bundle' => (string) json_encode($bundle)])->status);
        Assert::same([], json_decode($this->ask($app, 'diagnostics')->body)->problems, 'what was written fits what was there');
        Assert::contains("namespace {$this->ns}\\Ui\\Components;", (string) file_get_contents($dir . '/ui/components/Counter2.lyn'));

        Db::reset(); // (a users table would ask for a sign-in)
        $items = json_decode($app->handle('GET', AdminPanel::PREFIX . '/api/schema', ['Host' => 'localhost', 'X-Lyn-Admin' => '1'])->body, true)['items'];
        Assert::same(['Every thing', 'ui/api/Things.lyn:13'], [$items[0]['description'], $items[0]['source']]);
    }

    /** The project's folder is a link, as with deployments and external disks: paths are still the project's. */
    private function aProjectBehindALink(): void
    {
        $real = $this->files($this->app(), 'really here');
        if (!Os::link($real, $this->dir . '/current')) {
            return;
        }
        Db::connect('sqlite::memory:');
        Db::statement('CREATE TABLE books (id INTEGER PRIMARY KEY, title TEXT)');
        $app = $this->open($this->dir . '/current');
        $catalog = json_decode($this->ask($app, 'ui/catalog')->body);
        Assert::same(['ui/api/Things.lyn', 'ui/components/Counter.lyn', 'ui/pages/Index.lyn'], $catalog->files);
        Assert::same('ui/components', $catalog->componentsDir);
        Assert::same('ui/components/Pagination.lyn', json_decode($this->ask($app, 'ui/add', ['name' => 'Pagination'])->body)->path);
        $crud = json_decode($this->ask($app, 'ui/crud', ['model' => 'Book'])->body);
        Assert::same(true, str_starts_with($crud->path ?? 'no path', 'ui/pages/'), json_encode($crud));
        Assert::same(200, $this->ask($app, 'ui/export', ['file' => 'ui/components/Counter.lyn'])->status);
        Assert::same([], json_decode($this->ask($app, 'diagnostics')->body)->problems);
        Assert::same(200, $app->handle('GET', '/', ['Host' => 'localhost'])->status);
        [$code, $said] = self::lyn($this->dir . '/current', 'make', 'components/Card');
        Assert::same([0, true], [$code, is_file($real . '/ui/components/Card.lyn')], $said);
    }

    /** Absolute paths, and ones with .., in lyn.json work: they are the developer's. A request's never leave the project. */
    private function foldersOutsideTheProject(): void
    {
        $shared = $this->dir . '/shared parts';
        mkdir($shared . '/migrations', 0777, true);
        mkdir($shared . '/Kit');
        file_put_contents($shared . '/Kit/Pill.lyn', "<?php\nnamespace {$this->ns}\\Kit;\nfunction Pill(): mixed { return <i>pill</i>; }\n");
        file_put_contents($shared . '/migrations/2026_01_01_000001_a.php', "<?php\nreturn new class {\n    public function up(): void { \\Lyn\\Db\\Db::statement('CREATE TABLE a (id INTEGER PRIMARY KEY)'); }\n    public function down(): void {}\n};\n");
        $dir = $this->files($this->app() + ['lyn.json' => (string) json_encode(['sources' => ['ui' => $this->ns . '\Ui', $shared . '/Kit' => $this->ns . '\Kit'],
            'migrations' => '../shared parts/migrations', 'components' => $shared . '/Kit', 'database' => $this->dir . '/data base.sqlite'])]);
        $app = $this->open($dir);
        Assert::same([], json_decode($this->ask($app, 'diagnostics')->body)->problems);
        Assert::same(['2026_01_01_000001_a.php'], json_decode($this->ask($app, 'migrations/run', [])->body)->applied);
        Assert::true(is_file($this->dir . '/data base.sqlite'), 'the database is where lyn.json says');
        Assert::same(200, $this->ask($app, 'ui/add', ['name' => 'Pagination'])->status);
        Assert::true(is_file($shared . '/Kit/Pagination.lyn'), 'and so are the components');
        file_put_contents($this->dir . '/secret.lyn', "<?php\nfunction Secret(): mixed { return <p>1</p>; }\n");
        foreach (['../secret.lyn', $this->dir . '/secret.lyn', 'ui/../../secret.lyn', '..\\secret.lyn', "ui/pages/Index.lyn\0../../secret.lyn"] as $file) {
            Assert::true(in_array($this->ask($app, 'ui/export', ['file' => $file])->status, [400, 404], true), $file);
        }
    }

    /** Two installs at once: neither loses the other's entry in the lock file, and one component is written once. */
    private function installsAtTheSameTime(): void
    {
        $dir = $this->files($this->app());
        file_put_contents($dir . '/install.php', '<?php require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . '; \Lyn\Autoloader::register();
            \Lyn\Ui\RemoteRegistry::setFetcher(static function (string $url): array {
                if (str_starts_with($url, "https://api.github.com/")) { return ["status" => 200, "body" => json_encode(["sha" => str_repeat("ab", 20)])]; }
                $name = basename($url, ".lyn");
                return ["status" => 200, "body" => "<?php\nnamespace X;\nfunction {$name}(): mixed { return <b>1</b>; }\n"];
            });
            $done = 0;
            while (!is_file(__DIR__ . "/go")) { usleep(1000); }
            foreach (explode(",", $argv[1]) as $name) {
                try { \Lyn\Ui\RemoteRegistry::installPinned("components/{$name}.lyn", __DIR__ . "/ui/components", $argv[2]); $done++; } catch (\RuntimeException $e) { if (!str_contains($e->getMessage(), "already exists")) { echo $e->getMessage(); } }
            }
            echo $done;');
        $runs = [];
        $names = [];
        for ($i = 0; $i < 4; $i++) {
            $mine = array_map(static fn (int $n): string => "Part{$i}x{$n}", range(1, 12));
            array_push($names, ...$mine);
            $process = proc_open([Assert::php(), $dir . '/install.php', implode(',', ['Same', ...$mine]), $this->ns . '\Ui\Components'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
            $runs[] = [$process, $pipes[1]];
        }
        usleep(200_000);
        touch($dir . '/go');
        $done = 0;
        foreach ($runs as [$process, $pipe]) {
            $said = (string) stream_get_contents($pipe);
            Assert::same([0, true], [proc_close($process), ctype_digit($said)], $said);
            $done += (int) $said;
        }
        Assert::same(4 * 12 + 1, $done, 'the one they all wanted was installed once');
        $lock = json_decode((string) file_get_contents($dir . '/' . RemoteRegistry::LOCK_FILE), true);
        $expected = array_map(static fn (string $name): string => "ui/components/{$name}.lyn", ['Same', ...$names]);
        sort($expected);
        Assert::same($expected, array_keys($lock['components'] ?? []), 'every install is in the lock file');
        Assert::same([], RemoteRegistry::verifyLock($dir . '/' . RemoteRegistry::LOCK_FILE));

        // A lock file that isn't one is left as it is
        foreach (['{"components": 5}', 'nonsense', '[]'] as $broken) {
            file_put_contents($dir . '/' . RemoteRegistry::LOCK_FILE, $broken);
            Assert::throws(static fn (): array => RemoteRegistry::verifyLock($dir . '/' . RemoteRegistry::LOCK_FILE), 'is not a Lyn UI lock file');
            Assert::same($broken, file_get_contents($dir . '/' . RemoteRegistry::LOCK_FILE));
        }
        $record = new \ReflectionMethod(RemoteRegistry::class, 'record');
        Assert::throws(static fn (): mixed => $record->invoke(null, $dir . '/none/lock.json', 'a', [], 'could not write it'), 'could not write it');
    }

    private function aBigBundle(): void
    {
        $app = $this->open($this->files($this->app()));
        foreach ([30_000 => 200, 1_000_000 => 500] as $times => $status) {
            $source = "<?php\nnamespace X;\nfunction Big{$times}(): mixed\n{\n    \$text = '" . str_repeat('é☕ ', $times) . "';\n    return <p>{strlen(\$text)}</p>;\n}\n";
            $answer = $this->ask($app, 'ui/install', ['bundle' => (string) json_encode(['schema' => 'lyn-ui/v1', 'name' => "Big{$times}", 'source' => $source])]);
            Assert::same($status, $answer->status, substr($answer->body, 0, 300));
        }
        Assert::contains('is larger than 200,000 bytes', json_decode($answer->body)->error, 'and the process still runs');
        // Markup and code take more memory than text. (tests/coverage.php notes every step in memory: gigabytes for these)
        [$long, $fields] = PHP_SAPI === 'phpdbg' ? [5_000, 1_000] : [195_000, 50_000];
        $lines = '';
        for ($n = 0; strlen($lines) < $long; $n++) {
            $lines .= "        <li class=\"row\" title={strtoupper('row {$n}')}>{\$items[{$n}]['name'] ?? 'none'} <b>{\$n + {$n}}</b></li>\n";
        }
        $source = "<?php\nnamespace X;\nfunction Rows(array \$items = [], int \$n = 0): mixed\n{\n    return <ul>\n{$lines}    </ul>;\n}\n";
        $answer = $this->ask($app, 'ui/install', ['bundle' => (string) json_encode(['schema' => 'lyn-ui/v1', 'name' => 'Rows', 'source' => $source])]);
        Assert::same(200, $answer->status, substr($answer->body, 0, 300));
        Assert::same(200, $this->ask($app, 'ui/catalog')->status);
        foreach (['ui/add' => 'name', 'ui/crud' => 'model', 'env/reveal' => 'key', 'cache/forget' => 'key'] as $action => $field) {
            $answer = $this->ask($app, $action, [$field => str_repeat('Long', 500_000)]);
            Assert::true(in_array($answer->status, [200, 404, 422, 500], true) && json_decode($answer->body) !== null, "{$action}: {$answer->status}");
        }
        $answer = $this->ask($app, 'ui/crud', ['model' => 'Book', 'fields' => str_repeat('Long', 500_000)]);
        Assert::same([500, 'A name is 2,000,000 characters long: 128 is the most'], [$answer->status, json_decode($answer->body)->error]);
        $answer = $this->ask($app, 'ui/crud', ['model' => 'Book', 'fields' => implode(',', array_map(static fn (int $i): string => "f{$i}:string", range(1, $fields)))]);
        Assert::same([500, 'A page for ' . number_format($fields) . ' fields: 200 is the most'], [$answer->status, json_decode($answer->body)->error]);
    }

    private function namesWithNulAndNewlines(): void
    {
        $dir = $this->files($this->app());
        Db::connect('sqlite::memory:');
        Db::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $app = $this->open($dir);
        $before = self::tree($dir);
        foreach (["Us\0er", "User\n", "User\r\nX", "\0", "User'; DROP TABLE users; --", '../User', '<b>User</b>', 'Üser', "User\u{202E}"] as $name) {
            foreach (['ui/add' => 'name', 'ui/export' => 'file', 'env/reveal' => 'key', 'ui/remote/install' => 'file'] as $action => $field) {
                $answer = $this->ask($app, $action, [$field => $name]);
                Assert::true($answer->status >= 400 && is_string(json_decode($answer->body)->error ?? null), "{$action} " . json_encode($name) . ": {$answer->status} {$answer->body}");
            }
            Assert::same(404, $this->ask($app, 'db/rows?table=' . rawurlencode($name))->status, (string) json_encode($name));
        }
        Assert::same($before, self::tree($dir), 'nothing was written');
        // The CRUD generator takes the words of a name, so it may make a page: one with a plain name, that works
        foreach (["Bo\0ok", "Shop\n", "Tea\r\nCup", "User'; DROP TABLE users; --", '../Path', '<b>Bold</b>', '\'; echo 1; //'] as $name) {
            $answer = json_decode($this->ask($app, 'ui/crud', ['model' => $name])->body);
            Assert::true(is_string($answer->error ?? null) || preg_match('/^ui\/pages\/[A-Z][A-Za-z0-9]*\.lyn$/D', $answer->path) === 1, json_encode($name) . ': ' . json_encode($answer));
        }
        Assert::same([], json_decode($this->ask($app, 'diagnostics')->body)->problems);
        Assert::same([true, []], [\Lyn\Db\Schema::hasTable('users'), array_values(array_filter(array_diff(self::tree($dir), $before), static fn (string $f): bool => !in_array(dirname($f), [$dir . '/ui/pages', $dir . '/database/migrations'], true)))]);
    }

    /** @return list<string> the project's files, without the compiled ones */
    private static function tree(string $dir): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS)) as $file) {
            if (!str_contains($file->getPathname(), '.lyn-cache')) {
                $out[] = $file->getPathname();
            }
        }
        sort($out);
        return $out;
    }

    /** APP_ENV=production: no Studio, no quick sign-in, no console without a rule, no details in errors. */
    private function inProduction(): void
    {
        $dir = $this->files($this->app() + ['ui/api/Fails.lyn' => "<?php\nnamespace {$this->ns}\\Ui\\Api;\nuse Lyn\\Admin;\n#[Admin(group: 'Things', type: Admin::ACTION)]\nfunction fails(): array { throw new \\RuntimeException('the password is hunter2'); }\n"]);
        Env::set('APP_ENV', 'production');
        Db::connect('sqlite::memory:');
        Db::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, role TEXT, password TEXT)');
        Db::table('users')->insert(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com', 'role' => 'admin', 'password' => Auth::hash('s3cret-pass')]);
        $project = Project::fromConfigFile($dir . '/lyn.json');
        Assert::throws(static fn (): App => (new App($project))->hot(), 'APP_ENV is production');
        Assert::throws(static fn (): App => (new App($project))->studio(), 'production');
        Env::set('APP_ENV', 'prodution');
        Assert::throws(static fn (): App => (new App($project))->studio(), 'APP_ENV=prodution counts as production');
        Env::set('APP_ENV', 'production');
        Assert::throws(static fn (): App => (new App($project))->admin(), 'production');

        Auth::defineGate('admin', static fn (mixed $user): bool => ($user['role'] ?? null) === 'admin');
        $app = (new App($project))->admin(ability: 'admin');
        foreach (['', '/api/overview', '/api/db/query', '/api/env/reveal', '/api/ui/remote/demo'] as $path) {
            foreach (['GET', 'POST'] as $method) {
                $answer = $app->handle($method, Studio::PREFIX . $path, ['Host' => 'localhost', 'X-Lyn-Studio' => '1', 'Sec-Fetch-Site' => 'same-origin']);
                Assert::true($answer->status === 404 || ($method === 'POST' && $answer->status === 405), "{$method} {$path}: there is no Studio ({$answer->status})");
                Assert::notContains('Studio', $answer->body);
            }
        }
        $call = fn (string $method, string $action, array $body = []): Response => $app->handle($method, AdminPanel::PREFIX . '/api/' . $action, ['Host' => 'localhost', 'X-Lyn-Admin' => '1', 'Content-Type' => 'application/json'], $method === 'GET' ? '' : (string) json_encode((object) $body));
        Assert::same([401, 403, 401], [$call('GET', 'schema')->status, $call('POST', 'dev-login', ['id' => 1])->status, $call('POST', 'invoke', ['id' => 'x'])->status]);
        Assert::contains('"devAccounts":[]', $app->handle('GET', AdminPanel::PREFIX . '/login', ['Host' => 'localhost'])->body);
        Assert::same(200, $call('POST', 'login', ['email' => 'ada@example.com', 'password' => 's3cret-pass'])->status);
        Assert::same(200, $call('GET', 'schema')->status);
        $log = ini_set('error_log', $this->dir . '/errors.log');
        try {
            $failed = $call('POST', 'invoke', ['id' => 'admin_rpc:' . $this->ns . '\Ui\Api\fails']);
        } finally {
            ini_set('error_log', (string) $log);
        }
        Assert::contains('hunter2', (string) file_get_contents($this->dir . '/errors.log'), 'the log has the details');
        Assert::same([500, 'Internal Server Error'], [$failed->status, json_decode($failed->body)->error]);
        Assert::notContains('hunter2', $failed->body);
    }

    /** A session that ended, was changed or is another app's doesn't open the console. */
    private function sessionsThatAreOver(): void
    {
        $dir = $this->files($this->app());
        Db::connect('sqlite::memory:');
        Db::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, role TEXT, password TEXT)');
        Db::table('users')->insert(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com', 'role' => 'admin', 'password' => Auth::hash('s3cret-pass')]);
        $gate = static fn () => Auth::defineGate('admin', static fn (mixed $user): bool => ($user['role'] ?? null) === 'admin');
        $gate();
        $app = (new App(Project::fromConfigFile($dir . '/lyn.json')))->admin(ability: 'admin');
        $status = static fn (): int => $app->handle('GET', AdminPanel::PREFIX . '/api/schema', ['Host' => 'localhost', 'X-Lyn-Admin' => '1'])->status;
        $signIn = static fn (): int => $app->handle('POST', AdminPanel::PREFIX . '/api/login', ['Host' => 'localhost', 'X-Lyn-Admin' => '1', 'Content-Type' => 'application/json'], '{"email":"ada@example.com","password":"s3cret-pass"}')->status;
        [$user, $mark] = array_map(static fn (string $name): string => (string) (new \ReflectionClassConstant(AdminPanel::class, $name))->getValue(), ['SESSION_KEY', 'MARK_KEY']);
        Assert::same([401, 200, 200], [$status(), $signIn(), $status()]);

        Session::reset(); // it expired: the cookie names a session that is gone
        Auth::clearCache();
        Assert::same(401, $status(), 'expired');

        foreach (['', 'x', 'quick:', str_repeat('a', 32), "\0"] as $forged) {
            Session::reset();
            Auth::reset();
            $gate();
            Session::put($user, ['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com', 'role' => 'admin']);
            Session::put($mark, $forged);
            Assert::same(401, $status(), 'a mark that is not of this account: ' . json_encode($forged));
            Assert::same(null, Session::get($user), 'and it is signed out');
        }
        foreach (['admin', 1, true, null, ['id' => 999, 'role' => 'admin'], []] as $junk) {
            Session::reset();
            Auth::reset();
            $gate();
            Session::put($user, $junk);
            Session::put($mark, 'x');
            Assert::same(401, $status(), 'a session with ' . json_encode($junk));
        }
    }

    private function gitHubIsDown(): void
    {
        $app = $this->open($this->files($this->app()));
        $before = self::tree($this->dir);
        foreach ([
            'unreachable' => static fn (string $url): array => throw new \RuntimeException('Could not reach GitHub: timed out'),
            'nothing came' => static fn (string $url): array => ['status' => 0, 'body' => ''],
            'rate limited' => static fn (string $url): array => ['status' => 429, 'body' => '{"message":"API rate limit exceeded"}'],
            'an outage' => static fn (string $url): array => ['status' => 503, 'body' => '<html>Unicorn!</html>'],
            'junk' => static fn (string $url): array => ['status' => 200, 'body' => "\xFF\xFE<html>"],
            'the wrong shape' => static fn (string $url): array => ['status' => 200, 'body' => '{"sha":["x"],"components":{"a":5},"tree":"no"}'],
            'a commit, then junk' => static fn (string $url): array => str_contains($url, 'api.github.com') ? ['status' => 200, 'body' => json_encode(['sha' => str_repeat('a', 40), 'tree' => 7])] : ['status' => 200, 'body' => "\xFF"],
        ] as $what => $fetcher) {
            RemoteRegistry::setFetcher($fetcher);
            foreach (['ui/remote?refresh=1', 'ui/remote/preview?file=components/A.lyn'] as $action) {
                $answer = $this->ask($app, $action);
                $decoded = json_decode($answer->body);
                Assert::true($decoded instanceof \stdClass && ($answer->status === 200 || is_string($decoded->error ?? null)), "{$what}, {$action}: {$answer->status} {$answer->body}");
            }
            $answer = $this->ask($app, 'ui/remote/install', ['file' => 'components/A.lyn']);
            Assert::true($answer->status >= 400 && is_string(json_decode($answer->body)->error ?? null), "{$what}: nothing to install, and why");
        }
        Assert::same($before, self::tree($this->dir), 'nothing was written');
        // The rest of Studio doesn't need it
        Assert::same([200, 200], [$this->ask($app, 'ui/catalog')->status, $this->ask($app, 'overview')->status]);
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Http\App;
use Lyn\Lyn;
use Lyn\Permissions;
use Lyn\Project;

/** With Db::register() the database is opened by the first query: a page that asks nothing of it must not open it */
final class PageWithoutDatabaseTest
{
    private string $dir;

    public function run(): void
    {
        $this->dir = \Lyn\Runtime\Path::real(sys_get_temp_dir()) . '/lyn_nodb_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/ui/Pages', 0777, true);
        try {
            $this->pages();
            $this->production();
            $this->newApps();
        } finally {
            Db::reset();
            Auth::reset();
            Permissions::reset();
            Os::remove($this->dir);
        }
    }

    private function pages(): void
    {
        $ns = 'NoDb' . bin2hex(random_bytes(4));
        $files = [
            'Plain' => 'return <p>Plain</p>;',
            'Counter' => '$n = state(0); return <button onClick={fn() => $n++}>{$n}</button>;',
            'Gated' => '$n = state(0); return <div><button onClick={fn() => $n++}>{$n}</button>{$n > 0 ? <b permission="tasks.edit">Edit</b> : null}</div>;',
            'Asks' => '$n = state(0); return <button onClick={fn() => $n++}>{$n > 0 && isAllowed("tasks.edit") ? "may" : "may not"}</button>;',
            'OnServer' => 'return <p>{isAllowed("tasks.edit") ? "may" : "may not"}</p>;',
        ];
        foreach ($files as $name => $body) {
            file_put_contents("{$this->dir}/ui/Pages/{$name}.lyn", "<?php\nnamespace {$ns}\\Pages;\nuse Lyn\\Route;\n#[Route('/" . strtolower($name) . "')]\nfunction {$name}() { {$body} }\n");
        }
        $app = new App(new Project([$this->dir . '/ui' => $ns], $this->dir . '/cache', $this->dir));
        $file = $this->dir . '/app.sqlite';
        $user = null;
        Auth::configure(currentUserResolver: static function () use (&$user): ?array {
            return $user;
        });
        $get = function (string $path) use ($app, $file): array {
            Db::reset();
            Db::register('sqlite:' . $file);
            Permissions::clearCache();
            $answer = $app->handle('GET', $path);
            preg_match('/<meta name="lyn-permissions" content="([^"]*)">/', $answer->body, $m);
            return [$answer->status, Db::isConnected(), isset($m[1]) ? html_entity_decode($m[1]) : null];
        };

        // Nobody has asked anything of the database: it isn't even made
        foreach (['/plain', '/counter', '/nowhere'] as $path) {
            Assert::same([$path === '/nowhere' ? 404 : 200, false, null], $get($path), $path);
        }
        Assert::same(false, is_file($file));

        // Without the tables of roles there is no list; the page looked for them
        Assert::same([200, true, null], $get('/gated'));

        // With them, only the pages that ask in the browser carry the list
        Db::reset();
        Db::register('sqlite:' . $file);
        $role = Permissions::createRole('Editor', permissions: ['tasks.edit']);
        Permissions::createUserGroup('Editors', roleIds: [(int) $role['id']], memberIds: ['7']);
        Assert::same([200, true, '[]'], $get('/gated'), 'a visitor may nothing');
        $user = ['id' => 7];
        foreach (['/gated', '/asks'] as $path) {
            Assert::same([200, true, '["tasks.edit"]'], $get($path), $path);
        }
        foreach (['/plain', '/counter'] as $path) {
            Assert::same([200, false, null], $get($path), "{$path}, with roles and somebody signed in");
        }
        Assert::same([200, true, null], $get('/onserver'), 'what the server alone asks stays on the server');

        // A list of the app's own needs no database, and is sent to the same pages
        Permissions::resolveUsing(static fn (): array => ['reports.view']);
        Assert::same([200, false, '["reports.view"]'], $get('/asks'));
        Assert::same([200, false, null], $get('/counter'));
        Permissions::reset();

        // A page rendered without App
        foreach (['Counter' => [false, false], 'Asks' => [true, true]] as $name => $expected) {
            Db::reset();
            Db::register('sqlite:' . $file);
            $html = Lyn::renderPage(new Project([$this->dir . '/ui' => $ns], $this->dir . '/cache', $this->dir), "{$ns}\\Pages\\{$name}");
            Assert::same($expected, [str_contains($html, 'name="lyn-permissions"'), Db::isConnected()], $name);
        }
        Db::reset();
        Db::register('sqlite:' . $file);
        $html = Lyn::renderPage(new Project([$this->dir . '/ui' => $ns], $this->dir . '/cache', $this->dir), "{$ns}\\Pages\\Counter", compiledBundlePath: '/app.js');
        Assert::contains('name="lyn-permissions"', $html, 'a bundle may hold components that ask');
    }

    /** After `lyn cache`, a request reads the manifest once, looks at no folder and builds no table of the project's symbols */
    private function production(): void
    {
        $dir = $this->dir . '/frozen';
        $ns = 'NoDisk' . bin2hex(random_bytes(4));
        mkdir($dir . '/ui/pages', 0777, true);
        foreach ([
            'Plain' => 'function Plain() { return <p>Plain</p>; }',
            'Adds' => 'function add_up(int $a, int $b): int { return $a + $b; } function Adds() { $n = state(0); return <button onClick={fn() => $n = add_up($n, 1)}>{$n}</button>; }',
            'Api' => "#[\\Lyn\\Route('/api/ping')]\nfunction api_ping(): array { return ['pong' => true]; }",
        ] as $name => $code) {
            file_put_contents("{$dir}/ui/pages/{$name}.lyn", "<?php\nnamespace {$ns}\\Pages;\n{$code}\n");
        }
        Assert::same([], (new Project([$dir . '/ui' => $ns], $dir . '/cache', $dir))->freeze());
        $app = new App($project = new Project([$dir . '/ui' => $ns], $dir . '/cache', $dir));
        Db::reset();
        Db::register('sqlite:' . $dir . '/app.sqlite');
        $json = ['content-type' => 'application/json', 'x-lyn-rpc' => '1'];
        $requests = [
            'a page' => ['GET', '/plain', [], '', '<p>Plain</p>'],
            'an interactive page' => ['GET', '/adds', [], '', 'data-pe-id'],
            'an endpoint' => ['GET', '/api/ping', [], '', '{"pong":true}'],
            'a server function' => ['POST', '/_lyn/rpc', $json, (string) json_encode(['fn' => "{$ns}\\Pages\\add_up", 'args' => [1, 2]]), '"result":3'],
        ];
        $table = new \ReflectionProperty(Project::class, 'table');
        foreach ([1, 2] as $time) { // the first time, PHP loads the framework's classes and the page's own file
            foreach ($requests as $what => [$method, $path, $headers, $body, $expected]) {
                $answer = null;
                $asked = FilesAsked::during($dir, static function () use (&$answer, $app, $method, $path, $headers, $body): void {
                    $answer = $app->handle($method, $path, $headers, $body);
                });
                Assert::contains($expected, $answer->body, $what);
                Assert::same(null, $table->getValue($project), "{$what} needs no table of symbols");
                Assert::same([false, PHP_SESSION_NONE], [Db::isConnected(), session_status()], $what);
                if ($time === 2) {
                    Assert::same(['include /cache/manifest.php'], $asked, $what);
                }
            }
        }

        // A worker goes on with what the next `lyn cache` wrote
        file_put_contents("{$dir}/ui/pages/Later.lyn", "<?php\nnamespace {$ns}\\Pages;\nfunction Later() { return <p>Later</p>; }\n");
        Assert::same(404, $app->handle('GET', '/later')->status);
        Assert::same([], (new Project([$dir . '/ui' => $ns], $dir . '/cache', $dir))->freeze());
        Assert::same(200, $app->handle('GET', '/later')->status);
        Assert::same(["{$ns}\\Pages\\Later", "{$ns}\\Pages\\Later"], [$project->resolveComponentName('later'), $project->resolveComponentName(strtoupper("{$ns}\\pages\\later"))]);
        Assert::throws(static fn () => $project->requireSymbol("{$ns}\\Pages\\nobody"), 'No .lyn file in the project declares');
    }

    /** What `lyn new` writes opens the database when something asks, and migrates by itself only while developing */
    private function newApps(): void
    {
        foreach (['default', 'api'] as $preset) {
            $dir = "{$this->dir}/new-{$preset}";
            \Lyn\Cli\AppScaffold::createApp($dir, $preset);
            foreach (['production' => 'false false', 'local' => 'true true'] as $stage => $expected) {
                $code = 'require $argv[1]; \Lyn\Autoloader::register(); \Lyn\Http\App::fromConfig($argv[2] . "/lyn.json");'
                    . ' echo json_encode(\Lyn\Db\Db::isConnected()), " ", json_encode(is_file($argv[2] . "/database/app.sqlite"));';
                [$said] = Os::run([Assert::php(), '-r', $code, dirname(__DIR__) . '/src/Autoloader.php', $dir], ['APP_ENV' => $stage, 'LYN_ENV' => $stage]);
                Assert::same($expected, trim($said), "{$preset}, {$stage}");
            }
        }
    }
}

/** What PHP reads, lists or checks below a folder: a stand-in for the wrapper of plain files that writes it down */
final class FilesAsked
{
    /** @var resource|null */
    public $context;
    /** @var resource|false */
    private $handle = false;
    private static string $below = '';
    /** @var list<string> */
    private static array $asked = [];

    /** @return list<string> */
    public static function during(string $below, \Closure $work): array
    {
        [self::$below, self::$asked] = [$below, []];
        clearstatcache(true);
        self::watch(true);
        try {
            $work();
        } finally {
            self::watch(false);
        }
        return self::$asked;
    }

    private static function watch(bool $on): void
    {
        if ($on) {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        } else {
            stream_wrapper_restore('file');
        }
    }

    private static function real(string $what, string $path, \Closure $work): mixed
    {
        $path = \Lyn\Runtime\Path::slashes($path); // (PHP itself names files with backslashes on Windows)
        if (str_starts_with($path, self::$below)) {
            self::$asked[] = $what . ' ' . substr($path, strlen(self::$below));
        }
        self::watch(false);
        try {
            return $work();
        } finally {
            self::watch(true);
        }
    }

    public function stream_open(string $path, string $mode, int $options): bool
    {
        $this->handle = self::real(($options & 128) !== 0 ? 'include' : 'open', $path, static fn () => @fopen($path, $mode)); // (128: PHP is including it)
        return $this->handle !== false;
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->handle, $count);
    }

    public function stream_write(string $data): int
    {
        return (int) fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path): array|false
    {
        return self::real('stat', $path, static fn () => @stat($path));
    }

    public function dir_opendir(string $path): bool
    {
        $this->handle = self::real('list', $path, static fn () => @opendir($path));
        return $this->handle !== false;
    }

    public function dir_readdir(): string|false
    {
        return readdir($this->handle);
    }

    public function dir_closedir(): bool
    {
        closedir($this->handle);
        return true;
    }
}

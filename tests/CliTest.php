<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\Application;
use Lyn\Cli\Scaffold;
use Lyn\Dev\HmrBinary;
use Lyn\Runtime\Loader;

/**
 * The lyn command, run in this process (so coverage counts it): every command's output and exit code, what
 * each kind of target opens, and the dev server's command line. `lyn serve` runs a stand-in for the lyn-hmr
 * binary that records its arguments and the router, and `php -S` on a port it refuses at once, so no server
 * is left running.
 */
final class CliTest
{
    /** Pages, a layout, a 404 page, endpoints, an island calling a server function: what `list` shows. */
    private const SITE = [
        'lyn.json' => '{"sources": {"ui": "CliT\\\\Ui"}, "cache": "cache"}',
        'ui/Pages/Layout.lyn' => <<<'PHP'
            <?php
            namespace CliT\Ui\Pages;
            function Layout(mixed $children = null): mixed { return <main>{$children}</main>; }
            PHP,
        'ui/Pages/Index.lyn' => <<<'PHP'
            <?php
            namespace CliT\Ui\Pages;
            use function CliT\Ui\Counter;
            function Index(int $page = 1): mixed { return <div><h1>Page {$page}</h1><Counter /></div>; }
            PHP,
        'ui/Pages/NotFound.lyn' => <<<'PHP'
            <?php
            namespace CliT\Ui\Pages;
            function NotFound(): mixed { return <h1>Not found</h1>; }
            PHP,
        'ui/Pages/Blog/Post.lyn' => <<<'PHP'
            <?php
            namespace CliT\Ui\Pages\Blog;
            use Lyn\Route;
            #[Route('/blog/{slug}')]
            function Post(string $slug): mixed { return <h1>{$slug}</h1>; }
            PHP,
        'ui/Counter.lyn' => <<<'PHP'
            <?php
            namespace CliT\Ui;
            function save(int $n): int { return $n; }
            function Counter(int $start = 0, string $label = 'Count'): mixed
            {
                $n = state($start);
                return <button onClick={() => $n = save($n + 1)}>{$label}: {$n}</button>;
            }
            PHP,
        'ui/Api.lyn' => <<<'PHP'
            <?php
            namespace CliT\Ui;
            use Lyn\Route;
            #[Route('/api/items')]
            function items(int $limit = 10): array { return []; }
            #[Route('/api/items/{id}')]
            function item(int $id): array { return ['id' => $id]; }
            #[Route('/api/items/{id}', method: 'POST')]
            function renameItem(int $id, string $name): array { return ['id' => $id, 'name' => $name]; }
            #[Route('/api/ping', method: 'POST')]
            function ping(): array { return ['ok' => true]; }
            PHP,
    ];

    /** @var list<string> */
    private array $dirs = [];

    /** @var array<string, string|false> environment variables to put back */
    private array $env = [];

    public function run(): void
    {
        $cwd = (string) getcwd();
        foreach (['LYN_HMR_BIN', 'LYN_HMR_RELEASES'] as $name) {
            $this->env[$name] = getenv($name);
        }
        try {
            $this->testHelp();
            $this->testCompile();
            $this->testCheck();
            $this->testList();
            $this->testCacheAndClear();
            $this->testMake();
            $this->testScaffold();
            $this->testTargets();
            $this->testBuild();
            $this->testServe();
            $this->testHmr();
            $this->testSpaceSeparatedFlags();
        } finally {
            chdir($cwd);
            foreach ($this->env as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
            Loader::use(null);
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    private function testSpaceSeparatedFlags(): void
    {
        $m = new \ReflectionMethod(Application::class, 'parseArgs');
        $app = new Application();

        [$pos, $flags] = $m->invoke($app, ['examples/manual-app', '--port', '8989', '--host', '0.0.0.0', '--poll']);
        Assert::same(['examples/manual-app'], $pos, 'positional target preserved');
        Assert::same('8989', $flags['port'] ?? null, '--port 8989 parsed as value');
        Assert::same('0.0.0.0', $flags['host'] ?? null, '--host 0.0.0.0 parsed as value');
        Assert::same('1', $flags['poll'] ?? null, 'boolean flag --poll remains 1');

        // Boolean flag before positional arg must not swallow the positional arg
        [$pos2, $flags2] = $m->invoke($app, ['--minimal', 'my-app', '--preset', 'saas']);
        Assert::same(['my-app'], $pos2, 'boolean --minimal does not swallow positional arg');
        Assert::same('1', $flags2['minimal'] ?? null);
        Assert::same('saas', $flags2['preset'] ?? null);

        // = syntax still works identically
        [$pos3, $flags3] = $m->invoke($app, ['examples/coop', '--port=9090', '--host=127.0.0.1']);
        Assert::same(['examples/coop'], $pos3);
        Assert::same('9090', $flags3['port'] ?? null);
        Assert::same('127.0.0.1', $flags3['host'] ?? null);
    }

    private function testHelp(): void
    {
        [$code, $out, $err] = self::lyn();
        Assert::same(0, $code, 'no command shows the help');
        Assert::contains('Usage:', $out);
        Assert::contains('lyn check [target]', $out);
        Assert::same('', $err);
        Assert::same(self::lyn('help'), self::lyn('--help'));
        Assert::same(self::lyn('help'), self::lyn('-h'));

        [$code, $out, $err] = self::lyn('frobnicate');
        Assert::same(1, $code, 'an unknown command fails');
        Assert::same("Unknown command: frobnicate\n\n", $err);
        Assert::contains('Usage:', $out, 'and shows the help');
    }

    private function testCompile(): void
    {
        $dir = $this->tempDir();
        self::write($dir, [
            'counter.lyn' => <<<'PHP'
                <?php
                namespace CliC;
                function bump(int $n): int { return $n + 1; }
                function Clicker(): mixed { $n = state(0); return <button onClick={() => $n = bump($n)}>{$n}</button>; }
                PHP,
            'static.lyn' => "<?php\nfunction cliStaticHelper(): int { return 1; }\n",
            'broken.lyn' => "<?php\nfunction CliBroken(): mixed { return <div>; }\n",
        ]);

        Assert::same([1, '', "Usage: lyn compile <file.lyn> [--out-php=path] [--out-js=path]\n"], self::lyn('compile'));
        Assert::same([1, '', "File not found: {$dir}/nope.lyn\n"], self::lyn('compile', "{$dir}/nope.lyn"));

        [$code, $out] = self::lyn('compile', "{$dir}/counter.lyn");
        Assert::same(0, $code);
        Assert::contains("=== Components ===\nCliC\\Clicker\n", $out);
        Assert::contains("=== Server Functions (called from event handlers) ===\nCliC\\bump\n", $out);
        Assert::contains("=== Compiled PHP ===\n<?php", $out);
        Assert::contains('function Clicker(', $out);
        Assert::contains('=== Compiled JS ===', $out);
        Assert::contains('callServer', $out, 'the handler calls the server');
        Assert::contains('//# sourceURL=lyn:///counter.lyn.Clicker.js', $out, 'its debugging code is named after the file');
        Assert::notContains('<source>', $out);
        Assert::true(preg_match('#sourceMappingURL=data:application/json;charset=utf-8;base64,(\S+)#', $out, $m) === 1, $out);
        $map = json_decode((string) base64_decode($m[1]), true);
        Assert::same([\Lyn\Compiler\SourceMap::fileUrl((string) realpath("{$dir}/counter.lyn"))], $map['sources'], 'and its source map points at the file');

        [$code, $out] = self::lyn('compile', "{$dir}/static.lyn");
        Assert::same(0, $code);
        Assert::contains("=== Components ===\n(none)\n", $out);
        Assert::contains("=== Server Functions (called from event handlers) ===\n(none)\n", $out);
        Assert::contains("=== Compiled JS ===\n(static, zero JS)\n", $out);

        [$code, $out] = self::lyn('compile', "{$dir}/counter.lyn", "--out-php={$dir}/out.php", "--out-js={$dir}/out.js");
        Assert::same(0, $code);
        Assert::same("Wrote compiled PHP -> {$dir}/out.php\nWrote compiled JS  -> {$dir}/out.js\n", $out, 'only the files are written');
        Assert::contains('function Clicker(', (string) file_get_contents("{$dir}/out.php"));
        Assert::contains('Clicker', (string) file_get_contents("{$dir}/out.js"));
        [, $out] = self::lyn('compile', "{$dir}/counter.lyn", "--out-js={$dir}/only.js");
        Assert::same("Wrote compiled JS  -> {$dir}/only.js\n", $out);
        Assert::true(!is_file("{$dir}/only.php"));

        [$code, $out, $err] = self::lyn('compile', "{$dir}/broken.lyn");
        Assert::same(1, $code, 'a compile error fails');
        Assert::same('', $out);
        Assert::matches('#^\[lyn\] Compile error: .*broken\.lyn:2:\d+#', $err, 'with the file, line and column');

        // A file of a project compiles with the project, which sees its other files
        $site = $this->site();
        [$code, $out] = self::lyn('compile', "{$site}/ui/Pages/Index.lyn");
        Assert::same(0, $code);
        Assert::contains("=== Components ===\nCliT\\Ui\\Pages\\Index\n", $out);
    }

    private function testCheck(): void
    {
        $site = $this->site();
        [$code, $out, $err] = self::lyn('check', $site);
        Assert::same(0, $code);
        Assert::same('', $out);
        Assert::same("No problems in 6 files (5 components, 1 server function, 4 endpoints).\n", $err);

        [$code, $out, $err] = self::lyn('check', $site, '--format=json');
        Assert::same([0, "[]\n", ''], [$code, $out, $err], 'json: an empty list');

        $dir = $this->tempDir();
        self::write($dir, [
            'lyn.json' => '{"sources": ["ui"]}',
            'ui/Good.lyn' => "<?php\nfunction CliGood(): mixed { return <p>ok</p>; }\n",
            'ui/Bad.lyn' => "<?php\nfunction CliBad(): mixed { return <div>; }\n",
            'ui/Worse.lyn' => "<?php\nfunction CliWorse(): mixed { return <p>{\$x</p>; }\n",
        ]);
        [$code, $out, $err] = self::lyn('check', $dir);
        Assert::same(1, $code, 'problems fail the check (for CI)');
        Assert::matches('#^ui/Bad\.lyn:2:\d+: .+\nui/Worse\.lyn:2:\d+: .+\n$#', $out, 'each problem with file:line:column, relative to the project');
        Assert::same("2 problems in 2 files.\n", $err);

        [$code, $out] = self::lyn('check', $dir, '--format=github');
        Assert::same(1, $code);
        Assert::matches('#^::error file=ui/Bad\.lyn,line=2,col=\d+,title=Lyn::<div> is never closed.*\n::error file=ui/Worse\.lyn,line=2,#', $out, 'annotations for GitHub Actions');

        [$code, $out, $err] = self::lyn('check', $dir, '--format=json');
        Assert::same(1, $code);
        Assert::same('', $err);
        $json = json_decode($out, true);
        Assert::same(2, count($json));
        Assert::same(['ui/Bad.lyn', 2], [$json[0]['file'], $json[0]['line']]);
        Assert::true(is_int($json[0]['column']) && is_string($json[0]['message']) && $json[0]['message'] !== '');

        // One file outside any project: compiled on its own
        $single = $this->tempDir();
        self::write($single, [
            'one.lyn' => "<?php\nfunction CliOne(): mixed { return <p>one</p>; }\n",
            'two.lyn' => "<?php\nfunction CliTwo(): mixed { return <p>{\$x</p>; }\n",
        ]);
        Assert::same([0, '', "No problems in 1 file.\n"], self::lyn('check', "{$single}/one.lyn"));
        [$code, $out, $err] = self::lyn('check', "{$single}/two.lyn");
        Assert::same(1, $code);
        Assert::matches('#^' . preg_quote("{$single}/two.lyn", '#') . ':2:\d+: #', $out);
        Assert::same("1 problem in 1 file.\n", $err);
    }

    private function testList(): void
    {
        $site = $this->site();
        [$code, $out, $err] = self::lyn('list', $site);
        Assert::same(0, $code);
        Assert::same('', $err);
        Assert::same(<<<'TEXT'
            Pages (2, navigation: spa)
              /             CliT\Ui\Pages\Index  ?page  in CliT\Ui\Pages\Layout
              /blog/{slug}  CliT\Ui\Pages\Blog\Post  in CliT\Ui\Pages\Layout
              404           CliT\Ui\Pages\NotFound

            Endpoints (4)
              GET    /api/items       CliT\Ui\items()  ?limit
              POST   /api/ping        CliT\Ui\ping()
              GET    /api/items/{id}  CliT\Ui\item()
              POST   /api/items/{id}  CliT\Ui\renameItem()  {name}

            Components (5)
              CliT\Ui\Counter          island  ui/Counter.lyn:4  (start?, label?)
              CliT\Ui\Pages\Blog\Post  static  ui/Pages/Blog/Post.lyn:5  (slug)
              CliT\Ui\Pages\Index      static  ui/Pages/Index.lyn:4  (page?)
              CliT\Ui\Pages\Layout     static  ui/Pages/Layout.lyn:3  (children?)
              CliT\Ui\Pages\NotFound   static  ui/Pages/NotFound.lyn:3

            Server functions (1) - reachable from the browser by anyone who can load your pages
              CliT\Ui\save()  ui/Counter.lyn:3
                  called from ui/Counter.lyn:7

            TEXT, $out);

        [$code, $out] = self::lyn('list', $site, '--json');
        Assert::same(0, $code);
        $json = json_decode($out, true);
        Assert::same(['pages', 'endpoints', 'navigation', 'components', 'serverFunctions'], array_keys($json));
        Assert::same(['path' => '/', 'component' => 'CliT\Ui\Pages\Index', 'layouts' => ['CliT\Ui\Pages\Layout'], 'query' => ['page'], 'file' => 'ui/Pages/Index.lyn'], $json['pages'][0]);
        Assert::same(['method' => 'POST', 'path' => '/api/items/{id}', 'function' => 'CliT\Ui\renameItem', 'body' => ['name'], 'file' => 'ui/Api.lyn'], $json['endpoints'][3]);
        Assert::same(['ui/Counter.lyn:7'], $json['serverFunctions']['CliT\Ui\save']['callers']);

        // No pages, endpoints or server functions; a broken file is pointed out
        $dir = $this->tempDir();
        self::write($dir, [
            'lyn.json' => '{"sources": ["ui"]}',
            'ui/Plain.lyn' => "<?php\nfunction CliPlain(): mixed { return <p>plain</p>; }\n",
            'ui/Bad.lyn' => "<?php\nfunction CliListBad(): mixed { return <div>; }\n",
        ]);
        [$code, $out, $err] = self::lyn('list', $dir);
        Assert::same(0, $code);
        Assert::true(str_starts_with($out, "Components (1)\n  CliPlain    static  ui/Plain.lyn:2\n"), $out);
        Assert::contains("Server functions (0) - reachable from the browser by anyone who can load your pages\n  (none)\n", $out);
        Assert::same("\n1 file(s) have problems; run `lyn check` to see them.\n", $err);
    }

    private function testCacheAndClear(): void
    {
        $site = $this->site();
        [$code, $out, $err] = self::lyn('cache', $site);
        Assert::same(0, $code, $err);
        Assert::same("Compiled 6 files into {$site}/cache (frozen: sources are no longer checked for changes; run `lyn clear` to undo).\n", $out);
        Assert::true(is_file("{$site}/cache/manifest.php"));
        Assert::true(\Lyn\Project::fromConfigFile("{$site}/lyn.json")->isFrozen(), 'the cache is frozen');

        Assert::same([0, "Cleared {$site}/cache.\n", ''], self::lyn('clear', $site));
        Assert::true(!is_file("{$site}/cache/manifest.php") && glob("{$site}/cache/compiled/*.php") === [], 'the cache is gone');

        $one = $this->tempDir();
        self::write($one, ['lyn.json' => '{"sources": ["ui"]}', 'ui/One.lyn' => "<?php\nfunction CliCacheOne(): mixed { return <p>1</p>; }\n"]);
        Assert::same(0, self::lyn('cache', $one)[0]);
        Assert::contains('Compiled 1 file into', self::lyn('cache', $one)[1]);

        $dir = $this->tempDir();
        self::write($dir, ['lyn.json' => '{"sources": ["ui"]}', 'ui/Bad.lyn' => "<?php\nfunction CliCacheBad(): mixed { return <div>; }\n"]);
        [$code, $out, $err] = self::lyn('cache', $dir);
        Assert::same(1, $code, 'a project with problems is not cached');
        Assert::same('', $out);
        Assert::matches('#^ui/Bad\.lyn:2:\d+: .+\nNot cached: fix the problems above first\.\n$#', $err);
        Assert::true(!\Lyn\Project::fromConfigFile("{$dir}/lyn.json")->isFrozen());
    }

    private function testMake(): void
    {
        Assert::same([1, '', "Usage: lyn make <Folder/ComponentName> [target] [--island]\n"], self::lyn('make'));

        $dir = $this->tempDir();
        self::write($dir, ['lyn.json' => '{"sources": {"ui": "CliM\\\\Ui", "more": "CliM\\\\More"}}']);
        mkdir("{$dir}/ui");
        mkdir("{$dir}/more");
        chdir($dir);

        // Into the first source directory, in the namespace its folder maps to
        Assert::same([0, "Created ui/Cart/LineItem.lyn\n", ''], self::lyn('make', 'Cart/LineItem', '--island'));
        $island = (string) file_get_contents("{$dir}/ui/Cart/LineItem.lyn");
        Assert::contains("namespace CliM\\Ui\\Cart;\n", $island);
        Assert::contains('function LineItem(int $initial = 0): mixed', $island);
        Assert::contains('<div class="line-item">', $island, 'a kebab-case class');
        Assert::contains('onClick={() => $count++}', $island, '--island: state and an event');

        Assert::same([0, "Created ui/Badge.lyn\n", ''], self::lyn('make', 'Badge', $dir));
        $static = (string) file_get_contents("{$dir}/ui/Badge.lyn");
        Assert::contains("namespace CliM\\Ui;\n", $static);
        Assert::contains('return <div class="badge">{$children}</div>;', $static);
        Assert::same([0, '', "No problems in 2 files (2 components, 0 server functions).\n"], self::lyn('check', $dir), 'what it creates compiles');

        [$code, , $err] = self::lyn('make', 'Badge', $dir);
        Assert::same(1, $code);
        Assert::same("[lyn] Error: {$dir}/ui/Badge.lyn already exists\n", $err);
        $loose = $this->tempDir();
        self::write($loose, ['Loose.lyn' => "<?php\nfunction CliMakeLoose(): mixed { return <p>x</p>; }\n"]);
        [$code, , $err] = self::lyn('make', 'Thing', "{$loose}/Loose.lyn");
        Assert::same(1, $code, 'make needs a project');
        Assert::contains('is a single file; this command works on a project', $err);
    }

    private function testScaffold(): void
    {
        $dir = $this->tempDir();
        Assert::throws(fn () => Scaffold::component(' / ', $dir, null, false), 'Give the component a name');
        Assert::throws(fn () => Scaffold::component('Cart/Line-Item', $dir, null, false), "'Line-Item' is not a valid name");
        Assert::throws(fn () => Scaffold::component('Cart/lineItem', $dir, null, false), 'Component names start with a capital letter: lineItem');

        // A directory without a namespace: folders still give one; backslashes work like slashes
        $path = Scaffold::component('Shop\\Cart\\Total', $dir . '/', null, false);
        Assert::same("{$dir}/Shop/Cart/Total.lyn", $path);
        Assert::true(str_starts_with((string) file_get_contents($path), "<?php\n\nnamespace Shop\\Cart;\n\nfunction Total("));
        $path = Scaffold::component('Total', $dir, null, false);
        Assert::true(str_starts_with((string) file_get_contents($path), "<?php\n\nfunction Total("), 'no namespace line');
        $path = Scaffold::component('Sub/Note', $dir, '\\CliS\\', false);
        Assert::contains("namespace CliS\\Sub;\n", (string) file_get_contents($path));

        // A file where the folder would go
        file_put_contents("{$dir}/Blocked", '');
        $warnings = [];
        set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            Assert::throws(fn () => Scaffold::component('Blocked/Thing', $dir, null, false), "Cannot create {$dir}/Blocked");
        } finally {
            restore_error_handler();
        }
        Assert::true($warnings !== [], 'mkdir() warned');
    }

    /** What a command can be pointed at. */
    private function testTargets(): void
    {
        $site = $this->site();
        $outside = $this->tempDir();
        self::write($outside, ['Solo.lyn' => "<?php\nfunction CliSolo(): mixed { return <p>solo</p>; }\n"]);

        chdir($outside);
        [$code, , $err] = self::lyn('list');
        Assert::same(1, $code, 'no target and no lyn.json here');
        Assert::same("[lyn] Error: No lyn.json found here or above. Pass a directory, a lyn.json or a .lyn file\n", $err);

        chdir($site . '/ui');
        Assert::same(0, self::lyn('list')[0], 'no target: the lyn.json here or above');
        Assert::contains('Pages (2', self::lyn('list')[1]);
        chdir($outside);
        Assert::same(self::lyn('list', $site), self::lyn('list', "{$site}/lyn.json"), 'a lyn.json');

        // A directory without lyn.json is a project of its own, cached in this user's own folder in the temp directory
        $cache = \Lyn\Runtime\PrivateDir::temp('cache') . '/' . substr(sha1($outside), 0, 12);
        $this->dirs[] = $cache;
        [$code, $out] = self::lyn('list', $outside);
        Assert::same(0, $code);
        Assert::contains('CliSolo     static  Solo.lyn:2', $out, 'paths relative to the current directory');
        Assert::true(is_dir($cache));

        [$code, , $err] = self::lyn('list', "{$outside}/missing");
        Assert::same([1, "[lyn] Error: Not found: {$outside}/missing\n"], [$code, $err]);
        [$code, , $err] = self::lyn('list', "{$outside}/Solo.lyn");
        Assert::same([1, "[lyn] Error: {$outside}/Solo.lyn is a single file; this command works on a project (a directory or lyn.json)\n"], [$code, $err]);

        // A .lyn file under a lyn.json that doesn't list its folder is a single file
        self::write($site, ['scratch/Loose.lyn' => "<?php\nfunction CliLoose(): mixed { return <p>loose</p>; }\n"]);
        Assert::same([0, '', "No problems in 1 file.\n"], self::lyn('check', "{$site}/scratch/Loose.lyn"));
        Assert::contains('is a single file', self::lyn('list', "{$site}/scratch/Loose.lyn")[2]);
        // ...and one in a listed folder belongs to the project
        Assert::same(0, self::lyn('list', "{$site}/ui/Counter.lyn")[0]);
        Assert::contains("No problems in 6 files", self::lyn('check', "{$site}/ui/Counter.lyn")[2], 'checks the whole project');
    }

    private function testBuild(): void
    {
        $dir = $this->tempDir();
        self::write($dir, [
            'lyn.json' => '{"sources": {"ui": "CliB\\\\Ui"}}',
            'ui/App.lyn' => <<<'PHP'
                <?php
                namespace CliB\Ui;
                function shout(string $s): string { return strtoupper($s); }
                function App(): mixed { $s = state('hi'); return <button onClick={() => $s = shout($s)}>{$s}</button>; }
                PHP,
        ]);
        [$code, $out, $err] = self::lyn('build', $dir, "--out={$dir}/dist", '--title=Cli Build');
        Assert::same(0, $code, $err);
        Assert::same("Built Lyn app into {$dir}/dist/:\n  HTML:    {$dir}/dist/index.html\n  JS:      {$dir}/dist/app.js\n  Runtime: {$dir}/dist/lyn.js\n", $out);
        Assert::contains('event handlers call server functions (CliB\Ui\shout())', $err);
        Assert::contains('routed to \Lyn\Lyn::serveRpc(your Lyn\Project)', $err);
        Assert::contains('<title>Cli Build</title>', (string) file_get_contents("{$dir}/dist/index.html"));
        Assert::contains('<button', (string) file_get_contents("{$dir}/dist/index.html"), 'the root component is found by its short name');

        self::write($dir, ['broken.lyn' => "<?php\nfunction CliBuildBroken(): mixed { return <div>; }\n"]);
        [$code, , $err] = self::lyn('build', "{$dir}/broken.lyn", "--out={$dir}/dist2");
        Assert::same(1, $code);
        Assert::contains('[lyn] Compile error: ', $err);
        Assert::contains('broken.lyn:2:', $err);
    }

    /**
     * `lyn serve`: a stand-in lyn-hmr records the command it is given and keeps the router; `php -S` itself
     * is started once, on a port it rejects before listening.
     */
    private function testServe(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return; // the stand-in binary is a shell script
        }
        $bin = $this->tempDir();
        $fake = "{$bin}/lyn-hmr";
        file_put_contents($fake, <<<'SH'
            #!/bin/sh
            if [ "$1" = "-version" ]; then echo "lyn-hmr v0.0.0-test (protocol 1)"; exit 0; fi
            printf '%s\n' "$@" > "$0.args"
            for a in "$@"; do last="$a"; done
            # Listens until `lyn serve` has seen that it does
            "$LYN_TEST_PHP" -r 'stream_socket_accept(stream_socket_server("tcp://$argv[1]"), 10);' "$2"
            cp "$last" "$0.router"
            # What PHP's built-in server logs behind it
            printf '[Sat Dec  5 17:15:11 2026] PHP 8.6.0 Development Server (http://127.0.0.1:63153) started\n' >&2
            printf '[Sat Dec  5 17:15:11 2026] 127.0.0.1:63156 Accepted\n[Sat Dec  5 17:15:11 2026] 127.0.0.1:63156 Closing\n' >&2
            printf '[Sat Dec  5 17:15:12 2026] [::1]:63157 [404]: GET /x.png - No such file or directory\n' >&2
            printf '[lyn] Compile error: something' >&2
            exit 3
            SH);
        chmod($fake, 0755);
        putenv("LYN_HMR_BIN={$fake}");
        putenv('LYN_TEST_PHP=' . Assert::php());
        $free = HmrBinary::freePort();
        $php = PHP_SAPI === 'phpdbg' ? PHP_BINDIR . '/php' : PHP_BINARY;

        try {
            // One file: its root component at /
            $dir = $this->tempDir();
            self::write($dir, ['app.lyn' => <<<'PHP'
                <?php
                namespace CliServe;
                function Home(string $who = 'world'): mixed { $n = state(0); return <main><h1>Hello {$who}</h1><button onClick={() => $n++}>{$n}</button></main>; }
                PHP]);
            chdir($dir);
            [$code, $out, $err] = self::lyn('serve', 'app.lyn', '--host=0.0.0.0', "--port={$free}", '--root=CliServe\Home', '--title=Served');
            Assert::same(3, $code, 'the exit code of lyn-hmr: ' . $err);
            Assert::same("[Sat Dec  5 17:15:12 2026] [404]: GET /x.png - No such file or directory\n[lyn] Compile error: something\n", $err, 'the server\'s log without its connections and ports');
            Assert::same("Lyn dev server running at http://0.0.0.0:{$free} (entry: app.lyn, root: <CliServe\\Home />, hot reloading: push)\nPress Ctrl+C to stop.\n", $out);
            $args = file("{$fake}.args", FILE_IGNORE_NEW_LINES);
            Assert::same(['-listen', "0.0.0.0:{$free}", '-upstream'], array_slice($args, 0, 3));
            Assert::matches('#^127\.0\.0\.1:\d+$#', $args[3], 'PHP listens on a free port behind it');
            Assert::same(['-quiet', '-code', "{$dir}/app.lyn"], array_slice($args, 4, 3), 'it watches the file');
            $server = array_slice($args, (int) array_search('--', $args, true) + 1);
            Assert::same([$php, '-S', $args[3]], array_slice($server, 0, 3), 'and starts php -S (the php CLI)');
            Assert::same(4, count($server), 'no document root');
            Assert::true(!is_file($server[3]), 'the router is removed when the server stops');

            // The router renders the root component
            $router = "{$fake}.router";
            Assert::contains('$hot = true;', (string) file_get_contents($router));
            $page = shell_exec('REQUEST_URI=/ ' . escapeshellarg(Assert::php()) . ' ' . escapeshellarg($router) . ' 2>&1');
            Assert::contains('<title>Served</title>', (string) $page);
            Assert::contains('<h1>Hello world</h1>', (string) $page);
            Assert::contains('<meta name="lyn-hmr" content="/_lyn/hmr">', (string) $page);
            Assert::contains('//# sourceURL=lyn:///app.lyn.Home.js', (string) $page, 'components\' code for debugging');
            $notFound = shell_exec('REQUEST_URI=/nope ' . escapeshellarg(Assert::php()) . ' ' . escapeshellarg($router) . ' 2>&1');
            Assert::same('Not Found', $notFound);

            // A project without pages: --root by its short name
            $widgets = $this->tempDir();
            self::write($widgets, [
                'lyn.json' => '{"sources": {"ui": "CliW\\\\Ui"}}',
                'ui/Widget.lyn' => "<?php\nnamespace CliW\\Ui;\nfunction Widget(): mixed { return <p>widget</p>; }\n",
            ]);
            [$code, $out] = self::lyn('serve', $widgets, '--root=Widget', "--port={$free}");
            Assert::same(3, $code);
            Assert::same("Lyn dev server running at http://127.0.0.1:{$free} (project {$widgets}/.lyn-cache, root: <CliW\\Ui\\Widget />, hot reloading: push)\nPress Ctrl+C to stop.\n", $out);
            Assert::contains("rootComponent: 'CliW\\\\Ui\\\\Widget'", (string) file_get_contents($router));
            Assert::contains('\Lyn\Project::fromConfigFile(' . var_export("{$widgets}/lyn.json", true) . ')', (string) file_get_contents($router));
            [$code, , $err] = self::lyn('serve', $widgets, '--root=Nope', "--port={$free}");
            Assert::same([1, "[lyn] Error: No component named Nope in the project\n"], [$code, $err]);

            // A project with pages and a public/ folder: the whole app, static files from public/
            $site = $this->site();
            mkdir("{$site}/public");
            chdir($site);
            [$code, $out] = self::lyn('serve', "--port={$free}");
            Assert::same(3, $code);
            Assert::same("Lyn dev server running at http://127.0.0.1:{$free} (2 pages, 4 endpoints, navigation: spa, static files from public, hot reloading: push)\nLyn Studio UI: http://127.0.0.1:{$free}/_lyn/studio\nLyn Admin UI:  http://127.0.0.1:{$free}/_lyn/admin\nPress Ctrl+C to stop.\n", $out);
            $args = file("{$fake}.args", FILE_IGNORE_NEW_LINES);
            Assert::contains("-css\n{$site}/public\n", implode("\n", $args) . "\n", 'it watches public/');
            $server = array_slice($args, (int) array_search('--', $args, true) + 1);
            Assert::same([$php, '-S', $args[3], '-t', "{$site}/public"], array_slice($server, 0, 5), 'php -S serves public/');
            $routerCode = (string) file_get_contents($router);
            Assert::contains('new \Lyn\Http\App(\Lyn\Project::fromConfigFile(', $routerCode);
            Assert::contains('$app->hot(' . var_export("{$site}/public", true) . ')', $routerCode);
            Assert::contains('\Lyn\Runtime\ComponentRegistry::debug();', $routerCode, 'components\' code for debugging');
            exec(escapeshellarg(Assert::php()) . ' -l ' . escapeshellarg($router), $lint, $rc);
            Assert::same(0, $rc, 'the router is valid PHP: ' . implode("\n", $lint));

            // One page and no endpoints, no public/: counted in the singular
            $one = $this->tempDir();
            self::write($one, [
                'lyn.json' => '{"sources": {"ui": "CliP\\\\Ui"}, "navigation": "ssr"}',
                'ui/Pages/Index.lyn' => "<?php\nnamespace CliP\\Ui\\Pages;\nfunction Index(): mixed { return <h1>home</h1>; }\n",
            ]);
            [, $out] = self::lyn('serve', "{$one}/lyn.json", "--port={$free}");
            Assert::contains('(1 page, navigation: ssr, hot reloading: push)', $out);
            Assert::contains("\$app->hot(NULL)", (string) file_get_contents($router));

            // No target and no lyn.json: the example app
            chdir(dirname(__DIR__));
            [, $out] = self::lyn('serve', "--port={$free}");
            Assert::contains('(entry: examples/app.lyn, root: <App />, hot reloading: push)', $out);

            // Without the binary, pages poll
            putenv('LYN_HMR_BIN=' . $bin . '/missing');
            chdir($site);
            [$code, $out] = self::lyn('serve', '--port=99999');
            Assert::same([1, ''], [$code, $out], 'php -S refuses the port: its exit code, and no word that it runs');
            [$out, $html] = self::served([], static fn (): string => (string) file_get_contents("http://127.0.0.1:{$free}/"), "--port={$free}");
            Assert::contains('//# sourceMappingURL=', $html, 'source maps');
            Assert::same("Lyn dev server running at http://127.0.0.1:{$free} (2 pages, 4 endpoints, navigation: spa, static files from public, hot reloading: polling)\n"
                . "Lyn Studio UI: http://127.0.0.1:{$free}/_lyn/studio\n"
                . "Lyn Admin UI:  http://127.0.0.1:{$free}/_lyn/admin\n"
                . "Run `lyn hmr install` to push changes to the browser the moment you save, instead of polling.\nPress Ctrl+C to stop.\n", $out);
            Assert::true(glob(sys_get_temp_dir() . '/lyn_dev_router_' . getmypid() . '.php') === [], 'the router is removed');
            // --poll and --no-hot don't look for the binary (it would be used if they did)
            putenv("LYN_HMR_BIN={$fake}");
            [$out] = self::served([$widgets, '--root=Widget'], null, '--poll', "--port={$free}");
            Assert::contains('hot reloading: polling)', $out);
            Assert::notContains('lyn hmr install', $out);
            [$out] = self::served([$widgets, '--root=Widget'], null, '--no-hot', "--port={$free}");
            Assert::contains("root: <CliW\\Ui\\Widget />)\n", $out, 'no hot reloading');

            // A port that is taken: an error, unless --reuse finds this project's own dev server there
            $taken = "[lyn] Error: 127.0.0.1:{$free} is already in use by another server: stop it, or choose another port with --port\n";
            putenv("LYN_HMR_BIN={$bin}/missing");
            self::served([$widgets, '--root=Widget'], static function () use ($widgets, $site, $free, $taken): void {
                $again = ["--port={$free}", '--root=Widget'];
                Assert::same([0, "Lyn dev server already running at http://127.0.0.1:{$free}\n", ''], self::lyn('serve', $widgets, '--reuse', ...$again));
                Assert::same([1, '', $taken], self::lyn('serve', $widgets, ...$again), 'without --reuse');
                Assert::same([1, '', $taken], self::lyn('serve', $site, '--reuse', "--port={$free}"), 'another project');
                $answer = (string) implode("\n", get_headers("http://127.0.0.1:{$free}" . \Lyn\Dev\DevServer::PATH) ?: []);
                Assert::matches('/^X-Lyn-Project: [0-9a-f]{16}$/m', $answer);
                Assert::notContains($widgets, $answer, 'not the path');
            }, "--port={$free}");
            [$out] = self::served([$site], static function () use ($site, $free): void {
                Assert::same(0, self::lyn('serve', $site, '--reuse', "--port={$free}")[0], 'a project with pages');
            }, '--reuse', "--port={$free}");
            Assert::contains('Lyn dev server running at', $out, 'a free port: --reuse starts the server');
            $other = stream_socket_server("tcp://127.0.0.1:{$free}");
            Assert::same([1, '', $taken], self::lyn('serve', $widgets, "--port={$free}", '--root=Widget'), 'another program');
            fclose($other);
        } finally {
            // HmrBinary::run() handles Ctrl+C and SIGTERM for the command it waits for: give them back
            if (function_exists('pcntl_signal')) {
                pcntl_signal(SIGINT, SIG_DFL);
                pcntl_signal(SIGTERM, SIG_DFL);
            }
        }
    }

    /**
     * Runs `lyn serve` in a process of its own, calls $during once it says that it runs, and stops it.
     *
     * @param list<string> $target
     * @return array{0: string, 1: mixed} what it printed, and what $during returned
     */
    private static function served(array $target, ?callable $during, string ...$flags): array
    {
        $process = proc_open([Assert::php(), dirname(__DIR__) . '/bin/lyn', 'serve', ...$target, ...$flags], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            $out = '';
            while (!str_contains($out, 'Press Ctrl+C') && ($line = fgets($pipes[1])) !== false) {
                $out .= $line;
            }
            Assert::contains('Press Ctrl+C', $out, 'it starts');
            return [$out, $during !== null ? $during() : null];
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    private function testHmr(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return; // the stand-in binaries are shell scripts
        }
        Assert::same([1, '', "Usage: lyn hmr [status] | lyn hmr install [--release=v1.0.0] [--to=dir]\n"], self::lyn('hmr', 'upgrade'));

        $bin = $this->tempDir();
        putenv("LYN_HMR_BIN={$bin}/missing");
        [$code, $out] = self::lyn('hmr');
        Assert::same(1, $code);
        Assert::same('No lyn-hmr binary for this machine (' . HmrBinary::fileName() . "): pages poll for changes.\nInstall it with `lyn hmr install`, or set LYN_HMR_BIN to its path.\n", $out);

        file_put_contents("{$bin}/other-machine", "#!/bin/sh\nexit 126\n");
        chmod("{$bin}/other-machine", 0755);
        putenv("LYN_HMR_BIN={$bin}/other-machine");
        Assert::same([1, "{$bin}/other-machine doesn't run on this machine. Run `lyn hmr install` for this machine's build.\n", ''], self::lyn('hmr', 'status'));

        // Installed from a mirror laid out like GitHub releases
        $binary = "#!/bin/sh\necho 'lyn-hmr v9.9.9 (protocol 1)'\n";
        $mirror = "{$bin}/mirror/latest/download";
        mkdir($mirror, 0777, true);
        file_put_contents("{$mirror}/lyn-hmr-linux-arm64", $binary);
        file_put_contents("{$mirror}/" . HmrBinary::CHECKSUMS, hash('sha256', $binary) . "  lyn-hmr-linux-arm64\n");
        $port = HmrBinary::freePort();
        $server = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", '-t', "{$bin}/mirror"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        putenv("LYN_HMR_RELEASES=http://127.0.0.1:{$port}");
        try {
            Assert::true(self::waitFor("127.0.0.1:{$port}"), 'the mirror starts');
            [$code, $out, $err] = self::lyn('hmr', 'install', "--to={$bin}/installed", '--os=linux', '--arch=arm64');
            Assert::same(0, $code, $err);
            Assert::same('Downloading lyn-hmr-linux-arm64 from ' . HmrBinary::RELEASES . " (latest)...\n"
                . "Installed {$bin}/installed/lyn-hmr-linux-arm64 (lyn-hmr v9.9.9 (protocol 1))\n`lyn serve` now pushes changes to the browser.\n", $out);
            [$code, $out, $err] = self::lyn('hmr', 'install', '--release=v1.0.0', "--to={$bin}/installed", '--os=linux', '--arch=arm64');
            Assert::same(1, $code, 'a release the mirror lacks');
            Assert::contains(' (v1.0.0)...', $out);
            Assert::contains('HTTP 404', $err);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        putenv("LYN_HMR_BIN={$bin}/installed/lyn-hmr-linux-arm64");
        Assert::same([0, "{$bin}/installed/lyn-hmr-linux-arm64\nlyn-hmr v9.9.9 (protocol 1)\n", ''], self::lyn('hmr'));
    }

    /**
     * Runs the lyn command in this process.
     *
     * @return array{0: int, 1: string, 2: string} exit code, standard output, standard error
     */
    private static function lyn(string ...$args): array
    {
        $stderr = StderrCapture::start();
        ob_start();
        try {
            $code = (new Application())->run(['lyn', ...$args]);
        } finally {
            $out = (string) ob_get_clean();
            $err = StderrCapture::stop($stderr);
        }
        return [$code, $out, $err];
    }

    /** A copy of SITE in a new directory (the tests change it). */
    private function site(): string
    {
        $dir = $this->tempDir();
        self::write($dir, self::SITE);
        return $dir;
    }

    private static function waitFor(string $address): bool
    {
        for ($i = 0; $i < 100; $i++) {
            $socket = @stream_socket_client("tcp://{$address}", $errno, $error, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return true;
            }
            usleep(50_000);
        }
        return false;
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_cli_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $dir = (string) realpath($dir);
        $this->dirs[] = $dir;
        return $dir;
    }

    /** @param array<string, string> $files */
    private static function write(string $dir, array $files): void
    {
        foreach ($files as $name => $content) {
            if (!is_dir(dirname("{$dir}/{$name}"))) {
                mkdir(dirname("{$dir}/{$name}"), 0777, true);
            }
            file_put_contents("{$dir}/{$name}", $content);
        }
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

/** Collects what is written to STDERR (the lyn command writes errors and summaries there) instead of printing it. */
final class StderrCapture extends \php_user_filter
{
    private static string $captured = '';

    /** @return resource the filter, for stop() */
    public static function start()
    {
        static $registered = false;
        if (!$registered) {
            stream_filter_register('lyn.tests.stderr', self::class);
            $registered = true;
        }
        self::$captured = '';
        return stream_filter_append(STDERR, 'lyn.tests.stderr', STREAM_FILTER_WRITE);
    }

    /** @param resource $filter */
    public static function stop($filter): string
    {
        stream_filter_remove($filter);
        return self::$captured;
    }

    /** @param resource $in @param resource $out */
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            self::$captured .= $bucket->data;
            $consumed += $bucket->datalen;
        }
        return PSFS_PASS_ON;
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\CompileError;
use Lyn\Http\App;
use Lyn\Integration\Islands;
use Lyn\Project;
use Lyn\Routing\PageRoute;
use Lyn\Routing\Pages;
use Lyn\Runtime\Loader;
use Lyn\Runtime\ServerRegistry;

/**
 * Pages and endpoints in the less traveled cases: development pages (hot reloading, broken files), pages
 * rendered with the runtime inlined, a 404 page that is itself not found, query values from frameworks,
 * page URLs whose defaults can't be read, and endpoints returning what JSON can't hold.
 */
final class RoutingCoverageTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $this->testDevelopmentPages();
            $this->testNotFoundPageThatIsNotFound();
            $this->testQueryValues();
            $this->testUrlsWhoseDefaultsCannotBeRead();
            $this->testLayoutFileWithoutLayout();
            $this->testRoutesOfAFrozenCache();
            $this->testEndpointResultThatIsNotJson();
            $this->testIslandsRuntimeFile();
        } finally {
            Loader::use(null);
            ServerRegistry::reset();
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    /** Hot reloading on, the runtime inlined, extra head HTML: what `lyn serve` and Laravel in development do. */
    private function testDevelopmentPages(): void
    {
        $dir = $this->dir([
            'ui/Pages/Index.lyn' => "<?php\nnamespace Rc\\Dev\\Pages;\nfunction Index(): mixed { \$n = state(0); return <button onClick={() => \$n++}>{\$n}</button>; }\n",
            'ui/Pages/Broken.lyn' => "<?php\nnamespace Rc\\Dev\\Pages;\nfunction Broken(): mixed { return <p>; }\n",
        ]);
        $islands = (new Islands(new Project(["{$dir}/ui"], "{$dir}/cache", $dir), '/rpc', null))->hmr('/_lyn/hmr');
        Assert::same('/_lyn/hmr', $islands->hmrUrl());
        $pages = new Pages($islands, 'fr', static fn (): string => '<meta name="csrf-token" content="t0k">');

        $home = $pages->handle('GET', '/');
        Assert::same(200, $home->status);
        Assert::contains('<html lang="fr">', $home->body);
        Assert::contains('<meta name="lyn-hmr" content="/_lyn/hmr">', $home->body);
        Assert::contains('<meta name="csrf-token" content="t0k">', $home->body, 'the head closure');
        Assert::contains("<script data-lyn-runtime>\n", $home->body, 'the runtime is inlined');
        Assert::contains("window.__lyn && window.__lyn.hot(\"/_lyn/hmr\");", $home->body);
        Assert::contains(Islands::runtimeSource('hmr'), $home->body, 'with its hot reloading part');

        try {
            $pages->handle('GET', '/broken');
            Assert::true(false, 'a page in a file that does not compile');
        } catch (CompileError $e) {
            Assert::same('ui/Pages/Broken.lyn:3:35: <p> is never closed; expected </p>', $e->getMessage(), 'not "not found": the reason the page is missing');
        }
    }

    /** A 404 page that calls Page::notFound() itself gets a plain 404. */
    private function testNotFoundPageThatIsNotFound(): void
    {
        $app = new App($this->project([
            'ui/Pages/NotFound.lyn' => "<?php\nnamespace Rc\\Nf\\Pages;\nuse Lyn\\Page;\nfunction NotFound(): mixed { Page::notFound(); return <p>never</p>; }\n",
            'ui/Pages/Index.lyn' => "<?php\nnamespace Rc\\Nf\\Pages;\nuse Lyn\\Page;\nfunction Index(): mixed { Page::notFound(); return <p>never</p>; }\n",
        ]));
        foreach (['/', '/nothing'] as $url) {
            $response = $app->handle('GET', $url);
            Assert::same([404, 'Not Found'], [$response->status, $response->body], $url);
        }
    }

    /**
     * Query values: parsed from the URI when not given, and given by frameworks in their own form (Laravel
     * turns ?page= into null).
     */
    private function testQueryValues(): void
    {
        $project = $this->project([
            'ui/Pages/List.lyn' => "<?php\nnamespace Rc\\Q\\Pages;\nfunction List_(): mixed { return <p>x</p>; }\n",
            'ui/Pages/Items.lyn' => "<?php\nnamespace Rc\\Q\\Pages;\nfunction Items(int \$page = 1, bool \$all = true): mixed { return <p>page {\$page} {\$all ? 'all' : 'some'}</p>; }\n",
        ]);
        $pages = new Pages(new Islands($project));
        Assert::contains('<p>page 3 some</p>', $pages->handle('GET', '/items?page=3&all=0')->body, 'the query is read from the URI');
        Assert::contains('<p>page 1 all</p>', $pages->handle('GET', '/items?page=', ['page' => null])->body, 'null falls back to the default');
        Assert::same(null, PageRoute::cast(2, 'int'), 'only strings and arrays come from a URL');
    }

    /** Page URLs leave out values equal to the defaults; when the defaults can't be read, values stay in. */
    private function testUrlsWhoseDefaultsCannotBeRead(): void
    {
        $project = $this->project([
            'ui/Pages/Broken.lyn' => "<?php\nnamespace Rc\\Def\\Pages;\nfunction Broken(int \$page = 1): mixed { return <Nope />; }\n",
            'ui/Pages/Constant.lyn' => "<?php\nnamespace Rc\\Def\\Pages;\nfunction Constant(int \$page = RC_DEF_NO_SUCH_CONSTANT): mixed { return <p>{\$page}</p>; }\n",
        ]);
        $routes = $project->routes();
        Assert::same('/broken?page=1', $routes->url('Rc\Def\Pages\Broken', ['page' => 1]), 'a page that does not compile');
        Assert::same('/constant?page=1', $routes->url('Rc\Def\Pages\Constant', ['page' => 1]), 'a default made of a missing constant');
    }

    /** In production the routes come from the cache that `lyn cache` wrote: they are those of the sources, in every part */
    private function testRoutesOfAFrozenCache(): void
    {
        $ns = "<?php\nnamespace Rc\\Frozen\\Pages;\n";
        $dir = $this->dir([
            'ui/Pages/Layout.lyn' => "{$ns}function Layout(mixed \$children = null): mixed { return <main>{\$children}</main>; }\n",
            'ui/Pages/NotFound.lyn' => "{$ns}function NotFound(): mixed { return <p>gone</p>; }\n",
            'ui/Pages/Index.lyn' => "{$ns}function Index(): mixed { return <p>home</p>; }\n",
            'ui/Pages/Post.lyn' => "{$ns}function Post(int \$id, string \$tab = 'text'): mixed { return <p>{\$id}{\$tab}</p>; }\n",
            'ui/api.lyn' => "<?php\nnamespace Rc\\Frozen;\nuse Lyn\\Route;\n#[Route('/api/items/{id}', method: 'POST')]\nfunction save(int \$id, string \$name = 'x'): array { return [\$id, \$name]; }\n#[Route('/api/items/new')]\nfunction blank(): array { return []; }\n",
        ]);
        $built = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        Assert::same([], $built->freeze());
        $frozen = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        Assert::true($frozen->isFrozen());
        // The sources aren't looked at any more
        file_put_contents("{$dir}/ui/Pages/Post.lyn", "{$ns}function Post(string \$slug): mixed { return <p>{\$slug}</p>; }\n");
        $routes = $frozen->routes();
        Assert::same($built->routes()->toCacheArray(), $routes->toCacheArray());
        Assert::same([2, 2], [count($routes->all()), count($routes->endpoints())]);
        Assert::same('/post/7?tab=notes', $routes->url('Rc\Frozen\Pages\Post', ['id' => 7, 'tab' => 'notes']));
        Assert::same(['Rc\Frozen\Pages\NotFound', ['Rc\Frozen\Pages\Layout']], [$routes->notFound(), $routes->notFoundLayouts()]);
        $app = new App($frozen);
        foreach ([['GET', '/', 200, '<main>'], ['GET', '/post/7', 200, '<p>7text</p>'], ['GET', '/post/x', 404, 'gone'], ['GET', '/api/items/new', 200, '[]'], ['POST', '/api/items/5', 200, '[5,"x"]']] as [$method, $path, $status, $text]) {
            $answer = $app->handle($method, $path, headers: $method === 'POST' ? ['content-type' => 'application/json'] : [], body: $method === 'POST' ? '{}' : '');
            Assert::same($status, $answer->status, "{$method} {$path}: " . substr($answer->body, 0, 200));
            Assert::contains($text, $answer->body);
        }
    }

    private function testLayoutFileWithoutLayout(): void
    {
        $project = $this->project([
            'ui/Pages/Layout.lyn' => "<?php\nnamespace Rc\\Lay\\Pages;\nfunction Shell(mixed \$children = null): mixed { return <main>{\$children}</main>; }\n",
            'ui/Pages/Index.lyn' => "<?php\nnamespace Rc\\Lay\\Pages;\nfunction Index(): mixed { return <p>home</p>; }\n",
        ]);
        Assert::same(
            ['ui/Pages/Layout.lyn:1:1: Layout.lyn in the pages folder must declare the component Layout'],
            array_map(static fn (CompileError $e): string => $e->getMessage(), $project->routes()->problems()),
        );
    }

    private function testEndpointResultThatIsNotJson(): void
    {
        $app = new App($this->project([
            'ui/api.lyn' => "<?php\nnamespace Rc\\Api;\nuse Lyn\\Route;\n#[Route('/api/ratio')]\nfunction ratio(): array { return ['r' => NAN, 'h' => fopen('php://memory', 'r')]; }\n#[Route('/api/nan')]\nfunction nan(): array { return ['r' => NAN, 'i' => -INF, 'f' => 0.5]; }\n",
        ]));
        $logged = [];
        ServerRegistry::configure(debug: true, logger: static function (\Throwable $e, string $fn) use (&$logged): void {
            $logged[] = $fn;
        });
        try {
            $response = $app->handle('GET', '/api/ratio');
            Assert::same(500, $response->status);
            Assert::same('{"error":"The return value of Rc\\\\Api\\\\ratio() can\'t be encoded as JSON: Type is not supported"}', $response->body);
            Assert::same('{"r":null,"i":null,"f":0.5}', $app->handle('GET', '/api/nan')->body, 'NAN and INF are null, as JSON.stringify writes them');
            Assert::same(['Rc\Api\ratio'], $logged, 'the error goes to the logger');
            ServerRegistry::configure(debug: false);
            Assert::same('{"error":"Internal Server Error"}', $app->handle('GET', '/api/ratio')->body, 'no details without debug');
        } finally {
            ServerRegistry::reset();
        }

        $plain = new App($this->project([
            'ui/Pages/Index.lyn' => "<?php\nnamespace Rc\\NoApi\\Pages;\nfunction Index(): mixed { return <p>home</p>; }\n",
        ]));
        Assert::same([], $plain->project()->routes()->matchEndpoints('/'), 'a project without endpoints');
    }

    private function testIslandsRuntimeFile(): void
    {
        Assert::true(is_file(Islands::runtimePath()), 'the runtime file exists');
        Assert::same(Islands::runtimeSource(), (string) file_get_contents(Islands::runtimePath()));
    }

    // ---------------------------------------------------------------------------------------------

    /** @param array<string, string> $files */
    private function project(array $files): Project
    {
        $dir = $this->dir($files);
        return new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
    }

    /** @param array<string, string> $files */
    private function dir(array $files): string
    {
        $dir = sys_get_temp_dir() . '/lyn_routecov_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $dir = (string) realpath($dir);
        $this->dirs[] = $dir;
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname("{$dir}/{$path}"))) {
                mkdir(dirname("{$dir}/{$path}"), 0777, true);
            }
            file_put_contents("{$dir}/{$path}", $contents);
        }
        return $dir;
    }

    private static function rmdir(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

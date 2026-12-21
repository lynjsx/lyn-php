<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\CompileError;
use Lyn\Http\App;
use Lyn\Project;
use Lyn\Runtime\Loader;

/**
 * Component-based routing: URLs from the pages folder and #[Route], layouts, the Page API, and navigation in
 * the browser (pages rendered by PHP, clicked through in Node).
 */
final class RoutingTest
{
    private const SITE = [
        'lyn.json' => '{"sources": {"ui": "Rt\\\\Ui"}, "cache": "cache"}',
        'ui/Pages/Layout.lyn' => <<<'PHP'
            <?php
            namespace Rt\Ui\Pages;

            use Lyn\Page;

            function Layout(mixed $children = null): mixed
            {
                Page::title('Site');
                Page::head('<link rel="stylesheet" href="/site.css">');
                $open = state(false);
                $cart = context('cart', []);
                return <div class="site">
                    <span class="cart">{count($cart)} in cart</span>
                    <nav><a href={Page::url('Index')}>Home</a> <a href="/blog">Blog</a> <a class="ext" href="https://elsewhere.test/">Out</a> <a class="hard" data-reload href="/about-us">About</a></nav>
                    <button class="menu" onClick={() => $open = !$open}>{$open ? 'menu open' : 'menu closed'}</button>
                    <main>{$children}</main>
                </div>;
            }
            PHP,
        'ui/Pages/Index.lyn' => <<<'PHP'
            <?php
            namespace Rt\Ui\Pages;
            use Lyn\Page;
            function Index(): mixed { Page::title('Home'); Page::head('<meta name="description" content="The home page">'); return <h1>Home</h1>; }
            PHP,
        'ui/Pages/AboutUs.lyn' => <<<'PHP'
            <?php
            namespace Rt\Ui\Pages;
            function AboutUs(): mixed { return <h1>About</h1>; }
            PHP,
        'ui/Pages/NotFound.lyn' => <<<'PHP'
            <?php
            namespace Rt\Ui\Pages;
            use Lyn\Page;
            function NotFound(): mixed { Page::title('Not found'); return <h1>Nothing at {Page::path()}</h1>; }
            PHP,
        'ui/Pages/Blog/Layout.lyn' => <<<'PHP'
            <?php
            namespace Rt\Ui\Pages\Blog;
            use Lyn\Page;
            function Layout(mixed $children = null): mixed { return <section class="blog"><a class="blog-home" href={Page::url('Index')}>All posts</a>{$children}</section>; }
            PHP,
        'ui/Pages/Blog/Index.lyn' => <<<'PHP'
            <?php
            namespace Rt\Ui\Pages\Blog;
            use Lyn\Page;
            function Index(int $page = 1): mixed
            {
                Page::title("Blog, page {$page}");
                Page::head('<meta name="description" content="Blog posts">');
                return <ul class="posts">{array_map(fn($s) => <li><a href={Page::url('Post', ['slug' => $s])}>{$s}</a></li>, ['hello', 'old', 'missing'])}</ul>;
            }
            PHP,
        'ui/Pages/Blog/Draft.lyn' => <<<'PHP'
            <?php
            namespace Rt\Ui\Pages\Blog;
            function DraftHelper(): mixed { return <p>never</p>; }
            function Draft(): mixed { return <h1>Draft</h1>; }
            PHP,
        'ui/Pages/Blog/Post.lyn' => <<<'PHP'
            <?php
            namespace Rt\Ui\Pages\Blog;
            use Lyn\Page;
            use Lyn\Route;

            #[Route('/blog/{slug}')]
            function Post(string $slug): mixed
            {
                if ($slug === 'missing') { Page::notFound(); }
                if ($slug === 'old') { Page::redirect(Page::url('Post', ['slug' => 'hello']), 301); }
                Page::title("Post: {$slug}");
                $likes = state(0);
                $cart = context('cart', []);
                return <article><h1>{$slug}</h1><button class="like" onClick={() => $likes++}>{$likes} likes</button>
                    <button class="add" onClick={() => $cart[] = $slug}>{in_array($slug, $cart) ? 'added' : 'add'}</button></article>;
            }
            PHP,
        'ui/Account/Profile.lyn' => <<<'PHP'
            <?php
            namespace Rt\Ui\Account;
            use Lyn\Route;
            #[Route('/u/{id}')]
            function Profile(int $id, bool $full = false, array $tabs = []): mixed { return <p class="profile">user {$id} {$full ? 'full' : 'short'} {count($tabs)}</p>; }
            PHP,
    ];

    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $app = new App($this->project(self::SITE));
            Assert::same([], self::messages($app->project()->check()), 'the site has no problems');
            $this->testRouteTable($app);
            $this->testRendering($app);
            $this->testProblems();
            $this->testCompileErrors();
            $this->testSsrMode();
            $this->testListAndNavigate($app);
            $this->testContext($app);
            $this->testBrowserNavigation($app);
        } finally {
            Loader::use(null);
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    private function testRouteTable(App $app): void
    {
        $routes = $app->project()->routes();
        $paths = [];
        foreach ($routes->all() as $route) {
            $paths[$route->path] = [$route->component, $route->layouts];
        }
        $root = 'Rt\Ui\Pages\Layout';
        $blog = 'Rt\Ui\Pages\Blog\Layout';
        Assert::same(['Rt\Ui\Pages\Index', [$root]], $paths['/']);
        Assert::same(['Rt\Ui\Pages\AboutUs', [$root]], $paths['/about-us'], 'file names become kebab-case segments');
        Assert::same(['Rt\Ui\Pages\Blog\Index', [$root, $blog]], $paths['/blog'], 'Index is its folder\'s URL; layouts nest');
        Assert::same(['Rt\Ui\Pages\Blog\Post', [$root, $blog]], $paths['/blog/{slug}'], '#[Route] replaces the URL; the folder still gives layouts');
        Assert::same(['Rt\Ui\Account\Profile', [$root]], $paths['/u/{id}'], 'a #[Route] page outside the pages folder gets the root layout');
        Assert::true(!isset($paths['/not-found']) && !isset($paths['/layout']), 'Layout and NotFound are not pages');
        Assert::same(5 + 1, count($paths), 'only components named like their file are pages');

        Assert::same('Rt\Ui\Pages\Blog\Draft', $routes->match('/blog/draft')[0]->component, 'a literal segment wins over a parameter');
        Assert::same(['slug' => 'hello world'], $routes->match('/blog/hello%20world')[1], 'segments are decoded');
        Assert::same(['id' => 7], $routes->match('/u/7')[1], 'typed: int');
        Assert::same(null, $routes->match('/u/seven'), 'a segment that is not an int does not match int $id');
        Assert::same(['id' => 7, 'full' => true, 'tabs' => ['a', 'b']], $routes->match('/u/7', ['full' => '1', 'tabs' => ['a', 'b'], 'other' => 'x'])[1], 'optional parameters from the query');
        Assert::same(['id' => 7], $routes->match('/u/7', ['full' => 'maybe'])[1], 'a malformed query value falls back to the default');

        Assert::same('/blog/hello%20world', $routes->url('Rt\Ui\Pages\Blog\Post', ['slug' => 'hello world']));
        Assert::same('/u/7?full=1&tabs%5B0%5D=a', $routes->url('Rt\Ui\Account\Profile', ['id' => 7, 'full' => true, 'tabs' => ['a']]));
        Assert::throws(fn () => $routes->url('Rt\Ui\Account\Profile', []), 'needs $id');
        Assert::throws(fn () => $routes->url('Rt\Ui\Account\Profile', ['id' => 1, 'nope' => 2]), 'has no parameter $nope');
        Assert::throws(fn () => $routes->url('Rt\Ui\Pages\Layout'), 'is not a page');
        Assert::same('/blog', $routes->url('Rt\Ui\Pages\Blog\Index', ['page' => 1]), 'a value equal to the default stays out of the URL');
        Assert::same('/blog?page=2', $routes->url('Rt\Ui\Pages\Blog\Index', ['page' => 2]));
    }

    private function testRendering(App $app): void
    {
        $home = $app->handle('GET', '/');
        Assert::same(200, $home->status);
        Assert::contains('<title>Home</title>', $home->body, 'the page\'s title wins over its layout\'s');
        Assert::contains('<meta name="lyn-navigation" content="spa">', $home->body);
        Assert::contains('<meta name="lyn-layouts" content="Rt\Ui\Pages\Layout">', $home->body);
        Assert::contains('<link rel="stylesheet" href="/site.css">', $home->body, 'Page::head()');
        Assert::contains('<lyn-slot data-pe-slot="Rt\Ui\Pages\Layout"><h1>Home</h1></lyn-slot>', $home->body, 'layout children are marked for swapping');
        Assert::contains('<body>' . "\n" . '<lyn-slot data-pe-slot="">', $home->body);
        Assert::contains('data-lyn-runtime', $home->body);

        $about = $app->handle('GET', '/about-us');
        Assert::contains('<title>Site</title>', $about->body, 'a layout\'s title is the default');

        $post = $app->handle('GET', '/blog/hello');
        Assert::contains('<title>Post: hello</title>', $post->body);
        Assert::contains('<a class="blog-home" href="/blog">', $post->body, "Page::url('Index') in Blog\\Layout means Blog\\Index, like PHP names");
        Assert::contains('<nav><a href="/">Home</a>', $post->body, "and in the root layout, the root Index");
        Assert::contains('<lyn-slot data-pe-slot="Rt\Ui\Pages\Blog\Layout"><article', $post->body);
        preg_match_all('/data-pe-id="(pe-[0-9a-f]{6}-\d+)"/', $post->body, $ids);
        Assert::same(2, count(array_unique($ids[1])), 'two islands: the layout\'s and the post\'s');
        preg_match('/data-pe-id="(pe-[0-9a-f]{6})-/', $app->handle('GET', '/blog/hello')->body, $again);
        Assert::true(!str_contains($post->body, $again[1] . '-'), 'island ids differ between renders, so swapped-in islands never collide');

        $missing = $app->handle('GET', '/blog/missing');
        Assert::same(404, $missing->status, 'Page::notFound()');
        Assert::contains('<h1>Nothing at /blog/missing</h1>', $missing->body);
        Assert::contains('<title>Not found</title>', $missing->body);

        $unknown = $app->handle('GET', '/no/such/page');
        Assert::same(404, $unknown->status);
        Assert::contains('class="site"', $unknown->body, 'the 404 page has the root layout');

        $old = $app->handle('GET', '/blog/old');
        Assert::same([301, '/blog/hello'], [$old->status, $old->headers['Location']], 'Page::redirect()');
        $slash = $app->handle('GET', '/blog/?page=2');
        Assert::same([308, '/blog?page=2'], [$slash->status, $slash->headers['Location']], 'one URL per page');

        // The redirect stays on this site: browsers read a Location of '//evil.com' (or '/\evil.com') as
        // another site, and parse_url() read '//a//evil.com/' as host 'a', path '//evil.com/'
        $canonical = [
            '//a//evil.com/' => '/a/evil.com',
            '//evil.com/' => '/evil.com',
            '//evil.com' => '/evil.com',
            '///evil.com//?next=1' => '/evil.com?next=1',
            '/\\evil.com/' => '/%5Cevil.com',
            '/\\/evil.com' => '/%5C/evil.com',
            '///' => '/',
            '/blog//?page=2' => '/blog?page=2',
            '//about-us' => '/about-us',
            '/about-us/#top' => '/about-us',
        ];
        foreach ($canonical as $uri => $location) {
            $moved = $app->handle('GET', $uri);
            Assert::same([308, $location], [$moved->status, $moved->headers['Location'] ?? null], "{$uri} redirects to its one URL");
            Assert::true(!preg_match('#^/[/\\\\]#', $location), "{$uri}'s Location can't leave the site");
        }
        // '//x/admin' was routed as '/admin' (a front proxy guarding /admin sees /x/admin): now it isn't served
        $smuggled = $app->handle('GET', '//x/about-us');
        Assert::same([308, '/x/about-us'], [$smuggled->status, $smuggled->headers['Location'] ?? null], "'//x/about-us' isn't served as '/about-us'");
        Assert::same(404, $app->handle('GET', '/x/about-us')->status, 'and where it points is not that page');
        Assert::same(200, $app->handle('GET', 'http://localhost/about-us')->status, 'an absolute-form target still routes by its path');
        Assert::same('/a/', \Lyn\Http\Request::pathOf('/a/?x=1'), 'Request::pathOf drops the query');
        Assert::same('//a//evil.com/', \Lyn\Http\Request::pathOf('//a//evil.com/?x'), 'and keeps the slashes as the browser sent them');
        Assert::same('/a/evil.com', (new \Lyn\Http\Request('GET', '//a//evil.com/?x'))->path, "a request's path is the one URL of what it opens");
        Assert::same('/', \Lyn\Http\Request::pathOf(''));
        Assert::contains('<title>Blog, page 2</title>', $app->handle('GET', '/blog?page=2')->body);

        $head = $app->handle('HEAD', '/');
        Assert::same([200, ''], [$head->status, $head->body]);
        Assert::same(405, $app->handle('POST', '/')->status);

        $runtime = $app->handle('GET', '/_lyn/lyn.js');
        Assert::true(!str_contains($runtime->body, 'function startNavigation'), 'the core runtime has no navigation');
        Assert::true(preg_match('/__lyn\.extend\(["\']nav["\']/', $app->handle('GET', '/_lyn/lyn.js?part=nav')->body) === 1, 'navigation is a part of its own');
        Assert::same(404, $app->handle('GET', '/_lyn/lyn.js?part=nope')->status);
        $rpc = $app->handle('POST', '/_lyn/rpc', ['content-type' => 'application/json', 'x-lyn-rpc' => '1'], '{"fn":"nope","args":[]}');
        Assert::same(404, $rpc->status, 'server function calls go to the RPC endpoint');
    }

    private function testProblems(): void
    {
        $project = $this->project([
            'ui/Pages/Index.lyn' => "<?php\nnamespace Pr\\Ui\\Pages;\nfunction Index(): mixed { return <p>a</p>; }\n",
            'ui/Pages/Home.lyn' => "<?php\nnamespace Pr\\Ui\\Pages;\nuse Lyn\\Route;\n#[Route('/')]\nfunction Home(): mixed { return <p>b</p>; }\n",
            'ui/Pages/Layout.lyn' => "<?php\nnamespace Pr\\Ui\\Pages;\nfunction Layout(string \$theme): mixed { return <div>x</div>; }\n",
            'ui/Pages/Orders.lyn' => "<?php\nnamespace Pr\\Ui\\Pages;\nfunction Orders(\\DateTime \$from): mixed { return <p>x</p>; }\n",
            'ui/Pages/Stats.lyn' => "<?php\nnamespace Pr\\Ui\\Pages;\nfunction Chart(): mixed { return <p>x</p>; }\n",
        ], ['ui' => 'Pr\\Ui']);
        $messages = self::messages($project->check());
        $all = implode("\n", $messages);
        Assert::contains('ui/Pages/Index.lyn:3:10: <Index> and <Pr\Ui\Pages\Home> (ui/Pages/Home.lyn) both want the URL /', $all, 'two pages for one URL');
        Assert::contains('A layout receives the page as $children', $all);
        Assert::contains('A layout only receives $children, so $theme needs a default value', $all);
        Assert::contains('$from comes from the path, but it has type \DateTime', $all, 'URLs carry strings and numbers');
        Assert::contains('ui/Pages/Stats.lyn:1:1: Stats.lyn is in the pages folder, so it should declare the page component Stats', $all);
    }

    private function testCompileErrors(): void
    {
        $cases = [
            "#[Route('/u/{id}')]\nfunction U(): mixed { return <p>x</p>; }" => 'Route /u/{id} has {id}, but <U> has no parameter $id',
            "#[Route('/u')]\nfunction U(int \$id): mixed { return <p>x</p>; }" => '<U> needs $id, so route /u must contain {id}',
            "#[Route('u')]\nfunction U(): mixed { return <p>x</p>; }" => "A route path starts with '/'",
            "#[Route('/a/{x}/{x}')]\nfunction U(string \$x): mixed { return <p>x</p>; }" => 'uses {x} twice',
            "#[Route(\$path)]\nfunction U(): mixed { return <p>x</p>; }" => 'Write the route as plain strings',
        ];
        foreach ($cases as $code => $expected) {
            try {
                \Lyn\Lyn::compileSource("<?php\nuse Lyn\\Route;\n{$code}\n");
                Assert::true(false, "expected a compile error: {$expected}");
            } catch (CompileError $e) {
                Assert::contains($expected, $e->getMessage());
                Assert::same(3, $e->sourceLine, 'the error points at the attribute');
            }
        }
    }

    private function testSsrMode(): void
    {
        $dir = $this->tempDir();
        self::write($dir, [
            'ui/Pages/Index.lyn' => "<?php\nnamespace Ss\\Ui\\Pages;\nfunction Index(): mixed { return <h1>Static</h1>; }\n",
        ]);
        $app = new App(new Project([$dir . '/ui' => 'Ss\\Ui'], $dir . '/cache', $dir, null, null, 'ssr'));
        $page = $app->handle('GET', '/');
        Assert::contains('<meta name="lyn-navigation" content="ssr">', $page->body);
        Assert::notContains('<script', $page->body, 'ssr pages without islands ship no JavaScript');
        // 'mpa' (the name every Lyn port uses) is the same as 'ssr'
        Assert::same('ssr', (new Project([$dir . '/ui'], $dir . '/cache', $dir, null, null, 'mpa'))->navigation());
        Assert::throws(fn () => new Project([$dir . '/ui'], $dir . '/cache', $dir, null, null, 'static'), "navigation must be 'spa' or 'mpa'");
    }

    private function testContext(App $app): void
    {
        try {
            \Lyn\Context::set('cart', ['a', 'b']);
            $page = $app->handle('GET', '/blog/hello');
            $text = preg_replace('/<!--.*?-->/s', '', $page->body);
            Assert::contains('2 in cart', $text, 'Context::set() gives context() its value');
            Assert::contains('>add</button>', $text);
            Assert::contains('context:{"cart":"cart"}', $page->body, 'islands know which state is shared');

            \Lyn\Context::reset();
            $calls = 0;
            \Lyn\Context::define('cart', function () use (&$calls): array {
                $calls++;
                return ['hello'];
            });
            $page = $app->handle('GET', '/blog/hello');
            $text = preg_replace('/<!--.*?-->/s', '', $page->body);
            Assert::contains('1 in cart', $text, 'Context::define() computes the value');
            Assert::contains('>added</button>', $text, 'every component reading it gets the same value');
            Assert::same(1, $calls, 'once per request');
            Assert::same(['hello'], \Lyn\Context::get('cart'));
            \Lyn\Context::reset();
            Assert::same(['hello'], \Lyn\Context::get('cart'), 'definitions survive reset; values are computed again');
            Assert::same(2, $calls);
            Assert::same('fallback', \Lyn\Context::get('nothing', 'fallback'));
        } finally {
            \Lyn\Context::forget('cart');
            \Lyn\Context::reset();
        }
        $page = $app->handle('GET', '/');
        $text = preg_replace('/<!--.*?-->/s', '', $page->body);
        Assert::contains('0 in cart', $text, 'without a value, the default');

        $cases = [
            "\$k = 'cart'; \$c = context(\$k);" => "context() takes the context's name as a plain string first",
            "if (true) { \$c = context('cart'); }" => 'context() can only be used at the top level',
            "\$c = context('cart', 0); \$c = 5;" => 'can only be changed in event handlers',
            "\$c = context('my cart');" => "Context name 'my cart' should be a simple name",
            "\$n = count(context('cart', []));" => 'context() can only be used as $name = context(...)',
        ];
        foreach ($cases as $code => $expected) {
            Assert::throws(
                fn () => \Lyn\Lyn::compileSource("<?php\nfunction C(): mixed { {$code} return <p>x</p>; }\n"),
                $expected,
            );
        }
        $compiled = \Lyn\Lyn::compileSource("<?php\nfunction C(): mixed { \$theme = context('ui.theme', 'light'); return <button onClick={() => \$theme = 'dark'}>{\$theme}</button>; }\n");
        Assert::contains('context: {"theme":"ui.theme"}', $compiled->jsCode);
        Assert::contains("\$__pe->context('theme', 'ui.theme', 'light')", $compiled->phpCode);
    }

    private function testListAndNavigate(App $app): void
    {
        $list = \Lyn\Cli\Reports::list($app->project(), false);
        Assert::contains('Pages (', $list);
        Assert::contains('navigation: spa', $list);
        Assert::matches('~\n  /blog/\{slug\}\s+Rt\\\\Ui\\\\Pages\\\\Blog\\\\Post~', $list, 'list shows #[Route] pages');
        Assert::matches('~\n  /about-us\s+Rt\\\\Ui\\\\Pages\\\\AboutUs\s+in Rt\\\\Ui\\\\Pages\\\\Layout~', $list);
        Assert::matches('~\n  /u/\{id\}\s+\S+Profile\s+\?full&tabs~', $list, 'optional params are query parameters');
        Assert::matches('~\n  404\s+Rt\\\\Ui\\\\Pages\\\\NotFound~', $list);
        $json = json_decode(\Lyn\Cli\Reports::list($app->project(), true), true);
        Assert::same('spa', $json['navigation']);
        Assert::true(in_array('/blog/{slug}', array_column($json['pages'], 'path'), true));

        $compiled = \Lyn\Lyn::compileSource("<?php\nfunction Go(): mixed { \$q = state(''); return <button onClick={() => navigate('/search?q=' . \$q)}>go</button>; }\n");
        Assert::contains("window.__lyn.navigate(('/search?q=' + ", str_replace('"', "'", $compiled->jsCode), 'navigate() in a handler');
        Assert::throws(
            fn () => \Lyn\Lyn::compileSource("<?php\nfunction Go(): mixed { \$q = state(''); return <p>{navigate(\$q)}</p>; }\n"),
            'navigate() changes the page, so it can only be used in event handlers',
        );
    }

    /** PHP renders every page the scenario visits; Node clicks through them with the real runtime. */
    private function testBrowserNavigation(App $app): void
    {
        $nodeBin = trim((string) shell_exec('which node 2>/dev/null'));
        if ($nodeBin === '') {
            echo "  (browser navigation skipped: node not found)\n";
            return;
        }
        $pages = [];
        foreach (['/', '/blog', '/blog/hello', '/blog/old', '/blog/missing', '/u/7', '/about-us'] as $uri) {
            $res = $app->handle('GET', $uri);
            $pages[$uri] = ['status' => $res->status, 'headers' => $res->headers, 'body' => $res->body];
        }
        // A deploy changed the runtime: this page must load in full
        $pages['/u/7']['body'] = preg_replace('/<meta name="lyn-version" content="[^"]+">/', '<meta name="lyn-version" content="new-deploy">', $pages['/u/7']['body']);
        $pages['/plain'] = ['status' => 200, 'headers' => ['Content-Type' => 'text/html'], 'body' => '<html><body>not a lyn page</body></html>'];

        $dir = $this->tempDir();
        file_put_contents("{$dir}/pages.json", json_encode($pages));
        $browser = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-browser.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $pagesJson = json_encode("{$dir}/pages.json");
        $script = <<<JS
            const assert = require('assert');
            const { installBrowser, settle } = require({$browser});
            const pages = JSON.parse(require('fs').readFileSync({$pagesJson}, 'utf8'));
            const b = installBrowser(pages, '/');
            console.error = () => {};
            b.start({$runtime});
            const link = (text) => b.\$\$('a[href]').find((a) => a.textContent === text);
            const navigated = [];
            document.addEventListener('lyn:navigated', (e) => navigated.push(e.detail));

            (async () => {
              assert.strictEqual(link('Home').getAttribute('aria-current'), 'page', 'the current page\'s links are marked');

              // The layout's island has state that must survive navigation
              b.\$('button[class="menu"]').click();
              await settle();
              assert.strictEqual(b.\$('button[class="menu"]').textContent, 'menu open');
              const layoutIsland = b.\$('div[class="site"]');

              link('Blog').click();
              await settle(20);
              assert.strictEqual(location.pathname, '/blog');
              assert.strictEqual(document.title, 'Blog, page 1');
              assert.strictEqual(b.\$$('ul[class="posts"]').length, 1, 'the blog page is shown');
              assert.ok(b.\$('div[class="site"]') === layoutIsland, 'the shared layout was kept, not re-rendered');
              assert.strictEqual(b.\$('button[class="menu"]').textContent, 'menu open', 'and keeps its state');
              assert.strictEqual(link('Blog').getAttribute('aria-current'), 'page');
              assert.strictEqual(link('Home').getAttribute('aria-current'), null);
              assert.strictEqual(b.fetches[b.fetches.length - 1].headers['X-Lyn-Navigate'], '1');
              assert.strictEqual(history.length, 2);
              assert.strictEqual(b.\$$('link[rel="stylesheet"]').length, 1, 'head elements are not duplicated');
              const description = b.\$$('meta[name="description"]');
              assert.strictEqual(description.length, 1, 'one <meta> per name');
              assert.strictEqual(description[0].getAttribute('content'), 'Blog posts', 'the new page\'s meta wins');

              window.scrollTo(0, 300);
              link('hello').click();
              await settle(20);
              assert.strictEqual(location.pathname, '/blog/hello');
              assert.strictEqual(document.title, 'Post: hello');
              assert.deepStrictEqual([scrollX, scrollY], [0, 0], 'a new page starts at the top');
              assert.strictEqual(document.activeElement && document.activeElement.textContent, 'hello', 'focus moves to the new page\'s heading');
              b.\$('button[class="like"]').click();
              await settle();
              assert.strictEqual(b.\$('button[class="like"]').textContent, '1 likes', 'islands on the new page work');
              assert.strictEqual(b.\$('button[class="menu"]').textContent, 'menu open');

              // context('cart'): the post's island changes it, the layout's island shows it
              assert.strictEqual(b.\$('span[class="cart"]').textContent, '0 in cart');
              b.\$('button[class="add"]').click();
              await settle();
              assert.strictEqual(b.\$('button[class="add"]').textContent, 'added');
              assert.strictEqual(b.\$('span[class="cart"]').textContent, '1 in cart', 'another island showing the context updates');
              b.\$('button[class="add"]').click();
              await settle();
              assert.strictEqual(b.\$('span[class="cart"]').textContent, '2 in cart');
              assert.deepStrictEqual(JSON.parse(JSON.stringify(window.__lyn.context('cart'))), ['hello', 'hello']);

              history.back();
              await settle(20);
              assert.strictEqual(location.pathname, '/blog');
              assert.strictEqual(document.title, 'Blog, page 1');
              assert.deepStrictEqual([scrollX, scrollY], [0, 300], 'back restores the scroll position');

              link('old').click();
              await settle(20);
              assert.strictEqual(location.pathname, '/blog/hello', 'redirects end at the final URL');
              assert.strictEqual(b.\$('button[class="add"]').textContent, 'added', 'a new page\'s islands get the context the page already has, not the server default');
              b.\$('button[class="add"]').click();
              await settle();
              assert.strictEqual(b.\$('span[class="cart"]').textContent, '3 in cart', 'the kept layout and the new page share it');

              link('Blog').click();
              await settle(20);
              link('missing').click();
              await settle(20);
              assert.strictEqual(document.title, 'Not found', 'the 404 page is shown in place');
              assert.strictEqual(navigated[navigated.length - 1].status, 404);

              link('Home').click();
              await settle(20);
              assert.strictEqual(location.pathname, '/');
              assert.strictEqual(b.\$('button[class="menu"]').textContent, 'menu open');

              const ext = { type: 'click', button: 0 };
              link('Out').dispatchEvent(ext);
              assert.strictEqual(ext.defaultPrevented, false, 'links to other sites are left to the browser');
              const hard = { type: 'click', button: 0 };
              link('About').dispatchEvent(hard);
              assert.strictEqual(hard.defaultPrevented, false, 'data-reload links load in full');
              const modified = { type: 'click', button: 0, metaKey: true };
              link('Blog').dispatchEvent(modified);
              assert.strictEqual(modified.defaultPrevented, false, 'cmd-click opens a new tab as usual');

              await window.__lyn.navigate('/u/7');
              assert.deepStrictEqual(b.fullLoads, ['https://app.test/u/7'], 'a page from a newer deploy loads in full');
              await window.__lyn.navigate('/plain');
              assert.strictEqual(b.fullLoads[1], 'https://app.test/plain', 'a response that is not a Lyn page loads in full');

              assert.deepStrictEqual(b.errors, []);
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
        file_put_contents("{$dir}/scenario.js", $script);
        exec(escapeshellarg($nodeBin) . ' ' . escapeshellarg("{$dir}/scenario.js") . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "browser navigation scenario failed:\n" . implode("\n", $out));
        Assert::same(['ok'], $out, 'the scenario ran to the end');
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * @param array<string, string> $files
     * @param array<string, string>|null $sources
     */
    private function project(array $files, ?array $sources = null): Project
    {
        $dir = $this->tempDir();
        self::write($dir, $files);
        if (isset($files['lyn.json'])) {
            return Project::fromConfigFile("{$dir}/lyn.json");
        }
        $map = [];
        foreach ($sources ?? [] as $rel => $ns) {
            $map["{$dir}/{$rel}"] = $ns;
        }
        return new Project($map, "{$dir}/cache", $dir);
    }

    /** @param list<CompileError> $problems @return list<string> */
    private static function messages(array $problems): array
    {
        return array_map(static fn (CompileError $e): string => $e->getMessage(), $problems);
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_routing_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $this->dirs[] = $dir;
        return (string) realpath($dir);
    }

    /** @param array<string, string> $files */
    private static function write(string $dir, array $files): void
    {
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname("{$dir}/{$path}"))) {
                mkdir(dirname("{$dir}/{$path}"), 0777, true);
            }
            file_put_contents("{$dir}/{$path}", $contents);
        }
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

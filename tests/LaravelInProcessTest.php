<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application as LaravelApp;
use Illuminate\Foundation\Kernel as LaravelKernel;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Http\Response as LaravelResponse;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Lyn\Auth\RateLimiter;
use Lyn\Config\Config;
use Lyn\Config\Env;
use Lyn\Integration\Islands;
use Lyn\Laravel\Console;
use Lyn\Laravel\ExceptionMapper;
use Lyn\Laravel\Http;
use Lyn\Laravel\LynServiceProvider;
use Lyn\Project;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Loader;
use Lyn\Runtime\ServerRegistry;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * In-process coverage for the entire src/Laravel/* adapter: service provider, config, routes,
 * helpers, exception mapper, HTTP controllers, asset-injection middleware, and artisan commands.
 */
final class LaravelInProcessTest
{
    private string $base = '';

    public function run(): void
    {
        require_once __DIR__ . '/laravel/inprocess-standins.php';

        $this->base = sys_get_temp_dir() . '/lyn_laravel_inproc_' . bin2hex(random_bytes(4));
        $savedConfig = Config::all();
        $savedHmrBin = getenv('LYN_HMR_BIN');
        $savedDebug = getenv('LYN_DEBUG');
        $savedHmr = getenv('LYN_HMR');
        $savedWatch = getenv('LYN_WATCH');
        $savedRateDir = (new \ReflectionProperty(RateLimiter::class, 'defaultDir'))->getValue();
        $savedCompDebug = ComponentRegistry::isDebug();

        try {
            $this->makeApp();
            $this->testExceptionMapper();
            $this->testProviderControllersRoutesAndCommands();
        } finally {
            LynServiceProvider::setContainer(null);
            \Lyn\Cache\Cache::reset();
            Config::reset();
            if ($savedConfig !== []) {
                Config::merge($savedConfig);
            }
            Env::reset();
            putenv($savedHmrBin === false ? 'LYN_HMR_BIN' : "LYN_HMR_BIN={$savedHmrBin}");
            putenv($savedDebug === false ? 'LYN_DEBUG' : "LYN_DEBUG={$savedDebug}");
            putenv($savedHmr === false ? 'LYN_HMR' : "LYN_HMR={$savedHmr}");
            putenv($savedWatch === false ? 'LYN_WATCH' : "LYN_WATCH={$savedWatch}");
            RateLimiter::useDefaultDirectory(is_string($savedRateDir) ? $savedRateDir : null);
            ComponentRegistry::debug($savedCompDebug);
            ServerRegistry::reset();
            Loader::use(null);
            if (function_exists('pcntl_signal')) {
                pcntl_signal(SIGINT, SIG_DFL);
                pcntl_signal(SIGTERM, SIG_DFL);
            }
            Os::remove($this->base);
        }
    }

    private function makeApp(): void
    {
        $files = [
            'resources/lyn/Hello.lyn' => <<<'PHP'
                <?php
                namespace LarInP\Ui;

                function greet_server(string $who): string
                {
                    return "Hello, {$who}!";
                }

                function fail_validation(): void
                {
                    throw new \Illuminate\Validation\ValidationException('Bad fields', 422, ['name' => ['Required']]);
                }

                function fail_unexpected(): void
                {
                    throw new \RuntimeException('boom-logged');
                }

                function Hello(string $name): mixed
                {
                    $n = state(0);
                    return <p>Hello {$name} <button onClick={() => $n++}>{$n}</button><span onClick={() => { greet_server($name); fail_validation(); fail_unexpected(); }}>x</span></p>;
                }
                PHP,
            'resources/lyn/Pages/Index.lyn' => <<<'PHP'
                <?php
                namespace LarInP\Ui\Pages;

                function Index(): mixed
                {
                    return <main><h1>Home page</h1></main>;
                }
                PHP,
            'resources/lyn/Pages/About.lyn' => <<<'PHP'
                <?php
                namespace LarInP\Ui\Pages;

                function About(): mixed
                {
                    return <main><h1>About</h1></main>;
                }
                PHP,
            'resources/lyn/Pages/NotFound.lyn' => <<<'PHP'
                <?php
                namespace LarInP\Ui\Pages;

                function NotFound(): mixed
                {
                    return <p>No such page</p>;
                }
                PHP,
            'resources/lyn/api.lyn' => <<<'PHP'
                <?php
                namespace LarInP\Ui;

                use Lyn\Route;

                #[Route('/api/ping')]
                function ping(): array
                {
                    return ['ok' => true];
                }

                #[Route('/api/echo', method: 'POST')]
                function echo_body(string $msg): array
                {
                    return ['echo' => $msg];
                }
                PHP,
            'broken/Pages/Index.lyn' => "<?php\nnamespace LarInPBroken\\Ui\\Pages;\n\nfunction Index(): mixed\n{\n    return <p>;\n}\n",
            'resources/views/.keep' => '',
            'public/.keep' => '',
            'fake-hmr' => "#!/bin/sh\necho \"\$@\" > \"\$0.args\"\n",
        ];
        foreach ($files as $path => $content) {
            @mkdir(dirname("{$this->base}/{$path}"), 0777, true);
            file_put_contents("{$this->base}/{$path}", $content);
        }
        chmod("{$this->base}/fake-hmr", 0755);
        $this->base = (string) realpath($this->base);
    }

    /** @param array<string, mixed> $lyn */
    private function boot(array $lyn, bool $console = true): LynServiceProvider
    {
        Config::reset();
        $app = $GLOBALS['app'] = new LaravelApp($this->base);
        $app->console = $console;
        $app->instance(KernelContract::class, new LaravelKernel());
        $app['config']->set('app.debug', true);
        $app['config']['lyn'] = $lyn;
        Route::$added = [];
        Blade::$directives = [];
        $provider = new LynServiceProvider($app);
        $provider->register();
        $provider->boot();
        return $provider;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $arguments
     * @return array{0: int, 1: string, 2: list<string>, 3: list<array{0: string, 1: array<string, mixed>}>}
     */
    private function artisan(string $class, array $options = [], array $arguments = [], ?Project $project = null): array
    {
        $command = new $class();
        $command->options = $options;
        $command->arguments = $arguments;
        $code = $project === null ? $command->handle() : $command->handle($project);
        return [$code, $command->output->text, $command->components->lines, $command->calls];
    }

    private function testExceptionMapper(): void
    {
        $val = ExceptionMapper::toRpcError(new ValidationException('Invalid input', 422, ['email' => ['Taken']]));
        Assert::true($val !== null);
        Assert::same(422, $val->status);
        Assert::same(['errors' => ['email' => ['Taken']]], $val->data);

        // Out-of-range status falls back to 422
        $valFallback = ExceptionMapper::toRpcError(new ValidationException('Bad', 200, []));
        Assert::same(422, $valFallback?->status);

        $unauth = ExceptionMapper::toRpcError(new AuthenticationException('nope'));
        Assert::same(401, $unauth?->status);
        Assert::same('Unauthenticated.', $unauth?->getMessage());

        $forbidEmpty = ExceptionMapper::toRpcError(new AuthorizationException(''));
        Assert::same(403, $forbidEmpty?->status);
        Assert::same('This action is unauthorized.', $forbidEmpty?->getMessage());

        $forbidCustom = ExceptionMapper::toRpcError(new AuthorizationException('No admin', 429));
        Assert::same(429, $forbidCustom?->status);
        Assert::same('No admin', $forbidCustom?->getMessage());

        $notFound = ExceptionMapper::toRpcError(new ModelNotFoundException());
        Assert::same(404, $notFound?->status);
        Assert::same('Not found.', $notFound?->getMessage());

        $httpMsg = ExceptionMapper::toRpcError(new HttpException(403, 'Denied here'));
        Assert::same(403, $httpMsg?->status);
        Assert::same('Denied here', $httpMsg?->getMessage());

        $httpStatusText = ExceptionMapper::toRpcError(new HttpException(418, ''));
        Assert::same(418, $httpStatusText?->status);
        Assert::same("I'm a teapot", $httpStatusText?->getMessage());

        $httpUnknownText = ExceptionMapper::toRpcError(new HttpException(451, ''));
        Assert::same(451, $httpUnknownText?->status);
        Assert::same('Request refused', $httpUnknownText?->getMessage());

        Assert::same(null, ExceptionMapper::toRpcError(new HttpException(500, 'Server err')));
        Assert::same(null, ExceptionMapper::toRpcError(new \RuntimeException('plain')));
    }

    private function testProviderControllersRoutesAndCommands(): void
    {
        $provider = $this->boot([
            'sources' => ["{$this->base}/resources/lyn" => 'LarInP\\Ui', "{$this->base}/gone" => 'Gone\\Ui'],
        ]);
        $app = $GLOBALS['app'];
        $project = $app->make(Project::class);

        Assert::same('/_lyn/rpc', config('lyn.rpc.path'));
        Assert::true(config('lyn.assets.inject'));
        Assert::same("{$this->base}/storage/framework/lyn", config('lyn.cache'));
        Assert::same(['LarInP\\Ui'], array_values($project->sources()));
        Assert::same([Http\InjectAssets::class], $app->make(KernelContract::class)->middleware);
        Assert::same(6, count($provider->commands));
        Assert::same(['optimize' => 'lyn:cache', 'clear' => 'lyn:clear', 'key' => 'lyn'], $provider->optimizes);
        Assert::same(['lyn.php'], array_map('basename', array_values($provider->published['lyn-config'])));
        Assert::contains('render(', (Blade::$directives['lyn'])("'LarInP\\Ui\\Hello', ['name' => \$n]"));
        Assert::contains('scripts(', (Blade::$directives['lynScripts'])(''));

        // HMR config checks
        Assert::true(LynServiceProvider::hmrEnabled());
        $app['config']->set('lyn.hmr', 'false');
        Assert::true(!LynServiceProvider::hmrEnabled());
        $app['config']->set('lyn.hmr', null);
        $app->env = 'production';
        Assert::true(!LynServiceProvider::hmrEnabled());
        $app->env = 'local';
        $app->unitTests = true;
        Assert::true(!LynServiceProvider::hmrEnabled());
        $app->unitTests = false;

        // Islands + Vite CSP nonce (missing class, empty string, non-empty string)
        $islands = $app->make(Islands::class);
        Assert::same('/_lyn/rpc', $islands->rpcPath());
        Assert::same('/_lyn/hmr', $islands->hmrUrl());
        if (!class_exists('Illuminate\\Support\\Facades\\Vite', false)) {
            Assert::same(null, $islands->nonce());
        }
        $GLOBALS['viteInstalled'] = true;
        $GLOBALS['viteNonce'] = '';
        Assert::same(null, $islands->nonce());
        $GLOBALS['viteNonce'] = 'n0nce';
        Assert::same('n0nce', $islands->nonce());

        // Helper lyn()
        $rendered = \lyn('LarInP\\Ui\\Hello', ['name' => 'Ann']);
        Assert::contains('Hello Ann', $rendered->toHtml());

        // HmrController
        $res = (new Http\HmrController())($project);
        Assert::same(200, $res->status);
        Assert::true(is_array(json_decode($res->content, true)));

        // PageController (root with session, subpage, 404 without session)
        $islands->reset();
        $res = (new Http\PageController())(new LaravelRequest('GET', '/', [], true), $islands);
        Assert::same(200, $res->status);
        Assert::contains('csrf-token', $res->content);
        Assert::contains('lang="en-US"', $res->content);
        Assert::contains('Home page', $res->content);

        $islands->reset();
        $res = (new Http\PageController())(new LaravelRequest('GET', 'about', [], false), $islands);
        Assert::same(200, $res->status);
        Assert::contains('About', $res->content);

        $islands->reset();
        $res = (new Http\PageController())(new LaravelRequest('GET', 'nope/here'), $islands);
        Assert::same(404, $res->status);
        Assert::contains('No such page', $res->content);
        Assert::notContains('csrf-token', $res->content);

        // EndpointController (matching GET, matching POST with headers, and 404)
        $res = (new Http\EndpointController())(new LaravelRequest('GET', 'api/ping'), $islands);
        Assert::same(200, $res->status);
        Assert::same('{"ok":true}', $res->content);

        $res = (new Http\EndpointController())(
            new LaravelRequest('POST', 'api/echo', [], false, ['Content-Type' => ['application/json']], '{"msg":"hi"}'),
            $islands,
        );
        Assert::same(200, $res->status);
        Assert::same('{"echo":"hi"}', $res->content);

        $res = (new Http\EndpointController())(new LaravelRequest('GET', 'api/nothing'), $islands);
        Assert::same(404, $res->status);
        Assert::same('{"error":"Not Found"}', $res->content);

        // RuntimeController (404 invalid part, old v no-cache, current v immutable)
        $res = (new Http\RuntimeController())(new LaravelRequest('GET', '/', ['part' => 'nope']));
        Assert::same(404, $res->status);

        $res = (new Http\RuntimeController())(new LaravelRequest('GET', '/', ['part' => 'nav', 'v' => 'old']));
        Assert::same(200, $res->status);
        Assert::same('no-cache', $res->headers->get('cache-control'));

        $res = (new Http\RuntimeController())(new LaravelRequest('GET', '/', ['v' => Islands::runtimeVersion()]));
        Assert::same(200, $res->status);
        Assert::same('public, max-age=31536000, immutable', $res->headers->get('cache-control'));

        // RpcController: successful call, mapped Laravel ValidationException, and unexpected exception (hits report() logger)
        $rpcHeaders = [
            'Content-Type' => ['application/json'],
            'X-Lyn-Rpc' => ['1'],
            'Origin' => ['https://app.test'],
        ];
        $rpc = new Http\RpcController();
        $res = $rpc(new LaravelRequest('POST', '_lyn/rpc', [], false, $rpcHeaders, json_encode(['fn' => 'LarInP\\Ui\\greet_server', 'args' => ['Ada']]) ?: '', 'app.test'), $project);
        Assert::same(200, $res->status);
        Assert::contains('Hello, Ada!', $res->content);

        $resVal = $rpc(new LaravelRequest('POST', '_lyn/rpc', [], false, $rpcHeaders, json_encode(['fn' => 'LarInP\\Ui\\fail_validation', 'args' => []]) ?: '', 'app.test'), $project);
        Assert::same(422, $resVal->status);
        Assert::contains('Required', $resVal->content);

        $GLOBALS['reported'] = [];
        $resErr = $rpc(new LaravelRequest('POST', '_lyn/rpc', [], false, $rpcHeaders, json_encode(['fn' => 'LarInP\\Ui\\fail_unexpected', 'args' => []]) ?: '', 'app.test'), $project);
        Assert::same(500, $resErr->status);
        Assert::same(['boom-logged'], $GLOBALS['reported']);

        // InjectAssets middleware: no islands, streamed, binary file, non-HTML, inject=false, and HTML with island
        $middleware = new Http\InjectAssets($islands);
        $plain = '<html><body>Plain</body></html>';
        // Octane: one process, many visitors. Nobody is signed in because the visitor before was
        $visitor = ['id' => 1];
        \Lyn\Auth\Session::reset();
        \Lyn\Auth::reset();
        \Lyn\Auth::configure(currentUserResolver: static function () use (&$visitor): ?array {
            return $visitor;
        });
        $seen = [];
        $who = static function () use (&$seen, $plain): LaravelResponse {
            $seen[] = \Lyn\Auth::user()['id'] ?? null;
            return new LaravelResponse($plain, 200, ['Content-Type' => 'text/html']);
        };
        $middleware->handle(new LaravelRequest('GET'), $who);
        $visitor = null;
        $middleware->handle(new LaravelRequest('GET'), $who);
        \Lyn\Auth::reset();
        $middleware->handle(new LaravelRequest('GET'), static function () use ($who): LaravelResponse {
            \Lyn\Auth::login(['id' => 2]);
            return $who();
        });
        $middleware->handle(new LaravelRequest('GET'), $who);
        \Lyn\Auth::reset();
        \Lyn\Auth::login(['id' => 3]); // while the worker starts, not by a visitor
        $middleware->handle(new LaravelRequest('GET'), $who);
        \Lyn\Auth::reset();
        Assert::same([1, null, 2, null, null], $seen, 'who each request was signed in as');

        $res = $middleware->handle(new LaravelRequest('GET'), static fn () => new LaravelResponse($plain, 200, ['Content-Type' => 'text/html']));
        Assert::same($plain, $res->content);

        $res = $middleware->handle(new LaravelRequest('GET'), static function () use ($islands) {
            $islands->render('LarInP\\Ui\\Hello', ['name' => 'A']);
            return new StreamedResponse('', 200, ['Content-Type' => 'text/html']);
        });
        Assert::same('', $res->content);

        $res = $middleware->handle(new LaravelRequest('GET'), static function () use ($islands) {
            $islands->render('LarInP\\Ui\\Hello', ['name' => 'A']);
            return new BinaryFileResponse('bin', 200, ['Content-Type' => 'text/html']);
        });
        Assert::same('bin', $res->content);

        $res = $middleware->handle(new LaravelRequest('GET'), static function () use ($islands) {
            $islands->render('LarInP\\Ui\\Hello', ['name' => 'A']);
            return new LaravelResponse('{"x":1}', 200, ['Content-Type' => 'application/json']);
        });
        Assert::same('{"x":1}', $res->content);

        $res = $middleware->handle(new LaravelRequest('GET'), static function () use ($islands) {
            return new LaravelResponse('<html><body>' . $islands->render('LarInP\\Ui\\Hello', ['name' => 'Inject']) . '</body></html>', 200, ['Content-Type' => 'text/html']);
        });
        Assert::contains('Hello Inject', $res->content);
        Assert::contains('<script', $res->content);

        // routes.php edge cases: pages off, broken in console vs broken in HTTP request
        $routesFile = dirname(__DIR__) . '/src/Laravel/routes.php';
        $app['config']->set('lyn.pages.enabled', false);
        Route::$added = [];
        require $routesFile;
        Assert::same(['post', 'get', 'get'], array_column(Route::$added, 0));

        $app['config']->set('lyn.pages.enabled', true);
        $broken = new Project(["{$this->base}/broken" => 'LarInPBroken\\Ui'], "{$this->base}/storage/broken", $this->base);
        $app->singleton(Project::class, fn () => new Project(["{$this->base}/gone" => 'Gone\\Ui'], "{$this->base}/storage/gone", $this->base));
        Route::$added = [];
        require $routesFile;
        Assert::same(['post', 'get', 'get'], array_column(Route::$added, 0));

        // In development the address of a page that doesn't compile shows why, not Laravel's plain "Not Found"
        $app->singleton(Project::class, fn () => $broken);
        Route::$added = [];
        require $routesFile;
        Assert::same(\Lyn\Laravel\LynServiceProvider::hmrEnabled(), in_array('fallback', array_column(Route::$added, 0), true));
        $app->singleton(Project::class, fn () => new Project(["{$this->base}/gone" => 'Gone\\Ui'], "{$this->base}/storage/gone", $this->base));

        $app->console = false;
        Assert::throws(static function () use ($routesFile): void {
            require $routesFile;
        }, 'Lyn source directory not found');
        $app->console = true;
        $app->instance(Project::class, $project);

        // Artisan commands
        [$code, , $lines] = $this->artisan(Console\CheckCommand::class, ['format' => 'text'], [], $project);
        Assert::same(0, $code);
        Assert::true(str_starts_with($lines[0], 'info: '));

        [$code, $printed, $lines] = $this->artisan(Console\CheckCommand::class, ['format' => 'text'], [], $broken);
        Assert::same(1, $code);
        Assert::true(str_starts_with(end($lines) ?: '', 'error: '));

        [$code, $printed, $lines] = $this->artisan(Console\CheckCommand::class, ['format' => 'json'], [], $broken);
        Assert::same(1, $code);
        Assert::true(is_array(json_decode($printed, true)));
        Assert::same([], $lines);

        [$code, $printed] = $this->artisan(Console\ListCommand::class, ['json' => true], [], $project);
        Assert::same(0, $code);
        Assert::true(is_array(json_decode($printed, true)));

        [$code, $printed] = $this->artisan(Console\ListCommand::class, ['json' => false], [], $project);
        Assert::same(0, $code);
        Assert::contains('Pages', $printed);

        [$code, , $lines] = $this->artisan(Console\CacheCommand::class, [], [], $broken);
        Assert::same(1, $code);
        Assert::same('error: Lyn components were not cached: fix the problems above first.', end($lines));

        Assert::same([0, '', ['info: Lyn components cached successfully.'], []], $this->artisan(Console\CacheCommand::class, [], [], $project));
        Assert::same([0, '', ['info: Compiled Lyn components cleared successfully.'], []], $this->artisan(Console\ClearCommand::class, [], [], $project));
        $inItself = new Project($project->sources(), $project->basePath(), $project->basePath());
        [$code, , $lines] = $this->artisan(Console\ClearCommand::class, [], [], $inItself);
        Assert::same([1, true], [$code, str_ends_with((string) end($lines), ', which holds the app itself: nothing was deleted')], (string) end($lines));

        $app['config']->set('lyn.sources', ["{$this->base}/made" => 'LarMade\\Ui']);
        [$code, , $lines] = $this->artisan(Console\MakeComponentCommand::class, ['island' => true], ['name' => 'Cart/LineItem']);
        Assert::same(0, $code);
        Assert::same(['info: Component [made/Cart/LineItem.lyn] created successfully.'], $lines);

        $app['config']->set('lyn.sources', ["{$this->base}/plain"]);
        [$code] = $this->artisan(Console\MakeComponentCommand::class, [], ['name' => 'Note']);
        Assert::same(0, $code);

        $app['config']->set('lyn.sources', []);
        [$code, , $lines] = $this->artisan(Console\MakeComponentCommand::class, [], ['name' => 'Note']);
        Assert::same(1, $code);
        Assert::same(['error: No source directory is configured in config/lyn.php'], $lines);

        // ServeCommand: missing binary fallback, missing binary with --upstream, and with fake binary
        $app['config']->set('lyn.hmr', false);
        putenv("LYN_HMR_BIN={$this->base}/no-such-binary");
        [$code, , $lines, $calls] = $this->artisan(Console\ServeCommand::class, ['host' => '127.0.0.1', 'port' => '8123'], [], $project);
        Assert::same(0, $code);
        Assert::contains('Hot reloading is off here', $lines[0]);
        Assert::same([['serve', ['--host' => '127.0.0.1', '--port' => '8123']]], $calls);

        [$code] = $this->artisan(Console\ServeCommand::class, ['host' => '127.0.0.1', 'port' => '8123', 'upstream' => 'localhost:9000'], [], $project);
        Assert::same(1, $code);

        if (!Os::WINDOWS) { // (the stand-in for lyn-hmr is a shell script)
            putenv("LYN_HMR_BIN={$this->base}/fake-hmr");
            [$code, $printed, $lines] = $this->artisan(Console\ServeCommand::class, ['host' => '127.0.0.1', 'port' => '8123', 'upstream' => ''], [], $project);
            Assert::same(0, $code);
            Assert::contains('Server running on [http://127.0.0.1:8123]', implode("\n", $lines));
            Assert::contains('Ctrl+C', $printed);
        }

        // config('lyn.extension'): what make:lyn names its files; anything else than the two is the default
        foreach (['lphp' => 'lphp', 'lyn' => 'lyn', 'php' => 'lyn'] as $setting => $extension) {
            $this->boot(['sources' => ["{$this->base}/resources/lyn" => 'LarInP\\Ui'], 'extension' => $setting]);
            Assert::same($extension, $GLOBALS['app']->make(Project::class)->extension(), $setting);
            $GLOBALS['app']['config']->set('lyn.sources', ["{$this->base}/made-{$setting}" => 'LarMade\\Ui']);
            Assert::same(["info: Component [made-{$setting}/Tag.{$extension}] created successfully."],
                $this->artisan(Console\MakeComponentCommand::class, [], ['name' => 'Tag'])[2]);
        }

        // lyn.json wins over config('lyn.sources') and runs bootstrap
        file_put_contents("{$this->base}/lyn.json", json_encode(['sources' => ['resources/lyn' => 'LarInP\\Ui'], 'bootstrap' => 'boot.php']));
        file_put_contents("{$this->base}/boot.php", "<?php \$GLOBALS['inproc_booted'] = true;\n");
        $GLOBALS['inproc_booted'] = false;
        putenv('LYN_DEBUG=true');
        Env::reset();
        $this->boot(['sources' => ["{$this->base}/gone" => 'Gone\\Ui']]);
        $fromJson = $GLOBALS['app']->make(Project::class);
        Assert::same(['LarInP\\Ui'], array_values($fromJson->sources()));
        Assert::true($GLOBALS['inproc_booted']);
        Assert::true(ComponentRegistry::isDebug());
    }
}

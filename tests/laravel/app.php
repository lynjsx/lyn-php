<?php

// The Laravel adapter in a Laravel app made of stand-ins (tests/laravel/stand-ins.php): the service provider,
// its routes, the controllers, the middleware and the artisan commands. Run by tests/LaravelTest.php in a
// process of its own, as `php app.php <app folder>`, which LaravelTest.php fills with an app's files: prints
// what happened as JSON.

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Lyn\Integration\Islands;
use Lyn\Laravel\Console;
use Lyn\Laravel\Http;
use Lyn\Laravel\LynServiceProvider;
use Lyn\Project;

require __DIR__ . '/stand-ins.php';
require dirname(__DIR__, 2) . '/src/Autoloader.php';
\Lyn\Autoloader::register();

$base = $argv[1];
$out = [];

/** A fresh app with $lyn as its config/lyn.php, booted like Laravel does: register(), then boot(). */
function boot(string $base, array $lyn, bool $console = true): LynServiceProvider
{
    $app = $GLOBALS['app'] = new Application($base);
    $app->console = $console;
    $app->instance(\Illuminate\Contracts\Http\Kernel::class, new \Illuminate\Foundation\Kernel());
    $app['config']->set('app.debug', true);
    $app['config']['lyn'] = $lyn;
    Route::$added = [];
    $provider = new LynServiceProvider($app);
    $provider->register();
    $provider->boot();
    return $provider;
}

/** Runs an artisan command with these options and arguments: [exit code, what it printed]. */
function artisan(string $class, array $options = [], array $arguments = [], ?Project $project = null): array
{
    $command = new $class();
    $command->options = $options;
    $command->arguments = $arguments;
    $code = $project === null ? $command->handle() : $command->handle($project);
    return [$code, $command->output->text, $command->components->lines, $command->calls];
}

// config/lyn.php merged under the app's own values; a source folder that doesn't exist is left out
$provider = boot($base, ['sources' => ["{$base}/resources/lyn" => 'App\Ui', "{$base}/gone" => 'Gone\Ui']]);
$app = $GLOBALS['app'];
$project = $app->make(Project::class);
$out['config'] = [config('lyn.rpc.path'), config('lyn.assets.inject'), config('lyn.cache') === "{$base}/storage/framework/lyn", \Lyn\Runtime\ComponentRegistry::isDebug()];
$relative = static fn (Project $p): array => array_combine(array_map(static fn (string $d): string => substr($d, strlen($base)), array_keys($p->sources())), $p->sources());
$out['sources'] = $relative($project);
$out['routes'] = Route::$added;
$out['middleware'] = $app->make(\Illuminate\Contracts\Http\Kernel::class)->middleware;
$out['commands'] = $provider->commands;
$out['rateLimitDir'] = (new ReflectionProperty(\Lyn\Auth\RateLimiter::class, 'defaultDir'))->getValue() === "{$base}/storage/framework/lyn-ratelimit";
$out['optimizes'] = $provider->optimizes;
$out['published'] = array_map('basename', array_values($provider->published['lyn-config']));
$out['directives'] = [
    (Blade::$directives['lyn'])("'App\\Ui\\Hello', ['name' => \$name]"),
    (Blade::$directives['lynScripts'])(''),
];

// Hot reloading: lyn.hmr wins; unset, a local app with debug on and sources watched has it
$hmr = [LynServiceProvider::hmrEnabled()];
$app['config']->set('lyn.hmr', 'false');
$hmr[] = LynServiceProvider::hmrEnabled();
$app['config']->set('lyn.hmr', null);
$app->env = 'production';
$hmr[] = LynServiceProvider::hmrEnabled();
$app->env = 'local';
$app->unitTests = true;
$hmr[] = LynServiceProvider::hmrEnabled();
$app->unitTests = false;
$out['hmr'] = $hmr;

// The islands service, with Vite's CSP nonce once Vite is there
$islands = $app->make(Islands::class);
$out['islands'] = [$islands->rpcPath(), $islands->hmrUrl(), $islands->nonce()];
$GLOBALS['viteInstalled'] = true;
$out['islands'][] = $islands->nonce();
$out['helper'] = lyn('App\Ui\Hello', ['name' => 'Ann'])->html;

// The controllers
$res = (new Http\HmrController())($project);
$out['hmrController'] = [$res->status, is_array(json_decode($res->content, true))];
$islands->reset();
$res = (new Http\PageController())(new Request('GET', '/', [], true), $islands);
$out['page'] = [$res->status, str_contains($res->content, '<meta name="csrf-token" content="tok&lt;en&gt;">'), str_contains($res->content, 'lang="en-US"'), str_contains($res->content, 'Home page')];
$islands->reset();
$res = (new Http\PageController())(new Request('GET', 'nope/here'), $islands);
$out['notFound'] = [$res->status, str_contains($res->content, 'No such page'), str_contains($res->content, 'csrf-token')];
$res = (new Http\EndpointController())(new Request('GET', 'api/nothing'), $islands);
$out['endpoint404'] = [$res->status, $res->content];
$res = (new Http\RuntimeController())(new Request('GET', '/', ['part' => 'nope']));
$out['runtime404'] = $res->status;
$res = (new Http\RuntimeController())(new Request('GET', '/', ['part' => 'nav', 'v' => 'old']));
$out['runtimeOld'] = [$res->status, $res->headers->get('cache-control')];

// The middleware leaves pages without islands, files and streams alone
$middleware = new Http\InjectAssets($islands);
$page = '<html><body>Plain</body></html>';
$res = $middleware->handle(new Request('GET'), fn () => new \Illuminate\Http\Response($page, 200, ['Content-Type' => 'text/html']));
$out['noIslands'] = $res->content === $page;
$res = $middleware->handle(new Request('GET'), function () use ($islands) {
    $islands->render('App\Ui\Hello', ['name' => 'Ann']);
    return new \Symfony\Component\HttpFoundation\StreamedResponse('', 200, ['Content-Type' => 'text/html']);
});
$out['streamed'] = $res->content === '';

// routes.php: pages turned off; a project whose routes can't be read (a source folder is gone), in artisan
// and in a request
$routes = __DIR__ . '/../../src/Laravel/routes.php';
$app['config']->set('lyn.pages.enabled', false);
Route::$added = [];
require $routes;
$out['pagesOff'] = array_column(Route::$added, 0);
$app['config']->set('lyn.pages.enabled', true);
$broken = new Project(["{$base}/broken" => 'Broken\Ui'], "{$base}/storage/broken", $base);
$app->singleton(Project::class, fn () => new Project(["{$base}/gone" => 'Gone\Ui'], "{$base}/storage/gone", $base));
Route::$added = [];
require $routes;
$out['brokenInConsole'] = array_column(Route::$added, 0);
$app->console = false;
try {
    require $routes;
    $out['brokenInRequest'] = null;
} catch (Throwable $e) {
    $out['brokenInRequest'] = get_class($e);
}
$app->console = true;
$app->instance(Project::class, $project);

// The artisan commands
$out['check'] = artisan(Console\CheckCommand::class, ['format' => 'text'], [], $project);
$out['checkBroken'] = artisan(Console\CheckCommand::class, ['format' => 'json'], [], $broken);
$out['list'] = artisan(Console\ListCommand::class, ['json' => true], [], $project);
$out['list'][1] = json_decode($out['list'][1], true);
$out['cacheBroken'] = artisan(Console\CacheCommand::class, [], [], $broken);
$out['cache'] = artisan(Console\CacheCommand::class, [], [], $project);
$out['clear'] = artisan(Console\ClearCommand::class, [], [], $project);

$app['config']->set('lyn.sources', ["{$base}/made" => 'App\Made']);
$out['make'] = artisan(Console\MakeComponentCommand::class, ['island' => true], ['name' => 'Cart/LineItem']);
$out['madeFile'] = is_file("{$base}/made/Cart/LineItem.lyn") ? file_get_contents("{$base}/made/Cart/LineItem.lyn") : null;
$app['config']->set('lyn.sources', ["{$base}/plain"]);
$out['makePlain'] = artisan(Console\MakeComponentCommand::class, [], ['name' => 'Note']);
$out['plainFile'] = is_file("{$base}/plain/Note.lyn") ? file_get_contents("{$base}/plain/Note.lyn") : null;
$app['config']->set('lyn.sources', []);
$out['makeNoSources'] = artisan(Console\MakeComponentCommand::class, [], ['name' => 'Note']);

// lyn:serve: without lyn-hmr it falls back to `php artisan serve` (unless it was to go in front of a
// server); with it, it starts lyn-hmr in front of `php artisan serve` on a port of its own
$app['config']->set('lyn.hmr', false);
putenv("LYN_HMR_BIN={$base}/no-such-binary");
$out['serveFallback'] = artisan(Console\ServeCommand::class, ['host' => '127.0.0.1', 'port' => '8123'], [], $project);
$out['serveUpstreamNoBinary'] = artisan(Console\ServeCommand::class, ['host' => '127.0.0.1', 'port' => '8123', 'upstream' => 'localhost:9000'], [], $project);
if (PHP_OS_FAMILY !== 'Windows') { // (the stand-in for lyn-hmr is a shell script)
    putenv("LYN_HMR_BIN={$base}/fake-hmr");
    $out['serve'] = artisan(Console\ServeCommand::class, ['host' => '127.0.0.1', 'port' => '8123', 'upstream' => ''], [], $project);
    $out['serveArgs'] = file_get_contents("{$base}/fake-hmr.args");
}

// An app with a lyn.json: it wins over config('lyn.sources'), and its bootstrap file runs
file_put_contents("{$base}/lyn.json", json_encode(['sources' => ['resources/lyn' => 'App\Ui'], 'bootstrap' => 'boot.php']));
file_put_contents("{$base}/boot.php", "<?php \$GLOBALS['booted'] = true;\n");
boot($base, ['sources' => ["{$base}/gone" => 'Gone\Ui']]);
$out['fromJson'] = [$relative(app(Project::class)), $GLOBALS['booted'] ?? false];

// Components' code for debugging (config lyn.assets.debug), and LYN_DEBUG turning it on
$GLOBALS['env']['LYN_DEBUG'] = true;
boot($base, ['sources' => ["{$base}/resources/lyn" => 'App\Ui']]);
$out['debugScripts'] = [\Lyn\Runtime\ComponentRegistry::isDebug()];
boot($base, ['sources' => ["{$base}/resources/lyn" => 'App\Ui'], 'assets' => ['debug' => false]]);
$out['debugScripts'][] = \Lyn\Runtime\ComponentRegistry::isDebug();
unset($GLOBALS['env']['LYN_DEBUG']);

echo json_encode($out);

<?php

declare(strict_types=1);

namespace Lyn\Laravel;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Lyn\Compiler\SourceFile;
use Lyn\Integration\Islands;
use Lyn\Laravel\Http\InjectAssets;
use Lyn\Project;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\ServerRegistry;
use Throwable;

/**
 * Lyn for Laravel:
 *  - components in resources/lyn, rendered in Blade with @lyn('App\Ui\Cart\Cart', ['items' => $items]);
 *  - scripts added to pages automatically (or with @lynScripts);
 *  - server functions behind the `web` middleware, so they have the session, auth() and CSRF protection,
 *    and Laravel's validation/authorization exceptions reach the browser as messages;
 *  - lyn:cache / lyn:clear (part of `php artisan optimize`), lyn:check, lyn:list, lyn:serve, make:lyn.
 */
final class LynServiceProvider extends ServiceProvider
{
    private static mixed $container = null;

    /** Resolve the bound Laravel application or a service from it, falling back to global app(). */
    public static function container(?string $id = null): mixed
    {
        return self::$container !== null ? ($id === null ? self::$container : self::$container->make($id)) : \app($id);
    }

    public static function setContainer(mixed $app): void
    {
        self::$container = $app;
    }

    public function register(): void
    {
        self::$container = $this->app;
        $this->mergeConfigFrom(__DIR__ . '/config/lyn.php', 'lyn');

        $this->app->singleton(Project::class, static function ($app): Project {
            $config = $app['config']['lyn'];
            $watch = $config['watch'] === null ? null : (bool) $config['watch'];
            // A lyn.json at the app root wins over config('lyn.sources'): editors and the
            // standalone CLI read it too, so everyone sees the same folders and namespaces.
            $json = $app->basePath('lyn.json');
            if (is_file($json)) {
                $project = Project::fromConfigFile($json)->withCache($config['cache'], $watch);
                $project->runBootstrap();
                return $project;
            }
            $sources = array_filter((array) $config['sources'], static fn ($v, $k): bool => is_dir(is_int($k) ? (string) $v : (string) $k), ARRAY_FILTER_USE_BOTH);
            $pages = $config['pages']['folder'] ?? null;
            return new Project(
                $sources,
                $config['cache'],
                $app->basePath(),
                $watch,
                $pages === false || $pages === null ? $pages : (string) $pages,
                (string) ($config['pages']['navigation'] ?? 'spa'),
                settings: in_array($config['extension'] ?? null, SourceFile::EXTENSIONS, true) ? ['extension' => $config['extension']] : [],
            );
        });

        $this->app->singleton(Islands::class, static function ($app): Islands {
            $config = $app['config']['lyn'];
            $islands = new Islands(
                $app->make(Project::class),
                $config['rpc']['path'],
                $config['assets']['inline'] ? null : $config['assets']['path'],
                static fn (): ?string => self::cspNonce(),
            );
            return $islands->hmr(self::hmrEnabled() ? \Lyn\Dev\Hmr::PATH : null);
        });

        // Cache::remember() and the rest use the app's own cache; a bootstrap file may choose another store
        \Lyn\Cache\Cache::useStore(new \Lyn\Cache\LaravelStore(static fn (): mixed => self::container('cache')->store()));

        require_once __DIR__ . '/helpers.php';
    }

    public function boot(): void
    {
        self::$container = $this->app;
        $config = $this->app['config']['lyn'];

        $this->publishes([__DIR__ . '/config/lyn.php' => $this->app->configPath('lyn.php')], 'lyn-config');
        $this->loadRoutesFrom(__DIR__ . '/routes.php');

        ServerRegistry::configure(
            debug: (bool) $config['rpc']['debug'],
            logger: static function (Throwable $e): void {
                report($e);
            },
            exceptionMapper: ExceptionMapper::toRpcError(...),
        );
        ComponentRegistry::debug((bool) ($config['assets']['debug'] ?? false));
        // #[RateLimit] buckets under Laravel's storage, shared by every worker of this app
        \Lyn\Auth\RateLimiter::useDefaultDirectory($this->app->storagePath('framework/lyn-ratelimit'));

        Blade::directive('lyn', static fn (string $expression): string => "<?php echo app(\\Lyn\\Integration\\Islands::class)->render({$expression}); ?>");
        Blade::directive('lynScripts', static fn (string $expression): string => "<?php echo app(\\Lyn\\Integration\\Islands::class)->scripts({$expression}); ?>");

        // Always registered: it also resets render state between requests (Octane); it injects only if enabled
        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'pushMiddleware')) {
            $kernel->pushMiddleware(InjectAssets::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\CacheCommand::class,
                Console\ClearCommand::class,
                Console\CheckCommand::class,
                Console\ListCommand::class,
                Console\MakeComponentCommand::class,
                Console\ServeCommand::class,
            ]);
            if (method_exists($this, 'optimizes')) {
                $this->optimizes(optimize: 'lyn:cache', clear: 'lyn:clear', key: 'lyn');
            }
        }
    }

    /** Hot reloading: config lyn.hmr, or (when null) a local environment with debug on and sources watched. */
    public static function hmrEnabled(): bool
    {
        $setting = config('lyn.hmr');
        if ($setting !== null) {
            return filter_var($setting, FILTER_VALIDATE_BOOL);
        }
        $app = self::container();
        return $app->environment('local') && (bool) config('app.debug') && config('lyn.watch') !== false
            && !$app->runningUnitTests();
    }

    private static function cspNonce(): ?string
    {
        if (!class_exists(\Illuminate\Support\Facades\Vite::class)) {
            return null;
        }
        $nonce = \Illuminate\Support\Facades\Vite::cspNonce();
        return is_string($nonce) && $nonce !== '' ? $nonce : null;
    }
}

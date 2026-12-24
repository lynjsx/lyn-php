<?php

use Illuminate\Support\Facades\Route;
use Lyn\Laravel\Http\EndpointController;
use Lyn\Laravel\Http\HmrController;
use Lyn\Laravel\Http\PageController;
use Lyn\Laravel\Http\RpcController;
use Lyn\Laravel\Http\RuntimeController;
use Lyn\Project;

Route::post(config('lyn.rpc.path', '/_lyn/rpc'), RpcController::class)
    ->middleware(config('lyn.rpc.middleware', ['web']))
    ->name('lyn.rpc');

Route::get(config('lyn.assets.path', '/_lyn/lyn.js'), RuntimeController::class)
    ->name('lyn.runtime');

// Hot reloading, in development only (config lyn.hmr)
if (\Lyn\Laravel\LynServiceProvider::hmrEnabled()) {
    Route::get(\Lyn\Dev\Hmr::PATH, HmrController::class)->name('lyn.hmr');
}

// Pages: one Laravel route per page in resources/lyn/Pages (and per #[Route] component), and one per JSON
// endpoint (#[Route] on a plain function). A route your
// app declares for the same URL wins, since app routes load after this file. After `php artisan route:cache`,
// new pages appear when you cache again (`php artisan optimize` does both).
(static function (): void {
    if (config('lyn.pages.enabled', true) === false) {
        return; // turns endpoints off too
    }
    try {
        $routes = \Lyn\Laravel\LynServiceProvider::container(Project::class)->routes();
    } catch (Throwable $e) {
        if (\Lyn\Laravel\LynServiceProvider::container()->runningInConsole()) {
            return; // artisan keeps working; `php artisan lyn:check` shows the problem
        }
        throw $e;
    }
    // JSON endpoints: #[Route] on plain functions
    $apiMiddleware = config('lyn.api.middleware', ['api']);
    foreach ($routes->endpoints() as $endpoint) {
        Route::match($endpoint->method === 'GET' ? ['GET', 'HEAD'] : [$endpoint->method], $endpoint->path, EndpointController::class)
            ->middleware($apiMiddleware);
    }
    $middleware = config('lyn.pages.middleware', ['web']);
    foreach ($routes->all() as $page) {
        Route::get($page->path, PageController::class)->middleware($middleware);
    }
    $broken = \Lyn\Laravel\LynServiceProvider::hmrEnabled()
        && \Lyn\Laravel\LynServiceProvider::container(Project::class)->brokenFiles() !== [];
    if ($routes->notFound() !== null || $broken) {
        // (in development, the address may be that of a page that doesn't compile: the error page says why)
        // URLs no route matches render NotFound.lyn (an app's own Route::fallback() replaces this)
        Route::fallback(PageController::class)->middleware($middleware);
    }
})();

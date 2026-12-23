<?php

return [

    /*
    | Where your .lyn files live, and the namespace each folder maps to. With a namespace, files must
    | declare the namespace of their folder (resources/lyn/Cart/Cart.lyn => App\Ui\Cart), the way
    | PSR-4 works for classes. Use null for a folder without that rule.
    |
    | Editors find resources/lyn => App\Ui on their own. If you change this, put the same folders in a
    | lyn.json at the app root instead ({"sources": {"resources/lyn": "App\\Ui", "modules/Billing/ui":
    | "Billing\\Ui"}}): when that file exists it is used here, by editors, and by vendor/bin/lyn.
    */
    'sources' => [
        resource_path('lyn') => 'App\\Ui',
    ],

    // The files `php artisan make:lyn` and the other generators write: 'lyn' or 'lphp'. Both are read, side by side.
    'extension' => 'lyn',

    // Compiled PHP and the manifest. `php artisan lyn:clear` empties it.
    'cache' => storage_path('framework/lyn'),

    /*
    | Check the sources for changes on every request that renders a component. null: yes, until
    | `php artisan lyn:cache` (or `php artisan optimize`) freezes the cache for production.
    */
    'watch' => env('LYN_WATCH'),

    /*
    | Pages: each component in resources/lyn/Pages gets a URL from its file (Index.lyn => /,
    | Blog/Post.lyn with Post(string $slug) => /blog/post/{slug}), or from #[Route('/path')]. Layout.lyn
    | wraps the pages of its folder. Ignored when lyn.json exists: put "pages" and "navigation" there.
    */
    'pages' => [
        'enabled' => true,

        // null: resources/lyn/Pages if it exists (the first source folder's Pages). false: none.
        'folder' => null,

        // 'spa': the first visit is server-rendered, then links swap the page in place (the layout and its
        // islands stay). 'ssr': every link is a full page load. Links with data-reload always reload.
        'navigation' => 'spa',

        'middleware' => ['web'],
    ],

    /*
    | Hot reloading: open pages watch the .lyn files, Blade views and public/ stylesheets. Lyn pages update in
    | place and keep their state; other pages reload. null: on when APP_ENV=local and APP_DEBUG=true.
    */
    'hmr' => env('LYN_HMR'),

    /*
    | JSON endpoints: plain functions with #[Route('/api/x')] or #[Route('/api/x', method: 'POST')]. `api`
    | has no session and no CSRF check (POST, PUT and PATCH endpoints only take JSON, which a form on
    | another site can't send). Use ['web'] to give them the session and auth() of the signed-in user; then
    | send the X-CSRF-TOKEN header with POST, PUT, PATCH and DELETE requests, as Lyn's server functions do.
    */
    'api' => [
        'middleware' => ['api'],
    ],

    'rpc' => [
        // Event handlers call server functions here.
        'path' => '/_lyn/rpc',

        // `web` gives server functions the session, auth() and CSRF protection. Add `auth` to require a
        // signed-in user for every server function, or check permissions inside each one (Gate::authorize).
        'middleware' => ['web'],

        // Send exception messages to the browser. Never in production.
        'debug' => env('LYN_DEBUG', env('APP_DEBUG', false)),
    ],

    'assets' => [
        // The browser runtime is served here (with a version for long-term caching).
        'path' => '/_lyn/lyn.js',

        // Put the runtime inline in the page instead of serving it.
        'inline' => false,

        // Add the scripts to HTML responses that render interactive components, before </body>.
        // Turn off to place them yourself with @lynScripts.
        'inject' => true,

        // Send components' browser code readable, each component its own script with a source map, so
        // DevTools lists the .lyn files and stops on their lines. The maps hold the source of the components
        // and functions the code came from, server code in them included: never in production.
        'debug' => env('LYN_DEBUG', env('APP_DEBUG', false)),
    ],

];

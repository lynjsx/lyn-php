<?php

declare(strict_types=1);

namespace Lyn\Http;

use Closure;
use Lyn\Admin\AdminPanel;
use Lyn\Db\Db;
use Lyn\Dev\ErrorPage;
use Lyn\Dev\Hmr;
use Lyn\Dev\Profiler;
use Lyn\Dev\Studio;
use Lyn\Integration\Islands;
use Lyn\Live\Live;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Project;
use Lyn\Routing\Endpoints;
use Lyn\Routing\Pages;
use Lyn\Runtime\RpcRequest;
use Lyn\Runtime\ServerRegistry;
use Throwable;

/**
 * A whole Lyn app without a framework: pages, JSON endpoints, server functions and the browser runtime.
 *
 *     // public/index.php
 *     require __DIR__ . '/../vendor/autoload.php';
 *     \Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')
 *         ->use(new \Lyn\Http\SecurityHeaders())
 *         ->run();
 */
final class App
{
    private readonly Islands $islands;
    private readonly Pages $pages;
    private readonly Endpoints $endpoints;
    private ?Hmr $hmr = null;
    private ?Studio $studio = null;
    private ?AdminPanel $admin = null;
    private ?Profiler $profiler = null;

    /** @var list<callable|string> */
    private array $middlewares = [];

    /** Whether responses get SecurityHeaders::defaults() (see withoutSecurityHeaders()) */
    private bool $securityHeaders = true;

    public function __construct(
        private readonly Project $project,
        private readonly string $rpcPath = '/_lyn/rpc',
        private readonly string $runtimePath = '/_lyn/lyn.js',
        string $lang = 'en',
    ) {
        if (!ErrorPage::onDevServer()) {
            \Lyn\Config\Env::builtForProduction($project->wasFrozen(...)); // (`lyn serve` is for development, whatever the cache)
        }
        $project->runBootstrap();
        // #[RateLimit] counts in files under the cache folder unless the bootstrap chose a place: PHP-FPM and
        // `php -S` forget memory between requests
        \Lyn\Auth\RateLimiter::useDefaultDirectory($project->cacheDir() . '/ratelimit');
        $this->islands = new Islands($project, $rpcPath, $runtimePath);
        $this->pages = new Pages($this->islands, $lang);
        $this->endpoints = new Endpoints($this->islands);
    }

    public static function fromConfig(string $lynJson): self
    {
        return new self(Project::fromConfigFile($lynJson));
    }

    /**
     * Registers one or more global HTTP middlewares:
     *     $app->use(new SecurityHeaders(), fn(Request $req, Closure $next) => $next($req));
     */
    public function use(callable|string ...$middlewares): self
    {
        foreach ($middlewares as $mw) {
            $this->middlewares[] = $mw;
        }
        return $this;
    }

    /**
     * Development: hot reloading + Lyn Studio UI (/_lyn/studio) + SQL/Request profiler + pretty error page.
     * `lyn serve` turns this on automatically.
     */
    public function hot(?string $publicDir = null): self
    {
        self::refuseInProduction('Hot reloading ($app->hot())');
        $this->hmr = new Hmr($this->project, $publicDir);
        $this->islands->hmr(Hmr::PATH);
        $this->studio();
        if ($this->admin === null) {
            $this->admin = new AdminPanel(
                project: $this->project,
                title: $this->adminTitle(),
                allowLoopbackDev: true,
                rpcPath: $this->rpcPath,
                studioUrl: fn (): ?string => $this->studio !== null ? Studio::PREFIX : null,
                development: true,
            );
        }
        return $this;
    }

    /**
     * Enables the Application Admin Console at `/_lyn/admin` (works in both development and production).
     *
     * Discovers all app admin endpoints (#[Route]), RPC server functions, #[Admin]-annotated functions,
     * and programmatically registered handlers (Admin::register()), grouped into tabs by type, with
     * built-in login (`/_lyn/admin/login`, `POST /_lyn/admin/api/login`, `POST /_lyn/admin/api/logout`).
     *
     * In production (`APP_ENV=production`), at least one of `$guard`, `$ability`, `$authenticate`, or
     * `LYN_ADMIN_PASSWORD` / `LYN_ADMIN_PASSWORD_HASH` MUST be configured (fail-closed).
     *
     * @param (callable(Request): bool)|null $guard explicit access predicate (must return true)
     * @param string|null $ability Auth::can($ability) gate required to access `/_lyn/admin`
     * @param (callable(string, string, Request): (array<string, mixed>|bool|null))|null $authenticate custom login verifier
     * @param list<string> $allowedHosts extra Host names accepted in loopback dev mode or alongside $guard
     */
    public function admin(
        ?callable $guard = null,
        ?string $ability = null,
        ?callable $authenticate = null,
        ?string $title = null,
        bool $builtInLogin = true,
        ?bool $requireLogin = null,
        bool $autoDiscover = true,
        bool $includeAll = false,
        array $allowedHosts = [],
        string $prefix = AdminPanel::PREFIX,
    ): self {
        if ($guard === null && $ability === null && $authenticate === null && !AdminPanel::hasEnvCredentials()) {
            self::refuseInProduction('Unguarded Lyn Admin ($app->admin() without guard, ability, authenticate, or LYN_ADMIN_PASSWORD)');
        }
        $this->admin = new AdminPanel(
            project: $this->project,
            // Default: "name" in lyn.json
            title: $title ?? $this->adminTitle(),
            guard: $guard !== null ? Closure::fromCallable($guard) : null,
            ability: $ability,
            authenticate: $authenticate !== null ? Closure::fromCallable($authenticate) : null,
            builtInLogin: $builtInLogin,
            requireLogin: $requireLogin,
            autoDiscover: $autoDiscover,
            includeAll: $includeAll,
            allowLoopbackDev: $guard === null && $ability === null && $authenticate === null && !AdminPanel::hasEnvCredentials(),
            allowedHosts: $allowedHosts,
            prefix: $prefix,
            rpcPath: $this->rpcPath,
            studioUrl: fn (): ?string => $this->studio !== null ? Studio::PREFIX : null,
            development: fn (): bool => $this->hmr !== null, // (hot() may be called before or after admin())
        );
        return $this;
    }

    /** "<name in lyn.json> Admin", or "Lyn Admin" */
    private function adminTitle(): string
    {
        $name = $this->project->name();
        return $name !== null ? $name . ' Admin' : 'Lyn Admin';
    }

    /**
     * Enables the Lyn Studio developer management UI at `/_lyn/studio`.
     * Never enabled in production by default; pass a $guard callable to restrict access if enabled manually.
     *
     * Studio answers only to localhost, *.localhost and IP addresses (against DNS rebinding); $allowedHosts
     * adds names, such as `myapp.test`. With a $guard, $allowedHosts (when given) are the only names it
     * answers to. `LYN_STUDIO_HOSTS` in .env does the same, comma-separated.
     *
     * @param (callable(Request): bool)|null $guard
     * @param list<string> $allowedHosts
     */
    public function studio(?callable $guard = null, ?string $migrationsDir = null, array $allowedHosts = []): self
    {
        self::refuseInProduction('Lyn Studio ($app->studio())');
        $this->profiler ??= new Profiler($this->project->cacheDir());
        $this->studio = new Studio(
            $this->project,
            $this->profiler,
            // "migrations" in lyn.json, else database/migrations
            $migrationsDir ?? $this->project->migrationsDir(),
            $guard !== null ? Closure::fromCallable($guard) : null,
            fn (): array => $this->describeMiddlewares(),
            $allowedHosts,
        );
        Db::enableQueryLog(true);
        return $this;
    }

    /** @return list<string> human-readable names of registered global middlewares */
    public function describeMiddlewares(): array
    {
        $out = [];
        foreach ($this->middlewares as $mw) {
            if (is_string($mw)) {
                $out[] = $mw;
            } elseif (is_object($mw)) {
                $out[] = $mw instanceof Closure ? 'Closure' : get_class($mw);
            } else {
                $out[] = 'callable';
            }
        }
        return $out;
    }

    public function project(): Project
    {
        return $this->project;
    }

    /**
     * Handles the current request from PHP's globals and sends the response. An exception nothing answered
     * is logged (ServerRegistry's logger, else error_log) and the visitor gets a plain 500 page: with
     * display_errors on, PHP would print its message and stack trace with status 200. In debug mode, or with
     * hot() for a visitor at this computer, it is thrown, for PHP and the error page to show.
     */
    public function run(): void
    {
        if ($this->studio !== null) {
            \Lyn\Dev\ActivityStore::keepIn($this->project->cacheDir()); // the app's mails, for Studio's page
        }
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        try {
            if ($this->middlewares === [] && $this->profiler === null && Request::pathOf($uri) === $this->rpcPath) {
                $response = $this->withSecurityHeaders($this->rpc(RpcRequest::fromGlobals(ServerRegistry::maxBodyBytes())));
            } else {
                // PHP reads a multipart POST itself, but a PUT or PATCH upload arrives whole in php://input: read
                // it up to the endpoint's own limit, not the 1 MB of server function calls, which would cut it
                $limit = Endpoints::maxBodyBytes((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
                $request = RpcRequest::fromGlobals($limit);
                $response = $this->handle($method, $uri, $request->headers, $request->body);
            }
        } catch (Throwable $e) {
            if (ServerRegistry::isDebug() || ($this->hmr !== null && ErrorPage::isAllowed())) {
                throw $e;
            }
            ServerRegistry::report($e, $method . ' ' . Request::pathOf($uri));
            $response = $this->hmr !== null || ErrorPage::onDevServer() ? $this->withSecurityHeaders(ErrorPage::plain()) : new Response(500, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
            ] + SecurityHeaders::defaults(), "<!DOCTYPE html>\n<html lang=\"en\">\n<head><meta charset=\"utf-8\"><title>Server error</title></head>\n"
                . "<body><h1>Something went wrong</h1><p>The error has been logged. Please try again later.</p></body>\n</html>\n");
        }
        $response->send();
    }

    /** hot() and studio() let anyone who reaches them read the code and the database: never in production. */
    private static function refuseInProduction(string $what): void
    {
        if (\Lyn\Config\Env::isProduction()) {
            $why = \Lyn\Config\Env::unknownStage() ?? 'APP_ENV is production (or LYN_ENV)';
            throw new \LogicException("{$what} is for development, and {$why}."
                . ' Remove the call from the production entry point (or set APP_ENV to something else where you develop).');
        }
    }

    /**
     * @param array<string, string> $headers lowercase names, for server functions and JSON endpoints
     */
    public function handle(string $method, string $uri, array $headers = [], string $body = ''): Response
    {
        \Lyn\Auth::startRequest();
        $path = Request::pathOf($uri);
        parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);
        if ($this->studio !== null && $this->studio->handles($path)) {
            // The address that connected, never one from X-Forwarded-For: Studio's localhost check relies on it
            $req = new Request($method, $uri, $query, $headers, $body, [], (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
            return $this->studio->handle($req);
        }
        if ($this->hmr !== null && $path === Hmr::PATH) {
            // A dev endpoint: Studio's Host and same-site checks, and answered before the app's middleware, so an
            // app-wide CORS policy doesn't open it to other sites
            $req = new Request($method, $uri, $query, $headers, $body, [], (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
            return $this->studio?->refuseRequest($req) ?? $this->hmr->response($headers['accept'] ?? '');
        }

        // Cookies come from the Cookie header, the address from REMOTE_ADDR (or X-Forwarded-For from a trusted
        // proxy): middleware, endpoints and #[RateLimit] all see the same request
        $request = new Request($method, $uri, $query, $headers, $body, [], Request::clientIp());
        return $this->withSecurityHeaders(self::keepPrivate(\Lyn\Permissions::forRequest(fn (): Response => $this->handleRequest($request, $path))), $request);
    }

    /**
     * Leaves out the security headers App adds by default (SecurityHeaders::defaults(), and HSTS over HTTPS), for
     * an app whose web server or proxy sets them. To change some of them instead, register your own:
     * `$app->use(new SecurityHeaders(['X-Frame-Options' => '']))`.
     */
    public function withoutSecurityHeaders(): self
    {
        $this->securityHeaders = false;
        return $this;
    }

    /**
     * A response made for a signed-in visitor is theirs: without a Cache-Control of its own, a CDN or proxy set to
     * cache pages would give it to the next visitor. (no-cache: the browser asks again, so signing out shows.)
     */
    private static function keepPrivate(Response $response): Response
    {
        if (!\Lyn\Auth::userWasUsed()) {
            return $response;
        }
        foreach ([...array_keys($response->headers), ...headers_list()] as $header) {
            if (preg_match('/^Cache-Control(:|$)/i', (string) $header) === 1) {
                return $response; // the app's choice, or what PHP sends with a session (no-store)
            }
        }
        return new Response($response->status, $response->headers + ['Cache-Control' => 'private, no-cache'], $response->body);
    }

    /** The default security headers, unless turned off or the app registered its own SecurityHeaders. */
    private function withSecurityHeaders(Response $response, ?Request $request = null): Response
    {
        if (!$this->securityHeaders) {
            return $response;
        }
        foreach ($this->middlewares as $mw) {
            if ($mw instanceof SecurityHeaders || (is_string($mw) && ltrim($mw, '\\') === SecurityHeaders::class)) {
                return $response;
            }
        }
        return (new SecurityHeaders())($request ?? new Request('GET', '/'), static fn (): Response => $response);
    }

    private function handleRequest(Request $request, string $path): Response
    {
        if ($this->middlewares === [] && $this->profiler === null) {
            return $this->dispatchCore($request);
        }

        $start = hrtime(true);
        if ($this->profiler !== null) {
            Db::flushQueryLog();
        }

        try {
            $response = $this->middlewares !== []
                ? Pipeline::run($request, $this->middlewares, fn (Request $req): Response => $this->dispatchCore($req))
                : $this->dispatchCore($request);

            if ($this->profiler !== null && $path !== Hmr::PATH && $path !== $this->runtimePath) {
                $ms = (hrtime(true) - $start) / 1e6;
                $this->profiler->recordRequest($request, $response, $ms, Db::queryLog(), $this->resolveRouteInfo($request));
            }
            return $response;
        } catch (Throwable $e) {
            if ($this->profiler !== null) {
                $ms = (hrtime(true) - $start) / 1e6;
                $this->profiler->recordException($e, $this->project, $request, $ms, Db::queryLog(), $this->resolveRouteInfo($request));
            }
            if ($this->hmr !== null && !$e instanceof \Lyn\Compiler\CompileError) {
                return ErrorPage::render($e, $this->project, $request, Db::queryLog());
            }
            throw $e;
        }
    }

    /** @param array<string, string> $headers lowercase names */
    private function handleLive(string $method, string $uri, array $headers = []): Response
    {
        if (strtoupper($method) !== 'GET') {
            return Response::json(['error' => 'Method Not Allowed'], 405, ['Allow' => 'GET']);
        }
        $this->project->boot();
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $rawChannels = isset($query['channels']) && is_string($query['channels']) ? $query['channels'] : '';
        $channels = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $rawChannels)),
            static fn (string $c): bool => $c !== '',
        )));
        if ($channels === []) {
            return Response::json(['error' => 'Specify at least one channel'], 400);
        }
        if (count($channels) > 32) {
            return Response::json(['error' => 'Too many channels (max 32)'], 400);
        }

        $user = \Lyn\Auth::user();
        foreach ($channels as $ch) {
            if (!Live::canSubscribe($ch, $user)) {
                return Response::json(['error' => "Forbidden channel: {$ch}"], 403);
            }
        }

        $since = isset($query['since']) && is_numeric($query['since']) ? max(0, (int) $query['since']) : 0;
        if ($since === 0 && isset($headers['last-event-id']) && is_numeric($headers['last-event-id'])) {
            $since = max(0, (int) $headers['last-event-id']);
        }
        $data = Live::since($channels, $since);
        $hub = Live::hubConnectionFor($channels);

        // Native SSE response mode (`GET /_lyn/live?stream=1&channels=...` or `Accept: text/event-stream`)
        $wantsSse = (($query['stream'] ?? '') === '1')
            || str_contains(strtolower((string) ($headers['accept'] ?? '')), 'text/event-stream');
        if ($wantsSse) {
            $sse = "retry: 1500\n";
            foreach ($data['events'] as $ev) {
                $sse .= "id: {$ev['id']}\n";
                $sse .= 'data: ' . json_encode($ev, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n";
            }
            if ($data['events'] === []) {
                $sse .= ": cursor {$data['cursor']}\n\n";
            }
            return new Response(200, [
                'Content-Type' => 'text/event-stream; charset=utf-8',
                'Cache-Control' => 'no-cache, no-store',
                'X-Accel-Buffering' => 'no',
            ], $sse);
        }

        $etag = 'W/"live-' . $data['cursor'] . '"';

        if ($hub === null && $data['events'] === [] && ($headers['if-none-match'] ?? null) === $etag) {
            return new Response(304, [
                'ETag' => $etag,
                'Cache-Control' => 'no-store',
            ], '');
        }

        if ($hub !== null) {
            $data['hub'] = $hub['hub'];
            if (isset($hub['token'])) {
                $data['token'] = $hub['token'];
            }
            if (isset($hub['hubUrl'])) {
                $data['hubUrl'] = $hub['hubUrl'];
            }
        }

        return Response::json($data, 200, ['ETag' => $etag]);
    }

    /** @return array<string, mixed>|null */
    private function resolveRouteInfo(Request $request): ?array
    {
        if ($request->path === $this->rpcPath) {
            $json = $request->json();
            return [
                'kind' => 'rpc',
                'handler' => is_array($json) && is_string($json['fn'] ?? null) ? $json['fn'] : 'batch',
                'params' => [],
            ];
        }
        try {
            $routes = $this->project->routes();
            $epMatches = $routes->matchEndpoints($request->path);
            $wanted = $request->method === 'HEAD' ? 'GET' : $request->method;
            if (isset($epMatches[$wanted])) {
                [$ep, $params] = $epMatches[$wanted];
                return [
                    'kind' => 'endpoint',
                    'pattern' => $ep->path,
                    'handler' => $ep->function,
                    'params' => $params,
                ];
            }
            $pageMatch = $routes->match($request->path, $request->query);
            if ($pageMatch !== null) {
                [$page, $params] = $pageMatch;
                return [
                    'kind' => 'page',
                    'pattern' => $page->path,
                    'handler' => $page->component,
                    'params' => $params,
                ];
            }
        } catch (Throwable) {
            // ignore route inspection errors during profiling
        }
        return null;
    }

    private function dispatchCore(Request $request): Response
    {
        \Lyn\Service\Mesh::bootFromEnv();
        $method = $request->method;
        $uri = $request->uri;
        $headers = $request->headers;
        $path = $request->path;
        if ($path === $this->rpcPath) {
            // Server functions' #[Middleware] see this request (its cookies, Authorization header and body)
            return Attributes::withRequest($request, fn (): Response => $this->rpc(new RpcRequest($method, $headers, $request->body)));
        }
        if ($this->admin !== null && $this->admin->handles($path)) {
            return $this->admin->handle($request, (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
        }
        if ($path === Live::PATH) {
            return $this->handleLive($method, $uri, $headers);
        }
        if ($path === $this->runtimePath) {
            parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
            $part = isset($query['part']) && is_string($query['part']) ? $query['part'] : null;
            if (!BrowserRuntime::isPart($part)) {
                return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
            }
            $current = ($query['v'] ?? null) === Islands::runtimeVersion($this->project->cacheDir());
            return new Response(200, [
                'Content-Type' => 'application/javascript; charset=utf-8',
                'Cache-Control' => $current ? 'public, max-age=31536000, immutable' : 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
            ], Islands::runtimeSource($part));
        }
        if ($this->hmr === null) {
            return $this->route($request);
        }
        // Development: say where the time went (bringing the cache up to date, then rendering), in a
        // Server-Timing header the browser's dev tools and the hot reloader read
        $start = hrtime(true);
        $this->project->refresh();
        $compiled = count($this->project->recompiled());
        $refreshed = hrtime(true);
        if ($this->profiler !== null && ($compiled > 0 || $this->profiler->lastCompile() === null)) {
            $this->profiler->recordCompile(($refreshed - $start) / 1e6, $compiled, count($this->project->files()));
        }
        $response = $this->route($request);
        $done = hrtime(true);
        $ms = static fn (int $ns): string => number_format($ns / 1e6, 1, '.', '');
        return new Response($response->status, $response->headers + [
            'Server-Timing' => sprintf('lyn-compile;dur=%s;desc="%d file%s", lyn-render;dur=%s',
                $ms($refreshed - $start), $compiled, $compiled === 1 ? '' : 's', $ms($done - $refreshed)),
        ], $response->body);
    }

    /** A JSON endpoint if one answers, otherwise a page. */
    private function route(Request $request): Response
    {
        return $this->endpoints->handle($request->method, $request->path, $request->query, $request->headers, $request->body, $request)
            ?? $this->pages->handle($request->method, $request->uri, $request->query, $request);
    }

    private function rpc(RpcRequest $request): Response
    {
        $this->project->boot();
        $response = ServerRegistry::handle($request);
        return new Response($response['status'], [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ] + $response['headers'], ServerRegistry::encodeBody($response));
    }
}

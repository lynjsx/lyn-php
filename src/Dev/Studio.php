<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Closure;
use Lyn\Auth;
use Lyn\Cache\Cache;
use Lyn\Cache\Listing;
use Lyn\Cli\UiScaffold;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Db\Schema;
use Lyn\Http\Attributes;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;
use Lyn\Queue\Job;
use Lyn\Queue\Queue;
use Lyn\Ui\RemoteRegistry;
use Lyn\Ui\UiKit;
use Throwable;

/**
 * Lyn Studio: built-in, zero-dependency UI management dashboard served at `/_lyn/studio` in dev mode.
 *
 * Provides:
 *  - Overview & masked `.env` inspector
 *  - Routes, JSON Endpoints & Server Functions explorer + live interactive API/RPC Playground
 *  - Database table browser, SQL query runner, and one-click Migration runner/rollback
 *  - Live Request & SQL Query Profiler
 *  - On-demand `lyn check` Diagnostics panel
 *
 * Security: disabled in production by default; mutating Studio API calls require POST + X-Lyn-Studio: 1
 * + same-origin verification. Calls that fetch remote components also need X-Lyn-Studio: 1, and the remote
 * demo page (which runs the fetched code) needs Sec-Fetch-Site: same-origin.
 */
final class Studio
{
    public const PREFIX = '/_lyn/studio';
    public const HEADER = 'X-Lyn-Studio';

    /** Extra host names Studio answers to, comma-separated (for `lyn serve`, which calls `$app->hot()` itself) */
    public const HOSTS_ENV = 'LYN_STUDIO_HOSTS';

    /**
     * @param (Closure(): list<string>)|null $globalMiddlewares
     * @param list<string> $allowedHosts host names Studio answers to besides localhost, *.localhost and IP
     *     addresses (with a guard: the only ones it answers to, when given)
     */
    public function __construct(
        private readonly Project $project,
        private readonly Profiler $profiler,
        private readonly ?string $migrationsDir = null,
        private readonly ?Closure $guard = null,
        private readonly ?Closure $globalMiddlewares = null,
        private readonly array $allowedHosts = [],
    ) {
    }

    public function handles(string $path): bool
    {
        return $path === self::PREFIX || str_starts_with($path, self::PREFIX . '/');
    }

    public function handle(Request $request): Response
    {
        $refused = $this->refuseRequest($request);
        if ($refused !== null) {
            return $refused;
        }
        if ($this->guard !== null) {
            // Only true lets a request in: a guard returning null or a user (fn () => Auth::user()) must not
            // open Studio, which can run SQL and impersonate users, to guests
            if (($this->guard)($request) !== true) {
                return Response::json(['error' => 'Forbidden'], 403);
            }
        } elseif (!self::isLoopbackIp($request->ip)) {
            return Response::json(['error' => 'Lyn Studio is restricted to localhost unless an explicit guard is configured'], 403);
        }

        $sub = substr($request->path, strlen(self::PREFIX));
        if ($sub === '' || $sub === '/') {
            return new Response(200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
                'X-Frame-Options' => 'DENY',
                'Referrer-Policy' => 'no-referrer',
            ], self::renderHtml());
        }

        if (str_starts_with($sub, '/api/')) {
            return $this->handleApi(substr($sub, 5), $request);
        }

        return Response::text('Not Found', 404);
    }

    private function handleApi(string $action, Request $request): Response
    {
        try {
            return match ($action) {
                'overview' => $this->apiOverview(),
                'routes' => $this->apiRoutes(),
                'graph' => $this->apiGraph(),
                'services' => Response::json([
                    'self' => \Lyn\Service\Mesh::selfName(),
                    'services' => \Lyn\Service\Mesh::services(),
                ]),
                'middlewares' => $this->apiMiddlewares(),
                'impersonation' => $this->apiImpersonation(),
                'impersonation/start' => $this->requireMutation($request, fn (): Response => $this->apiImpersonateStart($request)),
                'impersonation/stop' => $this->requireMutation($request, fn (): Response => $this->apiImpersonateStop()),
                // A secret's full value: a POST from Studio's own page only, so no other site can read it
                'env/reveal' => $this->requireMutation($request, fn (): Response => $this->apiEnvReveal($request)),
                'db/tables' => $this->apiDbTables(),
                'db/rows' => $this->apiDbRows($request),
                'db/query' => $this->requireMutation($request, fn (): Response => $this->apiDbQuery($request)),
                'migrations' => $this->apiMigrations(),
                'migrations/run' => $this->requireMutation($request, fn (): Response => $this->apiMigrationsRun()),
                'migrations/rollback' => $this->requireMutation($request, fn (): Response => $this->apiMigrationsRollback()),
                'queue' => $this->apiQueue(),
                'queue/work' => $this->requireMutation($request, fn (): Response => $this->apiQueueWork($request)),
                'queue/retry' => $this->requireMutation($request, fn (): Response => $this->apiQueueRetry($request)),
                'queue/forget' => $this->requireMutation($request, fn (): Response => $this->apiQueueForget($request)),
                'cache' => $this->apiCache(),
                'cache/forget' => $this->requireMutation($request, fn (): Response => $this->apiCacheForget($request)),
                'cache/flush' => $this->requireMutation($request, static fn (): Response => Response::json(['ok' => Cache::flush()])),
                'profiler' => Response::json(['entries' => $this->profiler->entries()]),
                'profiler/clear' => $this->requireMutation($request, function (): Response {
                    $this->profiler->clear();
                    return Response::json(['ok' => true]);
                }),
                'ui/catalog' => $this->apiUiCatalog(),
                // These fetch code from GitHub (and the demo runs it), so a GET from another site must not
                // reach them: an <img> or <script> on any page can send one to 127.0.0.1.
                'ui/remote' => $this->requireStudioCall($request, fn (): Response => $this->apiUiRemote($request)),
                'ui/remote/preview' => $this->requireStudioCall($request, fn (): Response => $this->apiUiRemotePreview($request)),
                'ui/remote/demo' => $this->requireSameOriginFrame($request, fn (): Response => $this->apiUiRemoteDemo($request)),
                'ui/remote/install' => $this->requireMutation($request, fn (): Response => $this->apiUiRemoteInstall($request)),
                'ui/add' => $this->requireMutation($request, fn (): Response => $this->apiUiAdd($request)),
                'ui/crud' => $this->requireMutation($request, fn (): Response => $this->apiUiCrud($request)),
                'ui/export' => $this->requireMutation($request, fn (): Response => $this->apiUiExport($request)),
                'ui/install' => $this->requireMutation($request, fn (): Response => $this->apiUiInstall($request)),
                'diagnostics' => $this->apiDiagnostics(),
                default => Response::json(['error' => 'Unknown studio endpoint'], 404),
            };
        } catch (Throwable $e) {
            return Response::json(['error' => $e->getMessage()], 500);
        }
    }

    private function requireMutation(Request $request, Closure $fn): Response
    {
        if ($request->method !== 'POST') {
            return Response::json(['error' => 'Method Not Allowed'], 405, ['Allow' => 'POST']);
        }
        return $this->requireStudioCall($request, $fn);
    }

    /**
     * A call made by Studio's own page: it carries the X-Lyn-Studio header, which another site can't add to a
     * cross-site request without a CORS preflight that Studio never answers, and nothing says it came from
     * another site.
     */
    private function requireStudioCall(Request $request, Closure $fn): Response
    {
        if ($request->header(self::HEADER) !== '1') {
            return Response::json(['error' => 'Missing ' . self::HEADER . ' header'], 403);
        }
        $site = $request->header('sec-fetch-site');
        if ($site !== null && !in_array(strtolower($site), ['same-origin', 'none'], true)) {
            return Response::json(['error' => 'Cross-site requests to Lyn Studio are not allowed'], 403);
        }
        $error = self::crossOriginError($request);
        return $error ?? $fn();
    }

    /**
     * A page that Studio loads into its own iframe, which can't carry a header: the browser must say the
     * request came from the same origin. Without Sec-Fetch-Site (a browser too old to send it, or a script
     * that isn't a browser) the page is refused rather than trusted, because it runs code.
     */
    private function requireSameOriginFrame(Request $request, Closure $fn): Response
    {
        if (strtolower((string) $request->header('sec-fetch-site')) !== 'same-origin') {
            return Response::text('Lyn Studio only shows this page inside Studio itself (it needs a browser that sends Sec-Fetch-Site: same-origin).', 403);
        }
        $error = self::crossOriginError($request);
        return $error ?? $fn();
    }

    private static function crossOriginError(Request $request): ?Response
    {
        $origin = $request->header('origin');
        if ($origin === null || $origin === 'null') {
            return null;
        }
        $originHost = self::hostOf($origin);
        $host = strtolower((string) $request->header('host'));
        if ($originHost === null || $host === '' || $originHost !== self::normalizeHost($host, $origin)) {
            return Response::json(['error' => 'Cross-origin requests to Lyn Studio are not allowed'], 403);
        }
        return null;
    }

    /**
     * DNS rebinding: a page on attacker.example re-points its own name at 127.0.0.1, so its requests reach
     * Studio from a loopback address and count as same-origin (Origin and Host are both attacker.example).
     * Only the Host header gives it away, so Studio answers only to names that can't be re-pointed: localhost,
     * *.localhost (browsers resolve those to loopback themselves), IP addresses (no DNS at all), and names the
     * developer allowed. Behind a guard (Studio opened to a real domain), Host is checked only when allowed
     * hosts are configured.
     */
    /**
     * Why a request to Studio or another dev endpoint (the hot reloader's /_lyn/hmr) is refused, or null: a Host
     * that DNS rebinding could use (see hostError()), or a request the browser says another site sent
     * (Sec-Fetch-Site: cross-site, or an Origin that isn't this host). Studio's mutations check more.
     */
    public function refuseRequest(Request $request): ?Response
    {
        $refused = $this->hostError($request);
        if ($refused !== null) {
            return $refused;
        }
        if (strtolower(trim((string) $request->header('sec-fetch-site'))) === 'cross-site') {
            return Response::json(['error' => 'Lyn dev tools do not answer requests from other sites. Open the URL directly.'], 403);
        }
        return self::crossOriginError($request);
    }

    private function hostError(Request $request): ?Response
    {
        $allowed = $this->allowedHostNames();
        if ($this->guard !== null && $allowed === []) {
            return null;
        }
        $raw = $request->header('host');
        if ($raw === null || trim($raw) === '') {
            // Every browser sends Host, so a request without one isn't a rebinding page
            return null;
        }
        $name = self::hostName($raw);
        if ($name !== null && in_array($name, $allowed, true)) {
            return null;
        }
        if ($name !== null && $this->guard === null
            && ($name === 'localhost' || str_ends_with($name, '.localhost') || filter_var($name, FILTER_VALIDATE_IP) !== false)) {
            return null;
        }
        $shown = $name ?? trim($raw);
        return Response::json([
            'error' => "Lyn Studio doesn't answer to the host name '{$shown}': only to localhost, *.localhost, IP addresses"
                . ' and the names you allow, so that a page on another site can\'t reach it through DNS rebinding.'
                . ' To open Studio at this name, add ' . self::HOSTS_ENV . "={$shown} to .env"
                . ' (or pass allowedHosts to $app->studio()).',
        ], 403);
    }

    /** @return list<string> */
    private function allowedHostNames(): array
    {
        // .env's value, and the process environment's (where `lyn serve --host=<name>` puts its name)
        $all = $this->allowedHosts;
        foreach ([\Lyn\Config\Env::get(self::HOSTS_ENV), getenv(self::HOSTS_ENV)] as $list) {
            if (is_string($list)) {
                $all = array_merge($all, explode(',', $list));
            }
        }
        $names = [];
        foreach ($all as $host) {
            $name = is_string($host) && trim($host) !== '' ? self::hostName($host) : null;
            if ($name !== null) {
                $names[] = $name;
            }
        }
        return array_values(array_unique($names));
    }

    /** The name in a Host header, lowercased, without its port or IPv6 brackets: "[::1]:8080" is "::1" */
    private static function hostName(string $host): ?string
    {
        $host = strtolower(trim($host));
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');
            return $end === false || $end === 1 ? null : substr($host, 1, $end - 1);
        }
        if (substr_count($host, ':') > 1) {
            return $host; // a bare IPv6 address
        }
        $colon = strrpos($host, ':');
        if ($colon !== false) {
            $host = substr($host, 0, $colon);
        }
        return $host === '' ? null : $host;
    }

    private static function isLoopbackIp(string $ip): bool
    {
        return in_array(strtolower(trim($ip)), ['127.0.0.1', '::1', 'localhost'], true);
    }

    private static function hostOf(string $origin): ?string
    {
        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        $scheme = strtolower($parts['scheme'] ?? 'http');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        return "{$host}:{$port}";
    }

    private static function normalizeHost(string $host, string $origin): string
    {
        if (preg_match('/:\d+$/', $host) && !str_starts_with($host, '[')) {
            return $host;
        }
        if (str_starts_with($host, '[') && preg_match('/\]:\d+$/', $host)) {
            return $host;
        }
        $scheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
        return $host . ':' . ($scheme === 'https' ? 443 : 80);
    }

    private function apiOverview(): Response
    {
        $t0 = hrtime(true);
        $this->project->refresh();
        $refreshMs = round((hrtime(true) - $t0) / 1e6, 2);
        $recompiled = count($this->project->recompiled());
        $totalFiles = count($this->project->files());
        if ($recompiled > 0 || $this->profiler->lastCompile() === null) {
            $this->profiler->recordCompile($refreshMs, $recompiled, $totalFiles);
        }

        $routes = $this->project->routes();
        $serverFns = $this->project->serverFunctions();
        $components = $this->project->components();
        $interactiveCount = count(array_filter($components, static fn (array $c): bool => !empty($c['interactive'])));
        $entries = $this->profiler->entries();
        $errorCount = count(array_filter($entries, static fn (array $e): bool => ($e['status'] ?? 200) >= 500 || !empty($e['error'])));

        $tables = [];
        $dbConnected = Db::hasConnection();
        if ($dbConnected) {
            $tables = Schema::tables();
        }

        return Response::json([
            'phpVersion' => PHP_VERSION,
            'root' => $this->project->basePath(),
            'navigation' => $this->project->navigation(),
            'filesCount' => $totalFiles,
            'componentsCount' => count($components),
            'interactiveComponentsCount' => $interactiveCount,
            'staticComponentsCount' => count($components) - $interactiveCount,
            'pagesCount' => count($routes->all()),
            'endpointsCount' => count($routes->endpoints()),
            'serverFunctionsCount' => count($serverFns),
            'dbConnected' => $dbConnected,
            'dbDriver' => $dbConnected ? Db::driver() : null,
            'tablesCount' => count($tables),
            'recentRequests' => count($entries),
            'recentErrors' => $errorCount,
            'lastCompile' => $this->profiler->lastCompile(),
            'refreshMs' => $refreshMs,
            'env' => Env::partlyMasked(),
        ]);
    }

    /** Components, props, what renders what, and the contexts each component reads or writes. */
    private function apiGraph(): Response
    {
        $this->project->refresh();
        return Response::json($this->project->graph());
    }

    private function apiRoutes(): Response
    {
        $this->project->refresh();
        $this->project->boot();
        $routes = $this->project->routes();

        $pages = [];
        foreach ($routes->all() as $page) {
            $this->project->requireSymbol($page->component);
            $pages[] = [
                'method' => 'GET',
                'path' => $page->path,
                'component' => $page->component,
                'layouts' => $page->layouts,
                'attributes' => Attributes::describe($page->component),
            ];
        }

        $endpoints = [];
        foreach ($routes->endpoints() as $ep) {
            $this->project->requireSymbol($ep->function);
            $endpoints[] = [
                'method' => $ep->method,
                'path' => $ep->path,
                'function' => $ep->function,
                'params' => $ep->params,
                'attributes' => Attributes::describe($ep->function),
            ];
        }

        $serverFunctions = [];
        foreach ($this->project->serverFunctions() as $fn => $meta) {
            $this->project->requireSymbol($fn);
            $params = [];
            if (function_exists($fn)) {
                $ref = new \ReflectionFunction($fn);
                foreach ($ref->getParameters() as $p) {
                    $params[] = [
                        'name' => $p->getName(),
                        'type' => $p->getType() ? (string) $p->getType() : 'mixed',
                        'optional' => $p->isOptional(),
                    ];
                }
            }
            $serverFunctions[] = [
                'function' => $fn,
                'path' => $meta['path'] ?? '',
                'line' => $meta['line'] ?? 0,
                'callers' => $meta['callers'] ?? [],
                'params' => $params,
                'attributes' => Attributes::describe($fn),
            ];
        }

        return Response::json([
            'pages' => $pages,
            'endpoints' => $endpoints,
            'serverFunctions' => $serverFunctions,
        ]);
    }

    private function apiMiddlewares(): Response
    {
        $this->project->refresh();
        $this->project->boot();
        $routes = $this->project->routes();

        $matrix = [];
        foreach ($routes->all() as $page) {
            if (!function_exists($page->component)) {
                $this->project->requireSymbol($page->component);
            }
            $attrs = Attributes::describe($page->component);
            $matrix[] = [
                'kind' => 'page',
                'method' => 'GET',
                'target' => $page->path,
                'symbol' => $page->component,
                'middlewares' => $attrs,
                'protected' => $this->hasAuthAttribute($attrs),
            ];
        }
        foreach ($routes->endpoints() as $ep) {
            if (!function_exists($ep->function)) {
                $this->project->requireSymbol($ep->function);
            }
            $attrs = Attributes::describe($ep->function);
            $matrix[] = [
                'kind' => 'endpoint',
                'method' => $ep->method,
                'target' => $ep->path,
                'symbol' => $ep->function,
                'middlewares' => $attrs,
                'protected' => $this->hasAuthAttribute($attrs),
            ];
        }
        foreach ($this->project->serverFunctions() as $fn => $_meta) {
            if (!function_exists($fn)) {
                $this->project->requireSymbol($fn);
            }
            $attrs = Attributes::describe($fn);
            $matrix[] = [
                'kind' => 'rpc',
                'method' => 'RPC',
                'target' => $fn . '()',
                'symbol' => $fn,
                'middlewares' => $attrs,
                'protected' => $this->hasAuthAttribute($attrs),
            ];
        }

        return Response::json([
            'global' => $this->globalMiddlewares !== null ? ($this->globalMiddlewares)() : [],
            'builtin' => [
                ['name' => 'Lyn\\Http\\SecurityHeaders', 'usage' => '$app->use(new SecurityHeaders())', 'description' => 'Adds X-Content-Type-Options, X-Frame-Options, Referrer-Policy, Permissions-Policy, a baseline CSP, and HSTS over HTTPS'],
                ['name' => 'Lyn\\Http\\Cors', 'usage' => '$app->use(new Cors(allowedOrigins: [\'*\']))', 'description' => 'Configurable CORS headers & OPTIONS preflight'],
                ['name' => '#[Auth]', 'usage' => '#[Auth] or #[Auth(\'admin\')]', 'description' => 'Requires signed-in user & optional authorization gate (302 on pages, 401/403 on API/RPC)'],
                ['name' => '#[RateLimit]', 'usage' => '#[RateLimit(max: 60, decaySeconds: 60)]', 'description' => 'Per-IP rate limiter with HTTP 429 & Retry-After'],
                ['name' => '#[Middleware]', 'usage' => '#[Middleware(MyMiddleware::class)]', 'description' => 'Attaches custom invokable middleware(s) to any page, endpoint, or server function'],
            ],
            'routes' => $matrix,
        ]);
    }

    /** @param list<string> $attrs */
    private function hasAuthAttribute(array $attrs): bool
    {
        foreach ($attrs as $a) {
            if (str_starts_with($a, '#[Auth')) {
                return true;
            }
        }
        return false;
    }

    private function apiImpersonation(): Response
    {
        $this->project->boot();
        Auth::clearCache();
        $user = Auth::user();
        return Response::json([
            'currentUser' => $user,
            'isImpersonating' => Auth::isImpersonating(),
            'impersonatorId' => Auth::impersonatorId(),
            'accounts' => Auth::impersonatableAccounts(50),
        ]);
    }

    private function apiImpersonateStart(Request $request): Response
    {
        $this->project->boot();
        $payload = $request->json() ?? [];
        $id = $payload['id'] ?? null;
        $email = $payload['email'] ?? null;

        $accounts = Auth::impersonatableAccounts(100);
        $target = null;

        foreach ($accounts as $acc) {
            if ($id !== null && isset($acc['id']) && (string) $acc['id'] === (string) $id) {
                $target = $acc;
                break;
            }
            if ($email !== null && isset($acc['email']) && strcasecmp((string) $acc['email'], (string) $email) === 0) {
                $target = $acc;
                break;
            }
        }

        if ($target === null) {
            if ($id !== null && $id !== '') {
                $target = is_numeric($id) ? (int) $id : (string) $id;
            } else {
                return Response::json(['error' => 'Specify an account id or email to impersonate'], 400);
            }
        }

        Auth::impersonate($target);
        Auth::clearCache();

        return Response::json([
            'ok' => true,
            'currentUser' => Auth::user(),
            'isImpersonating' => Auth::isImpersonating(),
            'impersonatorId' => Auth::impersonatorId(),
        ]);
    }

    private function apiImpersonateStop(): Response
    {
        $this->project->boot();
        Auth::stopImpersonating();
        Auth::clearCache();
        return Response::json([
            'ok' => true,
            'currentUser' => Auth::user(),
            'isImpersonating' => Auth::isImpersonating(),
            'impersonatorId' => Auth::impersonatorId(),
        ]);
    }

    private function apiDbTables(): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['connected' => false, 'tables' => []]);
        }
        $out = [];
        foreach (Schema::tables() as $table) {
            $out[] = [
                'name' => $table,
                'rows' => Db::table($table)->count(),
                'columns' => Schema::columns($table),
            ];
        }
        return Response::json(['connected' => true, 'driver' => Db::driver(), 'tables' => $out]);
    }

    private function apiDbRows(Request $request): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $table = (string) ($request->query['table'] ?? '');
        if ($table === '' || !Schema::hasTable($table)) {
            return Response::json(['error' => 'Unknown table'], 404);
        }
        $page = max(1, (int) ($request->query['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($request->query['perPage'] ?? 25)));
        $data = Db::table($table)->paginate($perPage, $page);
        $data['columns'] = Schema::columns($table);
        return Response::json($data);
    }

    private function apiEnvReveal(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $key = is_string($payload['key'] ?? null) ? $payload['key'] : '';
        $value = $key === '' ? null : Env::loaded($key);
        if ($value === null) {
            return Response::json(['error' => 'Unknown .env variable'], 404);
        }
        return Response::json(['key' => $key, 'value' => $value]);
    }

    private function apiDbQuery(Request $request): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $payload = $request->json() ?? [];
        $sql = trim((string) ($payload['sql'] ?? ''));
        $allowWrite = (bool) ($payload['allowWrite'] ?? false);
        if ($sql === '') {
            return Response::json(['error' => 'SQL query is required'], 400);
        }

        $problem = SqlGuard::problem($sql, Db::driver());
        if ($problem !== null && !$allowWrite) {
            return Response::json(['error' => "Not run, because {$problem}. To run it anyway, enable \"Allow write queries\""], 403);
        }

        $start = hrtime(true);
        if ($problem === null) {
            $rows = SqlGuard::select($sql);
            $ms = round((hrtime(true) - $start) / 1e6, 2);
            return Response::json(['type' => 'select', 'rows' => array_slice($rows, 0, 200), 'count' => count($rows), 'durationMs' => $ms]);
        }

        $affected = Db::statement($sql);
        $ms = round((hrtime(true) - $start) / 1e6, 2);
        return Response::json(['type' => 'statement', 'affected' => $affected, 'durationMs' => $ms]);
    }

    private function apiMigrations(): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['connected' => false, 'migrations' => []]);
        }
        $dir = $this->resolveMigrationsDir();
        $migrator = new Migrator($dir);
        return Response::json([
            'connected' => true,
            'directory' => $dir,
            'migrations' => $migrator->status(),
        ]);
    }

    private function apiMigrationsRun(): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $migrator = new Migrator($this->resolveMigrationsDir());
        $applied = $migrator->migrate();
        return Response::json(['ok' => true, 'applied' => $applied, 'migrations' => $migrator->status()]);
    }

    private function apiMigrationsRollback(): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $migrator = new Migrator($this->resolveMigrationsDir());
        $rolledBack = $migrator->rollback(1);
        return Response::json(['ok' => true, 'rolledBack' => $rolledBack, 'migrations' => $migrator->status()]);
    }

    private function apiQueue(): Response
    {
        if (!Db::hasConnection()) {
            return Response::json([
                'connected' => false,
                'initialized' => false,
                'stats' => null,
                'jobs' => [],
                'failed' => [],
                'progress' => [],
            ]);
        }

        if (!Schema::hasTable(Queue::JOBS_TABLE) && !Schema::hasTable(Queue::FAILED_TABLE)) {
            return Response::json([
                'connected' => true,
                'initialized' => false,
                'stats' => ['pending' => 0, 'delayed' => 0, 'reserved' => 0, 'failed' => 0, 'queues' => []],
                'jobs' => [],
                'failed' => [],
                'progress' => [],
            ]);
        }

        $stats = Queue::stats();
        $jobs = array_map(static fn (Job $j): array => [
            'id' => $j->id,
            'queue' => $j->queue,
            'name' => $j->name,
            'payload' => $j->payload,
            'attempts' => $j->attempts,
            'maxAttempts' => $j->maxAttempts,
            'priority' => $j->priority,
            'availableAt' => $j->availableAt,
            'reservedAt' => $j->reservedAt,
            'reservedBy' => $j->reservedBy,
            'uniqueKey' => $j->uniqueKey,
            'lastError' => $j->lastError,
            'createdAt' => $j->createdAt,
        ], Queue::list(limit: 50));

        return Response::json([
            'connected' => true,
            'initialized' => true,
            'stats' => $stats,
            'jobs' => $jobs,
            'failed' => Queue::failed(50),
            'progress' => Schema::hasTable(Queue::PROGRESS_TABLE) ? Queue::recentProgress(25) : [],
        ]);
    }

    private function apiQueueWork(Request $request): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $this->project->boot();
        $payload = $request->json() ?? [];
        $queue = trim((string) ($payload['queue'] ?? ''));
        if ($queue === '') {
            $activeQueues = array_keys(Queue::stats()['queues']);
            $queue = $activeQueues !== [] ? implode(',', $activeQueues) : 'default';
        }
        $maxJobs = max(1, min(100, (int) ($payload['maxJobs'] ?? 25)));
        $processed = Queue::work(queues: $queue, sleepMs: 10, maxJobs: $maxJobs, stopWhenEmpty: true);
        return Response::json(['ok' => true, 'processed' => $processed, 'stats' => Queue::stats()]);
    }

    private function apiQueueRetry(Request $request): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $payload = $request->json() ?? [];
        if (!empty($payload['all'])) {
            $count = Queue::retryAll();
            return Response::json(['ok' => true, 'retried' => $count, 'stats' => Queue::stats()]);
        }
        $id = (int) ($payload['id'] ?? 0);
        if ($id <= 0) {
            return Response::json(['error' => 'Specify a failed job id or all=true'], 400);
        }
        $newId = Queue::retry($id);
        return Response::json(['ok' => true, 'retried' => 1, 'jobId' => $newId, 'stats' => Queue::stats()]);
    }

    private function apiQueueForget(Request $request): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $payload = $request->json() ?? [];
        if (!empty($payload['all'])) {
            $removed = Queue::flushFailed();
            return Response::json(['ok' => true, 'removed' => $removed, 'stats' => Queue::stats()]);
        }
        $id = (int) ($payload['id'] ?? 0);
        if ($id <= 0) {
            return Response::json(['error' => 'Specify a failed job id or all=true'], 400);
        }
        $deleted = Queue::forget($id);
        return Response::json(['ok' => $deleted, 'removed' => $deleted ? 1 : 0, 'stats' => Queue::stats()]);
    }

    /** The keys of the cache, not the values: those may be what one visitor saw. */
    private function apiCache(): Response
    {
        $store = Cache::store();
        $out = [
            'store' => (new \ReflectionClass($store))->getShortName(),
            'listed' => $store instanceof Listing,
            'entries' => [],
            'now' => time(),
            'error' => null,
        ];
        try {
            $out['entries'] = $store instanceof Listing ? $store->entries(200) : [];
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
        }
        return Response::json($out);
    }

    private function apiCacheForget(Request $request): Response
    {
        $key = $request->json()['key'] ?? null;
        if (!is_string($key) || $key === '') {
            return Response::json(['error' => 'Missing key'], 422);
        }
        return Response::json(['ok' => Cache::forget($key)]);
    }

    private function apiDiagnostics(): Response
    {
        $problems = $this->project->check();
        $items = [];
        foreach ($problems as $p) {
            $items[] = [
                'message' => $p->getMessage(),
                'file' => $p->sourcePath ?? '',
                'line' => $p->sourceLine ?? 0,
                'column' => $p->sourceColumn ?? 0,
            ];
        }
        return Response::json([
            'files' => count($this->project->files()),
            'problems' => $items,
        ]);
    }

    private function apiUiCatalog(): Response
    {
        [$compDir, $compNs] = $this->componentsTarget();
        $catalog = [];
        foreach (UiKit::catalog() as $item) {
            $installed = is_file($compDir . DIRECTORY_SEPARATOR . $item['name'] . '.lyn');
            $catalog[] = [
                'name' => $item['name'],
                'version' => $item['version'],
                'category' => $item['category'],
                'description' => $item['description'],
                'tags' => $item['tags'],
                'installed' => $installed,
            ];
        }

        $tables = Db::hasConnection()
            ? array_values(array_filter(Schema::tables(), static fn (string $t): bool => !str_starts_with($t, '_lyn_')))
            : [];

        $projectFiles = [];
        foreach ($this->project->files() as $abs) {
            $rel = ltrim(str_replace($this->project->basePath(), '', $abs), '/\\');
            $projectFiles[] = $rel;
        }
        sort($projectFiles);

        return Response::json([
            'catalog' => $catalog,
            'componentsDir' => ltrim(str_replace($this->project->basePath(), '', $compDir), '/\\'),
            'componentsNamespace' => $compNs,
            'tables' => $tables,
            'files' => $projectFiles,
        ]);
    }

    private function apiUiRemote(Request $request): Response
    {
        $repo = trim((string) ($request->query['repo'] ?? RemoteRegistry::DEFAULT_REPO)) ?: RemoteRegistry::DEFAULT_REPO;
        $branch = trim((string) ($request->query['branch'] ?? RemoteRegistry::DEFAULT_BRANCH)) ?: RemoteRegistry::DEFAULT_BRANCH;
        $refresh = ($request->query['refresh'] ?? '0') === '1';

        $data = RemoteRegistry::list($repo, $branch, $this->project->cacheDir(), $refresh);
        [$compDir, $compNs] = $this->componentsTarget();
        foreach ($data['items'] as &$item) {
            $item['installed'] = is_file($compDir . DIRECTORY_SEPARATOR . $item['name'] . '.lyn');
        }
        unset($item);
        $data['componentsDir'] = ltrim(str_replace($this->project->basePath(), '', $compDir), '/\\');
        $data['componentsNamespace'] = $compNs;
        return Response::json($data);
    }

    private function apiUiRemotePreview(Request $request): Response
    {
        $file = trim((string) ($request->query['file'] ?? ''));
        $repo = trim((string) ($request->query['repo'] ?? RemoteRegistry::DEFAULT_REPO)) ?: RemoteRegistry::DEFAULT_REPO;
        $branch = trim((string) ($request->query['branch'] ?? RemoteRegistry::DEFAULT_BRANCH)) ?: RemoteRegistry::DEFAULT_BRANCH;
        if ($file === '') {
            return Response::json(['error' => 'File parameter is required'], 400);
        }
        return Response::json(RemoteRegistry::preview($file, $repo, $branch));
    }

    /**
     * Live-compiles and renders a remote component + its Demo.lyn as an interactive HTML page
     * inside Lyn Studio's same-origin iframe.
     */
    private function apiUiRemoteDemo(Request $request): Response
    {
        $file = trim((string) ($request->query['file'] ?? ''));
        $demo = trim((string) ($request->query['demo'] ?? ''));
        $repo = trim((string) ($request->query['repo'] ?? RemoteRegistry::DEFAULT_REPO)) ?: RemoteRegistry::DEFAULT_REPO;
        $branch = trim((string) ($request->query['branch'] ?? RemoteRegistry::DEFAULT_BRANCH)) ?: RemoteRegistry::DEFAULT_BRANCH;
        if ($file === '' || $demo === '') {
            return Response::text('Both file and demo parameters are required', 400);
        }

        $compPrev = RemoteRegistry::preview($file, $repo, $branch);
        $demoPrev = RemoteRegistry::preview($demo, $repo, $branch);

        $stripHeader = static function (string $src): string {
            $src = (string) preg_replace('/^\s*<\?php\s*/', '', $src, 1);
            $src = (string) preg_replace('/^\s*declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;\s*/m', '', $src, 1);
            $src = (string) preg_replace('/^\s*namespace\s+[^;]+;\s*/m', '', $src, 1);
            return trim($src);
        };

        $ns = 'LynStudioDemo_' . substr(hash('sha256', "{$repo}@{$branch}:{$file}:{$demo}:" . $compPrev['source'] . $demoPrev['source']), 0, 12);
        $combined = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$ns};\n\n"
            . $stripHeader($compPrev['source']) . "\n\n"
            . $stripHeader($demoPrev['source']) . "\n";

        $demoDir = rtrim($this->project->cacheDir(), '/\\') . DIRECTORY_SEPARATOR . 'studio-demos';
        if (!is_dir($demoDir)) {
            @mkdir($demoDir, 0775, true);
        }
        $demoPath = $demoDir . DIRECTORY_SEPARATOR . $ns . '.lyn';
        file_put_contents($demoPath, $combined);

        $html = \Lyn\Lyn::renderPage(
            $demoPath,
            "{$ns}\\Demo",
            title: basename($file, '.lyn') . ' Demo',
            inlineRuntime: true,
        );
        // Add clean padding inside the demo iframe
        $html = str_replace('<body>', '<body style="margin:0;padding:16px;background:#f8fafc;font-family:ui-sans-serif,system-ui,sans-serif">', $html);

        return new Response(200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
        ], $html);
    }

    private function apiUiRemoteInstall(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $file = trim((string) ($payload['file'] ?? ''));
        $repo = trim((string) ($payload['repo'] ?? RemoteRegistry::DEFAULT_REPO)) ?: RemoteRegistry::DEFAULT_REPO;
        $branch = trim((string) ($payload['branch'] ?? RemoteRegistry::DEFAULT_BRANCH)) ?: RemoteRegistry::DEFAULT_BRANCH;
        $force = (bool) ($payload['force'] ?? false);
        if ($file === '') {
            return Response::json(['error' => 'Component file is required'], 400);
        }
        // Install the commit the user looked at, not whatever the branch points to by now
        $commit = $payload['commit'] ?? null;
        $commit = is_string($commit) && preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/', $commit) === 1 ? $commit : null;
        [$compDir, $compNs] = $this->componentsTarget();
        $installed = RemoteRegistry::installPinned($file, $compDir, $compNs, $repo, $branch, overwrite: $force, commit: $commit);
        $this->project->refresh();
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $installed['path']), '/\\'),
            'namespace' => $compNs,
            'commit' => $installed['commit'],
            'sha256' => $installed['sha256'],
        ]);
    }

    private function apiUiAdd(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $name = trim((string) ($payload['name'] ?? ''));
        $force = (bool) ($payload['force'] ?? false);
        if ($name === '') {
            return Response::json(['error' => 'Component name is required'], 400);
        }
        [$compDir, $compNs] = $this->componentsTarget();
        $path = UiKit::add($name, $compDir, $compNs, overwrite: $force);
        $this->project->refresh();
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $path), '/\\'),
            'namespace' => $compNs,
        ]);
    }

    private function apiUiCrud(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $model = trim((string) ($payload['model'] ?? ''));
        $fieldsSpec = trim((string) ($payload['fields'] ?? ''));
        $virtual = (bool) ($payload['virtual'] ?? false);
        $auth = (bool) ($payload['auth'] ?? false);
        $force = (bool) ($payload['force'] ?? false);

        if ($model === '') {
            return Response::json(['error' => 'Model or table name is required'], 400);
        }

        $sources = $this->project->sources();
        $firstDir = array_key_first($sources);
        $baseNs = $firstDir !== null ? $sources[$firstDir] : 'App\\Ui';
        $pagesDir = $this->project->pagesDir() ?? (($firstDir ?? ($this->project->basePath() . '/ui')) . '/Pages');
        $pagesNs = rtrim($baseNs, '\\') . '\\Pages';

        $fields = $fieldsSpec !== '' ? UiScaffold::parseFields($fieldsSpec) : null;
        $res = UiScaffold::generateCrud(
            modelOrName: $model,
            pagesDir: $pagesDir,
            namespace: $pagesNs,
            fields: $fields,
            virtual: $virtual,
            auth: $auth,
            overwrite: $force,
        );
        $this->project->refresh();

        $routePath = $this->project->routes()->forComponent($res['component'])?->path;
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $res['path']), '/\\'),
            'component' => $res['component'],
            'table' => $res['table'],
            'route' => $routePath,
            'mode' => $virtual ? 'VirtualList' : 'Paginated DataTable',
        ]);
    }

    private function apiUiExport(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $relFile = ltrim(trim((string) ($payload['file'] ?? '')), '/\\');
        if ($relFile === '' || str_contains($relFile, '..')) {
            return Response::json(['error' => 'Valid project .lyn file is required'], 400);
        }
        $abs = $this->project->basePath() . DIRECTORY_SEPARATOR . $relFile;
        $realBase = realpath($this->project->basePath());
        $realFile = realpath($abs);
        $knownFiles = array_map(static fn (string $f): string => realpath($f) ?: $f, $this->project->files());
        if (
            $realBase === false
            || $realFile === false
            || !str_ends_with($realFile, '.lyn')
            || !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)
            || !in_array($realFile, $knownFiles, true)
        ) {
            return Response::json(['error' => 'Only .lyn files inside configured project sources can be exported'], 404);
        }

        $bundle = UiKit::export($realFile, null, array_filter([
            'name' => trim((string) ($payload['name'] ?? '')) ?: null,
            'version' => trim((string) ($payload['version'] ?? '')) ?: '1.0.0',
            'author' => trim((string) ($payload['author'] ?? '')),
            'description' => trim((string) ($payload['description'] ?? '')) ?: null,
        ], static fn (mixed $v): bool => $v !== null));

        return Response::json(['ok' => true, 'bundle' => $bundle]);
    }

    private function apiUiInstall(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $json = trim((string) ($payload['bundle'] ?? ''));
        $force = (bool) ($payload['force'] ?? false);
        if ($json === '') {
            return Response::json(['error' => 'Paste a .lyn-ui.json bundle to install'], 400);
        }
        [$compDir, $compNs] = $this->componentsTarget();
        $path = UiKit::install($json, $compDir, $compNs, overwrite: $force);
        $this->project->refresh();
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $path), '/\\'),
            'namespace' => $compNs,
        ]);
    }

    /** @return array{0: string, 1: string} */
    private function componentsTarget(): array
    {
        $sources = $this->project->sources();
        $firstDir = array_key_first($sources);
        $baseDir = $firstDir ?? ($this->project->basePath() . DIRECTORY_SEPARATOR . 'ui');
        $baseNs = $firstDir !== null ? $sources[$firstDir] : 'App\\Ui';
        return [rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . 'Components', rtrim($baseNs, '\\') . '\\Components'];
    }

    private function resolveMigrationsDir(): string
    {
        return $this->migrationsDir ?? ($this->project->basePath() . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    }

    private static function renderHtml(): string
    {
        // The component graph view is one file shared by every Lyn port
        $graph = (string) file_get_contents(__DIR__ . '/studio-graph.js');
        return str_replace('</body>', "<script>\n" . $graph . "</script>\n</body>", self::page());
    }

    private static function page(): string
    {
        return <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Lyn Studio — Developer Management UI</title>
<script>(()=>{try{const t=localStorage.getItem('lyn_studio_theme')||(matchMedia('(prefers-color-scheme:light)').matches?'light':'dark');document.documentElement.dataset.theme=t;}catch{}})();</script>
<style>
  :root{--bg:#262626;--panel:#303030;--panel2:#3a3a3a;--code-bg:#1c1c1c;--border:#444444;--border-hover:#5c6385;--th-bg:rgba(255,255,255,.04);--text:#e6e6e6;--muted:#a6a6a6;--group:#8c8c8c;--accent:#8892bf;--accent2:#4f5b93;--accent-text:#c8cff0;--accent-soft:rgba(136,146,191,.2);--accent-border:rgba(136,146,191,.45);--btn-text:#ffffff;--link:#99a7e0;--ok:#34d399;--ok-text:#6ee7b7;--warn:#f59e0b;--warn-text:#fcd34d;--err:#f43f5e;--err-text:#fda4af;--info-text:#93c5fd;--teal-text:#c8cff0;--h1-border:#4f5b93;--tb-bg:#4f5b93;--tb-border:#353d66;--tb-active:#353d66;--tb-text:#eef0fa;--tb-pill-bg:rgba(0,0,0,.22);--tb-pill-border:rgba(255,255,255,.22);--side-bg:#222222;--side-border:#383838;--side-text:#cccccc;--side-muted:#8f8f8f;--side-hover:#2e2e2e;--side-active:#3d4775;--side-active-text:#ffffff;--hl-k:#a5b4fc;--hl-s:#6ee7b7;--hl-v:#7dd3fc;--hl-c:#7c8299;--hl-a:#fcd34d;--hl-n:#fdba74;--hl-f:#67e8f9;--hl-t:#fda4af;--topbar-h:52px;color-scheme:dark}
  :root[data-theme="light"]{--bg:#f2f2f2;--panel:#ffffff;--panel2:#e6e8f2;--code-bg:#f7f7f7;--border:#cccccc;--border-hover:#8892bf;--th-bg:#eceef6;--text:#333333;--muted:#666666;--group:#999999;--accent:#4f5b93;--accent2:#8892bf;--accent-text:#364070;--accent-soft:rgba(79,91,147,.12);--accent-border:rgba(79,91,147,.35);--btn-text:#ffffff;--link:#336699;--ok:#059669;--ok-text:#047857;--warn:#d97706;--warn-text:#b45309;--err:#cc2244;--err-text:#b91c1c;--info-text:#336699;--teal-text:#4f5b93;--h1-border:#c4c9df;--tb-bg:#8892bf;--tb-border:#4f5b93;--tb-active:#4f5b93;--tb-text:#ffffff;--tb-pill-bg:rgba(53,61,102,.32);--tb-pill-border:rgba(255,255,255,.28);--side-bg:#333333;--side-border:#444444;--side-text:#d4d4d4;--side-muted:#999999;--side-hover:#404040;--side-active:#4f5b93;--side-active-text:#ffffff;--hl-k:#4f5b93;--hl-s:#047857;--hl-v:#0369a1;--hl-c:#6b7280;--hl-a:#b45309;--hl-n:#c2410c;--hl-f:#0f766e;--hl-t:#be123c;color-scheme:light}
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--text);font:14px/1.55 "Fira Sans",ui-sans-serif,system-ui,-apple-system,sans-serif;min-height:100vh;display:flex;flex-direction:column;overflow-x:hidden}
  .topbar{position:sticky;top:0;z-index:30;height:var(--topbar-h);background:var(--tb-bg);border-bottom:4px solid var(--tb-border);display:flex;align-items:stretch;justify-content:space-between;gap:8px;padding:0 14px;color:var(--tb-text);box-shadow:0 2px 6px rgba(0,0,0,.18)}
  .tb-left,.tb-center,.tb-right{display:flex;align-items:center;gap:6px;min-width:0}
  .tb-center{align-items:stretch;gap:0;overflow-x:auto;scrollbar-width:none}
  .tb-center::-webkit-scrollbar{display:none}
  .tb-right{flex-shrink:0}
  .tb-brand{display:flex;align-items:center;gap:7px;font-weight:700;font-size:15px;white-space:nowrap;padding-right:6px;color:#ffffff;letter-spacing:-.01em}
  .php-mark{display:inline-flex;align-items:center;justify-content:center;padding:2px 12px 4px;border-radius:999px;background:#4f5b93;border:2px solid rgba(255,255,255,.8);color:#ffffff;font:italic 800 20px/1.05 ui-sans-serif,system-ui,sans-serif;letter-spacing:-.02em;text-shadow:0 1px 2px rgba(0,0,0,.35)}
  .icon-btn{background:var(--tb-pill-bg);border:1px solid var(--tb-pill-border);color:#ffffff;width:28px;height:28px;padding:0;line-height:1;border-radius:3px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;font-size:13px;flex-shrink:0}
  .icon-btn:hover{background:rgba(0,0,0,.34)}
  .top-nav{background:none;border:none;color:var(--tb-text);padding:0 11px;border-radius:0;cursor:pointer;font:500 13px/1 "Fira Sans",ui-sans-serif,system-ui;white-space:nowrap;display:inline-flex;align-items:center;opacity:.92;transition:background .12s,opacity .12s}
  .top-nav:hover{background:rgba(0,0,0,.14);opacity:1;color:#ffffff}
  .top-nav.active{background:var(--tb-active);color:#ffffff;opacity:1;box-shadow:inset 0 3px 5px rgba(0,0,0,.22)}
  .pill{display:inline-flex;align-items:center;gap:5px;padding:4px 9px;border-radius:3px;font-size:12px;line-height:1;background:var(--panel2);border:1px solid var(--border);color:var(--text);white-space:nowrap;cursor:pointer;text-decoration:none}
  .pill:hover{border-color:var(--border-hover)}
  .topbar .pill{height:28px;padding:0 9px;line-height:1;background:var(--tb-pill-bg);border-color:var(--tb-pill-border);color:#ffffff;font-family:inherit}
  .topbar .pill:hover{background:rgba(0,0,0,.34);border-color:rgba(255,255,255,.45)}
  .topbar #tb-user{max-width:145px;overflow:hidden;text-overflow:ellipsis;display:inline-block;line-height:26px}
  .pill.imp{background:#883b5d;border-color:rgba(255,255,255,.35);color:#ffffff}
  .shell{display:flex;flex:1;min-height:calc(100vh - var(--topbar-h));min-width:0}
  aside.sidebar{width:228px;background:var(--side-bg);color:var(--side-text);border-right:1px solid var(--side-border);padding:14px 10px;display:flex;flex-direction:column;gap:3px;flex-shrink:0;position:sticky;top:var(--topbar-h);height:calc(100vh - var(--topbar-h));overflow-y:auto;transition:width .15s ease,padding .15s ease}
  body.sidebar-collapsed aside.sidebar{width:0;padding:0;border-right:none;overflow:hidden}
  .side-group{font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--side-muted);padding:12px 10px 4px;border-bottom:1px dotted rgba(255,255,255,.12);margin-bottom:4px}
  .side-group:first-child{padding-top:2px}
  .nav{background:none;border:none;color:var(--side-text);text-align:left;padding:7px 10px;border-radius:3px;cursor:pointer;font:500 13px/1.3 "Fira Sans",ui-sans-serif,system-ui;display:flex;justify-content:space-between;align-items:center;gap:8px;width:100%}
  .nav:hover{background:var(--side-hover);color:#ffffff} .nav.active{background:var(--side-active);color:var(--side-active-text)}
  .nav-count{font:600 11px/1 ui-monospace,monospace;padding:2px 6px;border-radius:3px;background:rgba(255,255,255,.1);color:var(--side-text)}
  .nav.active .nav-count{background:rgba(255,255,255,.22);color:#ffffff}
  .side-foot{margin-top:auto;padding-top:12px;border-top:1px solid var(--side-border);display:flex;flex-direction:column;gap:6px}
  main{flex:1;padding:20px 24px;overflow-x:hidden;min-width:0;max-width:100%}
  h1{margin:0 0 18px;padding-bottom:8px;border-bottom:1px solid var(--h1-border);font-size:20px;font-weight:600;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
  .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:14px;margin-bottom:20px}
  .stat{background:var(--panel);border:1px solid var(--border);border-top:3px solid var(--accent);border-radius:3px;padding:14px 16px}
  .stat .label{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
  .stat .val{font-size:24px;font-weight:700;margin-top:4px}
  .card{background:var(--panel);border:1px solid var(--border);border-radius:3px;margin-bottom:18px;overflow-x:auto}
  .card-head{display:flex;justify-content:space-between;align-items:center;padding:10px 16px;border-bottom:1px solid var(--border);background:var(--th-bg);font-weight:600;font-size:12px;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;gap:10px;flex-wrap:wrap}
  table{width:100%;border-collapse:collapse;font-size:13px}
  th,td{padding:9px 14px;border-bottom:1px solid var(--border);text-align:left;vertical-align:top}
  th{color:var(--muted);font-weight:600;font-size:12px;background:var(--th-bg)}
  tr:last-child td{border-bottom:none}
  code,pre{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
  pre{margin:0;padding:14px;background:var(--code-bg);overflow:auto;max-height:320px;border-radius:3px;border:1px solid var(--border)}
  .badge{display:inline-block;padding:2px 7px;border-radius:3px;font-size:11px;font-weight:600;font-family:ui-monospace,monospace}
  .b-get{background:rgba(16,185,129,.15);color:var(--ok-text)} .b-post{background:rgba(59,130,246,.16);color:var(--info-text)}
  .b-err{background:rgba(244,63,94,.18);color:var(--err-text)} .b-warn{background:rgba(245,158,11,.18);color:var(--warn-text)}
  .b-attr{background:var(--accent-soft);color:var(--teal-text);margin-right:4px}
  .btn{background:var(--accent);color:var(--btn-text);border:none;padding:7px 13px;border-radius:3px;font:600 12px/1 "Fira Sans",ui-sans-serif,system-ui;cursor:pointer}
  .btn:hover{filter:brightness(1.08)} .btn.sec{background:var(--panel2);border:1px solid var(--border);color:var(--text)}
  .btn.danger{background:var(--err);color:#fff}
  .btn.sm{padding:4px 9px;font-size:11px}
  .env-val{word-break:break-all} .env-actions{white-space:nowrap;text-align:right;width:1%}
  .row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
  input,textarea,select{background:var(--code-bg);border:1px solid var(--border);color:var(--text);border-radius:3px;padding:7px 10px;font:13px ui-monospace,monospace}
  textarea{width:100%;min-height:80px;resize:vertical}
  .pad{padding:16px} .muted{color:var(--muted)} .hidden{display:none}
  .md{line-height:1.65;font-size:14px}
  .md h1{font-size:20px;margin:0 0 12px;padding-bottom:8px;border-bottom:1px solid var(--h1-border);display:block}
  .md h2{font-size:16px;margin:18px 0 8px;color:var(--text)}
  .md h3{font-size:14px;margin:14px 0 6px;color:var(--text)}
  .md p{margin:0 0 10px}
  .md ul{margin:0 0 12px;padding-left:20px}
  .md li{margin:4px 0}
  .md code{background:var(--code-bg);border:1px solid var(--border);padding:1px 5px;border-radius:3px;font-size:12px}
  .md pre{margin:10px 0 14px} .md pre code{background:none;border:none;padding:0}
  .md table{margin:10px 0 14px;border:1px solid var(--border);border-radius:3px;overflow:hidden}
  .md a{color:var(--link);text-decoration:none;border-bottom:1px solid rgba(51,102,153,.35)} .md a:hover{border-bottom-color:var(--link)}
  .md blockquote{margin:10px 0;padding:8px 14px;border-left:3px solid var(--accent);background:var(--accent-soft);border-radius:0 3px 3px 0;color:var(--muted)}
  .hl-k{color:var(--hl-k);font-weight:600}.hl-s{color:var(--hl-s)}.hl-v{color:var(--hl-v)}.hl-c{color:var(--hl-c);font-style:italic}.hl-a{color:var(--hl-a);font-weight:600}.hl-n{color:var(--hl-n)}.hl-f{color:var(--hl-f)}.hl-t{color:var(--hl-t)}
  /* Menus: the Sections menu replaces the tabs when the bar is narrow; the ⋯ menu holds the less used actions */
  .tb-drop{position:relative;display:flex;align-items:center}
  .tb-menu{position:absolute;top:calc(100% + 8px);right:0;min-width:210px;background:var(--panel);color:var(--text);border:1px solid var(--border);border-radius:4px;box-shadow:0 8px 24px rgba(0,0,0,.3);padding:5px;z-index:40;display:flex;flex-direction:column;gap:1px}
  .tb-menu[hidden]{display:none}
  .tb-sections .tb-menu{left:0;right:auto}
  .menu-item{display:flex;align-items:center;justify-content:space-between;gap:12px;width:100%;background:none;border:none;color:var(--text);padding:8px 10px;border-radius:3px;font:500 13px/1.2 "Fira Sans",ui-sans-serif,system-ui;text-align:left;text-decoration:none;cursor:pointer;white-space:nowrap}
  .menu-item:hover,.menu-item:focus-visible{background:var(--accent-soft);outline:none}
  .menu-item.active{background:var(--side-active);color:var(--side-active-text)}
  .menu-item .menu-note{color:var(--muted);font-size:12px}
  .menu-sep{height:1px;background:var(--border);margin:4px 2px}
  .tb-sections{display:none}
  #tb-section-btn{max-width:190px;overflow:hidden;text-overflow:ellipsis}
  @media (max-width: 960px){.tb-center{display:none}.tb-sections{display:flex}}
  @media (max-width: 560px){.tb-brand .tb-word{display:none}.topbar #tb-user{max-width:90px}.topbar{padding:0 8px}}
</style>
</head>
<body>
<header class="topbar">
  <div class="tb-left">
    <button class="icon-btn" id="toggle-sidebar" title="Toggle sidebar" aria-label="Toggle sidebar">☰</button>
    <div class="tb-brand"><span class="php-mark">lyn</span> <span class="tb-word">Studio</span></div>
    <div class="tb-drop tb-sections">
      <button class="pill" id="tb-section-btn" aria-haspopup="menu" aria-expanded="false" aria-controls="tb-section-menu" title="Sections">Overview ▾</button>
      <div class="tb-menu" id="tb-section-menu" role="menu" hidden></div>
    </div>
  </div>
  <nav class="tb-center" aria-label="Primary sections">
    <button class="top-nav active" data-tab="overview">Overview</button>
    <button class="top-nav" data-tab="routes">Routes &amp; RPC</button>
    <button class="top-nav" data-tab="graph">Components</button>
    <button class="top-nav" data-tab="auth">Auth &amp; Middleware</button>
    <button class="top-nav" data-tab="db">Database</button>
    <button class="top-nav" data-tab="ui">UI &amp; Generator</button>
    <button class="top-nav" data-tab="profiler">Profiler</button>
    <button class="top-nav" data-tab="diagnostics">Diagnostics</button>
  </nav>
  <div class="tb-right">
    <button class="pill" id="tb-user" onclick="switchTab('auth','impersonation')" title="Account Impersonation">Guest</button>
    <button class="icon-btn" onclick="loadTab(activeTab, activeSub)" title="Refresh active view" aria-label="Refresh">↻</button>
    <div class="tb-drop">
      <button class="icon-btn" id="tb-more-btn" aria-haspopup="menu" aria-expanded="false" aria-controls="tb-more-menu" title="More" aria-label="More">⋯</button>
      <div class="tb-menu" id="tb-more-menu" role="menu" hidden>
        <button class="menu-item" role="menuitem" id="tb-db" onclick="switchTab('db','tables')" title="Database status"><span>Database</span><span class="menu-note" id="tb-db-note">—</span></button>
        <button class="menu-item" role="menuitem" id="toggle-theme" title="Switch theme" aria-label="Switch theme">Light theme</button>
        <div class="menu-sep"></div>
        <a class="menu-item" role="menuitem" href="/_lyn/admin" title="Application Admin Console">Admin console <span>↗</span></a>
        <a class="menu-item" role="menuitem" href="/">Open the app <span>↗</span></a>
      </div>
    </div>
  </div>
</header>
<div class="shell">
  <aside class="sidebar" id="sidebar" aria-label="Section menu"></aside>
  <main id="studio-main"></main>
</div>
<script>
const API = '/_lyn/studio/api/';
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function api(path, opts = {}) {
  const res = await fetch(API + path, {
    ...opts,
    headers: { 'X-Lyn-Studio': '1', ...(opts.body ? {'Content-Type':'application/json'} : {}), ...(opts.headers || {}) }
  });
  return res.json();
}

let activeTab = 'overview';
let activeSub = null;
const cache = {};

function switchTab(tab, sub = null) {
  activeTab = tab;
  activeSub = sub;
  document.querySelectorAll('.top-nav, #tb-section-menu .menu-item').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
  const current = document.querySelector(`.top-nav[data-tab="${tab}"]`);
  if (current) document.getElementById('tb-section-btn').textContent = current.textContent + ' ▾';
  closeMenus();
  loadTab(tab, sub);
}
window.switchTab = switchTab;

document.querySelectorAll('.top-nav').forEach(btn => {
  btn.onclick = () => switchTab(btn.dataset.tab, null);
});

// The Sections menu lists the same tabs as the bar, which it stands in for when the bar is too narrow
const sectionMenu = document.getElementById('tb-section-menu');
document.querySelectorAll('.top-nav').forEach(btn => {
  const item = document.createElement('button');
  item.className = 'menu-item' + (btn.classList.contains('active') ? ' active' : '');
  item.setAttribute('role', 'menuitem');
  item.dataset.tab = btn.dataset.tab;
  item.textContent = btn.textContent;
  item.onclick = () => switchTab(btn.dataset.tab, null);
  sectionMenu.appendChild(item);
});

function closeMenus(except) {
  document.querySelectorAll('.tb-menu').forEach(menu => {
    if (menu === except) return;
    menu.hidden = true;
    const opener = document.querySelector(`[aria-controls="${menu.id}"]`);
    if (opener) opener.setAttribute('aria-expanded', 'false');
  });
}
document.querySelectorAll('[aria-haspopup="menu"]').forEach(opener => {
  opener.onclick = (ev) => {
    ev.stopPropagation();
    const menu = document.getElementById(opener.getAttribute('aria-controls'));
    closeMenus(menu);
    menu.hidden = !menu.hidden;
    opener.setAttribute('aria-expanded', String(!menu.hidden));
    if (!menu.hidden) {
      const first = menu.querySelector('.menu-item.active') || menu.querySelector('.menu-item');
      if (first) first.focus();
    }
  };
});
document.addEventListener('click', (ev) => { if (!ev.target.closest('.tb-menu')) closeMenus(); });
document.addEventListener('keydown', (ev) => {
  if (ev.key !== 'Escape') return;
  const open = document.querySelector('.tb-menu:not([hidden])');
  if (!open) return;
  closeMenus();
  const opener = document.querySelector(`[aria-controls="${open.id}"]`);
  if (opener) opener.focus();
});
window.addEventListener('resize', () => closeMenus());
document.getElementById('toggle-sidebar').onclick = () => {
  document.body.classList.toggle('sidebar-collapsed');
};

function syncThemeBtn() {
  const isLight = document.documentElement.dataset.theme === 'light';
  const btn = document.getElementById('toggle-theme');
  if (!btn) return;
  btn.textContent = isLight ? '☾  Dark theme' : '☀  Light theme';
  btn.title = isLight ? 'Switch to dark theme' : 'Switch to light theme';
  btn.setAttribute('aria-label', btn.title);
}
document.getElementById('toggle-theme').onclick = () => {
  const next = document.documentElement.dataset.theme === 'light' ? 'dark' : 'light';
  document.documentElement.dataset.theme = next;
  try { localStorage.setItem('lyn_studio_theme', next); } catch {}
  syncThemeBtn();
  closeMenus();
};
syncThemeBtn();

function setSidebar(html) {
  document.getElementById('sidebar').innerHTML = html;
}
function setMain(html) {
  document.getElementById('studio-main').innerHTML = html;
}

async function refreshChrome() {
  try {
    const [ov, imp] = await Promise.all([api('overview'), api('impersonation')]);
    document.getElementById('tb-db-note').textContent = ov.dbConnected ? `${ov.dbDriver} · ${ov.tablesCount} tables` : 'none';
    const userEl = document.getElementById('tb-user');
    const u = imp.currentUser;
    if (imp.isImpersonating && u) {
      userEl.classList.add('imp');
      userEl.textContent = 'Impersonating: ' + (u.name || u.fullName || u.email || ('#' + u.id));
    } else if (u) {
      userEl.classList.remove('imp');
      userEl.textContent = u.name || u.fullName || u.email || ('#' + u.id);
    } else {
      userEl.classList.remove('imp');
      userEl.textContent = 'Guest';
    }
  } catch (_) {}
}

async function loadTab(tab, sub = null) {
  if (tab === 'overview') return renderOverview(sub || 'summary');
  if (tab === 'routes') return renderRoutes(sub || 'pages');
  if (tab === 'graph') return renderGraph();
  if (tab === 'auth') return renderAuth(sub || 'impersonation');
  if (tab === 'db') return renderDb(sub || 'tables');
  if (tab === 'ui') return renderUi(sub || 'catalog');
  if (tab === 'profiler') return renderProfiler(sub || 'all');
  if (tab === 'diagnostics') return renderDiagnostics();
}

// --- COMPONENT GRAPH (the same view in every Lyn port: studio-graph.js) ---
async function renderGraph() {
  setSidebar(`<div class="side-group">Components</div><div class="pad muted" style="padding:8px 10px;font-size:12px">Props, what renders what, and who reads or writes each context. Click a box to see its details; scroll to zoom, drag to move.</div>`);
  setMain('<h1>Component graph <button class="btn sec" onclick="renderGraph()">Refresh</button></h1><div id="lyn-graph"><p class="muted">Reading the project…</p></div>');
  const data = await api('graph');
  const box = document.getElementById('lyn-graph');
  if (!box) return;
  if (data.error) { box.innerHTML = `<div class="card pad"><span class="badge b-err">Error</span> ${esc(data.error)}</div>`; return; }
  LynGraph.mount(box, data);
}

// --- .env values: a secret arrives with its middle hidden; its full value is fetched only for Unmask or Copy ---
let envShown = [];
function envRowsFrom(env) {
  envShown = Array.isArray(env)
    ? env.map(e => ({ key: e.key, value: e.value, masked: !!e.masked, full: e.masked ? null : e.value, open: false }))
    : Object.entries(env || {}).map(([key, value]) => ({ key, value, masked: false, full: value, open: false }));
  return envShown;
}
async function envFull(e) {
  if (e.full !== null) return e.full;
  const res = await api('env/reveal', { method: 'POST', body: JSON.stringify({ key: e.key }) });
  if (typeof res.value !== 'string') throw new Error(res.error || 'Could not read the value');
  e.full = res.value;
  return e.full;
}
window.toggleEnv = async (i) => {
  const e = envShown[i];
  const val = document.getElementById('env-val-' + i);
  const eye = document.getElementById('env-eye-' + i);
  if (!e || !val || !eye) return;
  try {
    e.open = !e.open;
    val.textContent = e.open ? await envFull(e) : e.value;
    eye.textContent = e.open ? 'Mask' : 'Unmask';
  } catch (err) {
    e.open = false;
    eye.textContent = 'Unmask';
    val.textContent = e.value + ' (' + err.message + ')';
  }
};
function copyText(text) {
  if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
  const area = document.createElement('textarea');
  area.value = text;
  area.setAttribute('readonly', '');
  area.style.position = 'fixed';
  area.style.opacity = '0';
  document.body.appendChild(area);
  area.select();
  const ok = document.execCommand('copy');
  area.remove();
  return ok ? Promise.resolve() : Promise.reject(new Error('Copy is blocked by the browser'));
}
window.copyEnv = async (i) => {
  const e = envShown[i];
  const btn = document.getElementById('env-copy-' + i);
  if (!e || !btn) return;
  try {
    await copyText(await envFull(e));
    btn.textContent = 'Copied';
  } catch (err) {
    btn.textContent = 'Copy failed';
    btn.title = err.message;
  }
  setTimeout(() => { btn.textContent = 'Copy'; }, 1500);
};

// --- 1. OVERVIEW ---
async function renderOverview(sub) {
  activeSub = sub;
  const d = await api('overview');
  const envList = envRowsFrom(d.env);
  setSidebar(`
    <div class="side-group">Overview</div>
    <button class="nav ${sub === 'summary' ? 'active' : ''}" onclick="renderOverview('summary')"><span>Health &amp; Summary</span></button>
    <button class="nav ${sub === 'env' ? 'active' : ''}" onclick="renderOverview('env')"><span>Environment (.env)</span><span class="nav-count">${envList.length}</span></button>
    <button class="nav ${sub === 'cache' ? 'active' : ''}" onclick="renderOverview('cache')"><span>Cache</span></button>
    <div class="side-group">Quick Jump</div>
    <button class="nav" onclick="switchTab('routes','pages')"><span>Pages</span><span class="nav-count">${d.pagesCount}</span></button>
    <button class="nav" onclick="switchTab('routes','endpoints')"><span>JSON Endpoints</span><span class="nav-count">${d.endpointsCount}</span></button>
    <button class="nav" onclick="switchTab('routes','rpc')"><span>Server Functions</span><span class="nav-count">${d.serverFunctionsCount}</span></button>
    <button class="nav" onclick="switchTab('db','tables')"><span>DB Tables</span><span class="nav-count">${d.dbConnected ? d.tablesCount : '—'}</span></button>
  `);

  if (sub === 'env') {
    const envRows = envList.map((e, i) => `<tr>
        <td><code>${esc(e.key)}</code></td>
        <td><code id="env-val-${i}" class="env-val">${esc(e.value)}</code></td>
        <td class="env-actions">
          ${e.masked ? `<button class="btn sec sm" id="env-eye-${i}" onclick="toggleEnv(${i})">Unmask</button>` : ''}
          <button class="btn sec sm" id="env-copy-${i}" onclick="copyEnv(${i})">Copy</button>
        </td></tr>`).join('')
      || '<tr><td colspan="3" class="muted">No .env variables loaded via Env::load()</td></tr>';
    setMain(`
      <h1>Environment (.env — the middle of secrets is hidden) <button class="btn sec" onclick="renderOverview('env')">Refresh</button></h1>
      <div class="card"><table><thead><tr><th>Key</th><th>Value</th><th></th></tr></thead><tbody>${envRows}</tbody></table></div>
    `);
    return;
  }

  if (sub === 'cache') {
    const c = await api('cache');
    const left = e => e.expiresAt === null ? 'until forgotten' : Math.max(0, e.expiresAt - c.now) + ' s';
    const rows = (c.entries || []).map(e => `<tr><td><code>${esc(e.key)}</code></td><td>${e.bytes} B</td><td>${esc(left(e))}</td><td style="text-align:right"><button class="btn sec" data-k="${esc(e.key)}" onclick="cacheForget(this.dataset.k)">Forget</button></td></tr>`).join('')
      || `<tr><td colspan="4" class="muted">${c.error ? esc(c.error) : (c.listed ? 'Nothing is cached. Keep a slow result with <code>Cache::remember(key, seconds, fn)</code>.' : 'This store can\'t list its keys.')}</td></tr>`;
    setMain(`
      <h1>Cache (${esc(c.store)}) <div class="row"><button class="btn sec" onclick="cacheFlush()">Flush</button><button class="btn sec" onclick="renderOverview('cache')">Refresh</button></div></h1>
      <div class="card"><div style="overflow:auto"><table><thead><tr><th>Key</th><th>Size</th><th>Time left</th><th></th></tr></thead><tbody>${rows}</tbody></table></div></div>`);
    return;
  }

  const lc = d.lastCompile;
  const compileVal = lc ? `${lc.durationMs} ms` : `${d.refreshMs ?? 0} ms`;
  const compileNote = lc ? `${lc.compiledFiles} file${lc.compiledFiles === 1 ? '' : 's'} at ${lc.time}` : 'cache check';

  setMain(`
    <h1>Overview <button class="btn sec" onclick="renderOverview('summary')">Refresh</button></h1>
    <div class="grid">
      <div class="stat"><div class="label">Components</div><div class="val">${d.componentsCount ?? 0}</div><div class="muted" style="font-size:11px;margin-top:2px">${d.interactiveComponentsCount ?? 0} interactive · ${d.staticComponentsCount ?? 0} static</div></div>
      <div class="stat"><div class="label">Last Compile</div><div class="val">${esc(compileVal)}</div><div class="muted" style="font-size:11px;margin-top:2px">${esc(compileNote)}</div></div>
      <div class="stat"><div class="label">Pages</div><div class="val">${d.pagesCount}</div></div>
      <div class="stat"><div class="label">JSON Endpoints</div><div class="val">${d.endpointsCount}</div></div>
      <div class="stat"><div class="label">Server Functions</div><div class="val">${d.serverFunctionsCount}</div></div>
      <div class="stat"><div class="label">DB Tables</div><div class="val">${d.dbConnected ? d.tablesCount : '—'}</div></div>
      <div class="stat"><div class="label">PHP Version</div><div class="val">${esc(d.phpVersion)}</div></div>
      <div class="stat"><div class="label">Recent Errors</div><div class="val" style="color:${d.recentErrors ? 'var(--err)' : 'var(--ok)'}">${d.recentErrors}</div></div>
    </div>
    <div class="card">
      <div class="card-head"><span>Project Info</span><span>Navigation: ${esc(d.navigation)}</span></div>
      <table><tbody>
        <tr><td class="muted" style="width:180px">Root</td><td><code>${esc(d.root)}</code></td></tr>
        <tr><td class="muted">Source Files</td><td>${d.filesCount ?? 0} <code>.lyn</code> files</td></tr>
        <tr><td class="muted">Last Compile Run</td><td><code>${esc(compileVal)}</code> (${esc(compileNote)}, check: ${d.refreshMs ?? 0} ms)</td></tr>
        <tr><td class="muted">Database</td><td><code>${d.dbConnected ? esc(d.dbDriver) + ' (' + d.tablesCount + ' tables)' : 'Not connected'}</code></td></tr>
        <tr><td class="muted">Recorded Requests</td><td>${d.recentRequests}</td></tr>
      </tbody></table>
    </div>`);
}

window.cacheForget = async (key) => { await api('cache/forget', {method:'POST', body: JSON.stringify({key})}); renderOverview('cache'); };
window.cacheFlush = async () => { await api('cache/flush', {method:'POST'}); renderOverview('cache'); };

// --- 2. ROUTES & RPC ---
async function renderRoutes(sub) {
  activeSub = sub;
  const [d, svc] = await Promise.all([api('routes'), api('services')]);
  cache.routes = d;
  setSidebar(`
    <div class="side-group">Routes &amp; RPC</div>
    <button class="nav ${sub === 'pages' ? 'active' : ''}" onclick="renderRoutes('pages')"><span>Pages</span><span class="nav-count">${d.pages.length}</span></button>
    <button class="nav ${sub === 'endpoints' ? 'active' : ''}" onclick="renderRoutes('endpoints')"><span>JSON Endpoints</span><span class="nav-count">${d.endpoints.length}</span></button>
    <button class="nav ${sub === 'rpc' ? 'active' : ''}" onclick="renderRoutes('rpc')"><span>Server Functions</span><span class="nav-count">${d.serverFunctions.length}</span></button>
    <button class="nav ${sub === 'services' ? 'active' : ''}" onclick="renderRoutes('services')"><span>Microservices</span><span class="nav-count">${(svc.services || []).length}</span></button>
    <div class="side-group">Tools</div>
    <button class="nav ${sub === 'playground' ? 'active' : ''}" onclick="renderRoutes('playground')"><span>RPC Playground</span></button>
  `);

  const attrs = list => (list || []).map(a => `<span class="badge b-attr">${esc(a)}</span>`).join('');

  if (sub === 'services') {
    const sRows = (svc.services || []).map(s => `<tr>
      <td><strong>${esc(s.name)}</strong></td>
      <td><code>${esc(s.url)}</code></td>
      <td>${(s.prefixes || []).map(p => `<span class="badge b-attr">${esc(p)}</span>`).join('') || '<span class="muted">manual</span>'}</td>
      <td>${s.timeoutSeconds}s · ${s.retries} retr${s.retries === 1 ? 'y' : 'ies'}</td>
      <td>${s.signed ? '<span class="badge b-get">HMAC Signed</span>' : '<span class="badge b-warn">Unsigned</span>'}</td>
    </tr>`).join('') || '<tr><td colspan="5" class="muted">No remote microservices registered. Call <code>Mesh::register(\'billing\', \'http://.../rpc\', prefixes: [\'Billing\\\\\'])</code> in bootstrap.php.</td></tr>';
    setMain(`
      <h1>Microservices Mesh <span class="badge b-post">self: ${esc(svc.self || 'app')}</span></h1>
      <div class="card"><table><thead><tr><th>Service</th><th>RPC URL</th><th>Prefixes</th><th>Policy</th><th>Auth</th></tr></thead><tbody>${sRows}</tbody></table></div>`);
    return;
  }

  if (sub === 'playground') {
    const prefill = cache.rpcTarget || '';
    setMain(`
      <h1>RPC Playground (POST /_lyn/rpc)</h1>
      <div class="card"><div class="pad">
        <div class="row" style="margin-bottom:10px">
          <input id="rpc-fn" value="${esc(prefill)}" placeholder="Server function name (e.g. App\\Ui\\save)" style="flex:1">
          <button class="btn" onclick="runRpc()">Invoke</button>
        </div>
        <textarea id="rpc-args" placeholder='JSON args array or object, e.g. ["hello"]'>[]</textarea>
        <pre id="rpc-out" style="margin-top:10px" class="muted">Response will appear here...</pre>
      </div></div>`);
    return;
  }

  if (sub === 'endpoints') {
    const rows = d.endpoints.map(e => `<tr><td><span class="badge b-post">${esc(e.method)}</span></td><td><code>${esc(e.path)}</code></td><td><code>${esc(e.function)}</code></td><td>${attrs(e.attributes)}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">No JSON endpoints</td></tr>';
    setMain(`<h1>JSON Endpoints (${d.endpoints.length}) <button class="btn sec" onclick="renderRoutes('endpoints')">Refresh</button></h1>
      <div class="card"><table><thead><tr><th>Method</th><th>Path</th><th>Function</th><th>Attributes</th></tr></thead><tbody>${rows}</tbody></table></div>`);
    return;
  }

  if (sub === 'rpc') {
    const rows = d.serverFunctions.map(f => `<tr><td><code>${esc(f.function)}(${f.params.map(p => p.type + ' $' + p.name).join(', ')})</code></td><td>${attrs(f.attributes)}</td><td style="text-align:right"><button class="btn sec" data-fn="${esc(f.function)}" onclick="fillRpc(this.dataset.fn)">Test</button></td></tr>`).join('') || '<tr><td colspan="3" class="muted">No server functions</td></tr>';
    setMain(`<h1>Server Functions (${d.serverFunctions.length}) <button class="btn sec" onclick="renderRoutes('rpc')">Refresh</button></h1>
      <div class="card"><table><thead><tr><th>Signature</th><th>Attributes</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>`);
    return;
  }

  const rows = d.pages.map(p => `<tr><td><span class="badge b-get">GET</span></td><td><a href="${esc(p.path)}" style="color:var(--link)">${esc(p.path)}</a></td><td><code>${esc(p.component)}</code></td><td>${attrs(p.attributes)}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">No pages</td></tr>';
  setMain(`<h1>Pages (${d.pages.length}) <button class="btn sec" onclick="renderRoutes('pages')">Refresh</button></h1>
    <div class="card"><table><thead><tr><th>Method</th><th>Path</th><th>Component</th><th>Attributes</th></tr></thead><tbody>${rows}</tbody></table></div>`);
}

window.fillRpc = fn => { cache.rpcTarget = fn; renderRoutes('playground'); };
window.runRpc = async () => {
  const fn = document.getElementById('rpc-fn').value.trim();
  const out = document.getElementById('rpc-out');
  try {
    const args = JSON.parse(document.getElementById('rpc-args').value || '[]');
    const t0 = performance.now();
    const res = await fetch('/_lyn/rpc', {
      method: 'POST',
      headers: {'Content-Type':'application/json', 'X-Lyn-Rpc':'1'},
      body: JSON.stringify({fn, args})
    });
    const body = await res.json();
    out.textContent = `HTTP ${res.status} (${(performance.now() - t0).toFixed(1)} ms)\n` + JSON.stringify(body, null, 2);
  } catch (e) { out.textContent = 'Error: ' + e.message; }
};

// --- 3. AUTH & MIDDLEWARE ---
let mwFilter = 'all';
let mwDataCache = null;

async function renderAuth(sub) {
  activeSub = sub;
  const [imp, mw] = await Promise.all([api('impersonation'), api('middlewares')]);
  mwDataCache = mw;

  setSidebar(`
    <div class="side-group">Auth &amp; Identity</div>
    <button class="nav ${sub === 'impersonation' ? 'active' : ''}" onclick="renderAuth('impersonation')"><span>Account Impersonation</span><span class="nav-count">${(imp.accounts || []).length}</span></button>
    <div class="side-group">Middleware</div>
    <button class="nav ${sub === 'matrix' ? 'active' : ''}" onclick="renderAuth('matrix')"><span>Route Matrix</span><span class="nav-count">${(mw.routes || []).length}</span></button>
    <button class="nav ${sub === 'global' ? 'active' : ''}" onclick="renderAuth('global')"><span>Global Stack</span><span class="nav-count">${(mw.global || []).length}</span></button>
    <button class="nav ${sub === 'builtin' ? 'active' : ''}" onclick="renderAuth('builtin')"><span>Built-in Guards</span><span class="nav-count">${(mw.builtin || []).length}</span></button>
  `);

  if (sub === 'global') {
    const rows = (mw.global || []).map((g, i) => `<tr><td>${i + 1}</td><td><code>${esc(g)}</code></td><td><span class="badge b-get">Active</span></td></tr>`).join('')
      || '<tr><td colspan="3" class="muted">No global middlewares registered via <code>$app->use(...)</code>.</td></tr>';
    setMain(`<h1>Global HTTP Middleware Stack (${(mw.global || []).length})</h1>
      <div class="card"><table><thead><tr><th>#</th><th>Middleware</th><th>Status</th></tr></thead><tbody>${rows}</tbody></table></div>`);
    return;
  }

  if (sub === 'builtin') {
    const rows = (mw.builtin || []).map(b => `<tr><td><code>${esc(b.name)}</code></td><td><code>${esc(b.usage)}</code></td><td class="muted">${esc(b.description)}</td></tr>`).join('');
    setMain(`<h1>Built-in Middlewares &amp; Guards</h1>
      <div class="card"><table><thead><tr><th>Name</th><th>Usage</th><th>Purpose</th></tr></thead><tbody>${rows}</tbody></table></div>`);
    return;
  }

  if (sub === 'matrix') {
    setMain(`
      <h1>Route &amp; RPC Middleware Matrix (${(mw.routes || []).length})
        <div class="row">
          <button class="btn sec" onclick="setMwFilter('all')">All</button>
          <button class="btn sec" onclick="setMwFilter('protected')">Protected</button>
          <button class="btn sec" onclick="setMwFilter('public')">Public</button>
          <button class="btn sec" onclick="setMwFilter('page')">Pages</button>
          <button class="btn sec" onclick="setMwFilter('endpoint')">Endpoints</button>
          <button class="btn sec" onclick="setMwFilter('rpc')">RPC</button>
        </div>
      </h1>
      <div class="card"><table><thead><tr><th>Kind</th><th>Route / Function</th><th>Middlewares &amp; Attributes</th><th>Access</th></tr></thead><tbody id="mw-matrix-body"></tbody></table></div>`);
    renderMwMatrix();
    return;
  }

  const user = imp.currentUser;
  const userLabel = user
    ? `${esc(user.name || user.fullName || user.email || ('User #' + (user.id ?? '?')))} ${user.email ? `(${esc(user.email)})` : ''}`
    : 'Guest (not signed in)';
  const statusBadge = imp.isImpersonating
    ? '<span class="badge b-warn">IMPERSONATING</span>'
    : (user ? '<span class="badge b-get">SIGNED IN</span>' : '<span class="badge" style="background:var(--panel2);color:var(--muted)">GUEST</span>');

  const accRows = (imp.accounts || []).map(a => {
    const id = a.id ?? '';
    const email = a.email ?? '';
    const name = a.name || a.fullName || email || ('#' + id);
    const role = a.role || a.roleLabel || a.status || '—';
    const isCurrent = user && ((id !== '' && String(user.id) === String(id)) || (email !== '' && user.email === email));
    return `<tr>
      <td><code>${esc(id)}</code></td>
      <td><strong>${esc(name)}</strong>${email ? `<div class="muted" style="font-size:12px">${esc(email)}</div>` : ''}</td>
      <td><span class="badge b-attr">${esc(role)}</span></td>
      <td style="text-align:right">${isCurrent
        ? '<span class="badge b-get">Active</span>'
        : `<button class="btn sec" data-id="${esc(id)}" data-email="${esc(email)}" onclick="impersonateAccount(this.dataset.id, this.dataset.email)">Impersonate</button>`}</td>
    </tr>`;
  }).join('') || '<tr><td colspan="4" class="muted">No accounts discovered. Connect a DB with a <code>users</code> table or configure <code>Auth::configure(accountsResolver: ...)</code>.</td></tr>';

  setMain(`
    <h1>Account Impersonation (Dev Only) <div class="row">${statusBadge}${imp.isImpersonating || user ? '<button class="btn danger" onclick="stopImpersonating()">Stop Impersonating / Sign Out</button>' : ''}</div></h1>
    <div class="card">
      <div class="pad" style="border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
        <div>Active session: <strong>${userLabel}</strong></div>
        <div class="row">
          <input id="imp-id" placeholder="User ID or email..." style="width:200px">
          <button class="btn" onclick="impersonateManual()">Impersonate</button>
        </div>
      </div>
      <table><thead><tr><th>ID</th><th>Account</th><th>Role</th><th></th></tr></thead><tbody>${accRows}</tbody></table>
    </div>`);
}

function renderMwMatrix() {
  const body = document.getElementById('mw-matrix-body');
  if (!body || !mwDataCache) return;
  const rows = (mwDataCache.routes || []).filter(r => {
    if (mwFilter === 'protected') return r.protected;
    if (mwFilter === 'public') return !r.protected;
    if (mwFilter === 'page' || mwFilter === 'endpoint' || mwFilter === 'rpc') return r.kind === mwFilter;
    return true;
  });
  body.innerHTML = rows.map(r => {
    const attrs = (r.middlewares || []).map(a => `<span class="badge b-attr">${esc(a)}</span>`).join('') || '<span class="muted">none</span>';
    const access = r.protected ? '<span class="badge b-get">Protected</span>' : '<span class="badge b-warn">Public</span>';
    return `<tr>
      <td><span class="badge ${r.kind === 'page' ? 'b-get' : 'b-post'}">${esc(r.method)}</span></td>
      <td><code>${esc(r.target)}</code><div class="muted" style="font-size:11px">${esc(r.symbol)}</div></td>
      <td>${attrs}</td>
      <td>${access}</td>
    </tr>`;
  }).join('') || '<tr><td colspan="4" class="muted">No matching routes.</td></tr>';
}

window.setMwFilter = f => { mwFilter = f; renderMwMatrix(); };
window.impersonateAccount = async (id, email) => {
  await api('impersonation/start', {method:'POST', body: JSON.stringify({id, email})});
  renderAuth('impersonation');
  refreshChrome();
};
window.impersonateManual = async () => {
  const v = document.getElementById('imp-id').value.trim();
  if (!v) return;
  const payload = v.includes('@') ? {email: v} : {id: v};
  await api('impersonation/start', {method:'POST', body: JSON.stringify(payload)});
  renderAuth('impersonation');
  refreshChrome();
};
window.stopImpersonating = async () => {
  await api('impersonation/stop', {method:'POST'});
  renderAuth('impersonation');
  refreshChrome();
};

// --- 4. DATABASE & MIGRATIONS (Sidebar lists every table directly!) ---
async function renderDb(sub) {
  activeSub = sub;
  const [t, m, q] = await Promise.all([api('db/tables'), api('migrations'), api('queue')]);
  if (!t.connected) {
    setSidebar('<div class="side-group">Database</div><div class="pad muted" style="font-size:12px">Not connected</div>');
    setMain('<h1>Database &amp; Migrations</h1><div class="card"><div class="pad muted">No database connected. Call <code>Db::connect(\'sqlite:...\')</code> in your bootstrap file.</div></div>');
    return;
  }

  const qStats = q.stats || {pending:0, delayed:0, reserved:0, failed:0, queues:{}};
  const qTotal = (qStats.pending || 0) + (qStats.delayed || 0) + (qStats.reserved || 0) + (qStats.failed || 0);

  const tableNav = (t.tables || []).map(tb => {
    const key = 'table:' + tb.name;
    return `<button class="nav ${sub === key ? 'active' : ''}" data-t="${esc(tb.name)}" onclick="renderDb('table:' + this.dataset.t)"><span>${esc(tb.name)}</span><span class="nav-count">${tb.rows}</span></button>`;
  }).join('');

  setSidebar(`
    <div class="side-group">Tools</div>
    <button class="nav ${sub === 'tables' ? 'active' : ''}" onclick="renderDb('tables')"><span>All Tables</span><span class="nav-count">${t.tables.length}</span></button>
    <button class="nav ${sub === 'sql' ? 'active' : ''}" onclick="renderDb('sql')"><span>SQL Runner</span></button>
    <button class="nav ${sub === 'migrations' ? 'active' : ''}" onclick="renderDb('migrations')"><span>Migrations</span><span class="nav-count">${(m.migrations || []).length}</span></button>
    <button class="nav ${sub === 'queue' ? 'active' : ''}" onclick="renderDb('queue')"><span>Queue &amp; Jobs</span><span class="nav-count">${qTotal}</span></button>
    <div class="side-group">Tables (${esc(t.driver)})</div>
    ${tableNav}
  `);

  if (sub === 'queue') {
    const fmtTs = (ts) => ts ? new Date(ts * 1000).toLocaleString() : '—';
    const nowSec = Math.floor(Date.now() / 1000);
    const jobRows = (q.jobs || []).map(j => {
      const stateBadge = j.reservedAt
        ? '<span class="badge b-warn">reserved</span>'
        : (j.availableAt > nowSec ? '<span class="badge b-post">delayed</span>' : '<span class="badge b-get">ready</span>');
      return `<tr>
        <td><code>#${j.id}</code></td>
        <td><code>${esc(j.queue)}</code></td>
        <td><code>${esc(j.name)}</code> ${stateBadge}</td>
        <td>${j.priority}</td>
        <td>${j.attempts}/${j.maxAttempts}</td>
        <td style="white-space:nowrap">${esc(fmtTs(j.availableAt))}</td>
        <td><code style="font-size:11px">${esc(JSON.stringify(j.payload || {}))}</code></td>
        <td style="color:var(--err);font-size:11px">${esc(j.lastError || '')}</td>
      </tr>`;
    }).join('') || '<tr><td colspan="8" class="muted">No active or delayed jobs in queue. Dispatch jobs with <code>dispatch(\'job_name\', [...])</code>.</td></tr>';

    const failRows = (q.failed || []).map(f => `<tr>
      <td><code>#${f.id}</code></td>
      <td><code>${esc(f.queue)}</code></td>
      <td><code>${esc(f.name)}</code></td>
      <td><code>${esc(f.exception_class || '')}</code></td>
      <td style="color:var(--err);font-size:11px">${esc(f.error_message || '')}</td>
      <td><code style="font-size:11px">${esc(f.payload || '{}')}</code></td>
      <td style="white-space:nowrap;text-align:right">
        <button class="btn sec" data-id="${f.id}" onclick="queueRetry(Number(this.dataset.id))">Retry</button>
        <button class="btn sec" data-id="${f.id}" onclick="queueForget(Number(this.dataset.id))">Forget</button>
      </td>
    </tr>`).join('') || '<tr><td colspan="7" class="muted">No failed jobs in dead-letter table.</td></tr>';

    const progItems = q.progress || [];
    const progRows = progItems.map(p => {
      const pct = Math.max(0, Math.min(100, Number(p.progress || 0)));
      const stCls = p.status === 'completed' ? 'b-get' : (p.status === 'failed' ? 'b-post' : 'b-warn');
      const barCol = p.status === 'failed' ? 'var(--err)' : (p.status === 'completed' ? 'var(--ok)' : 'var(--accent)');
      return `<tr>
        <td><code>#${p.jobId}</code></td>
        <td><code>${esc(p.queue)}</code></td>
        <td><code>${esc(p.name)}</code></td>
        <td><span class="badge ${stCls}">${esc(p.status)}</span></td>
        <td style="min-width:140px">
          <div style="display:flex;align-items:center;gap:8px">
            <div style="flex:1;height:6px;background:var(--border);border-radius:3px;overflow:hidden"><div style="width:${pct}%;height:100%;background:${barCol}"></div></div>
            <span style="font-size:11px;min-width:30px;text-align:right">${pct}%</span>
          </div>
        </td>
        <td style="font-size:12px">${esc(p.message || p.error || '—')}</td>
        <td style="white-space:nowrap">${esc(fmtTs(p.updatedAt))}</td>
      </tr>`;
    }).join('') || '<tr><td colspan="7" class="muted">No tracked progress yet. Call <code>$job->progress($pct, $msg)</code> inside a job handler.</td></tr>';

    setMain(`
      <h1>Queue &amp; Jobs <div class="row">
        <button class="btn" onclick="queueWork()">Work Ready Jobs</button>
        <button class="btn sec" onclick="queueRetry(0, true)">Retry All Failed</button>
        <button class="btn sec" onclick="queueForget(0, true)">Flush Failed</button>
        <button class="btn sec" onclick="renderDb('queue')">Refresh</button>
      </div></h1>
      <div class="grid">
        <div class="stat"><div class="label">Pending (Ready)</div><div class="val">${qStats.pending || 0}</div></div>
        <div class="stat"><div class="label">Delayed</div><div class="val">${qStats.delayed || 0}</div></div>
        <div class="stat"><div class="label">Reserved</div><div class="val">${qStats.reserved || 0}</div></div>
        <div class="stat"><div class="label">Failed (Dead-Letter)</div><div class="val" style="color:${qStats.failed ? 'var(--err)' : 'var(--ok)'}">${qStats.failed || 0}</div></div>
      </div>
      <div id="queue-msg" class="muted" style="font-size:12px;margin-bottom:10px"></div>
      <div class="card">
        <div class="card-head"><span>Active &amp; Delayed Jobs</span><span>${(q.jobs || []).length} shown</span></div>
        <div style="overflow:auto"><table><thead><tr><th>ID</th><th>Queue</th><th>Job</th><th>Prio</th><th>Attempts</th><th>Available</th><th>Payload</th><th>Last Error</th></tr></thead><tbody>${jobRows}</tbody></table></div>
      </div>
      <div class="card" style="margin-top:14px">
        <div class="card-head"><span>Job Progress</span><span>${progItems.length} tracked</span></div>
        <div style="overflow:auto"><table><thead><tr><th>Job ID</th><th>Queue</th><th>Job</th><th>Status</th><th>Progress</th><th>Message</th><th>Updated</th></tr></thead><tbody>${progRows}</tbody></table></div>
      </div>
      <div class="card" style="margin-top:14px">
        <div class="card-head"><span>Dead-Letter (Failed Jobs)</span><span>${(q.failed || []).length} shown</span></div>
        <div style="overflow:auto"><table><thead><tr><th>ID</th><th>Queue</th><th>Job</th><th>Exception</th><th>Error</th><th>Payload</th><th></th></tr></thead><tbody>${failRows}</tbody></table></div>
      </div>`);
    return;
  }

  if (sub.startsWith('table:')) {
    const name = sub.slice(6);
    const d = await api('db/rows?table=' + encodeURIComponent(name));
    const cols = (d.columns || []).map(c => c.name);
    const head = cols.map(c => `<th>${esc(c)}</th>`).join('');
    const body = (d.items || []).map(r => '<tr>' + cols.map(c => `<td><code>${esc(r[c])}</code></td>`).join('') + '</tr>').join('') || `<tr><td colspan="${cols.length}" class="muted">Empty table</td></tr>`;
    setMain(`
      <h1>Table: ${esc(name)} <span class="badge b-get">${d.total} rows</span></h1>
      <div class="card"><div style="overflow:auto"><table><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table></div></div>`);
    return;
  }

  if (sub === 'sql') {
    setMain(`
      <h1>SQL Query Runner (${esc(t.driver)})</h1>
      <div class="card">
        <div class="card-head"><span>Query</span><label style="font-weight:400;text-transform:none"><input type="checkbox" id="sql-write"> Allow write queries</label></div>
        <div class="pad">
          <textarea id="sql-input" placeholder="SELECT * FROM members LIMIT 20"></textarea>
          <div class="row" style="margin-top:8px"><button class="btn" onclick="runSql()">Execute</button></div>
          <div id="sql-out" style="margin-top:10px" class="muted">Results appear here...</div>
        </div>
      </div>`);
    return;
  }

  if (sub === 'migrations') {
    const migRows = (m.migrations || []).map(r => `<tr><td><code>${esc(r.migration)}</code></td><td><span class="badge ${r.status === 'ran' ? 'b-get' : 'b-warn'}">${esc(r.status)}</span></td><td>${r.batch ?? '—'}</td><td>${esc(r.ran_at ?? '—')}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">No migrations found in ' + esc(m.directory) + '</td></tr>';
    setMain(`
      <h1>Migrations <div class="row"><button class="btn" onclick="runMigrate()">Run Migrations</button><button class="btn sec" onclick="runRollback()">Rollback Last Batch</button></div></h1>
      <div class="card"><div class="card-head"><span>Directory</span><code>${esc(m.directory)}</code></div><table><thead><tr><th>File</th><th>Status</th><th>Batch</th><th>Ran At</th></tr></thead><tbody>${migRows}</tbody></table></div>`);
    return;
  }

  const tableRows = t.tables.map(tb => `<tr><td><code>${esc(tb.name)}</code></td><td>${tb.rows}</td><td>${tb.columns.map(c => `<code>${esc(c.name)}</code>`).join(', ')}</td><td style="text-align:right"><button class="btn sec" data-t="${esc(tb.name)}" onclick="renderDb('table:' + this.dataset.t)">Browse</button></td></tr>`).join('') || '<tr><td colspan="4" class="muted">No tables yet</td></tr>';
  setMain(`
    <h1>Database Tables (${esc(t.driver)}) <div class="row"><button class="btn sec" onclick="renderDb('sql')">SQL Runner</button><button class="btn" onclick="renderDb('migrations')">Migrations</button></div></h1>
    <div class="card"><table><thead><tr><th>Table</th><th>Rows</th><th>Columns</th><th></th></tr></thead><tbody>${tableRows}</tbody></table></div>`);
}

window.runSql = async () => {
  const sql = document.getElementById('sql-input').value;
  const allowWrite = document.getElementById('sql-write').checked;
  const out = document.getElementById('sql-out');
  out.className = 'muted';
  out.textContent = 'Running...';
  let res;
  try {
    res = await api('db/query', {method:'POST', body: JSON.stringify({sql, allowWrite})});
  } catch (err) {
    res = { error: err.message };
  }
  sqlResult = res;
  showSqlResult('table');
};
// The last result, shown as a table of its rows, or as the JSON the server sent
let sqlResult = null;
function sqlCell(v) {
  if (v === null || v === undefined) return '<span class="muted">NULL</span>';
  if (typeof v === 'object') return `<code>${esc(JSON.stringify(v))}</code>`;
  const s = String(v);
  return s.length > 300 ? `<span title="${esc(s)}">${esc(s.slice(0, 300))}…</span>` : esc(s);
}
function sqlTable(rows) {
  const cols = [];
  rows.forEach(r => Object.keys(r || {}).forEach(k => { if (!cols.includes(k)) cols.push(k); }));
  if (!cols.length) return '<div class="muted">No rows.</div>';
  const head = cols.map(c => `<th>${esc(c)}</th>`).join('');
  const body = rows.map(r => `<tr>${cols.map(c => `<td>${sqlCell((r || {})[c])}</td>`).join('')}</tr>`).join('');
  return `<div class="card" style="margin:0"><div style="overflow:auto;max-height:60vh"><table><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table></div></div>`;
}
window.showSqlResult = (view) => {
  const out = document.getElementById('sql-out');
  const res = sqlResult;
  if (!out || !res) return;
  out.className = '';
  if (res.error) {
    out.innerHTML = `<span class="badge b-err">Error</span> ${esc(res.error)}`;
    return;
  }
  const time = res.durationMs !== undefined ? ` in ${esc(res.durationMs)} ms` : '';
  if (res.type === 'statement') {
    out.innerHTML = `<span class="badge b-get">OK</span> ${esc(res.affected)} row(s) affected${time}`;
    return;
  }
  const rows = Array.isArray(res.rows) ? res.rows : [];
  const shown = rows.length < (res.count ?? rows.length) ? `, first ${rows.length} shown` : '';
  const views = `<div class="row" style="gap:6px">
      <button class="btn sm ${view === 'table' ? '' : 'sec'}" onclick="showSqlResult('table')">Table</button>
      <button class="btn sm ${view === 'json' ? '' : 'sec'}" onclick="showSqlResult('json')">JSON</button></div>`;
  out.innerHTML = `<div class="row" style="justify-content:space-between;margin-bottom:8px">
      <span class="muted">${esc(res.count ?? rows.length)} row(s)${shown}${time}</span>${views}</div>`
    + (view === 'json' ? `<pre>${esc(JSON.stringify(res, null, 2))}</pre>` : sqlTable(rows));
};
window.runMigrate = async () => { await api('migrations/run', {method:'POST'}); renderDb('migrations'); refreshChrome(); };
window.runRollback = async () => { await api('migrations/rollback', {method:'POST'}); renderDb('migrations'); refreshChrome(); };
window.queueWork = async () => {
  const res = await api('queue/work', {method:'POST', body: JSON.stringify({})});
  await renderDb('queue');
  const el = document.getElementById('queue-msg');
  if (el) el.textContent = res.error ? ('Error: ' + res.error) : (`Processed ${res.processed ?? 0} job(s).`);
};
window.queueRetry = async (id, all = false) => {
  const res = await api('queue/retry', {method:'POST', body: JSON.stringify(all ? {all:true} : {id})});
  await renderDb('queue');
  const el = document.getElementById('queue-msg');
  if (el) el.textContent = res.error ? ('Error: ' + res.error) : (`Re-queued ${res.retried ?? 0} failed job(s).`);
};
window.queueForget = async (id, all = false) => {
  const res = await api('queue/forget', {method:'POST', body: JSON.stringify(all ? {all:true} : {id})});
  await renderDb('queue');
  const el = document.getElementById('queue-msg');
  if (el) el.textContent = res.error ? ('Error: ' + res.error) : (`Removed ${res.removed ?? 0} failed job(s).`);
};

// --- 4B. UI LIBRARY & MODEL CRUD GENERATOR ---
async function renderUi(sub) {
  activeSub = sub;
  const d = await api('ui/catalog');
  cache.ui = d;

  setSidebar(`
    <div class="side-group">UI Library</div>
    <button class="nav ${sub === 'catalog' ? 'active' : ''}" onclick="renderUi('catalog')"><span>Built-in UI Kit</span><span class="nav-count">${(d.catalog || []).length}</span></button>
    <button class="nav ${sub === 'remote' ? 'active' : ''}" onclick="renderUi('remote')"><span>Online Explorer</span><span class="nav-count">GH</span></button>
    <button class="nav ${sub === 'crud' ? 'active' : ''}" onclick="renderUi('crud')"><span>CRUD Generator</span></button>
    <div class="side-group">Share Online</div>
    <button class="nav ${sub === 'export' ? 'active' : ''}" onclick="renderUi('export')"><span>Export Bundle</span></button>
    <button class="nav ${sub === 'install' ? 'active' : ''}" onclick="renderUi('install')"><span>Install Bundle</span></button>
    <div class="pad muted" style="font-size:11px;margin-top:8px">Target: <code>${esc(d.componentsDir)}</code></div>
  `);

  if (sub === 'remote') {
    const repo = cache.remoteRepo || 'lynjsx/php-components';
    const branch = cache.remoteBranch || 'main';
    cache.remCategory = '';
    cache.remTag = '';
    setMain(`
      <h1>Online Component Explorer <a href="https://github.com/${esc(repo)}" target="_blank" class="pill" style="color:var(--link);font-weight:500">${esc(repo)} ↗</a></h1>
      <div class="card"><div class="pad">
        <div class="row" style="margin-bottom:10px">
          <input id="rem-repo" value="${esc(repo)}" placeholder="owner/repo" style="width:220px">
          <input id="rem-branch" value="${esc(branch)}" placeholder="main" style="width:80px">
          <select id="rem-cat" onchange="cache.remCategory = this.value; renderRemoteList()" style="min-width:150px"><option value="">All Categories</option></select>
          <input id="rem-search" placeholder="Search name, description, tags..." oninput="renderRemoteList()" style="flex:1;min-width:180px">
          <button class="btn sec" onclick="loadRemoteCatalog(true)">Refresh</button>
        </div>
        <div id="rem-tags" class="row" style="gap:6px"></div>
      </div></div>
      <div id="rem-msg"></div>
      <div id="rem-preview"></div>
      <div id="rem-list"><div class="card"><div class="pad muted">Loading components from <code>${esc(repo)}</code>...</div></div></div>`);
    loadRemoteCatalog(false);
    return;
  }

  if (sub === 'crud') {
    const tableOpts = (d.tables || []).map(t => `<option value="${esc(t)}">${esc(t)}</option>`).join('');
    setMain(`
      <h1>Model / Table CRUD Generator</h1>
      <div class="card"><div class="pad">
        <div class="row" style="margin-bottom:12px">
          <div style="flex:1;min-width:200px">
            <div class="muted" style="font-size:12px;margin-bottom:4px">Pick existing DB table (optional)</div>
            <select id="crud-table" style="width:100%" onchange="if(this.value) document.getElementById('crud-model').value = this.value">
              <option value="">— Select table to introspect —</option>
              ${tableOpts}
            </select>
          </div>
          <div style="flex:1;min-width:200px">
            <div class="muted" style="font-size:12px;margin-bottom:4px">Model or Table Name</div>
            <input id="crud-model" placeholder="e.g. Product or store_products" style="width:100%">
          </div>
        </div>
        <div style="margin-bottom:12px">
          <div class="muted" style="font-size:12px;margin-bottom:4px">Fields override (leave blank to introspect Model / SQLite columns)</div>
          <input id="crud-fields" placeholder="title:string,price:float,category:string,notes:string:nullable" style="width:100%">
        </div>
        <div class="row" style="margin-bottom:14px">
          <label><input type="checkbox" id="crud-virtual"> VirtualList mode (10,000+ rows)</label>
          <label><input type="checkbox" id="crud-auth"> Protect with <code>#[Auth]</code></label>
          <label><input type="checkbox" id="crud-force"> Overwrite if exists</label>
        </div>
        <button class="btn" onclick="generateCrudUi()">Generate CRUD Page</button>
        <pre id="crud-out" style="margin-top:12px" class="muted">Generated file path and live route will appear here...</pre>
      </div></div>`);
    return;
  }

  if (sub === 'export') {
    const fileOpts = (d.files || []).map(f => `<option value="${esc(f)}">${esc(f)}</option>`).join('');
    setMain(`
      <h1>Export Shareable UI Bundle (<code>.lyn-ui.json</code>)</h1>
      <div class="card"><div class="pad">
        <div class="row" style="margin-bottom:10px">
          <select id="exp-file" style="flex:1;min-width:240px">${fileOpts}</select>
          <input id="exp-name" placeholder="Bundle name (optional)" style="width:180px">
          <input id="exp-ver" value="1.0.0" placeholder="Version" style="width:90px">
        </div>
        <div class="row" style="margin-bottom:12px">
          <input id="exp-author" placeholder="Author / GitHub handle" style="width:200px">
          <input id="exp-desc" placeholder="Short description for online UI libraries" style="flex:1;min-width:220px">
          <button class="btn" onclick="exportBundleUi()">Export JSON</button>
        </div>
        <pre id="exp-out" class="muted">Shareable lyn-ui/v1 JSON bundle will appear here...</pre>
      </div></div>`);
    return;
  }

  if (sub === 'install') {
    setMain(`
      <h1>Install Shared UI Bundle (<code>.lyn-ui.json</code>)</h1>
      <div class="card"><div class="pad">
        <div class="muted" style="font-size:12px;margin-bottom:6px">Paste any <code>lyn-ui/v1</code> JSON bundle from GitHub or an online UI library. Namespace is rewritten automatically to <code>${esc(d.componentsNamespace)}</code>.</div>
        <textarea id="inst-json" style="min-height:180px" placeholder='{"schema":"lyn-ui/v1","name":"MyCard","source":"<?php ..."}'></textarea>
        <div class="row" style="margin-top:10px">
          <label><input type="checkbox" id="inst-force"> Overwrite if exists</label>
          <button class="btn" onclick="installBundleUi()">Install Component</button>
        </div>
        <pre id="inst-out" style="margin-top:10px" class="muted">Installation result will appear here...</pre>
      </div></div>`);
    return;
  }

  const cards = (d.catalog || []).map(c => {
    const tags = (c.tags || []).map(t => `<span class="badge b-attr">${esc(t)}</span>`).join('');
    return `<div class="card" style="margin-bottom:12px"><div class="pad" style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap">
      <div style="flex:1;min-width:240px">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">
          <strong style="font-size:15px">${esc(c.name)}</strong>
          <span class="badge b-post">v${esc(c.version)}</span>
          ${c.installed ? '<span class="badge b-get">Installed</span>' : ''}
        </div>
        <div class="muted" style="font-size:13px;margin-bottom:8px">${esc(c.description)}</div>
        <div>${tags}</div>
      </div>
      <div>
        <button class="btn ${c.installed ? 'sec' : ''}" data-name="${esc(c.name)}" data-force="${c.installed ? '1' : '0'}" onclick="addUiComponent(this.dataset.name, this.dataset.force === '1')">
          ${c.installed ? 'Reinstall' : '+ Add to Project'}
        </button>
      </div>
    </div></div>`;
  }).join('');

  setMain(`
    <h1>Shareable UI Kit <span class="muted" style="font-size:13px;font-weight:400">Installs into <code>${esc(d.componentsDir)}</code> (${esc(d.componentsNamespace)})</span></h1>
    <div id="ui-msg"></div>
    ${cards}`);
}

window.loadRemoteCatalog = async (refresh = false) => {
  const repo = (document.getElementById('rem-repo')?.value || 'lynjsx/php-components').trim();
  const branch = (document.getElementById('rem-branch')?.value || 'main').trim();
  cache.remoteRepo = repo;
  cache.remoteBranch = branch;
  const box = document.getElementById('rem-list');
  try {
    const res = await api(`ui/remote?repo=${encodeURIComponent(repo)}&branch=${encodeURIComponent(branch)}&refresh=${refresh ? '1' : '0'}`);
    if (res.error) {
      box.innerHTML = `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:var(--err-text)">${esc(res.error)}</div></div>`;
      return;
    }
    cache.remoteData = res;
    renderRemoteList();
  } catch (e) {
    box.innerHTML = `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:var(--err-text)">${esc(e.message)}</div></div>`;
  }
};

window.renderRemoteList = () => {
  const box = document.getElementById('rem-list');
  const d = cache.remoteData;
  if (!box || !d) return;

  const catSel = document.getElementById('rem-cat');
  if (catSel) {
    const curCat = cache.remCategory || '';
    const cats = d.categories || [];
    catSel.innerHTML = '<option value="">All Categories</option>' + cats.map(c => `<option value="${esc(c)}" ${c === curCat ? 'selected' : ''}>${esc(c)}</option>`).join('');
  }

  const tagsEl = document.getElementById('rem-tags');
  if (tagsEl) {
    const allTags = d.tags || [];
    const activeTag = cache.remTag || '';
    tagsEl.innerHTML = allTags.length
      ? '<span class="muted" style="font-size:12px">Tags:</span>'
        + (activeTag ? '<button class="btn sec" style="padding:3px 8px;font-size:11px" onclick="cache.remTag=\'\';renderRemoteList()">Clear tag ✕</button>' : '')
        + allTags.map(t => `<button class="btn ${t === activeTag ? '' : 'sec'}" style="padding:3px 8px;font-size:11px" data-tag="${esc(t)}" onclick="cache.remTag=(cache.remTag===this.dataset.tag?\'\':this.dataset.tag);renderRemoteList()">#${esc(t)}</button>`).join('')
      : '';
  }

  const q = (document.getElementById('rem-search')?.value || '').trim().toLowerCase();
  const selCat = cache.remCategory || '';
  const selTag = (cache.remTag || '').toLowerCase();
  const items = (d.items || []).filter(it => {
    if (selCat && it.category !== selCat) return false;
    if (selTag && !(it.tags || []).map(x => String(x).toLowerCase()).includes(selTag)) return false;
    if (!q) return true;
    return [it.name, it.description, it.category, ...(it.tags || [])].join(' ').toLowerCase().includes(q);
  });
  if (d.empty || !items.length) {
    box.innerHTML = `<div class="card"><div class="pad">
      <div style="margin-bottom:8px"><strong>${d.empty ? `No components published in ${esc(d.repo)} yet.` : 'No components match your filter.'}</strong></div>
      <div class="muted" style="font-size:13px;margin-bottom:10px">Organize components by category under <code>components/&lt;Category&gt;/&lt;Name&gt;/</code> with separate <code>component/</code>, <code>demo/</code>, <code>docs/</code>, and <code>faq/</code> folders (plus an optional root <code>registry.json</code>), push to <code>https://github.com/${esc(d.repo)}</code>, and click <strong>Refresh</strong>:</div>
      <pre>components/
  Overlay/
    Modal/
      component/Modal.lyn
      demo/Demo.lyn
      docs/README.md
      faq/FAQ.md

// registry.json (optional metadata)
{
  "components": [
    {
      "name": "Modal",
      "version": "1.0.0",
      "category": "Overlay",
      "description": "Accessible dialog modal",
      "tags": ["modal", "dialog", "a11y"],
      "file": "components/Overlay/Modal/component/Modal.lyn",
      "demo": "components/Overlay/Modal/demo/Demo.lyn",
      "docs": "components/Overlay/Modal/docs/README.md",
      "faq": "components/Overlay/Modal/faq/FAQ.md"
    }
  ]
}</pre>
    </div></div>`;
    return;
  }
  box.innerHTML = '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(360px,1fr));gap:14px">' + items.map(c => {
    const idx = (d.items || []).indexOf(c);
    const tags = (c.tags || []).map(t => `<button class="badge b-attr" style="border:none;cursor:pointer" data-tag="${esc(t)}" onclick="cache.remTag=this.dataset.tag;renderRemoteList()">#${esc(t)}</button>`).join('');
    const imgHtml = c.imageUrl
      ? `<div style="background:var(--code-bg);border-bottom:1px solid var(--border);aspect-ratio:16/9;overflow:hidden;display:flex;align-items:center;justify-content:center;cursor:pointer" data-idx="${idx}" onclick="inspectRemoteComponent(+this.dataset.idx, 'file')">
           <img src="${esc(c.imageUrl)}" alt="${esc(c.name)} preview" loading="lazy" style="width:100%;height:100%;object-fit:cover;display:block">
         </div>`
      : '';
    const byHtml = c.author
      ? (c.website
          ? `<a href="${esc(c.website)}" target="_blank" rel="noopener" style="color:var(--link);text-decoration:none">${esc(c.author)}</a>`
          : `<span>${esc(c.author)}</span>`)
      : '';
    const metaLine = (byHtml || c.contributedAt)
      ? `<div class="muted" style="font-size:11px;display:flex;align-items:center;gap:6px;flex-wrap:wrap">${byHtml ? 'By ' + byHtml : ''}${byHtml && c.contributedAt ? ' · ' : ''}${c.contributedAt ? esc(c.contributedAt) : ''}</div>`
      : '';
    return `<div class="card" style="margin-bottom:0;display:flex;flex-direction:column">
      ${imgHtml}
      <div class="pad" style="display:flex;flex-direction:column;gap:8px;flex:1">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
          <strong style="font-size:15px">${esc(c.name)}</strong>
          <span class="badge b-post">v${esc(c.version)}</span>
          <button class="badge" style="background:var(--panel2);color:var(--muted);border:none;cursor:pointer" data-cat="${esc(c.category)}" onclick="cache.remCategory=this.dataset.cat;renderRemoteList()">${esc(c.category)}</button>
          ${c.installed ? '<span class="badge b-get">Installed</span>' : ''}
        </div>
        ${metaLine}
        <div class="muted" style="font-size:13px">${esc(c.description)}</div>
        <div style="display:flex;flex-wrap:wrap;gap:4px">${tags}</div>
        <div class="row" style="margin-top:auto;padding-top:8px;border-top:1px solid var(--border);justify-content:space-between">
          <div class="row" style="gap:6px">
            <button class="btn sec" data-idx="${idx}" onclick="inspectRemoteComponent(+this.dataset.idx, 'file')">Source</button>
            ${c.demo ? `<button class="btn sec" data-idx="${idx}" onclick="inspectRemoteComponent(+this.dataset.idx, 'demo')">Demo</button>` : ''}
            ${c.docs ? `<button class="btn sec" data-idx="${idx}" onclick="inspectRemoteComponent(+this.dataset.idx, 'docs')">Docs</button>` : ''}
            ${c.faq ? `<button class="btn sec" data-idx="${idx}" onclick="inspectRemoteComponent(+this.dataset.idx, 'faq')">FAQ</button>` : ''}
          </div>
          <button class="btn ${c.installed ? 'sec' : ''}" data-file="${esc(c.file)}" data-force="${c.installed ? '1' : '0'}" onclick="installRemoteComponent(this.dataset.file, this.dataset.force === '1')">
            ${c.installed ? 'Reinstall' : '+ Install'}
          </button>
        </div>
      </div>
    </div>`;
  }).join('') + '</div>';
};

function renderMarkdown(md) {
  const inline = s => {
    let out = esc(s);
    out = out.replace(/`([^`]+)`/g, '<code>$1</code>');
    out = out.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    out = out.replace(/\*([^*]+)\*/g, '<em>$1</em>');
    out = out.replace(/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>');
    return out;
  };
  const lines = String(md || '').replace(/\r\n/g, '\n').split('\n');
  let html = '';
  let i = 0;
  while (i < lines.length) {
    const line = lines[i];
    if (line.trim().startsWith('```')) {
      const codeLines = [];
      const lang = line.trim().slice(3).trim().toLowerCase();
      i++;
      while (i < lines.length && !lines[i].trim().startsWith('```')) {
        codeLines.push(lines[i++]);
      }
      i++;
      html += `<pre><code>${highlightCode(codeLines.join('\n'), lang)}</code></pre>`;
      continue;
    }
    if (/^\|.+\|$/.test(line.trim()) && i + 1 < lines.length && /^\|[\s:|-]+\|$/.test(lines[i + 1].trim())) {
      const parseRow = r => r.trim().slice(1, -1).split('|').map(c => c.trim());
      const headers = parseRow(line);
      i += 2;
      const bodyRows = [];
      while (i < lines.length && /^\|.+\|$/.test(lines[i].trim())) {
        bodyRows.push(parseRow(lines[i++]));
      }
      html += '<table><thead><tr>' + headers.map(h => `<th>${inline(h)}</th>`).join('') + '</tr></thead><tbody>'
        + bodyRows.map(r => '<tr>' + r.map(c => `<td>${inline(c)}</td>`).join('') + '</tr>').join('')
        + '</tbody></table>';
      continue;
    }
    const h = line.match(/^(#{1,3})\s+(.+)$/);
    if (h) {
      const lvl = h[1].length;
      html += `<h${lvl}>${inline(h[2])}</h${lvl}>`;
      i++;
      continue;
    }
    if (/^\s*[-*]\s+/.test(line)) {
      const items = [];
      while (i < lines.length && /^\s*[-*]\s+/.test(lines[i])) {
        items.push(lines[i++].replace(/^\s*[-*]\s+/, ''));
      }
      html += '<ul>' + items.map(it => `<li>${inline(it)}</li>`).join('') + '</ul>';
      continue;
    }
    if (line.trim().startsWith('> ')) {
      const q = [];
      while (i < lines.length && lines[i].trim().startsWith('> ')) {
        q.push(lines[i++].trim().slice(2));
      }
      html += `<blockquote>${inline(q.join(' '))}</blockquote>`;
      continue;
    }
    if (line.trim() === '') {
      i++;
      continue;
    }
    const para = [];
    while (i < lines.length && lines[i].trim() !== '' && !/^(#{1,3}\s|```|\||> |\s*[-*]\s)/.test(lines[i].trim())) {
      para.push(lines[i++]);
    }
    html += `<p>${inline(para.join(' '))}</p>`;
  }
  return `<div class="md">${html}</div>`;
}

function highlightCode(code, lang = '') {
  const s = String(code ?? '');
  if (lang === 'text' || lang === 'plain' || lang === 'txt') return esc(s);
  const re = /(\/\*[\s\S]*?\*\/|\/\/[^\n]*)|(#\[[^\]]+\])|('(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*")|(\$[A-Za-z_][A-Za-z0-9_]*)|(<\/?[A-Za-z][A-Za-z0-9_:-]*|\/?>)|\b(function|return|use|namespace|class|final|readonly|public|private|protected|static|if|elseif|else|foreach|for|while|as|new|match|fn|try|catch|finally|throw|true|false|null|string|int|float|bool|array|mixed|void|object|declare|const|echo|require|SELECT|FROM|WHERE|INSERT|INTO|VALUES|UPDATE|DELETE|CREATE|TABLE|ORDER|BY|LIMIT|AND|OR|JOIN|ON|composer|php|git|curl|ssh|lyn)\b|\b(\d+(?:\.\d+)?)\b|\b([A-Za-z_][A-Za-z0-9_]*)(?=\s*\()/g;
  let out = '', last = 0, m;
  while ((m = re.exec(s)) !== null) {
    if (m.index > last) out += esc(s.slice(last, m.index));
    const cls = m[1] ? 'hl-c' : m[2] ? 'hl-a' : m[3] ? 'hl-s' : m[4] ? 'hl-v' : m[5] ? 'hl-t' : m[6] ? 'hl-k' : m[7] ? 'hl-n' : 'hl-f';
    out += `<span class="${cls}">${esc(m[0])}</span>`;
    last = re.lastIndex;
  }
  if (last < s.length) out += esc(s.slice(last));
  return out;
}

window.inspectRemoteComponent = async (idx, section = 'file') => {
  const item = (cache.remoteData?.items || [])[idx];
  if (!item) return;
  const targetFile = item[section] || item.file;
  const repo = cache.remoteRepo || 'lynjsx/php-components';
  // The commit the listing was read at, so the preview and demo show what the list showed
  const branch = cache.remoteData?.commit || cache.remoteBranch || 'main';
  const box = document.getElementById('rem-preview');
  box.innerHTML = '<div class="card"><div class="pad muted">Fetching ' + esc(targetFile) + '...</div></div>';
  const res = await api(`ui/remote/preview?file=${encodeURIComponent(targetFile)}&repo=${encodeURIComponent(repo)}&branch=${encodeURIComponent(branch)}`);
  if (res.error) {
    box.innerHTML = `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:var(--err-text)">${esc(res.error)}</div></div>`;
    return;
  }
  const tabs = [
    ['file', 'Component'],
    ...(item.demo ? [['demo', 'Demo']] : []),
    ...(item.docs ? [['docs', 'Docs']] : []),
    ...(item.faq ? [['faq', 'FAQ']] : []),
  ].map(([k, label]) => `<button class="btn ${k === section ? '' : 'sec'}" data-idx="${idx}" data-sec="${k}" onclick="inspectRemoteComponent(+this.dataset.idx, this.dataset.sec)">${label}</button>`).join('');

  let content;
  if (section === 'demo' && item.demo) {
    const demoUrl = `${API}ui/remote/demo?file=${encodeURIComponent(item.file)}&demo=${encodeURIComponent(item.demo)}&repo=${encodeURIComponent(repo)}&branch=${encodeURIComponent(branch)}`;
    content = `
      <iframe src="${esc(demoUrl)}" title="${esc(item.name)} live demo" style="width:100%;height:460px;border:1px solid var(--border);border-radius:8px;background:#f8fafc;display:block"></iframe>
      <details style="margin-top:12px">
        <summary style="cursor:pointer;color:var(--muted);font-size:12px;user-select:none">View Demo.lyn source</summary>
        <pre style="margin-top:8px"><code>${highlightCode(res.source, 'php')}</code></pre>
      </details>`;
  } else if (res.kind === 'markdown') {
    content = renderMarkdown(res.source);
  } else {
    content = `<pre><code>${highlightCode(res.source, 'php')}</code></pre>`;
  }

  const byName = item.author ? esc(item.author) : '';
  const byHtml = item.website
    ? `<a href="${esc(item.website)}" target="_blank" rel="noopener noreferrer" style="color:var(--accent);text-decoration:none">${byName || esc(item.website)}</a>`
    : byName;
  const contribMeta = (byHtml || item.contributedAt)
    ? `<div class="muted" style="font-size:11px;margin-top:2px">${byHtml ? 'By ' + byHtml : ''}${byHtml && item.contributedAt ? ' · ' : ''}${item.contributedAt ? esc(item.contributedAt) : ''}</div>`
    : '';

  box.innerHTML = `<div class="card">
    <div class="card-head">
      <div>
        <span>${esc(item.name)} — <code>${esc(res.file)}</code></span>
        ${contribMeta}
      </div>
      <div class="row">${tabs}<button class="btn sec" onclick="document.getElementById('rem-preview').innerHTML=''">Close</button></div>
    </div>
    <div class="pad">${content}</div>
  </div>`;
};

window.installRemoteComponent = async (file, force) => {
  const repo = cache.remoteRepo || 'lynjsx/php-components';
  const branch = cache.remoteBranch || 'main';
  const commit = cache.remoteData?.commit || null;
  const res = await api('ui/remote/install', {method:'POST', body: JSON.stringify({file, repo, branch, commit, force})});
  const msg = document.getElementById('rem-msg');
  msg.innerHTML = res.ok
    ? `<div class="card" style="border-left:3px solid var(--ok)"><div class="pad" style="color:var(--ok-text)">Installed <code>${esc(res.path)}</code> (${esc(res.namespace)})${res.commit ? ` at <code>${esc(String(res.commit).slice(0, 12))}</code>` : ''}</div></div>`
    : `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:var(--err-text)">${esc(res.error)}</div></div>`;
  if (res.ok) loadRemoteCatalog(false);
};

window.addUiComponent = async (name, force) => {
  const res = await api('ui/add', {method:'POST', body: JSON.stringify({name, force})});
  const msg = document.getElementById('ui-msg');
  if (msg) {
    msg.innerHTML = res.ok
      ? `<div class="card" style="border-left:3px solid var(--ok)"><div class="pad" style="color:var(--ok-text)">Installed <code>${esc(res.path)}</code> (${esc(res.namespace)})</div></div>`
      : `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:var(--err-text)">${esc(res.error)}</div></div>`;
  }
  renderUi('catalog');
};
window.generateCrudUi = async () => {
  const out = document.getElementById('crud-out');
  const res = await api('ui/crud', {method:'POST', body: JSON.stringify({
    model: document.getElementById('crud-model').value,
    fields: document.getElementById('crud-fields').value,
    virtual: document.getElementById('crud-virtual').checked,
    auth: document.getElementById('crud-auth').checked,
    force: document.getElementById('crud-force').checked,
  })});
  out.textContent = JSON.stringify(res, null, 2);
  refreshChrome();
};
window.exportBundleUi = async () => {
  const out = document.getElementById('exp-out');
  const res = await api('ui/export', {method:'POST', body: JSON.stringify({
    file: document.getElementById('exp-file').value,
    name: document.getElementById('exp-name').value,
    version: document.getElementById('exp-ver').value,
    author: document.getElementById('exp-author').value,
    description: document.getElementById('exp-desc').value,
  })});
  out.textContent = res.ok ? JSON.stringify(res.bundle, null, 2) : ('Error: ' + res.error);
};
window.installBundleUi = async () => {
  const out = document.getElementById('inst-out');
  const res = await api('ui/install', {method:'POST', body: JSON.stringify({
    bundle: document.getElementById('inst-json').value,
    force: document.getElementById('inst-force').checked,
  })});
  out.textContent = JSON.stringify(res, null, 2);
};

// --- 5. PROFILER & SQL (Full Request Inspector: context, params, headers, response, SQL) ---
async function renderProfiler(sub) {
  activeSub = sub;
  const d = await api('profiler');
  const all = d.entries || [];
  cache.profiler = all;
  const withSql = all.filter(e => (e.queryCount || 0) > 0);
  const errs = all.filter(e => e.status >= 400 || e.error);
  const rpcs = all.filter(e => String(e.uri || '').includes('/_lyn/rpc'));

  const recentNav = all.slice(0, 15).map(e => {
    const key = 'req:' + e.id;
    const cls = e.status >= 500 ? 'b-err' : (e.status >= 400 ? 'b-warn' : 'b-get');
    return `<button class="nav ${sub === key ? 'active' : ''}" data-id="${esc(e.id)}" onclick="renderProfiler('req:' + this.dataset.id)" title="${esc(e.method + ' ' + e.uri)}">
      <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><span class="badge ${cls}" style="margin-right:5px">${e.status}</span>${esc(e.path || e.uri)}</span>
      <span class="nav-count">${e.durationMs}ms</span>
    </button>`;
  }).join('');

  setSidebar(`
    <div class="side-group">Filters</div>
    <button class="nav ${sub === 'all' ? 'active' : ''}" onclick="renderProfiler('all')"><span>All Requests</span><span class="nav-count">${all.length}</span></button>
    <button class="nav ${sub === 'sql' ? 'active' : ''}" onclick="renderProfiler('sql')"><span>With SQL</span><span class="nav-count">${withSql.length}</span></button>
    <button class="nav ${sub === 'errors' ? 'active' : ''}" onclick="renderProfiler('errors')"><span>Errors (4xx/5xx)</span><span class="nav-count">${errs.length}</span></button>
    <button class="nav ${sub === 'rpc' ? 'active' : ''}" onclick="renderProfiler('rpc')"><span>RPC Calls</span><span class="nav-count">${rpcs.length}</span></button>
    <div class="side-group">Recent Requests</div>
    ${recentNav || '<div class="pad muted" style="font-size:12px">None yet</div>'}
    <div class="side-foot">
      <button class="btn danger" style="width:100%" onclick="clearProfiler()">Clear Profiler</button>
    </div>
  `);

  if (sub.startsWith('req:')) {
    const id = sub.slice(4);
    const e = all.find(x => x.id === id);
    if (!e) {
      setMain('<h1>Request not found</h1><div class="card"><div class="pad muted">This request is no longer in the buffer.</div></div>');
      return;
    }
    const cls = e.status >= 500 ? 'b-err' : (e.status >= 400 ? 'b-warn' : 'b-get');
    const kvTable = obj => {
      const entries = Object.entries(obj || {});
      if (!entries.length) return '<div class="pad muted">None</div>';
      return '<table><tbody>' + entries.map(([k, v]) => `<tr><td style="width:200px"><code>${esc(k)}</code></td><td><code>${esc(typeof v === 'object' && v !== null ? JSON.stringify(v) : v)}</code></td></tr>`).join('') + '</tbody></table>';
    };
    const qRows = (e.queries || []).map((q, i) => `<tr><td>${i + 1}</td><td><code>${esc(q.sql)}</code>${q.bindings && q.bindings.length ? `<div class="muted" style="font-size:11px;margin-top:3px">Bindings: <code>${esc(JSON.stringify(q.bindings))}</code></div>` : ''}</td><td>${q.rows}</td><td>${q.durationMs} ms</td></tr>`).join('')
      || '<tr><td colspan="4" class="muted">No SQL queries executed.</td></tr>';

    const ctx = e.context || {};
    const route = e.route || {};
    const params = e.params || {};
    const resp = e.response || {};

    setMain(`
      <h1><span><span class="badge ${cls}" style="margin-right:8px">${e.status}</span>${esc(e.method)} ${esc(e.uri)}</span>
        <button class="btn sec" onclick="renderProfiler('all')">← All Requests</button>
      </h1>
      ${e.error ? `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:var(--err-text)"><strong>Error:</strong> ${esc(e.error)}</div></div>` : ''}
      <div class="grid">
        <div class="stat"><div class="label">Duration</div><div class="val">${e.durationMs} ms</div></div>
        <div class="stat"><div class="label">SQL Queries</div><div class="val">${e.queryCount} <span class="muted" style="font-size:13px">(${e.totalSqlMs ?? 0}ms)</span></div></div>
        <div class="stat"><div class="label">Memory Peak</div><div class="val">${e.memoryMb ?? '—'} MB</div></div>
        <div class="stat"><div class="label">Response Size</div><div class="val">${resp.size ?? 0} B</div></div>
        <div class="stat"><div class="label">Client IP</div><div class="val" style="font-size:16px">${esc(e.ip || '—')}</div></div>
      </div>
      <div class="card"><div class="card-head"><span>Context &amp; Route</span>${ctx.isImpersonating ? '<span class="badge b-warn">IMPERSONATING</span>' : ''}</div>
        ${kvTable({
          'Route Kind': route.kind || '—',
          'Route Pattern': route.pattern || '—',
          'Handler': route.handler || '—',
          'Active User': ctx.user ? ctx.user : 'Guest',
          'Lyn Context': ctx.values && Object.keys(ctx.values).length ? ctx.values : '(empty)',
        })}
      </div>
      <div class="card"><div class="card-head"><span>Route &amp; Query Params</span></div>
        ${kvTable({ ...(params.route || {}), ...(params.query || {}) })}
      </div>
      ${params.body !== null && params.body !== undefined ? `<div class="card"><div class="card-head"><span>Request Payload / RPC Args (secrets redacted)</span></div><div class="pad"><pre>${esc(typeof params.body === 'string' ? params.body : JSON.stringify(params.body, null, 2))}</pre></div></div>` : ''}
      <div class="card"><div class="card-head"><span>SQL Queries (${e.queryCount})</span><span>Total: ${e.totalSqlMs ?? 0} ms</span></div>
        <table><thead><tr><th>#</th><th>Query &amp; Bindings</th><th>Rows</th><th>Time</th></tr></thead><tbody>${qRows}</tbody></table>
      </div>
      <div class="card"><div class="card-head"><span>Request Headers (sensitive redacted)</span></div>${kvTable(e.headers)}</div>
      <div class="card"><div class="card-head"><span>Response Headers &amp; Preview</span><span>${resp.size ?? 0} bytes</span></div>
        ${kvTable(resp.headers)}
        ${resp.preview ? `<div class="pad" style="border-top:1px solid var(--border)"><pre>${esc(typeof resp.preview === 'string' ? resp.preview : JSON.stringify(resp.preview, null, 2))}</pre></div>` : ''}
      </div>`);
    return;
  }

  const list = sub === 'sql' ? withSql : (sub === 'errors' ? errs : (sub === 'rpc' ? rpcs : all));
  const rows = list.map(e => {
    const cls = e.status >= 500 ? 'b-err' : (e.status >= 400 ? 'b-warn' : 'b-get');
    const handler = e.route && e.route.handler ? `<div class="muted" style="font-size:11px">${esc(e.route.kind + ': ' + e.route.handler)}</div>` : '';
    const who = e.context && e.context.user ? `<span class="badge b-attr">${esc(e.context.user.email || e.context.user.name || ('#' + e.context.user.id))}</span>` : '<span class="muted">Guest</span>';
    return `<tr>
      <td>${esc(e.time)}</td>
      <td><span class="badge ${cls}">${e.status}</span></td>
      <td><code>${esc(e.method)} ${esc(e.uri)}</code>${handler}${e.error ? `<div style="color:var(--err);margin-top:3px;font-size:12px">${esc(e.error)}</div>` : ''}</td>
      <td>${who}</td>
      <td>${e.durationMs} ms</td>
      <td>${e.queryCount}</td>
      <td style="text-align:right"><button class="btn sec" data-id="${esc(e.id)}" onclick="renderProfiler('req:' + this.dataset.id)">Inspect</button></td>
    </tr>`;
  }).join('') || '<tr><td colspan="7" class="muted">No matching requests recorded.</td></tr>';

  setMain(`
    <h1>Requests &amp; SQL Profiler <div class="row"><button class="btn sec" onclick="renderProfiler('${esc(sub)}')">Refresh</button><button class="btn danger" onclick="clearProfiler()">Clear</button></div></h1>
    <div class="card"><table><thead><tr><th>Time</th><th>Status</th><th>Request &amp; Handler</th><th>User</th><th>Time</th><th>SQL</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>`);
}
window.clearProfiler = async () => { await api('profiler/clear', {method:'POST'}); renderProfiler('all'); };

// --- 6. DIAGNOSTICS ---
async function renderDiagnostics() {
  const d = await api('diagnostics');
  const cnt = (d.problems || []).length;
  setSidebar(`
    <div class="side-group">Diagnostics</div>
    <button class="nav active" onclick="renderDiagnostics()"><span>lyn check</span><span class="nav-count">${cnt}</span></button>
    <div class="pad muted" style="font-size:12px">Checked ${d.files} file(s).</div>
  `);
  const rows = (d.problems || []).map(p => `<tr><td><code>${esc(p.file)}:${p.line}:${p.column}</code></td><td>${esc(p.message)}</td></tr>`).join('')
    || '<tr><td colspan="2" style="color:var(--ok)">✓ No problems found across ' + d.files + ' file(s).</td></tr>';
  setMain(`
    <h1>Diagnostics (lyn check) <button class="btn sec" onclick="renderDiagnostics()">Re-check</button></h1>
    <div class="card"><table><thead><tr><th>Location</th><th>Message</th></tr></thead><tbody>${rows}</tbody></table></div>`);
}

renderOverview('summary');
refreshChrome();
</script>
</body>
</html>
HTML;
    }
}

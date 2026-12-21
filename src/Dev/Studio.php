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
            'framework' => PortInfo::framework(),
            'features' => PortInfo::STUDIO_FEATURES,
            'text' => PortInfo::studioText(),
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
            $signature = [];
            if (function_exists($fn)) {
                $ref = new \ReflectionFunction($fn);
                foreach ($ref->getParameters() as $p) {
                    $params[] = [
                        'name' => $p->getName(),
                        'type' => $p->getType() ? (string) $p->getType() : 'mixed',
                        'optional' => $p->isOptional(),
                    ];
                    $signature[] = ($p->getType() ? (string) $p->getType() : 'mixed') . ' $' . $p->getName();
                }
            }
            $serverFunctions[] = [
                'function' => $fn,
                'path' => $meta['path'] ?? '',
                'line' => $meta['line'] ?? 0,
                'callers' => $meta['callers'] ?? [],
                'params' => $params,
                'signature' => $fn . '(' . implode(', ', $signature) . ')',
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
        $pagesNs = $this->project->namespaceOf($pagesDir) ?? (rtrim($baseNs, '\\') . '\\Pages');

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
        $dir = $this->project->componentsDir();
        if ($dir !== null) {
            return [rtrim($dir, '/\\'), $this->project->componentsNamespace() ?? 'App\\Ui\\Components'];
        }
        $sources = $this->project->sources();
        $firstDir = array_key_first($sources);
        $baseDir = $firstDir ?? ($this->project->basePath() . DIRECTORY_SEPARATOR . 'ui');
        $baseNs = $firstDir !== null ? $sources[$firstDir] : 'App\\Ui';
        return [rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . 'components', rtrim((string) $baseNs, '\\') . '\\Components'];
    }

    private function resolveMigrationsDir(): string
    {
        return $this->migrationsDir ?? ($this->project->basePath() . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    }

    /**
     * The page: src/Dev/ui/studio.html, the same file in every Lyn port, with the shared graph view
     * (studio-graph.js) put in for its one placeholder (see docs/studio-api.md).
     */
    public static function renderHtml(): string
    {
        $dir = __DIR__ . '/ui/';
        return strtr((string) file_get_contents($dir . 'studio.html'), [
            '__STUDIO_GRAPH_JS__' => (string) file_get_contents($dir . 'studio-graph.js'),
        ]);
    }
}

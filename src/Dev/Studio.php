<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Closure;
use Lyn\Auth;
use Lyn\Cache\Cache;
use Lyn\Cache\Listing;
use Lyn\Cli\UiScaffold;
use Lyn\Compiler\SourceFile;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Db\Query;
use Lyn\Db\Schema;
use Lyn\Http\Attributes;
use Lyn\Http\JsonBody;
use Lyn\Http\LocalVisitor;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Live\Live;
use Lyn\Live\MercureTransport;
use Lyn\Live\RedisTransport;
use Lyn\Project;
use Lyn\Queue\Job;
use Lyn\Queue\Queue;
use Lyn\Runtime\RpcError;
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
 *  - Activity: the Live Hub, scheduled tasks with Run now, and the mail that was sent (ActivityStore, TaskRuns)
 *  - Live Request & SQL Query Profiler
 *  - On-demand `lyn check` Diagnostics panel
 *
 * Security: disabled in production by default; mutating Studio API calls require POST + X-Lyn-Studio: 1
 * + same-origin verification. Calls that fetch remote components also need X-Lyn-Studio: 1, and the remote
 * demo page (whose code runs in a process of its own: RemoteDemo) needs Sec-Fetch-Site: same-origin.
 */
final class Studio
{
    public const PREFIX = '/_lyn/studio';
    public const HEADER = 'X-Lyn-Studio';

    /** Extra host names Studio answers to, comma-separated (for `lyn serve`, which calls `$app->hot()` itself) */
    public const HOSTS_ENV = 'LYN_STUDIO_HOSTS';

    /** Seconds after which opening a database connection gives up, where the driver can */
    private const OPEN_WITHIN = 5;
    private const LIVE_EVENTS = 50;
    private const LIVE_CHANNELS = 200;
    private const LIVE_SHOWN = 8 * 1024;
    private const LIVE_SENT = 64 * 1024;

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
        private readonly RemoteDemo $remoteDemo = new RemoteDemo(),
        private readonly TaskRuns $taskRuns = new TaskRuns(),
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
        } elseif (!LocalVisitor::isLocal($request->ip, $request->headers)) {
            return Response::json(['error' => 'Lyn Studio is restricted to localhost unless an explicit guard is configured'
                . LocalVisitor::reason($request->headers)], 403);
        }

        // Somebody looks at Studio: mails and runs are kept for the next 24 hours
        $this->activity()->renew();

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
        if (str_starts_with($action, 'mail') && !in_array('activity.mail', PortInfo::studioFeatures(), true)) {
            return Response::json(['error' => 'Unknown studio endpoint'], 404);
        }
        Db::openWithin(self::OPEN_WITHIN);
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
                'db/connections' => $this->apiDbConnections(),
                'db/tables' => $this->apiDbTables($request),
                'db/rows' => $this->apiDbRows($request),
                'db/query' => $this->requireMutation($request, fn (): Response => $this->apiDbQuery($request)),
                'migrations' => $this->apiMigrations($request),
                'migrations/run' => $this->requireMutation($request, fn (): Response => $this->apiMigrationsRun($request)),
                'migrations/rollback' => $this->requireMutation($request, fn (): Response => $this->apiMigrationsRollback($request)),
                'queue' => $this->apiQueue(),
                'queue/work' => $this->requireMutation($request, fn (): Response => $this->apiQueueWork($request)),
                'queue/retry' => $this->requireMutation($request, fn (): Response => $this->apiQueueRetry($request)),
                'queue/forget' => $this->requireMutation($request, fn (): Response => $this->apiQueueForget($request)),
                // What the app sent to people: read by Studio's own page only
                'live' => $this->requireStudioCall($request, fn (): Response => $this->apiLive()),
                'live/send' => $this->requireMutation($request, fn (): Response => $this->apiLiveSend($request)),
                'schedules' => $this->apiSchedules(),
                'schedules/run' => $this->requireMutation($request, fn (): Response => $this->apiSchedulesRun($request)),
                'mail' => $this->requireStudioCall($request, fn (): Response => $this->apiMail()),
                'mail/message' => $this->requireStudioCall($request, fn (): Response => $this->apiMailMessage($request)),
                'mail/clear' => $this->requireMutation($request, function (): Response {
                    $this->activity()->clearMails();
                    return Response::json(['ok' => true]);
                }),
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
        } catch (RpcError $e) {
            return Response::json(['error' => Mask::message($e->getMessage())], $e->status); // what is wrong with the request
        } catch (Throwable $e) {
            return Response::json(['error' => Mask::message($e->getMessage())], 500);
        } finally {
            Db::openWithin(null);
        }
    }

    private function activity(): ActivityStore
    {
        return new ActivityStore($this->project->cacheDir());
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
        // (what a browser says about its own pages; "cross-site", or anything no browser sends, is refused)
        if (!in_array(strtolower(trim((string) $request->header('sec-fetch-site'), " \t")), ['', 'same-origin', 'same-site', 'none'], true)) {
            return Response::json(['error' => 'Lyn dev tools do not answer requests from other sites. Open the URL directly.'], 403);
        }
        return self::crossOriginError($request);
    }

    /**
     * DNS rebinding: a page on attacker.example re-points its own name at 127.0.0.1, so its requests reach
     * Studio from a loopback address and count as same-origin (Origin and Host are both attacker.example).
     * Only the Host header gives it away, so Studio answers only to names that can't be re-pointed: localhost,
     * *.localhost (browsers resolve those to loopback themselves), IP addresses (no DNS at all), and names the
     * developer allowed. Behind a guard (Studio opened to a real domain), Host is checked only when allowed
     * hosts are configured.
     */
    private function hostError(Request $request): ?Response
    {
        $allowed = $this->allowedHostNames();
        if ($this->guard !== null && $allowed === []) {
            return null;
        }
        $raw = $request->header('host');
        if ($raw === null || trim($raw, " \t") === '') {
            // Every browser sends Host, so a request without one isn't a rebinding page
            return null;
        }
        $name = LocalVisitor::hostName($raw);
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
            $name = is_string($host) && trim($host) !== '' ? LocalVisitor::hostName(trim($host)) : null;
            if ($name !== null) {
                $names[] = $name;
            }
        }
        return array_values(array_unique($names));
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

        // With the database down the rest is still worth showing; what is wrong with it is said where its tables are
        $tables = [];
        $dbConnected = Db::hasConnection();
        $driver = $dbConnected ? Db::connections()['default'] ?? null : null;
        try {
            $tables = $dbConnected ? Schema::tables() : [];
        } catch (Throwable) {
            $dbConnected = false;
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
            'dbDriver' => $driver,
            'tablesCount' => count($tables),
            'recentRequests' => count($entries),
            'recentErrors' => $errorCount,
            'lastCompile' => $this->profiler->lastCompile(),
            'refreshMs' => $refreshMs,
            'env' => Env::partlyMasked(),
            'framework' => PortInfo::framework($this->project),
            'features' => PortInfo::studioFeatures(),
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
        return Response::json([
            'currentUser' => Auth::userWithId(),
            'isImpersonating' => Auth::isImpersonating(),
            'impersonatorId' => Auth::impersonatorId(),
            'accounts' => Auth::impersonatableAccounts(50),
        ]);
    }

    private function apiImpersonateStart(Request $request): Response
    {
        $this->project->boot();
        $body = JsonBody::of($request);
        $id = $body->id();
        $email = trim($body->text('email'));
        if ($id === null && $email === '') {
            return Response::json(['error' => 'Specify an account id or email to impersonate'], 400);
        }
        // Nothing about the session changes before there is an account to change to
        $target = Auth::findAccount($id, $email);
        if ($target === null) {
            return Response::json(['error' => 'No account with ' . ($id !== null ? "the id '{$id}'" : "the email '{$email}'")], 404);
        }
        if (!Auth::canImpersonate()) {
            return Response::json(['error' => "The app decides itself who is signed in (currentUserResolver, or a stateless token), so Studio can't switch the account."
                . ' Pass impersonateHandler and stopImpersonatingHandler to Auth::configure() to say how.'], 409);
        }
        Auth::impersonate($target);
        Auth::clearCache();

        return Response::json([
            'ok' => true,
            'currentUser' => Auth::userWithId(),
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
            'currentUser' => Auth::userWithId(),
            'isImpersonating' => Auth::isImpersonating(),
            'impersonatorId' => Auth::impersonatorId(),
        ]);
    }

    private function apiDbConnections(): Response
    {
        $names = Db::connections();
        if (array_key_exists('default', $names)) {
            $names = ['default' => $names['default']] + $names;
        }
        $list = [];
        foreach ($names as $name => $driver) {
            $list[] = ['name' => (string) $name, 'driver' => $driver];
        }
        return Response::json(['default' => array_key_exists('default', $names) ? 'default' : null, 'connections' => $list]);
    }

    /** The connection an action is for: the default one when none is named, else one of the app's, spelled the same. */
    private static function connection(string $name): string
    {
        if ($name === '') {
            return 'default';
        }
        if (!array_key_exists($name, Db::connections())) {
            throw new RpcError('No connection is called "' . Text::cut(Text::utf8($name), 100) . '"', 404);
        }
        return $name;
    }

    private function apiDbTables(Request $request): Response
    {
        $connection = self::connection(self::queryText($request, 'connection'));
        if (!Db::hasConnection($connection)) {
            return Response::json(['connected' => false, 'tables' => []]);
        }
        $out = [];
        foreach (Schema::tables($connection) as $table) {
            try {
                // Only the app's main database is counted: another one may be a warehouse with billions of rows
                $rows = $connection === 'default' ? Query::of($table)->count() : null;
                $out[] = ['name' => $table, 'rows' => $rows, 'columns' => Schema::columns($table, $connection)];
            } catch (Throwable $e) {
                // One table that can't be read (no permission, a missing extension) doesn't hide the others
                $out[] = ['name' => $table, 'rows' => null, 'columns' => [], 'error' => Mask::message($e->getMessage())];
            }
        }
        return Response::json(['connected' => true, 'driver' => Db::driver($connection), 'tables' => $out]);
    }

    private function apiDbRows(Request $request): Response
    {
        $connection = self::connection(self::queryText($request, 'connection'));
        if (!Db::hasConnection($connection)) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $table = $request->query['table'] ?? '';
        if (!is_string($table) || $table === '' || !Schema::hasTable($table, $connection)) {
            return Response::json(['error' => 'Unknown table'], 404);
        }
        $page = max(1, (int) self::query($request, 'page'));
        $perPage = max(1, min(100, (int) (self::query($request, 'perPage') ?: 25)));
        $data = Query::of($table, $connection)->paginate($perPage, $page);
        $data['items'] = self::cells($data['items']);
        $data['columns'] = Schema::columns($table, $connection);
        return Response::json($data);
    }

    /**
     * Rows as the page can show them: binary values as text that says so, and whole numbers that JavaScript would round
     * (past 2^53) as text.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function cells(array $rows): array
    {
        return array_map(static fn (array $row): array => array_map(self::cell(...), $row), $rows);
    }

    private static function cell(mixed $value): mixed
    {
        if (is_resource($value)) {
            $value = (string) stream_get_contents($value); // (PostgreSQL's bytea)
        }
        if (is_string($value) && preg_match('//u', $value) !== 1) {
            return 'binary, ' . number_format(strlen($value)) . ' bytes: 0x' . bin2hex(substr($value, 0, 32)) . (strlen($value) > 32 ? '...' : '');
        }
        return is_int($value) ? self::safeInt($value) : $value;
    }

    private static function safeInt(int $value): int|string
    {
        return abs($value) > 9_007_199_254_740_991 ? (string) $value : $value;
    }

    private function apiEnvReveal(Request $request): Response
    {
        $key = JsonBody::of($request)->text('key');
        $value = $key === '' ? null : Env::loaded($key);
        if ($value === null) {
            return Response::json(['error' => 'Unknown .env variable'], 404);
        }
        return Response::json(['key' => $key, 'value' => $value]);
    }

    private function apiDbQuery(Request $request): Response
    {
        $body = JsonBody::of($request);
        $connection = self::connection($body->text('connection'));
        if (!Db::hasConnection($connection)) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $sql = trim($body->text('sql'));
        $allowWrite = $body->flag('allowWrite');
        if ($sql === '') {
            return Response::json(['error' => 'SQL query is required'], 400);
        }

        $problem = SqlGuard::problem($sql, Db::driver($connection));
        if ($problem !== null && !$allowWrite) {
            return Response::json(['error' => "Not run, because {$problem}. To run it anyway, enable \"Allow write queries\""], 403);
        }

        $start = hrtime(true);
        if ($problem === null) {
            $read = SqlProcess::run($sql, false, 200, $connection) ?? SqlGuard::read($sql, 200, $connection);
            $ms = round((hrtime(true) - $start) / 1e6, 2);
            return Response::json(['type' => 'select', 'rows' => self::cells($read['rows']), 'count' => $read['count'], 'durationMs' => $ms]);
        }

        $done = SqlProcess::run($sql, true, 0, $connection);
        if ($done !== null) {
            Db::record(Db::real($connection), $sql, [], $start, $done['count']);
            [$affected, $open] = [$done['count'], $done['open']];
        } else {
            $within = Db::inTransaction($connection); // the app's own
            $affected = Db::statement($sql, [], $connection);
            $open = !$within && Db::driver($connection) === 'sqlite' && SqlProcess::isOpen(Db::pdo($connection));
        }
        if ($open) {
            return Response::json(['error' => 'Rolled back: the statement left a transaction open, and Studio runs one statement at a time'], 422);
        }
        $ms = round((hrtime(true) - $start) / 1e6, 2);
        return Response::json(['type' => 'statement', 'affected' => $affected, 'durationMs' => $ms]);
    }

    private function apiMigrations(Request $request): Response
    {
        $connection = self::connection(self::queryText($request, 'connection'));
        if (!Db::hasConnection($connection)) {
            return Response::json(['connected' => false, 'migrations' => []]);
        }
        $dir = $this->resolveMigrationsDir();
        $migrator = new Migrator($dir, $connection);
        return Response::json([
            'connected' => true,
            'directory' => $dir,
            'runnable' => true,
            'migrations' => $migrator->status(),
        ]);
    }

    private function apiMigrationsRun(Request $request): Response
    {
        $migrator = $this->migratorFor($request);
        $applied = $migrator->migrate();
        return Response::json(['ok' => true, 'applied' => $applied, 'migrations' => $migrator->status()]);
    }

    /** On another connection than the default, Migrator lets that one stand in for the default while the files run. */
    private function migratorFor(Request $request): Migrator
    {
        $connection = self::connection(JsonBody::of($request)->text('connection'));
        if (!Db::hasConnection($connection)) {
            throw new RpcError('Database is not connected', 400);
        }
        return new Migrator($this->resolveMigrationsDir(), $connection);
    }

    private function apiMigrationsRollback(Request $request): Response
    {
        $migrator = $this->migratorFor($request);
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
        $masked = static function (array $row): array {
            foreach (['error', 'error_message', 'trace', 'message'] as $key) {
                if (is_string($row[$key] ?? null)) {
                    $row[$key] = Mask::secrets($row[$key]);
                }
            }
            return $row;
        };
        $jobs = array_map(static fn (Job $j): array => [
            'id' => self::safeInt($j->id),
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
            'lastError' => $j->lastError === null ? null : Mask::secrets($j->lastError),
            'createdAt' => $j->createdAt,
        ], Queue::list(limit: 50));

        return Response::json([
            'connected' => true,
            'initialized' => true,
            'stats' => $stats,
            'jobs' => $jobs,
            'failed' => array_map($masked, self::cells(Queue::failed(50))),
            'progress' => array_map(static fn (array $p): array => $masked(['jobId' => self::cell($p['jobId'] ?? null)] + $p), Queue::recentProgress(25)),
        ]);
    }

    private function apiQueueWork(Request $request): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $this->project->boot();
        $body = JsonBody::of($request);
        $queue = trim($body->text('queue'));
        if ($queue === '') {
            $activeQueues = array_keys(Queue::stats()['queues']);
            $queue = $activeQueues !== [] ? implode(',', $activeQueues) : 'default';
        }
        $maxJobs = $body->number('maxJobs', 25, 1, 100);
        $processed = Queue::work(queues: $queue, sleepMs: 10, maxJobs: $maxJobs, stopWhenEmpty: true);
        return Response::json(['ok' => true, 'processed' => $processed, 'stats' => Queue::stats()]);
    }

    private function apiQueueRetry(Request $request): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $body = JsonBody::of($request);
        if ($body->flag('all')) {
            $count = Queue::retryAll();
            return Response::json(['ok' => true, 'retried' => $count, 'stats' => Queue::stats()]);
        }
        $id = $body->rowId();
        if ($id === null) {
            return Response::json(['error' => 'Specify a failed job id or all=true'], 400);
        }
        try {
            $newId = Queue::retry($id);
        } catch (\RuntimeException $e) {
            if (Db::table(Queue::FAILED_TABLE)->where('id', $id)->first() !== null) {
                throw $e;
            }
            return Response::json(['error' => "There is no failed job {$id}: it was retried or removed already"], 404);
        }
        return Response::json(['ok' => true, 'retried' => 1, 'jobId' => self::safeInt($newId), 'stats' => Queue::stats()]);
    }

    private function apiQueueForget(Request $request): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $body = JsonBody::of($request);
        if ($body->flag('all')) {
            $removed = Queue::flushFailed();
            return Response::json(['ok' => true, 'removed' => $removed, 'stats' => Queue::stats()]);
        }
        $id = $body->rowId();
        if ($id === null) {
            return Response::json(['error' => 'Specify a failed job id or all=true'], 400);
        }
        if (!Queue::forget($id)) {
            return Response::json(['error' => "There is no failed job {$id}: it was retried or removed already"], 404);
        }
        return Response::json(['ok' => true, 'removed' => 1, 'stats' => Queue::stats()]);
    }

    private function apiLive(): Response
    {
        $transport = Live::transport();
        $events = $error = null;
        $channels = array_map(static fn (string $name): array => ['name' => $name, 'pattern' => Live::isPattern($name)], Live::patterns());
        try {
            $recent = Live::recent(self::LIVE_EVENTS);
            foreach (array_diff($recent['channels'], array_column($channels, 'name')) as $name) {
                $channels[] = ['name' => $name, 'pattern' => false];
            }
            $events = array_map(static fn (array $event): array => [
                'id' => self::safeInt($event['id']),
                'channel' => $event['channel'],
                'event' => $event['event'],
                'payload' => Text::cutBytes(Text::utf8($event['payload']), self::LIVE_SHOWN),
                'createdAt' => $event['createdAt'],
            ], $recent['events']);
        } catch (Throwable $e) {
            $error = Mask::message($e->getMessage());
        }
        return Response::json([
            'transport' => match (true) {
                $transport === null => 'database',
                $transport instanceof RedisTransport => 'redis',
                $transport instanceof MercureTransport => 'mercure',
                default => Text::nameOf($transport),
            },
            // Whether a transport of the app's own keeps its events for every process isn't known
            'scope' => $transport === null || $transport instanceof RedisTransport || $transport instanceof MercureTransport ? 'shared' : 'process',
            'history' => 'all',
            'payloads' => true,
            'error' => $error,
            // (PHP handles each request afresh, so nobody holds the open streams)
            'channels' => array_map(static fn (array $channel): array => $channel + ['subscribers' => null], array_slice($channels, 0, self::LIVE_CHANNELS)),
            'events' => $events,
        ]);
    }

    private function apiLiveSend(Request $request): Response
    {
        $body = JsonBody::of($request);
        $channel = trim($body->text('channel'));
        $json = $body->text('payload');
        if ($channel === '') {
            throw new RpcError('A channel is required', 400);
        }
        if (Live::isPattern($channel)) {
            throw new RpcError("\"{$channel}\" stands for many channels: write the name of one", 422);
        }
        $problem = Live::channelProblem($channel);
        if ($problem !== null) {
            throw new RpcError($problem, 422);
        }
        if (strlen($json) > self::LIVE_SENT) {
            throw new RpcError('"payload" is longer than 64 KiB', 422);
        }
        $payload = null;
        if (trim($json, " \t\r\n") !== '') {
            $payload = json_decode($json); // (as objects: {} stays {})
            if (json_last_error() === JSON_ERROR_INVALID_PROPERTY_NAME) {
                $payload = json_decode($json, true); // a key that starts with a NUL
            }
            // Also what can be read but not written again: 1e400, or nested so deep that no transport can wrap it
            if (json_last_error() !== JSON_ERROR_NONE || json_encode([[$payload]]) === false) {
                throw new RpcError('"payload" isn\'t valid JSON', 422);
            }
        }
        Live::publish($channel, $payload);
        return Response::json(['ok' => true, 'registered' => Live::hasChannelMatching($channel)]);
    }

    private function apiSchedules(): Response
    {
        return Response::json(['scope' => 'shared', 'tasks' => TaskRuns::list($this->activity())]);
    }

    private function apiSchedulesRun(Request $request): Response
    {
        $id = JsonBody::of($request)->id();
        if ($id === null) {
            throw new RpcError('An id is required', 400);
        }
        if (TaskRuns::find((string) $id) === null) {
            throw new RpcError('No task has this id', 404);
        }
        return Response::json($this->taskRuns->run($this->project, (string) $id));
    }

    private function apiMail(): Response
    {
        $messages = [];
        foreach ($this->activity()->mails() as $id => $mail) {
            $messages[] = ['id' => $id] + array_intersect_key($mail, array_flip(['sentAt', 'to', 'recipients', 'subject', 'transport', 'status', 'error']));
        }
        return Response::json(['scope' => 'shared', 'messages' => $messages]);
    }

    private function apiMailMessage(Request $request): Response
    {
        $id = self::queryText($request, 'id');
        if ($id === '') {
            throw new RpcError('An id is required', 400);
        }
        // Looked up among the kept ones: what a request sends is never part of a path
        $mail = $this->activity()->mails()[$id] ?? throw new RpcError('This mail is no longer kept', 404);
        return Response::json(['id' => $id] + $mail);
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
            $out['error'] = Mask::message($e->getMessage());
        }
        return Response::json($out);
    }

    private function apiCacheForget(Request $request): Response
    {
        $key = JsonBody::of($request)->text('key');
        if ($key === '') {
            return Response::json(['error' => 'Missing key'], 422);
        }
        return Response::json(['ok' => Cache::forget($key)]);
    }

    private function apiDiagnostics(): Response
    {
        $problems = $this->project->check();
        $items = [];
        $checked = array_fill_keys(array_map($this->project->display(...), $this->project->files()), 0);
        foreach ($problems as $p) {
            $items[] = [
                'message' => $p->getMessage(),
                'file' => $p->sourcePath ?? '',
                'line' => $p->sourceLine ?? 0,
                'column' => $p->sourceColumn ?? 0,
            ];
        }
        foreach (array_filter(array_column($items, 'file'), static fn (string $file): bool => $file !== '') as $file) {
            $checked[$file] = ($checked[$file] ?? 0) + 1; // (also a file that isn't a component: lyn.json)
        }
        $rows = array_map(static fn (int|string $file, int $errors): array => ['file' => (string) $file, 'errors' => $errors, 'warnings' => 0], array_keys($checked), $checked);
        usort($rows, static fn (array $a, array $b): int => $b['errors'] <=> $a['errors'] ?: strcmp($a['file'], $b['file']));
        return Response::json([
            'files' => count($this->project->files()),
            'checked' => $rows,
            'problems' => $items,
        ]);
    }

    private function apiUiCatalog(): Response
    {
        [$compDir, $compNs] = $this->project->componentsTarget();
        $catalog = [];
        foreach (UiKit::catalog() as $item) {
            $installed = is_file(SourceFile::target($compDir, $item['name']));
            $catalog[] = [
                'name' => $item['name'],
                'version' => $item['version'],
                'category' => $item['category'],
                'description' => $item['description'],
                'tags' => $item['tags'],
                'installed' => $installed,
            ];
        }

        try { // (the names are only suggestions for a page of rows: components can be added with the database down)
            $tables = Db::hasConnection() ? Schema::tables() : [];
        } catch (Throwable) {
            $tables = [];
        }
        $tables = array_values(array_filter($tables, static fn (string $t): bool => !str_starts_with($t, '_lyn_')));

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
        $repo = self::query($request, 'repo') ?: RemoteRegistry::DEFAULT_REPO;
        $branch = self::query($request, 'branch') ?: RemoteRegistry::DEFAULT_BRANCH;
        $refresh = self::query($request, 'refresh') === '1';

        $data = RemoteRegistry::list($repo, $branch, $this->project->cacheDir(), $refresh);
        [$compDir, $compNs] = $this->project->componentsTarget();
        foreach ($data['items'] as &$item) {
            $item['installed'] = is_file(SourceFile::target($compDir, $item['name']));
        }
        unset($item);
        $data['componentsDir'] = ltrim(str_replace($this->project->basePath(), '', $compDir), '/\\');
        $data['componentsNamespace'] = $compNs;
        return Response::json($data);
    }

    private function apiUiRemotePreview(Request $request): Response
    {
        $file = self::query($request, 'file');
        $repo = self::query($request, 'repo') ?: RemoteRegistry::DEFAULT_REPO;
        $branch = self::query($request, 'branch') ?: RemoteRegistry::DEFAULT_BRANCH;
        if ($file === '') {
            return Response::json(['error' => 'File parameter is required'], 400);
        }
        return Response::json(RemoteRegistry::preview($file, $repo, $branch));
    }

    /**
     * A remote component and its demo as an interactive HTML page, for the sandboxed frame in Studio's page. Their
     * code is compiled and run in a process of its own: see RemoteDemo.
     */
    private function apiUiRemoteDemo(Request $request): Response
    {
        $file = self::query($request, 'file');
        $demo = self::query($request, 'demo');
        $repo = self::query($request, 'repo') ?: RemoteRegistry::DEFAULT_REPO;
        $branch = self::query($request, 'branch') ?: RemoteRegistry::DEFAULT_BRANCH; // or a commit: the one the page shows
        if ($file === '' || $demo === '') {
            return Response::text('Both file and demo parameters are required', 400, RemoteDemo::HEADERS);
        }
        try {
            $component = RemoteRegistry::preview($file, $repo, $branch);
            $html = $this->remoteDemo->render($component['source'], RemoteRegistry::preview($demo, $repo, $component['commit'])['source'], SourceFile::name($file) . ' Demo');
        } catch (Throwable $e) {
            return Response::text(Mask::message($e->getMessage()), 500, RemoteDemo::HEADERS);
        }
        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'] + RemoteDemo::HEADERS, $html);
    }

    /** A query parameter as text: '' when it is missing or a list (?file[]=...) */
    private static function query(Request $request, string $name): string
    {
        $value = $request->query[$name] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    /** The same exactly as it was sent, where a list must not pass for "missing": 422 */
    private static function queryText(Request $request, string $name): string
    {
        $value = $request->query[$name] ?? '';
        if (!is_string($value)) {
            throw new RpcError("\"{$name}\" must be text", 422);
        }
        return $value;
    }

    private function apiUiRemoteInstall(Request $request): Response
    {
        $body = JsonBody::of($request);
        $file = trim($body->text('file'));
        $repo = trim($body->text('repo')) ?: RemoteRegistry::DEFAULT_REPO;
        $branch = trim($body->text('branch')) ?: RemoteRegistry::DEFAULT_BRANCH;
        $force = $body->flag('force');
        if ($file === '') {
            return Response::json(['error' => 'Component file is required'], 400);
        }
        // Install the commit the user looked at, not whatever the branch points to by now
        $commit = $body->text('commit');
        if ($commit !== '' && preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $commit) !== 1) {
            return Response::json(['error' => '"commit" must be a full commit id (40 or 64 hexadecimal digits)'], 422);
        }
        [$compDir, $compNs] = $this->project->componentsTarget();
        $installed = RemoteRegistry::installPinned($file, $compDir, $compNs, $repo, $branch, overwrite: $force, commit: $commit ?: null, project: $this->project);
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
        $body = JsonBody::of($request);
        $name = trim($body->text('name'));
        $force = $body->flag('force');
        if ($name === '') {
            return Response::json(['error' => 'Component name is required'], 400);
        }
        [$compDir, $compNs] = $this->project->componentsTarget();
        $path = UiKit::add($name, $compDir, $compNs, overwrite: $force, extension: $this->project->extension());
        $this->project->refresh();
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $path), '/\\'),
            'namespace' => $compNs,
        ]);
    }

    private function apiUiCrud(Request $request): Response
    {
        $body = JsonBody::of($request);
        $model = trim($body->text('model'));
        $fieldsSpec = trim($body->text('fields'));
        $virtual = $body->flag('virtual');
        $auth = $body->flag('auth');
        $force = $body->flag('force');

        if ($model === '') {
            return Response::json(['error' => 'Model or table name is required'], 400);
        }

        [$pagesDir, $pagesNs] = $this->project->pagesTarget();
        $res = UiScaffold::generateCrud(
            modelOrName: $model,
            pagesDir: $pagesDir,
            namespace: $pagesNs,
            fields: $fieldsSpec !== '' ? UiScaffold::parseFields($fieldsSpec) : null,
            virtual: $virtual,
            auth: $auth,
            overwrite: $force,
            project: $this->project,
        );
        $this->project->refresh();

        $routePath = $this->project->routes()->forComponent($res['component'])?->path;
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $res['path']), '/\\'),
            'component' => $res['component'],
            'table' => $res['table'],
            'route' => $routePath,
            'mode' => ($virtual ? 'VirtualList' : 'Paginated DataTable')
                . ['public' => ', open to everybody', 'user' => ', for signed-in people', 'admin' => ', for admins'][$res['access']]
                . ($res['migration'] !== null ? '; ' . $this->project->display($res['migration']) . ' makes its table' : ''),
        ]);
    }

    private function apiUiExport(Request $request): Response
    {
        $body = JsonBody::of($request);
        $relFile = ltrim(trim($body->text('file')), '/\\');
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
            || !SourceFile::is($realFile)
            || !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)
            || !in_array($realFile, $knownFiles, true)
        ) {
            return Response::json(['error' => 'Only .lyn files inside configured project sources can be exported'], 404);
        }

        $bundle = UiKit::export($realFile, null, array_filter([
            'name' => trim($body->text('name')) ?: null,
            'version' => trim($body->text('version')) ?: '1.0.0',
            'author' => trim($body->text('author')),
            'description' => trim($body->text('description')) ?: null,
        ], static fn (mixed $v): bool => $v !== null), $this->project);

        return Response::json(['ok' => true, 'bundle' => $bundle]);
    }

    private function apiUiInstall(Request $request): Response
    {
        $body = JsonBody::of($request);
        $json = trim($body->text('bundle'));
        $force = $body->flag('force');
        if ($json === '') {
            return Response::json(['error' => 'Paste a .lyn-ui.json bundle to install'], 400);
        }
        [$compDir, $compNs] = $this->project->componentsTarget();
        $path = UiKit::install($json, $compDir, $compNs, overwrite: $force, project: $this->project);
        $this->project->refresh();
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $path), '/\\'),
            'namespace' => $compNs,
        ]);
    }

    private function resolveMigrationsDir(): string
    {
        return $this->migrationsDir ?? ($this->project->basePath() . '/database/migrations');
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

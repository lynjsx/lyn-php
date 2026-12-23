<?php

declare(strict_types=1);

namespace Lyn\Admin;

use Closure;
use InvalidArgumentException;
use Lyn\Admin;
use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Dev\Mask;
use Lyn\Dev\PortInfo;
use Lyn\Http\Attributes;
use Lyn\Http\JsonBody;
use Lyn\Http\LocalVisitor;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Http\UploadedFile;
use Lyn\Permissions;
use Lyn\Project;
use Lyn\Routing\EndpointRoute;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;
use Lyn\Validation\ValidationError;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use Throwable;

/**
 * Built-in Application Admin Console served at `/_lyn/admin`.
 *
 * Automatically discovers app admin HTTP endpoints (#[Route]), server functions (RPC),
 * admin-only .lyn functions marked with #[Admin], and programmatically registered callables
 * (Admin::register()), groups them into top-level tabs, and renders typed interactive views
 * (stats, table, chart, log, detail, form, action, custom) using Lyn Studio's look & ergonomics.
 *
 * Security:
 *  - Works in both dev and production (unlike Studio, which is dev-only).
 *  - Fail-closed: requires an explicit $guard, an Auth $ability gate, or loopback-only dev mode.
 *  - Every `/_lyn/admin/api/*` call requires `X-Lyn-Admin: 1` + same-origin / Sec-Fetch-Site checks.
 *  - Every invocation enforces item-level `ability` plus the target function's own #[Auth],
 *    #[RateLimit], and #[Middleware] attributes.
 */
final class AdminPanel
{
    public const PREFIX = '/_lyn/admin';
    public const HEADER = 'X-Lyn-Admin';
    public const HOSTS_ENV = 'LYN_ADMIN_HOSTS';
    private const SESSION_KEY = '_lyn_admin_auth';

    /** Which password the session signed in with (see currentMark()), or QUICK_MARK */
    private const MARK_KEY = self::SESSION_KEY . '_mark';

    /** What the mark of a session made by the localhost quick sign-in starts with: no password backs it (see markHolds()) */
    private const QUICK_MARK = 'quick:';

    /** Lets someone who isn't an administrator use Access Control, to hand out what they hold themselves */
    private const RBAC_ABILITY = 'admin.rbac';

    /** Values of the users table's `role` column that make an administrator */
    private const ADMIN_ROLES = ['admin', 'super', 'superadmin', 'super_admin', 'owner'];

    /** Sign-in attempts at one account from all new addresses together, per window of seconds */
    private const ACCOUNT_ATTEMPTS = 20;
    private const ACCOUNT_WINDOW = 300;

    /** How long an address that signed in to an account is exempt from that account's limit */
    private const KNOWN_ADDRESS_SECONDS = 30 * 86400;

    private static ?string $dummyHash = null;

    /** Whether the request being answered may use the quick sign-in, and a session it made */
    private bool $quickSignIn = false;

    private readonly string $prefix;

    /**
     * @param (Closure(Request): bool)|null $guard explicit access predicate (must return true)
     * @param string|null $ability Auth::can($ability) gate required to access `/_lyn/admin`
     * @param (Closure(string, string, Request): (array<string, mixed>|bool|null))|null $authenticate custom credential verifier
     * @param list<string> $allowedHosts optional Host allow-list (always enforced in loopback dev mode)
     * @param bool|(Closure(): bool) $development whether the app runs in development ($app->hot()): the Host check
     *     then stays on with a password configured
     */
    public function __construct(
        private readonly Project $project,
        private readonly string $title = 'Lyn Admin',
        private readonly ?Closure $guard = null,
        private readonly ?string $ability = null,
        private readonly ?Closure $authenticate = null,
        private readonly bool $builtInLogin = true,
        private readonly ?bool $requireLogin = null,
        private readonly bool $autoDiscover = true,
        private readonly bool $includeAll = false,
        private readonly bool $allowLoopbackDev = false,
        private readonly array $allowedHosts = [],
        string $prefix = self::PREFIX,
        private readonly string $rpcPath = '/_lyn/rpc',
        private readonly string|Closure|null $studioUrl = null,
        private readonly bool|Closure $development = false,
    ) {
        $clean = '/' . trim($prefix, '/');
        $this->prefix = $clean === '/' ? self::PREFIX : $clean;
    }

    /** True when LYN_ADMIN_PASSWORD or LYN_ADMIN_PASSWORD_HASH is configured in env / .env. */
    public static function hasEnvCredentials(): bool
    {
        foreach (['LYN_ADMIN_PASSWORD_HASH', 'LYN_ADMIN_PASSWORD'] as $k) {
            $v = Env::get($k);
            if (!is_string($v) || trim($v) === '') {
                $v = getenv($k);
            }
            if (is_string($v) && trim($v) !== '') {
                return true;
            }
        }
        return false;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function handles(string $path): bool
    {
        return $path === $this->prefix || str_starts_with($path, $this->prefix . '/');
    }

    public function handle(Request $request, ?string $rawPeer = null): Response
    {
        $sub = substr($request->path, strlen($this->prefix));
        $isApi = str_starts_with($sub, '/api/');

        // Always enforce Host allow-list (and loopback peer in dev-loopback mode) before login endpoints too
        $hostErr = $this->hostError($request);
        if ($hostErr !== null) {
            return self::withSecurityHeaders($hostErr);
        }
        if ($this->allowLoopbackDev && !$this->hasExplicitAccess()) {
            $notLocal = self::notLocalError($request, $rawPeer);
            if ($notLocal !== null) {
                return self::withSecurityHeaders($notLocal);
            }
        }
        $this->quickSignIn = $this->isLocalDevQuickLoginAllowed($request, $rawPeer);

        // Built-in login page and auth endpoints (accessible before admin session exists)
        if ($sub === '/login') {
            if (!in_array($request->method, ['GET', 'HEAD'], true)) {
                return self::withSecurityHeaders(Response::json(['error' => 'Method Not Allowed'], 405, ['Allow' => 'GET, HEAD']));
            }
            $this->project->boot();
            $html = $request->method === 'HEAD' ? '' : $this->renderLoginHtml($request, $rawPeer);
            return self::withSecurityHeaders(new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], $html));
        }

        if ($sub === '/api/login' || $sub === '/api/logout' || $sub === '/api/dev-login') {
            $callErr = $this->requireAdminCall($request);
            if ($callErr !== null) {
                return self::withSecurityHeaders($callErr);
            }
            return self::withSecurityHeaders($this->answer(fn (): Response => match ($sub) {
                '/api/login' => $this->apiLogin($request),
                '/api/dev-login' => $this->apiDevLogin($request, $rawPeer),
                default => $this->apiLogout($request),
            }));
        }

        $refused = $this->accessError($request, $isApi, $rawPeer);
        if ($refused !== null) {
            return self::withSecurityHeaders($refused);
        }

        if ($sub === '' || $sub === '/') {
            if (!in_array($request->method, ['GET', 'HEAD'], true)) {
                return self::withSecurityHeaders(Response::json(['error' => 'Method Not Allowed'], 405, ['Allow' => 'GET, HEAD']));
            }
            $html = $request->method === 'HEAD' ? '' : $this->renderHtml();
            return self::withSecurityHeaders(new Response(200, [
                'Content-Type' => 'text/html; charset=utf-8',
            ], $html));
        }

        if ($isApi) {
            $callErr = $this->requireAdminCall($request);
            if ($callErr !== null) {
                return self::withSecurityHeaders($callErr);
            }
            $action = substr($sub, 5);
            return self::withSecurityHeaders($this->handleApi($action, $request));
        }

        return self::withSecurityHeaders(Response::text('Not Found', 404));
    }

    /**
     * Discovers all admin endpoints, server functions, admin-only .lyn functions, and programmatic handlers.
     *
     * @return array{
     *     groups: list<array<string, mixed>>,
     *     items: list<array<string, mixed>>,
     *     handlers: array<string, array{ref: ReflectionFunction, callable: callable, meta: array<string, mixed>}>,
     * }
     */
    public function discover(bool $filterByCurrentUser = false): array
    {
        $this->project->refresh();
        $this->project->boot();

        $routes = $this->project->routes();
        $serverFns = $this->project->serverFunctions();
        $allFns = $this->project->functions();

        $items = [];
        $handlers = [];
        $seenFnLower = [];

        // 1. HTTP Endpoints (#[Route] on plain functions)
        foreach ($routes->endpoints() as $ep) {
            $fqn = ltrim($ep->function, '\\');
            $seenFnLower[strtolower($fqn)] = true;
            try {
                $this->project->requireSymbol($fqn);
            } catch (Throwable) {
                continue;
            }
            if (!function_exists($fqn)) {
                continue;
            }
            $ref = new ReflectionFunction($fqn);
            $built = $this->inspectFunction($ref, 'endpoint', $fqn, $ep, null);
            if ($built === null) {
                continue;
            }
            if ($filterByCurrentUser && !$this->canUserAccessItem($built['item'])) {
                continue;
            }
            $items[] = $built['item'];
            $handlers[$built['item']['id']] = ['ref' => $ref, 'callable' => $fqn, 'meta' => $built['item']];
        }

        // 2. Public Server Functions (RPCs called from browser event handlers)
        foreach ($serverFns as $fqn => $meta) {
            $norm = ltrim((string) $fqn, '\\');
            if (isset($seenFnLower[strtolower($norm)])) {
                continue;
            }
            $seenFnLower[strtolower($norm)] = true;
            try {
                $this->project->requireSymbol($norm);
            } catch (Throwable) {
                continue;
            }
            if (!function_exists($norm)) {
                continue;
            }
            $ref = new ReflectionFunction($norm);
            $sourceLoc = ($meta['path'] ?? '') . (!empty($meta['line']) ? ':' . $meta['line'] : '');
            $built = $this->inspectFunction($ref, 'rpc', $norm, null, $sourceLoc);
            if ($built === null) {
                continue;
            }
            if ($filterByCurrentUser && !$this->canUserAccessItem($built['item'])) {
                continue;
            }
            $items[] = $built['item'];
            $handlers[$built['item']['id']] = ['ref' => $ref, 'callable' => $norm, 'meta' => $built['item']];
        }

        // 3. Admin-only plain .lyn functions (not endpoints and not called from browser JSX, but annotated #[Admin])
        foreach ($allFns as $fqn => $meta) {
            $norm = ltrim((string) $fqn, '\\');
            if (isset($seenFnLower[strtolower($norm)])) {
                continue;
            }
            $seenFnLower[strtolower($norm)] = true;
            try {
                $this->project->requireSymbol($norm);
            } catch (Throwable) {
                continue;
            }
            if (!function_exists($norm)) {
                continue;
            }
            $ref = new ReflectionFunction($norm);
            // Plain helper functions without #[Route] or JSX callers are only included when explicitly #[Admin]
            if ($ref->getAttributes(Admin::class) === []) {
                continue;
            }
            $sourceLoc = ($meta['path'] ?? '') . (!empty($meta['line']) ? ':' . $meta['line'] : '');
            $built = $this->inspectFunction($ref, 'admin_rpc', $norm, null, $sourceLoc);
            if ($built === null) {
                continue;
            }
            if ($filterByCurrentUser && !$this->canUserAccessItem($built['item'])) {
                continue;
            }
            $items[] = $built['item'];
            $handlers[$built['item']['id']] = ['ref' => $ref, 'callable' => $norm, 'meta' => $built['item']];
        }

        // 4. Programmatically registered handlers via Admin::register(...)
        foreach (Admin::registered() as $regId => $entry) {
            $ref = new ReflectionFunction($entry['handler']);
            $item = $this->buildItem(
                id: 'registered:' . $regId,
                kind: 'admin_rpc',
                fn: $regId,
                ref: $ref,
                admin: $entry['meta'],
                endpoint: null,
                source: $this->relativeFile($ref->getFileName() ?: '', (int) $ref->getStartLine()),
                discovery: 'registered',
            );
            if ($filterByCurrentUser && !$this->canUserAccessItem($item)) {
                continue;
            }
            $items[] = $item;
            $handlers[$item['id']] = ['ref' => $ref, 'callable' => $entry['handler'], 'meta' => $item];
        }

        // Sort items within groups
        usort($items, static fn (array $a, array $b): int => [$a['order'], strtolower($a['title']), $a['id']] <=> [$b['order'], strtolower($b['title']), $b['id']]);

        // Aggregate groups with metadata from Admin::group() and item groupOrder
        $registeredGroups = Admin::groups();
        $groupMap = [];
        foreach ($items as $item) {
            $key = strtolower($item['group']);
            $reg = $registeredGroups[$key] ?? null;
            if (!isset($groupMap[$key])) {
                $groupMap[$key] = [
                    'name' => $reg['name'] ?? $item['group'],
                    'slug' => self::slugify($reg['name'] ?? $item['group']),
                    'icon' => $reg['icon'] ?? '',
                    'order' => $reg['order'] ?? ($item['groupOrder'] ?? $item['order']),
                    'description' => $reg['description'] ?? '',
                    'count' => 0,
                    'types' => [],
                ];
            } else {
                if ($reg === null && $item['groupOrder'] !== null && $item['groupOrder'] < $groupMap[$key]['order']) {
                    $groupMap[$key]['order'] = $item['groupOrder'];
                }
            }
            $groupMap[$key]['count']++;
            $t = $item['type'];
            $groupMap[$key]['types'][$t] = ($groupMap[$key]['types'][$t] ?? 0) + 1;
        }

        uasort($groupMap, static fn (array $a, array $b): int => [$a['order'], strtolower($a['name'])] <=> [$b['order'], strtolower($b['name'])]);
        // Two groups never share a tab, and none takes the place of the console's own: "R&D" and "R D", or two names
        // without a Latin letter, would come to the same slug
        $taken = ['overview' => true, 'rbac' => true, 'docs' => true];
        foreach ($groupMap as &$group) {
            $base = $group['slug'];
            for ($n = 2; isset($taken[$group['slug']]); $n++) {
                $group['slug'] = $base . '-' . $n;
            }
            $taken[$group['slug']] = true;
        }
        unset($group);
        foreach ($items as $i => $item) {
            $items[$i]['groupSlug'] = $groupMap[strtolower($item['group'])]['slug'];
            $handlers[$item['id']]['meta']['groupSlug'] = $items[$i]['groupSlug'];
        }
        $groups = array_values($groupMap);

        return [
            'groups' => $groups,
            'items' => $items,
            'handlers' => $handlers,
        ];
    }

    /**
     * @return array{item: array<string, mixed>}|null
     */
    private function inspectFunction(
        ReflectionFunction $ref,
        string $kind,
        string $fqn,
        ?EndpointRoute $endpoint,
        ?string $sourceOverride,
    ): ?array {
        $adminAttrs = $ref->getAttributes(Admin::class);
        if ($adminAttrs !== []) {
            /** @var Admin $adm */
            $adm = $adminAttrs[0]->newInstance();
            if ($adm->hidden) {
                return null;
            }
            $id = $endpoint !== null
                ? "endpoint:{$endpoint->method}:{$endpoint->path}"
                : "{$kind}:{$fqn}";
            $source = $sourceOverride ?: $this->sourceOf($fqn, $ref);
            return ['item' => $this->buildItem($id, $kind, $fqn, $ref, $adm, $endpoint, $source, 'attribute')];
        }

        if (!$this->includeAll && !($this->autoDiscover && $this->matchesAdminConvention($ref, $fqn, $endpoint))) {
            return null;
        }

        $inferred = $this->inferAdminMeta($ref, $fqn, $endpoint);
        $id = $endpoint !== null
            ? "endpoint:{$endpoint->method}:{$endpoint->path}"
            : "{$kind}:{$fqn}";
        $source = $sourceOverride ?: $this->sourceOf($fqn, $ref);
        return ['item' => $this->buildItem($id, $kind, $fqn, $ref, $inferred, $endpoint, $source, $this->includeAll ? 'all' : 'convention')];
    }

    private function matchesAdminConvention(ReflectionFunction $ref, string $fqn, ?EndpointRoute $endpoint): bool
    {
        if ($endpoint !== null) {
            $p = strtolower($endpoint->path);
            if ($p === '/admin' || str_starts_with($p, '/admin/') || $p === '/api/admin' || str_starts_with($p, '/api/admin/') || str_contains($p, '/admin/')) {
                return true;
            }
        }
        $short = str_contains($fqn, '\\') ? substr($fqn, strrpos($fqn, '\\') + 1) : $fqn;
        if (str_starts_with(strtolower($short), 'admin_') || str_contains(strtolower($fqn), '\\admin\\')) {
            return true;
        }
        foreach ($ref->getAttributes(Auth::class) as $attr) {
            /** @var Auth $auth */
            $auth = $attr->newInstance();
            if ($auth->ability !== null && str_contains(strtolower($auth->ability), 'admin')) {
                return true;
            }
        }
        return false;
    }

    private function inferAdminMeta(ReflectionFunction $ref, string $fqn, ?EndpointRoute $endpoint): Admin
    {
        $short = str_contains($fqn, '\\') ? substr($fqn, strrpos($fqn, '\\') + 1) : $fqn;
        $group = 'General';
        if ($endpoint !== null) {
            $segs = array_values(array_filter(explode('/', trim($endpoint->path, '/')), static fn (string $s): bool => $s !== '' && !str_starts_with($s, '{')));
            // Skip leading 'api' / 'admin'
            while ($segs !== [] && in_array(strtolower($segs[0]), ['api', 'admin'], true)) {
                array_shift($segs);
            }
            if ($segs !== []) {
                $group = self::humanize($segs[0]);
            }
        } elseif (str_contains($fqn, '\\')) {
            $parts = explode('\\', $fqn);
            array_pop($parts);
            $lastNs = end($parts);
            if (is_string($lastNs) && !in_array(strtolower($lastNs), ['ui', 'api', 'actions', 'admin'], true)) {
                $group = self::humanize($lastNs);
            }
        }

        $lower = strtolower($short);
        $method = $endpoint?->method ?? 'POST';
        $hasParams = false;
        $hasUploadParam = false;
        foreach ($ref->getParameters() as $p) {
            if (self::isUploadParam($p)) {
                $hasUploadParam = true;
            }
            if (!self::isRequestParam($p)) {
                $hasParams = true;
            }
        }

        if (($hasUploadParam && preg_match('/(import|csv|bulk)/', $lower . ' ' . strtolower((string) ($endpoint?->path ?? ''))) === 1)
            || preg_match('/^(import_|csv_import|bulk_import)/', $lower) === 1) {
            $type = Admin::IMPORT;
        } elseif (preg_match('/(stats|metrics|kpi|summary|overview|counts)/', $lower) === 1) {
            $type = Admin::STATS;
        } elseif (preg_match('/(audit|log|logs|activity|activities|events|feed|history)/', $lower) === 1) {
            $type = Admin::LOG;
        } elseif (preg_match('/(chart|breakdown|series|trend|distribution)/', $lower) === 1) {
            $type = Admin::CHART;
        } elseif (preg_match('/(health|status|info|config|detail|inspect|get_|show_)/', $lower) === 1) {
            $type = Admin::DETAIL;
        } elseif ($method === 'GET' || preg_match('/^(list_|all_|search_|find_|browse_|fetch_)/', $lower) === 1) {
            $type = Admin::TABLE;
        } elseif ($method === 'DELETE' || preg_match('/^(delete_|remove_|purge_|prune_|clear_|reset_|flush_|run_|trigger_|dispatch_|revoke_|suspend_|ban_)/', $lower) === 1) {
            $type = Admin::ACTION;
        } else {
            $type = $hasParams ? Admin::FORM : Admin::ACTION;
        }

        $danger = $method === 'DELETE' || preg_match('/(delete|remove|purge|prune|flush|revoke|reset|drop|destroy|ban|suspend)/', $lower) === 1;

        return new Admin(
            group: $group,
            type: $type,
            title: self::humanize($short),
            danger: $danger,
            confirm: $danger ? 'Are you sure you want to run ' . self::humanize($short) . '?' : null,
        );
    }

    /** @return array<string, mixed> */
    private function buildItem(
        string $id,
        string $kind,
        string $fn,
        ReflectionFunction $ref,
        Admin $admin,
        ?EndpointRoute $endpoint,
        string $source,
        string $discovery,
    ): array {
        $short = str_contains($fn, '\\') ? substr($fn, strrpos($fn, '\\') + 1) : $fn;
        $title = ($admin->title !== null && trim($admin->title) !== '') ? trim($admin->title) : self::humanize($short);
        $description = trim($admin->description) !== '' ? trim($admin->description) : self::docSummary($ref->getDocComment());

        $placeholders = $endpoint?->placeholders ?? [];
        $params = self::extractParams($ref, $admin->fields, $placeholders, $endpoint);
        $hasUpload = false;
        $hasRequired = false;
        foreach ($params as $p) {
            if ($p['input'] === 'file') {
                $hasUpload = true;
            }
            if ($p['required'] && ($p['default'] === null || $p['default'] === '')) {
                $hasRequired = true;
            }
        }

        $autoLoad = $admin->autoLoad ?? (Admin::defaultAutoLoad($admin->type) && !$hasRequired);

        // Extract #[Auth] ability if not explicitly overridden on #[Admin]
        $authAbility = $admin->ability;
        if ($authAbility === null) {
            foreach ($ref->getAttributes(Auth::class) as $attr) {
                /** @var Auth $a */
                $a = $attr->newInstance();
                if ($a->ability !== null) {
                    $authAbility = $a->ability;
                    break;
                }
            }
        }

        $defaultSubmit = match ($admin->type) {
            Admin::TABLE, Admin::LOG => 'Load',
            Admin::STATS, Admin::CHART, Admin::DETAIL => 'Fetch',
            Admin::FORM => 'Submit',
            Admin::ACTION => 'Run Action',
            Admin::IMPORT => 'Import CSV',
            default => 'Execute',
        };

        return [
            'id' => $id,
            'kind' => $kind,
            'group' => $admin->group,
            'groupSlug' => self::slugify($admin->group),
            'groupOrder' => $admin->groupOrder,
            'type' => $admin->type,
            'title' => $title,
            'description' => $description,
            'icon' => $admin->icon,
            'order' => $admin->order,
            'ability' => $authAbility,
            'method' => $endpoint?->method ?? 'POST',
            'path' => $endpoint?->path,
            'fn' => $fn,
            'placeholders' => $placeholders,
            'hasUpload' => $hasUpload,
            'params' => $params,
            'columns' => array_values($admin->columns),
            'attributes' => function_exists($fn) ? Attributes::describe($fn) : [],
            'source' => $source,
            'confirm' => $admin->confirm,
            'danger' => $admin->danger,
            'autoLoad' => $autoLoad,
            'submitLabel' => ($admin->submitLabel !== null && trim($admin->submitLabel) !== '') ? trim($admin->submitLabel) : $defaultSubmit,
            'discovery' => $discovery,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $fieldOverrides
     * @param list<string> $placeholders
     * @return list<array<string, mixed>>
     */
    private static function extractParams(
        ReflectionFunction $ref,
        array $fieldOverrides,
        array $placeholders,
        ?EndpointRoute $endpoint,
    ): array {
        $fromPath = array_flip($placeholders);
        $out = [];
        foreach ($ref->getParameters() as $param) {
            if (self::isRequestParam($param)) {
                continue;
            }
            $name = $param->getName();
            $phpType = self::paramTypeName($param);
            $nullable = $param->allowsNull();
            $optional = $param->isOptional();
            $hasDefault = $param->isDefaultValueAvailable();
            $default = null;
            if ($hasDefault) {
                $rawDefault = $param->getDefaultValue();
                $default = is_scalar($rawDefault) || is_array($rawDefault) || $rawDefault === null ? $rawDefault : null;
            }

            $override = $fieldOverrides[$name] ?? [];
            $isUpload = self::isUploadParam($param);
            $input = is_string($override['type'] ?? null)
                ? strtolower(trim($override['type']))
                : ($isUpload ? 'file' : self::inferInputType($name, $phpType));

            $source = 'arg';
            if ($endpoint !== null) {
                if (isset($fromPath[$name])) {
                    $source = 'path';
                } elseif ($isUpload) {
                    $source = 'file';
                } elseif ($endpoint->takesBody()) {
                    $source = 'body';
                } else {
                    $source = 'query';
                }
            }

            $options = [];
            if (isset($override['options']) && is_array($override['options'])) {
                foreach ($override['options'] as $k => $v) {
                    if (is_array($v) && isset($v['value'])) {
                        $options[] = ['value' => (string) $v['value'], 'label' => (string) ($v['label'] ?? $v['value'])];
                    } elseif (is_int($k)) {
                        $options[] = ['value' => (string) $v, 'label' => (string) $v];
                    } else {
                        $options[] = ['value' => (string) $k, 'label' => (string) $v];
                    }
                }
                if (!isset($override['type'])) {
                    $input = 'select';
                }
            }

            $out[] = [
                'name' => $name,
                'label' => is_string($override['label'] ?? null) ? $override['label'] : self::humanize($name),
                'phpType' => $phpType,
                'valueType' => $phpType,
                'input' => $input,
                'source' => $source,
                'required' => isset($override['required']) ? (bool) $override['required'] : (!$optional && !$nullable),
                'nullable' => $nullable,
                'default' => array_key_exists('default', $override) ? $override['default'] : $default,
                'placeholder' => is_string($override['placeholder'] ?? null) ? $override['placeholder'] : '',
                'help' => is_string($override['help'] ?? null) ? $override['help'] : '',
                'options' => $options,
                'min' => $override['min'] ?? null,
                'max' => $override['max'] ?? null,
                'step' => $override['step'] ?? ($phpType === 'int' ? '1' : ($phpType === 'float' ? 'any' : null)),
                'rows' => isset($override['rows']) ? (int) $override['rows'] : 3,
            ];
        }
        return $out;
    }

    private function handleApi(string $action, Request $request): Response
    {
        if (($action === 'rbac' || str_starts_with($action, 'rbac/')) && !$this->mayUseRbac()) {
            return Response::json(['ok' => false, 'error' => "Access Control is for administrators and accounts with the '"
                . self::RBAC_ABILITY . "' permission."], 403);
        }
        return $this->answer(fn (): Response => match ($action) {
            'schema' => $this->apiSchema($request),
            'docs' => $request->method === 'GET'
                ? Response::json(['ok' => true] + PortInfo::adminDocs())
                : Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'GET']),
            'invoke' => $this->apiInvoke($request),
            'rbac' => $this->apiRbacState($request),
            'rbac/permissions' => $this->apiRbacPermissions($request),
            'rbac/roles' => $this->apiRbacRoles($request),
            'rbac/groups' => $this->apiRbacGroups($request),
            'rbac/inspect' => $this->apiRbacInspect($request),
            default => Response::json(['ok' => false, 'error' => 'Unknown admin API endpoint'], 404),
        });
    }

    /**
     * What $action answers, or its exception as the API's error.
     *
     * @param Closure(): Response $action
     */
    private function answer(Closure $action): Response
    {
        try {
            return $action();
        } catch (InvalidArgumentException $e) {
            return Response::json(['ok' => false, 'error' => Mask::message($e->getMessage())], 422);
        } catch (RpcError $e) {
            return Response::json(['ok' => false, 'error' => Mask::message($e->getMessage())], $e->status);
        } catch (Throwable $e) {
            $msg = ($this->allowLoopbackDev || ServerRegistry::isDebug()) ? Mask::message($e->getMessage()) : 'Internal Server Error';
            return Response::json(['ok' => false, 'error' => $msg], 500);
        }
    }

    private function apiRbacState(Request $request): Response
    {
        if ($request->method !== 'GET') {
            return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'GET']);
        }
        $this->project->refresh();
        $this->project->boot();
        $dbAvailable = Db::hasConnection(); // (the tables may be missing: the first change makes them, reading doesn't)
        $permissions = Permissions::discoverInProject($this->project);
        $roles = $dbAvailable ? Permissions::listRoles() : [];
        $groups = $dbAvailable ? Permissions::listUserGroups() : [];
        $users = $this->rbacUsers();

        return Response::json([
            'ok' => true,
            'dbAvailable' => $dbAvailable,
            'permissions' => $permissions,
            'roles' => $roles,
            'groups' => $groups,
            'users' => $users,
        ]);
    }

    /**
     * Whether the Access Control pages are open to this user: administrators, and whoever holds `admin.rbac`. Being let
     * into the console isn't enough: a role with only the console's ability could otherwise give itself `*`.
     */
    private function mayUseRbac(): bool
    {
        return $this->isUnlimited() || Auth::can(self::RBAC_ABILITY);
    }

    /** Whether this user may change every role and group, rather than only hand out what they hold. */
    private function isUnlimited(): bool
    {
        if ($this->ability === null && $this->guard === null) {
            return true; // LYN_ADMIN_PASSWORD, an authenticator, an administrator of the users table, or localhost
        }
        $user = Auth::user();
        return $user === null ? $this->guard !== null : self::isAdministrator($user);
    }

    /** The current user, if their role is one for administrators, or they hold `*` or pass the `admin` ability. */
    private static function isAdministrator(mixed $user): bool
    {
        $role = is_array($user) ? ($user['role'] ?? null) : ($user->role ?? null);
        return (is_string($role) && in_array(strtolower(trim($role)), self::ADMIN_ROLES, true))
            || Permissions::allowed('*', $user) || Auth::can('admin');
    }

    /**
     * Someone who isn't an administrator may hand out only the permissions they hold, and may not change roles and
     * groups that hold others.
     *
     * @param list<string> $permissions what the change gives, changes or takes away
     * @throws \Lyn\Runtime\RpcError 403
     */
    private function requireGrantable(array $permissions): void
    {
        if ($this->isUnlimited()) {
            return;
        }
        $held = Permissions::effectivePermissions();
        foreach ($permissions as $permission) {
            $covered = false;
            foreach ($held as $grant) {
                $covered = $covered || Permissions::matches($grant, $permission);
            }
            if (!$covered) {
                throw new RpcError("This needs the '{$permission}' permission, which your account doesn't have.", 403);
            }
        }
    }

    /**
     * @param list<int> $roleIds
     * @return list<string>
     * @throws InvalidArgumentException for a role that doesn't exist: nobody could say what it gives
     */
    private static function rolePermissions(array $roleIds): array
    {
        Permissions::requireRoles($roleIds);
        $permissions = [];
        foreach (Permissions::listRoles() as $role) {
            if (in_array($role['id'], $roleIds, true)) {
                array_push($permissions, ...$role['permissions']);
            }
        }
        return $permissions;
    }

    /**
     * Runs the check of who may do it and the change itself in one transaction: what was checked is what is changed.
     *
     * @template T
     * @param Closure(): T $change
     * @return T
     */
    private static function checked(Closure $change): mixed
    {
        Permissions::ensureTables(); // (first: creating tables ends a transaction on MySQL)
        return Db::transaction($change);
    }

    private function apiRbacPermissions(Request $request): Response
    {
        $this->project->boot();
        if ($request->method === 'POST') {
            $body = JsonBody::of($request, required: true);
            $this->requireGrantable([$body->text('key')]);
            $saved = Permissions::saveCustomPermission(
                key: $body->text('key'),
                label: $body->text('label'),
                category: $body->text('category'),
                description: $body->text('description'),
            );
            return Response::json(['ok' => true, 'permission' => $saved]);
        }
        if ($request->method === 'DELETE') {
            $key = self::deleted($request, 'key')->text('key');
            if (trim($key) === '') {
                return Response::json(['ok' => false, 'error' => 'Permission key is required'], 400);
            }
            $this->requireGrantable([$key]); // (it is taken away from every role that has it)
            return Response::json(['ok' => true, 'deleted' => Permissions::deleteCustomPermission($key)]);
        }
        return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'POST, DELETE']);
    }

    /** What to delete: the field $key of the body or, without a body, of the query. */
    private static function deleted(Request $request, string $key): JsonBody
    {
        return trim($request->body) !== '' ? JsonBody::of($request)
            : JsonBody::of(new Request('DELETE', '/', [], [], (string) json_encode([$key => $request->query[$key] ?? null], JSON_INVALID_UTF8_SUBSTITUTE)));
    }

    private function apiRbacRoles(Request $request): Response
    {
        $this->project->boot();
        if ($request->method === 'POST') {
            $body = JsonBody::of($request, required: true);
            $id = $body->rowId();
            $slug = $body->has('slug') ? $body->text('slug') : null;
            $perms = $body->texts('permissions');

            $role = self::checked(function () use ($body, $id, $slug, $perms): array {
                $this->requireGrantable([...$perms, ...($id !== null ? self::rolePermissions([$id]) : [])]);
                return $id !== null
                    ? Permissions::updateRole($id, $body->text('name'), $body->text('description'), $perms, $slug)
                    : Permissions::createRole($body->text('name'), $slug, $body->text('description'), $perms);
            });
            return Response::json(['ok' => true, 'role' => $role]);
        }
        if ($request->method === 'DELETE') {
            $id = self::deleted($request, 'id')->rowId();
            if ($id === null) {
                return Response::json(['ok' => false, 'error' => 'Role id is required'], 400);
            }
            return Response::json(['ok' => true, 'deleted' => self::checked(function () use ($id): bool {
                $this->requireGrantable(Permissions::getRole($id)['permissions'] ?? []);
                return Permissions::deleteRole($id);
            })]);
        }
        return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'POST, DELETE']);
    }

    private function apiRbacGroups(Request $request): Response
    {
        $this->project->boot();
        if ($request->method === 'POST') {
            $body = JsonBody::of($request, required: true);
            $id = $body->rowId();
            $slug = $body->has('slug') ? $body->text('slug') : null;
            $roleIds = $body->rowIds('roleIds');
            $memberIds = $body->texts('memberIds');

            $group = self::checked(function () use ($body, $id, $slug, $roleIds, $memberIds): array {
                if ($id !== null) {
                    Permissions::requireUserGroup($id);
                }
                $this->requireGrantable([
                    ...self::rolePermissions($roleIds),
                    ...($id !== null ? Permissions::getUserGroup($id)['effectivePermissions'] ?? [] : []),
                ]);
                return $id !== null
                    ? Permissions::updateUserGroup($id, $body->text('name'), $body->text('description'), $roleIds, $memberIds, $slug)
                    : Permissions::createUserGroup($body->text('name'), $slug, $body->text('description'), $roleIds, $memberIds);
            });
            return Response::json(['ok' => true, 'group' => $group]);
        }
        if ($request->method === 'DELETE') {
            $id = self::deleted($request, 'id')->rowId();
            if ($id === null) {
                return Response::json(['ok' => false, 'error' => 'User group id is required'], 400);
            }
            return Response::json(['ok' => true, 'deleted' => self::checked(function () use ($id): bool {
                $this->requireGrantable(Permissions::getUserGroup($id)['effectivePermissions'] ?? []);
                return Permissions::deleteUserGroup($id);
            })]);
        }
        return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'POST, DELETE']);
    }

    private function apiRbacInspect(Request $request): Response
    {
        if ($request->method !== 'GET') {
            return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'GET']);
        }
        $this->project->boot();
        $userId = $request->query['userId'] ?? '';
        $userId = is_string($userId) ? trim($userId) : '';
        if ($userId === '') {
            return Response::json(['ok' => false, 'error' => 'Specify userId'], 400);
        }
        $uid = (string) (int) $userId === $userId ? (int) $userId : $userId; // "007" and numbers past 2^63 stay text
        $account = Auth::findAccount($uid);
        $info = $account !== null || !self::hasUsersTable() ? Permissions::inspectUser($account[Auth::idColumn()] ?? $uid) : null;
        if ($info === null || ($account === null && $info['groups'] === [] && $info['roles'] === [])) {
            return Response::json(['ok' => false, 'error' => "No user has the id {$userId}"], 404);
        }
        $checkKey = $request->query['check'] ?? '';
        $checkKey = is_string($checkKey) ? trim($checkKey) : '';
        if ($checkKey !== '') {
            $info['check'] = [
                'key' => $checkKey,
                'allowed' => Permissions::allowed($checkKey, $info['user']),
            ];
        }
        // Only what the users list shows: the row may hold more than its password that is nobody's business here
        // (two-factor secrets, reset tokens)
        $info['user'] = ['id' => $info['user'][Auth::idColumn()] ?? $uid] + array_intersect_key($info['user'], ['name' => 1, 'email' => 1, 'role' => 1]);
        return Response::json(['ok' => true] + $info);
    }

    private static function hasUsersTable(): bool
    {
        return Db::hasConnection() && Schema::hasTable(Auth::tableName());
    }

    /** @return list<array<string, mixed>> */
    private function rbacUsers(): array
    {
        $table = Auth::tableName();
        $idCol = Auth::idColumn();
        $pwCol = Auth::passwordColumn();
        if (!self::hasUsersTable()) {
            return [];
        }
        try {
            $rows = Db::table($table)->orderBy($idCol, 'asc')->limit(200)->get();
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            unset($row[$pwCol]);
            $out[] = [
                'id' => (string) ($row[$idCol] ?? ''),
                'name' => (string) ($row['name'] ?? $row['email'] ?? ('#' . ($row[$idCol] ?? ''))),
                'email' => (string) ($row['email'] ?? ''),
                'role' => (string) ($row['role'] ?? ''),
            ];
        }
        return $out;
    }

    private function apiSchema(Request $request): Response
    {
        $filterByUser = $this->ability !== null || $this->guard !== null;
        $discovered = $this->discover($filterByUser);
        $items = $discovered['items'];
        $groups = $discovered['groups'];

        $byType = [];
        $endpointsCount = 0;
        $rpcsCount = 0;
        $adminRpcsCount = 0;
        foreach ($items as $it) {
            $byType[$it['type']] = ($byType[$it['type']] ?? 0) + 1;
            if ($it['kind'] === 'endpoint') {
                $endpointsCount++;
            } elseif ($it['kind'] === 'rpc') {
                $rpcsCount++;
            } else {
                $adminRpcsCount++;
            }
        }

        $userSummary = $this->activeAdminUser();
        $loggedIn = $userSummary !== null;

        $permObjects = [];
        $rolesCount = $userGroupsCount = 0;
        try {
            $permObjects = Permissions::discoverInProject($this->project);
            $rolesCount = Db::hasConnection() && Permissions::hasTables() ? count(Permissions::listRoles()) : 0;
            $userGroupsCount = Db::hasConnection() && Schema::hasTable(Permissions::TABLE_GROUPS) ? count(Permissions::listUserGroups()) : 0;
        } catch (Throwable $e) { // (the actions of the console are of use while the database is down, too)
            ServerRegistry::report($e, 'AdminPanel::schema');
        }

        return Response::json([
            'ok' => true,
            'title' => $this->title,
            'prefix' => $this->prefix,
            'framework' => PortInfo::framework($this->project),
            'features' => PortInfo::ADMIN_FEATURES,
            'text' => PortInfo::adminText(),
            'phpVersion' => PHP_VERSION,
            'rpcPath' => $this->rpcPath,
            'studioUrl' => $this->studioUrl instanceof Closure ? ($this->studioUrl)() : $this->studioUrl,
            'mode' => $this->hasExplicitAccess() ? 'guarded' : 'dev-loopback',
            'loggedIn' => $loggedIn,
            'loginAvailable' => $this->hasAuthBackend(),
            'user' => $userSummary,
            'rbacSummary' => [
                'permissions' => count($permObjects),
                'roles' => $rolesCount,
                'groups' => $userGroupsCount,
            ],
            'counts' => [
                'total' => count($items),
                'groups' => count($groups),
                'endpoints' => $endpointsCount,
                'rpcs' => $rpcsCount,
                'adminRpcs' => $adminRpcsCount,
                'byType' => $byType,
            ],
            'groups' => $groups,
            'items' => $items,
        ]);
    }

    private function apiInvoke(Request $request): Response
    {
        if ($request->method !== 'POST') {
            return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'POST']);
        }
        $payload = $request->json();
        if (!is_array($payload) || !is_string($payload['id'] ?? null) || trim($payload['id']) === '') {
            return Response::json(['ok' => false, 'error' => 'Specify an admin item id'], 400);
        }
        $id = trim($payload['id']);
        $args = is_array($payload['args'] ?? null) ? $payload['args'] : [];

        $discovered = $this->discover(false);
        $target = $discovered['handlers'][$id] ?? null;
        if ($target === null) {
            return Response::json(['ok' => false, 'error' => "Unknown admin action '{$id}'"], 404);
        }

        $meta = $target['meta'];
        if (!$this->canUserAccessItem($meta)) {
            return Response::json(['ok' => false, 'error' => 'Forbidden'], 403);
        }

        /** @var ReflectionFunction $ref */
        $ref = $target['ref'];
        $callable = $target['callable'];
        $label = $meta['fn'] . '()';

        // Inject Request parameter when declared on the target function
        foreach ($ref->getParameters() as $param) {
            if (self::isRequestParam($param)) {
                $args[$param->getName()] = $request;
            }
        }

        $t0 = hrtime(true);
        try {
            if ($meta['kind'] !== 'endpoint') {
                ServerRegistry::checkGuard($meta['fn'], is_array($payload['args'] ?? null) ? $payload['args'] : []);
            }
            $result = Attributes::withRequest($request, static function () use ($ref, $callable, $label, $args, $request): mixed {
                return Attributes::callForRpc(
                    $ref,
                    $args,
                    static fn (): mixed => $ref->invokeArgs(ServerRegistry::bindNamed($label, $ref, $args)),
                    $request->ip,
                );
            });
            $ms = round((hrtime(true) - $t0) / 1e6, 2);

            if ($result instanceof Response) {
                $decoded = json_decode($result->body, true);
                $bodyVal = json_last_error() === JSON_ERROR_NONE ? $decoded : $result->body;
                return Response::json([
                    'ok' => $result->status < 400,
                    'status' => $result->status,
                    'result' => $bodyVal,
                    'durationMs' => $ms,
                ], $result->status >= 400 ? $result->status : 200);
            }

            return Response::json([
                'ok' => true,
                'status' => 200,
                'result' => $result,
                'durationMs' => $ms,
            ]);
        } catch (ValidationError $e) {
            $ms = round((hrtime(true) - $t0) / 1e6, 2);
            return Response::json([
                'ok' => false,
                'status' => 422,
                'error' => Mask::message($e->getMessage()),
                'errors' => $e->errors,
                'durationMs' => $ms,
            ], 422);
        } catch (RpcError $e) {
            $ms = round((hrtime(true) - $t0) / 1e6, 2);
            $body = ['ok' => false, 'status' => $e->status, 'error' => Mask::message($e->getMessage()), 'durationMs' => $ms];
            if ($e->data !== null) {
                $body['data'] = $e->data;
            }
            return Response::json($body, $e->status);
        } catch (Throwable $e) {
            $ms = round((hrtime(true) - $t0) / 1e6, 2);
            $mapped = ServerRegistry::mapException($e);
            if ($mapped !== null) {
                return Response::json([
                    'ok' => false,
                    'status' => $mapped->status,
                    'error' => Mask::message($mapped->getMessage()),
                    'data' => $mapped->data,
                    'durationMs' => $ms,
                ], $mapped->status);
            }
            ServerRegistry::report($e, $meta['fn']);
            $msg = ($this->allowLoopbackDev || ServerRegistry::isDebug())
                ? Mask::message($e->getMessage())
                : 'Internal Server Error';
            return Response::json([
                'ok' => false,
                'status' => 500,
                'error' => $msg,
                'durationMs' => $ms,
            ], 500);
        }
    }

    /** @param array<string, mixed> $item */
    private function canUserAccessItem(array $item): bool
    {
        $ability = $item['ability'] ?? null;
        if (!is_string($ability) || $ability === '') {
            return true;
        }
        // In explicit auth/guard mode or whenever a session user is active, enforce item ability strictly.
        if ($this->ability !== null || $this->guard !== null || Auth::check()) {
            return Auth::can($ability);
        }
        // In unauthenticated loopback dev mode, keep item visible (target's #[Auth] still runs on invoke).
        return $this->allowLoopbackDev;
    }

    private function accessError(Request $request, bool $isApi, ?string $rawPeer): ?Response
    {
        if ($this->guard !== null) {
            if (($this->guard)($request) !== true) {
                return $isApi
                    ? Response::json(['ok' => false, 'error' => 'Forbidden'], 403)
                    : new Response(403, ['Content-Type' => 'text/html; charset=utf-8'], $this->renderForbiddenHtml('Your request was rejected by the configured admin guard.'));
            }
            return null;
        }

        $this->project->boot();
        Auth::clearCache();

        try {
            $needsLogin = $this->shouldRequireLogin();
        } catch (Throwable $e) {
            return $this->accountsUnreachable($e, $isApi);
        }
        $adminSession = $this->adminSessionUser();
        $authUser = $this->normalizeUser(Auth::user());

        // When explicit ability is set, accept either a signed-in admin session OR an existing Auth session
        if ($this->ability !== null) {
            $signedIn = $adminSession !== null || $authUser !== null;
            if (!$signedIn) {
                if (!$isApi && !$request->expectsJson()) {
                    if ($this->builtInLogin) {
                        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], $this->renderLoginHtml($request, $rawPeer));
                    }
                    return new Response(302, ['Location' => Auth::loginRedirect()], '');
                }
                return Response::json(['ok' => false, 'error' => 'Unauthenticated'], 401);
            }
            if (!Auth::can($this->ability)) {
                return $isApi
                    ? Response::json(['ok' => false, 'error' => 'Forbidden'], 403)
                    : new Response(403, ['Content-Type' => 'text/html; charset=utf-8'], $this->renderForbiddenHtml("Signed-in account lacks the required '{$this->ability}' permission."));
            }
            return null;
        }

        // Explicit authenticator / env password / requireLogin (or DB users table in dev!)
        if ($needsLogin) {
            if ($adminSession === null) {
                if (!$isApi && !$request->expectsJson()) {
                    if ($this->builtInLogin) {
                        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], $this->renderLoginHtml($request, $rawPeer));
                    }
                    return new Response(302, ['Location' => Auth::loginRedirect()], '');
                }
                return Response::json(['ok' => false, 'error' => 'Unauthenticated'], 401);
            }
            return null;
        }

        if ($this->allowLoopbackDev) {
            return self::notLocalError($request, $rawPeer);
        }

        return Response::json(['ok' => false, 'error' => 'Forbidden'], 403);
    }

    private function shouldRequireLogin(): bool
    {
        if ($this->requireLogin !== null) {
            return $this->requireLogin;
        }
        if ($this->ability !== null || $this->authenticate !== null || self::hasEnvCredentials()) {
            return true;
        }
        return self::hasUsersTable(); // (throws while the database can't be reached: "no accounts" would open the console)
    }

    /** Whether the app has accounts can't be told, so nobody gets in until its database answers. */
    private function accountsUnreachable(Throwable $e, bool $isApi): Response
    {
        ServerRegistry::report($e, 'AdminPanel::access');
        $reason = "The database can't be reached, so Lyn can't check whether this console asks for a sign-in. The server's terminal or log has the details.";
        return $isApi
            ? Response::json(['ok' => false, 'error' => $reason], 503)
            : new Response(403, ['Content-Type' => 'text/html; charset=utf-8'], $this->renderForbiddenHtml($reason));
    }

    /** Signing in with the users table alone, without an ability: any of the app's users would do, so ask for a role. */
    private function needsAdministrator(): bool
    {
        return $this->guard === null && $this->ability === null && $this->authenticate === null
            && !self::hasEnvCredentials() && self::hasUsersTable();
    }

    private function hasAuthBackend(): bool
    {
        return $this->authenticate !== null || self::hasEnvCredentials() || $this->hasDbUsersTable();
    }

    private function hasDbUsersTable(): bool
    {
        try {
            return self::hasUsersTable();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * What a session that signed in with $user's password holds to tell that it still is their password, or null when
     * the account is gone or (signing in with the users table alone) no administrator's any more.
     *
     * @param array<string, mixed> $user
     * @param string|null $mark the session's, to compare with; null when signing in
     */
    private function currentMark(array $user, ?string $mark = null): ?string
    {
        if (($user['id'] ?? null) === 'env-admin') {
            return self::envMark($mark !== null ? explode(':', $mark)[0] : bin2hex(random_bytes(8)));
        }
        $row = $this->hasDbUsersTable() ? Db::table(Auth::tableName())->find($user['id'] ?? 0, Auth::idColumn()) : null;
        if ($row === null || ($this->needsAdministrator() && !self::isAdministrator($row))) {
            return null;
        }
        return substr(hash('sha256', 'lyn-admin|' . ($row[Auth::passwordColumn()] ?? '')), 0, 32);
    }

    /**
     * Tells one set of LYN_ADMIN_* credentials from another, without keeping them in the session. Salted and slow
     * (some milliseconds), because LYN_ADMIN_PASSWORD is the password itself: whoever reads the session files must
     * not be able to guess it quickly.
     */
    private static function envMark(string $salt): string
    {
        $password = self::envStr('LYN_ADMIN_PASSWORD_HASH') ?? self::envStr('LYN_ADMIN_PASSWORD') ?? '';
        $user = self::envStr('LYN_ADMIN_EMAIL') ?? self::envStr('LYN_ADMIN_USER') ?? 'admin';
        static $last = []; // a request asks several times
        $key = hash('sha256', "{$salt}|{$user}|{$password}");
        $last = isset($last[$key]) ? $last : [$key => $salt . ':' . hash_pbkdf2('sha256', $user . '|' . $password, $salt, 20_000, 32)];
        return $last[$key];
    }

    /**
     * Whether what a session signed in with still would sign it in.
     *
     * @param array<string, mixed> $user
     */
    private function markHolds(array $user, string $mark): bool
    {
        if (str_starts_with($mark, self::QUICK_MARK)) {
            // Signed in without a password: only at this computer, and until the app asks for one. (An account that
            // isn't in the users table has no mark of its own)
            return $this->quickSignIn
                && hash_equals($mark, self::QUICK_MARK . $this->currentMark($user));
        }
        return hash_equals($mark, $this->currentMark($user, $mark) ?? '');
    }

    /** @return array<string, mixed>|null */
    private function adminSessionUser(): ?array
    {
        $val = Session::get(self::SESSION_KEY);
        if (!is_array($val)) {
            return null;
        }
        $mark = Session::get(self::MARK_KEY);
        // Without a mark: an authenticator's, or a quick sign-in from before those were marked (lyn-php 0.13.0 and older
        // gave them to visitors of a tunnel too)
        if (is_string($mark) ? !$this->markHolds($val, $mark) : $this->authenticate === null) {
            // The password (or the user name in LYN_ADMIN_*, or the account's role) was changed since it signed in,
            // or a quick sign-in's session is used from elsewhere
            Session::forget(self::SESSION_KEY);
            Session::forget(self::MARK_KEY);
            return null;
        }
        return $val;
    }

    /** @return array<string, mixed>|null */
    private function activeAdminUser(): ?array
    {
        $sess = $this->adminSessionUser();
        if ($sess !== null) {
            return $sess;
        }
        Auth::clearCache();
        return $this->normalizeUser(Auth::user());
    }

    /** @return array<string, mixed>|null */
    private function normalizeUser(mixed $user): ?array
    {
        if (is_array($user)) {
            return [
                'id' => $user['id'] ?? null,
                'name' => $user['name'] ?? $user['fullName'] ?? $user['email'] ?? null,
                'email' => $user['email'] ?? null,
                'role' => $user['role'] ?? null,
            ];
        }
        if (is_object($user)) {
            return [
                'id' => $user->id ?? null,
                'name' => $user->name ?? $user->email ?? null,
                'email' => $user->email ?? null,
                'role' => $user->role ?? null,
            ];
        }
        return null;
    }

    private function apiLogin(Request $request): Response
    {
        if ($request->method !== 'POST') {
            return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'POST']);
        }

        $address = RateLimiter::addressKey($request->ip);
        $bucket = 'lyn_admin_login:' . $address;
        if (!RateLimiter::attempt($bucket, 10, 60)) {
            $retry = RateLimiter::availableIn($bucket);
            return Response::json(
                ['ok' => false, 'error' => "Too many login attempts. Try again in {$retry}s."],
                429,
                ['Retry-After' => (string) $retry],
            );
        }

        $body = JsonBody::of($request);
        $identity = trim($body->text($body->has('email') ? 'email' : 'username'));
        $password = $body->text('password');
        if ($identity === '' || $password === '') {
            return Response::json(['ok' => false, 'error' => 'Email/username and password are required.'], 422);
        }
        // Per account too: the address limit alone lets many addresses guess one password between them. An address
        // that has signed in to the account isn't held up by the others, so they can't lock its owner out
        $account = hash('sha256', strtolower($identity));
        $accountBucket = 'lyn_admin_login_account:' . $account;
        $knownBucket = 'lyn_admin_login_known:' . $account . ':' . $address;
        if (!RateLimiter::tooManyAttempts($knownBucket, 1) && !RateLimiter::attempt($accountBucket, self::ACCOUNT_ATTEMPTS, self::ACCOUNT_WINDOW)) {
            $retry = RateLimiter::availableIn($accountBucket);
            return Response::json(
                ['ok' => false, 'error' => "Too many login attempts. Try again in {$retry}s."],
                429,
                ['Retry-After' => (string) $retry],
            );
        }

        $this->project->boot();
        $user = null;
        if ($this->authenticate === null && !self::hasEnvCredentials()) {
            try {
                self::hasUsersTable();
            } catch (Throwable $e) {
                return $this->accountsUnreachable($e, true);
            }
        }

        // 1. Custom authenticate callback
        if ($this->authenticate !== null) {
            $res = ($this->authenticate)($identity, $password, $request);
            if ($res === true) {
                $user = ['id' => $identity, 'name' => $identity, 'email' => $identity, 'role' => 'admin'];
            } elseif (is_array($res)) {
                $user = $this->normalizeUser($res);
                if (isset($res[Auth::idColumn()])) {
                    Auth::login($res);
                }
            }
        } elseif (self::hasEnvCredentials()) {
            // 2. Environment credentials (LYN_ADMIN_USER/EMAIL + LYN_ADMIN_PASSWORD or LYN_ADMIN_PASSWORD_HASH)
            $envUser = self::envStr('LYN_ADMIN_EMAIL') ?? self::envStr('LYN_ADMIN_USER') ?? 'admin';
            $envHash = self::envStr('LYN_ADMIN_PASSWORD_HASH');
            $envPass = self::envStr('LYN_ADMIN_PASSWORD');
            $userOk = hash_equals(strtolower($envUser), strtolower($identity));
            $passOk = false;
            if ($envHash !== null) {
                $passOk = password_verify($password, $envHash);
            } elseif ($envPass !== null) {
                $passOk = hash_equals($envPass, $password);
            }
            if ($userOk && $passOk) {
                $user = ['id' => 'env-admin', 'name' => $envUser, 'email' => $envUser, 'role' => 'admin'];
            }
        } elseif ($this->hasDbUsersTable()) {
            // 3. Database users table configured via Lyn\Auth
            $table = Auth::tableName();
            $pwCol = Auth::passwordColumn();
            $cols = array_map(static fn (array $c): string => strtolower((string) ($c['name'] ?? '')), Schema::columns($table));
            $row = null;
            if (in_array('email', $cols, true)) {
                $row = Db::table($table)->where('email', strtolower($identity))->first();
                if ($row === null && $identity !== strtolower($identity)) {
                    $row = Db::table($table)->where('email', $identity)->first();
                }
            }
            if ($row === null && in_array('username', $cols, true)) {
                $row = Db::table($table)->where('username', $identity)->first();
            }
            if ($row === null || !isset($row[$pwCol]) || !is_string($row[$pwCol])) {
                self::$dummyHash ??= Auth::hash(bin2hex(random_bytes(16)));
                password_verify($password, self::$dummyHash);
            } elseif (Auth::verify($password, $row[$pwCol])) {
                Auth::login($row);
                $user = $this->normalizeUser($row);
            }
        } else {
            return Response::json([
                'ok' => false,
                'error' => 'No authentication backend configured. Connect a DB with a users table, set LYN_ADMIN_PASSWORD, or pass authenticate: to $app->admin().',
            ], 400);
        }

        if ($user === null) {
            return Response::json(['ok' => false, 'error' => 'Invalid email/username or password.'], 401);
        }

        Auth::clearCache();
        if ($this->needsAdministrator() && !self::isAdministrator($row ?? null)) {
            Auth::logout();
            Session::forget(self::SESSION_KEY);
            return Response::json(['ok' => false, 'error' => "This account isn't an administrator's (a `role` of "
                . implode(', ', self::ADMIN_ROLES) . "). To let others in, pass ability: to \$app->admin()."], 403);
        }
        if ($this->ability !== null && !Auth::can($this->ability)) {
            Auth::logout();
            Session::forget(self::SESSION_KEY);
            return Response::json(['ok' => false, 'error' => "Account does not have the required '{$this->ability}' permission."], 403);
        }

        Session::regenerate();
        Session::put(self::SESSION_KEY, $user);
        $mark = $this->authenticate === null ? $this->currentMark($user) : null;
        if ($mark !== null) {
            Session::put(self::MARK_KEY, $mark);
        } else {
            Session::forget(self::MARK_KEY);
        }
        // (the address's count stays: signing in to an account of your own must not buy more guesses at another)
        RateLimiter::clear($accountBucket);
        RateLimiter::hit($knownBucket, self::KNOWN_ADDRESS_SECONDS);

        return Response::json(['ok' => true, 'user' => $user]);
    }

    private function apiLogout(Request $request): Response
    {
        if ($request->method !== 'POST') {
            return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'POST']);
        }
        $this->project->boot();
        Session::forget(self::SESSION_KEY);
        Auth::logout();
        Auth::clearCache();
        return Response::json(['ok' => true]);
    }

    private function apiDevLogin(Request $request, ?string $rawPeer): Response
    {
        if ($request->method !== 'POST') {
            return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'POST']);
        }
        if (!$this->isLocalDevQuickLoginAllowed($request, $rawPeer)) {
            return Response::json(['ok' => false, 'error' => 'Quick admin picker is only available on localhost in development'], 403);
        }
        $targetId = (string) JsonBody::of($request)->id();
        if ($targetId === '') {
            return Response::json(['ok' => false, 'error' => 'Specify an admin account id'], 422);
        }

        $this->project->boot();
        $accounts = $this->devAdminAccounts($request, $rawPeer);
        $picked = null;
        foreach ($accounts as $acc) {
            if ((string) ($acc['id'] ?? '') === $targetId) {
                $picked = $acc;
                break;
            }
        }
        if ($picked === null) {
            return Response::json(['ok' => false, 'error' => 'Admin account not found or does not have an admin role'], 403);
        }

        if (isset($picked[Auth::idColumn()])) {
            Auth::login($picked);
        }
        $user = $this->normalizeUser($picked);
        Auth::clearCache();
        Session::regenerate();
        Session::put(self::SESSION_KEY, $user);
        Session::put(self::MARK_KEY, self::QUICK_MARK . $this->currentMark($user));

        return Response::json(['ok' => true, 'user' => $user]);
    }

    /**
     * The quick sign-in asks for no password, so it is only for the developer at this computer: in development, when
     * nothing else decides who gets in, and for a request made here to a name of this computer. A name in allowedHosts
     * doesn't count: it may be a tunnel's.
     */
    private function isLocalDevQuickLoginAllowed(Request $request, ?string $rawPeer): bool
    {
        return $this->isDeveloper($request, $rawPeer) && self::asksForThisComputer($request);
    }

    /** The developer, but at a name such as myapp.test: the quick sign-in works for them at localhost. */
    private function isDeveloperAtAnotherName(Request $request, ?string $rawPeer): bool
    {
        return $this->isDeveloper($request, $rawPeer) && !self::asksForThisComputer($request) && $this->hasDbUsersTable();
    }

    private function isDeveloper(Request $request, ?string $rawPeer): bool
    {
        return $this->allowLoopbackDev && !$this->hasExplicitAccess() && !Env::isProduction()
            && LocalVisitor::isLocal($rawPeer ?? $request->ip, $request->headers);
    }

    /** Every browser and tunnel sends Host; a request without one is a local program's. */
    private static function asksForThisComputer(Request $request): bool
    {
        $host = trim((string) $request->header('host'), " \t");
        return $host === '' || LocalVisitor::isLocalHost($host);
    }

    /** Whether something besides being at this computer decides who gets in: a rule of the app, or LYN_ADMIN_PASSWORD(_HASH). */
    private function hasExplicitAccess(): bool
    {
        return $this->hasOwnAccessRule() || self::hasEnvCredentials();
    }

    /** The app chose who may come in: a guard, an ability or an authenticator. */
    private function hasOwnAccessRule(): bool
    {
        return $this->guard !== null || $this->ability !== null || $this->authenticate !== null;
    }

    /** Why a request that nothing else lets in isn't one from this computer, or null when it is. */
    private static function notLocalError(Request $request, ?string $rawPeer): ?Response
    {
        if (LocalVisitor::isLocal($rawPeer ?? $request->ip, $request->headers)) {
            return null;
        }
        return Response::json([
            'ok' => false,
            'error' => 'Lyn Admin is restricted to localhost in dev mode unless an ability, authenticator, or guard is configured'
                . LocalVisitor::reason($request->headers),
        ], 403);
    }

    private function inDevelopment(): bool
    {
        return !Env::isProduction()
            && ($this->allowLoopbackDev || ($this->development instanceof Closure ? ($this->development)() : $this->development) === true);
    }

    /**
     * Lists accounts with an admin role for one-click localhost development sign-in.
     * Always returns [] outside loopback dev mode or in production.
     *
     * @return list<array<string, mixed>>
     */
    private function devAdminAccounts(Request $request, ?string $rawPeer): array
    {
        if (!$this->isLocalDevQuickLoginAllowed($request, $rawPeer)) {
            return [];
        }
        try {
            $all = Auth::impersonatableAccounts(50);
        } catch (Throwable) {
            return [];
        }
        $admins = [];
        foreach ($all as $acc) {
            if (!is_array($acc)) {
                continue;
            }
            $role = strtolower(trim((string) ($acc['role'] ?? '')));
            if (!in_array($role, self::ADMIN_ROLES, true)) {
                continue;
            }
            unset($acc['password'], $acc['password_hash']);
            $admins[] = $acc;
        }
        return $admins;
    }

    private static function envStr(string $key): ?string
    {
        $v = Env::get($key);
        if (!is_string($v) || trim($v) === '') {
            $v = getenv($key);
        }
        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    private function requireAdminCall(Request $request): ?Response
    {
        if ($request->header(self::HEADER) !== '1') {
            return Response::json(['ok' => false, 'error' => 'Missing ' . self::HEADER . ' header'], 403);
        }
        $site = $request->header('sec-fetch-site');
        if ($site !== null && !in_array(strtolower($site), ['same-origin', 'none'], true)) {
            return Response::json(['ok' => false, 'error' => 'Cross-site requests to Lyn Admin are not allowed'], 403);
        }
        $origin = $request->header('origin');
        if ($origin !== null && $origin !== 'null') {
            $originHost = self::hostOf($origin);
            $host = strtolower((string) $request->header('host'));
            if ($originHost === null || $host === '' || $originHost !== self::normalizeHost($host, $origin)) {
                return Response::json(['ok' => false, 'error' => 'Cross-origin requests to Lyn Admin are not allowed'], 403);
            }
        }
        return null;
    }

    private function hostError(Request $request): ?Response
    {
        $allowed = $this->allowedHostNames();
        // With an access rule of its own, or a password on a server, the app may be reached by any name. While it is
        // developed a password doesn't change what the check is for: another site's page reaching this machine
        $local = !$this->hasOwnAccessRule() && (!self::hasEnvCredentials() || $this->inDevelopment());
        if (!$local && $allowed === []) {
            return null;
        }
        $raw = $request->header('host');
        if ($raw === null || trim($raw, " \t") === '') {
            return null;
        }
        $name = LocalVisitor::hostName($raw);
        if ($name !== null && in_array($name, $allowed, true)) {
            return null;
        }
        if ($local && $name !== null && ($name === 'localhost' || str_ends_with($name, '.localhost') || filter_var($name, FILTER_VALIDATE_IP) !== false)) {
            return null;
        }
        $shown = $name ?? trim($raw);
        return Response::json([
            'ok' => false,
            'error' => "Lyn Admin does not answer to Host '{$shown}'. Add " . self::HOSTS_ENV . "={$shown} or pass allowedHosts to \$app->admin().",
        ], 403);
    }

    /** @return list<string> */
    private function allowedHostNames(): array
    {
        $all = $this->allowedHosts;
        foreach ([Env::get(self::HOSTS_ENV), getenv(self::HOSTS_ENV)] as $list) {
            if (is_string($list) && trim($list) !== '') {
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

    private static function withSecurityHeaders(Response $response): Response
    {
        return new Response($response->status, $response->headers + [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "frame-ancestors 'none'",
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Referrer-Policy' => 'no-referrer',
        ], $response->body);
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

    private function sourceOf(string $fqn, ReflectionFunction $ref): string
    {
        $fns = $this->project->functions();
        if (isset($fns[$fqn])) {
            return $fns[$fqn]['path'] . ':' . $fns[$fqn]['line'];
        }
        return $this->relativeFile($ref->getFileName() ?: '', (int) $ref->getStartLine());
    }

    private function relativeFile(string $file, int $line): string
    {
        if ($file === '') {
            return '';
        }
        $shown = $this->project->display($file);
        return $line > 0 ? "{$shown}:{$line}" : $shown;
    }

    private static function isRequestParam(ReflectionParameter $param): bool
    {
        $t = $param->getType();
        if ($t instanceof ReflectionNamedType && !$t->isBuiltin()) {
            return is_a($t->getName(), Request::class, true);
        }
        return false;
    }

    private static function isUploadParam(ReflectionParameter $param): bool
    {
        $t = $param->getType();
        if ($t instanceof ReflectionNamedType && !$t->isBuiltin()) {
            return is_a($t->getName(), UploadedFile::class, true);
        }
        return false;
    }

    private static function paramTypeName(ReflectionParameter $param): string
    {
        $t = $param->getType();
        if ($t instanceof ReflectionNamedType) {
            return $t->getName();
        }
        if ($t instanceof ReflectionUnionType) {
            $names = [];
            foreach ($t->getTypes() as $sub) {
                if ($sub instanceof ReflectionNamedType && $sub->getName() !== 'null') {
                    $names[] = $sub->getName();
                }
            }
            return implode('|', $names) ?: 'mixed';
        }
        return 'mixed';
    }

    private static function inferInputType(string $name, string $phpType): string
    {
        if ($phpType === 'bool') {
            return 'checkbox';
        }
        if ($phpType === 'int' || $phpType === 'float') {
            return 'number';
        }
        if ($phpType === 'array') {
            return 'json';
        }
        $lower = strtolower($name);
        if (preg_match('/(password|passwd|secret|token)/', $lower) === 1) {
            return 'password';
        }
        if (str_contains($lower, 'email')) {
            return 'email';
        }
        if (preg_match('/(^date$|_date$|due_date|start_date|end_date)/', $lower) === 1) {
            return 'date';
        }
        if (preg_match('/(^url$|_url$|website|endpoint|webhook)/', $lower) === 1) {
            return 'url';
        }
        if (preg_match('/(body|content|description|notes|bio|message|reason|sql|json|payload|markdown|html)/', $lower) === 1) {
            return 'textarea';
        }
        return 'text';
    }

    private static function humanize(string $text): string
    {
        $clean = preg_replace('/([a-z])([A-Z])/', '$1 $2', $text) ?? $text;
        $clean = str_replace(['_', '-', '.'], ' ', $clean);
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? trim($clean);
        return ucwords(strtolower($clean));
    }

    private static function slugify(string $text): string
    {
        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $text) ?? '', '-'));
        return $slug !== '' ? $slug : 'general';
    }

    private static function docSummary(string|false $doc): string
    {
        if (!is_string($doc) || trim($doc) === '') {
            return '';
        }
        foreach (explode("\n", $doc) as $line) {
            $line = trim($line, " \t\r\n/*");
            if ($line === '' || str_starts_with($line, '@')) {
                continue;
            }
            return $line;
        }
        return '';
    }

    /**
     * A page of src/Dev/ui/ (the same files in every Lyn port) with its placeholders filled in, in one pass: see
     * docs/studio-api.md.
     *
     * @param array<string, string> $vars
     */
    private static function page(string $file, array $vars): string
    {
        return strtr((string) file_get_contents(dirname(__DIR__) . '/Dev/ui/' . $file), $vars);
    }

    /** @return array<string, string> the placeholders every admin page has */
    private function pageVars(): array
    {
        return [
            '__BASE_JSON__' => self::json($this->prefix),
            '__ADMIN_TITLE__' => htmlspecialchars($this->title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            '__ADMIN_PREFIX__' => htmlspecialchars($this->prefix, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ];
    }

    /** Data for a <script> of a page: safe inside HTML, and never empty, whatever bytes an account's name has */
    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private function renderHtml(): string
    {
        return self::page('admin.html', $this->pageVars());
    }

    private function renderLoginHtml(?Request $request = null, ?string $rawPeer = null): string
    {
        $studioUrl = $this->studioUrl instanceof Closure ? ($this->studioUrl)() : $this->studioUrl;
        $accounts = [];
        foreach ($request !== null ? $this->devAdminAccounts($request, $rawPeer) : [] as $acc) {
            $accounts[] = [
                'id' => (string) ($acc['id'] ?? ''),
                'name' => isset($acc['name']) ? (string) $acc['name'] : null,
                'email' => isset($acc['email']) ? (string) $acc['email'] : null,
                'role' => isset($acc['role']) ? (string) $acc['role'] : null,
            ];
        }
        $login = [
            'studioUrl' => is_string($studioUrl) && $studioUrl !== '' ? $studioUrl : null,
            'devAccounts' => $accounts,
        ] + ($request !== null && $this->isDeveloperAtAnotherName($request, $rawPeer) ? ['openAtLocalhost' => true] : []);
        return self::page('admin-login.html', $this->pageVars() + [
            '__LOGIN_JSON__' => self::json($login),
        ]);
    }

    private function renderForbiddenHtml(string $reason): string
    {
        return self::page('admin-forbidden.html', $this->pageVars() + [
            '__REASON__' => htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ]);
    }
}

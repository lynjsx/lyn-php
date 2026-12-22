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
use Lyn\Http\Attributes;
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

    /** The mark of a session made by the localhost quick sign-in, which no password backs */
    private const QUICK_MARK = 'quick';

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
            return self::withSecurityHeaders(match ($sub) {
                '/api/login' => $this->apiLogin($request),
                '/api/dev-login' => $this->apiDevLogin($request, $rawPeer),
                default => $this->apiLogout($request),
            });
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

        $groups = array_values($groupMap);
        usort($groups, static fn (array $a, array $b): int => [$a['order'], strtolower($a['name'])] <=> [$b['order'], strtolower($b['name'])]);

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
        try {
            return match ($action) {
                'schema' => $this->apiSchema($request),
                'invoke' => $this->apiInvoke($request),
                'rbac' => $this->apiRbacState($request),
                'rbac/permissions' => $this->apiRbacPermissions($request),
                'rbac/roles' => $this->apiRbacRoles($request),
                'rbac/groups' => $this->apiRbacGroups($request),
                'rbac/inspect' => $this->apiRbacInspect($request),
                default => Response::json(['ok' => false, 'error' => 'Unknown admin API endpoint'], 404),
            };
        } catch (InvalidArgumentException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Lyn\Runtime\RpcError $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], $e->status);
        } catch (Throwable $e) {
            $msg = ($this->allowLoopbackDev || ServerRegistry::isDebug()) ? $e->getMessage() : 'Internal Server Error';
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
        $dbAvailable = Db::hasConnection();
        if ($dbAvailable && !Permissions::hasTables()) {
            try {
                Permissions::ensureTables();
            } catch (Throwable) {
                // Read-only DB or unavailable schema
            }
        }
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
                throw new \Lyn\Runtime\RpcError("This needs the '{$permission}' permission, which your account doesn't have.", 403);
            }
        }
    }

    /**
     * @param list<int> $roleIds
     * @return list<string>
     */
    private static function rolePermissions(array $roleIds): array
    {
        $permissions = [];
        foreach (Permissions::listRoles() as $role) {
            if (in_array($role['id'], $roleIds, true)) {
                array_push($permissions, ...$role['permissions']);
            }
        }
        return $permissions;
    }

    private function apiRbacPermissions(Request $request): Response
    {
        $this->project->boot();
        if ($request->method === 'POST') {
            $body = $request->json();
            if (!is_array($body)) {
                return Response::json(['ok' => false, 'error' => 'JSON payload required'], 400);
            }
            $this->requireGrantable([(string) ($body['key'] ?? '')]);
            $saved = Permissions::saveCustomPermission(
                key: (string) ($body['key'] ?? ''),
                label: (string) ($body['label'] ?? ''),
                category: (string) ($body['category'] ?? ''),
                description: (string) ($body['description'] ?? ''),
            );
            return Response::json(['ok' => true, 'permission' => $saved]);
        }
        if ($request->method === 'DELETE') {
            $body = $request->json();
            $key = is_array($body) ? (string) ($body['key'] ?? '') : (string) ($request->query['key'] ?? '');
            $this->requireGrantable([$key]); // (it is taken away from every role that has it)
            $deleted = Permissions::deleteCustomPermission($key);
            return Response::json(['ok' => true, 'deleted' => $deleted]);
        }
        return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'POST, DELETE']);
    }

    private function apiRbacRoles(Request $request): Response
    {
        $this->project->boot();
        if ($request->method === 'POST') {
            $body = $request->json();
            if (!is_array($body)) {
                return Response::json(['ok' => false, 'error' => 'JSON payload required'], 400);
            }
            $id = isset($body['id']) && (int) $body['id'] > 0 ? (int) $body['id'] : null;
            $name = (string) ($body['name'] ?? '');
            $slug = isset($body['slug']) && is_string($body['slug']) ? $body['slug'] : null;
            $description = (string) ($body['description'] ?? '');
            $perms = is_array($body['permissions'] ?? null) ? array_values(array_map('strval', $body['permissions'])) : [];

            $this->requireGrantable([...$perms, ...($id !== null ? Permissions::getRole($id)['permissions'] ?? [] : [])]);
            $role = $id !== null
                ? Permissions::updateRole($id, $name, $description, $perms, $slug)
                : Permissions::createRole($name, $slug, $description, $perms);
            return Response::json(['ok' => true, 'role' => $role]);
        }
        if ($request->method === 'DELETE') {
            $body = $request->json();
            $id = is_array($body) ? (int) ($body['id'] ?? 0) : (int) ($request->query['id'] ?? 0);
            if ($id <= 0) {
                return Response::json(['ok' => false, 'error' => 'Role id is required'], 400);
            }
            $this->requireGrantable(Permissions::getRole($id)['permissions'] ?? []);
            return Response::json(['ok' => true, 'deleted' => Permissions::deleteRole($id)]);
        }
        return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'POST, DELETE']);
    }

    private function apiRbacGroups(Request $request): Response
    {
        $this->project->boot();
        if ($request->method === 'POST') {
            $body = $request->json();
            if (!is_array($body)) {
                return Response::json(['ok' => false, 'error' => 'JSON payload required'], 400);
            }
            $id = isset($body['id']) && (int) $body['id'] > 0 ? (int) $body['id'] : null;
            $name = (string) ($body['name'] ?? '');
            $slug = isset($body['slug']) && is_string($body['slug']) ? $body['slug'] : null;
            $description = (string) ($body['description'] ?? '');
            $roleIds = is_array($body['roleIds'] ?? null) ? array_values(array_map('intval', $body['roleIds'])) : [];
            $memberIds = is_array($body['memberIds'] ?? null) ? array_values(array_map('strval', $body['memberIds'])) : [];

            $this->requireGrantable([
                ...self::rolePermissions($roleIds),
                ...($id !== null ? Permissions::getUserGroup($id)['effectivePermissions'] ?? [] : []),
            ]);
            $group = $id !== null
                ? Permissions::updateUserGroup($id, $name, $description, $roleIds, $memberIds, $slug)
                : Permissions::createUserGroup($name, $slug, $description, $roleIds, $memberIds);
            return Response::json(['ok' => true, 'group' => $group]);
        }
        if ($request->method === 'DELETE') {
            $body = $request->json();
            $id = is_array($body) ? (int) ($body['id'] ?? 0) : (int) ($request->query['id'] ?? 0);
            if ($id <= 0) {
                return Response::json(['ok' => false, 'error' => 'User group id is required'], 400);
            }
            $this->requireGrantable(Permissions::getUserGroup($id)['effectivePermissions'] ?? []);
            return Response::json(['ok' => true, 'deleted' => Permissions::deleteUserGroup($id)]);
        }
        return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'POST, DELETE']);
    }

    private function apiRbacInspect(Request $request): Response
    {
        if ($request->method !== 'GET') {
            return Response::json(['ok' => false, 'error' => 'Method Not Allowed'], 405, ['Allow' => 'GET']);
        }
        $this->project->boot();
        $userId = trim((string) ($request->query['userId'] ?? ''));
        if ($userId === '') {
            return Response::json(['ok' => false, 'error' => 'Specify userId'], 400);
        }
        $uid = ctype_digit($userId) ? (int) $userId : $userId;
        $info = Permissions::inspectUser($uid);
        $checkKey = trim((string) ($request->query['check'] ?? ''));
        if ($checkKey !== '') {
            $info['check'] = [
                'key' => $checkKey,
                'allowed' => Permissions::allowed($checkKey, $info['user']),
            ];
        }
        // Only what the users list shows: the row may hold more than its password that is nobody's business here
        // (two-factor secrets, reset tokens)
        $info['user'] = array_intersect_key($info['user'], [Auth::idColumn() => 1, 'name' => 1, 'email' => 1, 'role' => 1]);
        return Response::json(['ok' => true] + $info);
    }

    /** @return list<array<string, mixed>> */
    private function rbacUsers(): array
    {
        $table = Auth::tableName();
        $idCol = Auth::idColumn();
        $pwCol = Auth::passwordColumn();
        if (!Db::hasConnection() || !Schema::hasTable($table)) {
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

        $permObjects = Permissions::discoverInProject($this->project);
        $rolesCount = Db::hasConnection() && Permissions::hasTables() ? count(Permissions::listRoles()) : 0;
        $userGroupsCount = Db::hasConnection() && Schema::hasTable(Permissions::TABLE_GROUPS) ? count(Permissions::listUserGroups()) : 0;

        return Response::json([
            'ok' => true,
            'title' => $this->title,
            'prefix' => $this->prefix,
            'framework' => 'lyn-php',
            'phpVersion' => PHP_VERSION,
            'rpcPath' => $this->rpcPath,
            'studioUrl' => $this->studioUrl instanceof Closure ? ($this->studioUrl)() : $this->studioUrl,
            'mode' => ($this->guard !== null || $this->ability !== null || $this->authenticate !== null || self::hasEnvCredentials()) ? 'guarded' : 'dev-loopback',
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
                'error' => $e->getMessage(),
                'errors' => $e->errors,
                'durationMs' => $ms,
            ], 422);
        } catch (RpcError $e) {
            $ms = round((hrtime(true) - $t0) / 1e6, 2);
            $body = ['ok' => false, 'status' => $e->status, 'error' => $e->getMessage(), 'durationMs' => $ms];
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
                    'error' => $mapped->getMessage(),
                    'data' => $mapped->data,
                    'durationMs' => $ms,
                ], $mapped->status);
            }
            ServerRegistry::report($e, $meta['fn']);
            $msg = ($this->allowLoopbackDev || ServerRegistry::isDebug())
                ? $e->getMessage()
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

        $needsLogin = $this->shouldRequireLogin();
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
        return $this->hasDbUsersTable();
    }

    /** Signing in with the users table alone, without an ability: any of the app's users would do, so ask for a role. */
    private function needsAdministrator(): bool
    {
        return $this->guard === null && $this->ability === null && $this->authenticate === null
            && !self::hasEnvCredentials() && $this->hasDbUsersTable();
    }

    private function hasAuthBackend(): bool
    {
        return $this->authenticate !== null || self::hasEnvCredentials() || $this->hasDbUsersTable();
    }

    private function hasDbUsersTable(): bool
    {
        try {
            return Db::hasConnection() && Schema::hasTable(Auth::tableName());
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

    /** @return array<string, mixed>|null */
    private function adminSessionUser(): ?array
    {
        $val = Session::get(self::SESSION_KEY);
        if (!is_array($val)) {
            return null;
        }
        $mark = Session::get(self::MARK_KEY);
        $valid = match (true) {
            $mark === self::QUICK_MARK => $this->quickSignIn,
            is_string($mark) => hash_equals($mark, $this->currentMark($val, $mark) ?? ''),
            // Without a mark: an authenticator's, or a quick sign-in from before those were marked (lyn-php 0.13.0
            // and older gave them to visitors of a tunnel too)
            default => $this->authenticate !== null,
        };
        if (!$valid) {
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

        $payload = $request->json();
        $identity = $payload['email'] ?? $payload['username'] ?? '';
        $identity = is_scalar($identity) ? trim((string) $identity) : '';
        $password = is_array($payload) ? (string) ($payload['password'] ?? '') : '';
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
        $payload = $request->json();
        $targetId = is_array($payload) && array_key_exists('id', $payload) ? (string) $payload['id'] : '';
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
        Session::put(self::MARK_KEY, self::QUICK_MARK);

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
        $host = trim((string) $request->header('host'));
        return $host === '' || LocalVisitor::isLocalHost($host);
    }

    /** Whether something besides being at this computer decides who gets in. */
    private function hasExplicitAccess(): bool
    {
        return $this->guard !== null || $this->ability !== null || $this->authenticate !== null || self::hasEnvCredentials();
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
        if ($this->hasExplicitAccess() && $allowed === []) {
            return null;
        }
        $raw = $request->header('host');
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $name = self::hostName($raw);
        if ($name !== null && in_array($name, $allowed, true)) {
            return null;
        }
        if ($name !== null && !$this->hasExplicitAccess()
            && ($name === 'localhost' || str_ends_with($name, '.localhost') || filter_var($name, FILTER_VALIDATE_IP) !== false)) {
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
            $name = is_string($host) && trim($host) !== '' ? self::hostName($host) : null;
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

    private static function hostName(string $host): ?string
    {
        $host = strtolower(trim($host));
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');
            return $end === false || $end === 1 ? null : substr($host, 1, $end - 1);
        }
        if (substr_count($host, ':') > 1) {
            return $host;
        }
        $colon = strrpos($host, ':');
        if ($colon !== false) {
            $host = substr($host, 0, $colon);
        }
        return $host === '' ? null : $host;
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

    private function renderHtml(): string
    {
        $baseJson = json_encode($this->prefix, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        $titleEsc = htmlspecialchars($this->title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>__ADMIN_TITLE__ — Application Admin Console</title>
<script>(()=>{try{const t=localStorage.getItem('lyn_studio_theme')||(matchMedia('(prefers-color-scheme:light)').matches?'light':'dark');document.documentElement.dataset.theme=t;}catch{}})();</script>
<style>
  :root{--bg:#262626;--panel:#303030;--panel2:#3a3a3a;--code-bg:#1c1c1c;--border:#444444;--border-hover:#5c6385;--th-bg:rgba(255,255,255,.04);--text:#e6e6e6;--muted:#a6a6a6;--group:#8c8c8c;--accent:#8892bf;--accent2:#4f5b93;--accent-text:#c8cff0;--accent-soft:rgba(136,146,191,.2);--accent-border:rgba(136,146,191,.45);--btn-text:#ffffff;--link:#99a7e0;--ok:#34d399;--ok-text:#6ee7b7;--warn:#f59e0b;--warn-text:#fcd34d;--err:#f43f5e;--err-text:#fda4af;--info-text:#93c5fd;--teal-text:#c8cff0;--h1-border:#4f5b93;--tb-bg:#4f5b93;--tb-border:#353d66;--tb-active:#353d66;--tb-text:#eef0fa;--tb-pill-bg:rgba(0,0,0,.22);--tb-pill-border:rgba(255,255,255,.22);--side-bg:#222222;--side-border:#383838;--side-text:#cccccc;--side-muted:#8f8f8f;--side-hover:#2e2e2e;--side-active:#3d4775;--side-active-text:#ffffff;--topbar-h:52px;color-scheme:dark}
  :root[data-theme="light"]{--bg:#f2f2f2;--panel:#ffffff;--panel2:#e6e8f2;--code-bg:#f7f7f7;--border:#cccccc;--border-hover:#8892bf;--th-bg:#eceef6;--text:#333333;--muted:#666666;--group:#999999;--accent:#4f5b93;--accent2:#8892bf;--accent-text:#364070;--accent-soft:rgba(79,91,147,.12);--accent-border:rgba(79,91,147,.35);--btn-text:#ffffff;--link:#336699;--ok:#059669;--ok-text:#047857;--warn:#d97706;--warn-text:#b45309;--err:#cc2244;--err-text:#b91c1c;--info-text:#336699;--teal-text:#4f5b93;--h1-border:#c4c9df;--tb-bg:#8892bf;--tb-border:#4f5b93;--tb-active:#4f5b93;--tb-text:#ffffff;--tb-pill-bg:rgba(53,61,102,.32);--tb-pill-border:rgba(255,255,255,.28);--side-bg:#333333;--side-border:#444444;--side-text:#d4d4d4;--side-muted:#999999;--side-hover:#404040;--side-active:#4f5b93;--side-active-text:#ffffff;color-scheme:light}
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--text);font:14px/1.55 "Fira Sans",ui-sans-serif,system-ui,-apple-system,sans-serif;min-height:100vh;display:flex;flex-direction:column;overflow-x:hidden}
  .ico{display:inline-block;vertical-align:middle;flex-shrink:0}
  .topbar{position:sticky;top:0;z-index:30;height:var(--topbar-h);background:var(--tb-bg);border-bottom:4px solid var(--tb-border);display:flex;align-items:stretch;justify-content:space-between;gap:8px;padding:0 14px;color:var(--tb-text);box-shadow:0 2px 6px rgba(0,0,0,.18)}
  .tb-left,.tb-center,.tb-right{display:flex;align-items:center;gap:6px;min-width:0}
  .tb-center{align-items:stretch;gap:0;overflow-x:auto;scrollbar-width:none;flex:1;justify-content:center}
  .tb-center::-webkit-scrollbar{display:none}
  .tb-right{flex-shrink:0}
  .tb-brand{display:flex;align-items:center;gap:7px;font-weight:700;font-size:15px;white-space:nowrap;padding-right:6px;color:#ffffff;letter-spacing:-.01em}
  .php-mark{display:inline-flex;align-items:center;justify-content:center;padding:2px 12px 4px;border-radius:999px;background:#4f5b93;border:2px solid rgba(255,255,255,.8);color:#ffffff;font:italic 800 20px/1.05 ui-sans-serif,system-ui,sans-serif;letter-spacing:-.02em;text-shadow:0 1px 2px rgba(0,0,0,.35)}
  .icon-btn{background:var(--tb-pill-bg);border:1px solid var(--tb-pill-border);color:#ffffff;width:28px;height:28px;padding:0;line-height:1;border-radius:3px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0}
  .icon-btn:hover{background:rgba(0,0,0,.34)}
  .top-nav{background:none;border:none;color:var(--tb-text);padding:0 12px;border-radius:0;cursor:pointer;font:500 13px/1 "Fira Sans",ui-sans-serif,system-ui;white-space:nowrap;display:inline-flex;align-items:center;gap:6px;opacity:.92;transition:background .12s,opacity .12s}
  .top-nav:hover{background:rgba(0,0,0,.14);opacity:1;color:#ffffff}
  .top-nav.active{background:var(--tb-active);color:#ffffff;opacity:1;box-shadow:inset 0 3px 5px rgba(0,0,0,.22)}
  .top-count{font:600 10px/1 ui-monospace,monospace;padding:2px 5px;border-radius:3px;background:rgba(0,0,0,.22);color:rgba(255,255,255,.88)}
  .pill{display:inline-flex;align-items:center;gap:5px;padding:4px 9px;border-radius:3px;font-size:12px;line-height:1;background:var(--panel2);border:1px solid var(--border);color:var(--text);white-space:nowrap;cursor:pointer;text-decoration:none}
  .pill:hover{border-color:var(--border-hover)}
  .topbar .pill{height:28px;padding:0 9px;line-height:1;background:var(--tb-pill-bg);border-color:var(--tb-pill-border);color:#ffffff;font-family:inherit}
  .topbar .pill:hover{background:rgba(0,0,0,.34);border-color:rgba(255,255,255,.45)}
  .shell{display:flex;flex:1;min-height:calc(100vh - var(--topbar-h));min-width:0}
  aside.sidebar{width:248px;background:var(--side-bg);color:var(--side-text);border-right:1px solid var(--side-border);padding:0;display:flex;flex-direction:column;flex-shrink:0;position:sticky;top:var(--topbar-h);height:calc(100vh - var(--topbar-h));overflow:hidden;transition:width .15s ease}
  body.sidebar-collapsed aside.sidebar{width:0;border-right:none}
  .side-main{flex:1 1 auto;min-height:0;overflow-y:auto;padding:14px 10px 10px;display:flex;flex-direction:column;gap:3px}
  .side-docs{flex:0 0 auto;max-height:46%;min-height:0;display:flex;flex-direction:column;border-top:1px solid var(--side-border);background:rgba(0,0,0,.14)}
  .side-docs-head{flex:0 0 auto;display:flex;align-items:center;justify-content:space-between;gap:6px;padding:9px 12px 7px;font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--side-muted);border-bottom:1px dotted rgba(255,255,255,.12);background:rgba(0,0,0,.18)}
  .side-docs-title{display:inline-flex;align-items:center;gap:6px}
  .side-docs-pill{background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.18);color:var(--side-text);font:600 10px/1 "Fira Sans",ui-sans-serif,system-ui;padding:3px 7px;border-radius:3px;cursor:pointer;text-transform:none;letter-spacing:0}
  .side-docs-pill:hover,.side-docs-pill.active{background:var(--side-active);border-color:var(--side-active);color:#ffffff}
  .side-docs-list{flex:1 1 auto;min-height:0;overflow-y:auto;padding:6px 10px 10px;display:flex;flex-direction:column;gap:2px}
  .side-docs-list .nav{padding:6px 10px;font-size:12.5px}
  .side-group{font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--side-muted);padding:12px 10px 4px;border-bottom:1px dotted rgba(255,255,255,.12);margin-bottom:4px}
  .side-group:first-child{padding-top:2px}
  .nav{background:none;border:none;color:var(--side-text);text-align:left;padding:7px 10px;border-radius:3px;cursor:pointer;font:500 13px/1.3 "Fira Sans",ui-sans-serif,system-ui;display:flex;justify-content:space-between;align-items:center;gap:8px;width:100%}
  .nav:hover{background:var(--side-hover);color:#ffffff}
  .nav.active{background:var(--side-active);color:var(--side-active-text)}
  .nav-label{display:inline-flex;align-items:center;gap:7px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}
  .nav-count{font:600 10px/1 ui-monospace,monospace;padding:2px 6px;border-radius:3px;background:rgba(255,255,255,.1);color:var(--side-text);flex-shrink:0;text-transform:uppercase}
  .nav.active .nav-count{background:rgba(255,255,255,.22);color:#ffffff}
  main{flex:1;padding:20px 24px;overflow-x:hidden;min-width:0;max-width:100%}
  h1{margin:0 0 18px;padding-bottom:8px;border-bottom:1px solid var(--h1-border);font-size:20px;font-weight:600;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
  .h1-title{display:inline-flex;align-items:center;gap:8px;flex-wrap:wrap}
  .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:14px;margin-bottom:18px}
  .group-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(310px,1fr));gap:14px;margin-bottom:20px}
  .stat{background:var(--panel);border:1px solid var(--border);border-top:3px solid var(--accent);border-radius:3px;padding:14px 16px}
  .stat .label{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
  .stat .val{font-size:24px;font-weight:700;margin-top:4px;word-break:break-word}
  .card{background:var(--panel);border:1px solid var(--border);border-radius:3px;margin-bottom:18px;overflow:hidden}
  .card.danger-card{border-left:3px solid var(--err)}
  .card-head{display:flex;justify-content:space-between;align-items:center;padding:10px 16px;border-bottom:1px solid var(--border);background:var(--th-bg);font-weight:600;font-size:12px;color:var(--muted);letter-spacing:.03em;gap:10px;flex-wrap:wrap}
  .card-title{color:var(--text);font-size:14px;font-weight:600;text-transform:none;letter-spacing:0;display:inline-flex;align-items:center;gap:8px;flex-wrap:wrap}
  .card-desc{padding:10px 16px 0;font-size:13px;color:var(--muted)}
  .tbl-wrap{overflow-x:auto}
  table{width:100%;border-collapse:collapse;font-size:13px}
  th,td{padding:9px 14px;border-bottom:1px solid var(--border);text-align:left;vertical-align:top}
  th{color:var(--muted);font-weight:600;font-size:12px;background:var(--th-bg);white-space:nowrap}
  th.sortable{cursor:pointer;user-select:none}
  th.sortable:hover{color:var(--text)}
  tr:last-child td{border-bottom:none}
  code,pre{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
  pre{margin:0;padding:14px;background:var(--code-bg);overflow:auto;max-height:360px;border-radius:3px;border:1px solid var(--border);white-space:pre-wrap;word-break:break-word}
  .badge{display:inline-flex;align-items:center;gap:4px;padding:2px 7px;border-radius:3px;font-size:11px;font-weight:600;font-family:ui-monospace,monospace}
  .b-get{background:rgba(16,185,129,.15);color:var(--ok-text)}
  .b-post{background:rgba(59,130,246,.16);color:var(--info-text)}
  .b-err{background:rgba(244,63,94,.18);color:var(--err-text)}
  .b-warn{background:rgba(245,158,11,.18);color:var(--warn-text)}
  .b-attr{background:var(--accent-soft);color:var(--teal-text)}
  .btn{background:var(--accent);color:var(--btn-text);border:none;padding:7px 13px;border-radius:3px;font:600 12px/1 "Fira Sans",ui-sans-serif,system-ui;cursor:pointer;display:inline-flex;align-items:center;gap:6px}
  .btn:hover{filter:brightness(1.08)}
  .btn:disabled{opacity:.55;cursor:not-allowed}
  .btn.sec{background:var(--panel2);border:1px solid var(--border);color:var(--text)}
  .btn.danger{background:var(--err);color:#fff}
  .btn.sm{padding:5px 9px;font-size:11px}
  .row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
  input:not([type="checkbox"]):not([type="file"]),textarea,select{background:var(--code-bg);border:1px solid var(--border);color:var(--text);border-radius:3px;padding:7px 10px;font:13px ui-monospace,monospace}
  input[type="file"]{font-size:12px;color:var(--text)}
  textarea{width:100%;min-height:74px;resize:vertical}
  .form-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-bottom:12px}
  .field{display:flex;flex-direction:column;gap:4px}
  .field.full{grid-column:1 / -1}
  .field label{font-size:12px;font-weight:600;color:var(--text);display:flex;align-items:center;gap:6px}
  .field label .req{color:var(--err-text)}
  .field .help{font-size:11px;color:var(--muted)}
  .field .ferr{font-size:11px;color:var(--err-text)}
  .field.inline-check{flex-direction:row;align-items:center;gap:8px;padding-top:18px}
  .filter-bar{display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;padding:12px 16px;border-bottom:1px solid var(--border);background:rgba(0,0,0,.06)}
  .filter-bar .field{min-width:150px;flex:1;max-width:260px}
  .pad{padding:16px}
  .muted{color:var(--muted)}
  .status-banner{padding:10px 14px;border-radius:3px;margin-bottom:12px;font-size:13px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
  .status-banner.ok{background:rgba(16,185,129,.12);border:1px solid rgba(16,185,129,.35);color:var(--ok-text)}
  .status-banner.err{background:rgba(244,63,94,.14);border:1px solid rgba(244,63,94,.4);color:var(--err-text)}
  .confirm-bar{padding:10px 14px;border-radius:3px;margin-top:10px;background:rgba(245,158,11,.14);border:1px solid rgba(245,158,11,.4);color:var(--warn-text);display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
  .csv-drop{border:2px dashed var(--border);border-radius:4px;padding:18px 16px;text-align:center;background:var(--code-bg);transition:border-color .15s,background .15s;margin-bottom:12px;cursor:pointer}
  .csv-drop:hover,.csv-drop.dragover{border-color:var(--accent);background:var(--accent-soft)}
  .csv-drop-title{display:inline-flex;align-items:center;gap:8px;font-weight:600;color:var(--text);font-size:13px}
  .csv-drop-sub{font-size:12px;color:var(--muted);margin-top:4px}
  .csv-preview{border:1px solid var(--border);border-radius:3px;margin-bottom:12px;overflow:hidden}
  .csv-preview-head{padding:7px 12px;background:var(--th-bg);border-bottom:1px solid var(--border);font-size:12px;color:var(--muted);display:flex;justify-content:space-between;align-items:center}
  .bar-chart{display:flex;flex-direction:column;gap:10px}
  .bar-row{display:grid;grid-template-columns:160px 1fr 76px;gap:10px;align-items:center;font-size:13px}
  .bar-track{height:14px;background:var(--code-bg);border:1px solid var(--border);border-radius:3px;overflow:hidden}
  .bar-fill{height:100%;background:var(--accent);transition:width .2s ease}
  .bar-val{text-align:right;font-family:ui-monospace,monospace;font-size:12px;color:var(--muted)}
  .icon-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(136px,1fr));gap:8px}
  .icon-tile{display:flex;align-items:center;gap:8px;padding:8px 10px;background:var(--code-bg);border:1px solid var(--border);border-radius:3px;font:12px ui-monospace,SFMono-Regular,Menlo,monospace;color:var(--text);cursor:pointer;text-align:left;transition:border-color .15s,background .15s}
  .icon-tile:hover{border-color:var(--accent);background:var(--accent-soft)}
  .icon-tile.copied{border-color:var(--ok);color:var(--ok-text)}
  .code-wrap{position:relative;margin-top:8px}
  .copy-btn{position:absolute;top:8px;right:8px}
  .doc-flow{display:flex;align-items:stretch;gap:8px;flex-wrap:wrap;margin:10px 0 14px}
  .doc-step{flex:1;min-width:155px;background:var(--code-bg);border:1px solid var(--border);border-top:2px solid var(--accent);border-radius:3px;padding:10px 12px}
  .doc-step-title{font-weight:700;font-size:12px;color:var(--text);margin-bottom:4px;display:flex;align-items:center;gap:6px}
  .doc-step-body{font-size:12px;color:var(--muted);line-height:1.45}
  .doc-arrow{display:flex;align-items:center;color:var(--muted)}
  .doc-callout{padding:11px 14px;border-radius:3px;border:1px solid var(--border);border-left:3px solid var(--accent);background:var(--code-bg);font-size:13px;margin:12px 0;color:var(--text)}
  .doc-callout.warn{border-left-color:var(--warn);background:rgba(245,158,11,.08)}
  .doc-callout.ok{border-left-color:var(--ok);background:rgba(16,185,129,.08)}
  .doc-sub{margin:16px 0 6px;font-size:14px;font-weight:700;color:var(--text);display:flex;align-items:center;gap:7px}
  .doc-sub:first-child{margin-top:0}
  .doc-pager{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:16px;padding-top:14px;border-top:1px solid var(--border);flex-wrap:wrap}
  .doc-grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:14px}
  .badge-list{display:flex;flex-wrap:wrap;gap:6px;margin-top:6px}
  .role-pills{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}
  .role-pill{display:inline-flex;align-items:center;gap:7px;padding:7px 12px;border-radius:3px;border:1px solid var(--border);background:var(--panel2);color:var(--text);cursor:pointer;font:600 12px/1 "Fira Sans",ui-sans-serif,system-ui}
  .role-pill:hover{border-color:var(--accent)}
  .role-pill.active{background:var(--accent);border-color:var(--accent);color:#ffffff}
  .perm-cat{border:1px solid var(--border);border-radius:3px;margin-bottom:12px;overflow:hidden}
  .perm-cat-head{display:flex;justify-content:space-between;align-items:center;padding:8px 12px;background:var(--th-bg);border-bottom:1px solid var(--border);font-size:12px;font-weight:700;color:var(--text);gap:8px;flex-wrap:wrap}
  .perm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(255px,1fr));gap:8px;padding:10px 12px}
  .perm-check{display:flex;align-items:flex-start;gap:8px;padding:8px 10px;border:1px solid var(--border);border-radius:3px;background:var(--code-bg);cursor:pointer;transition:border-color .12s,background .12s}
  .perm-check:hover{border-color:var(--border-hover)}
  .perm-check.checked{border-color:var(--accent);background:var(--accent-soft)}
  .perm-check input{margin-top:2px;flex-shrink:0}
  .perm-meta{display:flex;flex-direction:column;gap:3px;min-width:0}
  .perm-key{font:600 12px/1.2 ui-monospace,SFMono-Regular,Menlo,monospace;color:var(--text);word-break:break-all}
  .perm-lbl{font-size:12px;color:var(--muted)}
  .perm-srcs{display:flex;flex-wrap:wrap;gap:4px;margin-top:2px}
  .tbl-tools{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 16px;border-bottom:1px solid var(--border)}
  .pager{display:flex;justify-content:space-between;align-items:center;padding:10px 16px;border-top:1px solid var(--border);font-size:12px;color:var(--muted);gap:10px;flex-wrap:wrap}
  a{color:var(--link);text-decoration:none}
  a:hover{text-decoration:underline}
  /* Menus: the Sections menu replaces the tabs when the bar is narrow; the ⋯ menu holds the less used actions */
  .tb-drop{position:relative;display:flex;align-items:center}
  .tb-menu{position:absolute;top:calc(100% + 8px);right:0;min-width:220px;max-height:calc(100vh - var(--topbar-h) - 20px);overflow-y:auto;background:var(--panel);color:var(--text);border:1px solid var(--border);border-radius:4px;box-shadow:0 8px 24px rgba(0,0,0,.3);padding:5px;z-index:40;display:flex;flex-direction:column;gap:1px}
  .tb-menu[hidden]{display:none}
  .tb-sections .tb-menu{left:0;right:auto}
  .menu-item{display:flex;align-items:center;gap:9px;width:100%;background:none;border:none;color:var(--text);padding:8px 10px;border-radius:3px;font:500 13px/1.2 "Fira Sans",ui-sans-serif,system-ui;text-align:left;text-decoration:none;cursor:pointer;white-space:nowrap}
  .menu-item:hover,.menu-item:focus-visible{background:var(--accent-soft);outline:none}
  .menu-item.active{background:var(--side-active);color:var(--side-active-text)}
  .menu-item .menu-note,.menu-item .top-count{margin-left:auto;color:var(--muted);font-size:12px}
  .menu-item.active .menu-note,.menu-item.active .top-count{color:inherit}
  .menu-sep{height:1px;background:var(--border);margin:4px 2px}
  .tb-sections{display:none}
  #tb-section-btn{max-width:190px;overflow:hidden;text-overflow:ellipsis}
  #tb-user{max-width:170px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  @media (max-width: 960px){.tb-center{display:none}.tb-sections{display:flex}.bar-row{grid-template-columns:110px 1fr 64px}}
  @media (max-width: 560px){#tb-title{display:none}#tb-user{max-width:90px}.topbar{padding:0 8px}}
</style>
</head>
<body>
<header class="topbar">
  <div class="tb-left">
    <button class="icon-btn" id="toggle-sidebar" title="Toggle sidebar" aria-label="Toggle sidebar">
      <svg class="ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
    </button>
    <div class="tb-brand"><span class="php-mark">lyn</span> <span id="tb-title">__ADMIN_TITLE__</span></div>
    <div class="tb-drop tb-sections">
      <button class="pill" id="tb-section-btn" aria-haspopup="menu" aria-expanded="false" aria-controls="tb-section-menu" title="Sections">Overview ▾</button>
      <div class="tb-menu" id="tb-section-menu" role="menu" hidden></div>
    </div>
  </div>
  <nav class="tb-center" id="top-tabs" aria-label="Admin groups"></nav>
  <div class="tb-right">
    <span class="pill" id="tb-user" title="Active admin session">Local Dev</span>
    <button class="pill" id="btn-logout" style="display:none" title="Sign out of Admin Console">
      <svg class="ico" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
      <span>Sign Out</span>
    </button>
    <a class="pill" id="btn-login-link" href="__ADMIN_PREFIX__/login" style="display:none" title="Sign in">
      <svg class="ico" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
      <span>Sign In</span>
    </a>
    <button class="icon-btn" id="btn-refresh" title="Refresh active view" aria-label="Refresh">
      <svg class="ico" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
    </button>
    <div class="tb-drop">
      <button class="icon-btn" id="tb-more-btn" aria-haspopup="menu" aria-expanded="false" aria-controls="tb-more-menu" title="More" aria-label="More">⋯</button>
      <div class="tb-menu" id="tb-more-menu" role="menu" hidden>
        <button class="menu-item" role="menuitem" id="tb-count-item" onclick="switchTab('overview', null)" title="Discovered admin items"><span>Overview</span><span class="menu-note" id="tb-count">—</span></button>
        <button class="menu-item" role="menuitem" id="btn-docs" onclick="switchTab('docs', 'quickstart')" title="Admin Console Documentation"><svg class="ico" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg><span>Docs</span></button>
        <button class="menu-item" role="menuitem" id="toggle-theme" title="Switch theme" aria-label="Switch theme"></button>
        <div class="menu-sep"></div>
        <a class="menu-item" role="menuitem" id="tb-studio" href="/_lyn/studio" style="display:none"><span>Lyn Studio</span><span class="menu-note"><svg class="ico" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg></span></a>
        <a class="menu-item" role="menuitem" href="/"><span>Open the app</span><span class="menu-note"><svg class="ico" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg></span></a>
      </div>
    </div>
  </div>
</header>
<div class="shell">
  <aside class="sidebar" id="sidebar" aria-label="Admin menu"></aside>
  <main id="admin-main"><div class="card"><div class="pad muted">Loading admin console...</div></div></main>
</div>
<script>
const BASE = __BASE_JSON__;
const API = BASE + '/api/';
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const jsArg = s => esc(JSON.stringify(String(s ?? '')));
const humanize = s => String(s ?? '').replace(/([a-z])([A-Z])/g, '$1 $2').replace(/[_-]+/g, ' ').replace(/\b\w/g, c => c.toUpperCase());

const ICONS = {
  dashboard: '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
  users: '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
  tasks: '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
  settings: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33h.01a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51h.01a1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82v.01a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
  table: '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="3" y1="15" x2="21" y2="15"/><line x1="9" y1="9" x2="9" y2="21"/>',
  stats: '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
  chart: '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
  form: '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.12 2.12 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>',
  action: '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>',
  log: '<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/>',
  detail: '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
  import: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
  upload: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
  download: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
  sun: '<circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/>',
  moon: '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>',
  refresh: '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>',
  check: '<polyline points="20 6 9 17 4 12"/>',
  alert: '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
  'arrow-left': '<line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/>',
  'arrow-right': '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
  'chevron-up': '<polyline points="18 15 12 9 6 15"/>',
  'chevron-down': '<polyline points="6 9 12 15 18 9"/>',
  shield: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
  database: '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>',
  mail: '<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/>',
  key: '<path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/>',
  layers: '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
  folder: '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>',
  terminal: '<polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/>',
  spreadsheet: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="16" y2="17"/>',
  book: '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
  copy: '<rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
  custom: '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>'
};

function svgIcon(name, size = 14) {
  const key = String(name || '').trim().toLowerCase();
  const paths = ICONS[key] || ICONS.layers;
  return `<svg class="ico" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg>`;
}

function groupIcon(g, size = 14) {
  if (g.icon && ICONS[String(g.icon).toLowerCase()]) return svgIcon(g.icon, size);
  const low = String(g.name || '').toLowerCase();
  if (low.includes('dash') || low.includes('over')) return svgIcon('dashboard', size);
  if (low.includes('user') || low.includes('team') || low.includes('member')) return svgIcon('users', size);
  if (low.includes('task') || low.includes('audit') || low.includes('order')) return svgIcon('tasks', size);
  if (low.includes('op') || low.includes('maint') || low.includes('sys') || low.includes('set')) return svgIcon('settings', size);
  if (low.includes('mail') || low.includes('notif')) return svgIcon('mail', size);
  if (low.includes('db') || low.includes('data')) return svgIcon('database', size);
  return svgIcon('folder', size);
}

function itemIcon(it, size = 14) {
  if (it.icon && ICONS[String(it.icon).toLowerCase()]) return svgIcon(it.icon, size);
  return svgIcon(it.type || 'layers', size);
}

async function adminApi(path, opts = {}) {
  const res = await fetch(API + path, {
    ...opts,
    headers: { 'X-Lyn-Admin': '1', ...(opts.body ? {'Content-Type': 'application/json'} : {}), ...(opts.headers || {}) }
  });
  const text = await res.text();
  let data = null;
  try { data = JSON.parse(text); } catch { data = { error: text }; }
  return { status: res.status, ok: res.ok, data };
}

let schema = null;
let activeTab = 'overview';
let activeSub = null;
let overviewQuery = '';
let docsQuery = '';
const groupDocsOpen = {};
const itemState = {};
let rbacData = null;
let rbacLoading = false;
let rbacFlash = null;
let rbacSelectedRoleId = null;
let rbacDraftRoleId = null;
let rbacDraftPerms = new Set();
let rbacPermQuery = '';
let rbacConfirmDelete = null;
let rbacInspectUserId = '';
let rbacInspectCheck = '';
let rbacInspectResult = null;

function stOf(id) {
  if (!itemState[id]) {
    itemState[id] = {
      loading: false, status: null, ok: null, durationMs: null,
      result: undefined, error: null, fieldErrors: {}, rawOpen: false,
      sortCol: null, sortDir: 'asc', search: '', page: 1, perPage: 25,
      confirmPending: false,
      csvMode: 'file', csvFile: null, csvFileName: '', csvText: '', csvPreview: null
    };
  }
  return itemState[id];
}

function syncThemeBtn() {
  const isLight = document.documentElement.dataset.theme === 'light';
  const btn = document.getElementById('toggle-theme');
  if (!btn) return;
  btn.innerHTML = svgIcon(isLight ? 'moon' : 'sun', 14) + `<span>${isLight ? 'Dark theme' : 'Light theme'}</span>`;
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
document.getElementById('btn-refresh').onclick = () => refreshActive();
document.getElementById('btn-logout').onclick = async () => {
  await adminApi('logout', { method: 'POST' });
  window.location.href = BASE;
};

function typeBadgeClass(t) {
  if (t === 'stats' || t === 'chart') return 'b-get';
  if (t === 'table' || t === 'log' || t === 'detail') return 'b-post';
  if (t === 'action' || t === 'import') return 'b-warn';
  if (t === 'form') return 'b-attr';
  return 'b-attr';
}

function shortType(t) {
  return ({table:'TBL',stats:'KPI',form:'FRM',action:'ACT',log:'LOG',detail:'DTL',chart:'CHT',import:'CSV',custom:'CST'})[t] || t.slice(0,3).toUpperCase();
}

function transportBadge(it) {
  if (it.kind === 'endpoint') {
    const cls = it.method === 'GET' ? 'b-get' : (it.method === 'DELETE' ? 'b-err' : 'b-post');
    return `<span class="badge ${cls}">${esc(it.method)}</span> <code>${esc(it.path)}</code>`;
  }
  if (it.kind === 'rpc') {
    return `<span class="badge b-attr">RPC</span> <code>${esc(it.fn)}()</code>`;
  }
  return `<span class="badge b-warn">ADMIN RPC</span> <code>${esc(it.fn)}()</code>`;
}

function renderTopTabs() {
  const nav = document.getElementById('top-tabs');
  const groups = schema.groups || [];
  let html = `<button class="top-nav ${activeTab === 'overview' ? 'active' : ''}" data-tab="overview" onclick="switchTab('overview', null)">${svgIcon('layers', 14)}<span>Overview</span></button>`;
  for (const g of groups) {
    html += `<button class="top-nav ${activeTab === g.slug ? 'active' : ''}" data-tab="${esc(g.slug)}" onclick="switchTab(${jsArg(g.slug)}, null)">${groupIcon(g, 14)}<span>${esc(g.name)}</span><span class="top-count">${g.count}</span></button>`;
  }
  const rbacSum = schema.rbacSummary || { roles: 0, permissions: 0, groups: 0 };
  html += `<button class="top-nav ${activeTab === 'rbac' ? 'active' : ''}" data-tab="rbac" onclick="switchTab('rbac', 'roles')">${svgIcon('shield', 14)}<span>Access Control</span><span class="top-count">${rbacSum.roles}</span></button>`;
  html += `<button class="top-nav ${activeTab === 'docs' ? 'active' : ''}" data-tab="docs" onclick="switchTab('docs', 'quickstart')">${svgIcon('book', 14)}<span>Docs</span></button>`;
  nav.innerHTML = html;
  // The Sections menu lists the same tabs, standing in for the bar when it is too narrow
  const menu = document.getElementById('tb-section-menu');
  menu.innerHTML = html.replace(/class="top-nav /g, 'role="menuitem" class="menu-item ');
  const current = nav.querySelector('.top-nav.active span');
  document.getElementById('tb-section-btn').textContent = (current ? current.textContent : 'Sections') + ' ▾';

  document.getElementById('tb-title').textContent = schema.title || 'Lyn Admin';
  document.getElementById('tb-count').textContent = `${schema.counts.total} item${schema.counts.total === 1 ? '' : 's'} · ${schema.counts.groups} tab${schema.counts.groups === 1 ? '' : 's'}`;
  const docsBtn = document.getElementById('btn-docs');
  if (docsBtn) docsBtn.classList.toggle('active', activeTab === 'docs');
  const u = schema.user;
  document.getElementById('tb-user').textContent = u ? ((u.name || u.email || ('#' + u.id)) + (u.role ? ` (${u.role})` : '')) : (schema.mode === 'dev-loopback' ? 'Local Dev' : 'Admin');
  document.getElementById('btn-logout').style.display = schema.loggedIn ? 'inline-flex' : 'none';
  document.getElementById('btn-login-link').style.display = (!schema.loggedIn && schema.loginAvailable) ? 'inline-flex' : 'none';
  const studioEl = document.getElementById('tb-studio');
  if (schema.studioUrl) {
    studioEl.href = schema.studioUrl;
    studioEl.style.display = 'flex';
  } else {
    studioEl.style.display = 'none';
  }
}

function syncHash() {
  try {
    const h = activeSub ? `#${encodeURIComponent(activeTab)}/${encodeURIComponent(activeSub)}` : `#${encodeURIComponent(activeTab)}`;
    if (location.hash !== h) history.replaceState(null, '', h);
  } catch {}
}

function switchTab(tab, sub = null) {
  activeTab = tab;
  activeSub = sub;
  closeMenus();
  syncHash();
  renderTopTabs();
  renderCurrentView();
}
window.switchTab = switchTab;

function openItem(id) {
  const it = (schema.items || []).find(x => x.id === id);
  if (!it) return;
  switchTab(it.groupSlug, 'item:' + it.id);
}
window.openItem = openItem;

function renderCurrentView() {
  if (activeTab === 'overview') {
    renderOverview();
  } else if (activeTab === 'rbac') {
    renderRbac(activeSub || 'roles');
  } else if (activeTab === 'docs') {
    renderDocs(activeSub || 'quickstart');
  } else {
    renderGroup(activeTab);
  }
}

async function refreshActive() {
  if (activeTab === 'overview' || activeTab === 'docs') {
    await boot(false);
    return;
  }
  if (activeTab === 'rbac') {
    await loadRbac(true);
    return;
  }
  const items = visibleGroupItems(activeTab);
  for (const it of items) {
    if (it.autoLoad || stOf(it.id).result !== undefined) {
      executeItem(it.id, true);
    }
  }
}

function renderOverview() {
  const items = schema.items || [];
  const groups = schema.groups || [];
  const byType = schema.counts.byType || {};
  const typeKeys = Object.keys(byType).sort();
  const filterType = activeSub && activeSub.startsWith('type:') ? activeSub.slice(5) : null;

  let side = `
    <div class="side-group">Overview</div>
    <button class="nav ${!filterType ? 'active' : ''}" onclick="switchTab('overview', null)"><span class="nav-label">${svgIcon('layers', 14)}<span>All Groups &amp; Items</span></span><span class="nav-count">${items.length}</span></button>
  `;
  if (groups.length) {
    side += `<div class="side-group">Group Tabs</div>`;
    for (const g of groups) {
      side += `<button class="nav" onclick="switchTab(${jsArg(g.slug)}, null)"><span class="nav-label">${groupIcon(g, 14)}<span>${esc(g.name)}</span></span><span class="nav-count">${g.count}</span></button>`;
    }
  }
  if (typeKeys.length) {
    side += `<div class="side-group">Filter by Type</div>`;
    for (const t of typeKeys) {
      side += `<button class="nav ${filterType === t ? 'active' : ''}" onclick="switchTab('overview', ${jsArg('type:' + t)})"><span class="nav-label">${svgIcon(t, 14)}<span>${esc(humanize(t))}</span></span><span class="nav-count">${byType[t]}</span></button>`;
    }
  }
  renderSidebar(side, null, null);

  if (!items.length) {
    document.getElementById('admin-main').innerHTML = `
      <h1>
        <span class="h1-title">${svgIcon('layers', 18)}<span>${esc(schema.title)}</span> <span class="badge b-attr">0 discovered</span></span>
        <button class="btn sec" onclick="switchTab('docs', 'quickstart')">${svgIcon('book', 13)}<span>Open Admin Docs</span></button>
      </h1>
      <div class="card">
        <div class="card-head"><span>Quickstart — Annotate Endpoints &amp; RPCs with #[Admin]</span></div>
        <div class="pad">
          <p class="muted" style="margin-top:0">No admin endpoints or RPCs were discovered yet. Add <code>#[Admin(...)]</code> to any <code>#[Route]</code> endpoint, RPC server function, or plain <code>.lyn</code> function (or create routes under <code>/api/admin/*</code>):</p>
          ${docCodeBlock(`<?php
use Lyn\\Admin;
use Lyn\\Auth;
use Lyn\\Http\\UploadedFile;
use Lyn\\Route;

#[Admin(group: 'Users', type: Admin::TABLE, title: 'All Users')]
#[Route('/api/admin/users')]
function list_admin_users(string $search = ''): array { ... }

#[Admin(group: 'Users', type: Admin::IMPORT, title: 'Import Users CSV', columns: ['name', 'email', 'role'])]
#[Route('/api/admin/users/import', method: 'POST')]
function import_admin_users(UploadedFile $file, bool $dryRun = false): array { ... }`)}
        </div>
      </div>`;
    return;
  }

  const q = overviewQuery.trim().toLowerCase();
  const filtered = items.filter(it => {
    if (filterType && it.type !== filterType) return false;
    if (!q) return true;
    return [it.title, it.description, it.group, it.type, it.fn, it.path || ''].join(' ').toLowerCase().includes(q);
  });

  const groupCards = !filterType && !q ? `<div class="group-grid">${groups.map(g => {
    const gItems = items.filter(x => x.groupSlug === g.slug);
    const preview = gItems.slice(0, 4).map(it => `
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:4px 0;border-bottom:1px dotted var(--border)">
        <a href="javascript:void(0)" onclick="openItem(${jsArg(it.id)})" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(it.title)}</a>
        <span class="badge ${typeBadgeClass(it.type)}">${esc(it.type)}</span>
      </div>`).join('');
    return `<div class="card" style="margin-bottom:0;display:flex;flex-direction:column">
      <div class="card-head">
        <span class="card-title">${groupIcon(g, 15)}<span>${esc(g.name)}</span></span>
        <span class="badge b-attr">${g.count} item${g.count === 1 ? '' : 's'}</span>
      </div>
      <div class="pad" style="flex:1;display:flex;flex-direction:column;gap:8px">
        ${g.description ? `<div class="muted" style="font-size:12px">${esc(g.description)}</div>` : ''}
        <div>${preview}${gItems.length > 4 ? `<div class="muted" style="font-size:11px;padding-top:5px">+ ${gItems.length - 4} more</div>` : ''}</div>
        <div style="margin-top:auto;padding-top:8px">
          <button class="btn" onclick="switchTab(${jsArg(g.slug)}, null)"><span>Open ${esc(g.name)} Tab</span>${svgIcon('arrow-right', 13)}</button>
        </div>
      </div>
    </div>`;
  }).join('')}</div>` : '';

  const dirRows = filtered.map(it => `<tr>
    <td><strong><a href="javascript:void(0)" onclick="openItem(${jsArg(it.id)})" style="display:inline-flex;align-items:center;gap:6px">${itemIcon(it, 13)}<span>${esc(it.title)}</span></a></strong>${it.description ? `<div class="muted" style="font-size:12px">${esc(it.description)}</div>` : ''}</td>
    <td><button class="btn sec sm" onclick="switchTab(${jsArg(it.groupSlug)}, null)">${esc(it.group)}</button></td>
    <td><span class="badge ${typeBadgeClass(it.type)}">${esc(it.type)}</span></td>
    <td>${transportBadge(it)}</td>
    <td>${it.ability ? `<span class="badge b-warn">${esc(it.ability)}</span>` : '<span class="muted">—</span>'}</td>
    <td style="text-align:right"><button class="btn sm" onclick="openItem(${jsArg(it.id)})">Open</button></td>
  </tr>`).join('') || '<tr><td colspan="6" class="muted">No matching admin endpoints or RPCs.</td></tr>';

  document.getElementById('admin-main').innerHTML = `
    <h1>
      <span class="h1-title">${svgIcon(filterType || 'layers', 18)}<span>${filterType ? esc(humanize(filterType)) + ' Panels' : esc(schema.title) + ' Overview'}</span> <span class="badge b-attr">${esc(schema.framework)} · PHP ${esc(schema.phpVersion)}</span></span>
      <div class="row">
        <label for="ov-search" class="muted" style="font-size:12px">Search</label>
        <input id="ov-search" name="ov-search" value="${esc(overviewQuery)}" placeholder="Filter endpoints, RPCs, groups..." style="width:240px" oninput="overviewQuery=this.value;renderOverview()">
        <button class="btn sec" onclick="switchTab('docs', 'quickstart')">${svgIcon('book', 13)}<span>Admin Docs</span></button>
      </div>
    </h1>
    <div class="grid">
      <div class="stat"><div class="label">Admin Items</div><div class="val">${schema.counts.total}</div></div>
      <div class="stat"><div class="label">Group Tabs</div><div class="val">${schema.counts.groups}</div></div>
      <div class="stat"><div class="label">HTTP Endpoints</div><div class="val">${schema.counts.endpoints}</div></div>
      <div class="stat"><div class="label">RPC Functions</div><div class="val">${schema.counts.rpcs + schema.counts.adminRpcs}</div></div>
    </div>
    ${groupCards}
    <div class="card">
      <div class="card-head"><span>Discovered Endpoints &amp; RPCs</span><span>${filtered.length} shown</span></div>
      <div class="tbl-wrap">
        <table>
          <thead><tr><th>Title</th><th>Group</th><th>Type</th><th>Transport</th><th>Gate</th><th></th></tr></thead>
          <tbody>${dirRows}</tbody>
        </table>
      </div>
    </div>`;
  const searchEl = document.getElementById('ov-search');
  if (searchEl && overviewQuery) {
    searchEl.focus();
    searchEl.setSelectionRange(overviewQuery.length, overviewQuery.length);
  }
}
window.renderOverview = renderOverview;

function copyDocCode(btn) {
  const pre = btn.parentElement && btn.parentElement.querySelector('pre');
  if (!pre) return;
  const text = pre.textContent || '';
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text).then(() => {
      btn.innerHTML = `${svgIcon('check', 12)}<span>Copied</span>`;
      setTimeout(() => { btn.innerHTML = `${svgIcon('copy', 12)}<span>Copy</span>`; }, 1400);
    }).catch(() => {});
  }
}
window.copyDocCode = copyDocCode;

function copyIconName(btn, key) {
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(key).catch(() => {});
  }
  btn.classList.add('copied');
  const label = btn.querySelector('span');
  if (label) {
    label.textContent = key + ' (copied)';
    setTimeout(() => {
      btn.classList.remove('copied');
      label.textContent = key;
    }, 1200);
  }
}
window.copyIconName = copyIconName;

function docCodeBlock(code) {
  return `<div class="code-wrap"><button type="button" class="btn sec sm copy-btn" onclick="copyDocCode(this)">${svgIcon('copy', 12)}<span>Copy</span></button><pre>${esc(code)}</pre></div>`;
}

function discoveryBadge(mode) {
  if (mode === 'attribute') return '<span class="badge b-get">#[Admin]</span>';
  if (mode === 'registered') return '<span class="badge b-post">Admin::register()</span>';
  if (mode === 'convention') return '<span class="badge b-warn">convention</span>';
  return `<span class="badge b-attr">${esc(mode || 'auto')}</span>`;
}

const DOC_SECTIONS = [
  { id: 'quickstart', label: 'Quickstart & Architecture', icon: 'book', keywords: 'start overview architecture flow pipeline hash url setup hello' },
  { id: 'discovery', label: 'Discovery & Live Inspector', icon: 'layers', keywords: 'discover route rpc admin_rpc register convention infer regex hidden autoDiscover includeAll inspector' },
  { id: 'attributes', label: '#[Admin] & PHP API', icon: 'terminal', keywords: 'attribute group register app admin options parameters constructor php api reference' },
  { id: 'groups', label: 'Groups, Tabs & SVG Icons', icon: 'folder', keywords: 'tabs group order groupOrder slug icon svg gallery focus raw json refresh' },
  { id: 'types', label: 'Panel Types & Return Shapes', icon: 'table', keywords: 'stats table chart log detail form action import custom json rows badge color status' },
  { id: 'fields', label: 'Forms, Fields & Validation', icon: 'form', keywords: 'form input param select checkbox number date email password textarea json validate 422 errors path query body' },
  { id: 'csv', label: 'CSV Import & Export', icon: 'upload', keywords: 'csv import export upload dropzone paste preview template dryRun UploadedFile multipart bom' },
  { id: 'rbac', label: 'Permissions & RBAC', icon: 'shield', keywords: 'permission object role group user group granular access control isAllowed is_allowed jsx div component matrix wildcard' },
  { id: 'security', label: 'Login, Auth & Troubleshooting', icon: 'key', keywords: 'login logout password auth ability guard production env localhost dev-login csrf headers rate limit troubleshoot faq' },
];

function renderSidebar(mainHtml, activeDocId = null, groupSlug = null, filterDocs = '') {
  const q = String(filterDocs || '').trim().toLowerCase();
  const visibleSections = q
    ? DOC_SECTIONS.filter(s => (s.label + ' ' + s.keywords + ' ' + s.id).toLowerCase().includes(q))
    : DOC_SECTIONS;

  const docsVisible = groupSlug ? !!groupDocsOpen[groupSlug] : false;
  const tabDocsPill = groupSlug
    ? `<button type="button" class="side-docs-pill ${docsVisible ? 'active' : ''}" onclick="toggleGroupDocs(${jsArg(groupSlug)})" title="Toggle contextual docs for this tab">${docsVisible ? 'Hide Tab' : 'Tab Docs'}</button>`
    : '';

  const docsList = visibleSections.length
    ? visibleSections.map(s => `<button class="nav ${activeDocId === s.id ? 'active' : ''}" onclick="switchTab('docs', ${jsArg(s.id)})"><span class="nav-label">${svgIcon(s.icon, 13)}<span>${esc(s.label)}</span></span></button>`).join('')
    : `<div class="muted" style="padding:6px 10px;font-size:12px">No matching docs.</div>`;

  document.getElementById('sidebar').innerHTML = `
    <div class="side-main">${mainHtml}</div>
    <div class="side-docs" aria-label="Documentation">
      <div class="side-docs-head">
        <span class="side-docs-title">${svgIcon('book', 13)}<span>Documentation</span></span>
        ${tabDocsPill}
      </div>
      <div class="side-docs-list">${docsList}</div>
    </div>`;
}

function renderDocs(sec = 'quickstart') {
  const valid = DOC_SECTIONS.some(s => s.id === sec) ? sec : 'quickstart';
  activeSub = valid;
  const q = docsQuery.trim().toLowerCase();
  const visibleSections = q
    ? DOC_SECTIONS.filter(s => (s.label + ' ' + s.keywords + ' ' + s.id).toLowerCase().includes(q))
    : DOC_SECTIONS;

  const items = schema.items || [];
  const groups = schema.groups || [];
  let side = `
    <div class="side-group">Overview</div>
    <button class="nav" onclick="switchTab('overview', null)"><span class="nav-label">${svgIcon('layers', 14)}<span>All Groups &amp; Items</span></span><span class="nav-count">${items.length}</span></button>
  `;
  if (groups.length) {
    side += `<div class="side-group">Group Tabs</div>`;
    for (const g of groups) {
      side += `<button class="nav" onclick="switchTab(${jsArg(g.slug)}, null)"><span class="nav-label">${groupIcon(g, 14)}<span>${esc(g.name)}</span></span><span class="nav-count">${g.count}</span></button>`;
    }
  }
  renderSidebar(side, valid, null, docsQuery);

  const idx = DOC_SECTIONS.findIndex(s => s.id === valid);
  const prevSec = idx > 0 ? DOC_SECTIONS[idx - 1] : null;
  const nextSec = idx >= 0 && idx < DOC_SECTIONS.length - 1 ? DOC_SECTIONS[idx + 1] : null;
  const allItems = schema.items || [];
  const iconKeys = ['dashboard','users','tasks','settings','table','stats','chart','form','action','log','detail','import','upload','download','shield','database','mail','key','layers','folder','terminal','spreadsheet','book'];

  let content = '';
  if (valid === 'quickstart') {
    content = `
      <div class="grid">
        <div class="stat"><div class="label">Discovered Items</div><div class="val">${schema.counts.total}</div></div>
        <div class="stat"><div class="label">HTTP Endpoints</div><div class="val">${schema.counts.endpoints}</div></div>
        <div class="stat"><div class="label">RPC + Admin RPC</div><div class="val">${schema.counts.rpcs + schema.counts.adminRpcs}</div></div>
        <div class="stat"><div class="label">Active Group Tabs</div><div class="val">${schema.counts.groups}</div></div>
        <div class="stat"><div class="label">Security Mode</div><div class="val" style="font-size:16px">${esc(schema.mode)}</div></div>
      </div>

      <div class="card">
        <div class="card-head"><span>How Lyn Admin Works End-to-End</span><span>Zero boilerplate UI</span></div>
        <div class="pad">
          <p class="muted" style="margin-top:0">Lyn Admin inspects your compiled <code>.lyn</code> functions, <code>#[Route]</code> endpoints, RPCs, and <code>Admin::register()</code> callables via PHP reflection, builds a typed JSON schema at <code>GET ${esc(schema.prefix)}/api/schema</code>, organizes items into top-level group tabs, and renders native interactive controls for each declared type.</p>
          <div class="doc-flow">
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('terminal', 13)}<span>1. Declare</span></div>
              <div class="doc-step-body">Add <code>#[Admin(...)]</code> to any <code>.lyn</code> endpoint/RPC, follow <code>/api/admin/*</code> conventions, or call <code>Admin::register()</code>.</div>
            </div>
            <div class="doc-arrow">${svgIcon('arrow-right', 15)}</div>
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('layers', 13)}<span>2. Reflect &amp; Group</span></div>
              <div class="doc-step-body">Parameters, PHP types, PHPDoc summaries, <code>#[Auth]</code> gates, and <code>Admin::group()</code> metadata are extracted automatically.</div>
            </div>
            <div class="doc-arrow">${svgIcon('arrow-right', 15)}</div>
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('table', 13)}<span>3. Render by Type</span></div>
              <div class="doc-step-body">Each tab renders live KPI cards, searchable tables, charts, forms, CSV importers, logs, detail views, and confirmed actions.</div>
            </div>
            <div class="doc-arrow">${svgIcon('arrow-right', 15)}</div>
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('shield', 13)}<span>4. Invoke Safely</span></div>
              <div class="doc-step-body">Every call enforces session auth, <code>X-Lyn-Admin</code> CSRF, per-item abilities, plus the function's own <code>#[Auth]</code> &amp; <code>#[RateLimit]</code>.</div>
            </div>
          </div>
          <div class="doc-callout ok">
            <strong>Available on every tab:</strong> Open any group tab and click <strong>Tab Docs</strong> in its header (or <strong>Documentation</strong> in the left sidebar) to inspect why each item in that tab appeared, copy its <code>Admin::group(...)</code> config, or jump straight to the matching guide.
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span>60-Second Complete Starter Example</span><span>bootstrap.php + ui/Api/AdminEndpoints.lyn</span></div>
        <div class="pad">
          <div class="doc-sub">${svgIcon('folder', 14)}<span>Step 1 — Configure group tabs &amp; security in bootstrap.php</span></div>
          ${docCodeBlock(`<?php
use Lyn\\Admin;

// Optional: define tab order, SVG icons, and subtitles once
Admin::group('Dashboard', icon: 'dashboard', order: 1, description: 'Live health, KPIs, and charts');
Admin::group('Users', icon: 'users', order: 2, description: 'Accounts, roles, and bulk CSV import');
Admin::group('Operations', icon: 'settings', order: 3, description: 'Diagnostics and maintenance jobs');

// In development, lyn serve / $app->hot() mounts /_lyn/admin automatically.
// In production, call $app->admin(ability: 'admin', title: 'Acme Admin');`)}
          <div class="doc-sub">${svgIcon('terminal', 14)}<span>Step 2 — Annotate endpoints or admin-only functions in any .lyn file</span></div>
          ${docCodeBlock(`<?php
namespace App\\Ui\\Api;

use Lyn\\Admin;
use Lyn\\Auth;
use Lyn\\Db\\Db;
use Lyn\\Http\\UploadedFile;
use Lyn\\Route;

#[Admin(group: 'Dashboard', type: Admin::STATS, title: 'Workspace KPIs', order: 1)]
#[Route('/api/admin/kpis')]
function admin_kpis(): array
{
    return [
        'healthy' => true,
        'users' => Db::table('users')->count(),
        'openOrders' => Db::table('orders')->where('status', 'open')->count(),
    ];
}

#[Admin(
    group: 'Users',
    type: Admin::TABLE,
    title: 'All Users',
    order: 1,
    columns: ['id', 'name', 'email', 'role'],
    fields: ['role' => ['type' => 'select', 'options' => ['admin', 'lead', 'member']]],
)]
#[Route('/api/admin/users')]
function list_admin_users(string $role = '', string $search = ''): array
{
    $q = Db::table('users');
    if ($role !== '') {
        $q = $q->where('role', $role);
    }
    return ['items' => $q->get()];
}

// Admin-only RPC: no #[Route], no UI callers -> NEVER exposed on public /_lyn/rpc!
#[Admin(
    group: 'Users',
    type: Admin::FORM,
    title: 'Create User',
    order: 2,
    submitLabel: 'Create Account',
    fields: ['role' => ['type' => 'select', 'options' => ['member', 'lead', 'admin']]],
)]
#[Auth('admin')]
function create_admin_user(string $name, string $email, string $role = 'member'): array
{
    $clean = validate(
        ['name' => trim($name), 'email' => strtolower(trim($email))],
        ['name' => 'required|min:2', 'email' => 'required|email'],
    );
    $id = (int) Db::table('users')->insertGetId([...$clean, 'role' => $role]);
    return ['id' => $id, ...$clean, 'role' => $role];
}`)}
          <div class="doc-sub">${svgIcon('layers', 14)}<span>Deep-Linkable Hash URLs</span></div>
          <p class="muted" style="margin:4px 0 0">Every screen updates the URL hash so views can be bookmarked or shared: <code>${esc(schema.prefix)}#overview</code>, <code>${esc(schema.prefix)}#&lt;group-slug&gt;</code>, <code>${esc(schema.prefix)}#&lt;group-slug&gt;/item:&lt;id&gt;</code> (focused card), and <code>${esc(schema.prefix)}#docs/&lt;section&gt;</code>.</p>
        </div>
      </div>`;
  } else if (valid === 'discovery') {
    const liveRows = allItems.map(it => `<tr>
      <td><strong><a href="javascript:void(0)" onclick="openItem(${jsArg(it.id)})" style="display:inline-flex;align-items:center;gap:6px">${itemIcon(it, 13)}<span>${esc(it.title)}</span></a></strong></td>
      <td>${discoveryBadge(it.discovery)}</td>
      <td><button class="btn sec sm" onclick="switchTab(${jsArg(it.groupSlug)}, null)">${esc(it.group)}</button></td>
      <td><span class="badge ${typeBadgeClass(it.type)}">${esc(it.type)}</span></td>
      <td>${it.autoLoad ? '<span class="badge b-get">Yes</span>' : '<span class="badge b-attr">Manual</span>'}</td>
      <td>${transportBadge(it)}</td>
      <td>${it.ability ? `<span class="badge b-warn">${esc(it.ability)}</span>` : '<span class="muted">—</span>'}</td>
      <td><code>${esc(it.source || '—')}</code></td>
    </tr>`).join('') || '<tr><td colspan="8" class="muted">No items currently discovered.</td></tr>';

    content = `
      <div class="card">
        <div class="card-head"><span>Live Discovery Inspector — Why Each Item Appears in This App</span><span>${allItems.length} discovered</span></div>
        <div class="tbl-wrap"><table>
          <thead><tr><th>Item</th><th>Discovered Via</th><th>Group Tab</th><th>Type</th><th>Auto-Load</th><th>Transport</th><th>Gate</th><th>Source</th></tr></thead>
          <tbody>${liveRows}</tbody>
        </table></div>
      </div>

      <div class="card">
        <div class="card-head"><span>4 Ways Endpoints &amp; RPCs Enter ${esc(schema.prefix)}</span></div>
        <div class="tbl-wrap"><table>
          <thead><tr><th>Source</th><th>Item ID Prefix</th><th>Invocation Transport</th><th>How to Declare</th><th>Publicly Exposed?</th></tr></thead>
          <tbody>
            <tr>
              <td><strong>1. HTTP Endpoints</strong></td>
              <td><code>endpoint:METHOD:/path</code></td>
              <td>Direct HTTP <code>GET</code> / <code>POST</code> / <code>PUT</code> / <code>PATCH</code> / <code>DELETE</code> (or <code>multipart/form-data</code> for uploads)</td>
              <td>Add <code>#[Admin(...)]</code> alongside <code>#[Route('/api/...')]</code> on any plain function in a <code>.lyn</code> file.</td>
              <td>At its <code>#[Route]</code> URL</td>
            </tr>
            <tr>
              <td><strong>2. Public RPC Functions</strong></td>
              <td><code>rpc:Namespace\\fn</code></td>
              <td><code>POST ${esc(schema.rpcPath || '/_lyn/rpc')}</code></td>
              <td>Add <code>#[Admin(...)]</code> to any server function called by a browser event handler.</td>
              <td>Via <code>${esc(schema.rpcPath || '/_lyn/rpc')}</code></td>
            </tr>
            <tr>
              <td><strong>3. Admin-Only .lyn Functions</strong></td>
              <td><code>admin_rpc:Namespace\\fn</code></td>
              <td><code>POST ${esc(schema.prefix)}/api/invoke</code></td>
              <td>Add <code>#[Admin(...)]</code> to a plain <code>.lyn</code> function with <em>no</em> <code>#[Route]</code> and <em>no</em> UI callers.</td>
              <td><span class="badge b-get">Admin Only</span> (never on <code>/_lyn/rpc</code>)</td>
            </tr>
            <tr>
              <td><strong>4. Programmatic Callables</strong></td>
              <td><code>registered:id</code></td>
              <td><code>POST ${esc(schema.prefix)}/api/invoke</code></td>
              <td>Call <code>Admin::register('id', fn (...) => ..., ...)</code> in <code>bootstrap.php</code> or any PHP service.</td>
              <td><span class="badge b-get">Admin Only</span></td>
            </tr>
          </tbody>
        </table></div>
      </div>

      <div class="card">
        <div class="card-head"><span>Automatic Convention Discovery &amp; Smart Inference</span><span>autoDiscover: true</span></div>
        <div class="pad">
          <div class="doc-sub">${svgIcon('layers', 14)}<span>Zero-Config Convention Matching</span></div>
          <p class="muted" style="margin:0 0 8px">Even without an explicit <code>#[Admin]</code> attribute, any <code>#[Route]</code> endpoint or public RPC is auto-discovered when <strong>any</strong> of these match:</p>
          <ul style="margin:0 0 14px;padding-left:20px;line-height:1.8">
            <li>Route path equals or starts with <code>/admin</code> or <code>/api/admin</code>, or contains <code>/admin/</code></li>
            <li>Function short name starts with <code>admin_</code>, or its namespace contains <code>\\Admin\\</code></li>
            <li>Function carries <code>#[Auth('...admin...')]</code> (any ability name containing <code>admin</code>)</li>
          </ul>
          <div class="doc-callout">
            <strong>Plain helper safety:</strong> Plain <code>.lyn</code> functions with neither <code>#[Route]</code> nor JSX callers are <strong>never</strong> guessed by convention — they only appear when explicitly annotated with <code>#[Admin(...)]</code>.
          </div>

          <div class="doc-sub">${svgIcon('terminal', 14)}<span>How Unspecified Metadata Is Inferred</span></div>
          <div class="tbl-wrap" style="border:1px solid var(--border);border-radius:3px;margin:8px 0 14px"><table>
            <thead><tr><th>Property</th><th>Inference Rule When Omitted</th></tr></thead>
            <tbody>
              <tr><td><code>group</code></td><td>First non-placeholder URL segment after skipping leading <code>api</code> / <code>admin</code> (e.g. <code>/api/admin/reports/summary</code> → <strong>Reports</strong>); for RPCs, the last namespace segment (skipping <code>Ui</code>, <code>Api</code>, <code>Actions</code>, <code>Admin</code>); fallback <strong>General</strong>.</td></tr>
              <tr><td><code>type</code></td><td>
                1) <code>UploadedFile</code> + <code>import|csv|bulk</code> (or <code>import_*</code>) → <code>import</code><br>
                2) Name matches <code>stats|metrics|kpi|summary|overview|counts</code> → <code>stats</code><br>
                3) Name matches <code>audit|log|logs|activity|activities|events|feed|history</code> → <code>log</code><br>
                4) Name matches <code>chart|breakdown|series|trend|distribution</code> → <code>chart</code><br>
                5) Name matches <code>health|status|info|config|detail|inspect|get_|show_</code> → <code>detail</code><br>
                6) HTTP <code>GET</code> or <code>list_|all_|search_|find_|browse_|fetch_</code> → <code>table</code><br>
                7) HTTP <code>DELETE</code> or <code>delete_|remove_|purge_|prune_|clear_|reset_|flush_|run_|trigger_|dispatch_|revoke_|suspend_|ban_</code> → <code>action</code><br>
                8) Otherwise: <code>form</code> if it accepts parameters, else <code>action</code>.
              </td></tr>
              <tr><td><code>danger</code> &amp; <code>confirm</code></td><td>Auto-enabled for HTTP <code>DELETE</code> or names matching <code>delete|remove|purge|prune|flush|revoke|reset|drop|destroy|ban|suspend</code>, with default prompt <code>"Are you sure you want to run &lt;Title&gt;?"</code>.</td></tr>
              <tr><td><code>title</code></td><td>Humanized short function name (e.g. <code>list_admin_users</code> → <strong>List Admin Users</strong>).</td></tr>
              <tr><td><code>description</code></td><td>First non-tag summary line extracted from the function's <code>/** PHPDoc */</code> comment.</td></tr>
              <tr><td><code>autoLoad</code></td><td><code>true</code> by default for <code>table</code>, <code>stats</code>, <code>log</code>, <code>detail</code>, and <code>chart</code> <strong>only when the function has no required parameters without defaults</strong>; <code>false</code> for <code>form</code>, <code>action</code>, <code>import</code>, <code>custom</code>.</td></tr>
              <tr><td><code>ability</code></td><td>Falls back to the function's <code>#[Auth('ability')]</code> attribute automatically if <code>#[Admin(ability: ...)]</code> is omitted.</td></tr>
            </tbody>
          </table></div>

          <div class="doc-sub">${svgIcon('shield', 14)}<span>Controlling Discovery Scope</span></div>
          ${docCodeBlock(`<?php
use Lyn\\Admin;
use Lyn\\Route;

// 1. Exclude a specific /api/admin/* route from /_lyn/admin
#[Admin(hidden: true)]
#[Route('/api/admin/internal-webhook', method: 'POST')]
function internal_webhook(): array { return ['ok' => true]; }

// 2. Require explicit #[Admin] attributes only (disable convention guessing)
$app->admin(ability: 'admin', autoDiscover: false);

// 3. Surface EVERY endpoint and RPC in the entire application
$app->admin(ability: 'admin', includeAll: true);`)}
        </div>
      </div>`;
  } else if (valid === 'attributes') {
    content = `
      <div class="card">
        <div class="card-head"><span>#[Admin(...)] Attribute Reference</span><span>Lyn\\Admin (all 15 named parameters)</span></div>
        <div class="tbl-wrap"><table>
          <thead><tr><th>Parameter</th><th>Type</th><th>Default</th><th>Behavior</th></tr></thead>
          <tbody>
            <tr><td><code>group</code></td><td><code>string</code></td><td><code>'General'</code></td><td>Top-level tab name. Every distinct group becomes a tab in the topbar.</td></tr>
            <tr><td><code>type</code></td><td><code>string</code></td><td><code>Admin::ACTION</code></td><td>Renderer: <code>table</code>, <code>stats</code>, <code>chart</code>, <code>log</code>, <code>detail</code>, <code>form</code>, <code>import</code>, <code>action</code>, or <code>custom</code>.</td></tr>
            <tr><td><code>title</code></td><td><code>?string</code></td><td><code>null</code></td><td>Card &amp; sidebar display title. Defaults to humanized function name.</td></tr>
            <tr><td><code>description</code></td><td><code>string</code></td><td><code>''</code></td><td>Subtitle under the card header. Falls back to the first line of the function's PHPDoc.</td></tr>
            <tr><td><code>icon</code></td><td><code>string</code></td><td><code>''</code></td><td>Built-in SVG icon key (e.g. <code>'upload'</code>, <code>'users'</code>, <code>'shield'</code>). Defaults to the panel type's icon.</td></tr>
            <tr><td><code>order</code></td><td><code>int</code></td><td><code>100</code></td><td>Sort priority within its group tab (lower numbers appear first; ties sort by title).</td></tr>
            <tr><td><code>groupOrder</code></td><td><code>?int</code></td><td><code>null</code></td><td>Optional tab-level sort priority when not explicitly configured via <code>Admin::group()</code>.</td></tr>
            <tr><td><code>ability</code></td><td><code>?string</code></td><td><code>null</code></td><td>Per-item <code>Auth::can($ability)</code> gate. Hides item from schema &amp; blocks direct invoke with HTTP 403. Falls back to <code>#[Auth]</code>.</td></tr>
            <tr><td><code>fields</code></td><td><code>array</code></td><td><code>[]</code></td><td>Per-parameter UI overrides keyed by PHP parameter name (<code>type</code>, <code>label</code>, <code>options</code>, <code>placeholder</code>, <code>help</code>, <code>default</code>, <code>required</code>, <code>min</code>, <code>max</code>, <code>step</code>, <code>rows</code>).</td></tr>
            <tr><td><code>columns</code></td><td><code>list&lt;string&gt;</code></td><td><code>[]</code></td><td>Preferred column order for <code>Admin::TABLE</code> (remaining columns append after), and CSV header columns for <code>Admin::IMPORT</code>'s <strong>Download Template CSV</strong> button.</td></tr>
            <tr><td><code>confirm</code></td><td><code>?string</code></td><td><code>null</code></td><td>Displays an inline amber confirmation bar with this message before invoking.</td></tr>
            <tr><td><code>danger</code></td><td><code>bool</code></td><td><code>false</code></td><td>Styles the submit button red (<code>.btn.danger</code>) for destructive operations.</td></tr>
            <tr><td><code>autoLoad</code></td><td><code>?bool</code></td><td><code>null</code></td><td><code>null</code> auto-loads read-only types without required args. Set <code>true</code> or <code>false</code> to override explicitly.</td></tr>
            <tr><td><code>submitLabel</code></td><td><code>?string</code></td><td><code>null</code></td><td>Custom button label (defaults: <code>Load</code>, <code>Fetch</code>, <code>Submit</code>, <code>Run Action</code>, <code>Import CSV</code>, <code>Execute</code>).</td></tr>
            <tr><td><code>hidden</code></td><td><code>bool</code></td><td><code>false</code></td><td>Excludes the endpoint/RPC from <code>/_lyn/admin</code> even when convention discovery or <code>includeAll</code> matches.</td></tr>
          </tbody>
        </table></div>
      </div>

      <div class="card">
        <div class="card-head"><span>Programmatic APIs — Admin::group() &amp; Admin::register()</span><span>For bootstrap.php &amp; plain PHP services</span></div>
        <div class="pad">
          <p class="muted" style="margin-top:0">Use <code>Admin::group()</code> to configure tab metadata in one place, and <code>Admin::register()</code> to expose closures, static methods, or service callables that live outside <code>.lyn</code> files:</p>
          ${docCodeBlock(`<?php
use Lyn\\Admin;

// Configure tab order, SVG icon, and subtitle
Admin::group(
    name: 'Operations',
    icon: 'settings',
    order: 40,
    description: 'Cache flushing, queue maintenance, and diagnostics',
);

// Register any PHP callable directly (accepts all #[Admin] options except hidden)
Admin::register(
    id: 'flush_app_cache',
    handler: static fn (string $tag = 'all', bool $dryRun = false): array => [
        'tag' => $tag,
        'dryRun' => $dryRun,
        'flushedKeys' => $dryRun ? 0 : 142,
    ],
    group: 'Operations',
    type: Admin::ACTION,
    title: 'Flush Application Cache',
    description: 'Clear compiled cache entries by tag',
    icon: 'terminal',
    order: 10,
    ability: 'admin',
    fields: [
        'tag' => ['type' => 'select', 'options' => ['all', 'routes', 'views', 'queries']],
        'dryRun' => ['type' => 'checkbox', 'label' => 'Preview without clearing'],
    ],
    confirm: 'Flush selected cache entries now?',
    danger: true,
    submitLabel: 'Flush Cache',
);`)}
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span>Mounting &amp; Configuring $app->admin(...)</span><span>All 10 parameters</span></div>
        <div class="tbl-wrap"><table>
          <thead><tr><th>Parameter</th><th>Type</th><th>Default</th><th>Description</th></tr></thead>
          <tbody>
            <tr><td><code>guard</code></td><td><code>?callable(Request): bool</code></td><td><code>null</code></td><td>Custom request predicate. Must return strictly <code>true</code>; otherwise returns 403.</td></tr>
            <tr><td><code>ability</code></td><td><code>?string</code></td><td><code>null</code></td><td>Requires <code>Auth::can($ability)</code>. Unauthenticated users see the login screen (or redirect if <code>builtInLogin: false</code>).</td></tr>
            <tr><td><code>authenticate</code></td><td><code>?callable(string, string, Request)</code></td><td><code>null</code></td><td>Custom login verifier returning a user array, <code>true</code>, or <code>null</code>/<code>false</code>.</td></tr>
            <tr><td><code>title</code></td><td><code>string</code></td><td><code>'Lyn Admin'</code></td><td>Console title displayed in the topbar, page <code>&lt;title&gt;</code>, and login card.</td></tr>
            <tr><td><code>builtInLogin</code></td><td><code>bool</code></td><td><code>true</code></td><td>Render the built-in Studio-styled login page vs. HTTP 302 redirecting guests to <code>Auth::loginRedirect()</code>.</td></tr>
            <tr><td><code>requireLogin</code></td><td><code>?bool</code></td><td><code>null</code></td><td>Force login even in dev loopback mode (<code>true</code>) or let loopback dev browse directly (<code>false</code>). Default <code>null</code> auto-enables login when an auth backend is configured.</td></tr>
            <tr><td><code>autoDiscover</code></td><td><code>bool</code></td><td><code>true</code></td><td>Enable zero-config discovery for <code>/api/admin*</code>, <code>admin_*</code>, <code>\\Admin\\</code>, and <code>#[Auth('...admin...')]</code>.</td></tr>
            <tr><td><code>includeAll</code></td><td><code>bool</code></td><td><code>false</code></td><td>Discover every endpoint and public RPC in the project (except those with <code>hidden: true</code>).</td></tr>
            <tr><td><code>allowedHosts</code></td><td><code>list&lt;string&gt;</code></td><td><code>[]</code></td><td>Explicit Host header allow-list (merged with comma-separated <code>LYN_ADMIN_HOSTS</code> env var).</td></tr>
            <tr><td><code>prefix</code></td><td><code>string</code></td><td><code>'/_lyn/admin'</code></td><td>Custom mount URL prefix (e.g. <code>'/internal/admin'</code>).</td></tr>
          </tbody>
        </table></div>
      </div>`;
  } else if (valid === 'groups') {
    content = `
      <div class="card">
        <div class="card-head"><span>Grouping Items into Tabs &amp; Sort Precedence</span></div>
        <div class="pad">
          <p class="muted" style="margin-top:0">Every distinct <code>group:</code> value becomes a top-level tab in the topbar and a clickable card on the Overview screen. Group names are matched case-insensitively when merging <code>Admin::group(...)</code> metadata with item attributes.</p>
          <div class="doc-sub">${svgIcon('layers', 14)}<span>Sorting Rules</span></div>
          <ul style="margin:4px 0 14px;padding-left:20px;line-height:1.8">
            <li><strong>Tab order:</strong> <code>Admin::group(..., order: N)</code> wins first; otherwise the lowest <code>groupOrder</code> among items in that group; otherwise the lowest item <code>order</code>; ties break alphabetically by group name.</li>
            <li><strong>Item order inside a tab:</strong> Ascending <code>order</code> (default <code>100</code>), then alphabetical by <code>title</code>.</li>
            <li><strong>Auto-icon fallback:</strong> When <code>icon</code> is omitted, group tabs infer an SVG icon from their name: <code>dash</code>/<code>over</code> → <code>dashboard</code>, <code>user</code>/<code>team</code>/<code>member</code> → <code>users</code>, <code>task</code>/<code>audit</code>/<code>order</code> → <code>tasks</code>, <code>op</code>/<code>maint</code>/<code>sys</code>/<code>set</code> → <code>settings</code>, <code>mail</code>/<code>notif</code> → <code>mail</code>, <code>db</code>/<code>data</code> → <code>database</code>, else <code>folder</code>.</li>
          </ul>
          ${docCodeBlock(`<?php
use Lyn\\Admin;

// Define tabs cleanly once in bootstrap.php
Admin::group('Dashboard', icon: 'dashboard', order: 1, description: 'Real-time KPIs and breakdowns');
Admin::group('Users & Team', icon: 'users', order: 2, description: 'Manage accounts, roles, and CSV import');
Admin::group('Tasks & Audit', icon: 'tasks', order: 3, description: 'Directory search and audit stream');
Admin::group('Operations', icon: 'settings', order: 4, description: 'Diagnostics and maintenance commands');`)}
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span>Interactive Built-in SVG Icon Gallery</span><span>${iconKeys.length} icons · click any icon to copy key</span></div>
        <div class="pad">
          <p class="muted" style="margin-top:0">Lyn Admin uses crisp inline SVG icons only (zero emojis). Click any tile below to copy its icon name for <code>Admin::group(..., icon: '...')</code> or <code>#[Admin(icon: '...')]</code>:</p>
          <div class="icon-grid">${iconKeys.map(k => `<button type="button" class="icon-tile" onclick="copyIconName(this, ${jsArg(k)})" title="Click to copy '${esc(k)}'">${svgIcon(k, 16)}<span>${esc(k)}</span></button>`).join('')}</div>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span>Tab Ergonomics &amp; Automatic Sibling Refresh</span></div>
        <div class="pad">
          <ul style="margin:0;padding-left:20px;line-height:1.85">
            <li><strong>Automatic sibling refresh:</strong> Whenever a <code>form</code>, <code>action</code>, or <code>import</code> succeeds inside a group tab, every auto-loaded read panel (<code>table</code>, <code>stats</code>, <code>chart</code>, <code>log</code>, <code>detail</code>) in that same group automatically re-fetches so your UI stays immediately in sync.</li>
            <li><strong>Focus mode:</strong> Click <strong>Focus</strong> on any card (or select an item in the left sidebar) to isolate that single endpoint/RPC with a bookmarkable URL hash (<code>#group/item:...</code>).</li>
            <li><strong>Raw JSON inspection:</strong> Every executed panel includes a <strong>Raw JSON</strong> / <strong>View Rendered</strong> toggle plus HTTP status code and latency timing (<code>HTTP 200 · 14.2 ms</code>).</li>
            <li><strong>Contextual Tab Docs:</strong> Click <strong>Tab Docs</strong> in any group tab header to inspect the exact items, configuration, and copyable boilerplate for that tab.</li>
          </ul>
        </div>
      </div>`;
  } else if (valid === 'types') {
    content = `
      <div class="card">
        <div class="card-head"><span>All 9 Admin Panel Types</span><span>Lyn\\Admin constants</span></div>
        <div class="tbl-wrap"><table>
          <thead><tr><th>Constant</th><th>Value</th><th>Default Auto-Load</th><th>Rendered UI</th><th>Expected Return Shape</th></tr></thead>
          <tbody>
            <tr><td><code>Admin::STATS</code></td><td><code>'stats'</code></td><td><span class="badge b-get">Yes</span></td><td>KPI stat grid + boolean colors + nested sub-tables</td><td>Flat scalar object + optional nested arrays of row objects</td></tr>
            <tr><td><code>Admin::TABLE</code></td><td><code>'table'</code></td><td><span class="badge b-get">Yes</span></td><td>Searchable, sortable, paginated (25/pg) table + Export/Import CSV</td><td>Array of row objects, or wrapper with <code>items</code>/<code>data</code>/<code>rows</code>/etc.</td></tr>
            <tr><td><code>Admin::CHART</code></td><td><code>'chart'</code></td><td><span class="badge b-get">Yes</span></td><td>Proportional horizontal bars with share % &amp; optional custom colors</td><td>List of <code>{label, value, color?}</code> or flat <code>{key: number}</code> map</td></tr>
            <tr><td><code>Admin::LOG</code></td><td><code>'log'</code></td><td><span class="badge b-get">Yes</span></td><td>Chronological audit stream with live log filter &amp; status badges</td><td>Array of event/log objects (same unwrapping as <code>TABLE</code>)</td></tr>
            <tr><td><code>Admin::DETAIL</code></td><td><code>'detail'</code></td><td><span class="badge b-get">Yes</span></td><td>Two-column key/value property inspector + nested JSON blocks</td><td>Associative JSON object</td></tr>
            <tr><td><code>Admin::FORM</code></td><td><code>'form'</code></td><td><span class="badge b-warn">No</span></td><td>Auto-generated typed form + HTTP 422 inline field errors</td><td>Any JSON object/array (refreshes sibling auto-load panels)</td></tr>
            <tr><td><code>Admin::IMPORT</code></td><td><code>'import'</code></td><td><span class="badge b-warn">No</span></td><td>.csv dropzone, Paste CSV, live preview, Download Template, Dry Run</td><td>Summary object (rendered as KPI stats + nested error/created tables)</td></tr>
            <tr><td><code>Admin::ACTION</code></td><td><code>'action'</code></td><td><span class="badge b-warn">No</span></td><td>Operational trigger + optional <code>danger</code> button &amp; inline <code>confirm</code></td><td>Any JSON summary (refreshes sibling auto-load panels)</td></tr>
            <tr><td><code>Admin::CUSTOM</code></td><td><code>'custom'</code></td><td><span class="badge b-warn">No</span></td><td>Smart fallback (table if rows, detail if object, else JSON)</td><td>Any JSON value</td></tr>
          </tbody>
        </table></div>
      </div>

      <div class="doc-grid2">
        <div class="card" style="margin-bottom:0">
          <div class="card-head"><span>Admin::STATS Return Shape</span><span class="badge b-get">stats</span></div>
          <div class="pad">
            <p class="muted" style="margin-top:0">Top-level scalar properties render as KPI <code>.stat</code> cards (booleans color green <strong>Yes</strong> / red <strong>No</strong>). Any top-level array of objects automatically renders below as a labeled breakdown table:</p>
            ${docCodeBlock(`return [
    'ok' => true,
    'totalUsers' => 48,
    'completionPct' => 84,
    // Optional nested array -> automatic sub-table!
    'columns' => [
        ['name' => 'In Progress', 'count' => 4, 'exceeded' => true],
        ['name' => 'Done',        'count' => 19, 'exceeded' => false],
    ],
];`)}
          </div>
        </div>
        <div class="card" style="margin-bottom:0">
          <div class="card-head"><span>Admin::TABLE &amp; Admin::LOG Return Shape</span><span class="badge b-post">table / log</span></div>
          <div class="pad">
            <p class="muted" style="margin-top:0">Return either a plain list of row objects OR an object wrapping rows under any of these auto-detected keys: <code>items</code>, <code>data</code>, <code>rows</code>, <code>records</code>, <code>entries</code>, <code>logs</code>, <code>events</code>, <code>users</code>, <code>tasks</code>, <code>results</code> (or any first array property):</p>
            ${docCodeBlock(`return [
    'total' => 2,
    'items' => [
        ['id' => 1, 'name' => 'Maya Lin', 'role' => 'admin', 'status' => 'active'],
        ['id' => 2, 'name' => 'Lucas Roy', 'role' => 'member', 'status' => 'pending'],
    ],
];`)}
          </div>
        </div>
        <div class="card" style="margin-bottom:0">
          <div class="card-head"><span>Admin::CHART Return Shape</span><span class="badge b-get">chart</span></div>
          <div class="pad">
            <p class="muted" style="margin-top:0">Auto-detects label key (<code>label</code>, <code>name</code>, <code>title</code>, <code>category</code>, <code>status</code>, <code>column</code>, <code>role</code>, <code>key</code>), value key (<code>value</code>, <code>count</code>, <code>total</code>, <code>amount</code>, <code>points</code>, <code>score</code>, <code>pct</code>), and optional CSS <code>color</code>. Also accepts a flat <code>{label: number}</code> object:</p>
            ${docCodeBlock(`return [
    ['label' => 'Ready',       'value' => 12, 'color' => '#0ea5e9'],
    ['label' => 'In Progress', 'value' => 8,  'color' => '#f59e0b'],
    ['label' => 'Done',        'value' => 28, 'color' => '#10b981'],
];`)}
          </div>
        </div>
        <div class="card" style="margin-bottom:0">
          <div class="card-head"><span>Admin::DETAIL &amp; Admin::ACTION</span><span class="badge b-warn">detail / action</span></div>
          <div class="pad">
            <p class="muted" style="margin-top:0"><code>DETAIL</code> renders a two-column key/value table with nested objects formatted as scrollable JSON. <code>ACTION</code> supports <code>danger: true</code> and an inline amber <code>confirm:</code> prompt before firing:</p>
            ${docCodeBlock(`#[Admin(
    group: 'Operations',
    type: Admin::ACTION,
    title: 'Prune Live Events',
    confirm: 'Delete expired live() cursor records now?',
    danger: true,
    submitLabel: 'Prune Events',
)]
function admin_prune_live_events(int $olderThanSeconds = 3600): array
{
    return ['ok' => true, 'pruned' => 42];
}`)}
          </div>
        </div>
      </div>

      <div class="card" style="margin-top:14px">
        <div class="card-head"><span>Live Semantic Badge Auto-Coloring</span><span>In Tables, Logs, Stats &amp; Detail cells</span></div>
        <div class="pad">
          <p class="muted" style="margin-top:0">Cell values matching common status or severity keywords are automatically highlighted with semantic badges (booleans render green <code>true</code> / red <code>false</code>):</p>
          <div class="doc-sub" style="font-size:12px">Positive / Healthy (green)</div>
          <div class="badge-list">${['active','completed','ok','done','open','enabled','pass','admin','approved','true'].map(w => `<span class="badge b-get">${w}</span>`).join('')}</div>
          <div class="doc-sub" style="font-size:12px">In-Flight / Caution (amber)</div>
          <div class="badge-list">${['pending','warning','warn','medium','lead','delayed','in progress','draft'].map(w => `<span class="badge b-warn">${w}</span>`).join('')}</div>
          <div class="doc-sub" style="font-size:12px">Error / Destructive / High Priority (red)</div>
          <div class="badge-list">${['failed','error','deleted','blocked','suspended','rejected','critical','high','false'].map(w => `<span class="badge b-err">${w}</span>`).join('')}</div>
        </div>
      </div>`;
  } else if (valid === 'fields') {
    content = `
      <div class="card">
        <div class="card-head"><span>How PHP Parameters Bind Across Transports</span></div>
        <div class="tbl-wrap"><table>
          <thead><tr><th>Parameter Role</th><th>Transport Source</th><th>Example</th></tr></thead>
          <tbody>
            <tr><td>Route placeholder <code>{userId}</code></td><td>URL Path substitution</td><td><code>#[Route('/api/admin/users/{userId}/role', method: 'PATCH')]</code> → URL-encoded into path</td></tr>
            <tr><td><code>GET</code> / <code>DELETE</code> endpoint params</td><td>URL Query string</td><td><code>?role=admin&amp;search=maya</code> (empty optional fields omitted)</td></tr>
            <tr><td><code>POST</code> / <code>PUT</code> / <code>PATCH</code> params</td><td>JSON request body</td><td><code>{"name":"Ada","email":"ada@example.com"}</code></td></tr>
            <tr><td><code>UploadedFile $file</code> + sibling args</td><td><code>multipart/form-data</code></td><td>File sent in <code>$_FILES</code>; sibling <code>int</code>/<code>float</code>/<code>bool</code> params auto-coerced by <code>Endpoints::call()</code></td></tr>
            <tr><td>Public RPC &amp; Admin-Only RPC params</td><td>Named <code>args</code> object</td><td>Sent as JSON <code>{fn/id, args: {...}}</code> to <code>/_lyn/rpc</code> or <code>${esc(schema.prefix)}/api/invoke</code></td></tr>
            <tr><td><code>Lyn\\Http\\Request $req</code></td><td><em>Server-injected (hidden)</em></td><td>Automatically supplied by Lyn — never rendered as a form input</td></tr>
          </tbody>
        </table></div>
      </div>

      <div class="card">
        <div class="card-head"><span>Automatic PHP-Type &amp; Parameter-Name Input Inference</span></div>
        <div class="tbl-wrap"><table>
          <thead><tr><th>PHP Type or Parameter Name Pattern</th><th>Inferred Control</th><th>Notes</th></tr></thead>
          <tbody>
            <tr><td><code>bool $flag</code></td><td><code>checkbox</code></td><td>Always submitted as boolean (coerced on multipart forms too)</td></tr>
            <tr><td><code>int $n</code> / <code>float $x</code></td><td><code>number</code></td><td>Auto-sets <code>step="1"</code> for <code>int</code>, <code>step="any"</code> for <code>float</code></td></tr>
            <tr><td><code>array $payload</code></td><td><code>json</code> (<code>&lt;textarea&gt;</code>)</td><td>Validated and parsed with <code>JSON.parse()</code> before sending</td></tr>
            <tr><td><code>UploadedFile $file</code></td><td><code>file</code> / CSV Dropzone</td><td>Uses interactive CSV Dropzone on <code>Admin::IMPORT</code>, standard file input elsewhere</td></tr>
            <tr><td>Name contains <code>password</code>, <code>passwd</code>, <code>secret</code>, <code>token</code></td><td><code>password</code></td><td>Masked input</td></tr>
            <tr><td>Name contains <code>email</code></td><td><code>email</code></td><td>Email input</td></tr>
            <tr><td>Name matches <code>date</code>, <code>*_date</code>, <code>due_date</code>, <code>start_date</code>, <code>end_date</code></td><td><code>date</code></td><td>Native date picker</td></tr>
            <tr><td>Name matches <code>url</code>, <code>*_url</code>, <code>website</code>, <code>endpoint</code>, <code>webhook</code></td><td><code>url</code></td><td>URL input</td></tr>
            <tr><td>Name contains <code>body</code>, <code>content</code>, <code>description</code>, <code>notes</code>, <code>bio</code>, <code>message</code>, <code>reason</code>, <code>sql</code>, <code>json</code>, <code>payload</code>, <code>markdown</code>, <code>html</code></td><td><code>textarea</code></td><td>Full-width multi-line text area</td></tr>
            <tr><td>Anything else</td><td><code>text</code></td><td>Standard single-line text input</td></tr>
          </tbody>
        </table></div>
      </div>

      <div class="card">
        <div class="card-head"><span>Field Override Schema (fields: [...]) &amp; HTTP 422 Validation</span></div>
        <div class="pad">
          <div class="tbl-wrap" style="border:1px solid var(--border);border-radius:3px;margin-bottom:14px"><table>
            <thead><tr><th>Key</th><th>Type</th><th>Effect</th></tr></thead>
            <tbody>
              <tr><td><code>type</code></td><td><code>string</code></td><td>Force input type: <code>text</code>, <code>email</code>, <code>password</code>, <code>number</code>, <code>date</code>, <code>url</code>, <code>textarea</code>, <code>select</code>, <code>checkbox</code>, <code>json</code>, <code>file</code>.</td></tr>
              <tr><td><code>label</code></td><td><code>string</code></td><td>Custom field label (defaults to humanized parameter name).</td></tr>
              <tr><td><code>options</code></td><td><code>array</code></td><td>Turns the field into a <code>&lt;select&gt;</code> automatically. Accepts 3 formats: <code>['admin', 'member']</code>, <code>['SFL' => 'SprintFlow']</code>, or <code>[['value' => '1', 'label' => 'One']]</code>.</td></tr>
              <tr><td><code>placeholder</code> / <code>help</code></td><td><code>string</code></td><td>Input placeholder text and muted caption rendered below the control.</td></tr>
              <tr><td><code>default</code> / <code>required</code></td><td><code>mixed</code> / <code>bool</code></td><td>Override the PHP default value or required asterisk flag.</td></tr>
              <tr><td><code>min</code> / <code>max</code> / <code>step</code> / <code>rows</code></td><td><code>int|float|string</code></td><td>HTML numeric bounds/step or <code>&lt;textarea rows&gt;</code> height.</td></tr>
            </tbody>
          </table></div>
          <div class="doc-sub">${svgIcon('check', 14)}<span>Inline HTTP 422 Field Validation</span></div>
          <p class="muted" style="margin:0 0 8px">Admin forms render with <code>novalidate</code> so server-side <code>validate(...)</code> errors (HTTP <code>422</code> with <code>{errors: {field: [...]}}</code>) highlight the exact invalid fields inline without wiping user input:</p>
          ${docCodeBlock(`#[Admin(
    group: 'Users',
    type: Admin::FORM,
    title: 'Update Member Role',
    fields: [
        'userId' => ['label' => 'User ID', 'min' => 1, 'help' => 'Pick an ID from the table above'],
        'role'   => ['options' => ['admin' => 'Administrator', 'lead' => 'Team Lead', 'member' => 'Member']],
    ],
)]
#[Auth('admin')]
#[Route('/api/admin/users/{userId}/role', method: 'PATCH')]
function update_user_role(int $userId, string $role): array
{
    $clean = validate(
        ['userId' => $userId, 'role' => $role],
        ['userId' => 'required|int|min:1', 'role' => 'required|in:admin,lead,member'],
    );
    // ... update user and return JSON; sibling tables auto-refresh!
}`)}
        </div>
      </div>`;
  } else if (valid === 'csv') {
    content = `
      <div class="card">
        <div class="card-head"><span>Built-in CSV Import &amp; Export Workflow</span><span class="badge b-warn">Admin::IMPORT</span></div>
        <div class="pad">
          <p class="muted" style="margin-top:0">Declare an endpoint with <code>type: Admin::IMPORT</code> and an <code>UploadedFile $file</code> parameter to unlock the complete CSV import studio inside any group tab:</p>
          <div class="doc-flow">
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('download', 13)}<span>Download Template</span></div>
              <div class="doc-step-body">Declaring <code>columns: ['name', 'email', ...]</code> automatically enables a <strong>Download Template CSV</strong> button with pre-filled headers.</div>
            </div>
            <div class="doc-arrow">${svgIcon('arrow-right', 15)}</div>
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('upload', 13)}<span>Upload or Paste CSV</span></div>
              <div class="doc-step-body">Users can drag-and-drop a <code>.csv</code> file, browse disk, or switch to <strong>Paste CSV</strong> (converted to a <code>multipart/form-data</code> file upload automatically).</div>
            </div>
            <div class="doc-arrow">${svgIcon('arrow-right', 15)}</div>
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('spreadsheet', 13)}<span>Live Preview</span></div>
              <div class="doc-step-body">An RFC-4180 client-side parser previews up to 8 rows + row/column counts before anything touches the database.</div>
            </div>
            <div class="doc-arrow">${svgIcon('arrow-right', 15)}</div>
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('check', 13)}<span>Dry Run &amp; Sync</span></div>
              <div class="doc-step-body">Supports <code>bool $dryRun</code> validation passes, renders summary KPI cards + error tables, and auto-refreshes sibling tables.</div>
            </div>
          </div>
          <div class="doc-callout ok">
            <strong>Automatic Table Pairing:</strong> Whenever an <code>Admin::TABLE</code> and an <code>Admin::IMPORT</code> share the same <code>group</code>, the table toolbar automatically shows an <strong>Import CSV</strong> jump button right beside <strong>Export CSV</strong>.
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span>Production-Ready CSV Import Endpoint Recipe</span><span>POST /api/admin/users/import</span></div>
        <div class="pad">
          ${docCodeBlock(`<?php
namespace App\\Ui\\Api;

use Lyn\\Admin;
use Lyn\\Auth;
use Lyn\\Db\\Db;
use Lyn\\Http\\UploadedFile;
use Lyn\\Route;
use Lyn\\Validation\\ValidationError;

#[Admin(
    group: 'Users & Team',
    type: Admin::IMPORT,
    title: 'Import Members CSV',
    description: 'Bulk import accounts from a .csv file or pasted rows (supports Dry Run)',
    icon: 'upload',
    order: 4,
    columns: ['name', 'email', 'role', 'title'],
    submitLabel: 'Import CSV',
    fields: [
        'dryRun' => ['type' => 'checkbox', 'label' => 'Dry run (validate without saving)', 'default' => false],
    ],
)]
#[Auth('admin')]
#[Route('/api/admin/users/import', method: 'POST')]
function import_admin_users(UploadedFile $file, bool $dryRun = false): array
{
    $file->validate(maxBytes: 2_097_152, allowedExtensions: ['csv', 'txt'], field: 'file');

    // Strip UTF-8 BOM and split lines cleanly
    $raw = preg_replace('/^\\xEF\\xBB\\xBF/', '', $file->contents()) ?? $file->contents();
    $lines = preg_split('/\\r\\n|\\n|\\r/', trim($raw)) ?: [];
    if (count($lines) < 2) {
        throw new ValidationError(['file' => ['CSV must include a header row and at least one data row.']]);
    }

    $headers = array_map(static fn (string $h): string => strtolower(trim($h)), str_getcsv($lines[0], ',', '"', ''));
    $imported = 0;
    $skipped = 0;
    $created = [];
    $errors = [];

    for ($i = 1, $n = count($lines); $i < $n; $i++) {
        if (trim($lines[$i]) === '') {
            continue;
        }
        $cols = str_getcsv($lines[$i], ',', '"', '');
        $row = [];
        foreach ($headers as $idx => $key) {
            $row[$key] = trim((string) ($cols[$idx] ?? ''));
        }
        $name = $row['name'] ?? '';
        $email = strtolower($row['email'] ?? '');
        $role = $row['role'] ?: 'member';

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $skipped++;
            $errors[] = ['row' => $i + 1, 'email' => $email, 'reason' => 'Invalid name or email'];
            continue;
        }
        if (Db::table('users')->where('email', $email)->first() !== null) {
            $skipped++;
            $errors[] = ['row' => $i + 1, 'email' => $email, 'reason' => 'Email already exists'];
            continue;
        }

        $id = $dryRun ? null : (int) Db::table('users')->insertGetId([
            'name' => $name,
            'email' => $email,
            'role' => $role,
            'title' => $row['title'] ?: 'Member',
            'password_hash' => password_hash('changeme123', PASSWORD_DEFAULT),
        ]);
        $imported++;
        $created[] = ['row' => $i + 1, 'id' => $id, 'name' => $name, 'email' => $email, 'role' => $role];
    }

    // Scalars render as KPI cards; created/errors render as nested tables!
    return [
        'dryRun' => $dryRun,
        'totalRows' => $imported + $skipped,
        'imported' => $imported,
        'skipped' => $skipped,
        'created' => $created,
        'errors' => $errors,
    ];
}`)}
        </div>
      </div>`;
  } else if (valid === 'rbac') {
    content = `
      <div class="card">
        <div class="card-head"><span>Granular Access Control — Permission Objects, Roles &amp; User Groups</span><button class="btn sec sm" onclick="switchTab('rbac', 'roles')">${svgIcon('shield', 12)}<span>Open Access Control Tab</span></button></div>
        <div class="pad">
          <p class="muted" style="margin-top:0">Lyn supports fine-grained, zero-boilerplate RBAC where developers declare named <strong>Permission Objects</strong> directly in components and JSX, while administrators create <strong>Roles</strong>, check granular permissions on each role, and assign Roles to <strong>User Groups</strong> in the <strong>Access Control</strong> tab.</p>
          <div class="doc-flow">
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('key', 13)}<span>1. Permission Objects</span></div>
              <div class="doc-step-body">Auto-discovered from <code>&lt;div permission="key"&gt;</code>, <code>#[Permission('key')]</code>, <code>isAllowed('key')</code> / <code>is_allowed('key')</code>, or <code>Permissions::define()</code>.</div>
            </div>
            <div class="doc-arrow">${svgIcon('arrow-right', 15)}</div>
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('shield', 13)}<span>2. Admin Roles</span></div>
              <div class="doc-step-body">Admins create Roles (e.g. <em>Sprint Lead</em>, <em>Billing Ops</em>) and check individual Permission Objects or wildcards (<code>tasks.*</code>, <code>*</code>).</div>
            </div>
            <div class="doc-arrow">${svgIcon('arrow-right', 15)}</div>
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('users', 13)}<span>3. User Groups</span></div>
              <div class="doc-step-body">Admins create User Groups (e.g. <em>Engineering</em>), assign one or more Roles to the group, and add Users to the group.</div>
            </div>
            <div class="doc-arrow">${svgIcon('arrow-right', 15)}</div>
            <div class="doc-step">
              <div class="doc-step-title">${svgIcon('check', 13)}<span>4. SSR + Browser Eval</span></div>
              <div class="doc-step-body">Enforced server-side during SSR/endpoints AND hydrated via <code>&lt;meta name="lyn-permissions"&gt;</code> for reactive browser updates.</div>
            </div>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span>4 Ways Developers Define &amp; Enforce Permission Objects</span><span>Auto-discovered into Access Control</span></div>
        <div class="pad">
          <div class="doc-sub">${svgIcon('terminal', 14)}<span>1. JSX Element Tag &amp; Component Tag: &lt;div permission="key"&gt;</span></div>
          <p class="muted" style="margin:0 0 8px">Attach <code>permission="permission_key"</code> to any HTML element or component tag. Unauthorized elements are omitted cleanly from both SSR HTML and reactive browser renders (no <code>permission</code> attribute leaks to the DOM):</p>
          ${docCodeBlock(`// Guard any HTML tag or nested block
<div permission="tasks.delete" class="danger-zone">
    <button onClick={() => delete_task($task['id'])}>Delete Task</button>
</div>

// Guard a component tag directly
<SprintAnalyticsCard permission="analytics.view" projectId={$projectId} />

// Supports OR permissions ('a|b') and dynamic expressions
<div permission="tasks.edit|tasks.manage">...</div>`)}

          <div class="doc-sub">${svgIcon('layers', 14)}<span>2. Component / Endpoint Attribute: #[Permission('key')]</span></div>
          <p class="muted" style="margin:0 0 8px">Attach <code>#[Permission(...)]</code> to a component (skips render or returns <code>fallback:</code> when denied), page component, <code>#[Route]</code> endpoint, or RPC server function (returns HTTP 401/403):</p>
          ${docCodeBlock(`use Lyn\\Permission;

#[Permission('analytics.view', label: 'View Sprint Analytics', group: 'Analytics', description: 'Access burndown & velocity charts')]
function SprintAnalyticsCard(int $projectId): mixed
{
    return <section class="card">...</section>;
}`)}

          <div class="doc-sub">${svgIcon('form', 14)}<span>3. Top Component Body &amp; 4. JSX Flow: isAllowed() / is_allowed()</span></div>
          <p class="muted" style="margin:0 0 8px">Call <code>isAllowed('key')</code> or <code>is_allowed('key')</code> anywhere in the top PHP body of a component, inside JSX <code>{...}</code> expressions (both SSR and reactive JS!), or inside server functions:</p>
          ${docCodeBlock(`function TaskHeader(array $task): mixed
{
    // 3. Top component body
    $canManage = isAllowed('board.manage_columns');
    $canExport = is_allowed('tasks.export');

    return (
        <header>
            <h2>{$task['title']}</h2>
            {/* 4. Inline JSX flow (works in SSR and reactive client re-renders) */}
            {isAllowed('tasks.create') && <button onClick={openCreate}>New Task</button>}
            {is_allowed('tasks.export') ? <a href="/api/export">Export CSV</a> : <span class="muted">Read-only</span>}
            {$canManage && <button onClick={openColumns}>Configure Columns</button>}
        </header>
    );
}`)}

          <div class="doc-callout ok">
            <strong>Wildcards &amp; Programmatic API:</strong> Granting <code>*</code> allows every permission; granting <code>tasks.*</code> allows every key under <code>tasks.</code>. You can also register permissions or seed roles programmatically in <code>bootstrap.php</code> via <code>Permissions::define()</code>, <code>Permissions::createRole()</code>, and <code>Permissions::createUserGroup()</code>.
          </div>
        </div>
      </div>`;
  } else {
    content = `
      <div class="card">
        <div class="card-head"><span>Built-in Admin Routes &amp; Security Endpoints</span></div>
        <div class="tbl-wrap"><table>
          <thead><tr><th>Endpoint</th><th>Purpose</th><th>Protection</th></tr></thead>
          <tbody>
            <tr><td><code>GET ${esc(schema.prefix)}</code></td><td>Admin Console SPA (or Login page when unauthenticated)</td><td>Host allow-list + Auth/Guard + <code>no-store</code> + <code>X-Frame-Options: DENY</code></td></tr>
            <tr><td><code>GET ${esc(schema.prefix)}/login</code></td><td>Standalone Studio-styled Sign-In screen (+ Localhost Admin Picker in dev)</td><td>Host allow-list + Loopback check</td></tr>
            <tr><td><code>POST ${esc(schema.prefix)}/api/login</code></td><td>Email/username + password authentication</td><td><code>X-Lyn-Admin: 1</code> + Same-Origin + Rate Limit (<code>10 / 60s</code> per IP) + Session regeneration</td></tr>
            <tr><td><code>POST ${esc(schema.prefix)}/api/dev-login</code></td><td>One-click localhost sign-in for <code>admin</code>-role accounts</td><td><strong>Strictly disabled in production</strong> + this computer only (not through a tunnel or proxy that says who it connects for) + <code>localhost</code> Host + admin-role verification</td></tr>
            <tr><td><code>POST ${esc(schema.prefix)}/api/logout</code></td><td>Clears Admin &amp; <code>Lyn\\Auth</code> session</td><td><code>X-Lyn-Admin: 1</code> + Same-Origin</td></tr>
            <tr><td><code>GET ${esc(schema.prefix)}/api/schema</code></td><td>Returns groups, items, params, and session metadata</td><td><code>X-Lyn-Admin: 1</code> + Same-Origin + Auth/Guard + Per-item ability filter</td></tr>
            <tr><td><code>POST ${esc(schema.prefix)}/api/invoke</code></td><td>Invokes admin-only <code>.lyn</code> functions &amp; <code>Admin::register()</code> callables</td><td><code>X-Lyn-Admin: 1</code> + Same-Origin + Auth/Guard + Per-item ability + target <code>#[Auth]</code>/<code>#[RateLimit]</code>/<code>#[Middleware]</code></td></tr>
          </tbody>
        </table></div>
      </div>

      <div class="card">
        <div class="card-head"><span>Credential Priority, Localhost Picker &amp; Production Recipes</span><span>Fail-closed in production</span></div>
        <div class="pad">
          <div class="doc-sub">${svgIcon('key', 14)}<span>Login Verification Order</span></div>
          <ol style="margin:4px 0 14px;padding-left:20px;line-height:1.8">
            <li><strong>Custom <code>authenticate:</code> callback</strong> passed to <code>$app->admin(authenticate: fn ($email, $pw, $req) => ...)</code></li>
            <li><strong>Environment credentials</strong>: <code>LYN_ADMIN_PASSWORD_HASH</code> (preferred bcrypt/argon2id hash) or <code>LYN_ADMIN_PASSWORD</code> + optional <code>LYN_ADMIN_EMAIL</code> / <code>LYN_ADMIN_USER</code> (defaults to <code>admin</code>)</li>
            <li><strong>Database <code>users</code> table via <code>Lyn\\Auth</code></strong>: queries <code>Auth::tableName()</code> and verifies against <code>Auth::passwordColumn()</code> with constant-time dummy-hash protection</li>
          </ol>

          <div class="doc-callout warn">
            <strong>Localhost Dev Quick Admin Sign-In:</strong> At <code>localhost</code>, <code>127.0.0.1</code> or <code>[::1]</code> on your own computer, when <code>APP_ENV !== 'production'</code> and no password, ability, guard or authenticator is set, the login screen lists database accounts whose <code>role</code> is in <code>['admin', 'super', 'superadmin', 'super_admin', 'owner']</code> for one-click sign-in. Non-admin roles are excluded and rejected with 403, and the endpoint is completely disabled in production.
          </div>

          <div class="doc-sub">${svgIcon('shield', 14)}<span>Production Configuration (4 Supported Patterns)</span></div>
          <p class="muted" style="margin:0 0 8px">When <code>APP_ENV=production</code>, calling <code>$app->admin()</code> without <code>ability</code>, <code>guard</code>, <code>authenticate</code>, or <code>LYN_ADMIN_PASSWORD*</code> throws a <code>LogicException</code> (fail-closed):</p>
          ${docCodeBlock(`<?php
// Option 1: Gate with Lyn\\Auth ability + built-in login screen (recommended)
$app->admin(
    ability: 'admin',
    title: 'Acme Admin',
    allowedHosts: ['admin.acme.com'], // or set LYN_ADMIN_HOSTS=admin.acme.com in .env
);

// Option 2: Redirect guests to your app's own /login route instead of built-in login
$app->admin(ability: 'admin', builtInLogin: false);

// Option 3: Custom credential verifier + custom URL prefix
$app->admin(
    authenticate: static fn (string $email, string $pw): ?array => AuthService::verifyAdmin($email, $pw),
    prefix: '/internal/admin',
);

// Option 4: Environment-only admin login (no DB users table needed)
// In .env:
//   LYN_ADMIN_EMAIL=ops@acme.com
//   LYN_ADMIN_PASSWORD_HASH='$2y$12$...'   # php -r "echo password_hash('secret', PASSWORD_DEFAULT);"
$app->admin(title: 'Ops Console');`)}
        </div>
      </div>

      <div class="card">
        <div class="card-head"><span>Troubleshooting &amp; Common Gotchas</span><span>Quick Diagnostics</span></div>
        <div class="tbl-wrap"><table>
          <thead><tr><th>Symptom</th><th>Cause</th><th>Fix</th></tr></thead>
          <tbody>
            <tr><td><strong>Endpoint did not appear in Admin</strong></td><td>Path isn't under <code>/api/admin*</code>, name doesn't start with <code>admin_</code>, or it has no <code>#[Admin]</code> attribute (plain <code>.lyn</code> helpers without <code>#[Route]</code> require explicit <code>#[Admin]</code>).</td><td>Add <code>#[Admin(group: '...', type: Admin::TABLE)]</code> on the function, or check <code>autoDiscover</code> / <code>hidden: true</code>.</td></tr>
            <tr><td><strong>Table or Stats card did not auto-load</strong></td><td>One or more PHP parameters are required with no default value, so Lyn waits for user input first.</td><td>Provide a default (e.g. <code>string $project = 'SFL'</code>) or set <code>autoLoad: true</code> on <code>#[Admin]</code>.</td></tr>
            <tr><td><strong>Item visible in dev but missing in production</strong></td><td>Current signed-in user does not satisfy the item's <code>ability</code> or <code>#[Auth('...')]</code> gate.</td><td>Ensure the user passes <code>Auth::can($ability)</code>; per-item gates hide restricted items from <code>/api/schema</code> and block <code>/api/invoke</code> with 403.</td></tr>
            <tr><td><strong>CSV Import button missing on Table toolbar</strong></td><td>No <code>Admin::IMPORT</code> item exists in the same <code>group</code> as the <code>Admin::TABLE</code>.</td><td>Add a <code>POST</code> endpoint with <code>type: Admin::IMPORT</code> in the exact same <code>group:</code> name.</td></tr>
            <tr><td><strong>CSV Import returns type error on <code>bool $dryRun</code></strong></td><td>Endpoint uses non-standard type or raw <code>$_POST</code> parsing.</td><td>Type-hint <code>UploadedFile $file, bool $dryRun = false</code> directly — <code>Endpoints::call()</code> automatically coerces multipart strings to PHP <code>bool</code>/<code>int</code>/<code>float</code>.</td></tr>
            <tr><td><strong><code>$app->admin()</code> throws <code>LogicException</code> in prod</strong></td><td>Fail-closed guard prevents unauthenticated admin consoles when <code>APP_ENV=production</code>.</td><td>Pass <code>ability:</code>, <code>authenticate:</code>, or <code>guard:</code>, or set <code>LYN_ADMIN_PASSWORD_HASH</code> in <code>.env</code>.</td></tr>
            <tr><td><strong>403 "Untrusted Host" on staging/custom domain</strong></td><td>Host header isn't in <code>allowedHosts</code> or <code>LYN_ADMIN_HOSTS</code>.</td><td>Pass <code>allowedHosts: ['staging.example.com']</code> or set <code>LYN_ADMIN_HOSTS</code> in <code>.env</code>.</td></tr>
          </tbody>
        </table></div>
      </div>`;
  }

  const pager = `<div class="doc-pager">
    <div>${prevSec ? `<button class="btn sec" onclick="switchTab('docs', ${jsArg(prevSec.id)})">${svgIcon('arrow-left', 13)}<span>Previous: ${esc(prevSec.label)}</span></button>` : ''}</div>
    <div>${nextSec ? `<button class="btn" onclick="switchTab('docs', ${jsArg(nextSec.id)})"><span>Next: ${esc(nextSec.label)}</span>${svgIcon('arrow-right', 13)}</button>` : ''}</div>
  </div>`;

  const matchBar = q
    ? `<div class="doc-callout" style="margin-top:0;display:flex;align-items:center;gap:8px;flex-wrap:wrap"><strong>Matching guides (${visibleSections.length}):</strong>${visibleSections.length ? visibleSections.map(s => `<button class="btn ${valid === s.id ? '' : 'sec'} sm" onclick="switchTab('docs', ${jsArg(s.id)})">${svgIcon(s.icon, 12)}<span>${esc(s.label)}</span></button>`).join('') : '<span class="muted">No sections matched "' + esc(docsQuery) + '".</span>'}</div>`
    : '';

  document.getElementById('admin-main').innerHTML = `
    <h1>
      <span class="h1-title">${svgIcon('book', 18)}<span>Lyn Admin Documentation</span> <span class="badge b-attr">${esc(schema.prefix)} · ${DOC_SECTIONS.length} guides</span></span>
      <div class="row">
        <label for="docs-search" class="muted" style="font-size:12px">Find topic</label>
        <input id="docs-search" name="docs-search" value="${esc(docsQuery)}" placeholder="Search docs (csv, rbac, icons...)" style="width:220px" oninput="docsQuery=this.value;renderDocs(${jsArg(valid)})">
        <button class="btn sec" onclick="switchTab('overview', null)">${svgIcon('arrow-left', 13)}<span>Overview</span></button>
      </div>
    </h1>
    ${matchBar}
    ${content}
    ${pager}`;

  const dsEl = document.getElementById('docs-search');
  if (dsEl && docsQuery) {
    dsEl.focus();
    dsEl.setSelectionRange(docsQuery.length, docsQuery.length);
  }
}
window.renderDocs = renderDocs;

function toggleGroupDocs(slug) {
  groupDocsOpen[slug] = !groupDocsOpen[slug];
  renderGroup(slug);
}
window.toggleGroupDocs = toggleGroupDocs;

function renderGroupDocsCard(group, items) {
  const uniqueTypes = [...new Set(items.map(it => it.type))];
  const typeDocTarget = t => (t === 'import' ? 'csv' : (t === 'form' ? 'fields' : 'types'));
  const rows = items.map(it => `<tr>
    <td><strong><a href="javascript:void(0)" onclick="openItem(${jsArg(it.id)})">${esc(it.title)}</a></strong></td>
    <td>${discoveryBadge(it.discovery)}</td>
    <td><span class="badge ${typeBadgeClass(it.type)}">${esc(it.type)}</span></td>
    <td>${it.autoLoad ? '<span class="badge b-get">Auto</span>' : '<span class="badge b-attr">On submit</span>'}</td>
    <td>${transportBadge(it)}</td>
    <td><code>${esc(it.source || '—')}</code></td>
  </tr>`).join('');

  const groupIconVal = group.icon || 'folder';
  const groupSnippet = `// bootstrap.php — Tab configuration for "${group.name}"\nAdmin::group(${JSON.stringify(group.name)}, icon: ${JSON.stringify(groupIconVal)}, order: ${Number(group.order ?? 100)}, description: ${JSON.stringify(group.description || '')});\n\n// Add another endpoint or admin-only RPC to this tab:\n#[Admin(group: ${JSON.stringify(group.name)}, type: Admin::TABLE, title: 'New Panel', order: ${(items.length + 1) * 10})]\n#[Route('/api/admin/${group.slug}/example')]\nfunction example_${group.slug.replace(/[^a-z0-9]+/g, '_')}(): array { return ['items' => []]; }`;

  return `<div class="card" id="group-docs-${esc(group.slug)}" style="border-top:3px solid var(--accent)">
    <div class="card-head">
      <span class="card-title">${svgIcon('book', 14)}<span>Tab Docs — How "${esc(group.name)}" Appears in ${esc(schema.prefix)}</span></span>
      <div class="row" style="gap:6px">
        <button class="btn sec sm" onclick="switchTab('docs', 'discovery')">${svgIcon('layers', 12)}<span>Discovery Guide</span></button>
        <button class="btn sec sm" onclick="switchTab('docs', 'quickstart')">${svgIcon('book', 12)}<span>Full Admin Docs</span></button>
        <button class="btn sec sm" onclick="toggleGroupDocs(${jsArg(group.slug)})">Hide</button>
      </div>
    </div>
    <div class="pad">
      <p class="muted" style="margin-top:0">This tab collects all <strong>${items.length}</strong> discovered item${items.length === 1 ? '' : 's'} assigned to <code>group: ${esc(JSON.stringify(group.name))}</code> (tab order <code>${esc(group.order)}</code>, icon <code>${esc(groupIconVal)}</code>). Mutations (<code>form</code>, <code>action</code>, <code>import</code>) in this tab automatically refresh sibling auto-loaded panels on success.</p>
      <div class="row" style="gap:6px;margin-bottom:12px">
        <span class="muted" style="font-size:12px">Panel types in this tab:</span>
        ${uniqueTypes.map(t => `<button class="btn sec sm" onclick="switchTab('docs', ${jsArg(typeDocTarget(t))})">${svgIcon(t, 12)}<span>${esc(t.toUpperCase())} docs</span></button>`).join('')}
      </div>
      <div class="tbl-wrap" style="border:1px solid var(--border);border-radius:3px;margin-bottom:12px"><table>
        <thead><tr><th>Panel</th><th>Discovered Via</th><th>Type</th><th>Load</th><th>Transport</th><th>Source</th></tr></thead>
        <tbody>${rows}</tbody>
      </table></div>
      ${docCodeBlock(groupSnippet)}
    </div>
  </div>`;
}

function visibleGroupItems(slug) {
  const all = (schema.items || []).filter(x => x.groupSlug === slug);
  if (activeSub && activeSub.startsWith('item:')) {
    const id = activeSub.slice(5);
    const match = all.find(x => x.id === id);
    return match ? [match] : all;
  }
  return all;
}

function renderGroup(slug) {
  const group = (schema.groups || []).find(g => g.slug === slug);
  if (!group) {
    switchTab('overview', null);
    return;
  }
  const allItems = (schema.items || []).filter(x => x.groupSlug === slug);
  const focusedId = activeSub && activeSub.startsWith('item:') ? activeSub.slice(5) : null;
  const docsVisible = !!groupDocsOpen[slug];

  let side = `
    <div class="side-group">${esc(group.name)}</div>
    <button class="nav ${!focusedId ? 'active' : ''}" onclick="switchTab(${jsArg(slug)}, null)">
      <span class="nav-label">${groupIcon(group, 14)}<span>All in ${esc(group.name)}</span></span>
      <span class="nav-count">${allItems.length}</span>
    </button>
    <div class="side-group">Endpoints &amp; RPCs</div>
  `;
  for (const it of allItems) {
    side += `<button class="nav ${focusedId === it.id ? 'active' : ''}" onclick="switchTab(${jsArg(slug)}, ${jsArg('item:' + it.id)})" title="${esc(it.title)}">
      <span class="nav-label">${itemIcon(it, 13)}<span>${esc(it.title)}</span></span>
      <span class="nav-count">${esc(shortType(it.type))}</span>
    </button>`;
  }
  renderSidebar(side, null, slug);

  const shown = focusedId ? allItems.filter(x => x.id === focusedId) : allItems;
  const headerRight = `
    <button class="btn sec" id="btn-tab-docs" onclick="toggleGroupDocs(${jsArg(slug)})">${svgIcon('book', 13)}<span>${docsVisible ? 'Hide Tab Docs' : 'Tab Docs'}</span></button>
    ${focusedId
      ? `<button class="btn sec" onclick="switchTab(${jsArg(slug)}, null)">${svgIcon('arrow-left', 13)}<span>All in ${esc(group.name)}</span></button>`
      : `<button class="btn sec" onclick="refreshActive()">${svgIcon('refresh', 13)}<span>Refresh Group</span></button>`}`;

  document.getElementById('admin-main').innerHTML = `
    <h1>
      <span class="h1-title">${groupIcon(group, 18)}<span>${esc(group.name)}${focusedId && shown[0] ? ' / ' + esc(shown[0].title) : ''}</span></span>
      <div class="row">${headerRight}</div>
    </h1>
    ${!focusedId && group.description ? `<p class="muted" style="margin:-10px 0 16px">${esc(group.description)}</p>` : ''}
    ${docsVisible ? renderGroupDocsCard(group, shown) : ''}
    <div id="group-cards">${shown.map(it => `<div id="card-wrap-${cssId(it.id)}"></div>`).join('')}</div>`;

  for (const it of shown) {
    renderItemCard(it);
    const st = stOf(it.id);
    if (it.autoLoad && st.result === undefined && !st.loading && st.error === null) {
      executeItem(it.id, false);
    }
  }
}

// --- ACCESS CONTROL (RBAC: PERMISSION OBJECTS, ROLES, USER GROUPS, INSPECTOR) ---
function setRbacFlash(ok, text) {
  rbacFlash = { ok, text };
}

async function loadRbac(force = false) {
  if (rbacData && !force) return;
  rbacLoading = true;
  renderRbacView();
  const res = await adminApi('rbac');
  rbacLoading = false;
  if (!res.ok || !res.data || res.data.ok === false) {
    rbacData = { dbAvailable: false, permissions: [], roles: [], groups: [], users: [], error: (res.data && res.data.error) || ('HTTP ' + res.status) };
  } else {
    rbacData = res.data;
    if (schema) {
      schema.rbacSummary = {
        permissions: (rbacData.permissions || []).length,
        roles: (rbacData.roles || []).length,
        groups: (rbacData.groups || []).length,
      };
      renderTopTabs();
    }
    if (!rbacSelectedRoleId && (rbacData.roles || []).length) {
      rbacSelectedRoleId = rbacData.roles[0].id;
    } else if (rbacSelectedRoleId && !(rbacData.roles || []).some(r => r.id === rbacSelectedRoleId)) {
      rbacSelectedRoleId = (rbacData.roles || []).length ? rbacData.roles[0].id : null;
    }
    rbacDraftRoleId = null;
    if (!rbacInspectUserId && (rbacData.users || []).length) {
      rbacInspectUserId = String(rbacData.users[0].id);
    }
  }
  renderRbacView();
}

function renderRbac(sub = 'roles') {
  const validSub = ['roles', 'groups', 'permissions', 'inspect'].includes(sub) ? sub : 'roles';
  activeSub = validSub;
  if (!rbacData && !rbacLoading) {
    loadRbac(true);
    return;
  }
  renderRbacView();
}
window.renderRbac = renderRbac;

function rbacSourceLabel(src) {
  if (src.tag) return src.tag;
  if (src.kind === 'jsx_tag') return '<tag permission>';
  if (src.kind === 'jsx_component') return '<Component permission>';
  if (src.kind === 'jsx_flow') return 'JSX flow';
  if (src.kind === 'component_body') return 'component body';
  if (src.kind === 'component_attr') return '#[Permission]';
  return src.kind || 'defined';
}

function rbacPermMatches(grants, needed) {
  const n = String(needed || '').trim().toLowerCase();
  for (const raw of (grants || [])) {
    const g = String(raw || '').trim().toLowerCase();
    if (!g) continue;
    if (g === '*' || g === n) return true;
    if (g.endsWith('.*') && n.startsWith(g.slice(0, -1))) return true;
    if (g.endsWith(':*') && n.startsWith(g.slice(0, -1))) return true;
  }
  return false;
}

function renderRbacView() {
  const sub = ['roles', 'groups', 'permissions', 'inspect'].includes(activeSub) ? activeSub : 'roles';
  const data = rbacData || { dbAvailable: true, permissions: [], roles: [], groups: [], users: [] };
  const perms = data.permissions || [];
  const roles = data.roles || [];
  const groups = data.groups || [];
  const users = data.users || [];

  const side = `
    <div class="side-group">Access Control</div>
    <button class="nav ${sub === 'roles' ? 'active' : ''}" onclick="switchTab('rbac', 'roles')">
      <span class="nav-label">${svgIcon('shield', 14)}<span>Roles &amp; Permissions</span></span>
      <span class="nav-count">${roles.length}</span>
    </button>
    <button class="nav ${sub === 'groups' ? 'active' : ''}" onclick="switchTab('rbac', 'groups')">
      <span class="nav-label">${svgIcon('users', 14)}<span>User Groups</span></span>
      <span class="nav-count">${groups.length}</span>
    </button>
    <button class="nav ${sub === 'permissions' ? 'active' : ''}" onclick="switchTab('rbac', 'permissions')">
      <span class="nav-label">${svgIcon('key', 14)}<span>Permission Objects</span></span>
      <span class="nav-count">${perms.length}</span>
    </button>
    <button class="nav ${sub === 'inspect' ? 'active' : ''}" onclick="switchTab('rbac', 'inspect')">
      <span class="nav-label">${svgIcon('detail', 14)}<span>Access Inspector</span></span>
    </button>
  `;
  renderSidebar(side, null, null);

  if (rbacLoading && !rbacData) {
    document.getElementById('admin-main').innerHTML = `
      <h1><span class="h1-title">${svgIcon('shield', 18)}<span>Access Control</span></span></h1>
      <div class="card"><div class="pad muted">Loading Permission Objects, Roles, and User Groups...</div></div>`;
    return;
  }

  const flashHtml = rbacFlash
    ? `<div class="status-banner ${rbacFlash.ok ? 'ok' : 'err'}"><span style="display:inline-flex;align-items:center;gap:6px">${svgIcon(rbacFlash.ok ? 'check' : 'alert', 14)}<span>${esc(rbacFlash.text)}</span></span><button class="btn sec sm" onclick="rbacFlash=null;renderRbacView()">Dismiss</button></div>`
    : '';
  const dbWarn = !data.dbAvailable
    ? `<div class="doc-callout warn"><strong>Database not connected:</strong> Discovered Permission Objects from <code>.lyn</code> files are shown read-only. Connect a database via <code>Db::connect()</code> to create Roles and User Groups.</div>`
    : '';

  const statsHtml = `
    <div class="grid">
      <div class="stat"><div class="label">Permission Objects</div><div class="val">${perms.length}</div></div>
      <div class="stat"><div class="label">Roles</div><div class="val">${roles.length}</div></div>
      <div class="stat"><div class="label">User Groups</div><div class="val">${groups.length}</div></div>
      <div class="stat"><div class="label">Users</div><div class="val">${users.length}</div></div>
    </div>`;

  let body = '';
  if (sub === 'roles') {
    const activeRole = roles.find(r => r.id === rbacSelectedRoleId) || roles[0] || null;
    if (activeRole && !rbacLoading) rbacSelectedRoleId = activeRole.id;

    // Group permission objects by category
    const pq = rbacPermQuery.trim().toLowerCase();
    const filteredPerms = pq
      ? perms.filter(p => [p.key, p.label, p.category, p.description].join(' ').toLowerCase().includes(pq))
      : perms;
    const byCat = {};
    for (const p of filteredPerms) {
      const cat = p.category || 'General';
      if (!byCat[cat]) byCat[cat] = [];
      byCat[cat].push(p);
    }
    const catNames = Object.keys(byCat).sort();

    let editorHtml = '';
    if (activeRole) {
      if (rbacDraftRoleId !== activeRole.id) {
        rbacDraftRoleId = activeRole.id;
        rbacDraftPerms = new Set(activeRole.permissions || []);
      }
      const grantedSet = rbacDraftPerms;
      const hasWildcard = grantedSet.has('*');
      const isConfirming = rbacConfirmDelete === 'role:' + activeRole.id;

      const matrixHtml = catNames.length
        ? catNames.map(cat => {
            const cPerms = byCat[cat];
            return `<div class="perm-cat">
              <div class="perm-cat-head">
                <span>${esc(cat)} <span class="muted">(${cPerms.length})</span></span>
                <div class="row" style="gap:6px">
                  <button type="button" class="btn sec sm" onclick="rbacToggleCategory(${jsArg(cat)}, true)">Select All</button>
                  <button type="button" class="btn sec sm" onclick="rbacToggleCategory(${jsArg(cat)}, false)">Clear</button>
                </div>
              </div>
              <div class="perm-grid">${cPerms.map(p => {
                const checked = grantedSet.has(p.key);
                const srcTags = (p.sources || []).slice(0, 2).map(s => `<span class="badge b-attr">${esc(rbacSourceLabel(s))}</span>`).join('');
                return `<label class="perm-check ${checked ? 'checked' : ''}" data-perm-cat="${esc(cat)}">
                  <input type="checkbox" name="role_perm" value="${esc(p.key)}" ${checked ? 'checked' : ''} onchange="rbacTogglePerm(${jsArg(p.key)}, this.checked, this)">
                  <span class="perm-meta">
                    <span class="perm-key">${esc(p.key)}</span>
                    <span class="perm-lbl">${esc(p.label)}</span>
                    ${srcTags ? `<span class="perm-srcs">${srcTags}</span>` : ''}
                  </span>
                </label>`;
              }).join('')}</div>
            </div>`;
          }).join('')
        : `<div class="muted" style="padding:12px 0">No permission objects match. Add <code>&lt;div permission="key"&gt;</code> or <code>isAllowed('key')</code> in a <code>.lyn</code> component, or define a custom permission object in the Permission Objects tab.</div>`;

      editorHtml = `<div class="card">
        <div class="card-head">
          <span class="card-title">${svgIcon('shield', 14)}<span>Edit Role: ${esc(activeRole.name)}</span> <span class="badge b-attr">${esc(activeRole.slug)}</span></span>
          <span class="muted">${activeRole.permissionCount} permission${activeRole.permissionCount === 1 ? '' : 's'} · ${activeRole.groupCount} user group${activeRole.groupCount === 1 ? '' : 's'}</span>
        </div>
        <div class="pad">
          <form id="rbac-edit-role-form" onsubmit="event.preventDefault();rbacSaveRole(${activeRole.id})">
            <div class="form-grid">
              <div class="field">
                <label for="edit-role-name">Role Name <span class="req">*</span></label>
                <input id="edit-role-name" name="name" value="${esc(activeRole.name)}" required>
              </div>
              <div class="field">
                <label for="edit-role-slug">Slug</label>
                <input id="edit-role-slug" name="slug" value="${esc(activeRole.slug)}">
              </div>
              <div class="field full">
                <label for="edit-role-desc">Description</label>
                <input id="edit-role-desc" name="description" value="${esc(activeRole.description || '')}" placeholder="Describe what this role can do...">
              </div>
            </div>

            <div class="row" style="justify-content:space-between;margin:14px 0 10px">
              <strong style="font-size:13px">Granular Permission Objects</strong>
              <input id="rbac-perm-search" value="${esc(rbacPermQuery)}" placeholder="Filter permission keys..." style="width:220px" oninput="rbacPermQuery=this.value;renderRbacView()">
            </div>

            <label class="perm-check ${hasWildcard ? 'checked' : ''}" style="margin-bottom:12px">
              <input type="checkbox" name="role_perm" value="*" ${hasWildcard ? 'checked' : ''} onchange="rbacTogglePerm('*', this.checked, this)">
              <span class="perm-meta">
                <span class="perm-key">* (Full Wildcard Access)</span>
                <span class="perm-lbl">Grants every current and future Permission Object automatically (recommended for super-admin roles).</span>
              </span>
            </label>

            ${matrixHtml}

            <div class="row" style="justify-content:space-between;margin-top:14px">
              <div class="row">
                <button type="submit" class="btn" ${!data.dbAvailable ? 'disabled' : ''}>${svgIcon('check', 13)}<span>Save Role &amp; Permissions</span></button>
                <button type="button" class="btn sec" onclick="switchTab('rbac', 'groups')">${svgIcon('users', 13)}<span>Assign to User Groups</span></button>
              </div>
              <button type="button" class="btn danger sm" ${!data.dbAvailable ? 'disabled' : ''} onclick="rbacConfirmDelete=${jsArg('role:' + activeRole.id)};renderRbacView()">Delete Role</button>
            </div>
            ${isConfirming ? `<div class="confirm-bar">
              <span style="display:inline-flex;align-items:center;gap:6px">${svgIcon('alert', 14)}<span>Delete role "${esc(activeRole.name)}" and remove it from all user groups?</span></span>
              <div class="row">
                <button type="button" class="btn danger sm" onclick="rbacDeleteRole(${activeRole.id})">Confirm Delete</button>
                <button type="button" class="btn sec sm" onclick="rbacConfirmDelete=null;renderRbacView()">Cancel</button>
              </div>
            </div>` : ''}
          </form>
        </div>
      </div>`;
    }

    body = `
      <div class="card">
        <div class="card-head"><span>Create Role</span><span>Admin-defined granular role</span></div>
        <div class="pad">
          <form id="rbac-create-role-form" onsubmit="event.preventDefault();rbacCreateRole()">
            <div class="form-grid">
              <div class="field">
                <label for="new-role-name">Role Name <span class="req">*</span></label>
                <input id="new-role-name" name="name" placeholder="e.g. Sprint Auditor" required>
              </div>
              <div class="field">
                <label for="new-role-slug">Slug (optional)</label>
                <input id="new-role-slug" name="slug" placeholder="e.g. sprint_auditor">
              </div>
              <div class="field">
                <label for="new-role-desc">Description</label>
                <input id="new-role-desc" name="description" placeholder="Read-only analytics & audit export">
              </div>
              <div class="field inline-check">
                <input type="checkbox" id="new-role-wildcard" name="wildcard">
                <label for="new-role-wildcard">Grant Full Access (*)</label>
              </div>
            </div>
            <button type="submit" class="btn" ${!data.dbAvailable ? 'disabled' : ''}>${svgIcon('shield', 13)}<span>Create Role</span></button>
          </form>
        </div>
      </div>

      ${roles.length ? `<div class="role-pills">${roles.map(r => `<button type="button" class="role-pill ${activeRole && activeRole.id === r.id ? 'active' : ''}" onclick="rbacSelectedRoleId=${r.id};rbacConfirmDelete=null;renderRbacView()">${svgIcon('shield', 12)}<span>${esc(r.name)}</span><span class="top-count">${r.permissions.includes('*') ? '*' : r.permissionCount}</span></button>`).join('')}</div>` : '<div class="card"><div class="pad muted">No roles created yet. Create your first role above to configure granular permissions.</div></div>'}
      ${editorHtml}`;
  } else if (sub === 'groups') {
    const groupCards = groups.map(g => {
      const assignedRoles = new Set(g.roleIds || []);
      const memberSet = new Set((g.memberIds || []).map(String));
      const isConfirming = rbacConfirmDelete === 'group:' + g.id;
      const effBadges = (g.effectivePermissions || []).length
        ? (g.effectivePermissions || []).map(k => `<span class="badge b-get">${esc(k)}</span>`).join('')
        : '<span class="muted" style="font-size:12px">No permissions yet — assign at least one role below.</span>';

      return `<div class="card">
        <div class="card-head">
          <span class="card-title">${svgIcon('users', 14)}<span>${esc(g.name)}</span> <span class="badge b-attr">${esc(g.slug)}</span></span>
          <span class="muted">${(g.roles || []).length} role${(g.roles || []).length === 1 ? '' : 's'} · ${g.memberCount} member${g.memberCount === 1 ? '' : 's'}</span>
        </div>
        <div class="pad">
          <form id="rbac-group-form-${g.id}" onsubmit="event.preventDefault();rbacSaveGroup(${g.id})">
            <div class="form-grid">
              <div class="field">
                <label for="grp-name-${g.id}">Group Name <span class="req">*</span></label>
                <input id="grp-name-${g.id}" name="name" value="${esc(g.name)}" required>
              </div>
              <div class="field">
                <label for="grp-desc-${g.id}">Description</label>
                <input id="grp-desc-${g.id}" name="description" value="${esc(g.description || '')}" placeholder="Team or department scope">
              </div>
            </div>

            <div class="doc-sub" style="font-size:12px">${svgIcon('shield', 13)}<span>Assigned Roles (Granular Access Control)</span></div>
            <div class="perm-grid" style="padding:8px 0 12px">${roles.length ? roles.map(r => {
              const checked = assignedRoles.has(r.id);
              return `<label class="perm-check ${checked ? 'checked' : ''}">
                <input type="checkbox" name="group_role" value="${r.id}" ${checked ? 'checked' : ''} onchange="this.closest('.perm-check').classList.toggle('checked', this.checked)">
                <span class="perm-meta">
                  <span class="perm-key">${esc(r.name)} <span class="muted">(${esc(r.slug)})</span></span>
                  <span class="perm-lbl">${r.permissions.includes('*') ? 'Full Access (*)' : r.permissionCount + ' permission object' + (r.permissionCount === 1 ? '' : 's')}</span>
                </span>
              </label>`;
            }).join('') : '<div class="muted">Create roles in Roles &amp; Permissions first.</div>'}</div>

            <div class="doc-sub" style="font-size:12px">${svgIcon('users', 13)}<span>Group Members</span></div>
            <div class="perm-grid" style="padding:8px 0 12px">${users.length ? users.map(u => {
              const checked = memberSet.has(String(u.id));
              return `<label class="perm-check ${checked ? 'checked' : ''}">
                <input type="checkbox" name="group_member" value="${esc(u.id)}" ${checked ? 'checked' : ''} onchange="this.closest('.perm-check').classList.toggle('checked', this.checked)">
                <span class="perm-meta">
                  <span class="perm-key">${esc(u.name)}</span>
                  <span class="perm-lbl">${esc(u.email || ('#' + u.id))}${u.role ? ' · ' + esc(u.role) : ''}</span>
                </span>
              </label>`;
            }).join('') : '<div class="muted">No user accounts found in database.</div>'}</div>

            <div style="margin-bottom:12px">
              <div class="muted" style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;margin-bottom:4px">Effective Group Permissions</div>
              <div class="badge-list">${effBadges}</div>
            </div>

            <div class="row" style="justify-content:space-between">
              <button type="submit" class="btn" ${!data.dbAvailable ? 'disabled' : ''}>${svgIcon('check', 13)}<span>Save User Group</span></button>
              <button type="button" class="btn danger sm" ${!data.dbAvailable ? 'disabled' : ''} onclick="rbacConfirmDelete=${jsArg('group:' + g.id)};renderRbacView()">Delete Group</button>
            </div>
            ${isConfirming ? `<div class="confirm-bar">
              <span style="display:inline-flex;align-items:center;gap:6px">${svgIcon('alert', 14)}<span>Delete user group "${esc(g.name)}"?</span></span>
              <div class="row">
                <button type="button" class="btn danger sm" onclick="rbacDeleteGroup(${g.id})">Confirm Delete</button>
                <button type="button" class="btn sec sm" onclick="rbacConfirmDelete=null;renderRbacView()">Cancel</button>
              </div>
            </div>` : ''}
          </form>
        </div>
      </div>`;
    }).join('') || '<div class="card"><div class="pad muted">No user groups created yet. Create a user group above and assign roles to it.</div></div>';

    body = `
      <div class="card">
        <div class="card-head"><span>Create User Group</span><span>Assign granular roles to groups of users</span></div>
        <div class="pad">
          <form id="rbac-create-group-form" onsubmit="event.preventDefault();rbacCreateGroup()">
            <div class="form-grid">
              <div class="field">
                <label for="new-grp-name">User Group Name <span class="req">*</span></label>
                <input id="new-grp-name" name="name" placeholder="e.g. Engineering Leads" required>
              </div>
              <div class="field">
                <label for="new-grp-slug">Slug (optional)</label>
                <input id="new-grp-slug" name="slug" placeholder="e.g. engineering_leads">
              </div>
              <div class="field full">
                <label for="new-grp-desc">Description</label>
                <input id="new-grp-desc" name="description" placeholder="Users with sprint management and release permissions">
              </div>
            </div>
            ${roles.length ? `<div style="margin-bottom:10px">
              <div class="muted" style="font-size:12px;margin-bottom:6px">Initial Roles</div>
              <div class="row" style="gap:10px">${roles.map(r => `<label style="display:inline-flex;align-items:center;gap:5px;font-size:12px;cursor:pointer"><input type="checkbox" name="init_role" value="${r.id}"><span>${esc(r.name)}</span></label>`).join('')}</div>
            </div>` : ''}
            <button type="submit" class="btn" ${!data.dbAvailable ? 'disabled' : ''}>${svgIcon('users', 13)}<span>Create User Group</span></button>
          </form>
        </div>
      </div>
      ${groupCards}`;
  } else if (sub === 'permissions') {
    const pq = rbacPermQuery.trim().toLowerCase();
    const filteredPerms = pq
      ? perms.filter(p => [p.key, p.label, p.category, p.description].join(' ').toLowerCase().includes(pq))
      : perms;

    const rows = filteredPerms.map(p => {
      const assignedRoles = roles.filter(r => rbacPermMatches(r.permissions, p.key));
      const srcHtml = (p.sources || []).map(s => {
        const loc = s.file ? `${s.file}${s.line ? ':' + s.line : ''}` : '';
        return `<div style="margin-bottom:3px"><span class="badge b-attr">${esc(rbacSourceLabel(s))}</span>${s.component ? ` <code>${esc(s.component)}</code>` : ''}${loc ? ` <span class="muted" style="font-size:11px">${esc(loc)}</span>` : ''}</div>`;
      }).join('') || '<span class="muted">—</span>';
      const roleBadges = assignedRoles.length
        ? assignedRoles.map(r => `<span class="badge b-get">${esc(r.name)}</span>`).join(' ')
        : '<span class="muted">Unassigned</span>';
      return `<tr>
        <td><code>${esc(p.key)}</code></td>
        <td><span class="badge b-post">${esc(p.category)}</span></td>
        <td><strong>${esc(p.label)}</strong>${p.description ? `<div class="muted" style="font-size:12px">${esc(p.description)}</div>` : ''}</td>
        <td>${srcHtml}</td>
        <td>${roleBadges}</td>
        <td style="text-align:right">${p.isCustom ? `<button class="btn danger sm" onclick="rbacDeletePermission(${jsArg(p.key)})">Remove</button>` : '<span class="muted" style="font-size:11px">Code</span>'}</td>
      </tr>`;
    }).join('') || '<tr><td colspan="6" class="muted">No permission objects discovered yet.</td></tr>';

    body = `
      <div class="card">
        <div class="card-head">
          <span>Discovered &amp; Custom Permission Objects</span>
          <div class="row" style="gap:8px">
            <input id="rbac-perm-search" value="${esc(rbacPermQuery)}" placeholder="Filter keys, labels..." style="width:200px" oninput="rbacPermQuery=this.value;renderRbacView()">
            <span>${filteredPerms.length} shown</span>
          </div>
        </div>
        <div class="tbl-wrap"><table>
          <thead><tr><th>Permission Key</th><th>Category</th><th>Label</th><th>Defined In (Components / JSX / Flow)</th><th>Granted By Roles</th><th></th></tr></thead>
          <tbody>${rows}</tbody>
        </table></div>
      </div>

      <div class="card">
        <div class="card-head"><span>Define Custom Permission Object</span><span>Optional manual permission key</span></div>
        <div class="pad">
          <form id="rbac-create-perm-form" onsubmit="event.preventDefault();rbacCreatePermission()">
            <div class="form-grid">
              <div class="field">
                <label for="new-perm-key">Permission Key <span class="req">*</span></label>
                <input id="new-perm-key" name="key" placeholder="e.g. billing.export_invoices" required>
              </div>
              <div class="field">
                <label for="new-perm-label">Label</label>
                <input id="new-perm-label" name="label" placeholder="Export Billing Invoices">
              </div>
              <div class="field">
                <label for="new-perm-cat">Category</label>
                <input id="new-perm-cat" name="category" placeholder="Billing">
              </div>
              <div class="field">
                <label for="new-perm-desc">Description</label>
                <input id="new-perm-desc" name="description" placeholder="Allow downloading invoice CSV reports">
              </div>
            </div>
            <button type="submit" class="btn" ${!data.dbAvailable ? 'disabled' : ''}>${svgIcon('key', 13)}<span>Save Permission Object</span></button>
          </form>
        </div>
      </div>`;
  } else {
    // Effective Access Inspector
    const selUid = rbacInspectUserId || (users[0] ? String(users[0].id) : '');
    const userOptions = users.map(u => `<option value="${esc(u.id)}" ${String(u.id) === String(selUid) ? 'selected' : ''}>${esc(u.name)} (${esc(u.email || '#' + u.id)}${u.role ? ' · ' + esc(u.role) : ''})</option>`).join('');
    let resultHtml = '<div class="muted">Select a user and click Inspect to view their User Groups, Roles, and Effective Permission Objects.</div>';
    if (rbacInspectResult && rbacInspectResult.ok) {
      const ins = rbacInspectResult;
      const checkBanner = ins.check
        ? `<div class="status-banner ${ins.check.allowed ? 'ok' : 'err'}"><span style="display:inline-flex;align-items:center;gap:6px">${svgIcon(ins.check.allowed ? 'check' : 'alert', 14)}<span><code>isAllowed(${esc(JSON.stringify(ins.check.key))})</code> → <strong>${ins.check.allowed ? 'ALLOWED' : 'DENIED'}</strong></span></span></div>`
        : '';
      const groupPills = (ins.groups || []).length
        ? ins.groups.map(g => `<span class="badge b-post">${esc(g.name)}</span>`).join(' ')
        : '<span class="muted">Not assigned to any user group</span>';
      const roleRows = (ins.roles || []).map(r => `<tr>
        <td><strong>${esc(r.name)}</strong> <code>${esc(r.slug)}</code></td>
        <td>${(r.sources || []).map(s => `<span class="badge b-attr">${esc(s)}</span>`).join(' ')}</td>
        <td>${(r.permissions || []).map(k => `<span class="badge b-get">${esc(k)}</span>`).join(' ') || '<span class="muted">None</span>'}</td>
      </tr>`).join('') || '<tr><td colspan="3" class="muted">No effective roles assigned.</td></tr>';
      const permRows = perms.map(p => {
        const ok = rbacPermMatches(ins.permissions, p.key);
        return `<tr>
          <td><code>${esc(p.key)}</code></td>
          <td>${esc(p.label)}</td>
          <td><span class="badge ${ok ? 'b-get' : 'b-err'}">${ok ? 'ALLOWED' : 'DENIED'}</span></td>
        </tr>`;
      }).join('');
      resultHtml = `
        ${checkBanner}
        <div style="margin-bottom:14px">
          <div class="muted" style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;margin-bottom:5px">Member of User Groups</div>
          <div class="badge-list">${groupPills}</div>
        </div>
        <div class="card" style="margin-bottom:14px">
          <div class="card-head"><span>Effective Roles</span><span>${(ins.roles || []).length}</span></div>
          <div class="tbl-wrap"><table>
            <thead><tr><th>Role</th><th>Granted Via</th><th>Permissions</th></tr></thead>
            <tbody>${roleRows}</tbody>
          </table></div>
        </div>
        <div class="card" style="margin-bottom:0">
          <div class="card-head"><span>Permission Objects Evaluation</span><span>${(ins.permissions || []).length} granted keys</span></div>
          <div class="tbl-wrap"><table>
            <thead><tr><th>Permission Key</th><th>Label</th><th>Status</th></tr></thead>
            <tbody>${permRows || '<tr><td colspan="3" class="muted">No permission objects defined.</td></tr>'}</tbody>
          </table></div>
        </div>`;
    }

    body = `
      <div class="card">
        <div class="card-head"><span>Effective Access Inspector</span><span>Live isAllowed() evaluation</span></div>
        <div class="pad">
          <form onsubmit="event.preventDefault();rbacInspect()" style="margin-bottom:16px">
            <div class="form-grid">
              <div class="field">
                <label for="inspect-user">User Account</label>
                <select id="inspect-user" onchange="rbacInspectUserId=this.value;rbacInspect()">${userOptions || '<option value="">No users</option>'}</select>
              </div>
              <div class="field">
                <label for="inspect-check">Test Permission Key (optional)</label>
                <input id="inspect-check" value="${esc(rbacInspectCheck)}" placeholder="e.g. tasks.delete or tasks.edit|tasks.manage" oninput="rbacInspectCheck=this.value">
              </div>
            </div>
            <button type="submit" class="btn">${svgIcon('detail', 13)}<span>Inspect Effective Permissions</span></button>
          </form>
          ${resultHtml}
        </div>
      </div>`;
  }

  document.getElementById('admin-main').innerHTML = `
    <h1>
      <span class="h1-title">${svgIcon('shield', 18)}<span>Access Control — Roles, User Groups &amp; Permission Objects</span></span>
      <div class="row">
        <button class="btn sec" onclick="switchTab('docs', 'rbac')">${svgIcon('book', 13)}<span>RBAC Docs</span></button>
        <button class="btn sec" onclick="loadRbac(true)">${svgIcon('refresh', 13)}<span>Refresh</span></button>
      </div>
    </h1>
    ${flashHtml}
    ${dbWarn}
    ${statsHtml}
    ${body}`;

  const psEl = document.getElementById('rbac-perm-search');
  if (psEl && rbacPermQuery) {
    psEl.focus();
    psEl.setSelectionRange(rbacPermQuery.length, rbacPermQuery.length);
  }
}

function rbacTogglePerm(key, checked, inputEl) {
  if (checked) rbacDraftPerms.add(key);
  else rbacDraftPerms.delete(key);
  if (inputEl && inputEl.closest('.perm-check')) {
    inputEl.closest('.perm-check').classList.toggle('checked', !!checked);
  }
}
window.rbacTogglePerm = rbacTogglePerm;

function rbacToggleCategory(cat, checked) {
  document.querySelectorAll(`#rbac-edit-role-form label[data-perm-cat]`).forEach(lbl => {
    if (lbl.dataset.permCat === cat) {
      const cb = lbl.querySelector('input[type="checkbox"]');
      if (cb) {
        cb.checked = !!checked;
        if (checked) rbacDraftPerms.add(cb.value);
        else rbacDraftPerms.delete(cb.value);
        lbl.classList.toggle('checked', !!checked);
      }
    }
  });
}
window.rbacToggleCategory = rbacToggleCategory;

async function rbacCreateRole() {
  const form = document.getElementById('rbac-create-role-form');
  if (!form) return;
  const name = form.querySelector('[name="name"]').value.trim();
  const slug = form.querySelector('[name="slug"]').value.trim();
  const description = form.querySelector('[name="description"]').value.trim();
  const wildcard = form.querySelector('[name="wildcard"]').checked;
  const res = await adminApi('rbac/roles', {
    method: 'POST',
    body: JSON.stringify({ name, slug, description, permissions: wildcard ? ['*'] : [] }),
  });
  if (!res.ok || !res.data || res.data.ok === false) {
    setRbacFlash(false, (res.data && res.data.error) || 'Failed to create role');
    renderRbacView();
    return;
  }
  const newId = res.data.role.id;
  setRbacFlash(true, `Created role "${res.data.role.name}" — configure its granular permissions below.`);
  await loadRbac(true);
  rbacSelectedRoleId = newId;
  rbacDraftRoleId = null;
  renderRbacView();
}
window.rbacCreateRole = rbacCreateRole;

async function rbacSaveRole(roleId) {
  const form = document.getElementById('rbac-edit-role-form');
  if (!form) return;
  const name = form.querySelector('[name="name"]').value.trim();
  const slug = form.querySelector('[name="slug"]').value.trim();
  const description = form.querySelector('[name="description"]').value.trim();
  const permissions = Array.from(rbacDraftPerms);
  const res = await adminApi('rbac/roles', {
    method: 'POST',
    body: JSON.stringify({ id: roleId, name, slug, description, permissions }),
  });
  if (!res.ok || !res.data || res.data.ok === false) {
    setRbacFlash(false, (res.data && res.data.error) || 'Failed to save role');
    renderRbacView();
    return;
  }
  setRbacFlash(true, `Saved role "${res.data.role.name}" with ${res.data.role.permissionCount} granular permission(s).`);
  await loadRbac(true);
}
window.rbacSaveRole = rbacSaveRole;

async function rbacDeleteRole(roleId) {
  rbacConfirmDelete = null;
  const res = await adminApi('rbac/roles', { method: 'DELETE', body: JSON.stringify({ id: roleId }) });
  if (!res.ok || !res.data || res.data.ok === false) {
    setRbacFlash(false, (res.data && res.data.error) || 'Failed to delete role');
    renderRbacView();
    return;
  }
  setRbacFlash(true, 'Role deleted.');
  await loadRbac(true);
}
window.rbacDeleteRole = rbacDeleteRole;

async function rbacCreateGroup() {
  const form = document.getElementById('rbac-create-group-form');
  if (!form) return;
  const name = form.querySelector('[name="name"]').value.trim();
  const slug = form.querySelector('[name="slug"]').value.trim();
  const description = form.querySelector('[name="description"]').value.trim();
  const roleIds = Array.from(form.querySelectorAll('input[name="init_role"]:checked')).map(cb => Number(cb.value));
  const res = await adminApi('rbac/groups', {
    method: 'POST',
    body: JSON.stringify({ name, slug, description, roleIds, memberIds: [] }),
  });
  if (!res.ok || !res.data || res.data.ok === false) {
    setRbacFlash(false, (res.data && res.data.error) || 'Failed to create user group');
    renderRbacView();
    return;
  }
  setRbacFlash(true, `Created user group "${res.data.group.name}".`);
  await loadRbac(true);
}
window.rbacCreateGroup = rbacCreateGroup;

async function rbacSaveGroup(groupId) {
  const form = document.getElementById('rbac-group-form-' + groupId);
  if (!form) return;
  const name = form.querySelector('[name="name"]').value.trim();
  const description = form.querySelector('[name="description"]').value.trim();
  const roleIds = Array.from(form.querySelectorAll('input[name="group_role"]:checked')).map(cb => Number(cb.value));
  const memberIds = Array.from(form.querySelectorAll('input[name="group_member"]:checked')).map(cb => cb.value);
  const res = await adminApi('rbac/groups', {
    method: 'POST',
    body: JSON.stringify({ id: groupId, name, description, roleIds, memberIds }),
  });
  if (!res.ok || !res.data || res.data.ok === false) {
    setRbacFlash(false, (res.data && res.data.error) || 'Failed to save user group');
    renderRbacView();
    return;
  }
  setRbacFlash(true, `Saved user group "${res.data.group.name}" (${roleIds.length} role(s), ${memberIds.length} member(s)).`);
  await loadRbac(true);
}
window.rbacSaveGroup = rbacSaveGroup;

async function rbacDeleteGroup(groupId) {
  rbacConfirmDelete = null;
  const res = await adminApi('rbac/groups', { method: 'DELETE', body: JSON.stringify({ id: groupId }) });
  if (!res.ok || !res.data || res.data.ok === false) {
    setRbacFlash(false, (res.data && res.data.error) || 'Failed to delete user group');
    renderRbacView();
    return;
  }
  setRbacFlash(true, 'User group deleted.');
  await loadRbac(true);
}
window.rbacDeleteGroup = rbacDeleteGroup;

async function rbacCreatePermission() {
  const form = document.getElementById('rbac-create-perm-form');
  if (!form) return;
  const key = form.querySelector('[name="key"]').value.trim();
  const label = form.querySelector('[name="label"]').value.trim();
  const category = form.querySelector('[name="category"]').value.trim();
  const description = form.querySelector('[name="description"]').value.trim();
  const res = await adminApi('rbac/permissions', {
    method: 'POST',
    body: JSON.stringify({ key, label, category, description }),
  });
  if (!res.ok || !res.data || res.data.ok === false) {
    setRbacFlash(false, (res.data && res.data.error) || 'Failed to save permission object');
    renderRbacView();
    return;
  }
  setRbacFlash(true, `Saved permission object "${res.data.permission.key}".`);
  await loadRbac(true);
}
window.rbacCreatePermission = rbacCreatePermission;

async function rbacDeletePermission(key) {
  const res = await adminApi('rbac/permissions', { method: 'DELETE', body: JSON.stringify({ key }) });
  if (!res.ok || !res.data || res.data.ok === false) {
    setRbacFlash(false, (res.data && res.data.error) || 'Failed to remove permission object');
    renderRbacView();
    return;
  }
  setRbacFlash(true, `Removed custom permission "${key}".`);
  await loadRbac(true);
}
window.rbacDeletePermission = rbacDeletePermission;

async function rbacInspect() {
  const sel = document.getElementById('inspect-user');
  const chk = document.getElementById('inspect-check');
  const uid = sel ? sel.value : rbacInspectUserId;
  const check = chk ? chk.value.trim() : rbacInspectCheck;
  if (!uid) return;
  rbacInspectUserId = uid;
  rbacInspectCheck = check;
  const qs = 'userId=' + encodeURIComponent(uid) + (check ? '&check=' + encodeURIComponent(check) : '');
  const res = await adminApi('rbac/inspect?' + qs);
  rbacInspectResult = res.data || { ok: false };
  renderRbacView();
}
window.rbacInspect = rbacInspect;

function cssId(id) {
  return String(id).replace(/[^a-zA-Z0-9_-]/g, '_');
}

// --- RFC-4180 CSV PARSER (for live CSV import preview & RPC fallback) ---
function parseCsv(text) {
  const rows = [];
  let row = [], cell = '', inQuotes = false;
  const src = String(text || '').replace(/^\uFEFF/, '');
  for (let i = 0; i < src.length; i++) {
    const ch = src[i];
    if (inQuotes) {
      if (ch === '"' && src[i + 1] === '"') { cell += '"'; i++; }
      else if (ch === '"') { inQuotes = false; }
      else { cell += ch; }
    } else {
      if (ch === '"') { inQuotes = true; }
      else if (ch === ',') { row.push(cell); cell = ''; }
      else if (ch === '\r' && src[i + 1] === '\n') { row.push(cell); rows.push(row); row = []; cell = ''; i++; }
      else if (ch === '\n' || ch === '\r') { row.push(cell); rows.push(row); row = []; cell = ''; }
      else { cell += ch; }
    }
  }
  if (cell !== '' || row.length > 0) {
    row.push(cell);
    if (row.some(c => c.trim() !== '')) rows.push(row);
  }
  if (rows.length === 0) return { headers: [], objects: [], totalRows: 0 };
  const headers = rows[0].map(h => h.trim());
  const objects = rows.slice(1).filter(r => r.some(c => c.trim() !== '')).map(r => {
    const obj = {};
    headers.forEach((h, idx) => { obj[h || ('col_' + idx)] = (r[idx] ?? '').trim(); });
    return obj;
  });
  return { headers, objects, totalRows: objects.length };
}

function renderInputControl(it, p, val, fieldErr) {
  const fid = `f_${cssId(it.id)}_${p.name}`;
  const req = p.required ? '<span class="req">*</span>' : '';
  const help = p.help ? `<div class="help">${esc(p.help)}</div>` : '';
  const errHtml = fieldErr ? `<div class="ferr">${esc(fieldErr)}</div>` : '';

  if (p.input === 'checkbox') {
    const checked = val === true || val === 'true' || val === '1' || val === 1 ? 'checked' : '';
    return `<div class="field inline-check">
      <input type="checkbox" id="${fid}" name="${esc(p.name)}" ${checked}>
      <label for="${fid}">${esc(p.label)}${req}</label>
      ${help}${errHtml}
    </div>`;
  }

  if (p.input === 'select') {
    const opts = (p.options || []).map(o => `<option value="${esc(o.value)}" ${String(val ?? '') === String(o.value) ? 'selected' : ''}>${esc(o.label)}</option>`).join('');
    return `<div class="field">
      <label for="${fid}">${esc(p.label)}${req}</label>
      <select id="${fid}" name="${esc(p.name)}">${!p.required ? '<option value="">— Any —</option>' : ''}${opts}</select>
      ${help}${errHtml}
    </div>`;
  }

  if (p.input === 'textarea' || p.input === 'json') {
    const textVal = typeof val === 'object' && val !== null ? JSON.stringify(val, null, 2) : String(val ?? '');
    const ph = p.placeholder || (p.input === 'json' ? '[]' : '');
    return `<div class="field full">
      <label for="${fid}">${esc(p.label)}${req} ${p.input === 'json' ? '<span class="badge b-attr">JSON</span>' : ''}</label>
      <textarea id="${fid}" name="${esc(p.name)}" rows="${p.rows || 3}" placeholder="${esc(ph)}">${esc(textVal)}</textarea>
      ${help}${errHtml}
    </div>`;
  }

  if (p.input === 'file') {
    return `<div class="field">
      <label for="${fid}">${esc(p.label)}${req}</label>
      <input type="file" id="${fid}" name="${esc(p.name)}">
      ${help}${errHtml}
    </div>`;
  }

  const extra = [
    p.min !== null && p.min !== undefined ? `min="${esc(p.min)}"` : '',
    p.max !== null && p.max !== undefined ? `max="${esc(p.max)}"` : '',
    p.step !== null && p.step !== undefined ? `step="${esc(p.step)}"` : '',
    p.placeholder ? `placeholder="${esc(p.placeholder)}"` : '',
    p.required ? 'required' : '',
  ].filter(Boolean).join(' ');

  return `<div class="field">
    <label for="${fid}">${esc(p.label)}${req}</label>
    <input type="${esc(p.input)}" id="${fid}" name="${esc(p.name)}" value="${esc(val ?? '')}" ${extra}>
    ${help}${errHtml}
  </div>`;
}

function readFormValues(it) {
  const vals = {};
  const files = {};
  const st = stOf(it.id);

  for (const p of (it.params || [])) {
    if (it.type === 'import' && p.input === 'file') {
      if (st.csvMode === 'paste') {
        if (!st.csvText.trim()) throw new Error('Paste CSV content before importing.');
        files[p.name] = new File([st.csvText], 'import.csv', { type: 'text/csv' });
      } else if (st.csvFile) {
        files[p.name] = st.csvFile;
      } else {
        const el = document.getElementById(`csvf_${cssId(it.id)}`);
        if (el && el.files && el.files[0]) files[p.name] = el.files[0];
        else if (p.required) throw new Error('Select a .csv file or switch to Paste CSV.');
      }
      continue;
    }
    if (it.type === 'import' && !it.hasUpload && (p.phpType === 'array' || p.name === 'rows' || p.name === 'csv')) {
      const text = st.csvText || '';
      if (!text.trim()) throw new Error('Select a .csv file or paste CSV content first.');
      vals[p.name] = p.phpType === 'array' ? parseCsv(text).objects : text;
      continue;
    }

    const el = document.getElementById(`f_${cssId(it.id)}_${p.name}`);
    if (!el) {
      if (p.default !== null && p.default !== undefined) vals[p.name] = p.default;
      continue;
    }
    if (p.input === 'file') {
      if (el.files && el.files[0]) files[p.name] = el.files[0];
      continue;
    }
    if (p.input === 'checkbox') {
      vals[p.name] = !!el.checked;
      continue;
    }
    const raw = el.value;
    if (raw === '' && !p.required) {
      if (p.nullable) vals[p.name] = null;
      else if (p.default !== null && p.default !== undefined) vals[p.name] = p.default;
      continue;
    }
    if (p.phpType === 'int') {
      vals[p.name] = raw === '' ? 0 : parseInt(raw, 10);
    } else if (p.phpType === 'float') {
      vals[p.name] = raw === '' ? 0 : parseFloat(raw);
    } else if (p.input === 'json' || p.phpType === 'array') {
      vals[p.name] = raw.trim() === '' ? [] : JSON.parse(raw);
    } else {
      vals[p.name] = raw;
    }
  }
  return { vals, files };
}

function renderImportControls(it, st, curVals) {
  const cid = cssId(it.id);
  const extraParams = (it.params || []).filter(p => !(p.input === 'file' || (!it.hasUpload && (p.phpType === 'array' || p.name === 'rows' || p.name === 'csv'))));
  const templateBtn = (it.columns && it.columns.length)
    ? `<button type="button" class="btn sec sm" onclick="downloadCsvTemplate(${jsArg(it.id)})">${svgIcon('download', 12)}<span>Download Template CSV</span></button>`
    : '';
  const prev = st.csvPreview;
  let previewHtml = '';
  if (prev && prev.headers.length > 0) {
    const sample = prev.objects.slice(0, 5);
    previewHtml = `<div class="csv-preview">
      <div class="csv-preview-head">
        <span>Preview${st.csvFileName ? ': ' + esc(st.csvFileName) : ''}</span>
        <span class="badge b-get">${prev.totalRows} row${prev.totalRows === 1 ? '' : 's'} · ${prev.headers.length} col${prev.headers.length === 1 ? '' : 's'}</span>
      </div>
      <div class="tbl-wrap"><table>
        <thead><tr>${prev.headers.map(h => `<th>${esc(h)}</th>`).join('')}</tr></thead>
        <tbody>${sample.map(r => `<tr>${prev.headers.map(h => `<td>${esc(r[h] ?? '')}</td>`).join('')}</tr>`).join('') || `<tr><td colspan="${prev.headers.length}" class="muted">Header row only (0 data rows).</td></tr>`}</tbody>
      </table></div>
      ${prev.totalRows > 5 ? `<div style="padding:6px 12px;font-size:11px" class="muted">Showing first 5 of ${prev.totalRows} rows.</div>` : ''}
    </div>`;
  }

  const modeTabs = `<div class="row" style="justify-content:space-between;margin-bottom:10px">
    <div class="row" style="gap:6px">
      <button type="button" class="btn sm ${st.csvMode === 'file' ? '' : 'sec'}" onclick="setCsvMode(${jsArg(it.id)}, 'file')">${svgIcon('upload', 12)}<span>Upload .csv File</span></button>
      <button type="button" class="btn sm ${st.csvMode === 'paste' ? '' : 'sec'}" onclick="setCsvMode(${jsArg(it.id)}, 'paste')">${svgIcon('spreadsheet', 12)}<span>Paste CSV</span></button>
    </div>
    ${templateBtn}
  </div>`;

  const inputArea = st.csvMode === 'paste'
    ? `<div class="field full" style="margin-bottom:12px">
        <label for="csvt_${cid}">CSV Content${it.columns && it.columns.length ? ` <span class="muted" style="font-weight:400">(Columns: <code>${esc(it.columns.join(','))}</code>)</span>` : ''}</label>
        <textarea id="csvt_${cid}" name="csv_text" rows="5" placeholder="${esc((it.columns && it.columns.length ? it.columns.join(',') + '\n' : 'name,email\n'))}" oninput="onCsvPaste(${jsArg(it.id)}, this.value)">${esc(st.csvText || '')}</textarea>
      </div>`
    : `<div class="csv-drop" id="csvd_${cid}" onclick="document.getElementById(${jsArg('csvf_' + cid)}).click()" ondragover="event.preventDefault();this.classList.add('dragover')" ondragleave="this.classList.remove('dragover')" ondrop="onCsvDrop(event, ${jsArg(it.id)})">
        <input type="file" id="csvf_${cid}" name="csv_file" accept=".csv,text/csv,text/plain" style="display:none" onchange="onCsvFilePick(${jsArg(it.id)}, this.files)">
        <div class="csv-drop-title">${svgIcon('upload', 16)}<span>${st.csvFileName ? esc(st.csvFileName) : 'Drop a .csv file here or click to browse'}</span></div>
        <div class="csv-drop-sub">${it.columns && it.columns.length ? 'Expected columns: ' + esc(it.columns.join(', ')) : 'UTF-8 CSV with header row'}</div>
      </div>`;

  const btnCls = it.danger ? 'btn danger' : 'btn';
  return `<form novalidate class="pad" style="border-bottom:${st.result !== undefined || st.error ? '1px solid var(--border)' : 'none'}" onsubmit="event.preventDefault(); requestExecute(${jsArg(it.id)})">
    ${modeTabs}
    ${inputArea}
    ${previewHtml}
    ${extraParams.length > 0 ? `<div class="form-grid">${extraParams.map(p => renderInputControl(it, p, curVals[p.name], st.fieldErrors[p.name])).join('')}</div>` : ''}
    <div class="row">
      <button type="submit" class="${btnCls}" ${st.loading ? 'disabled' : ''}>${svgIcon('upload', 13)}<span>${st.loading ? 'Importing...' : esc(it.submitLabel)}</span></button>
      ${it.source ? `<span class="muted" style="font-size:11px">Source: <code>${esc(it.source)}</code></span>` : ''}
    </div>
    ${st.confirmPending ? `<div class="confirm-bar">
      <span style="display:inline-flex;align-items:center;gap:6px">${svgIcon('alert', 14)}<span>${esc(it.confirm || 'Confirm executing ' + it.title + '?')}</span></span>
      <div class="row">
        <button type="button" class="btn danger sm" onclick="confirmExecute(${jsArg(it.id)})">Confirm &amp; Run</button>
        <button type="button" class="btn sec sm" onclick="cancelConfirm(${jsArg(it.id)})">Cancel</button>
      </div>
    </div>` : ''}
  </form>`;
}

function setCsvMode(id, mode) {
  const it = (schema.items || []).find(x => x.id === id);
  stOf(id).csvMode = mode;
  if (it) renderItemCard(it);
}
window.setCsvMode = setCsvMode;

function loadCsvFile(id, file) {
  if (!file) return;
  const it = (schema.items || []).find(x => x.id === id);
  const st = stOf(id);
  st.csvFile = file;
  st.csvFileName = file.name;
  const reader = new FileReader();
  reader.onload = () => {
    st.csvText = String(reader.result || '');
    st.csvPreview = parseCsv(st.csvText);
    if (it) renderItemCard(it);
  };
  reader.readAsText(file);
}

function onCsvFilePick(id, files) {
  if (files && files[0]) loadCsvFile(id, files[0]);
}
window.onCsvFilePick = onCsvFilePick;

function onCsvDrop(event, id) {
  event.preventDefault();
  event.currentTarget.classList.remove('dragover');
  if (event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files[0]) {
    loadCsvFile(id, event.dataTransfer.files[0]);
  }
}
window.onCsvDrop = onCsvDrop;

function onCsvPaste(id, text) {
  const it = (schema.items || []).find(x => x.id === id);
  const st = stOf(id);
  st.csvText = text;
  st.csvFile = null;
  st.csvFileName = '';
  st.csvPreview = text.trim() ? parseCsv(text) : null;
  if (it) {
    renderItemCard(it);
    const el = document.getElementById(`csvt_${cssId(id)}`);
    if (el) { el.focus(); el.setSelectionRange(text.length, text.length); }
  }
}
window.onCsvPaste = onCsvPaste;

function downloadCsvTemplate(id) {
  const it = (schema.items || []).find(x => x.id === id);
  if (!it || !it.columns || !it.columns.length) return;
  const content = it.columns.join(',') + '\n';
  const blob = new Blob([content], { type: 'text/csv;charset=utf-8' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = it.title.toLowerCase().replace(/[^a-z0-9]+/g, '-') + '-template.csv';
  a.click();
  setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}
window.downloadCsvTemplate = downloadCsvTemplate;

function renderItemCard(it) {
  const wrap = document.getElementById(`card-wrap-${cssId(it.id)}`);
  if (!wrap) return;
  const st = stOf(it.id);
  const focused = activeSub === 'item:' + it.id;
  const isReadType = ['table', 'stats', 'log', 'detail', 'chart'].includes(it.type);

  const curVals = {};
  for (const p of (it.params || [])) {
    const el = document.getElementById(`f_${cssId(it.id)}_${p.name}`);
    if (el) {
      curVals[p.name] = p.input === 'checkbox' ? el.checked : el.value;
    } else {
      curVals[p.name] = p.default;
    }
  }

  const latency = st.durationMs !== null ? `<span class="badge ${st.ok ? 'b-get' : 'b-err'}">HTTP ${st.status} · ${st.durationMs} ms</span>` : '';
  const focusBtn = !focused
    ? `<button class="btn sec sm" onclick="switchTab(${jsArg(it.groupSlug)}, ${jsArg('item:' + it.id)})">Focus</button>`
    : '';
  const rawBtn = st.result !== undefined
    ? `<button class="btn sec sm" onclick="toggleRaw(${jsArg(it.id)})">${st.rawOpen ? 'View Rendered' : 'Raw JSON'}</button>`
    : '';
  const reloadBtn = isReadType
    ? `<button class="btn sec sm" onclick="executeItem(${jsArg(it.id)}, true)" ${st.loading ? 'disabled' : ''}>${svgIcon('refresh', 12)}<span>${st.loading ? 'Loading...' : 'Refresh'}</span></button>`
    : '';

  let controlsHtml = '';
  if (it.type === 'import') {
    controlsHtml = renderImportControls(it, st, curVals);
  } else if (isReadType && (it.params || []).length > 0) {
    controlsHtml = `<form novalidate class="filter-bar" onsubmit="event.preventDefault(); executeItem(${jsArg(it.id)}, true)">
      ${it.params.map(p => renderInputControl(it, p, curVals[p.name], st.fieldErrors[p.name])).join('')}
      <button type="submit" class="btn" ${st.loading ? 'disabled' : ''}>${st.loading ? 'Running...' : esc(it.submitLabel)}</button>
    </form>`;
  } else if (!isReadType) {
    const btnCls = it.danger ? 'btn danger' : 'btn';
    controlsHtml = `<form novalidate class="pad" style="border-bottom:${st.result !== undefined || st.error ? '1px solid var(--border)' : 'none'}" onsubmit="event.preventDefault(); requestExecute(${jsArg(it.id)})">
      ${(it.params || []).length > 0 ? `<div class="form-grid">${it.params.map(p => renderInputControl(it, p, curVals[p.name], st.fieldErrors[p.name])).join('')}</div>` : ''}
      <div class="row">
        <button type="submit" class="${btnCls}" ${st.loading ? 'disabled' : ''}>${st.loading ? 'Running...' : esc(it.submitLabel)}</button>
        ${it.source ? `<span class="muted" style="font-size:11px">Source: <code>${esc(it.source)}</code></span>` : ''}
      </div>
      ${st.confirmPending ? `<div class="confirm-bar">
        <span style="display:inline-flex;align-items:center;gap:6px">${svgIcon('alert', 14)}<span>${esc(it.confirm || 'Confirm executing ' + it.title + '?')}</span></span>
        <div class="row">
          <button type="button" class="btn danger sm" onclick="confirmExecute(${jsArg(it.id)})">Confirm &amp; Run</button>
          <button type="button" class="btn sec sm" onclick="cancelConfirm(${jsArg(it.id)})">Cancel</button>
        </div>
      </div>` : ''}
    </form>`;
  }

  let bodyHtml = '';
  if (st.loading && st.result === undefined) {
    bodyHtml = `<div class="pad muted">Loading ${esc(it.title)}...</div>`;
  } else if (st.error) {
    bodyHtml = `<div class="pad"><div class="status-banner err"><span style="display:inline-flex;align-items:center;gap:6px">${svgIcon('alert', 14)}<span>${esc(st.error)}</span></span>${st.status ? `<code>HTTP ${st.status}</code>` : ''}</div></div>`;
  } else if (st.result !== undefined) {
    if (st.rawOpen) {
      bodyHtml = `<div class="pad"><pre>${esc(JSON.stringify(st.result, null, 2))}</pre></div>`;
    } else {
      bodyHtml = renderTypedResult(it, st);
    }
  } else if (isReadType && !it.autoLoad) {
    bodyHtml = `<div class="pad muted">Fill the parameters above and click <strong>${esc(it.submitLabel)}</strong>.</div>`;
  }

  wrap.innerHTML = `<div class="card ${it.danger ? 'danger-card' : ''}">
    <div class="card-head">
      <div class="card-title">
        ${itemIcon(it, 15)}
        <span>${esc(it.title)}</span>
        <span class="badge ${typeBadgeClass(it.type)}">${esc(it.type)}</span>
        ${transportBadge(it)}
        ${it.ability ? `<span class="badge b-warn">auth: ${esc(it.ability)}</span>` : ''}
      </div>
      <div class="row">${latency}${rawBtn}${reloadBtn}${focusBtn}</div>
    </div>
    ${it.description ? `<div class="card-desc">${esc(it.description)}</div>` : ''}
    ${controlsHtml}
    ${bodyHtml}
  </div>`;
}

function requestExecute(id) {
  const it = (schema.items || []).find(x => x.id === id);
  if (!it) return;
  const st = stOf(id);
  if (it.confirm && !st.confirmPending) {
    st.confirmPending = true;
    renderItemCard(it);
    return;
  }
  st.confirmPending = false;
  executeItem(id, true);
}
window.requestExecute = requestExecute;

function confirmExecute(id) {
  const st = stOf(id);
  st.confirmPending = false;
  executeItem(id, true);
}
window.confirmExecute = confirmExecute;

function cancelConfirm(id) {
  const it = (schema.items || []).find(x => x.id === id);
  stOf(id).confirmPending = false;
  if (it) renderItemCard(it);
}
window.cancelConfirm = cancelConfirm;

function toggleRaw(id) {
  const it = (schema.items || []).find(x => x.id === id);
  if (!it) return;
  stOf(id).rawOpen = !stOf(id).rawOpen;
  renderItemCard(it);
}
window.toggleRaw = toggleRaw;

async function executeItem(id, userTriggered) {
  const it = (schema.items || []).find(x => x.id === id);
  if (!it) return;
  const st = stOf(id);

  let vals = {}, files = {};
  try {
    ({ vals, files } = readFormValues(it));
  } catch (e) {
    st.error = 'Invalid input: ' + e.message;
    st.ok = false;
    renderItemCard(it);
    return;
  }

  st.loading = true;
  st.error = null;
  st.fieldErrors = {};
  renderItemCard(it);

  const t0 = performance.now();
  try {
    let status = 200, ok = true, payload = null;
    if (it.kind === 'endpoint') {
      let url = it.path;
      const usedPath = new Set();
      for (const ph of (it.placeholders || [])) {
        usedPath.add(ph);
        url = url.replace('{' + ph + '}', encodeURIComponent(vals[ph] ?? ''));
      }
      const rest = {};
      for (const [k, v] of Object.entries(vals)) {
        if (!usedPath.has(k)) rest[k] = v;
      }
      const fetchOpts = { method: it.method, headers: {} };
      if (it.method === 'GET' || it.method === 'DELETE') {
        const qs = new URLSearchParams();
        for (const [k, v] of Object.entries(rest)) {
          if (v !== null && v !== undefined && v !== '') qs.set(k, String(v));
        }
        const qstr = qs.toString();
        if (qstr) url += (url.includes('?') ? '&' : '?') + qstr;
      } else if (it.hasUpload || Object.keys(files).length > 0) {
        const fd = new FormData();
        for (const [k, v] of Object.entries(rest)) {
          if (v !== null && v !== undefined) fd.append(k, typeof v === 'object' ? JSON.stringify(v) : String(v));
        }
        for (const [k, f] of Object.entries(files)) fd.append(k, f);
        fetchOpts.body = fd;
      } else {
        fetchOpts.headers['Content-Type'] = 'application/json';
        fetchOpts.body = JSON.stringify(rest);
      }
      const res = await fetch(url, fetchOpts);
      status = res.status;
      ok = res.ok;
      const text = await res.text();
      try { payload = text ? JSON.parse(text) : null; } catch { payload = text; }
    } else if (it.kind === 'rpc') {
      const res = await fetch(schema.rpcPath || '/_lyn/rpc', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Lyn-Rpc': '1' },
        body: JSON.stringify({ fn: it.fn, args: vals }),
      });
      status = res.status;
      const data = await res.json();
      ok = res.ok && data.ok !== false;
      payload = ok ? data.result : data;
    } else {
      const res = await adminApi('invoke', {
        method: 'POST',
        body: JSON.stringify({ id: it.id, args: vals }),
      });
      status = res.status;
      ok = res.ok && res.data && res.data.ok !== false;
      payload = ok ? res.data.result : res.data;
    }

    st.durationMs = Number((performance.now() - t0).toFixed(1));
    st.status = status;
    st.ok = ok;
    if (!ok) {
      st.error = (payload && typeof payload === 'object' && payload.error) ? payload.error : `Request failed (HTTP ${status})`;
      const errs = (payload && payload.errors) || (payload && payload.data && payload.data.errors) || {};
      const flat = {};
      for (const [k, v] of Object.entries(errs)) flat[k] = Array.isArray(v) ? v[0] : String(v);
      st.fieldErrors = flat;
      st.result = payload;
    } else {
      st.error = null;
      st.result = payload;
      st.page = 1;
      if (userTriggered && ['form', 'action', 'import'].includes(it.type) && activeTab === it.groupSlug && !activeSub) {
        const siblings = (schema.items || []).filter(x => x.groupSlug === it.groupSlug && x.id !== it.id && x.autoLoad);
        for (const sib of siblings) {
          executeItem(sib.id, false);
        }
      }
    }
  } catch (e) {
    st.durationMs = Number((performance.now() - t0).toFixed(1));
    st.ok = false;
    st.status = 0;
    st.error = e.message;
  } finally {
    st.loading = false;
    renderItemCard(it);
  }
}
window.executeItem = executeItem;

// --- TYPED RESULT RENDERERS ---
function extractRows(data) {
  if (Array.isArray(data)) return data;
  if (data && typeof data === 'object') {
    for (const key of ['items', 'data', 'rows', 'records', 'entries', 'logs', 'events', 'users', 'tasks', 'results']) {
      if (Array.isArray(data[key])) return data[key];
    }
    for (const v of Object.values(data)) {
      if (Array.isArray(v)) return v;
    }
  }
  return null;
}

function formatCell(val) {
  if (val === null || val === undefined) return '<span class="muted">—</span>';
  if (typeof val === 'boolean') return `<span class="badge ${val ? 'b-get' : 'b-err'}">${val ? 'true' : 'false'}</span>`;
  if (typeof val === 'number') return `<code>${esc(val)}</code>`;
  if (typeof val === 'object') {
    const s = JSON.stringify(val);
    return `<code title="${esc(s)}">${esc(s.length > 72 ? s.slice(0, 72) + '...' : s)}</code>`;
  }
  const str = String(val);
  const low = str.toLowerCase();
  if (['active', 'completed', 'ok', 'done', 'open', 'enabled', 'pass', 'admin', 'approved'].includes(low)) {
    return `<span class="badge b-get">${esc(str)}</span>`;
  }
  if (['failed', 'error', 'deleted', 'blocked', 'suspended', 'rejected', 'critical', 'high'].includes(low)) {
    return `<span class="badge b-err">${esc(str)}</span>`;
  }
  if (['pending', 'warning', 'warn', 'medium', 'lead', 'delayed', 'in progress', 'draft'].includes(low)) {
    return `<span class="badge b-warn">${esc(str)}</span>`;
  }
  return esc(str);
}

function renderStats(it, data) {
  if (!data || typeof data !== 'object' || Array.isArray(data)) {
    return `<div class="pad"><pre>${esc(JSON.stringify(data, null, 2))}</pre></div>`;
  }
  const scalars = [];
  const nestedArrays = [];
  for (const [k, v] of Object.entries(data)) {
    if (v === null || typeof v !== 'object') {
      scalars.push([k, v]);
    } else if (Array.isArray(v) && v.length > 0 && typeof v[0] === 'object') {
      nestedArrays.push([k, v]);
    }
  }
  let html = `<div class="pad"><div class="grid" style="margin-bottom:${nestedArrays.length ? '16px' : '0'}">${scalars.map(([k, v]) => {
    const valStr = typeof v === 'boolean' ? (v ? 'Yes' : 'No') : String(v ?? '—');
    const col = typeof v === 'boolean' ? (v ? 'color:var(--ok)' : 'color:var(--err)') : '';
    return `<div class="stat"><div class="label">${esc(humanize(k))}</div><div class="val" style="${col}">${esc(valStr)}</div></div>`;
  }).join('')}</div>`;
  for (const [k, rows] of nestedArrays) {
    const cols = shownCols(null, rows[0]);
    html += `<div class="card" style="margin-bottom:12px"><div class="card-head"><span>${esc(humanize(k))}</span><span>${rows.length}</span></div>
      <div class="tbl-wrap"><table><thead><tr>${cols.map(c => `<th>${esc(humanize(c))}</th>`).join('')}</tr></thead>
      <tbody>${rows.map(r => `<tr>${cols.map(c => `<td>${formatCell(r[c])}</td>`).join('')}</tr>`).join('')}</tbody></table></div></div>`;
  }
  return html + '</div>';
}

function jumpToGroupImport(groupSlug) {
  const imp = (schema.items || []).find(x => x.groupSlug === groupSlug && x.type === 'import');
  if (!imp) return;
  const el = document.getElementById(`card-wrap-${cssId(imp.id)}`);
  if (el && !activeSub) {
    el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  } else {
    openItem(imp.id);
  }
}
window.jumpToGroupImport = jumpToGroupImport;

// Whole rows of a users table carry secrets nobody reads here: those columns show only when `columns` names them
function shownCols(it, row) {
  const named = (it && it.columns) || [];
  return Object.keys(row).filter(c => named.includes(c) || !/^(password|passwd|.*_hash|.*_secret|.*_token|remember_token|api_token|totp_secret|secret)$/i.test(c));
}

function renderTable(it, st, isLog = false) {
  const rows = extractRows(st.result);
  if (!rows) {
    return renderDetail(st.result);
  }
  if (rows.length === 0) {
    return `<div class="pad muted">No records returned (0 rows).</div>`;
  }
  const sample = typeof rows[0] === 'object' && rows[0] !== null ? rows[0] : null;
  if (!sample) {
    return `<div class="tbl-wrap"><table><thead><tr><th>#</th><th>Value</th></tr></thead><tbody>${rows.map((v, i) => `<tr><td>${i + 1}</td><td>${formatCell(v)}</td></tr>`).join('')}</tbody></table></div>`;
  }

  const allCols = shownCols(it, sample);
  const cols = (it.columns && it.columns.length)
    ? it.columns.filter(c => allCols.includes(c)).concat(allCols.filter(c => !it.columns.includes(c)))
    : allCols;

  const q = (st.search || '').trim().toLowerCase();
  let filtered = q ? rows.filter(r => cols.some(c => String(r[c] ?? '').toLowerCase().includes(q))) : rows.slice();

  if (st.sortCol) {
    const sc = st.sortCol;
    const dir = st.sortDir === 'desc' ? -1 : 1;
    filtered.sort((a, b) => {
      const av = a[sc], bv = b[sc];
      if (av === bv) return 0;
      if (av === null || av === undefined) return 1;
      if (bv === null || bv === undefined) return -1;
      if (typeof av === 'number' && typeof bv === 'number') return (av - bv) * dir;
      return String(av).localeCompare(String(bv)) * dir;
    });
  }

  const perPage = st.perPage || 25;
  const totalPages = Math.max(1, Math.ceil(filtered.length / perPage));
  const page = Math.min(Math.max(1, st.page || 1), totalPages);
  st.page = page;
  const slice = filtered.slice((page - 1) * perPage, page * perPage);
  const sid = `tbls_${cssId(it.id)}`;
  const hasGroupImport = !isLog && (schema.items || []).some(x => x.groupSlug === it.groupSlug && x.type === 'import');

  return `
    <div class="tbl-tools">
      <div class="row">
        <label for="${sid}" class="muted" style="font-size:12px">${isLog ? 'Filter log' : 'Filter'}</label>
        <input id="${sid}" name="${sid}" value="${esc(st.search || '')}" placeholder="Search ${rows.length} row(s)..." style="width:220px" oninput="tableSearch(${jsArg(it.id)}, this.value)">
        <span class="muted" style="font-size:12px">${filtered.length} of ${rows.length}</span>
      </div>
      <div class="row" style="gap:6px">
        ${hasGroupImport ? `<button class="btn sec sm" onclick="jumpToGroupImport(${jsArg(it.groupSlug)})">${svgIcon('upload', 12)}<span>Import CSV</span></button>` : ''}
        <button class="btn sec sm" onclick="exportCsv(${jsArg(it.id)})">${svgIcon('download', 12)}<span>Export CSV</span></button>
      </div>
    </div>
    <div class="tbl-wrap">
      <table>
        <thead><tr>${cols.map(c => {
          const arrow = st.sortCol === c ? svgIcon(st.sortDir === 'asc' ? 'chevron-up' : 'chevron-down', 12) : '';
          return `<th class="sortable" onclick="tableSort(${jsArg(it.id)}, ${jsArg(c)})"><span>${esc(humanize(c))}</span> ${arrow}</th>`;
        }).join('')}</tr></thead>
        <tbody>${slice.map(r => `<tr>${cols.map(c => `<td>${formatCell(r[c])}</td>`).join('')}</tr>`).join('')}</tbody>
      </table>
    </div>
    ${totalPages > 1 ? `<div class="pager">
      <span>Page ${page} of ${totalPages}</span>
      <div class="row">
        <button class="btn sec sm" ${page <= 1 ? 'disabled' : ''} onclick="tablePage(${jsArg(it.id)}, ${page - 1})">${svgIcon('arrow-left', 12)}<span>Prev</span></button>
        <button class="btn sec sm" ${page >= totalPages ? 'disabled' : ''} onclick="tablePage(${jsArg(it.id)}, ${page + 1})"><span>Next</span>${svgIcon('arrow-right', 12)}</button>
      </div>
    </div>` : ''}`;
}

function tableSearch(id, val) {
  const it = (schema.items || []).find(x => x.id === id);
  const st = stOf(id);
  st.search = val;
  st.page = 1;
  if (it) {
    renderItemCard(it);
    const el = document.getElementById(`tbls_${cssId(id)}`);
    if (el) { el.focus(); el.setSelectionRange(val.length, val.length); }
  }
}
window.tableSearch = tableSearch;

function tableSort(id, col) {
  const it = (schema.items || []).find(x => x.id === id);
  const st = stOf(id);
  if (st.sortCol === col) st.sortDir = st.sortDir === 'asc' ? 'desc' : 'asc';
  else { st.sortCol = col; st.sortDir = 'asc'; }
  if (it) renderItemCard(it);
}
window.tableSort = tableSort;

function tablePage(id, page) {
  const it = (schema.items || []).find(x => x.id === id);
  stOf(id).page = page;
  if (it) renderItemCard(it);
}
window.tablePage = tablePage;

function exportCsv(id) {
  const it = (schema.items || []).find(x => x.id === id);
  const rows = extractRows(stOf(id).result);
  if (!rows || !rows.length || typeof rows[0] !== 'object') return;
  const cols = shownCols(it, rows[0]);
  // Excel and Sheets run a cell that starts with = + - or @ as a formula, and what visitors typed ends up in cells:
  // those get a ' in front, which shows the text as it is. Plain numbers (-12.5) stay numbers
  const csvText = s => /^[\s]*[=+@-]|^[\t\r\n]/.test(s) && !/^[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?$/i.test(s) ? "'" + s : s;
  const escCsv = v => '"' + csvText(String(v ?? '')).replace(/"/g, '""') + '"';
  const lines = [cols.map(escCsv).join(','), ...rows.map(r => cols.map(c => escCsv(typeof r[c] === 'object' && r[c] !== null ? JSON.stringify(r[c]) : r[c])).join(','))];
  const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = (it ? it.title.toLowerCase().replace(/[^a-z0-9]+/g, '-') : 'export') + '.csv';
  a.click();
  setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}
window.exportCsv = exportCsv;

function renderChart(data) {
  let series = [];
  const rows = extractRows(data);
  if (rows && rows.length && typeof rows[0] === 'object') {
    const keys = Object.keys(rows[0]);
    const labelKey = keys.find(k => ['label', 'name', 'title', 'category', 'status', 'column', 'role', 'key'].includes(k.toLowerCase())) || keys[0];
    const valKey = keys.find(k => ['value', 'count', 'total', 'amount', 'points', 'score', 'pct'].includes(k.toLowerCase())) || keys.find(k => typeof rows[0][k] === 'number');
    if (valKey) {
      series = rows.map(r => ({ label: String(r[labelKey] ?? ''), value: Number(r[valKey] ?? 0), color: r.color || null }));
    }
  } else if (data && typeof data === 'object' && !Array.isArray(data)) {
    for (const [k, v] of Object.entries(data)) {
      if (typeof v === 'number') series.push({ label: humanize(k), value: v, color: null });
    }
  }
  if (!series.length) return renderDetail(data);
  const max = Math.max(1, ...series.map(s => Math.abs(s.value)));
  const total = series.reduce((a, s) => a + Math.max(0, s.value), 0);
  return `<div class="pad"><div class="bar-chart">${series.map(s => {
    const pct = Math.max(0, Math.min(100, (Math.abs(s.value) / max) * 100));
    const share = total > 0 ? ` (${Math.round((Math.max(0, s.value) / total) * 100)}%)` : '';
    const bg = s.color ? `background:${esc(s.color)}` : '';
    return `<div class="bar-row">
      <div style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="${esc(s.label)}">${esc(s.label)}</div>
      <div class="bar-track"><div class="bar-fill" style="width:${pct}%;${bg}"></div></div>
      <div class="bar-val">${esc(s.value)}${share}</div>
    </div>`;
  }).join('')}</div></div>`;
}

function renderDetail(data, it = null) {
  if (data === null || data === undefined || typeof data !== 'object') {
    return `<div class="pad"><pre>${esc(String(data ?? 'null'))}</pre></div>`;
  }
  if (Array.isArray(data)) {
    return `<div class="pad"><pre>${esc(JSON.stringify(data, null, 2))}</pre></div>`;
  }
  const entries = it ? shownCols(it, data).map(c => [c, data[c]]) : Object.entries(data);
  if (!entries.length) return `<div class="pad muted">Empty object ({})</div>`;
  return `<div class="tbl-wrap"><table><tbody>${entries.map(([k, v]) => {
    const valHtml = (v !== null && typeof v === 'object')
      ? `<pre style="max-height:180px">${esc(JSON.stringify(v, null, 2))}</pre>`
      : formatCell(v);
    return `<tr><th style="width:220px">${esc(humanize(k))}</th><td>${valHtml}</td></tr>`;
  }).join('')}</tbody></table></div>`;
}

function renderTypedResult(it, st) {
  if (it.type === 'stats') return renderStats(it, st.result);
  if (it.type === 'table') return renderTable(it, st, false);
  if (it.type === 'log') return renderTable(it, st, true);
  if (it.type === 'chart') return renderChart(st.result);
  if (it.type === 'detail') return renderDetail(st.result, it);
  if (it.type === 'import') {
    const banner = `<div class="status-banner ok"><span style="display:inline-flex;align-items:center;gap:6px">${svgIcon('check', 14)}<span>${esc(it.title)} completed</span></span><code>HTTP ${st.status} · ${st.durationMs} ms</code></div>`;
    return `<div class="pad" style="padding-bottom:0">${banner}</div>${renderStats(it, st.result)}`;
  }

  const banner = `<div class="status-banner ok"><span style="display:inline-flex;align-items:center;gap:6px">${svgIcon('check', 14)}<span>${esc(it.title)} succeeded</span></span><code>HTTP ${st.status} · ${st.durationMs} ms</code></div>`;
  const rows = extractRows(st.result);
  const inner = rows ? renderTable(it, st, false)
    : (st.result !== null && typeof st.result === 'object' ? renderDetail(st.result) : `<pre>${esc(JSON.stringify(st.result, null, 2))}</pre>`);
  return `<div class="pad">${banner}</div>${inner}`;
}

async function boot(readHash = true) {
  const res = await adminApi('schema');
  if (!res.ok || !res.data || res.data.ok === false) {
    document.getElementById('admin-main').innerHTML = `<div class="card danger-card"><div class="pad" style="color:var(--err-text)">Failed to load Admin schema: ${esc((res.data && res.data.error) || ('HTTP ' + res.status))}</div></div>`;
    return;
  }
  schema = res.data;
  if (readHash && location.hash.length > 1) {
    const parts = location.hash.slice(1).split('/');
    const tab = decodeURIComponent(parts[0] || 'overview');
    const sub = parts[1] ? decodeURIComponent(parts.slice(1).join('/')) : null;
    if (tab === 'overview' || tab === 'rbac' || tab === 'docs' || (schema.groups || []).some(g => g.slug === tab)) {
      activeTab = tab;
      activeSub = sub;
    }
  }
  renderTopTabs();
  renderCurrentView();
}

boot(true);
</script>
</body>
</html>
HTML;

        return str_replace(['__BASE_JSON__', '__ADMIN_TITLE__', '__ADMIN_PREFIX__'], [(string) $baseJson, $titleEsc, htmlspecialchars($this->prefix, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')], $html);
    }

    private function renderLoginHtml(?Request $request = null, ?string $rawPeer = null): string
    {
        $baseJson = json_encode($this->prefix, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        $titleEsc = htmlspecialchars($this->title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $prefixEsc = htmlspecialchars($this->prefix, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $studioUrl = $this->studioUrl instanceof Closure ? ($this->studioUrl)() : $this->studioUrl;
        $extSvg = '<svg class="ico" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>';
        $studioLink = is_string($studioUrl) && $studioUrl !== ''
            ? '<a class="pill" href="' . htmlspecialchars($studioUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"><span>Studio</span>' . $extSvg . '</a>'
            : '';

        $devAccounts = $request !== null ? $this->devAdminAccounts($request, $rawPeer) : [];
        $devPickerHtml = '';
        if ($devAccounts !== []) {
            $shieldSvg = '<svg class="ico" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>';
            $rows = '';
            foreach ($devAccounts as $acc) {
                $aid = htmlspecialchars((string) ($acc['id'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $aname = htmlspecialchars((string) ($acc['name'] ?? $acc['email'] ?? ('#' . $aid)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $aemail = htmlspecialchars((string) ($acc['email'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $arole = htmlspecialchars((string) ($acc['role'] ?? 'admin'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $rows .= '<button type="button" class="dev-acc" data-dev-id="' . $aid . '">'
                    . '<span class="dev-acc-info"><strong>' . $aname . '</strong>'
                    . ($aemail !== '' ? '<span class="dev-acc-mail">' . $aemail . '</span>' : '')
                    . '</span>'
                    . '<span class="dev-acc-right"><span class="badge-admin">' . $arole . '</span><span class="dev-go">Sign In</span></span>'
                    . '</button>';
            }
            $devPickerHtml = '<div class="dev-box">'
                . '<div class="dev-head">' . $shieldSvg . '<span>Localhost Dev — Quick Admin Sign-In</span></div>'
                . '<div class="dev-list">' . $rows . '</div>'
                . '</div>';
        } elseif ($request !== null && $this->isDeveloperAtAnotherName($request, $rawPeer)) {
            $devPickerHtml = '<div class="dev-box"><p class="sub" style="margin:0">Open this page at <code>localhost</code> to sign in without a password.</p></div>';
        }

        $html = <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign In — __ADMIN_TITLE__</title>
<script>(()=>{try{const t=localStorage.getItem('lyn_studio_theme')||(matchMedia('(prefers-color-scheme:light)').matches?'light':'dark');document.documentElement.dataset.theme=t;}catch{}})();</script>
<style>
  :root{--bg:#262626;--panel:#303030;--panel2:#3a3a3a;--code-bg:#1c1c1c;--border:#444444;--border-hover:#5c6385;--th-bg:rgba(255,255,255,.04);--text:#e6e6e6;--muted:#a6a6a6;--accent:#8892bf;--accent2:#4f5b93;--btn-text:#ffffff;--link:#99a7e0;--err:#f43f5e;--err-text:#fda4af;--tb-bg:#4f5b93;--tb-border:#353d66;--tb-text:#eef0fa;--tb-pill-bg:rgba(0,0,0,.22);--tb-pill-border:rgba(255,255,255,.22);--topbar-h:52px;color-scheme:dark}
  :root[data-theme="light"]{--bg:#f2f2f2;--panel:#ffffff;--panel2:#e6e8f2;--code-bg:#f7f7f7;--border:#cccccc;--border-hover:#8892bf;--th-bg:#eceef6;--text:#333333;--muted:#666666;--accent:#4f5b93;--accent2:#8892bf;--btn-text:#ffffff;--link:#336699;--err:#cc2244;--err-text:#b91c1c;--tb-bg:#8892bf;--tb-border:#4f5b93;--tb-text:#ffffff;--tb-pill-bg:rgba(53,61,102,.32);--tb-pill-border:rgba(255,255,255,.28);color-scheme:light}
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--text);font:14px/1.55 "Fira Sans",ui-sans-serif,system-ui,-apple-system,sans-serif;min-height:100vh;display:flex;flex-direction:column}
  .ico{display:inline-block;vertical-align:middle;flex-shrink:0}
  .topbar{height:var(--topbar-h);background:var(--tb-bg);border-bottom:4px solid var(--tb-border);display:flex;align-items:center;justify-content:space-between;padding:0 14px;color:var(--tb-text);box-shadow:0 2px 6px rgba(0,0,0,.18)}
  .tb-left,.tb-right{display:flex;align-items:center;gap:8px}
  .tb-brand{display:flex;align-items:center;gap:7px;font-weight:700;font-size:15px;color:#ffffff}
  .php-mark{display:inline-flex;align-items:center;justify-content:center;padding:2px 12px 4px;border-radius:999px;background:#4f5b93;border:2px solid rgba(255,255,255,.8);color:#ffffff;font:italic 800 20px/1.05 ui-sans-serif,system-ui,sans-serif;letter-spacing:-.02em;text-shadow:0 1px 2px rgba(0,0,0,.35)}
  .icon-btn,.pill{height:28px;border-radius:3px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:5px;background:var(--tb-pill-bg);border:1px solid var(--tb-pill-border);color:#ffffff;text-decoration:none;font-size:12px}
  .icon-btn{width:28px;padding:0}
  .pill{padding:0 10px}
  .icon-btn:hover,.pill:hover{background:rgba(0,0,0,.34)}
  .wrap{flex:1;display:flex;align-items:center;justify-content:center;padding:28px 16px}
  .card{width:100%;max-width:420px;background:var(--panel);border:1px solid var(--border);border-top:3px solid var(--accent);border-radius:3px;box-shadow:0 10px 28px rgba(0,0,0,.22);overflow:hidden}
  .card-head{padding:12px 18px;border-bottom:1px solid var(--border);background:var(--th-bg);display:flex;justify-content:space-between;align-items:center;font-size:12px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:var(--muted)}
  .card-head-left{display:inline-flex;align-items:center;gap:6px}
  .pad{padding:20px 22px 22px}
  h1{margin:0 0 6px;font-size:19px;font-weight:600}
  .sub{margin:0 0 18px;font-size:13px;color:var(--muted)}
  .field{display:flex;flex-direction:column;gap:5px;margin-bottom:14px}
  label{font-size:12px;font-weight:600;color:var(--text)}
  .pw-wrap{position:relative;display:flex}
  input{width:100%;background:var(--code-bg);border:1px solid var(--border);color:var(--text);border-radius:3px;padding:9px 11px;font:13px ui-monospace,SFMono-Regular,Menlo,monospace}
  input:focus{outline:none;border-color:var(--accent)}
  .pw-toggle{position:absolute;right:6px;top:50%;transform:translateY(-50%);background:none;border:none;color:var(--muted);cursor:pointer;display:inline-flex;align-items:center;padding:4px 6px}
  .pw-toggle:hover{color:var(--text)}
  .btn{width:100%;background:var(--accent);color:var(--btn-text);border:none;padding:10px 14px;border-radius:3px;font:600 13px/1 "Fira Sans",ui-sans-serif,system-ui;cursor:pointer;margin-top:4px;display:inline-flex;align-items:center;justify-content:center;gap:7px}
  .btn:hover{filter:brightness(1.08)}
  .btn:disabled{opacity:.55;cursor:not-allowed}
  .err{display:none;padding:10px 12px;border-radius:3px;margin-bottom:14px;background:rgba(244,63,94,.14);border:1px solid rgba(244,63,94,.4);color:var(--err-text);font-size:13px}
  .err.show{display:block}
  .foot{margin-top:16px;padding-top:12px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;font-size:12px;color:var(--muted)}
  .dev-box{margin-top:16px;padding-top:14px;border-top:1px solid var(--border)}
  .dev-head{display:flex;align-items:center;gap:6px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);margin-bottom:8px}
  .dev-list{display:flex;flex-direction:column;gap:6px}
  .dev-acc{width:100%;display:flex;align-items:center;justify-content:space-between;gap:10px;padding:9px 11px;background:var(--code-bg);border:1px solid var(--border);border-radius:3px;color:var(--text);cursor:pointer;text-align:left;font:inherit}
  .dev-acc:hover{border-color:var(--accent);background:var(--panel2)}
  .dev-acc-info{display:flex;flex-direction:column;min-width:0}
  .dev-acc-info strong{font-size:13px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .dev-acc-mail{font:11px ui-monospace,SFMono-Regular,Menlo,monospace;color:var(--muted)}
  .dev-acc-right{display:inline-flex;align-items:center;gap:8px;flex-shrink:0}
  .badge-admin{padding:2px 6px;border-radius:3px;font:600 10px/1 ui-monospace,monospace;background:rgba(16,185,129,.15);color:#6ee7b7;text-transform:uppercase}
  :root[data-theme="light"] .badge-admin{color:#047857}
  .dev-go{font-size:12px;font-weight:600;color:var(--link)}
  a{color:var(--link);text-decoration:none;display:inline-flex;align-items:center;gap:4px}
  a:hover{text-decoration:underline}
</style>
</head>
<body>
<header class="topbar">
  <div class="tb-left">
    <div class="tb-brand"><span class="php-mark">lyn</span> __ADMIN_TITLE__</div>
  </div>
  <div class="tb-right">
    __STUDIO_LINK__
    <button class="icon-btn" id="toggle-theme" title="Switch theme" aria-label="Switch theme"></button>
    <a class="pill" href="/">
      <span>App</span>
      <svg class="ico" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
    </a>
  </div>
</header>
<main class="wrap">
  <div class="card">
    <div class="card-head">
      <span class="card-head-left">
        <svg class="ico" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
        <span>Admin Authentication</span>
      </span>
      <span>__ADMIN_PREFIX__</span>
    </div>
    <div class="pad">
      <h1>Sign in to __ADMIN_TITLE__</h1>
      <p class="sub">Enter your administrator credentials to access grouped endpoints and RPC actions.</p>
      <div id="login-error" class="err" role="alert"></div>
      <form id="admin-login-form" autocomplete="on">
        <div class="field">
          <label for="admin-email">Email or Username</label>
          <input id="admin-email" name="email" type="text" autocomplete="username" placeholder="admin@example.com" required autofocus>
        </div>
        <div class="field">
          <label for="admin-password">Password</label>
          <div class="pw-wrap">
            <input id="admin-password" name="password" type="password" autocomplete="current-password" placeholder="Password" required style="padding-right:38px">
            <button type="button" class="pw-toggle" id="pw-toggle" aria-label="Show password"></button>
          </div>
        </div>
        <button type="submit" class="btn" id="login-submit">
          <svg class="ico" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
          <span id="login-submit-text">Sign In</span>
        </button>
      </form>
      __DEV_PICKER__
      <div class="foot">
        <span>Protected by Lyn Admin</span>
        <a href="/">
          <svg class="ico" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
          <span>Back to App</span>
        </a>
      </div>
    </div>
  </div>
</main>
<script>
const BASE = __BASE_JSON__;
const SUN_SVG = '<svg class="ico" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>';
const MOON_SVG = '<svg class="ico" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>';
const EYE_SVG = '<svg class="ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
const EYEOFF_SVG = '<svg class="ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>';

function syncThemeBtn() {
  const isLight = document.documentElement.dataset.theme === 'light';
  const btn = document.getElementById('toggle-theme');
  btn.innerHTML = isLight ? MOON_SVG : SUN_SVG;
  btn.title = isLight ? 'Switch to dark theme' : 'Switch to light theme';
}
document.getElementById('toggle-theme').onclick = () => {
  const next = document.documentElement.dataset.theme === 'light' ? 'dark' : 'light';
  document.documentElement.dataset.theme = next;
  try { localStorage.setItem('lyn_studio_theme', next); } catch {}
  syncThemeBtn();
};
syncThemeBtn();

const pwToggle = document.getElementById('pw-toggle');
pwToggle.innerHTML = EYE_SVG;
pwToggle.onclick = () => {
  const pw = document.getElementById('admin-password');
  const show = pw.type === 'password';
  pw.type = show ? 'text' : 'password';
  pwToggle.innerHTML = show ? EYEOFF_SVG : EYE_SVG;
  pwToggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
};

document.getElementById('admin-login-form').onsubmit = async (e) => {
  e.preventDefault();
  const errEl = document.getElementById('login-error');
  const submitBtn = document.getElementById('login-submit');
  const submitText = document.getElementById('login-submit-text');
  errEl.classList.remove('show');
  submitBtn.disabled = true;
  submitText.textContent = 'Signing in...';
  try {
    const email = document.getElementById('admin-email').value.trim();
    const password = document.getElementById('admin-password').value;
    const res = await fetch(BASE + '/api/login', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Lyn-Admin': '1' },
      body: JSON.stringify({ email, password })
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.ok === false) {
      errEl.textContent = data.error || ('Sign-in failed (HTTP ' + res.status + ')');
      errEl.classList.add('show');
      return;
    }
    window.location.href = BASE;
  } catch (err) {
    errEl.textContent = err.message || 'Network error while signing in.';
    errEl.classList.add('show');
  } finally {
    submitBtn.disabled = false;
    submitText.textContent = 'Sign In';
  }
};

document.querySelectorAll('[data-dev-id]').forEach(btn => {
  btn.onclick = async () => {
    const errEl = document.getElementById('login-error');
    errEl.classList.remove('show');
    btn.disabled = true;
    try {
      const res = await fetch(BASE + '/api/dev-login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Lyn-Admin': '1' },
        body: JSON.stringify({ id: btn.dataset.devId })
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok || data.ok === false) {
        errEl.textContent = data.error || ('Quick sign-in failed (HTTP ' + res.status + ')');
        errEl.classList.add('show');
        return;
      }
      window.location.href = BASE;
    } catch (err) {
      errEl.textContent = err.message || 'Network error while signing in.';
      errEl.classList.add('show');
    } finally {
      btn.disabled = false;
    }
  };
});
</script>
</body>
</html>
HTML;

        return str_replace(['__BASE_JSON__', '__ADMIN_TITLE__', '__ADMIN_PREFIX__', '__STUDIO_LINK__', '__DEV_PICKER__'], [(string) $baseJson, $titleEsc, $prefixEsc, $studioLink, $devPickerHtml], $html);
    }

    private function renderForbiddenHtml(string $reason): string
    {
        $baseJson = json_encode($this->prefix, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        $titleEsc = htmlspecialchars($this->title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $reasonEsc = htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Access Denied — {$titleEsc}</title>
<script>(()=>{try{const t=localStorage.getItem('lyn_studio_theme')||(matchMedia('(prefers-color-scheme:light)').matches?'light':'dark');document.documentElement.dataset.theme=t;}catch{}})();</script>
<style>
  :root{--bg:#262626;--panel:#303030;--border:#444444;--text:#e6e6e6;--muted:#a6a6a6;--err:#f43f5e;--accent:#8892bf;color-scheme:dark}
  :root[data-theme="light"]{--bg:#f2f2f2;--panel:#ffffff;--border:#cccccc;--text:#333333;--muted:#666666;--err:#cc2244;--accent:#4f5b93;color-scheme:light}
  body{margin:0;background:var(--bg);color:var(--text);font:14px/1.55 "Fira Sans",ui-sans-serif,system-ui,sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px}
  .card{max-width:440px;width:100%;background:var(--panel);border:1px solid var(--border);border-top:3px solid var(--err);border-radius:3px;padding:22px}
  h1{margin:0 0 8px;font-size:19px;display:flex;align-items:center;gap:8px}
  p{margin:0 0 18px;color:var(--muted)}
  .row{display:flex;gap:10px;flex-wrap:wrap}
  .btn{background:var(--accent);color:#fff;border:none;padding:8px 14px;border-radius:3px;font:600 13px/1 inherit;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px}
  .btn.sec{background:transparent;border:1px solid var(--border);color:var(--text)}
</style>
</head>
<body>
  <div class="card">
    <h1>
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
      <span>403 — Access Denied</span>
    </h1>
    <p>{$reasonEsc}</p>
    <div class="row">
      <button class="btn" id="switch-account">Sign Out &amp; Switch Account</button>
      <a class="btn sec" href="/">Back to App</a>
    </div>
  </div>
<script>
document.getElementById('switch-account').onclick = async () => {
  await fetch({$baseJson} + '/api/logout', { method: 'POST', headers: { 'X-Lyn-Admin': '1' } });
  window.location.href = {$baseJson};
};
</script>
</body>
</html>
HTML;
    }
}

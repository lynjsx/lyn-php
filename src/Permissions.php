<?php

declare(strict_types=1);

namespace Lyn;

use Closure;
use InvalidArgumentException;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use ReflectionFunction;
use Throwable;

/**
 * Granular RBAC & Permission Objects Engine for Lyn.
 *
 * Developers define Permission Objects anywhere in their app:
 *   1. JSX element tag:         `<div permission="tasks.delete">...</div>`
 *   2. JSX component tag:       `<BillingPanel permission="billing.view" />`
 *   3. Component / route attr:  `#[Permission('analytics.view', label: 'View Analytics')]`
 *   4. Top body or JSX flow:    `isAllowed('tasks.create')` / `is_allowed('tasks.create')`
 *   5. Programmatic registry:   `Permissions::define('reports.export', ...)`
 *
 * Admins create Roles with granular Permission Object checkboxes, create User Groups, assign Roles
 * to User Groups, and add users to User Groups directly from `/_lyn/admin` (or via this API).
 */
final class Permissions
{
    public const TABLE_PERMISSIONS = 'lyn_permission_objects';
    public const TABLE_ROLES = 'lyn_roles';
    public const TABLE_ROLE_PERMISSIONS = 'lyn_role_permissions';
    public const TABLE_GROUPS = 'lyn_user_groups';
    public const TABLE_GROUP_MEMBERS = 'lyn_user_group_members';
    public const TABLE_GROUP_ROLES = 'lyn_group_roles';
    public const TABLE_USER_ROLES = 'lyn_user_roles';

    /** @var array<string, array{key: string, label: string, category: string, description: string}> */
    private static array $defined = [];

    /** @var (Closure(mixed): list<string>)|null */
    private static ?Closure $resolver = null;

    /** @var list<string>|null in-memory grant override (for tests or simple setups) */
    private static ?array $grantedOverride = null;

    /** @var array<string, list<string>> per-request effective permissions cache keyed by user identity */
    private static array $cache = [];

    /** Programmatically registers a named Permission Object for discovery in `/_lyn/admin`. */
    public static function define(
        string $key,
        string $label = '',
        string $category = '',
        string $description = '',
    ): void {
        $clean = self::normalizeKey($key);
        if ($clean === '') {
            throw new InvalidArgumentException('Permission key cannot be empty');
        }
        self::$defined[$clean] = [
            'key' => $clean,
            'label' => trim($label) !== '' ? trim($label) : self::humanizeKey($clean),
            'category' => trim($category) !== '' ? trim($category) : self::categoryOf($clean),
            'description' => trim($description),
        ];
    }

    /** @return array<string, array{key: string, label: string, category: string, description: string}> */
    public static function defined(): array
    {
        return self::$defined;
    }

    /**
     * Sets a custom effective-permission resolver: fn (mixed $user): list<string>.
     *
     * @param (callable(mixed): list<string>)|null $resolver
     */
    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver !== null ? Closure::fromCallable($resolver) : null;
        self::clearCache();
    }

    /**
     * Grants an explicit list of permission keys in memory (useful for unit tests or static scripts).
     * Pass null to restore normal DB / resolver evaluation. Called while a request is answered, it lasts until that
     * request ends.
     *
     * @param list<string>|null $permissions
     */
    public static function grant(?array $permissions): void
    {
        self::$grantedOverride = $permissions === null
            ? null
            : array_values(array_unique(array_filter(array_map([self::class, 'normalizeKey'], $permissions), static fn (string $k): bool => $k !== '')));
        self::clearCache();
    }

    /**
     * Runs $fn (a request), then takes back what it granted with grant(): in a process that answers more requests, the
     * next visitor would have those permissions too.
     *
     * @internal
     * @template T
     * @param Closure(): T $fn
     * @return T
     */
    public static function forRequest(Closure $fn): mixed
    {
        $before = self::$grantedOverride;
        try {
            return $fn();
        } finally {
            self::$grantedOverride = $before;
        }
    }

    /** Clears per-request effective permission caches (call after changing roles/groups or switching users). */
    public static function clearCache(): void
    {
        self::$cache = [];
    }

    /** Resets all static permission state (for tests). */
    public static function reset(): void
    {
        self::$defined = [];
        self::$resolver = null;
        self::$grantedOverride = null;
        self::$cache = [];
    }

    /**
     * Returns true if the active (or specified) user holds $permission.
     * Supports OR expressions (`'tasks.edit|tasks.manage'` or `'a,b'`) and wildcards (`'*'`, `'tasks.*'`).
     */
    public static function allowed(string $permission, mixed $user = null): bool
    {
        $wanted = self::splitKeys($permission);
        if ($wanted === []) {
            return false;
        }
        $effective = self::effectivePermissions($user);
        if ($effective === []) {
            return false;
        }
        foreach ($wanted as $needle) {
            foreach ($effective as $grant) {
                if (self::matches($grant, $needle)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Alias for allowed(): checks whether the user holds ALL specified permissions. */
    public static function allowedAll(array $permissions, mixed $user = null): bool
    {
        if ($permissions === []) {
            return false;
        }
        foreach ($permissions as $p) {
            if (!self::allowed((string) $p, $user)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns the sorted list of effective permission keys granted to $user (defaults to Auth::user()).
     *
     * @return list<string>
     */
    public static function effectivePermissions(mixed $user = null): array
    {
        if (self::$grantedOverride !== null && $user === null) {
            return self::$grantedOverride;
        }

        $target = func_num_args() === 0 || $user === null ? Auth::user() : $user;
        if (self::$resolver !== null) {
            $list = (self::$resolver)($target);
            return self::normalizeList($list);
        }
        if (self::$grantedOverride !== null) {
            return self::$grantedOverride;
        }
        if ($target === null) {
            return [];
        }

        $cacheKey = self::userCacheKey($target);
        if ($cacheKey !== null && isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        $perms = [];
        if (is_array($target) && isset($target['permissions']) && is_array($target['permissions'])) {
            foreach ($target['permissions'] as $p) {
                if (is_string($p) && trim($p) !== '') {
                    $perms[] = self::normalizeKey($p);
                }
            }
        }

        if (Db::hasConnection() && self::hasTables()) {
            $roleIds = self::userRoleIds($target);
            if ($roleIds !== []) {
                $rows = Db::table(self::TABLE_ROLE_PERMISSIONS)
                    ->whereIn('role_id', $roleIds)
                    ->get();
                foreach ($rows as $row) {
                    $k = self::normalizeKey((string) ($row['permission_key'] ?? ''));
                    if ($k !== '') {
                        $perms[] = $k;
                    }
                }
            }
        }

        $result = self::normalizeList($perms);
        if ($cacheKey !== null) {
            self::$cache[$cacheKey] = $result;
        }
        return $result;
    }

    /** True if the RBAC tables exist or programmatic grants/resolvers are configured. */
    public static function isActive(): bool
    {
        return self::$resolver !== null
            || self::$grantedOverride !== null
            || self::$defined !== []
            || (Db::hasConnection() && self::hasTables());
    }

    /** Checks whether RBAC database tables have been created on the active DB connection. */
    public static function hasTables(): bool
    {
        if (!Db::hasConnection()) {
            return false;
        }
        try {
            return Schema::hasTable(self::TABLE_ROLES) && Schema::hasTable(self::TABLE_ROLE_PERMISSIONS);
        } catch (Throwable) {
            return false;
        }
    }

    /** Creates the RBAC tables cleanly (idempotent across SQLite, MySQL, PostgreSQL, SQL Server). */
    public static function ensureTables(): void
    {
        if (!Db::hasConnection()) {
            throw new \RuntimeException('No database connection configured. Connect a database via Db::connect() to manage roles and user groups.');
        }
        // (looked for first: a database user that may only read and write rows can't even say CREATE TABLE IF NOT EXISTS)
        $all = [self::TABLE_PERMISSIONS, self::TABLE_ROLES, self::TABLE_ROLE_PERMISSIONS, self::TABLE_GROUPS, self::TABLE_GROUP_MEMBERS, self::TABLE_GROUP_ROLES, self::TABLE_USER_ROLES];
        if (array_diff($all, Schema::tables()) === []) {
            return;
        }

        Schema::create(self::TABLE_PERMISSIONS, static function (Table $t): void {
            $t->id();
            $t->string('perm_key', 190)->unique();
            $t->string('label', 190)->default('');
            $t->string('category', 120)->default('General');
            $t->text('description')->nullable();
            $t->boolean('is_custom')->default(true);
            $t->timestamps();
        }, ifNotExists: true);

        Schema::create(self::TABLE_ROLES, static function (Table $t): void {
            $t->id();
            $t->string('slug', 120)->unique();
            $t->string('name', 160);
            $t->text('description')->nullable();
            $t->boolean('is_system')->default(false);
            $t->timestamps();
        }, ifNotExists: true);

        Schema::create(self::TABLE_ROLE_PERMISSIONS, static function (Table $t): void {
            $t->id();
            $t->integer('role_id');
            $t->string('permission_key', 190);
            $t->unique(['role_id', 'permission_key']);
        }, ifNotExists: true);

        Schema::create(self::TABLE_GROUPS, static function (Table $t): void {
            $t->id();
            $t->string('slug', 120)->unique();
            $t->string('name', 160);
            $t->text('description')->nullable();
            $t->timestamps();
        }, ifNotExists: true);

        Schema::create(self::TABLE_GROUP_MEMBERS, static function (Table $t): void {
            $t->id();
            $t->integer('group_id');
            $t->string('user_id', 120);
            $t->unique(['group_id', 'user_id']);
        }, ifNotExists: true);

        Schema::create(self::TABLE_GROUP_ROLES, static function (Table $t): void {
            $t->id();
            $t->integer('group_id');
            $t->integer('role_id');
            $t->unique(['group_id', 'role_id']);
        }, ifNotExists: true);

        Schema::create(self::TABLE_USER_ROLES, static function (Table $t): void {
            $t->id();
            $t->string('user_id', 120);
            $t->integer('role_id');
            $t->unique(['user_id', 'role_id']);
        }, ifNotExists: true);
    }

    // -------------------------------------------------------------------------
    // Static Discovery of Permission Objects Across a Lyn Project

    /**
     * Scans all `.lyn` files, `#[Permission]` attributes, programmatic `Permissions::define()` calls,
     * and DB custom permission objects to return the complete Permission Object catalog.
     *
     * @return list<array{
     *     key: string,
     *     label: string,
     *     category: string,
     *     description: string,
     *     isCustom: bool,
     *     sources: list<array{kind: string, component?: string, tag?: string, file?: string, line?: int}>,
     * }>
     */
    public static function discoverInProject(Project $project): array
    {
        $catalog = [];

        $add = static function (
            string $key,
            array $source,
            string $label = '',
            string $category = '',
            string $description = '',
            bool $isCustom = false,
        ) use (&$catalog): void {
            foreach (self::splitKeys($key) as $single) {
                if (!isset($catalog[$single])) {
                    $catalog[$single] = [
                        'key' => $single,
                        'label' => $label !== '' ? $label : self::humanizeKey($single),
                        'category' => $category !== '' ? $category : self::categoryOf($single),
                        'description' => $description,
                        'isCustom' => $isCustom,
                        'sources' => [],
                    ];
                } else {
                    if ($label !== '' && $catalog[$single]['label'] === self::humanizeKey($single)) {
                        $catalog[$single]['label'] = $label;
                    }
                    if ($category !== '' && $catalog[$single]['category'] === self::categoryOf($single)) {
                        $catalog[$single]['category'] = $category;
                    }
                    if ($description !== '' && $catalog[$single]['description'] === '') {
                        $catalog[$single]['description'] = $description;
                    }
                    if ($isCustom) {
                        $catalog[$single]['isCustom'] = true;
                    }
                }
                $sig = json_encode($source);
                $dup = false;
                foreach ($catalog[$single]['sources'] as $existing) {
                    if (json_encode($existing) === $sig) {
                        $dup = true;
                        break;
                    }
                }
                if (!$dup) {
                    $catalog[$single]['sources'][] = $source;
                }
            }
        };

        // 1. Scan every .lyn file for:
        //    - JSX tag attribute: <div permission="key"> or <MyComp permission="key" />
        //    - Top component body / JSX flow calls: isAllowed('key') / is_allowed('key') / Permissions::allowed('key')
        //    - #[Permission('key', ...)] attributes in source (even before loading)
        foreach ($project->files() as $absPath) {
            $code = @file_get_contents($absPath);
            if (!is_string($code) || $code === '') {
                continue;
            }
            $rel = $project->display($absPath);
            $fnMap = self::mapFunctionLineRanges($code);

            // 1a. JSX element/component tag attribute: <tag ... permission="key" ...>
            if (preg_match_all('/<([A-Za-z][A-Za-z0-9_.:-]*)\b[^>]*?\bpermission\s*=\s*(?:"([^"]+)"|\'([^\']+)\')/s', $code, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $idx => $full) {
                    $offset = $full[1];
                    $line = substr_count($code, "\n", 0, $offset) + 1;
                    $tag = $matches[1][$idx][0];
                    $val = $matches[2][$idx][0] !== '' ? $matches[2][$idx][0] : ($matches[3][$idx][0] ?? '');
                    $isComp = $tag !== '' && ctype_upper($tag[0]);
                    $enclosing = self::enclosingFunctionAtLine($fnMap, $line);
                    $add($val, [
                        'kind' => $isComp ? 'jsx_component' : 'jsx_tag',
                        'tag' => '<' . $tag . ' permission>',
                        'component' => $enclosing,
                        'file' => $rel,
                        'line' => $line,
                    ]);
                }
            }

            // 1b. isAllowed('key') / is_allowed('key') / Permissions::allowed('key') in top body or JSX flow
            if (preg_match_all('/(?:\b(?:isAllowed|is_allowed)|Permissions::allowed)\s*\(\s*(?:\'([^\']+)\'|"([^"]+)")/i', $code, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $idx => $full) {
                    $offset = $full[1];
                    $line = substr_count($code, "\n", 0, $offset) + 1;
                    $val = $matches[1][$idx][0] !== '' ? $matches[1][$idx][0] : ($matches[2][$idx][0] ?? '');
                    $enclosing = self::enclosingFunctionAtLine($fnMap, $line);
                    $kind = self::isInsideJsxReturn($code, $offset) ? 'jsx_flow' : 'component_body';
                    $add($val, [
                        'kind' => $kind,
                        'tag' => str_contains($full[0], 'is_allowed') ? 'is_allowed()' : (str_contains($full[0], 'Permissions::') ? 'Permissions::allowed()' : 'isAllowed()'),
                        'component' => $enclosing,
                        'file' => $rel,
                        'line' => $line,
                    ]);
                }
            }
        }

        // 2. Inspect compiled #[Permission(...)] attributes on components & functions
        $allSymbols = array_merge($project->components(), $project->functions());
        foreach ($allSymbols as $fqn => $meta) {
            $norm = ltrim((string) $fqn, '\\');
            try {
                $project->requireSymbol($norm);
            } catch (Throwable) {
                continue;
            }
            if (!function_exists($norm)) {
                continue;
            }
            $ref = new ReflectionFunction($norm);
            foreach ($ref->getAttributes(Permission::class) as $attr) {
                /** @var Permission $p */
                $p = $attr->newInstance();
                $short = str_contains($norm, '\\') ? substr($norm, strrpos($norm, '\\') + 1) : $norm;
                $isComp = $short !== '' && ctype_upper($short[0]);
                $add(
                    $p->key,
                    [
                        'kind' => $isComp ? 'component_attr' : 'function_attr',
                        'tag' => '#[Permission]',
                        'component' => $short,
                        'file' => (string) ($meta['path'] ?? ''),
                        'line' => (int) ($meta['line'] ?? 0),
                    ],
                    $p->label,
                    $p->group,
                    $p->description,
                );
            }
        }

        // 3. Programmatic Permissions::define(...)
        foreach (self::$defined as $def) {
            $add($def['key'], ['kind' => 'defined', 'tag' => 'Permissions::define()'], $def['label'], $def['category'], $def['description']);
        }

        // 4. Custom DB-stored permission objects
        if (Db::hasConnection() && Schema::hasTable(self::TABLE_PERMISSIONS)) {
            foreach (Db::table(self::TABLE_PERMISSIONS)->orderBy('perm_key', 'asc')->get() as $row) {
                $k = self::normalizeKey((string) ($row['perm_key'] ?? ''));
                if ($k === '') {
                    continue;
                }
                $add(
                    $k,
                    ['kind' => 'custom', 'tag' => 'Admin Custom'],
                    (string) ($row['label'] ?? ''),
                    (string) ($row['category'] ?? ''),
                    (string) ($row['description'] ?? ''),
                    (bool) ($row['is_custom'] ?? true),
                );
            }
        }

        $list = array_values($catalog);
        usort($list, static fn (array $a, array $b): int => [strtolower($a['category']), strtolower($a['key'])] <=> [strtolower($b['category']), strtolower($b['key'])]);
        return $list;
    }

    // -------------------------------------------------------------------------
    // Admin CRUD: Permission Objects, Roles, User Groups, Members, Inspector

    /** @return array<string, mixed> */
    public static function saveCustomPermission(
        string $key,
        string $label = '',
        string $category = '',
        string $description = '',
    ): array {
        self::ensureTables();
        $clean = self::normalizeKey($key);
        if ($clean === '' || preg_match('/^[a-z0-9][a-z0-9._:*-]{0,188}$/', $clean) !== 1) {
            throw new InvalidArgumentException("Invalid permission key '{$key}'. Use lowercase letters, numbers, dots, colons, underscores, or hyphens (e.g. 'tasks.delete').");
        }
        $finalLabel = trim($label) !== '' ? trim($label) : self::humanizeKey($clean);
        $finalCat = trim($category) !== '' ? trim($category) : self::categoryOf($clean);
        $finalDesc = trim($description);

        $existing = Db::table(self::TABLE_PERMISSIONS)->where('perm_key', $clean)->first();
        if ($existing !== null) {
            Db::table(self::TABLE_PERMISSIONS)->where('id', (int) $existing['id'])->update([
                'label' => $finalLabel,
                'category' => $finalCat,
                'description' => $finalDesc,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        } else {
            Db::table(self::TABLE_PERMISSIONS)->insert([
                'perm_key' => $clean,
                'label' => $finalLabel,
                'category' => $finalCat,
                'description' => $finalDesc,
                'is_custom' => 1,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        return [
            'key' => $clean,
            'label' => $finalLabel,
            'category' => $finalCat,
            'description' => $finalDesc,
            'isCustom' => true,
        ];
    }

    public static function deleteCustomPermission(string $key): bool
    {
        self::ensureTables();
        $clean = self::normalizeKey($key);
        if ($clean === '') {
            return false;
        }
        return self::change(static function () use ($clean): bool {
            $deleted = Db::table(self::TABLE_PERMISSIONS)->where('perm_key', $clean)->delete();
            Db::table(self::TABLE_ROLE_PERMISSIONS)->where('permission_key', $clean)->delete();
            return $deleted > 0;
        });
    }

    /** @return list<array<string, mixed>> */
    public static function listRoles(): array
    {
        if (!Db::hasConnection() || !self::hasTables()) {
            return [];
        }
        $roles = Db::table(self::TABLE_ROLES)->orderBy('name', 'asc')->get();
        $rpRows = Db::table(self::TABLE_ROLE_PERMISSIONS)->get();
        $grRows = Schema::hasTable(self::TABLE_GROUP_ROLES) ? Db::table(self::TABLE_GROUP_ROLES)->get() : [];

        $permsByRole = [];
        foreach ($rpRows as $rp) {
            $rid = (int) $rp['role_id'];
            $permsByRole[$rid][] = (string) $rp['permission_key'];
        }
        // Not a group that is gone: a row of an earlier version, or written by hand, can still name it
        $groups = $grRows !== [] && Schema::hasTable(self::TABLE_GROUPS) ? array_flip(array_map(intval(...), array_column(Db::table(self::TABLE_GROUPS)->get(), 'id'))) : [];
        $groupsByRole = [];
        foreach ($grRows as $gr) {
            $rid = (int) $gr['role_id'];
            if (isset($groups[(int) $gr['group_id']])) {
                $groupsByRole[$rid][] = (int) $gr['group_id'];
            }
        }

        $out = [];
        foreach ($roles as $r) {
            $rid = (int) $r['id'];
            $perms = self::normalizeList($permsByRole[$rid] ?? []);
            $gids = array_values(array_unique($groupsByRole[$rid] ?? []));
            $out[] = [
                'id' => $rid,
                'slug' => (string) $r['slug'],
                'name' => (string) $r['name'],
                'description' => (string) ($r['description'] ?? ''),
                'isSystem' => (bool) ($r['is_system'] ?? false),
                'permissions' => $perms,
                'permissionCount' => count($perms),
                'groupIds' => $gids,
                'groupCount' => count($gids),
            ];
        }
        return $out;
    }

    /**
     * Creates a new role with optional granular permission object keys.
     *
     * @param list<string> $permissions
     * @return array<string, mixed>
     */
    public static function createRole(
        string $name,
        ?string $slug = null,
        string $description = '',
        array $permissions = [],
        bool $isSystem = false,
    ): array {
        self::ensureTables();
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Role name is required.');
        }
        $cleanSlug = self::slugify($slug !== null && trim($slug) !== '' ? $slug : $cleanName);
        $id = self::change(static function () use ($cleanSlug, $cleanName, $description, $isSystem, $permissions): int {
            if (Db::table(self::TABLE_ROLES)->where('slug', $cleanSlug)->first() !== null) {
                throw new InvalidArgumentException("Role slug '{$cleanSlug}' already exists.");
            }
            $id = (int) Db::table(self::TABLE_ROLES)->insertGetId([
                'slug' => $cleanSlug,
                'name' => $cleanName,
                'description' => trim($description),
                'is_system' => $isSystem ? 1 : 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            // A row that names this id is older than the role: whoever it is for wasn't given this role
            Db::table(self::TABLE_GROUP_ROLES)->where('role_id', $id)->delete();
            Db::table(self::TABLE_USER_ROLES)->where('role_id', $id)->delete();
            self::setRolePermissions($id, $permissions);
            return $id;
        });
        return self::getRole($id) ?? ['id' => $id, 'slug' => $cleanSlug, 'name' => $cleanName, 'description' => trim($description), 'permissions' => self::normalizeList($permissions)];
    }

    /**
     * Updates a role's metadata and optionally replaces its granular permissions.
     *
     * @param list<string>|null $permissions
     * @return array<string, mixed>
     */
    public static function updateRole(
        int $id,
        string $name,
        string $description = '',
        ?array $permissions = null,
        ?string $slug = null,
    ): array {
        self::ensureTables();
        self::change(static function () use ($id, $name, $description, $permissions, $slug): void {
            self::requireRoles([$id]);
            $cleanName = trim($name);
            if ($cleanName === '') {
                throw new InvalidArgumentException('Role name is required.');
            }
            $update = [
                'name' => $cleanName,
                'description' => trim($description),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($slug !== null && trim($slug) !== '') {
                $cleanSlug = self::slugify($slug);
                $clash = Db::table(self::TABLE_ROLES)->where('slug', $cleanSlug)->first();
                if ($clash !== null && (int) $clash['id'] !== $id) {
                    throw new InvalidArgumentException("Role slug '{$cleanSlug}' is already in use.");
                }
                $update['slug'] = $cleanSlug;
            }
            Db::table(self::TABLE_ROLES)->where('id', $id)->update($update);
            if ($permissions !== null) {
                self::setRolePermissions($id, $permissions);
            }
        });
        return self::getRole($id) ?? [];
    }

    /**
     * Replaces all permission keys assigned to a role.
     *
     * @param list<string> $permissionKeys
     * @return list<string>
     * @throws InvalidArgumentException for a role that doesn't exist
     */
    public static function setRolePermissions(int $roleId, array $permissionKeys): array
    {
        self::ensureTables();
        $clean = self::normalizeList($permissionKeys);
        self::change(static function () use ($roleId, $clean): void {
            self::requireRoles([$roleId]);
            Db::table(self::TABLE_ROLE_PERMISSIONS)->where('role_id', $roleId)->delete();
            foreach ($clean as $k) {
                Db::table(self::TABLE_ROLE_PERMISSIONS)->insert([
                    'role_id' => $roleId,
                    'permission_key' => $k,
                ]);
            }
        });
        return $clean;
    }

    public static function deleteRole(int $id): bool
    {
        self::ensureTables();
        return self::change(static function () use ($id): bool {
            // The role first: whoever is giving it to a group right now has it locked, and is waited for
            $deleted = Db::table(self::TABLE_ROLES)->where('id', $id)->delete();
            Db::table(self::TABLE_ROLE_PERMISSIONS)->where('role_id', $id)->delete();
            Db::table(self::TABLE_GROUP_ROLES)->where('role_id', $id)->delete();
            Db::table(self::TABLE_USER_ROLES)->where('role_id', $id)->delete();
            return $deleted > 0;
        });
    }

    /** @return array<string, mixed>|null */
    public static function getRole(int $id): ?array
    {
        foreach (self::listRoles() as $r) {
            if ($r['id'] === $id) {
                return $r;
            }
        }
        return null;
    }

    /** @return list<array<string, mixed>> */
    public static function listUserGroups(): array
    {
        if (!Db::hasConnection() || !Schema::hasTable(self::TABLE_GROUPS)) {
            return [];
        }
        $groups = Db::table(self::TABLE_GROUPS)->orderBy('name', 'asc')->get();
        $grRows = Schema::hasTable(self::TABLE_GROUP_ROLES) ? Db::table(self::TABLE_GROUP_ROLES)->get() : [];
        $gmRows = Schema::hasTable(self::TABLE_GROUP_MEMBERS) ? Db::table(self::TABLE_GROUP_MEMBERS)->get() : [];

        $rolesById = [];
        foreach (self::listRoles() as $r) {
            $rolesById[$r['id']] = $r;
        }

        $roleIdsByGroup = [];
        foreach ($grRows as $gr) {
            $gid = (int) $gr['group_id'];
            $roleIdsByGroup[$gid][] = (int) $gr['role_id'];
        }
        $membersByGroup = [];
        foreach ($gmRows as $gm) {
            $gid = (int) $gm['group_id'];
            $membersByGroup[$gid][] = (string) $gm['user_id'];
        }

        $out = [];
        foreach ($groups as $g) {
            $gid = (int) $g['id'];
            $rids = array_values(array_filter(array_unique($roleIdsByGroup[$gid] ?? []), static fn (int $rid): bool => isset($rolesById[$rid])));
            $mids = array_values(array_unique($membersByGroup[$gid] ?? []));
            $roleObjs = [];
            $effectivePerms = [];
            foreach ($rids as $rid) {
                $roleObjs[] = [
                    'id' => $rolesById[$rid]['id'],
                    'slug' => $rolesById[$rid]['slug'],
                    'name' => $rolesById[$rid]['name'],
                    'permissionCount' => $rolesById[$rid]['permissionCount'],
                ];
                array_push($effectivePerms, ...$rolesById[$rid]['permissions']);
            }
            $out[] = [
                'id' => $gid,
                'slug' => (string) $g['slug'],
                'name' => (string) $g['name'],
                'description' => (string) ($g['description'] ?? ''),
                'roleIds' => $rids,
                'roles' => $roleObjs,
                'memberIds' => $mids,
                'memberCount' => count($mids),
                'effectivePermissions' => self::normalizeList($effectivePerms),
            ];
        }
        return $out;
    }

    /**
     * Creates a User Group and optionally assigns Roles and Member user IDs.
     *
     * @param list<int> $roleIds
     * @param list<int|string> $memberIds
     * @return array<string, mixed>
     */
    public static function createUserGroup(
        string $name,
        ?string $slug = null,
        string $description = '',
        array $roleIds = [],
        array $memberIds = [],
    ): array {
        self::ensureTables();
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('User group name is required.');
        }
        $cleanSlug = self::slugify($slug !== null && trim($slug) !== '' ? $slug : $cleanName);
        $id = self::change(static function () use ($cleanSlug, $cleanName, $description, $roleIds, $memberIds): int {
            if (Db::table(self::TABLE_GROUPS)->where('slug', $cleanSlug)->first() !== null) {
                throw new InvalidArgumentException("User group slug '{$cleanSlug}' already exists.");
            }
            $id = (int) Db::table(self::TABLE_GROUPS)->insertGetId([
                'slug' => $cleanSlug,
                'name' => $cleanName,
                'description' => trim($description),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            // (also when there are none: rows that name this id are older than the group)
            self::setGroupRoles($id, $roleIds);
            self::setGroupMembers($id, $memberIds);
            return $id;
        });
        return self::getUserGroup($id) ?? ['id' => $id, 'slug' => $cleanSlug, 'name' => $cleanName];
    }

    /**
     * Updates a User Group's metadata, assigned Roles, and/or Members.
     *
     * @param list<int>|null $roleIds
     * @param list<int|string>|null $memberIds
     * @return array<string, mixed>
     */
    public static function updateUserGroup(
        int $id,
        string $name,
        string $description = '',
        ?array $roleIds = null,
        ?array $memberIds = null,
        ?string $slug = null,
    ): array {
        self::ensureTables();
        self::change(static function () use ($id, $name, $description, $roleIds, $memberIds, $slug): void {
            self::requireUserGroup($id);
            $cleanName = trim($name);
            if ($cleanName === '') {
                throw new InvalidArgumentException('User group name is required.');
            }
            $update = [
                'name' => $cleanName,
                'description' => trim($description),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($slug !== null && trim($slug) !== '') {
                $cleanSlug = self::slugify($slug);
                $clash = Db::table(self::TABLE_GROUPS)->where('slug', $cleanSlug)->first();
                if ($clash !== null && (int) $clash['id'] !== $id) {
                    throw new InvalidArgumentException("User group slug '{$cleanSlug}' is already in use.");
                }
                $update['slug'] = $cleanSlug;
            }
            Db::table(self::TABLE_GROUPS)->where('id', $id)->update($update);
            if ($roleIds !== null) {
                self::setGroupRoles($id, $roleIds);
            }
            if ($memberIds !== null) {
                self::setGroupMembers($id, $memberIds);
            }
        });
        return self::getUserGroup($id) ?? [];
    }

    /**
     * Assigns roles to a User Group (replaces existing role assignments for that group).
     *
     * @param list<int|string> $roleIds
     * @return list<int>
     * @throws InvalidArgumentException for a group or a role that doesn't exist; the group then keeps the roles it has
     */
    public static function setGroupRoles(int $groupId, array $roleIds): array
    {
        self::ensureTables();
        return self::change(static function () use ($groupId, $roleIds): array {
            self::requireUserGroup($groupId);
            $clean = self::requireRoles($roleIds);
            Db::table(self::TABLE_GROUP_ROLES)->where('group_id', $groupId)->delete();
            foreach ($clean as $rid) {
                Db::table(self::TABLE_GROUP_ROLES)->insert([
                    'group_id' => $groupId,
                    'role_id' => $rid,
                ]);
            }
            return $clean;
        });
    }

    /**
     * Assigns users to a User Group (replaces existing memberships for that group).
     *
     * The ids aren't looked up: the app's users needn't be in this database.
     *
     * @param list<int|string> $memberIds
     * @return list<string>
     * @throws InvalidArgumentException for a group that doesn't exist
     */
    public static function setGroupMembers(int $groupId, array $memberIds): array
    {
        self::ensureTables();
        $clean = array_values(array_unique(array_filter(array_map(static fn (mixed $v): string => trim((string) $v), $memberIds), static fn (string $v): bool => $v !== '')));
        self::change(static function () use ($groupId, $clean): void {
            self::requireUserGroup($groupId);
            Db::table(self::TABLE_GROUP_MEMBERS)->where('group_id', $groupId)->delete();
            foreach ($clean as $uid) {
                Db::table(self::TABLE_GROUP_MEMBERS)->insert([
                    'group_id' => $groupId,
                    'user_id' => $uid,
                ]);
            }
        });
        return $clean;
    }

    public static function deleteUserGroup(int $id): bool
    {
        self::ensureTables();
        return self::change(static function () use ($id): bool {
            $deleted = Db::table(self::TABLE_GROUPS)->where('id', $id)->delete();
            Db::table(self::TABLE_GROUP_ROLES)->where('group_id', $id)->delete();
            Db::table(self::TABLE_GROUP_MEMBERS)->where('group_id', $id)->delete();
            return $deleted > 0;
        });
    }

    /** @return array<string, mixed>|null */
    public static function getUserGroup(int $id): ?array
    {
        foreach (self::listUserGroups() as $g) {
            if ($g['id'] === $id) {
                return $g;
            }
        }
        return null;
    }

    /**
     * Inspects a user's User Groups, effective Roles (with source), and Effective Permissions.
     *
     * @return array<string, mixed>
     */
    public static function inspectUser(int|string $userId): array
    {
        $user = null;
        if (Db::hasConnection() && Schema::hasTable(Auth::tableName())) {
            $row = Db::table(Auth::tableName())->where(Auth::idColumn(), $userId)->first();
            if ($row !== null) {
                unset($row[Auth::passwordColumn()]);
                $user = $row;
            }
        }
        if ($user === null) {
            $user = [Auth::idColumn() => $userId];
        }

        $uidStr = (string) $userId;
        $groups = [];
        $roleSources = [];
        $allRoles = [];
        foreach (self::listRoles() as $r) {
            $allRoles[$r['id']] = $r;
        }

        foreach (self::listUserGroups() as $g) {
            if (in_array($uidStr, $g['memberIds'], true)) {
                $groups[] = ['id' => $g['id'], 'slug' => $g['slug'], 'name' => $g['name']];
                foreach ($g['roleIds'] as $rid) {
                    $roleSources[$rid][] = 'group: ' . $g['name'];
                }
            }
        }

        // Direct user_roles rows
        if (Db::hasConnection() && Schema::hasTable(self::TABLE_USER_ROLES)) {
            foreach (Db::table(self::TABLE_USER_ROLES)->where('user_id', $uidStr)->get() as $ur) {
                $roleSources[(int) $ur['role_id']][] = 'direct assignment';
            }
        }

        // Match user['role'] slug to lyn_roles.slug
        $directSlug = strtolower(trim((string) ($user['role'] ?? '')));
        if ($directSlug !== '') {
            foreach ($allRoles as $rid => $r) {
                if (strtolower($r['slug']) === $directSlug) {
                    $roleSources[$rid][] = 'user.role (' . $directSlug . ')';
                }
            }
        }

        $effectiveRoles = [];
        foreach ($roleSources as $rid => $sources) {
            if (isset($allRoles[$rid])) {
                $effectiveRoles[] = [
                    'id' => $rid,
                    'slug' => $allRoles[$rid]['slug'],
                    'name' => $allRoles[$rid]['name'],
                    'sources' => array_values(array_unique($sources)),
                    'permissions' => $allRoles[$rid]['permissions'],
                ];
            }
        }

        return [
            'user' => $user,
            'groups' => $groups,
            'roles' => $effectiveRoles,
            'permissions' => self::effectivePermissions($user),
        ];
    }

    /**
     * The ids of roles that exist, each once. In a transaction they stay as they are until it ends: a role can't go,
     * nor be given other permissions, between this check and what is done after it.
     *
     * @internal
     * @param list<int|string> $ids
     * @return list<int>
     * @throws InvalidArgumentException for the first that doesn't exist
     */
    public static function requireRoles(array $ids): array
    {
        $wanted = [];
        foreach ($ids as $id) {
            $wanted[] = is_int($id) ? $id : (filter_var($id, FILTER_VALIDATE_INT) ?: throw new InvalidArgumentException("Role #{$id} not found."));
        }
        $wanted = array_values(array_unique($wanted));
        $found = $wanted === [] ? [] : array_map(intval(...), Db::table(self::TABLE_ROLES)->whereIn('id', $wanted)->orderBy('id')->lockForUpdate()->pluck('id'));
        foreach ($wanted as $id) {
            in_array($id, $found, true) || throw new InvalidArgumentException("Role #{$id} not found.");
        }
        return $wanted;
    }

    /**
     * As requireRoles(), for a user group.
     *
     * @internal
     * @throws InvalidArgumentException when there is no such group
     */
    public static function requireUserGroup(int $id): void
    {
        Db::table(self::TABLE_GROUPS)->where('id', $id)->lockForUpdate()->first() ?? throw new InvalidArgumentException("User group #{$id} not found.");
    }

    // -------------------------------------------------------------------------
    // Internals

    /**
     * Runs a change to roles or groups: all of it happens, or nothing.
     *
     * @template T
     * @param Closure(): T $change
     * @return T
     */
    private static function change(Closure $change): mixed
    {
        try {
            return Db::transaction($change);
        } finally {
            self::clearCache();
        }
    }

    /** @return list<int> */
    private static function userRoleIds(mixed $user): array
    {
        $roleIds = [];
        $idCol = Auth::idColumn();
        $uid = is_array($user) ? ($user[$idCol] ?? $user['id'] ?? $user['sub'] ?? null) : (is_object($user) ? ($user->$idCol ?? $user->id ?? null) : null);
        $roleSlug = is_array($user) ? ($user['role'] ?? null) : (is_object($user) ? ($user->role ?? null) : null);

        if ($uid !== null && (is_int($uid) || is_string($uid)) && (string) $uid !== '') {
            $uidStr = (string) $uid;
            if (Schema::hasTable(self::TABLE_GROUPS) && Schema::hasTable(self::TABLE_GROUP_MEMBERS) && Schema::hasTable(self::TABLE_GROUP_ROLES)) {
                $groupIds = array_map(
                    static fn (array $r): int => (int) $r['group_id'],
                    Db::table(self::TABLE_GROUP_MEMBERS)->where('user_id', $uidStr)->get(),
                );
                // (only of groups that exist, as the lists show them; the same for the roles below)
                if ($groupIds !== []) {
                    $groupIds = Db::table(self::TABLE_GROUPS)->whereIn('id', $groupIds)->pluck('id');
                }
                if ($groupIds !== []) {
                    foreach (Db::table(self::TABLE_GROUP_ROLES)->whereIn('group_id', $groupIds)->get() as $gr) {
                        $roleIds[] = (int) $gr['role_id'];
                    }
                }
            }
            if (Schema::hasTable(self::TABLE_USER_ROLES)) {
                foreach (Db::table(self::TABLE_USER_ROLES)->where('user_id', $uidStr)->get() as $ur) {
                    $roleIds[] = (int) $ur['role_id'];
                }
            }
        }

        if ($roleIds !== []) {
            $roleIds = array_map(intval(...), Db::table(self::TABLE_ROLES)->whereIn('id', array_values(array_unique($roleIds)))->pluck('id'));
        }

        if (is_string($roleSlug) && trim($roleSlug) !== '') {
            $row = Db::table(self::TABLE_ROLES)->where('slug', strtolower(trim($roleSlug)))->first();
            if ($row !== null) {
                $roleIds[] = (int) $row['id'];
            }
        }

        return array_values(array_unique($roleIds));
    }

    private static function userCacheKey(mixed $user): ?string
    {
        if (is_array($user)) {
            $idCol = Auth::idColumn();
            $uid = $user[$idCol] ?? $user['id'] ?? $user['sub'] ?? null;
            $role = $user['role'] ?? '';
            if ($uid !== null && (is_int($uid) || is_string($uid))) {
                // (and the permissions it carries: a token may have fewer than the user's other one)
                return 'u:' . $uid . '|r:' . (string) $role . '|p:' . json_encode($user['permissions'] ?? null, JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        }
        return null;
    }

    public static function matches(string $granted, string $needed): bool
    {
        $g = self::normalizeKey($granted);
        $n = self::normalizeKey($needed);
        if ($g === '' || $n === '') {
            return false;
        }
        if ($g === '*' || $g === $n) {
            return true;
        }
        if (str_ends_with($g, '.*')) {
            $prefix = substr($g, 0, -1); // includes trailing '.'
            return str_starts_with($n, $prefix);
        }
        if (str_ends_with($g, ':*')) {
            $prefix = substr($g, 0, -1); // includes trailing ':'
            return str_starts_with($n, $prefix);
        }
        return false;
    }

    /** @return list<string> */
    public static function splitKeys(string $raw): array
    {
        $parts = preg_split('/[|,]+/', $raw) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $clean = self::normalizeKey($p);
            if ($clean !== '') {
                $out[] = $clean;
            }
        }
        return array_values(array_unique($out));
    }

    public static function normalizeKey(string $key): string
    {
        return strtolower(trim($key));
    }

    /**
     * @param array<mixed> $list
     * @return list<string>
     */
    private static function normalizeList(array $list): array
    {
        $out = [];
        foreach ($list as $item) {
            if (!is_string($item)) {
                continue;
            }
            $k = self::normalizeKey($item);
            if ($k !== '') {
                $out[] = $k;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    public static function categoryOf(string $key): string
    {
        if ($key === '*') {
            return 'System';
        }
        foreach (['.', ':'] as $sep) {
            $pos = strpos($key, $sep);
            if ($pos !== false && $pos > 0) {
                return self::humanizeWord(substr($key, 0, $pos));
            }
        }
        return 'General';
    }

    public static function humanizeKey(string $key): string
    {
        if ($key === '*') {
            return 'Full Access (All Permissions)';
        }
        $parts = preg_split('/[.:]+/', $key) ?: [$key];
        return implode(' — ', array_map([self::class, 'humanizeWord'], $parts));
    }

    private static function humanizeWord(string $w): string
    {
        $clean = preg_replace('/([a-z])([A-Z])/', '$1 $2', $w) ?? $w;
        $clean = str_replace(['_', '-'], ' ', $clean);
        return ucwords(strtolower(trim($clean)));
    }

    private static function slugify(string $text): string
    {
        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '_', $text) ?? '', '_'));
        return $slug !== '' ? $slug : 'custom';
    }

    /** @return list<array{name: string, line: int}> */
    private static function mapFunctionLineRanges(string $code): array
    {
        $out = [];
        if (preg_match_all('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $match) {
                $out[] = [
                    'name' => $match[0],
                    'line' => substr_count($code, "\n", 0, $match[1]) + 1,
                ];
            }
        }
        return $out;
    }

    /** @param list<array{name: string, line: int}> $fnMap */
    private static function enclosingFunctionAtLine(array $fnMap, int $line): string
    {
        $current = '';
        foreach ($fnMap as $fn) {
            if ($fn['line'] <= $line) {
                $current = $fn['name'];
            } else {
                break;
            }
        }
        return $current;
    }

    private static function isInsideJsxReturn(string $code, int $offset): bool
    {
        $prefix = substr($code, 0, $offset);
        $lastReturn = strrpos($prefix, 'return');
        if ($lastReturn === false) {
            return false;
        }
        $after = substr($prefix, $lastReturn);
        return preg_match('/return\s*\(?\s*</s', $after) === 1;
    }
}

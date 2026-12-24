<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Admin;
use Lyn\Admin\AdminPanel;
use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Permission;
use Lyn\Permissions;
use Lyn\Project;
use Lyn\Runtime\Loader;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;
use Lyn\Validation\ValidationError;

/**
 * Comprehensive coverage for AdminPanel, Admin, Permissions, and Permission edge cases:
 * auto-discovery heuristics, parameter input types, RBAC CRUD + HTTP API error paths,
 * login/logout/dev-login/rate-limit/env-hash/username/ability/guard/redirect/host/origin checks,
 * and RpcError/mapped/500 invoke error handling.
 */
final class AdminAndPermissionsCoverageTest
{
    private static int $nsSeq = 0;

    /** @var list<string> */
    private array $dirs = [];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    public function run(): void
    {
        foreach (['LYN_ADMIN_PASSWORD', 'LYN_ADMIN_PASSWORD_HASH', 'LYN_ADMIN_EMAIL', 'LYN_ADMIN_USER', 'APP_ENV', AdminPanel::HOSTS_ENV] as $k) {
            $this->savedEnv[$k] = getenv($k);
        }

        try {
            $this->testAdminAndPermissionAttributes();
            $this->testPermissionsUnitAndDbEdgeCases();
            $this->testAdminPanelDiscoveryAndInvoke();
            $this->testAdminErrorsAreMasked();
            $this->testUnknownRolesAndGroups();
            $this->testDelegateNamesARoleTooEarly();
            $this->testAdminPanelRbacHttpApi();
            $this->testAdminPanelAuthLoginAndSecurity();
        } finally {
            foreach ($this->savedEnv as $k => $v) {
                putenv($v === false ? $k : "{$k}={$v}");
            }
            Env::reset();
            Auth::reset();
            Session::reset();
            Permissions::reset();
            RateLimiter::reset();
            ServerRegistry::reset();
            Db::reset();
            Loader::use(null);
            foreach ($this->dirs as $d) {
                self::rmdir($d);
            }
        }
    }

    private function testAdminAndPermissionAttributes(): void
    {
        Assert::throws(static fn () => new Permission('  '), '#[Permission] key cannot be empty');
        Assert::throws(static fn () => Admin::group('   '), 'Admin group name cannot be empty');
        Assert::throws(static fn () => Admin::register('   ', static fn () => null), 'Admin item id cannot be empty');
    }

    private function testPermissionsUnitAndDbEdgeCases(): void
    {
        Db::reset();
        Auth::reset();
        Permissions::reset();

        // Empty key, defined(), hasTables/ensureTables without DB
        Assert::throws(static fn () => Permissions::define('   '), 'Permission key cannot be empty');
        Permissions::define('*', '', '', '');
        Permissions::define('singleword', '', '', '');
        Assert::true(isset(Permissions::defined()['*']));
        Assert::same('System', Permissions::defined()['*']['category']);
        Assert::same('General', Permissions::defined()['singleword']['category']);
        Assert::same('Full Access (All Permissions)', Permissions::defined()['*']['label']);

        Assert::true(!Permissions::hasTables());
        Assert::throws(static fn () => Permissions::ensureTables(), 'No database connection configured');

        // allowed() / allowedAll() edge cases
        Assert::true(!Permissions::allowed('   '));
        Assert::true(!Permissions::allowedAll([]));

        // Custom resolver & granted override with explicit user
        Permissions::resolveUsing(static fn (mixed $u): array => ['orders.read', 'orders.write']);
        Assert::true(Permissions::allowedAll(['orders.read', 'orders.write'], ['id' => 1]));
        Assert::true(!Permissions::allowedAll(['orders.read', 'orders.delete'], ['id' => 1]));
        Permissions::resolveUsing(null);

        Permissions::grant(['billing.view']);
        Assert::same(['billing.view'], Permissions::effectivePermissions(['id' => 99]));
        Permissions::grant(null);

        // User array with inline permissions + uncacheable non-array/non-object user
        Assert::same(['inline.perm'], Permissions::effectivePermissions(['permissions' => ['inline.perm', '']]));
        Assert::same([], Permissions::effectivePermissions('scalar-user'));
        Assert::true(!Permissions::matches('orders.*', ''));

        // DB-backed RBAC CRUD edge cases
        Db::connect('sqlite::memory:');
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role')->default('user');
        });
        Permissions::ensureTables();

        // Invalid custom permission key, update existing custom permission, delete missing
        Assert::throws(static fn () => Permissions::saveCustomPermission('bad key!!'), 'Invalid permission key');
        $p1 = Permissions::saveCustomPermission('reports.export', 'Export', 'Reports', 'Initial');
        Assert::same('reports.export', $p1['key']);
        $p2 = Permissions::saveCustomPermission('reports.export', 'Export Reports', 'Analytics', 'Updated');
        Assert::same('Export Reports', $p2['label']);
        Assert::true(!Permissions::deleteCustomPermission(''));
        Assert::true(!Permissions::deleteCustomPermission('nonexistent.key'));

        // Role CRUD errors + updateRole (not found, empty name, slug clash, valid update with slug + perms)
        Assert::throws(static fn () => Permissions::createRole('   '), 'Role name is required');
        $r1 = Permissions::createRole('Editor', 'editor', 'Edits', ['reports.export']);
        $r2 = Permissions::createRole('Viewer', 'viewer', 'Views', ['reports.view']);
        Assert::throws(static fn () => Permissions::createRole('Dup', 'editor'), 'already exists');
        Assert::throws(static fn () => Permissions::updateRole(9999, 'X'), 'not found');
        Assert::throws(static fn () => Permissions::updateRole((int) $r1['id'], '   '), 'Role name is required');
        Assert::throws(static fn () => Permissions::updateRole((int) $r1['id'], 'Ed', '', null, 'viewer'), 'is already in use');

        $r1Up = Permissions::updateRole((int) $r1['id'], 'Senior Editor', 'Updated desc', ['reports.*'], 'senior-editor');
        Assert::same('Senior Editor', $r1Up['name']);
        Assert::same('senior_editor', $r1Up['slug']);
        Assert::same(null, Permissions::getRole(99999));

        // User group CRUD errors + updateUserGroup
        Assert::throws(static fn () => Permissions::createUserGroup('   '), 'User group name is required');
        $g1 = Permissions::createUserGroup('Ops', 'ops', 'Operations', [(int) $r1['id']], ['1']);
        $g2 = Permissions::createUserGroup('Sec', 'sec', 'Security', [(int) $r2['id']], []);
        Assert::throws(static fn () => Permissions::createUserGroup('Dup', 'ops'), 'already exists');
        Assert::throws(static fn () => Permissions::updateUserGroup(9999, 'X'), 'not found');
        Assert::throws(static fn () => Permissions::updateUserGroup((int) $g1['id'], '   '), 'User group name is required');
        Assert::throws(static fn () => Permissions::updateUserGroup((int) $g1['id'], 'Ops2', '', null, null, 'sec'), 'is already in use');

        $g1Up = Permissions::updateUserGroup((int) $g1['id'], 'Ops Team', 'New desc', [(int) $r1['id'], (int) $r2['id']], ['1', '2'], 'ops-team');
        Assert::same('Ops Team', $g1Up['name']);
        Assert::same('ops_team', $g1Up['slug']);
        Assert::same(null, Permissions::getUserGroup(99999));

        // Direct user role assignment + inspectUser on missing user ID (synthesizes [id => uid])
        Db::table(Permissions::TABLE_USER_ROLES)->insert([
            'user_id' => '77',
            'role_id' => (int) $r1['id'],
        ]);
        Permissions::clearCache();
        $insp = Permissions::inspectUser(77);
        Assert::same(77, $insp['user']['id']);
        Assert::true(in_array('reports.*', $insp['permissions'], true));
        Assert::true(Permissions::allowed('reports.export', ['id' => 77]));

        // Discover in project merges duplicate metadata & custom DB permissions
        Permissions::define('reports.export', '', '', '');
        $proj = $this->makeAdminProject();
        $cat = Permissions::discoverInProject($proj);
        $keys = array_column($cat, 'key');
        Assert::true(in_array('reports.export', $keys, true));

        // Without DB connection: listRoles / listUserGroups return []
        Db::reset();
        Assert::same([], Permissions::listRoles());
        Assert::same([], Permissions::listUserGroups());
    }

    private function testAdminPanelDiscoveryAndInvoke(): void
    {
        Db::reset();
        Auth::reset();
        Session::reset();
        Permissions::reset();
        ServerRegistry::reset();
        Admin::reset();

        $proj = $this->makeAdminProject();

        // Programmatic registration with custom groupOrder, options (both assoc & {value,label}), doc comments, types
        Admin::register(
            'prog.custom',
            /**
             * @param array<string, mixed> $meta
             *
             * Custom programmatic action.
             */
            static function (
                int|string $target,
                mixed $anyVal,
                array $meta,
                string $api_secret,
                string $due_date,
                string $webhook_url,
                string $description,
                string $choice = 'a',
                string $choice2 = 'x',
            ): Response {
                return Response::json(['target' => $target, 'choice' => $choice]);
            },
            title: 'Custom Prog',
            group: 'Operations',
            groupOrder: 5,
            type: Admin::CUSTOM,
            fields: [
                'choice' => ['options' => [['value' => 'a', 'label' => 'Alpha'], ['value' => 'b']]],
                'choice2' => ['options' => ['x' => 'X-Ray', 'y' => 'Yankee']],
            ],
        );

        Admin::register('prog.rpc_err', static function (): void {
            throw new RpcError('Teapot error', 418, null, ['tip' => 'brew']);
        }, group: 'Operations', groupOrder: 1);

        Admin::register('prog.mapped_err', static function (): void {
            throw new \DomainException('Mapped domain error');
        }, group: 'Operations');

        Admin::register('prog.crash', static function (): void {
            throw new \RuntimeException('Crash boom');
        }, group: 'Operations');

        ServerRegistry::configure(
            debug: false,
            logger: static function (\Throwable $e): void {},
            exceptionMapper: static fn (\Throwable $e): ?RpcError => $e instanceof \DomainException ? new RpcError($e->getMessage(), 409, $e, ['d' => 1]) : null,
        );

        $panel = new AdminPanel($proj, prefix: '/_lyn/admin', allowLoopbackDev: true);
        Assert::same('/_lyn/admin', $panel->prefix());

        $hdr = ['host' => '127.0.0.1:8080', AdminPanel::HEADER => '1'];

        // Unknown path -> 404; bad method on / -> 405; HEAD on / -> 200 empty
        Assert::same(404, $panel->handle(new Request('GET', '/_lyn/admin/nope', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(405, $panel->handle(new Request('POST', '/_lyn/admin', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);
        $headRes = $panel->handle(new Request('HEAD', '/_lyn/admin', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $headRes->status);
        Assert::same('', $headRes->body);

        // Schema exercises auto-discovery of all inferred types (import, log, chart, detail, table, action, form, path param, #[Auth('admin.*')])
        $schemaRes = $panel->handle(new Request('GET', '/_lyn/admin/api/schema', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $schemaRes->status);
        $schema = json_decode($schemaRes->body, true);
        Assert::true($schema['ok'] === true);
        $typesById = [];
        foreach ($schema['items'] as $it) {
            $typesById[$it['id']] = $it['type'];
        }
        $allTypes = array_values($typesById);
        Assert::true(in_array(Admin::IMPORT, $allTypes, true));
        Assert::true(in_array(Admin::LOG, $allTypes, true));
        Assert::true(in_array(Admin::CHART, $allTypes, true));
        Assert::true(in_array(Admin::DETAIL, $allTypes, true));
        Assert::true(in_array(Admin::TABLE, $allTypes, true));
        Assert::true(in_array(Admin::ACTION, $allTypes, true));
        Assert::true(in_array(Admin::FORM, $allTypes, true));

        // Invoke errors: missing id (400), Response return (200), RpcError (418), mapped exception (409), unhandled Throwable (500)
        $rMissing = $panel->handle(new Request('POST', '/_lyn/admin/api/invoke', [], $hdr, '{}', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(400, $rMissing->status);

        $rProg = $panel->handle(new Request('POST', '/_lyn/admin/api/invoke', [], $hdr, json_encode([
            'id' => 'registered:prog.custom',
            'args' => [
                'target' => 5,
                'anyVal' => 'ok',
                'meta' => ['k' => 1],
                'api_secret' => 's',
                'due_date' => '2026-01-01',
                'webhook_url' => 'https://example.test',
                'description' => 'hi',
                'choice' => 'a',
            ],
        ]) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $rProg->status);
        Assert::contains('"target":5', $rProg->body);

        $rRpc = $panel->handle(new Request('POST', '/_lyn/admin/api/invoke', [], $hdr, json_encode(['id' => 'registered:prog.rpc_err', 'args' => []]) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(418, $rRpc->status);
        Assert::contains('brew', $rRpc->body);

        $rMapped = $panel->handle(new Request('POST', '/_lyn/admin/api/invoke', [], $hdr, json_encode(['id' => 'registered:prog.mapped_err', 'args' => []]) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(409, $rMapped->status);
        Assert::contains('Mapped domain error', $rMapped->body);

        $rCrash = $panel->handle(new Request('POST', '/_lyn/admin/api/invoke', [], $hdr, json_encode(['id' => 'registered:prog.crash', 'args' => []]) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(500, $rCrash->status);
        Assert::contains('Crash boom', $rCrash->body);
    }

    /** What a driver says about its server is masked, whichever kind of error it comes in. */
    private function testAdminErrorsAreMasked(): void
    {
        Db::reset();
        Auth::reset();
        Session::reset();
        Permissions::reset();
        ServerRegistry::reset();
        Admin::reset();
        $says = 'app:S3cr/et@1@cache.internal is down';
        $masked = '••••••••@cache.internal is down';
        $errors = [
            'invalid' => [static fn (): \Throwable => new ValidationError(['x' => ['Wrong']], $says), 422],
            'refused' => [static fn (): \Throwable => new RpcError($says, 409), 409],
            'mapped' => [static fn (): \Throwable => new \DomainException($says), 410],
            'crash' => [static fn (): \Throwable => new \RuntimeException($says), 500],
        ];
        foreach ($errors as $id => [$make]) {
            Admin::register($id, static fn () => throw $make(), group: 'Operations');
        }
        ServerRegistry::configure(debug: false, logger: static function (\Throwable $e): void {
        }, exceptionMapper: static fn (\Throwable $e): ?RpcError => $e instanceof \DomainException ? new RpcError($e->getMessage(), 410) : null);
        $panel = new AdminPanel($this->makeAdminProject(), prefix: '/_lyn/admin', allowLoopbackDev: true);
        $post = static function (string $what, array $body) use ($panel): array {
            $answer = $panel->handle(new Request('POST', '/_lyn/admin/api/' . $what, [], ['host' => 'localhost', AdminPanel::HEADER => '1'], (string) json_encode($body), [], '127.0.0.1'), '127.0.0.1');
            return [$answer->status, json_decode($answer->body, true)['error'] ?? null];
        };
        foreach ($errors as $id => [, $status]) {
            Assert::same([$status, $masked], $post('invoke', ['id' => 'registered:' . $id, 'args' => []]), $id);
        }
        // The same for what isn't a panel: a database's own words, and those of a refusal
        Db::connect('sqlite::memory:');
        Permissions::ensureTables();
        Db::statement("CREATE TRIGGER full BEFORE INSERT ON lyn_roles BEGIN SELECT RAISE(ABORT, '{$says}'); END");
        [$status, $error] = $post('rbac/roles', ['name' => 'Staff']);
        Assert::same(500, $status);
        Assert::contains($masked, $error);
        [$status, $error] = $post('rbac/permissions', ['key' => 'a b:S3cr@host!']);
        Assert::same(422, $status);
        Assert::notContains('S3cr@', $error);
    }

    /** Roles and groups that don't exist are refused, and a change that is refused or fails changes nothing. */
    private function testUnknownRolesAndGroups(): void
    {
        Db::reset();
        Auth::reset();
        Permissions::reset();
        Db::connect('sqlite::memory:');
        Permissions::ensureTables();
        $viewer = Permissions::createRole('Viewer', permissions: ['reports.view']);
        $group = Permissions::createUserGroup('Ops', description: 'before', roleIds: [$viewer['id']], memberIds: ['7']);
        $refused = static function (callable $change, string $message) use ($group, $viewer): void {
            $before = [Permissions::listRoles(), Permissions::listUserGroups(), Db::table(Permissions::TABLE_GROUP_ROLES)->get(), Db::table(Permissions::TABLE_GROUP_MEMBERS)->get()];
            try {
                $change();
                Assert::true(false, "refused: {$message}");
            } catch (\InvalidArgumentException $e) {
                Assert::same($message, $e->getMessage());
            }
            Assert::same($before, [Permissions::listRoles(), Permissions::listUserGroups(), Db::table(Permissions::TABLE_GROUP_ROLES)->get(), Db::table(Permissions::TABLE_GROUP_MEMBERS)->get()], "nothing changed: {$message}");
            Assert::same(0, Db::transactionLevel());
        };
        foreach ([[9, '9'], ['9', '9'], ['abc', 'abc'], [0, '0'], ['', ''], [-1, '-1'], ['1.5', '1.5'], [PHP_INT_MAX, (string) PHP_INT_MAX], [PHP_INT_MAX . '0', PHP_INT_MAX . '0']] as [$id, $shown]) {
            $refused(static fn () => Permissions::setGroupRoles($group['id'], [$viewer['id'], $id]), "Role #{$shown} not found.");
        }
        $refused(static fn () => Permissions::setGroupRoles(9, [$viewer['id']]), 'User group #9 not found.');
        $refused(static fn () => Permissions::setGroupRoles(9, []), 'User group #9 not found.');
        $refused(static fn () => Permissions::setGroupMembers(9, ['7']), 'User group #9 not found.');
        $refused(static fn () => Permissions::setRolePermissions(9, ['*']), 'Role #9 not found.');
        $refused(static fn () => Permissions::updateRole(9, 'Nine', permissions: ['*']), 'Role #9 not found.');
        $refused(static fn () => Permissions::updateUserGroup($group['id'], 'Renamed', 'after', [9], ['8']), 'Role #9 not found.');
        $refused(static fn () => Permissions::createUserGroup('Half', roleIds: [9], memberIds: ['7']), 'Role #9 not found.');

        // The same role twice, as a number and as a text, is one; none is allowed as well
        Assert::same([$viewer['id']], Permissions::setGroupRoles($group['id'], [$viewer['id'], (string) $viewer['id']]));
        Assert::same([], Permissions::setGroupRoles($group['id'], []));
        Permissions::setGroupRoles($group['id'], [$viewer['id']]);

        // A database error half-way leaves what was there
        Db::statement("CREATE TRIGGER full BEFORE INSERT ON lyn_role_permissions WHEN NEW.permission_key = 'z.last' BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        Assert::throws(static fn () => Permissions::setRolePermissions($viewer['id'], ['a.first', 'z.last']), 'disk full');
        Assert::same(['reports.view'], Permissions::getRole($viewer['id'])['permissions']);
        Assert::throws(static fn () => Permissions::createRole('Late', permissions: ['a.first', 'z.last']), 'disk full');
        Assert::same(1, count(Permissions::listRoles()), 'no role with half of its permissions');
        Assert::throws(static fn () => Permissions::updateRole($viewer['id'], 'Renamed', permissions: ['z.last']), 'disk full');
        Assert::same('Viewer', Permissions::getRole($viewer['id'])['name']);

        // Rows an earlier version stored for ids that didn't exist yet don't give the role that gets the id
        $next = $viewer['id'] + 1;
        Db::table(Permissions::TABLE_GROUP_ROLES)->insert(['group_id' => $group['id'], 'role_id' => $next]);
        Db::table(Permissions::TABLE_USER_ROLES)->insert(['user_id' => '8', 'role_id' => $next]);
        Db::table(Permissions::TABLE_GROUP_MEMBERS)->insert(['group_id' => $group['id'] + 1, 'user_id' => '8']);
        Db::table(Permissions::TABLE_GROUP_ROLES)->insert(['group_id' => $group['id'] + 1, 'role_id' => $viewer['id']]);
        Assert::same([$viewer['id']], Permissions::getUserGroup($group['id'])['roleIds'], "a role that doesn't exist isn't listed");
        Assert::same([[$group['id']], 1], [Permissions::getRole($viewer['id'])['groupIds'], Permissions::getRole($viewer['id'])['groupCount']], "nor a group that doesn't");
        $owner = Permissions::createRole('Owner', permissions: ['*']);
        Assert::same($next, $owner['id']);
        Assert::true(!Permissions::allowed('billing.refund', ['id' => 7]), 'a member of the group');
        Assert::true(!Permissions::allowed('billing.refund', ['id' => 8]), 'a user');
        // Nor what they have themselves: not shown, so not given either
        Permissions::clearCache();
        Db::table(Permissions::TABLE_ROLE_PERMISSIONS)->insert(['role_id' => 77, 'permission_key' => '*']);
        Db::table(Permissions::TABLE_USER_ROLES)->insert(['user_id' => '9', 'role_id' => 77]);
        Assert::same([[], [], []], [Permissions::effectivePermissions(['id' => 8]), Permissions::effectivePermissions(['id' => 9]), Permissions::inspectUser(8)['roles']], 'through a group that is not there, and a role that is not');
        Assert::same(['reports.view'], Permissions::effectivePermissions(['id' => 7]), 'a group and a role that are');
        Assert::same([[], [], 0], [($empty = Permissions::createUserGroup('Empty'))['roleIds'], $empty['memberIds'], $empty['memberCount']]);
    }

    /** Someone who may only hand out what they hold can't name a role before it exists. */
    private function testDelegateNamesARoleTooEarly(): void
    {
        Db::reset();
        Auth::reset();
        Session::reset();
        Permissions::reset();
        Db::connect('sqlite::memory:');
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
        });
        Db::table('users')->insert([['name' => 'Ann'], ['name' => 'Ben']]);
        $staff = Permissions::createRole('Staff', permissions: ['admin.*']);
        $group = Permissions::createUserGroup('Staff', roleIds: [$staff['id']], memberIds: ['2']);
        Auth::configure(currentUserResolver: static fn (): array => ['id' => 2, 'name' => 'Ben']);
        $panel = new AdminPanel($this->makeAdminProject(), prefix: '/_lyn/admin', guard: static fn (): bool => true);
        $post = static function (string $what, array $body, string $method = 'POST') use ($panel): array {
            $answer = $panel->handle(new Request($method, '/_lyn/admin/api/rbac/' . $what, [], ['host' => 'localhost', AdminPanel::HEADER => '1'], (string) json_encode($body), [], '127.0.0.1'), '127.0.0.1');
            return [$answer->status, json_decode($answer->body, true)['error'] ?? null];
        };
        $next = $staff['id'] + 1;
        Assert::same([422, "Role #{$next} not found."], $post('groups', ['id' => $group['id'], 'name' => 'Staff', 'roleIds' => [$staff['id'], $next], 'memberIds' => ['2']]));
        Assert::same([422, "Role #{$next} not found."], $post('groups', ['name' => 'Mine', 'roleIds' => [$next], 'memberIds' => ['2']]));
        Assert::same([422, "Role #{$next} not found."], $post('roles', ['id' => $next, 'name' => 'Mine', 'permissions' => ['admin.rbac']]));
        Assert::same([422, 'User group #9 not found.'], $post('groups', ['id' => 9, 'name' => 'Mine', 'roleIds' => [], 'memberIds' => ['2']]));
        Permissions::createRole('Owner', permissions: ['*']);
        Assert::true(!Permissions::allowed('billing.refund', ['id' => 2]), 'nothing gained when the role is made');
        Assert::same(403, $post('groups', ['id' => $group['id'], 'name' => 'Staff', 'roleIds' => [$next], 'memberIds' => ['2']])[0]);
        Assert::same([200, null], $post('groups', ['id' => $group['id'], 'name' => 'Staff', 'roleIds' => [$staff['id']], 'memberIds' => ['2']]), 'what they hold they can hand out');
        Assert::same([1, 0], [count(Permissions::listUserGroups()), Db::transactionLevel()]);
        Assert::same([200, null], $post('roles', ['id' => 99], 'DELETE'), 'nothing to delete is no error');
    }

    private function testAdminPanelRbacHttpApi(): void
    {
        Db::reset();
        Auth::reset();
        Session::reset();
        Permissions::reset();
        Admin::reset();

        $proj = $this->makeAdminProject();
        $panel = new AdminPanel($proj, prefix: '/_lyn/admin', allowLoopbackDev: true);
        $hdr = ['host' => '127.0.0.1:8080', AdminPanel::HEADER => '1'];

        // Without DB: rbac state works with dbAvailable=false; POST rbac/roles throws RuntimeException -> 500
        $rStateNoDb = $panel->handle(new Request('GET', '/_lyn/admin/api/rbac', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $rStateNoDb->status);
        Assert::contains('"dbAvailable":false', $rStateNoDb->body);

        $rErr500 = $panel->handle(new Request('POST', '/_lyn/admin/api/rbac/roles', [], $hdr, json_encode(['name' => 'R']) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(500, $rErr500->status);

        // A database without the tables: they are made by the first change, not by looking
        Db::connect('sqlite::memory:');
        $rState = $panel->handle(new Request('GET', '/_lyn/admin/api/rbac', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $rState->status);
        Assert::contains('"dbAvailable":true', $rState->body);
        Assert::same([], Schema::tables());

        // Method Not Allowed & bad payload checks across all RBAC endpoints
        Assert::same(405, $panel->handle(new Request('POST', '/_lyn/admin/api/rbac', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(400, $panel->handle(new Request('POST', '/_lyn/admin/api/rbac/permissions', [], $hdr, 'not-json', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(422, $panel->handle(new Request('POST', '/_lyn/admin/api/rbac/permissions', [], $hdr, json_encode(['key' => '!!']) ?: '', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(405, $panel->handle(new Request('PUT', '/_lyn/admin/api/rbac/permissions', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);

        Assert::same(400, $panel->handle(new Request('POST', '/_lyn/admin/api/rbac/roles', [], $hdr, 'not-json', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(400, $panel->handle(new Request('DELETE', '/_lyn/admin/api/rbac/roles', [], $hdr, '{}', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(405, $panel->handle(new Request('PUT', '/_lyn/admin/api/rbac/roles', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);

        // Create and UPDATE role via HTTP API
        $rRoleCreate = $panel->handle(new Request('POST', '/_lyn/admin/api/rbac/roles', [], $hdr, json_encode(['name' => 'Staff', 'permissions' => ['items.read']]) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $rRoleCreate->status);
        $roleId = (int) json_decode($rRoleCreate->body, true)['role']['id'];
        $rRoleUpdate = $panel->handle(new Request('POST', '/_lyn/admin/api/rbac/roles', [], $hdr, json_encode(['id' => $roleId, 'name' => 'Lead Staff', 'permissions' => ['items.*']]) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $rRoleUpdate->status);
        Assert::contains('Lead Staff', $rRoleUpdate->body);

        // Groups errors + create + UPDATE
        Assert::same(400, $panel->handle(new Request('POST', '/_lyn/admin/api/rbac/groups', [], $hdr, 'bad', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(400, $panel->handle(new Request('DELETE', '/_lyn/admin/api/rbac/groups', [], $hdr, '{}', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(405, $panel->handle(new Request('PUT', '/_lyn/admin/api/rbac/groups', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);

        $rGrpCreate = $panel->handle(new Request('POST', '/_lyn/admin/api/rbac/groups', [], $hdr, json_encode(['name' => 'TeamA', 'roleIds' => [$roleId], 'memberIds' => ['1']]) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $rGrpCreate->status);
        $grpId = (int) json_decode($rGrpCreate->body, true)['group']['id'];
        $rGrpUpdate = $panel->handle(new Request('POST', '/_lyn/admin/api/rbac/groups', [], $hdr, json_encode(['id' => $grpId, 'name' => 'TeamA2', 'roleIds' => [$roleId], 'memberIds' => ['1']]) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $rGrpUpdate->status);
        Assert::contains('TeamA2', $rGrpUpdate->body);

        // Inspect errors
        Assert::same(405, $panel->handle(new Request('POST', '/_lyn/admin/api/rbac/inspect', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(400, $panel->handle(new Request('GET', '/_lyn/admin/api/rbac/inspect', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);
    }

    private function testAdminPanelAuthLoginAndSecurity(): void
    {
        Db::reset();
        Auth::reset();
        Session::reset();
        RateLimiter::reset();
        Env::reset();

        $proj = $this->makeAdminProject();
        $hdr = ['host' => '127.0.0.1:8080', AdminPanel::HEADER => '1'];

        // 1. Non-loopback peer in loopback dev mode -> 403
        $devPanel = new AdminPanel($proj, prefix: '/_lyn/admin', allowLoopbackDev: true);
        $rRemote = $devPanel->handle(new Request('GET', '/_lyn/admin', [], ['host' => '127.0.0.1:8080'], '', [], '203.0.113.5'), '203.0.113.5');
        Assert::same(403, $rRemote->status);

        // 2. /login page GET, HEAD, and 405 POST
        Assert::same(405, $devPanel->handle(new Request('POST', '/_lyn/admin/login', [], ['host' => '127.0.0.1:8080'], '', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(200, $devPanel->handle(new Request('GET', '/_lyn/admin/login', [], ['host' => '127.0.0.1:8080'], '', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same('', $devPanel->handle(new Request('HEAD', '/_lyn/admin/login', [], ['host' => '127.0.0.1:8080'], '', [], '127.0.0.1'), '127.0.0.1')->body);

        // 3. /api/login missing header (403), cross-origin (403), IPv6 Host normalization, wrong methods (405), empty credentials (422), no backend (400)
        Assert::same(403, $devPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], ['host' => '127.0.0.1:8080'], '{}', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(403, $devPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], [
            'host' => '127.0.0.1:8080',
            AdminPanel::HEADER => '1',
            'origin' => 'https://evil.example',
        ], '{}', [], '127.0.0.1'), '127.0.0.1')->status);
        // Same-origin HTTPS default port + IPv6 bracketed host
        Assert::same(422, $devPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], [
            'host' => '[::1]:8080',
            AdminPanel::HEADER => '1',
            'origin' => 'http://[::1]:8080',
        ], '{}', [], '::1'), '::1')->status);
        Assert::same(422, $devPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], [
            'host' => '127.0.0.1',
            AdminPanel::HEADER => '1',
            'origin' => 'http://127.0.0.1',
        ], '{}', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(403, $devPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], [
            'host' => '127.0.0.1',
            AdminPanel::HEADER => '1',
            'origin' => 'not-a-url',
        ], '{}', [], '127.0.0.1'), '127.0.0.1')->status);

        // Method checks on login / logout / dev-login
        Assert::same(405, $devPanel->handle(new Request('GET', '/_lyn/admin/api/login', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(405, $devPanel->handle(new Request('GET', '/_lyn/admin/api/logout', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(405, $devPanel->handle(new Request('GET', '/_lyn/admin/api/dev-login', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1')->status);
        Assert::same(422, $devPanel->handle(new Request('POST', '/_lyn/admin/api/dev-login', [], $hdr, '{}', [], '127.0.0.1'), '127.0.0.1')->status);

        // No auth backend -> 400
        $rNoBack = $devPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], $hdr, json_encode(['email' => 'a@b.c', 'password' => 'pw']) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(400, $rNoBack->status);

        // Rate limit 429 on /api/login
        $bucket = 'lyn_admin_login:127.0.0.1';
        for ($i = 0; $i < 10; $i++) {
            RateLimiter::hit($bucket, 60);
        }
        $r429 = $devPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], $hdr, json_encode(['email' => 'a@b.c', 'password' => 'pw']) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(429, $r429->status);
        RateLimiter::clear($bucket);

        // Guard returning false on API -> JSON 403
        $guardPanel = new AdminPanel($proj, prefix: '/_lyn/admin', guard: static fn () => false, allowLoopbackDev: false);
        $rGuardApi = $guardPanel->handle(new Request('GET', '/_lyn/admin/api/schema', [], $hdr, '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(403, $rGuardApi->status);

        // requireLogin=true, builtInLogin=false -> 302 redirect on page request; allowLoopbackDev=false + requireLogin=false -> 403
        $redirPanel = new AdminPanel($proj, prefix: '/_lyn/admin', requireLogin: true, builtInLogin: false, allowLoopbackDev: false);
        Assert::same(302, $redirPanel->handle(new Request('GET', '/_lyn/admin', [], ['host' => '127.0.0.1:8080'], '', [], '127.0.0.1'), '127.0.0.1')->status);
        $closedPanel = new AdminPanel($proj, prefix: '/_lyn/admin', requireLogin: false, allowLoopbackDev: false);
        Assert::same(403, $closedPanel->handle(new Request('GET', '/_lyn/admin', [], ['host' => '127.0.0.1:8080'], '', [], '127.0.0.1'), '127.0.0.1')->status);

        // Allowed hosts via env var + IPv6 hostName
        putenv(AdminPanel::HOSTS_ENV . '=admin.internal, [::1]:8080');
        $hostPanel = new AdminPanel($proj, prefix: '/_lyn/admin', allowLoopbackDev: true);
        Assert::same(200, $hostPanel->handle(new Request('GET', '/_lyn/admin/login', [], ['host' => 'admin.internal'], '', [], '127.0.0.1'), '127.0.0.1')->status);
        putenv(AdminPanel::HOSTS_ENV);

        // Custom authenticate returning user array + lacking required ability -> 403
        Auth::defineGate('super-admin', static fn (mixed $u): bool => is_array($u) && ($u['role'] ?? '') === 'super');
        $authCbPanel = new AdminPanel(
            $proj,
            prefix: '/_lyn/admin',
            ability: 'super-admin',
            authenticate: static fn (string $id, string $pw): mixed => $pw === 'ok' ? ['id' => 7, 'email' => $id, 'name' => 'Regular', 'role' => 'user'] : false,
            allowLoopbackDev: false,
        );
        $rNoAbility = $authCbPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], $hdr, json_encode(['email' => 'u@t.io', 'password' => 'ok']) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(403, $rNoAbility->status);

        // ENV password hash login
        putenv('LYN_ADMIN_EMAIL=root@adm.test');
        putenv('LYN_ADMIN_PASSWORD_HASH=' . password_hash('Secret#123', PASSWORD_DEFAULT));
        Env::reset();
        $envPanel = new AdminPanel($proj, prefix: '/_lyn/admin', allowLoopbackDev: false);
        $rEnvOk = $envPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], $hdr, json_encode(['email' => 'root@adm.test', 'password' => 'Secret#123']) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $rEnvOk->status);
        putenv('LYN_ADMIN_EMAIL');
        putenv('LYN_ADMIN_PASSWORD_HASH');
        Env::reset();

        // DB users table: mixed-case email, username login, unknown user (dummyHash timing), and APP_ENV=production blocking dev-login
        Db::connect('sqlite::memory:');
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('username')->unique();
            $t->string('password');
            $t->string('role')->default('admin');
        });
        Db::table('users')->insert([
            'name' => 'Case Admin',
            'email' => 'MixedCase@Example.Test',
            'username' => 'bossman',
            'password' => Auth::hash('pass1234'),
            'role' => 'admin',
        ]);
        // Also test normalizeUser with an object
        $normRef = new \ReflectionMethod(AdminPanel::class, 'normalizeUser');
        $objNorm = $normRef->invoke($devPanel, (object) ['id' => 3, 'name' => 'Obj', 'email' => 'o@e.t', 'role' => 'admin']);
        Assert::same('Obj', $objNorm['name']);

        Session::reset();
        $rMixed = $devPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], $hdr, json_encode(['email' => 'MixedCase@Example.Test', 'password' => 'pass1234']) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $rMixed->status);

        Session::reset();
        $rUser = $devPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], $hdr, json_encode(['username' => 'bossman', 'password' => 'pass1234']) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(200, $rUser->status);

        Session::reset();
        $rUnknown = $devPanel->handle(new Request('POST', '/_lyn/admin/api/login', [], $hdr, json_encode(['email' => 'nobody@example.test', 'password' => 'wrong']) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(401, $rUnknown->status);

        // APP_ENV=production disables dev-login quick picker
        putenv('APP_ENV=production');
        Env::reset();
        $rProdDev = $devPanel->handle(new Request('POST', '/_lyn/admin/api/dev-login', [], $hdr, json_encode(['id' => '1']) ?: '', [], '127.0.0.1'), '127.0.0.1');
        Assert::same(403, $rProdDev->status);
        putenv('APP_ENV');
        Env::reset();
    }

    private function makeAdminProject(): Project
    {
        $ns = 'AdmCov' . (++self::$nsSeq);
        $dir = sys_get_temp_dir() . '/lyn_admcov_' . bin2hex(random_bytes(5));
        mkdir("{$dir}/ui/Billing", 0775, true);
        mkdir("{$dir}/ui/Pages", 0775, true);
        $this->dirs[] = $dir;

        file_put_contents("{$dir}/lyn.json", json_encode(['sources' => ['ui' => "{$ns}\\Ui"]]));
        file_put_contents("{$dir}/ui/Pages/Index.lyn", <<<PHP
            <?php
            namespace {$ns}\\Ui\\Pages;
            use function {$ns}\\Ui\\Billing\\admin_rpc_action;
            function Index(): mixed { \$x = state(0); return <button onClick={() => admin_rpc_action(\$x)}>Home</button>; }
            PHP);
        file_put_contents("{$dir}/ui/Billing/AdminEndpoints.lyn", <<<PHP
            <?php
            namespace {$ns}\\Ui\\Billing;

            use Lyn\\Auth;
            use Lyn\\Http\\UploadedFile;
            use Lyn\\Permission;
            use Lyn\\Route;

            #[Auth('admin.ops')]
            function admin_rpc_action(\$untyped = null): array { return ['v' => \$untyped]; }

            function plain_helper_not_admin(): int { return 1; }

            /**
             * @internal only tag doc
             */
            #[Route('/api/admin/import-csv', method: 'POST')]
            #[Auth('admin.import')]
            function import_csv(UploadedFile \$file): array { return ['ok' => true]; }

            #[Route('/api/admin/audit-logs', method: 'GET')]
            #[Permission('audit.read', label: 'Read Audit Logs', group: 'Audit', description: 'View logs')]
            function audit_logs(): array { return []; }

            #[Route('/api/admin/revenue-chart', method: 'GET')]
            function revenue_chart(): array { return []; }

            #[Route('/api/admin/system-health/{node}', method: 'GET')]
            function system_health(string \$node): array { return ['node' => \$node]; }

            #[Route('/api/admin/list-invoices', method: 'GET')]
            function list_invoices(): array { return []; }

            #[Route('/api/admin/purge-cache', method: 'DELETE')]
            function purge_cache(): array { return ['purged' => true]; }

            #[Route('/api/admin/create-coupon', method: 'POST')]
            function create_coupon(string \$code): array { return ['code' => \$code]; }
            PHP);

        return Project::fromConfigFile("{$dir}/lyn.json");
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

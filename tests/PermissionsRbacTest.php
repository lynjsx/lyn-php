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
use Lyn\Http\App;
use Lyn\Permissions;
use Lyn\Project;
use Lyn\Runtime\BrowserFunctions;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\ServerRegistry;

final class PermissionsRbacTest
{
    public static function run(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_rbac_test_' . bin2hex(random_bytes(4));
        $uiDir = $dir . '/ui';
        $pagesDir = $uiDir . '/Pages';
        $compDir = $uiDir . '/Components';
        $apiDir = $uiDir . '/Api';
        $cacheDir = $dir . '/.lyn-cache';
        mkdir($pagesDir, 0777, true);
        mkdir($compDir, 0777, true);
        mkdir($apiDir, 0777, true);

        try {
            Db::reset();
            Env::reset();
            Auth::reset();
            Admin::reset();
            Permissions::reset();
            Session::reset();
            RateLimiter::reset();
            ServerRegistry::reset();
            ComponentRegistry::reset();

            // 1. Setup SQLite DB with users + RBAC tables
            Db::connect('sqlite::memory:');
            Schema::create('users', static function (Table $t): void {
                $t->id();
                $t->string('name');
                $t->string('email')->unique();
                $t->string('password');
                $t->string('role')->default('member');
            });
            $aliceId = (int) Db::table('users')->insertGetId([
                'name' => 'Alice Admin',
                'email' => 'alice@example.com',
                'password' => Auth::hash('secret'),
                'role' => 'admin',
            ]);
            $bobId = (int) Db::table('users')->insertGetId([
                'name' => 'Bob Engineer',
                'email' => 'bob@example.com',
                'password' => Auth::hash('secret'),
                'role' => 'member',
            ]);
            $carolId = (int) Db::table('users')->insertGetId([
                'name' => 'Carol Viewer',
                'email' => 'carol@example.com',
                'password' => Auth::hash('secret'),
                'role' => 'viewer',
            ]);

            Permissions::ensureTables();

            // 2. Wildcard & OR matching unit checks
            Assert::true(Permissions::matches('*', 'anything.here'), 'Global wildcard matches');
            Assert::true(Permissions::matches('tasks.*', 'tasks.delete'), 'Dot prefix wildcard matches');
            Assert::true(!Permissions::matches('tasks.*', 'users.delete'), 'Dot prefix wildcard rejects other prefix');
            Assert::true(Permissions::matches('billing:*', 'billing:export'), 'Colon prefix wildcard matches');

            Permissions::grant(['tasks.edit', 'billing.*']);
            Assert::true(is_allowed('tasks.edit'), 'is_allowed() matches granted key');
            Assert::true(isAllowed('tasks.edit'), 'isAllowed() camelCase matches granted key');
            Assert::true(isAllowed('tasks.delete|tasks.edit'), 'OR permission list matches when any key is held');
            Assert::true(is_allowed('billing.invoices'), 'Prefix wildcard granted via is_allowed()');
            Assert::true(!isAllowed('users.delete'), 'Ungranted key returns false');
            Permissions::grant(null);

            // 3. Create Roles + User Groups + Assignments in DB
            $adminRole = Permissions::createRole('Administrator', 'admin', 'Full wildcard access', ['*']);
            $triageRole = Permissions::createRole('Task Triage', 'task_triage', 'Manage and delete tasks', ['tasks.create', 'tasks.delete', 'board.manage']);
            $billingRole = Permissions::createRole('Billing Auditor', 'billing_auditor', 'View billing & export', ['billing.view', 'tasks.export', 'ops.purge']);
            $viewerRole = Permissions::createRole('Viewer', 'viewer', 'Read-only', ['analytics.view']);

            $triageGroup = Permissions::createUserGroup('Triage Squad', 'triage_squad', 'Handles bugs and board config', [(int) $triageRole['id']], [$bobId]);
            $financeGroup = Permissions::createUserGroup('Finance Ops', 'finance_ops', 'Audits billing & exports', [(int) $billingRole['id']], [$bobId]);
            $viewGroup = Permissions::createUserGroup('Guests', 'guests', 'Read only', [(int) $viewerRole['id']], [$carolId]);

            // Verify effective permission union across multiple groups for Bob
            $bob = Db::table('users')->where('id', $bobId)->first();
            $carol = Db::table('users')->where('id', $carolId)->first();
            $alice = Db::table('users')->where('id', $aliceId)->first();

            Assert::true(Permissions::allowed('tasks.delete', $bob), 'Bob inherits tasks.delete from Triage Squad role');
            Assert::true(Permissions::allowed('billing.view', $bob), 'Bob inherits billing.view from Finance Ops role');
            Assert::true(!Permissions::allowed('analytics.view', $bob), 'Bob does not have analytics.view');
            Assert::true(Permissions::allowed('analytics.view', $carol), 'Carol inherits analytics.view from Guests group');
            Assert::true(!Permissions::allowed('tasks.delete', $carol), 'Carol denied tasks.delete');
            Assert::true(Permissions::allowed('anything.at.all', $alice), 'Alice matches admin role slug wildcard *');

            // Verify Auth::can() falls back to Permission Objects seamlessly
            $currentUser = $bob;
            Auth::configure(currentUserResolver: static function () use (&$currentUser): ?array {
                return $currentUser;
            });
            Assert::true(Auth::can('tasks.delete'), 'Auth::can() delegates to Permissions::allowed()');
            Assert::true(!Auth::can('analytics.view'), 'Auth::can() returns false when permission missing');

            // Verify inspectUser()
            $inspected = Permissions::inspectUser($bobId);
            Assert::same(2, count($inspected['groups']), 'Bob belongs to 2 user groups');
            Assert::same(2, count($inspected['roles']), 'Bob has 2 effective roles via groups');
            Assert::true(in_array('tasks.delete', $inspected['permissions'], true), 'Inspected permissions include tasks.delete');
            Assert::true(in_array('billing.view', $inspected['permissions'], true), 'Inspected permissions include billing.view');

            // 4. Write real .lyn components & endpoint using ALL 4 developer permission syntax forms!
            file_put_contents($compDir . '/SecretWidget.lyn', <<<'LYN'
<?php
declare(strict_types=1);
namespace RbacApp\Ui\Components;

use Lyn\Permission;

#[Permission('billing.view', label: 'View Billing Summary', group: 'Billing', fallback: '<p class="denied">Billing locked</p>')]
function BillingBox(): mixed
{
    return <section class="billing-box">Invoice #1042</section>;
}

function AnalyticsChip(): mixed
{
    return <span class="analytics-chip">Analytics Ready</span>;
}
LYN);

            file_put_contents($pagesDir . '/Index.lyn', <<<'LYN'
<?php
declare(strict_types=1);
namespace RbacApp\Ui\Pages;

use function RbacApp\Ui\Components\AnalyticsChip;
use function RbacApp\Ui\Components\BillingBox;

function Index(): mixed
{
    // Top component body check via isAllowed()
    $canBoard = isAllowed('board.manage');
    $open = state(false);

    return (
        <main>
            <div permission="tasks.delete" class="delete-wrap">Delete Permitted</div>
            <AnalyticsChip permission="analytics.view" />
            <BillingBox />
            {$canBoard ? <span class="board-mgr">Board Manager</span> : null}
            {is_allowed('tasks.export') ? <span class="export-ok">Export Allowed</span> : <span class="export-no">No Export</span>}
            <button onClick={() => $open = !$open}>Toggle</button>
            {$open ? <div permission="tasks.create" class="reactive-perm">Reactive Create</div> : null}
        </main>
    );
}
LYN);

            file_put_contents($apiDir . '/Ops.lyn', <<<'LYN'
<?php
declare(strict_types=1);
namespace RbacApp\Ui\Api;

use Lyn\Permission;
use Lyn\Route;

#[Permission('ops.purge', label: 'Purge Old Records', group: 'Operations')]
#[Route('/api/ops/purge', method: 'POST')]
function purge_old(): array
{
    return ['purged' => true];
}
LYN);

            Permissions::define('reports.schedule', 'Schedule Reports', 'Reports', 'Create recurring PDF schedules');

            $project = new Project([$uiDir => 'RbacApp\\Ui'], $cacheDir, $dir);
            $problems = $project->check();
            Assert::same([], $problems, 'RBAC .lyn project compiles with zero problems');

            $app = (new App($project))->hot();

            // 5. Verify SSR rendering for Bob (has tasks.delete, board.manage, billing.view, tasks.export, ops.purge; NOT analytics.view)
            $currentUser = $bob;
            Auth::clearCache();
            $bobHtml = $app->handle('GET', '/')->body;
            Assert::contains('Delete Permitted', $bobHtml, 'Bob sees <div permission="tasks.delete">');
            Assert::true(!str_contains($bobHtml, 'permission="tasks.delete"'), 'permission attribute never leaks to HTML');
            Assert::contains('Invoice #1042', $bobHtml, 'Bob sees #[Permission("billing.view")] component');
            Assert::contains('Board Manager', $bobHtml, 'Bob sees top-body isAllowed("board.manage") branch');
            Assert::contains('Export Allowed', $bobHtml, 'Bob sees JSX-flow is_allowed("tasks.export") branch');
            Assert::true(!str_contains($bobHtml, 'Analytics Ready'), 'Bob does NOT see <AnalyticsChip permission="analytics.view" />');
            Assert::contains('name="lyn-permissions"', $bobHtml, 'Page injects <meta name="lyn-permissions"> for browser JS');
            Assert::contains('__pe.php.is_allowed', $bobHtml, 'Compiled client JS emits __pe.php.is_allowed for reactive permission block');

            // Verify SSR rendering for Carol (only has analytics.view)
            $currentUser = $carol;
            Auth::clearCache();
            $carolHtml = $app->handle('GET', '/')->body;
            Assert::true(!str_contains($carolHtml, 'Delete Permitted'), 'Carol does NOT see <div permission="tasks.delete">');
            Assert::contains('Analytics Ready', $carolHtml, 'Carol sees <AnalyticsChip permission="analytics.view" />');
            Assert::contains('Billing locked', $carolHtml, 'Carol sees #[Permission] fallback markup');
            Assert::true(!str_contains($carolHtml, 'Invoice #1042'), 'Carol does NOT see BillingBox body');
            Assert::true(!str_contains($carolHtml, 'Board Manager'), 'Carol does NOT see board.manage branch');
            Assert::contains('No Export', $carolHtml, 'Carol sees false branch of is_allowed("tasks.export")');

            // 6. Verify #[Permission] HTTP endpoint enforcement (401 guest, 403 Carol, 200 Bob)
            $jsonHdr = ['content-type' => 'application/json'];
            $currentUser = null;
            Auth::clearCache();
            Assert::same(401, $app->handle('POST', '/api/ops/purge', $jsonHdr, '{}')->status, 'Guest gets 401 on #[Permission] endpoint');

            $currentUser = $carol;
            Auth::clearCache();
            Assert::same(403, $app->handle('POST', '/api/ops/purge', $jsonHdr, '{}')->status, 'Carol gets 403 on #[Permission("ops.purge")] endpoint');

            $currentUser = $bob;
            Auth::clearCache();
            $purgeRes = $app->handle('POST', '/api/ops/purge', $jsonHdr, '{}');
            Assert::same(200, $purgeRes->status, 'Bob gets 200 on #[Permission("ops.purge")] endpoint');
            Assert::same(['purged' => true], json_decode($purgeRes->body, true), 'Purge endpoint returned expected JSON');

            // 7. Verify Browser JS is_allowed() from compiled runtime/dist/php.json via node
            $jsCode = BrowserFunctions::for('__pe.php.is_allowed("x")');
            Assert::contains('is_allowed(', $jsCode, 'Tree-shaken BrowserFunctions includes is_allowed');
            $nodeTest = "const global = globalThis; global.__lyn_permissions = ['tasks.*', 'billing.view'];\n"
                . "const __pe = { php: { extend(fn) { Object.assign(this, fn({ php: this, global })); } } };\n"
                . $jsCode . "\n"
                . "const res = [__pe.php.is_allowed('tasks.delete'), __pe.php.is_allowed('billing.view'), __pe.php.is_allowed('users.delete'), __pe.php.is_allowed('users.delete|billing.view')];\n"
                . "console.log(JSON.stringify(res));\n";
            $tmpJs = sys_get_temp_dir() . '/lyn_perm_js_' . bin2hex(random_bytes(3)) . '.js';
            file_put_contents($tmpJs, $nodeTest);
            $nodeOut = [];
            exec('node ' . escapeshellarg($tmpJs) . ' 2>&1', $nodeOut, $nodeCode);
            @unlink($tmpJs);
            Assert::same(0, $nodeCode, 'Browser JS is_allowed() runs cleanly in Node');
            Assert::same('[true,true,false,true]', trim(implode("\n", $nodeOut)), 'Browser JS is_allowed() handles wildcards and OR lists');

            // 8. Verify Static Discovery across all 4 syntax forms + Permissions::define()
            $discovered = Permissions::discoverInProject($project);
            $byKey = [];
            foreach ($discovered as $p) {
                $byKey[$p['key']] = $p;
            }
            Assert::true(isset($byKey['tasks.delete']), 'Discovered JSX element <div permission="tasks.delete">');
            Assert::true(isset($byKey['tasks.create']), 'Discovered reactive JSX <div permission="tasks.create">');
            Assert::true(isset($byKey['analytics.view']), 'Discovered JSX component <AnalyticsChip permission="analytics.view" />');
            Assert::true(isset($byKey['billing.view']), 'Discovered #[Permission("billing.view")] on component');
            Assert::same('View Billing Summary', $byKey['billing.view']['label'], 'Explicit #[Permission] label preserved');
            Assert::true(isset($byKey['board.manage']), 'Discovered top-body isAllowed("board.manage")');
            Assert::true(isset($byKey['tasks.export']), 'Discovered JSX-flow is_allowed("tasks.export")');
            Assert::true(isset($byKey['ops.purge']), 'Discovered #[Permission("ops.purge")] on endpoint');
            Assert::true(isset($byKey['reports.schedule']), 'Discovered Permissions::define("reports.schedule")');

            // 9. Verify `/_lyn/admin/api/rbac*` CRUD & Security
            Assert::same(401, $app->handle('GET', AdminPanel::PREFIX . '/api/rbac', ['x-lyn-admin' => '1'])->status, 'Unauthenticated RBAC API returns 401');
            $loginRes = $app->handle('POST', AdminPanel::PREFIX . '/api/login', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['email' => 'alice@example.com', 'password' => 'secret']));
            Assert::same(200, $loginRes->status, 'Admin login succeeds for Alice');
            Assert::same(403, $app->handle('GET', AdminPanel::PREFIX . '/api/rbac')->status, 'RBAC API rejects missing X-Lyn-Admin header');

            $rbacStateRes = $app->handle('GET', AdminPanel::PREFIX . '/api/rbac', ['x-lyn-admin' => '1']);
            Assert::same(200, $rbacStateRes->status, 'GET /_lyn/admin/api/rbac returns 200');
            $rbacState = json_decode($rbacStateRes->body, true);
            Assert::true($rbacState['ok'] === true && $rbacState['dbAvailable'] === true, 'RBAC state reports dbAvailable=true');
            Assert::true(count($rbacState['permissions']) >= 8, 'RBAC state includes all discovered permission objects');
            Assert::same(4, count($rbacState['roles']), 'RBAC state lists all 4 roles');
            Assert::same(3, count($rbacState['groups']), 'RBAC state lists all 3 user groups');

            // Create custom permission object via API
            $permRes = $app->handle('POST', AdminPanel::PREFIX . '/api/rbac/permissions', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['key' => 'audit.download', 'label' => 'Download Audit Logs', 'category' => 'Audit']));
            Assert::same(200, $permRes->status, 'POST /api/rbac/permissions creates custom permission object');

            // Create new role with granular permissions via API
            $roleRes = $app->handle('POST', AdminPanel::PREFIX . '/api/rbac/roles', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode([
                'name' => 'Compliance Auditor',
                'description' => 'Read-only audit access',
                'permissions' => ['audit.download', 'tasks.export'],
            ]));
            Assert::same(200, $roleRes->status, 'POST /api/rbac/roles creates new role');
            $newRole = json_decode($roleRes->body, true)['role'];
            Assert::same('compliance_auditor', $newRole['slug'], 'Role slug generated cleanly');
            Assert::same(2, $newRole['permissionCount'], 'Role saved 2 granular permissions');

            // Create new user group assigned that role + Carol via API
            $grpRes = $app->handle('POST', AdminPanel::PREFIX . '/api/rbac/groups', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode([
                'name' => 'External Auditors',
                'roleIds' => [(int) $newRole['id']],
                'memberIds' => [(string) $carolId],
            ]));
            Assert::same(200, $grpRes->status, 'POST /api/rbac/groups creates user group with role & member');
            $newGroup = json_decode($grpRes->body, true)['group'];

            // Verify Carol NOW immediately holds audit.download & tasks.export via External Auditors group!
            $inspRes = $app->handle('GET', AdminPanel::PREFIX . '/api/rbac/inspect?userId=' . $carolId . '&check=audit.download', ['x-lyn-admin' => '1']);
            Assert::same(200, $inspRes->status, 'GET /api/rbac/inspect returns 200');
            $inspData = json_decode($inspRes->body, true);
            Assert::true($inspData['check']['allowed'] === true, 'Carol now holds audit.download via new role assigned to user group');

            $currentUser = $carol;
            Auth::clearCache();
            $carolHtmlAfter = $app->handle('GET', '/')->body;
            Assert::contains('Export Allowed', $carolHtmlAfter, 'Live page immediately reflects newly assigned group role permission');

            // Clean up created group, role, custom perm via DELETE endpoints
            $currentUser = $alice;
            Auth::clearCache();
            Assert::same(200, $app->handle('DELETE', AdminPanel::PREFIX . '/api/rbac/groups', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['id' => (int) $newGroup['id']]))->status, 'DELETE /api/rbac/groups succeeds');
            Assert::same(200, $app->handle('DELETE', AdminPanel::PREFIX . '/api/rbac/roles', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['id' => (int) $newRole['id']]))->status, 'DELETE /api/rbac/roles succeeds');
            Assert::same(200, $app->handle('DELETE', AdminPanel::PREFIX . '/api/rbac/permissions', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['key' => 'audit.download']))->status, 'DELETE /api/rbac/permissions succeeds');

            // Verify Admin HTML contains Access Control UI & RBAC Docs guide
            $adminHtml = $app->handle('GET', AdminPanel::PREFIX)->body;
            Assert::contains('data-tab="rbac"', $adminHtml, 'Access Control tab present in topbar');
            Assert::contains('function renderRbacView(', $adminHtml, 'Access Control UI renderer present');
            $docs = json_decode($app->handle('GET', AdminPanel::PREFIX . '/api/docs', ['x-lyn-admin' => '1'])->body, true);
            Assert::contains('Permissions & RBAC', implode(' ', array_column($docs['sections'] ?? [], 'label')), 'Permissions & RBAC docs guide present');
        } finally {
            Db::reset();
            Env::reset();
            Auth::reset();
            Admin::reset();
            Permissions::reset();
            Session::reset();
            RateLimiter::reset();
            ServerRegistry::reset();
            ComponentRegistry::reset();
            self::rmTree($dir);
        }
    }

    private static function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . '/' . $item;
            is_dir($p) ? self::rmTree($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}

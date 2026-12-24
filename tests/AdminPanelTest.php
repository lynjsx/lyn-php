<?php

declare(strict_types=1);

namespace Lyn\Tests;

use InvalidArgumentException;
use LogicException;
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
use Lyn\Http\Request;
use Lyn\Http\UploadedFile;
use Lyn\Project;
use Lyn\Runtime\ServerRegistry;

final class AdminPanelTest
{
    public function run(): void
    {
        Db::reset();
        Env::reset();
        Auth::reset();
        Admin::reset();
        Session::reset();
        Session::useMemory(true);
        RateLimiter::reset();
        ServerRegistry::reset();

        // 1. #[Admin] attribute validation
        $threw = false;
        try {
            new Admin(group: 'Users', type: 'invalid_type');
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        Assert::true($threw, 'Invalid #[Admin] type throws InvalidArgumentException');

        $dir = sys_get_temp_dir() . '/lyn_admin_test_' . bin2hex(random_bytes(4));
        mkdir($dir . '/ui/Pages', 0777, true);
        mkdir($dir . '/ui/Api', 0777, true);

        try {
            file_put_contents($dir . '/lyn.json', json_encode([
                'sources' => ['ui' => 'AdminApp\\Ui'],
                'cache' => '.lyn-cache',
                'navigation' => 'spa',
            ]));

            file_put_contents($dir . '/ui/Pages/Index.lyn', <<<'LYN'
<?php
declare(strict_types=1);
namespace AdminApp\Ui\Pages;

use function AdminApp\Ui\Api\admin_reset_counter;
use function AdminApp\Ui\Api\public_ping;

function Index() {
    $n = state(0);
    return (
        <div>
            <h1>Admin Demo</h1>
            <button onClick={() => $n = admin_reset_counter(5)}>Reset</button>
            <button onClick={() => public_ping()}>Ping</button>
        </div>
    );
}
LYN);

            file_put_contents($dir . '/ui/Api/AdminApi.lyn', <<<'LYN'
<?php
declare(strict_types=1);
namespace AdminApp\Ui\Api;

use Lyn\Admin;
use Lyn\Auth;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Http\UploadedFile;
use Lyn\Route;

/** Fetch workspace KPI counters. */
#[Admin(group: 'Overview', type: Admin::STATS, title: 'System KPIs', order: 1, groupOrder: 1)]
#[Route('/api/kpis')]
function kpis(): array
{
    return ['users' => 12, 'active' => 9, 'healthy' => true];
}

#[Admin(
    group: 'Users',
    type: Admin::TABLE,
    title: 'All Users',
    order: 1,
    groupOrder: 2,
    columns: ['id', 'name', 'role'],
    fields: ['role' => ['type' => 'select', 'options' => ['admin', 'member']]],
)]
#[Route('/api/users')]
function list_users(string $role = ''): array
{
    $all = [
        ['id' => 1, 'name' => 'Alice', 'role' => 'admin'],
        ['id' => 2, 'name' => 'Bob', 'role' => 'member'],
    ];
    return $role === '' ? $all : array_values(array_filter($all, static fn (array $u): bool => $u['role'] === $role));
}

// Convention auto-discovered endpoint (no #[Admin] attribute, matches /api/admin/*)
#[Route('/api/admin/reports/summary')]
function reports_summary(): array
{
    return ['totalReports' => 4];
}

// Explicitly hidden from /_lyn/admin despite /api/admin/* path
#[Admin(hidden: true)]
#[Route('/api/admin/internal-secret')]
function internal_secret(): array
{
    return ['secret' => true];
}

// Public non-admin RPC (should NOT be discovered unless includeAll: true)
function public_ping(): string
{
    return 'pong';
}

// Public RPC annotated with #[Admin]
#[Admin(group: 'Maintenance', type: Admin::ACTION, title: 'Reset Counter', confirm: 'Reset now?', danger: true)]
function admin_reset_counter(int $seed = 0): array
{
    return ['resetTo' => $seed];
}

// Admin-only .lyn function (NOT called by any JSX handler, NOT a #[Route] -> transport: admin_rpc)
#[Admin(
    group: 'Users',
    type: Admin::FORM,
    title: 'Create User',
    order: 2,
    ability: 'super_admin',
    fields: ['role' => ['type' => 'select', 'options' => ['admin', 'member']]],
)]
function create_user_admin(string $name, string $email, string $role = 'member', ?Request $req = null): array
{
    $clean = validate(
        ['name' => trim($name), 'email' => trim($email)],
        ['name' => 'required|min:2', 'email' => 'required|email'],
    );
    return ['created' => $clean['name'], 'email' => $clean['email'], 'role' => $role, 'hadReq' => $req !== null];
}

// CSV Import endpoint with UploadedFile + bool dryRun
#[Admin(group: 'Users', type: Admin::IMPORT, title: 'Import Users CSV', icon: 'upload', order: 3, columns: ['name', 'email', 'role'])]
#[Route('/api/admin/import', method: 'POST')]
function import_csv(UploadedFile $file, bool $dryRun = true): Response
{
    $lines = array_values(array_filter(array_map('trim', explode("\n", trim($file->contents())))));
    return Response::json(['name' => $file->name, 'dryRun' => $dryRun, 'imported' => max(0, count($lines) - 1)]);
}
LYN);

            Admin::group('Users', icon: 'users', order: 2, description: 'Manage user accounts');
            Admin::register(
                id: 'flush_cache_demo',
                handler: static fn (string $prefix = 'all'): array => ['flushed' => $prefix],
                group: 'Maintenance',
                type: Admin::ACTION,
                title: 'Flush Cache',
                danger: true,
            );

            $project = Project::fromConfigFile($dir . '/lyn.json');
            Assert::same([], $project->check(), 'admin test project compiles with 0 problems');

            // 2. Disabled by default when neither hot() nor admin() is called
            $plainApp = new App($project);
            Assert::same(404, $plainApp->handle('GET', AdminPanel::PREFIX)->status, 'Admin disabled by default');

            // 3. Enabled in dev via hot() (no DB / no env password yet -> direct loopback access)
            $devApp = (new App($project))->hot();
            $page = $devApp->handle('GET', AdminPanel::PREFIX);
            Assert::same(200, $page->status, 'Admin HTML served in dev');
            Assert::contains('Lyn Admin', $page->body, 'Admin title present');
            Assert::contains('class="lyn-mark"', $page->body, 'Unified Studio lyn mark present');
            Assert::contains('id="toggle-theme"', $page->body, 'Theme toggle present');
            Assert::contains('id="toggle-sidebar"', $page->body, 'Sidebar toggle present');
            Assert::contains('lyn_studio_theme', $page->body, 'Shared Studio theme storage key');
            Assert::contains('X-Lyn-Admin', $page->body, 'Admin CSRF header present');
            Assert::contains('const jsArg =', $page->body, 'Backslash-safe jsArg escaper present');
            Assert::contains('<svg class="ico"', $page->body, 'SVG icons rendered');
            Assert::contains('id="btn-docs"', $page->body, 'Built-in Docs topbar pill present');
            Assert::contains('id="tb-section-menu"', $page->body, 'Admin has a Sections menu for a narrow bar');
            Assert::contains('id="tb-more-menu"', $page->body, 'Admin groups the less used actions in a menu');
            Assert::contains('data-tab="docs"', $page->body, 'Built-in Docs main top-nav tab present');
            Assert::contains('function renderDocs(', $page->body, 'Built-in interactive Docs renderer present');
            Assert::contains('function renderSidebar(', $page->body, 'Unified fixed-Docs sidebar renderer present');
            Assert::contains('class="side-docs-head"', $page->body, 'Fixed Documentation sidebar label present');
            Assert::contains('class="side-docs-list"', $page->body, 'Docs sub-tabs docked below Documentation label');
            Assert::contains('function renderGroupDocsCard(', $page->body, 'Contextual per-tab Group Docs renderer present');
            Assert::contains('id="btn-tab-docs"', $page->body, 'Tab Docs toggle present on every group tab');
            // The Docs tab's sections come from the API (in the port's language); the page is the shared file
            $docsResp = $devApp->handle('GET', AdminPanel::PREFIX . '/api/docs', ['x-lyn-admin' => '1']);
            Assert::same(200, $docsResp->status, 'Docs API answers');
            $docsHtml = implode("\n", array_column(json_decode($docsResp->body, true)['sections'] ?? [], 'html'));
            Assert::same(405, $devApp->handle('POST', AdminPanel::PREFIX . '/api/docs', ['x-lyn-admin' => '1'])->status, 'Docs API is GET only');
            Assert::same(403, $devApp->handle('GET', AdminPanel::PREFIX . '/api/docs')->status, 'Docs API needs X-Lyn-Admin');
            Assert::contains('Live Discovery Inspector', $docsHtml, 'Live Discovery Inspector guide present');
            Assert::contains('Attribute Reference', $docsHtml, 'Full #[Admin] Attribute Reference present');
            Assert::contains('Interactive Built-in SVG Icon Gallery', $docsHtml, 'Interactive SVG icon gallery present');
            Assert::contains('Production-Ready CSV Import Endpoint Recipe', $docsHtml, 'Full CSV Import guide present');
            Assert::contains('Troubleshooting &amp; Common Gotchas', $docsHtml, 'Troubleshooting guide present');
            Assert::contains('id="docs-search"', $page->body, 'Docs topic search present');
            Assert::true(!str_contains($page->body, '☰') && !str_contains($page->body, '☀') && !str_contains($page->body, '⚠'), 'Zero Unicode/emoji UI glyphs');
            Assert::same('DENY', $page->headers['X-Frame-Options'] ?? null, 'X-Frame-Options DENY set');
            Assert::same('no-store', $page->headers['Cache-Control'] ?? null, 'Cache-Control no-store set');

            // 4. Schema API security (requires X-Lyn-Admin: 1 and same-origin)
            Assert::same(403, $devApp->handle('GET', AdminPanel::PREFIX . '/api/schema')->status, 'Schema rejects missing X-Lyn-Admin');
            Assert::same(403, $devApp->handle('GET', AdminPanel::PREFIX . '/api/schema', [
                'x-lyn-admin' => '1',
                'sec-fetch-site' => 'cross-site',
            ])->status, 'Schema rejects cross-site');
            Assert::same(403, $devApp->handle('GET', AdminPanel::PREFIX . '/api/schema', [
                'x-lyn-admin' => '1',
                'host' => 'evil.example',
            ])->status, 'Loopback dev mode rejects untrusted Host');

            // 5. Schema discovery: groups, types (including import), fields, convention, hidden, registered
            $schemaRes = $devApp->handle('GET', AdminPanel::PREFIX . '/api/schema', ['x-lyn-admin' => '1']);
            Assert::same(200, $schemaRes->status, 'Schema API returns 200');
            $schema = json_decode($schemaRes->body, true);
            Assert::true($schema['ok'] === true, 'Schema ok=true');
            Assert::same('/_lyn/studio', $schema['studioUrl'], 'Studio link exposed when hot() enabled');

            $byId = [];
            foreach ($schema['items'] as $it) {
                $byId[$it['id']] = $it;
            }
            Assert::true(isset($byId['endpoint:GET:/api/kpis']), 'Discovered #[Admin] endpoint /api/kpis');
            Assert::same('stats', $byId['endpoint:GET:/api/kpis']['type'], 'KPI type preserved');
            Assert::same('Fetch workspace KPI counters.', $byId['endpoint:GET:/api/kpis']['description'], 'PHPDoc description extracted');
            Assert::true($byId['endpoint:GET:/api/kpis']['autoLoad'], 'stats autoLoad defaults true');

            Assert::true(isset($byId['endpoint:GET:/api/users']), 'Discovered #[Admin] table endpoint');
            Assert::same('select', $byId['endpoint:GET:/api/users']['params'][0]['input'], 'Field override select applied');
            Assert::same(['id', 'name', 'role'], $byId['endpoint:GET:/api/users']['columns'], 'Custom columns preserved');

            Assert::true(isset($byId['endpoint:GET:/api/admin/reports/summary']), 'Auto-discovered /api/admin/* endpoint by convention');
            Assert::same('Reports', $byId['endpoint:GET:/api/admin/reports/summary']['group'], 'Inferred group from path');
            Assert::same('stats', $byId['endpoint:GET:/api/admin/reports/summary']['type'], 'Inferred stats type from summary name');

            Assert::true(!isset($byId['endpoint:GET:/api/admin/internal-secret']), '#[Admin(hidden: true)] excluded');
            Assert::true(!isset($byId['rpc:AdminApp\\Ui\\Api\\public_ping']), 'Non-admin public RPC excluded');

            Assert::true(isset($byId['rpc:AdminApp\\Ui\\Api\\admin_reset_counter']), 'Discovered #[Admin] public RPC');
            Assert::true($byId['rpc:AdminApp\\Ui\\Api\\admin_reset_counter']['danger'], 'Danger flag preserved');
            Assert::same('Reset now?', $byId['rpc:AdminApp\\Ui\\Api\\admin_reset_counter']['confirm'], 'Confirm prompt preserved');

            Assert::true(isset($byId['admin_rpc:AdminApp\\Ui\\Api\\create_user_admin']), 'Discovered admin-only .lyn function');
            $createParams = array_column($byId['admin_rpc:AdminApp\\Ui\\Api\\create_user_admin']['params'], 'name');
            Assert::same(['name', 'email', 'role'], $createParams, 'Request param skipped from UI form params');

            Assert::true(isset($byId['endpoint:POST:/api/admin/import']), 'Discovered CSV import endpoint');
            Assert::same('import', $byId['endpoint:POST:/api/admin/import']['type'], 'Admin::IMPORT type preserved');
            Assert::true($byId['endpoint:POST:/api/admin/import']['hasUpload'], 'UploadedFile detected');
            Assert::same(['name', 'email', 'role'], $byId['endpoint:POST:/api/admin/import']['columns'], 'Import template columns preserved');

            Assert::true(isset($byId['registered:flush_cache_demo']), 'Discovered Admin::register() handler');

            // Group ordering: Overview (1) -> Users (2) -> ...
            $groupNames = array_column($schema['groups'], 'name');
            Assert::same('Overview', $groupNames[0] ?? null, 'Group order 1 first');
            Assert::same('Users', $groupNames[1] ?? null, 'Group order 2 second');
            Assert::same('users', $schema['groups'][1]['icon'] ?? null, 'Admin::group() SVG icon key applied');

            // 6. Test multipart CSV upload with string 'false' coerced to bool $dryRun = false!
            $boundary = '----LynCsvTestBoundary';
            $csvBody = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"dryRun\"\r\n\r\n"
                . "false\r\n"
                . "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"file\"; filename=\"team.csv\"\r\n"
                . "Content-Type: text/csv\r\n\r\n"
                . "name,email,role\nAda,ada@example.com,admin\nGrace,grace@example.com,member\n"
                . "--{$boundary}--\r\n";
            $csvUpload = $devApp->handle('POST', '/api/admin/import', [
                'content-type' => "multipart/form-data; boundary={$boundary}",
            ], $csvBody);
            Assert::same(200, $csvUpload->status, 'Multipart CSV upload with bool form field returns 200');
            $csvData = json_decode($csvUpload->body, true);
            Assert::same('team.csv', $csvData['name'] ?? null, 'Uploaded CSV filename received');
            Assert::same(false, $csvData['dryRun'] ?? null, 'Form string "false" coerced to bool false');
            Assert::same(2, $csvData['imported'] ?? null, 'CSV rows parsed');

            // 7. Security: admin-only function is NOT callable via public /_lyn/rpc
            $publicLeak = $devApp->handle('POST', '/_lyn/rpc', [
                'content-type' => 'application/json',
                'x-lyn-rpc' => '1',
            ], json_encode(['fn' => 'AdminApp\\Ui\\Api\\create_user_admin', 'args' => ['Ada', 'ada@example.com']]));
            Assert::same(404, $publicLeak->status, 'Admin-only function is NOT exposed on public /_lyn/rpc');

            // 8. Invoke via POST /_lyn/admin/api/invoke (method check, validation 422, success, Request injection, registered closure)
            Assert::same(405, $devApp->handle('GET', AdminPanel::PREFIX . '/api/invoke', ['x-lyn-admin' => '1'])->status, 'Invoke rejects GET');
            Assert::same(404, $devApp->handle('POST', AdminPanel::PREFIX . '/api/invoke', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['id' => 'admin_rpc:nonexistent']))->status, 'Invoke rejects unknown id');

            $badVal = $devApp->handle('POST', AdminPanel::PREFIX . '/api/invoke', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode([
                'id' => 'admin_rpc:AdminApp\\Ui\\Api\\create_user_admin',
                'args' => ['name' => 'A', 'email' => 'not-an-email'],
            ]));
            Assert::same(422, $badVal->status, 'ValidationError maps to 422');
            $badValData = json_decode($badVal->body, true);
            Assert::true(isset($badValData['errors']['email']), 'Structured field errors returned');

            $okInvoke = $devApp->handle('POST', AdminPanel::PREFIX . '/api/invoke', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode([
                'id' => 'admin_rpc:AdminApp\\Ui\\Api\\create_user_admin',
                'args' => ['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'role' => 'admin'],
            ]));
            Assert::same(200, $okInvoke->status, 'Admin-only function invokes cleanly');
            $okData = json_decode($okInvoke->body, true);
            Assert::same('Ada Lovelace', $okData['result']['created'] ?? null, 'Result returned');
            Assert::true($okData['result']['hadReq'] === true, 'Request auto-injected into admin function');

            $regInvoke = $devApp->handle('POST', AdminPanel::PREFIX . '/api/invoke', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode([
                'id' => 'registered:flush_cache_demo',
                'args' => ['prefix' => 'sessions'],
            ]));
            Assert::same(200, $regInvoke->status, 'Registered closure invokes cleanly');
            Assert::same('sessions', json_decode($regInvoke->body, true)['result']['flushed'] ?? null, 'Registered closure result returned');

            // 9. Built-in Login, DB Users Table Auth, Localhost Quick Admin Picker, Logout
            Db::connect('sqlite::memory:');
            Schema::create('users', static function (Table $t): void {
                $t->id();
                $t->string('name');
                $t->string('email')->unique();
                $t->string('password');
                $t->string('role');
            });
            $adminId = Db::table('users')->insertGetId([
                'name' => 'Maya Admin',
                'email' => 'maya@example.com',
                'password' => Auth::hash('secret123'),
                'role' => 'admin',
            ]);
            $memberId = Db::table('users')->insertGetId([
                'name' => 'Bob Member',
                'email' => 'bob@example.com',
                'password' => Auth::hash('secret123'),
                'role' => 'member',
            ]);

            $devWithDb = (new App($project))->hot();
            // Unauthenticated -> built-in login screen WITH localhost quick admin picker (ONLY admin role, NOT member!)
            $loginPage = $devWithDb->handle('GET', AdminPanel::PREFIX, ['host' => 'localhost:8080']); // the quick sign-in is for this machine only: AdminDevSignInTest
            Assert::same(200, $loginPage->status, 'Unauthenticated renders built-in login page');
            Assert::contains('id="admin-login-form"', $loginPage->body, 'Built-in login form rendered');
            Assert::contains('maya@example.com', $loginPage->body, 'Localhost quick picker shows admin account');
            Assert::true(!str_contains($loginPage->body, 'bob@example.com'), 'Localhost quick picker excludes non-admin member');
            Assert::same(401, $devWithDb->handle('GET', AdminPanel::PREFIX . '/api/schema', ['x-lyn-admin' => '1'])->status, 'Schema returns 401 before login');

            // Localhost quick picker refuses non-admin account ID
            $pickMember = $devWithDb->handle('POST', AdminPanel::PREFIX . '/api/dev-login', [
                'host' => 'localhost:8080',
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['id' => $memberId]));
            Assert::same(403, $pickMember->status, 'Dev quick login refuses non-admin account');

            // Localhost quick picker signs in admin account cleanly
            $pickAdmin = $devWithDb->handle('POST', AdminPanel::PREFIX . '/api/dev-login', [
                'host' => 'localhost:8080',
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['id' => $adminId]));
            Assert::same(200, $pickAdmin->status, 'Dev quick login succeeds for admin account');
            Assert::same(200, $devWithDb->handle('GET', AdminPanel::PREFIX . '/api/schema', ['x-lyn-admin' => '1'])->status, 'Schema accessible after dev quick login');

            // Logout clears session -> back to 401 on schema
            Assert::same(200, $devWithDb->handle('POST', AdminPanel::PREFIX . '/api/logout', ['x-lyn-admin' => '1'])->status, 'Logout returns 200');
            Assert::same(401, $devWithDb->handle('GET', AdminPanel::PREFIX . '/api/schema', ['x-lyn-admin' => '1'])->status, 'Schema returns 401 after logout');

            // Standard email/password login (wrong password -> 401, right password -> 200)
            Assert::same(401, $devWithDb->handle('POST', AdminPanel::PREFIX . '/api/login', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['email' => 'maya@example.com', 'password' => 'wrong']))->status, 'Wrong password returns 401');

            $okLogin = $devWithDb->handle('POST', AdminPanel::PREFIX . '/api/login', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['email' => 'maya@example.com', 'password' => 'secret123']));
            Assert::same(200, $okLogin->status, 'Valid email/password login returns 200');
            $afterSchema = json_decode($devWithDb->handle('GET', AdminPanel::PREFIX . '/api/schema', ['x-lyn-admin' => '1'])->body, true);
            Assert::true($afterSchema['loggedIn'] === true, 'Schema reports loggedIn=true');
            Assert::same('Maya Admin', $afterSchema['user']['name'] ?? null, 'Schema reports signed-in user');

            $devWithDb->handle('POST', AdminPanel::PREFIX . '/api/logout', ['x-lyn-admin' => '1']);
            Db::reset();

            // 10. Production safety, env credentials, Auth ability, builtInLogin: false redirect, per-item ability filtering
            Env::set('APP_ENV', 'production');
            $prodRefused = false;
            try {
                (new App($project))->admin();
            } catch (LogicException) {
                $prodRefused = true;
            }
            Assert::true($prodRefused, 'Unguarded $app->admin() refused in production');

            // Production with LYN_ADMIN_PASSWORD works and disables localhost quick-picker!
            Env::set('LYN_ADMIN_USER', 'ops@acme.io');
            Env::set('LYN_ADMIN_PASSWORD', 's3cr3t-ops');
            $envAdmin = (new App($project))->admin(title: 'Ops Admin');
            Assert::same(403, $envAdmin->handle('POST', AdminPanel::PREFIX . '/api/dev-login', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['id' => 1]))->status, 'Dev quick picker strictly disabled in production');
            Assert::same(200, $envAdmin->handle('POST', AdminPanel::PREFIX . '/api/login', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['email' => 'ops@acme.io', 'password' => 's3cr3t-ops']))->status, 'Env password login succeeds in production');
            Assert::same(200, $envAdmin->handle('GET', AdminPanel::PREFIX . '/api/schema', ['x-lyn-admin' => '1'])->status, 'Schema accessible after env login');
            $envAdmin->handle('POST', AdminPanel::PREFIX . '/api/logout', ['x-lyn-admin' => '1']);
            Env::reset();
            Env::set('APP_ENV', 'production');

            // Production with Auth ability + per-item ability + builtInLogin: false redirect
            $currentUser = null;
            Auth::configure(
                loginRedirect: '/signin',
                currentUserResolver: static function () use (&$currentUser): ?array {
                    return $currentUser;
                },
            );
            Auth::defineGate('admin', static fn (?array $u): bool => $u !== null && in_array($u['role'] ?? '', ['admin', 'super'], true));
            Auth::defineGate('super_admin', static fn (?array $u): bool => $u !== null && ($u['role'] ?? '') === 'super');

            $prodAdminBuiltIn = (new App($project))->admin(ability: 'admin', title: 'Prod Admin');
            $guestLoginHtml = $prodAdminBuiltIn->handle('GET', AdminPanel::PREFIX);
            Assert::same(200, $guestLoginHtml->status, 'Guest sees built-in login screen by default');
            Assert::contains('id="admin-login-form"', $guestLoginHtml->body, 'Built-in login form shown to guest');
            Assert::same(401, $prodAdminBuiltIn->handle('GET', AdminPanel::PREFIX . '/api/schema', ['x-lyn-admin' => '1'])->status, 'Guest API returns 401');

            $prodAdminRedirect = (new App($project))->admin(ability: 'admin', builtInLogin: false);
            $guestRedirect = $prodAdminRedirect->handle('GET', AdminPanel::PREFIX);
            Assert::same(302, $guestRedirect->status, 'builtInLogin=false redirects guest');
            Assert::same('/signin', $guestRedirect->headers['Location'] ?? null, 'Guest redirected to loginRedirect');

            // Regular member: 403
            $currentUser = ['id' => 2, 'name' => 'Bob', 'role' => 'member'];
            $memberPage = $prodAdminBuiltIn->handle('GET', AdminPanel::PREFIX);
            Assert::same(403, $memberPage->status, 'Non-admin returns 403');
            Assert::contains('Access Denied', $memberPage->body, 'Styled 403 page shown to non-admin');
            Assert::same(403, $prodAdminBuiltIn->handle('GET', AdminPanel::PREFIX . '/api/schema', ['x-lyn-admin' => '1'])->status, 'Non-admin API returns 403');

            // Admin without super_admin: allowed in, but super_admin item filtered out & blocked on invoke!
            $currentUser = ['id' => 1, 'name' => 'Alice', 'role' => 'admin'];
            $admSchemaRes = $prodAdminBuiltIn->handle('GET', AdminPanel::PREFIX . '/api/schema', ['x-lyn-admin' => '1']);
            Assert::same(200, $admSchemaRes->status, 'Admin user allowed in production');
            $admSchema = json_decode($admSchemaRes->body, true);
            $admIds = array_column($admSchema['items'], 'id');
            Assert::true(!in_array('admin_rpc:AdminApp\\Ui\\Api\\create_user_admin', $admIds, true), 'Per-item ability filters restricted item from schema');
            Assert::same(403, $prodAdminBuiltIn->handle('POST', AdminPanel::PREFIX . '/api/invoke', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode([
                'id' => 'admin_rpc:AdminApp\\Ui\\Api\\create_user_admin',
                'args' => ['name' => 'Test', 'email' => 't@example.com'],
            ]))->status, 'Per-item ability blocks direct invoke');

            // Super admin: sees & can invoke super_admin item!
            $currentUser = ['id' => 99, 'name' => 'Root', 'role' => 'super'];
            $supSchema = json_decode($prodAdminBuiltIn->handle('GET', AdminPanel::PREFIX . '/api/schema', ['x-lyn-admin' => '1'])->body, true);
            $supIds = array_column($supSchema['items'], 'id');
            Assert::true(in_array('admin_rpc:AdminApp\\Ui\\Api\\create_user_admin', $supIds, true), 'Super admin sees super_admin item');
            Assert::same(null, $supSchema['studioUrl'], 'Studio URL hidden in production');

            // 11. Custom authenticate callback & custom guard callback
            $authApp = (new App($project))->admin(authenticate: static fn (string $u, string $p): bool => $u === 'custom' && $p === 'pass!');
            Assert::same(401, $authApp->handle('POST', AdminPanel::PREFIX . '/api/login', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['email' => 'custom', 'password' => 'no']))->status, 'Custom authenticate rejects bad password');
            Assert::same(200, $authApp->handle('POST', AdminPanel::PREFIX . '/api/login', [
                'x-lyn-admin' => '1',
                'content-type' => 'application/json',
            ], json_encode(['email' => 'custom', 'password' => 'pass!']))->status, 'Custom authenticate accepts valid credentials');
            $authApp->handle('POST', AdminPanel::PREFIX . '/api/logout', ['x-lyn-admin' => '1']);

            $guardedApp = (new App($project))->admin(guard: static fn (Request $r): bool => $r->header('x-admin-token') === 'ok');
            Assert::same(403, $guardedApp->handle('GET', AdminPanel::PREFIX)->status, 'Custom guard rejects missing token');
            Assert::same(200, $guardedApp->handle('GET', AdminPanel::PREFIX, ['x-admin-token' => 'ok'])->status, 'Custom guard allows valid token');
        } finally {
            Db::reset();
            Env::reset();
            Auth::reset();
            Admin::reset();
            Session::reset();
            RateLimiter::reset();
            ServerRegistry::reset();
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

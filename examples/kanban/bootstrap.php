<?php

declare(strict_types=1);

use Kanban\App\BoardEngine;
use Lyn\Admin;
use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Live\Live;
use Lyn\Mail\Mailer;
use Lyn\Permissions;
use Lyn\Queue\Queue;
use Lyn\Schedule\Schedule;
use Lyn\Storage\LocalDisk;
use Lyn\Storage\Storage;

require_once __DIR__ . '/app/Models.php';
require_once __DIR__ . '/app/BoardEngine.php';

$dataDir = getenv('KANBAN_DATA_DIR');
if (!is_string($dataDir) || $dataDir === '') {
    $dataDir = __DIR__ . '/data';
}
@mkdir($dataDir, 0777, true);
@mkdir($dataDir . '/storage', 0777, true);

if (!Db::hasConnection()) {
    Db::connect('sqlite:' . rtrim($dataDir, '/\\') . '/kanban.sqlite');
    (new Migrator(__DIR__ . '/database/migrations'))->migrate();
    BoardEngine::seedIfEmpty();
}

// Configure Local Storage Disk (swap seamlessly to S3Disk for AWS S3 / Cloudflare R2 / MinIO)
Storage::configure([
    'local' => new LocalDisk(
        root: rtrim($dataDir, '/\\') . '/storage',
        baseUrl: '/storage',
        signingKey: getenv('APP_KEY') ?: 'sprintflow-dev-signing-key',
    ),
], default: 'local');

// Configure Mailer (writes to local dev log; switch to Mailer::useSmtp() or Mailer::useResend() in prod)
Mailer::useLog(rtrim($dataDir, '/\\') . '/mail.log', 'digest@sprintflow.io', 'SprintFlow Digest');
Mailer::ensureQueueHandler();

// Configure Auth + Role Gates + Lyn Studio Account Impersonation
Auth::configure(
    table: 'users',
    idColumn: 'id',
    passwordColumn: 'password_hash',
    loginRedirect: '/login',
    currentUserResolver: static function (): ?array {
        Session::start();
        $authId = Auth::id();
        if ($authId !== null) {
            $row = Db::table('users')->where('id', (int) $authId)->first();
            if ($row !== null) {
                unset($row['password_hash']);
                return $row;
            }
        }
        $signedOut = !empty($_SESSION['kanban_signed_out']);
        $uid = $_SESSION['lyn_auth_id'] ?? $_SESSION['kanban_uid'] ?? null;
        if ($uid === null && !$signedOut) {
            $first = Db::table('users')->where('role', 'admin')->first()
                ?? Db::table('users')->orderBy('id', 'asc')->first();
            if ($first !== null) {
                unset($first['password_hash']);
                return $first;
            }
            return null;
        }
        if ($uid === null) {
            return null;
        }
        $row = Db::table('users')->where('id', (int) $uid)->first();
        if ($row === null) {
            return null;
        }
        unset($row['password_hash']);
        return $row;
    },
    accountsResolver: static function (): array {
        return array_map(static function (array $r): array {
            unset($r['password_hash']);
            return $r;
        }, Db::table('users')->orderBy('id', 'asc')->get());
    },
    impersonateHandler: static function (array|int|string $target): void {
        Session::start();
        $id = is_array($target) ? ($target['id'] ?? null) : $target;
        if ($id !== null) {
            $_SESSION['kanban_uid'] = (int) $id;
            $_SESSION['lyn_auth_id'] = (int) $id;
            unset($_SESSION['kanban_signed_out']);
        }
    },
    stopImpersonatingHandler: static function (): void {
        Session::start();
        unset($_SESSION['kanban_uid'], $_SESSION['lyn_auth_id']);
        $_SESSION['kanban_signed_out'] = true;
    },
);

Auth::defineGate('manage_board', static fn (?array $u): bool => $u !== null && in_array((string) ($u['role'] ?? ''), ['admin', 'lead'], true));
Auth::defineGate('admin_workspace', static fn (?array $u): bool => $u !== null && (string) ($u['role'] ?? '') === 'admin');

// Authorize Realtime Live Channels (auto-watches matching SQLite tables)
$authed = static fn (?array $u): bool => $u !== null;
foreach (['projects', 'columns', 'sprints', 'tasks', 'users', 'task_comments', 'task_attachments', 'activities', '_lyn_job_progress'] as $ch) {
    Live::channel($ch, $authed);
}
// Job progress: only the user who started the job (jobs are dispatched with owner: their id)
Live::channel('job:{id}', Queue::jobGuard());

// Register Durable Background Queue Handlers
Queue::register('auto_balance_sprint', [BoardEngine::class, 'runAutoBalanceJob']);
Queue::register('export_project_csv', [BoardEngine::class, 'runExportCsvJob']);

// Register Scheduled Cron Tasks (`lyn schedule:list` / `lyn schedule:run`)
if (Schedule::all() === []) {
    Schedule::call(static fn (): int => Live::prune(3600), 'prune-live-events')
        ->hourly()
        ->withoutOverlapping()
        ->description('Prune expired realtime live() cursor events');

    Schedule::call(static function (): void {
        $today = date('Y-m-d');
        $overdue = Db::table('tasks')->where('due_date', '<', $today)->count();
        BoardEngine::logActivity(1, null, 'Cron Scheduler', 'cron_check', "Scheduled overdue audit found {$overdue} task(s) past due date");
    }, 'overdue-task-audit')
        ->dailyAt('08:30')
        ->weekdays()
        ->withoutOverlapping()
        ->description('Log weekday morning overdue-task audit');
}

// Configure group tabs for `/_lyn/admin` (SVG icon keys only)
Admin::group('Dashboard', icon: 'dashboard', order: 1, description: 'Real-time workspace health, KPIs, and column distribution');
Admin::group('Users & Team', icon: 'users', order: 2, description: 'Browse members, invite accounts, manage roles, and bulk import CSV');
Admin::group('Tasks & Audit', icon: 'tasks', order: 3, description: 'Inspect cross-project tasks, bulk import CSV, and view audit logs');
Admin::group('Operations', icon: 'settings', order: 4, description: 'Workspace diagnostics, live cursor maintenance, and audit triggers');

// Seed default Granular RBAC Roles & User Groups (editable live in `/_lyn/admin#rbac/roles`)
if (Db::hasConnection()) {
    Permissions::ensureTables();
    if (Permissions::listRoles() === []) {
        $adminRole = Permissions::createRole('Administrator', 'admin', 'Full unrestricted access to all workspace features and admin endpoints', ['*'], isSystem: true);
        $leadRole = Permissions::createRole('Team Lead', 'lead', 'Manage board columns, create/edit/delete tasks, export CSV, and run cron', [
            'tasks.create', 'tasks.edit', 'tasks.delete',
            'board.manage_columns',
            'insights.view', 'insights.export_csv', 'insights.run_cron',
            'users.manage',
        ]);
        $memberRole = Permissions::createRole('Workspace Member', 'member', 'Create and edit tasks, view insights, and export CSV reports', [
            'tasks.create', 'tasks.edit',
            'insights.view', 'insights.export_csv',
        ]);
        $viewerRole = Permissions::createRole('Read-Only Viewer', 'viewer', 'Browse boards and insights without write permissions', [
            'insights.view',
        ]);

        if (Permissions::listUserGroups() === []) {
            $usersByRole = ['admin' => [], 'lead' => [], 'member' => []];
            foreach (Db::table('users')->orderBy('id', 'asc')->get() as $u) {
                $r = strtolower((string) ($u['role'] ?? 'member'));
                if (isset($usersByRole[$r])) {
                    $usersByRole[$r][] = (string) $u['id'];
                }
            }
            Permissions::createUserGroup('Workspace Admins', 'workspace_admins', 'Administrators with full system access', [(int) $adminRole['id']], $usersByRole['admin']);
            Permissions::createUserGroup('Engineering Leads', 'engineering_leads', 'Tech leads managing sprint boards, columns, and task triage', [(int) $leadRole['id']], $usersByRole['lead']);
            Permissions::createUserGroup('Product & QA Team', 'product_qa', 'Product, platform, and QA contributors', [(int) $memberRole['id']], $usersByRole['member']);
        }
    }
}

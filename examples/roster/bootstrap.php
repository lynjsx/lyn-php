<?php

declare(strict_types=1);

use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Live\Live;
use Lyn\Queue\Queue;
use Roster\App\Scheduler;

require_once __DIR__ . '/app/Models.php';
require_once __DIR__ . '/app/Scheduler.php';

$dataDir = getenv('ROSTER_DATA_DIR');
if (!is_string($dataDir) || $dataDir === '') {
    $dataDir = __DIR__ . '/data';
}
@mkdir($dataDir, 0777, true);

if (!Db::hasConnection()) {
    Db::connect('sqlite:' . rtrim($dataDir, '/\\') . '/roster.sqlite');
    (new Migrator(__DIR__ . '/database/migrations'))->migrate();
    Scheduler::seedIfEmpty();
}

// Configure Lyn Auth + Role Gates + Lyn Studio Account Impersonation
Auth::configure(
    table: 'employees',
    idColumn: 'id',
    passwordColumn: 'password_hash',
    loginRedirect: '/login',
    currentUserResolver: static function (): ?array {
        Session::start();
        $signedOut = !empty($_SESSION['roster_signed_out']);
        $uid = $_SESSION['lyn_auth_id'] ?? $_SESSION['roster_uid'] ?? null;
        if ($uid === null && !$signedOut) {
            // Instant demo onboarding: default to Operations Manager until explicitly signed out
            $first = Db::table('employees')->where('role', 'manager')->first()
                ?? Db::table('employees')->orderBy('id', 'asc')->first();
            if ($first !== null) {
                unset($first['password_hash']);
                return $first;
            }
            return null;
        }
        if ($uid === null) {
            return null;
        }
        $row = Db::table('employees')->where('id', (int) $uid)->first();
        if ($row === null) {
            return null;
        }
        unset($row['password_hash']);
        return $row;
    },
    accountsResolver: static function (): array {
        $rows = Db::table('employees')->orderBy('id', 'asc')->get();
        return array_map(static function (array $r): array {
            unset($r['password_hash']);
            return $r;
        }, $rows);
    },
    impersonateHandler: static function (array|int|string $target): void {
        Session::start();
        $id = is_array($target) ? ($target['id'] ?? null) : $target;
        if ($id !== null) {
            $_SESSION['roster_uid'] = (int) $id;
            $_SESSION['lyn_auth_id'] = (int) $id;
            unset($_SESSION['roster_signed_out']);
        }
    },
    stopImpersonatingHandler: static function (): void {
        Session::start();
        unset($_SESSION['roster_uid'], $_SESSION['lyn_auth_id']);
        $_SESSION['roster_signed_out'] = true;
    },
);

Auth::defineGate('manage_roster', static fn (?array $u): bool => $u !== null && in_array((string) ($u['role'] ?? ''), ['manager', 'lead'], true));
Auth::defineGate('admin_staff', static fn (?array $u): bool => $u !== null && (string) ($u['role'] ?? '') === 'manager');

// Authorize Realtime Live Channels (auto-watches matching DB tables)
$authed = static fn (?array $u): bool => $u !== null;
Live::channel('shifts', $authed);
Live::channel('swap_requests', $authed);
Live::channel('time_off', $authed);
Live::channel('employees', $authed);
Live::channel('departments', $authed);
Live::channel('audit_logs', $authed);
// Job progress: only the user who started the job (jobs are dispatched with owner: their id)
Live::channel('job:{id}', Queue::jobGuard());

// Register Durable Background Queue Handlers
Queue::register('auto_schedule_week', [Scheduler::class, 'runAutoScheduleJob']);
Queue::register('export_payroll_csv', [Scheduler::class, 'runPayrollExportJob']);

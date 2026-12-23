<?php

declare(strict_types=1);

use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Runtime\Loader;

// The session's name, set once for the whole app: Lyn's own Session and Auth (Studio's "sign in as") and
// ui/Lib/auth.lyn then share one session
session_name('coop_session');

$coopDataDir = getenv('COOP_DATA_DIR');
if (!is_string($coopDataDir) || $coopDataDir === '') {
    $coopDataDir = __DIR__ . '/data';
}
if (!Db::hasConnection()) {
    Db::connect('sqlite:' . rtrim($coopDataDir, '/\\') . '/coop.sqlite');
    (new Migrator(__DIR__ . '/database/migrations'))->migrate();
}

Auth::configure(
    currentUserResolver: static function (): ?array {
        $src = Loader::source();
        if ($src instanceof \Lyn\Project) {
            if (!function_exists('Coop\\Ui\\Lib\\currentMember')) {
                $src->requireSymbol('Coop\\Ui\\Lib\\currentMember');
            }
            return \Coop\Ui\Lib\currentMember();
        }
        return null;
    },
    accountsResolver: static function (): array {
        $src = Loader::source();
        if ($src instanceof \Lyn\Project) {
            if (!function_exists('Coop\\Ui\\Data\\loadDb')) {
                $src->requireSymbol('Coop\\Ui\\Data\\loadDb');
            }
            if (!function_exists('Coop\\Ui\\Lib\\roleLabel')) {
                $src->requireSymbol('Coop\\Ui\\Lib\\roleLabel');
            }
            $db = \Coop\Ui\Data\loadDb();
            $out = [];
            foreach ($db->members as $m) {
                $plain = \Coop\Ui\Data\toPlain(\Coop\Ui\Data\sanitizeMember($m));
                $plain['role'] = \Coop\Ui\Lib\roleLabel($plain);
                $out[] = $plain;
            }
            return $out;
        }
        return [];
    },
    impersonateHandler: static function (array|int|string $target): void {
        $src = Loader::source();
        if (!$src instanceof \Lyn\Project) {
            return;
        }
        if (!function_exists('Coop\\Ui\\Lib\\switchDemo')) {
            $src->requireSymbol('Coop\\Ui\\Lib\\switchDemo');
        }
        $email = is_array($target) ? (string) ($target['email'] ?? '') : (string) $target;
        if ($email !== '') {
            \Coop\Ui\Lib\switchDemo($email);
        }
    },
    stopImpersonatingHandler: static function (): void {
        $src = Loader::source();
        if (!$src instanceof \Lyn\Project) {
            return;
        }
        if (!function_exists('Coop\\Ui\\Lib\\signOut')) {
            $src->requireSymbol('Coop\\Ui\\Lib\\signOut');
        }
        \Coop\Ui\Lib\signOut();
    },
);

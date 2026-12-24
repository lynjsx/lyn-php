<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Live\Live;
use Lyn\Permissions;
use Lyn\Queue\Queue;

/**
 * A database that lyn-php 0.13.4 made and filled is opened by this version: nothing in it is lost, and it goes on. The
 * other tests all begin with a new database, so they can't see a table or a row that only an older version made.
 */
final class UpgradeTest
{
    /** What `lyn new` made with 0.13.4 left behind, as SQL; {now} is the clock when the test runs */
    private const OLD = <<<'SQL'
        CREATE TABLE "_lyn_migrations" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "migration" TEXT NOT NULL UNIQUE, "batch" INTEGER NOT NULL, "ran_at" TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE "users" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "name" TEXT NOT NULL, "email" TEXT NOT NULL UNIQUE, "password" TEXT NOT NULL, "role" TEXT NOT NULL DEFAULT 'member', "created_at" TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, "updated_at" TEXT);
        CREATE TABLE "lyn_permission_objects" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "perm_key" TEXT NOT NULL UNIQUE, "label" TEXT NOT NULL DEFAULT '', "category" TEXT NOT NULL DEFAULT 'General', "description" TEXT, "is_custom" INTEGER NOT NULL DEFAULT 1, "created_at" TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, "updated_at" TEXT);
        CREATE TABLE "lyn_roles" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "slug" TEXT NOT NULL UNIQUE, "name" TEXT NOT NULL, "description" TEXT, "is_system" INTEGER NOT NULL DEFAULT 0, "created_at" TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, "updated_at" TEXT);
        CREATE TABLE "lyn_role_permissions" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "role_id" INTEGER NOT NULL, "permission_key" TEXT NOT NULL);
        CREATE UNIQUE INDEX "lyn_role_permissions_role_id_permission_key_uniq" ON "lyn_role_permissions" ("role_id", "permission_key");
        CREATE TABLE "lyn_user_groups" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "slug" TEXT NOT NULL UNIQUE, "name" TEXT NOT NULL, "description" TEXT, "created_at" TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, "updated_at" TEXT);
        CREATE TABLE "lyn_user_group_members" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "group_id" INTEGER NOT NULL, "user_id" TEXT NOT NULL);
        CREATE UNIQUE INDEX "lyn_user_group_members_group_id_user_id_uniq" ON "lyn_user_group_members" ("group_id", "user_id");
        CREATE TABLE "lyn_group_roles" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "group_id" INTEGER NOT NULL, "role_id" INTEGER NOT NULL);
        CREATE UNIQUE INDEX "lyn_group_roles_group_id_role_id_uniq" ON "lyn_group_roles" ("group_id", "role_id");
        CREATE TABLE "lyn_user_roles" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "user_id" TEXT NOT NULL, "role_id" INTEGER NOT NULL);
        CREATE UNIQUE INDEX "lyn_user_roles_user_id_role_id_uniq" ON "lyn_user_roles" ("user_id", "role_id");
        CREATE TABLE "_lyn_jobs" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "queue" TEXT NOT NULL DEFAULT 'default', "name" TEXT NOT NULL, "payload" TEXT NOT NULL, "attempts" INTEGER NOT NULL DEFAULT 0, "max_attempts" INTEGER NOT NULL DEFAULT 3, "priority" INTEGER NOT NULL DEFAULT 0, "available_at" INTEGER NOT NULL, "reserved_at" INTEGER, "reserved_by" TEXT, "unique_key" TEXT, "last_error" TEXT, "created_at" INTEGER NOT NULL, "owner" TEXT);
        CREATE INDEX "_lyn_jobs_queue_available_at_reserved_at_idx" ON "_lyn_jobs" ("queue", "available_at", "reserved_at");
        CREATE INDEX "_lyn_jobs_queue_unique_key_idx" ON "_lyn_jobs" ("queue", "unique_key");
        CREATE TABLE "_lyn_job_unique_keys" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "queue" TEXT NOT NULL, "unique_key" TEXT NOT NULL, "job_id" INTEGER NOT NULL, "created_at" INTEGER NOT NULL);
        CREATE UNIQUE INDEX "_lyn_job_unique_keys_queue_unique_key_uniq" ON "_lyn_job_unique_keys" ("queue", "unique_key");
        CREATE TABLE "_lyn_failed_jobs" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "queue" TEXT NOT NULL DEFAULT 'default', "name" TEXT NOT NULL, "payload" TEXT NOT NULL, "attempts" INTEGER NOT NULL DEFAULT 0, "exception_class" TEXT NOT NULL, "error_message" TEXT NOT NULL, "trace" TEXT, "failed_at" INTEGER NOT NULL);
        CREATE INDEX "_lyn_failed_jobs_queue_failed_at_idx" ON "_lyn_failed_jobs" ("queue", "failed_at");
        CREATE TABLE "_lyn_job_progress" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "job_id" INTEGER NOT NULL UNIQUE, "queue" TEXT NOT NULL DEFAULT 'default', "name" TEXT NOT NULL, "status" TEXT NOT NULL DEFAULT 'pending', "progress" INTEGER NOT NULL DEFAULT 0, "message" TEXT, "result" TEXT, "error" TEXT, "updated_at" INTEGER NOT NULL, "expires_at" INTEGER NOT NULL, "owner" TEXT);
        CREATE INDEX "_lyn_job_progress_status_updated_at_idx" ON "_lyn_job_progress" ("status", "updated_at");
        CREATE INDEX "_lyn_job_progress_expires_at_idx" ON "_lyn_job_progress" ("expires_at");
        CREATE TABLE "_lyn_live_events" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "channel" TEXT NOT NULL, "event" TEXT NOT NULL DEFAULT 'change', "payload" TEXT, "created_at" INTEGER NOT NULL);
        CREATE INDEX "_lyn_live_events_channel_id_idx" ON "_lyn_live_events" ("channel", "id");
        CREATE INDEX "_lyn_live_events_created_at_idx" ON "_lyn_live_events" ("created_at");
        INSERT INTO _lyn_migrations VALUES (1, '2026_01_01_000001_create_users_table.php', 1, '2026-12-23 16:03:13'), (2, '2026_01_02_000001_notes.php', 1, '2026-12-23 16:03:13');
        INSERT INTO users VALUES (1, 'Ann', 'ann@x.example', 'x', 'admin', '2026-12-23 16:03:14', NULL), (2, 'Ed', 'ed@x.example', 'x', 'editor', '2026-12-23 16:03:14', NULL), (3, 'Greta', 'greta@x.example', 'x', 'member', '2026-12-23 16:03:14', NULL), (4, 'Sue', 'sue@x.example', 'x', 'support', '2026-12-23 16:03:14', NULL), (5, 'Una', 'una@x.example', 'x', 'member', '2026-12-23 16:03:14', NULL);
        INSERT INTO lyn_permission_objects VALUES (1, 'refunds.issue', 'Issue refunds', 'Refunds', '', 1, '2026-12-23 16:03:14', NULL);
        INSERT INTO lyn_roles VALUES (1, 'editor', 'Editor', 'writes', 0, '2026-12-23 16:03:14', NULL), (2, 'manager', 'Manager', '', 0, '2026-12-23 16:03:14', NULL);
        INSERT INTO lyn_role_permissions VALUES (1, 1, 'pages.edit'), (2, 1, 'reports.view'), (3, 2, 'refunds.*');
        INSERT INTO lyn_user_groups VALUES (1, 'helpers', 'Helpers', '', '2026-12-23 16:03:14', NULL);
        INSERT INTO lyn_user_group_members VALUES (1, 1, '3');
        INSERT INTO lyn_group_roles VALUES (1, 1, 2);
        INSERT INTO lyn_user_roles VALUES (1, '5', 2);
        INSERT INTO _lyn_jobs VALUES (1, 'default', 'note', '{"text":"waiting é"}', 0, 3, 0, {now}, NULL, NULL, NULL, NULL, {now}, NULL), (2, 'default', 'note', '{"text":"delayed"}', 0, 3, 0, 4102444800, NULL, NULL, NULL, NULL, {now}, NULL), (3, 'default', 'note', '{"text":"unique"}', 0, 3, 0, {now}, NULL, NULL, 'u1', NULL, {now}, '2'), (4, 'mails', 'note', '{"text":"mails"}', 0, 3, 5, {now}, NULL, NULL, NULL, NULL, {now}, NULL);
        INSERT INTO _lyn_job_unique_keys VALUES (1, 'default', 'u1', 3, {now});
        INSERT INTO _lyn_failed_jobs VALUES (1, 'bad', 'boom', '{"x":1}', 1, 'RuntimeException', 'no luck', '', {now});
        INSERT INTO _lyn_job_progress VALUES (1, 3, 'default', 'note', 'pending', 0, NULL, NULL, NULL, {now}, 4102444800, '2');
        INSERT INTO _lyn_live_events VALUES (1, 'news', 'change', '{"n":0}', {now}), (2, 'news', 'change', '{"n":1}', {now}), (3, 'news', 'change', '{"n":2}', {now}), (4, 'news', 'change', '{"n":3}', {now}), (5, 'news', 'change', '{"n":4}', {now});
        SQL;

    public function run(): void
    {
        $dir = sys_get_temp_dir() . '/lyn-upgrade-' . bin2hex(random_bytes(6));
        mkdir($dir . '/migrations', 0777, true);
        try {
            $old = new \PDO("sqlite:{$dir}/app.sqlite");
            $old->exec(strtr(self::OLD, ['{now}' => (string) time()]));
            unset($old);
            // Twice: a start may leave something behind that the next one can't take
            foreach ([1, 2] as $start) {
                $this->start($dir);
                $this->roles();
                $this->waitingWork($start);
            }
            $this->migrations($dir);
            $this->jobs();
            $this->liveEvents();
            $this->start($dir);
            $this->roles();
        } finally {
            self::reset();
            array_map(unlink(...), glob("{$dir}/migrations/*") ?: []);
            array_map(unlink(...), glob("{$dir}/app.sqlite*") ?: []);
            rmdir("{$dir}/migrations");
            rmdir($dir);
        }
    }

    private static function reset(): void
    {
        Permissions::reset();
        Queue::reset();
        Live::reset();
        Db::reset();
    }

    private function start(string $dir): void
    {
        self::reset();
        Db::connect("sqlite:{$dir}/app.sqlite");
        Permissions::ensureTables();
        Queue::ensureTables();
        Live::ensureTable();
    }

    private function roles(): void
    {
        $may = [];
        foreach (Db::table('users')->orderBy('id')->get() as $user) {
            $may[$user['name']] = Permissions::effectivePermissions($user);
        }
        // By the account's role, the group, no role that exists, and a role of their own
        Assert::same(['Ann' => [], 'Ed' => ['pages.edit', 'reports.view'], 'Greta' => ['refunds.*'], 'Sue' => [], 'Una' => ['refunds.*']], $may, 'What each user may do');
        Assert::same([[], [1]], array_column(Permissions::listRoles(), 'groupIds'), 'The groups of each role');
        Assert::same([['3']], array_column(Permissions::listUserGroups(), 'memberIds'), 'The members of the group');
    }

    private function waitingWork(int $start): void
    {
        Assert::same([4, 1, 3, 2], array_map(static fn (object $job): int => $job->id, Queue::list()), "The waiting jobs after start {$start}");
        Assert::same(['no luck'], array_column(Queue::failed(), 'error_message'), 'The failed job');
        Assert::true(Queue::isOwner(3, 2), 'The job still has its owner');
        Assert::same('pending', Queue::progress(3)['status'] ?? null, 'and its progress');
        Assert::same(5, Live::latestCursor(), 'The last event');
        Assert::same(5, count(Live::since(['news'])['events']), 'The events');
    }

    private function migrations(string $dir): void
    {
        foreach (['2026_01_01_000001_create_users_table', '2026_01_02_000001_notes', '2026_02_01_000001_more'] as $name) {
            file_put_contents("{$dir}/migrations/{$name}.php", "<?php return ['up' => fn () => Lyn\\Db\\Db::statement('CREATE TABLE made_{$name} (id INTEGER)'), 'down' => null];");
        }
        $migrator = new Migrator("{$dir}/migrations");
        Assert::same(['ran', 'ran', 'pending'], array_column($migrator->status(), 'status'), 'Before migrating');
        Assert::same(['2026_02_01_000001_more.php'], $migrator->migrate(), 'Only the one that waited runs');
        Assert::same([1, 1, 2], array_column($migrator->status(), 'batch'), 'In a batch of its own');
    }

    private function jobs(): void
    {
        $ran = [];
        Queue::register('note', static function (array $payload) use (&$ran): void {
            $ran[] = $payload['text'];
        });
        Queue::register('boom', static function () use (&$ran): void {
            $ran[] = 'boom';
        });
        Assert::same(3, Queue::dispatch('note', ['text' => 'again'], uniqueKey: 'u1'), 'The key is still taken');
        Assert::same(3, Queue::work('default,mails', stopWhenEmpty: true), 'The waiting jobs run');
        Assert::same(0, Queue::work('default,mails', stopWhenEmpty: true), 'once');
        sort($ran);
        Assert::same(['mails', 'unique', 'waiting é'], $ran, 'with what they were given');
        Assert::same([2], array_map(static fn (object $job): int => $job->id, Queue::list()), 'The delayed one waits');
        Assert::true(Queue::dispatch('note', ['text' => 'again'], uniqueKey: 'u1', delaySeconds: 60) > 4, 'The key is free again');
        Assert::same(1, Queue::retryAll(), 'The failed job can be tried again');
        $ran = [];
        Queue::work('bad', stopWhenEmpty: true);
        Assert::same(['boom'], $ran, 'and works this time');
        Assert::same([], Queue::failed(), 'It is no longer a failed one');
    }

    private function liveEvents(): void
    {
        $id = Live::publish('news', ['n' => 5]);
        Assert::true($id > 5, 'Numbers go on, never back');
        $new = Live::since(['news'], 5);
        Assert::same([$id, [['n' => 5]]], [$new['cursor'], array_column($new['events'], 'payload')], 'A page that was open gets only the new event');
    }
}

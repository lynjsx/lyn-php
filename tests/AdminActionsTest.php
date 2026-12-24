<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Admin\AdminPanel;
use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Http\App;
use Lyn\Http\Response;
use Lyn\Permissions;
use Lyn\Project;

/**
 * What the Admin Console's actions answer about accounts, roles and groups that aren't there, to bodies of the wrong
 * shape, and with accounts whose data isn't text.
 */
final class AdminActionsTest
{
    /** @var list<string> a test each */
    public const CASES = [
        'inspectingNobody', 'inspectingWithoutAUsersTable', 'inspectingWithAnotherIdColumn', 'accountsWhoseNamesAreNotText',
        'administratorsBehindManyCustomers',
        'bodiesOfTheWrongShape', 'rolesAndGroupsThatAreGone', 'withoutADatabase', 'groupsNeverShareATab',
        'onlyWhatOneMayUse', 'aFileThatDoesNotLoad', 'aDatabaseThatFails', 'whereAnItemIs',
    ];

    private string $dir = '';
    private string $ns = '';
    private App $app;

    public function run(): void
    {
        foreach (self::CASES as $case) {
            $this->case($case);
        }
    }

    public function case(string $name): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/lyn_adminact_' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/ui/pages', 0777, true);
        $ns = $this->ns = 'Aa' . bin2hex(random_bytes(4));
        file_put_contents($this->dir . '/ui/pages/Index.lyn', "<?php\nnamespace {$ns}\\Ui\\Pages;\nfunction Index(): mixed { return <p>Home</p>; }\n");
        self::clear();
        Db::connect('sqlite::memory:');
        $this->app = (new App(new Project([$this->dir . '/ui' => $ns . '\Ui'], $this->dir . '/cache', $this->dir)))->hot();
        try {
            $this->$name();
        } finally {
            self::clear();
            Os::remove($this->dir);
        }
    }

    private static function clear(): void
    {
        \Lyn\Admin::reset();
        foreach (['LYN_ADMIN_PASSWORD', 'LYN_ADMIN_PASSWORD_HASH', 'APP_ENV', AdminPanel::HOSTS_ENV] as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
        Db::reset();
        Env::reset();
        Auth::reset();
        Session::reset();
        Permissions::clearCache();
        \Lyn\Auth\RateLimiter::reset();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    private function send(string $method, string $action, string $body = ''): Response
    {
        return $this->app->handle($method, AdminPanel::PREFIX . '/api/' . $action, ['host' => 'localhost:8080', 'x-lyn-admin' => '1', 'content-type' => 'application/json'], $body);
    }

    /** @return array<string, mixed> the answer, with its HTTP status under "http" */
    private function ask(string $method, string $action, mixed $body = null): array
    {
        $answer = $this->send($method, $action, $body === null ? '' : (string) json_encode($body));
        return ['http' => $answer->status] + json_decode($answer->body, true, 512, JSON_THROW_ON_ERROR);
    }

    private function users(): void
    {
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email');
            $t->string('password');
            $t->string('role');
            $t->string('reset_token')->nullable();
        });
        Db::table('users')->insert(['name' => 'Maya', 'email' => 'maya@example.com', 'password' => 'x', 'role' => 'admin', 'reset_token' => 'r3set']);
        Db::table('users')->insert(['name' => 'Zoë ☕', 'email' => 'zoe@example.com', 'password' => 'x', 'role' => 'member']);
        Assert::same(200, $this->send('POST', 'dev-login', '{"id":1}')->status);
    }

    private function inspectingNobody(): void
    {
        $this->users();
        foreach (['999', 'abc', '0', '-1', '007', '1.0', '1%20OR%201=1', '99999999999999999999', '%FF'] as $id) {
            $answer = $this->ask('GET', 'rbac/inspect?userId=' . $id);
            Assert::same([404, false], [$answer['http'], $answer['ok']], $id . ' ' . json_encode($answer));
            Assert::contains('No user has the id', $answer['error']);
        }
        foreach (['', '?userId=', '?userId=%20', '?userId[]=1'] as $query) {
            Assert::same(400, $this->ask('GET', 'rbac/inspect' . $query)['http'], $query);
        }
        $answer = $this->ask('GET', 'rbac/inspect?userId=2&check=audit.download');
        Assert::same([200, true, ['id' => 2, 'name' => 'Zoë ☕', 'email' => 'zoe@example.com', 'role' => 'member'], [], [], [], ['key' => 'audit.download', 'allowed' => false]],
            [$answer['http'], $answer['ok'], $answer['user'], $answer['groups'], $answer['roles'], $answer['permissions'], $answer['check']]);
        Assert::notContains('r3set', $this->send('GET', 'rbac/inspect?userId=1')->body);
        Assert::same(false, isset($this->ask('GET', 'rbac/inspect?userId=2&check[]=x')['check']));
        // Still in a group, but deleted: nobody, as when they sign in
        $this->ask('POST', 'rbac/groups', ['name' => 'Editors', 'memberIds' => ['2', '55']]);
        Db::table('users')->where('id', 2)->delete();
        Assert::same(404, $this->ask('GET', 'rbac/inspect?userId=2')['http']);
        Assert::same(404, $this->ask('GET', 'rbac/inspect?userId=55')['http']);
    }

    /** Accounts of another system: only the groups and roles say that somebody exists */
    private function inspectingWithoutAUsersTable(): void
    {
        $role = $this->ask('POST', 'rbac/roles', ['name' => 'Editor', 'permissions' => ['posts.edit']]);
        Assert::same(200, $role['http'], (string) json_encode($role));
        $group = $this->ask('POST', 'rbac/groups', ['name' => 'Editors', 'roleIds' => [$role['role']['id']], 'memberIds' => ['ext-7', 8]]);
        Assert::same(['ext-7', '8'], $group['group']['memberIds']);
        $answer = $this->ask('GET', 'rbac/inspect?userId=ext-7&check=posts.edit');
        Assert::same([200, 'ext-7', ['Editors'], ['Editor'], [['group: Editors']], true], [$answer['http'], $answer['user']['id'], array_column($answer['groups'], 'name'), array_column($answer['roles'], 'name'), array_column($answer['roles'], 'sources'), $answer['check']['allowed']]);
        Assert::same(200, $this->ask('GET', 'rbac/inspect?userId=8')['http']);
        Assert::same(404, $this->ask('GET', 'rbac/inspect?userId=9')['http']);
    }

    private function inspectingWithAnotherIdColumn(): void
    {
        Db::statement('CREATE TABLE people (key TEXT PRIMARY KEY, name TEXT, secret TEXT)');
        Db::table('people')->insert(['key' => 'a/b "1"', 'name' => 'Ann', 'secret' => 'x']);
        Auth::configure(table: 'people', idColumn: 'key', passwordColumn: 'secret');
        $panel = $this->app->admin(guard: static fn (): bool => true);
        $answer = $this->ask('GET', 'rbac/inspect?userId=' . rawurlencode('a/b "1"'));
        Assert::same([200, ['id' => 'a/b "1"', 'name' => 'Ann']], [$answer['http'], $answer['user'] ?? $answer]);
        Assert::same(404, $this->ask('GET', 'rbac/inspect?userId=Ann')['http']);
    }

    /** The first accounts may all be customers: the one-click sign-in of development finds the administrator behind them */
    private function administratorsBehindManyCustomers(): void
    {
        $this->users();
        $this->send('POST', 'logout', '{}');
        $names = function (): array {
            $page = $this->app->handle('GET', AdminPanel::PREFIX . '/login', ['host' => 'localhost:8080'])->body;
            preg_match('/^const LOGIN = (.+);$/m', $page, $m);
            return array_column(json_decode($m[1], true, 512, JSON_THROW_ON_ERROR)['devAccounts'], 'name', 'id');
        };
        $before = $names();
        Db::statement("WITH RECURSIVE n(i) AS (SELECT 100 UNION ALL SELECT i + 1 FROM n WHERE i < 1199)
            INSERT INTO users (id, name, email, password, role) SELECT i, 'C' || i, 'c' || i || '@x.example', 'x', 'member' FROM n");
        Db::table('users')->insert(['id' => 5000, 'name' => 'Zoe', 'email' => 'zoe@x.example', 'password' => 'x', 'role' => 'owner']);
        Assert::same($before + [5000 => 'Zoe'], $names());
        Assert::same(200, $this->send('POST', 'dev-login', '{"id":5000}')->status);
        $this->send('POST', 'logout', '{}');
        Assert::same(403, $this->send('POST', 'dev-login', '{"id":500}')->status, 'a customer');

        Db::statement('ALTER TABLE users DROP COLUMN role');
        Assert::same([], $names(), 'an app without roles in that table');

        // An app that lists its accounts itself
        Auth::configure(accountsResolver: static fn (): array => [
            ...array_map(static fn (int $i): array => ['id' => $i, 'role' => 'member'], range(1, 1000)), 'nobody', ['id' => 'z', 'name' => 'Zed', 'role' => ' Admin '],
        ]);
        Assert::same(['z' => 'Zed'], $names());
    }

    /** One account with bytes that aren't UTF-8 used to leave `const LOGIN = ;` in the page: a blank sign-in */
    private function accountsWhoseNamesAreNotText(): void
    {
        $this->users();
        $this->send('POST', 'logout', '{}');
        Db::table('users')->where('id', 1)->update(['name' => "Ma\xFFya </script><b> 'q' \"q\"\n\u{2028}"]);
        $page = $this->app->handle('GET', AdminPanel::PREFIX . '/login', ['host' => 'localhost:8080'])->body;
        Assert::same(1, preg_match('/^const LOGIN = (.+);$/m', $page, $m), 'the page has its data');
        $login = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        Assert::same("Ma\u{FFFD}ya </script><b> 'q' \"q\"\n\u{2028}", $login['devAccounts'][0]['name']);
        Assert::notContains('</script><b>', $page);
        Assert::same(200, $this->send('POST', 'dev-login', '{"id":1}')->status);
        $rbac = $this->ask('GET', 'rbac');
        Assert::same("Ma\u{FFFD}ya </script><b> 'q' \"q\"\n\u{2028}", $rbac['users'][0]['name'], 'and so do the answers');
    }

    private function bodiesOfTheWrongShape(): void
    {
        $this->users();
        foreach (['rbac/permissions', 'rbac/roles', 'rbac/groups', 'invoke', 'dev-login', 'login'] as $action) {
            foreach (['{', '[1]', '"x"', '7', "\xFF", str_repeat('[', 600)] as $body) {
                $answer = $this->send('POST', $action, $body);
                Assert::same([400, false], [$answer->status, json_decode($answer->body, true)['ok'] ?? null], "{$action} with " . substr($body, 0, 9) . ": {$answer->body}");
            }
        }
        foreach ([
            ['rbac/permissions', ['key' => ['a']], '"key" must be text'],
            ['rbac/roles', ['name' => ['a']], '"name" must be text'],
            ['rbac/roles', ['name' => 'A', 'permissions' => 'posts.edit'], '"permissions"'],
            ['rbac/roles', ['name' => 'A', 'permissions' => [['a']]], '"permissions"'],
            ['rbac/roles', ['id' => 'x', 'name' => 'A'], '"id"'],
            ['rbac/roles', ['id' => 1.5, 'name' => 'A'], '"id"'],
            ['rbac/groups', ['name' => 'A', 'roleIds' => [['1']]], '"roleIds"'],
            ['rbac/groups', ['name' => 'A', 'roleIds' => 1], '"roleIds"'],
            ['rbac/groups', ['name' => 'A', 'memberIds' => [null]], '"memberIds"'],
        ] as [$action, $body, $error]) {
            $answer = $this->ask('POST', $action, $body);
            Assert::same([422, false], [$answer['http'], $answer['ok']], json_encode($body) . ' ' . json_encode($answer));
            Assert::contains($error, $answer['error']);
        }
        Assert::same([[], []], [Permissions::listRoles(), Permissions::listUserGroups()], 'nothing was made');
    }

    private function rolesAndGroupsThatAreGone(): void
    {
        $this->users();
        foreach (['rbac/roles', 'rbac/groups'] as $action) {
            $answer = $this->ask('POST', $action, ['id' => 77, 'name' => 'A']);
            Assert::same(false, $answer['ok']);
            Assert::contains('#77 not found', $answer['error']);
            Assert::same([200, false], [$this->ask('DELETE', $action, ['id' => 77])['http'], $this->ask('DELETE', $action . '?id=77')['deleted']]);
            Assert::same(400, $this->ask('DELETE', $action)['http']);
            // The same twice: the second one is told
            Assert::same(true, $this->ask('POST', $action, ['name' => 'Zoë ☕ "x" </script>'])['ok']);
            $answer = $this->ask('POST', $action, ['name' => 'Zoë ☕ "x" </script>']);
            Assert::same(false, $answer['ok']);
            Assert::contains('already exists', $answer['error']);
        }
    }

    private function withoutADatabase(): void
    {
        Db::reset();
        $this->app->admin(guard: static fn (): bool => true);
        $answer = $this->ask('GET', 'rbac');
        Assert::same([200, false, [], [], []], [$answer['http'], $answer['dbAvailable'], $answer['roles'], $answer['groups'], $answer['users']]);
        Assert::same(404, $this->ask('GET', 'rbac/inspect?userId=1')['http']);
        Assert::same(200, $this->ask('GET', 'schema')['http']);
        Assert::same(200, $this->ask('GET', 'docs')['http']);
    }

    private function groupsNeverShareATab(): void
    {
        // Names that come to the same slug, that have no Latin letter, and those of the console's own tabs
        $names = ['R&D', 'R D', '売上', '東京', 'General', 'Docs', 'Overview', 'rbac', 'Zoë "☕" </script>', 'r-d-2'];
        foreach ($names as $i => $name) {
            \Lyn\Admin::register("item{$i}", static fn (): string => 'x', group: $name);
        }
        \Lyn\Admin::register('second', static fn (): string => 'x', group: 'GENERAL');
        $schema = $this->ask('GET', 'schema');
        $slugs = array_column($schema['groups'], 'slug', 'name');
        Assert::same(count($names), count(array_unique($slugs)), json_encode($slugs, JSON_UNESCAPED_UNICODE) ?: '');
        Assert::same([], array_intersect(['overview', 'rbac', 'docs'], $slugs), 'none takes the place of the console\'s own tabs');
        foreach ($schema['items'] as $item) {
            $name = $item['group'] === 'GENERAL' ? 'General' : $item['group'];
            Assert::same($slugs[$name] ?? null, $item['groupSlug'], "{$item['group']}'s items are in its tab");
        }
        Assert::same($slugs, array_column($this->ask('GET', 'schema')['groups'], 'slug', 'name'), 'and stay there');
    }

    /** An item's ability hides it from those without it, whatever kind it is, and refuses its call. */
    private function onlyWhatOneMayUse(): void
    {
        mkdir($this->dir . '/ui/api');
        file_put_contents($this->dir . '/ui/api/Work.lyn', <<<LYN
            <?php
            namespace {$this->ns}\\Ui\\Api;

            use Lyn\\Admin;
            use Lyn\\Auth;
            use Lyn\\Route;

            #[Admin(group: 'Work')]
            #[Route('/api/admin/hours')]
            function hours(): array { return ['items' => []]; }

            #[Admin(group: 'Pay')]
            #[Auth('boss')]
            #[Route('/api/admin/pay')]
            function pay(): array { return ['items' => []]; }

            #[Admin(hidden: true)]
            #[Route('/api/admin/webhook', method: 'POST')]
            function webhook(): array { return []; }

            #[Admin(group: 'Work', type: Admin::ACTION)]
            function clock_in(): string { return 'in'; }

            #[Admin(group: 'Pay', type: Admin::ACTION, ability: 'boss')]
            function give_raise(): string { return 'raised'; }

            #[Admin(group: 'Work', type: Admin::ACTION, hidden: true)]
            function nobody_sees(): string { return 'x'; }
            LYN);
        file_put_contents($this->dir . '/ui/pages/Team.lyn', <<<LYN
            <?php
            namespace {$this->ns}\\Ui\\Pages;

            use Lyn\\Admin;

            #[Admin(group: 'Pay', type: Admin::ACTION, ability: 'boss')]
            function let_go(int \$id): string { return 'gone'; }

            #[Admin(group: 'Work', type: Admin::ACTION)]
            function wave(int \$id): string { return 'hi'; }

            #[Admin(hidden: true)]
            function quiet(): string { return 'x'; }

            function Team(): mixed
            {
                return <p><button onClick={() => let_go(1)}>Go</button><button onClick={() => wave(1)}>Wave</button><button onClick={() => quiet()}>Quiet</button></p>;
            }
            LYN);
        \Lyn\Admin::register('close-shop', static fn (): string => 'closed', group: 'Pay', ability: 'boss');
        \Lyn\Admin::register('open-shop', static fn (): string => 'open', group: 'Work');
        $this->users();
        Session::reset();
        Auth::reset();
        foreach (['staff', 'boss'] as $ability) {
            Auth::defineGate($ability, static fn (mixed $user): bool => $user !== null && ($ability === 'staff' || ($user['role'] ?? '') === 'admin'));
        }
        $this->app->admin(ability: 'staff');
        $mine = ["admin_rpc:{$this->ns}\\Ui\\Api\\clock_in", 'endpoint:GET:/api/admin/hours', 'registered:open-shop', "rpc:{$this->ns}\\Ui\\Pages\\wave"];
        $theirs = ["admin_rpc:{$this->ns}\\Ui\\Api\\give_raise", 'endpoint:GET:/api/admin/pay', 'registered:close-shop', "rpc:{$this->ns}\\Ui\\Pages\\let_go"];
        foreach ([2 => $mine, 1 => [...$mine, ...$theirs]] as $user => $expected) {
            Auth::login(['id' => $user]);
            $schema = $this->ask('GET', 'schema');
            $ids = array_column($schema['items'], 'id');
            sort($ids);
            sort($expected);
            Assert::same($expected, $ids, "what user {$user} sees");
            Assert::same($user === 1, in_array('Pay', array_column($schema['groups'], 'name'), true), 'and no empty tab');
            Assert::same(count($ids), $schema['counts']['total']);
            foreach ($theirs as $id) {
                Assert::same($user === 1 ? 200 : 403, $this->ask('POST', 'invoke', ['id' => $id, 'args' => str_contains($id, 'let_go') ? ['id' => 1] : []])['http'], "user {$user} calls {$id}");
            }
            Assert::same(404, $this->ask('POST', 'invoke', ['id' => "admin_rpc:{$this->ns}\\Ui\\Api\\nobody_sees"])['http'], 'hidden from everybody');
        }
        foreach (['', '[]', '{"id":7}', '{"id":"  "}', '{"id":["x"]}'] as $body) {
            Assert::same(400, $this->send('POST', 'invoke', $body)->status, $body);
        }
        Assert::same(405, $this->send('GET', 'invoke')->status);
    }

    /** One file whose code fails when it is loaded doesn't take the console with it. */
    private function aFileThatDoesNotLoad(): void
    {
        mkdir($this->dir . '/ui/api');
        $route = static fn (string $name): string => "#[Admin(group: 'Things')]\n#[Route('/api/{$name}')]\nfunction {$name}_route(): array { return []; }\n";
        $job = static fn (string $name): string => "#[Admin(group: 'Things', type: Admin::ACTION)]\nfunction {$name}_job(): array { return []; }\n";
        $fails = "if (true) { throw new \\RuntimeException('not today'); }\n";
        foreach (['Good' => $route('good') . $job('good'), 'BadRoute' => $fails . $route('bad'), 'BadJob' => $fails . $job('bad')] as $file => $code) {
            file_put_contents("{$this->dir}/ui/api/{$file}.lyn", "<?php\nnamespace {$this->ns}\\Ui\\Api;\nuse Lyn\\Admin;\nuse Lyn\\Route;\n{$code}");
        }
        $answer = $this->ask('GET', 'schema');
        Assert::same(200, $answer['http'], (string) json_encode($answer));
        Assert::same(['Good Job', 'Good Route'], array_column($answer['items'], 'title'));

        // One that isn't PHP at all: the rest stays usable
        file_put_contents($this->dir . '/ui/api/Broken.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Api;\nuse Lyn\\Admin;\nuse Lyn\\Route;\n#[Admin]\n#[Route('/api/broken')]\nfunction broken_route(: array { return []; }\n");
        $answer = $this->ask('GET', 'schema');
        Assert::same(200, $answer['http'], (string) json_encode($answer));
        Assert::true(array_diff(['Good Job', 'Good Route'], array_column($answer['items'], 'title')) === [], (string) json_encode($answer['items']));
        Assert::notContains('/api/broken', (string) json_encode($answer['items'], JSON_UNESCAPED_SLASHES));
    }

    /** Tables that can't be read or made: what is known is shown, not a 500. */
    private function aDatabaseThatFails(): void
    {
        $this->app->admin(guard: static fn (): bool => true);
        $file = $this->dir . '/app.sqlite';
        Db::reset();
        Db::connect('sqlite:' . $file);
        Db::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        Db::pdo()->exec('PRAGMA writable_schema = ON');
        Db::pdo()->exec("UPDATE sqlite_master SET sql = 'CREATE VIRTUAL TABLE users USING nosuchmodule(id)', rootpage = 0 WHERE name = 'users'");
        Db::reset();
        Db::connect('sqlite:' . $file);
        $answer = $this->ask('GET', 'rbac');
        Assert::same([200, true, []], [$answer['http'], $answer['dbAvailable'] ?? null, $answer['users'] ?? null], (string) json_encode($answer));
        Assert::same(200, $this->ask('GET', 'schema')['http']);

        Db::reset();
        Db::connect('sqlite:' . $this->dir . '/empty.sqlite');
        Db::statement('CREATE TABLE t (id INTEGER)');
        Db::pdo()->exec('PRAGMA query_only = ON'); // a database this account may only read
        $answer = $this->ask('GET', 'rbac');
        Assert::same([200, [], []], [$answer['http'], $answer['roles'] ?? null, $answer['groups'] ?? null], (string) json_encode($answer));
    }

    /** `source` names the file to open: relative to the project, and the whole path outside it. */
    private function whereAnItemIs(): void
    {
        file_put_contents($this->dir . '/boot.php', "<?php\n\n\\Lyn\\Admin::register('inside', static fn (): int => 1);\n");
        require $this->dir . '/boot.php';
        \Lyn\Admin::register('outside', static fn (): int => 1);
        \Lyn\Admin::register('of-php', strlen(...));
        $sources = array_column($this->ask('GET', 'schema')['items'], 'source', 'id');
        Assert::same(['boot.php:3', \Lyn\Runtime\Path::slashes(__FILE__) . ':' . (__LINE__ - 3), ''], [$sources['registered:inside'], $sources['registered:outside'], $sources['registered:of-php']]);
    }
}

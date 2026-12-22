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
        'bodiesOfTheWrongShape', 'rolesAndGroupsThatAreGone', 'withoutADatabase', 'groupsNeverShareATab',
    ];

    private string $dir = '';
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
        $ns = 'Aa' . bin2hex(random_bytes(4));
        file_put_contents($this->dir . '/ui/pages/Index.lyn', "<?php\nnamespace {$ns}\\Ui\\Pages;\nfunction Index(): mixed { return <p>Home</p>; }\n");
        self::clear();
        Db::connect('sqlite::memory:');
        $this->app = (new App(new Project([$this->dir . '/ui' => $ns . '\Ui'], $this->dir . '/cache', $this->dir)))->hot();
        try {
            $this->$name();
        } finally {
            self::clear();
            exec('rm -rf ' . escapeshellarg($this->dir));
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
}

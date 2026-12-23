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
use Lyn\Dev\HmrBinary;
use Lyn\Http\App;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;

/**
 * Who may use the Admin Console's sign-in without a password (the quick sign-in list and POST api/dev-login), and
 * which hosts the console answers in development. The attacker here is a visitor of a tunnel (or a page after a DNS
 * rebinding): the connection comes from 127.0.0.1, and everything else is theirs to choose.
 */
final class AdminDevSignInTest
{
    /** @var list<string> a test each */
    public const CASES = [
        'theDeveloperMaySignInWithoutAPassword', 'aTunnelsVisitorMayNot', 'anAddressFromElsewhereTurnsItOff', 'theHostMustBeThisMachine',
        'thePeerMustBeThisMachine', 'aConfiguredLoginTurnsItOff', 'aPasswordKeepsTheHostCheckInDevelopment',
        'aPasswordOnAServerLeavesTheHostAlone', 'accessRulesAndHosts', 'changedAccountsAreSignedOut', 'wrongTypedIds',
        'behindTheHmrBinary', 'closedWhileTheDatabaseIsDown',
    ];

    private const PREFIX = AdminPanel::PREFIX;
    private const LOCAL = ['host' => 'localhost:8080'];
    private const CALL = ['x-lyn-admin' => '1', 'content-type' => 'application/json'];

    private string $dir = '';
    private Project $project;
    private int $adminId = 0;

    public function run(): void
    {
        foreach (self::CASES as $case) {
            $this->case($case);
        }
    }

    public function case(string $name): void
    {
        $this->dir = sys_get_temp_dir() . '/lyn_devsign_' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/ui/pages', 0777, true);
        $ns = 'Ds' . bin2hex(random_bytes(4)); // (PHP keeps a page's function for the rest of the process)
        file_put_contents($this->dir . '/ui/pages/index.lyn', "<?php\nnamespace {$ns}\\Ui\\Pages;\nfunction Index(): mixed\n{\n    return <p>Home</p>;\n}\n");
        $this->project = new Project([$this->dir . '/ui' => $ns . '\Ui'], $this->dir . '/cache', $this->dir);
        $server = $_SERVER;
        self::clear();
        Db::connect('sqlite::memory:');
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role');
        });
        $this->adminId = (int) Db::table('users')->insertGetId(['name' => 'Maya', 'email' => 'maya@example.com', 'password' => Auth::hash('s3cret-pass'), 'role' => 'admin']);
        try {
            $this->$name();
        } finally {
            $_SERVER = $server;
            Db::reset();
            self::clear();
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    private static function clear(): void
    {
        foreach (['LYN_ADMIN_PASSWORD', 'LYN_ADMIN_PASSWORD_HASH', 'LYN_ADMIN_EMAIL', 'LYN_ADMIN_USER', 'APP_ENV', AdminPanel::HOSTS_ENV] as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
        Env::reset();
        Auth::reset();
        Session::reset();
        \Lyn\Auth\RateLimiter::reset();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    /** @param array<string, string> $headers */
    private function devLogin(App $app, array $headers, mixed $id = null): Response
    {
        return $app->handle('POST', self::PREFIX . '/api/dev-login', self::CALL + $headers, (string) json_encode(['id' => $id ?? $this->adminId]));
    }

    /** @param array<string, string> $headers */
    private function refused(App $app, array $headers, string $why): void
    {
        $answer = $this->devLogin($app, $headers);
        Assert::true($answer->status === 403, "{$why}: dev-login answered {$answer->status} {$answer->body}");
        Assert::true(Session::get('_lyn_admin_auth') === null, "{$why}: and signed somebody in");
        Assert::notContains('maya@example.com', $app->handle('GET', self::PREFIX . '/login', $headers)->body, "{$why}: the login page lists accounts");
    }

    private function theDeveloperMaySignInWithoutAPassword(): void
    {
        foreach (['localhost', 'localhost:8080', 'LOCALHOST:8080', 'myapp.localhost:3000', '127.0.0.1', '127.0.0.1:8080', '127.1.2.3:80', '[::1]:8080', '[::1]'] as $host) {
            $app = (new App($this->project))->hot();
            Assert::contains('maya@example.com', $app->handle('GET', self::PREFIX, ['host' => $host])->body, $host);
            $answer = $this->devLogin($app, ['host' => $host, 'origin' => 'http://' . strtolower($host), 'sec-fetch-site' => 'same-origin']);
            Assert::same([200, 'Maya'], [$answer->status, json_decode($answer->body, true)['user']['name'] ?? null], $host . ' ' . $answer->body);
            Assert::same(200, $app->handle('GET', self::PREFIX . '/api/schema', self::CALL + ['host' => $host])->status);
            $app->handle('POST', self::PREFIX . '/api/logout', self::CALL + ['host' => $host]);
        }
    }

    /** Host, X-Forwarded-For and Origin as a tunnel's visitor sends them, in each configuration of the app */
    private function aTunnelsVisitorMayNot(): void
    {
        $name = 'evil.ngrok.app';
        $attack = ['host' => $name, 'x-forwarded-for' => '203.0.113.9', 'x-forwarded-proto' => 'https', 'origin' => "https://{$name}", 'sec-fetch-site' => 'same-origin'];
        foreach ([false, true] as $password) {
            foreach (['none', 'env', 'option'] as $allowed) {
                self::clear();
                if ($password) {
                    Env::set('LYN_ADMIN_PASSWORD', 'a-real-password');
                }
                if ($allowed === 'env') {
                    Env::set(AdminPanel::HOSTS_ENV, $name);
                }
                foreach (['hot', 'admin+hot', 'hot+admin'] as $how) {
                    $hosts = $allowed === 'option' ? [$name] : [];
                    $app = new App($this->project);
                    $app = match ($how) {
                        'hot' => $app->hot(),
                        'admin+hot' => $app->admin(allowedHosts: $hosts)->hot(),
                        'hot+admin' => $app->hot()->admin(allowedHosts: $hosts),
                    };
                    $case = ($password ? 'password' : 'no password') . ", allowed: {$allowed}, {$how}";
                    $this->refused($app, $attack, $case);
                    // A tunnel that rewrites Host (ngrok --host-header=localhost) still says who it forwards for
                    $this->refused($app, ['host' => 'localhost:8080', 'origin' => 'http://localhost:8080'] + $attack, "{$case}, Host rewritten");
                }
            }
        }
    }

    /** (LocalVisitorTest has every way to write one) */
    private function anAddressFromElsewhereTurnsItOff(): void
    {
        $app = (new App($this->project))->hot();
        foreach (['X-Forwarded-For', 'X-Real-IP', 'CF-Connecting-IP', 'True-Client-IP', 'X-Client-IP', 'X-Cluster-Client-IP', 'Fly-Client-IP'] as $header) {
            foreach ([$header, strtr($header, '-', '_'), strtr($header, '-', '.')] as $name) {
                foreach (['203.0.113.9', 'unknown', '127.0.0.1, 203.0.113.9'] as $value) {
                    $this->refused($app, self::LOCAL + [$name => $value], "{$name}: {$value}");
                }
            }
            Assert::same(200, $this->devLogin($app, self::LOCAL + [$header => '127.0.0.1'])->status, "{$header} of a local proxy");
            Session::reset();
        }
        foreach (['Forwarded' => 'for=203.0.113.9', 'X-Forwarded-Host' => 'evil.ngrok.app'] as $header => $value) {
            $this->refused($app, self::LOCAL + [$header => $value], $header);
        }
        Assert::same(200, $this->devLogin($app, self::LOCAL)->status, 'none of them: the developer');
    }

    private function theHostMustBeThisMachine(): void
    {
        Env::set(AdminPanel::HOSTS_ENV, 'myapp.test,box.example.com');
        $app = (new App($this->project))->hot();
        foreach (['myapp.test', 'myapp.test:8080', 'box.example.com', 'localhost.evil.com', 'notlocalhost', '127.0.0.1.nip.io', '192.168.1.20:8080', '10.0.0.1', '0.0.0.0', '[fe80::1]', '[::]', "local\xffhost", "localhost\0.evil.com"] as $host) {
            $this->refused($app, ['host' => $host], "Host '{$host}'");
        }
        Assert::same(200, $app->handle('GET', self::PREFIX . '/login', ['host' => 'myapp.test'])->status, 'an allowed name still gets the login page, with its form');
        $login = $app->handle('POST', self::PREFIX . '/api/login', self::CALL + ['host' => 'myapp.test'], '{"email":"maya@example.com","password":"s3cret-pass"}');
        Assert::same(200, $login->status, 'and signs in with the password: ' . $login->body);
    }

    private function thePeerMustBeThisMachine(): void
    {
        $app = (new App($this->project))->hot();
        foreach (['192.168.1.50', '203.0.113.9', 'fe80::1', '', '128.0.0.1', '127.0.0.1.evil', '1127.0.0.1'] as $peer) {
            $_SERVER['REMOTE_ADDR'] = $peer;
            $this->refused($app, self::LOCAL, "from '{$peer}'");
        }
        foreach (['127.0.0.1', '127.8.8.8', '::1', '::ffff:127.0.0.1'] as $peer) {
            $_SERVER['REMOTE_ADDR'] = $peer;
            Assert::same(200, $this->devLogin($app, self::LOCAL)->status, "from '{$peer}'");
            Session::reset();
        }
    }

    private function aConfiguredLoginTurnsItOff(): void
    {
        foreach (['LYN_ADMIN_PASSWORD', 'LYN_ADMIN_PASSWORD_HASH'] as $key) {
            Env::set($key, $key === 'LYN_ADMIN_PASSWORD' ? 'a-real-password' : password_hash('a-real-password', PASSWORD_DEFAULT));
            foreach ([(new App($this->project))->hot(), (new App($this->project))->admin()->hot(), (new App($this->project))->hot()->admin()] as $app) {
                $this->refused($app, self::LOCAL, $key);
            }
            $signIn = (new App($this->project))->hot()->handle('POST', self::PREFIX . '/api/login', self::CALL + self::LOCAL, '{"email":"admin","password":"a-real-password"}');
            Assert::same(200, $signIn->status, "{$key}: the password signs in: {$signIn->body}");
            self::clear();
        }
        Env::set('APP_ENV', 'production');
        $this->refused((new App($this->project))->admin(ability: 'admin'), self::LOCAL, 'production');
        $panel = new AdminPanel($this->project, allowLoopbackDev: true);
        Assert::same(403, $panel->handle(new Request('POST', self::PREFIX . '/api/dev-login', [], self::CALL + self::LOCAL, '{"id":1}', [], '127.0.0.1'), '127.0.0.1')->status, 'production, whatever the panel was told');
        self::clear();
        $rules = ['guard' => static fn (): bool => true, 'ability' => 'admin', 'authenticate' => static fn (): ?array => null];
        foreach ($rules as $rule => $value) {
            $this->refused((new App($this->project))->hot()->admin(...[$rule => $value]), self::LOCAL, $rule);
            $panel = new AdminPanel($this->project, ...[$rule => $value], allowLoopbackDev: true);
            Assert::same(403, $panel->handle(new Request('POST', self::PREFIX . '/api/dev-login', [], self::CALL + self::LOCAL, '{"id":1}', [], '127.0.0.1'), '127.0.0.1')->status, $rule);
        }
    }

    private function aPasswordKeepsTheHostCheckInDevelopment(): void
    {
        Env::set('LYN_ADMIN_PASSWORD', 'a-real-password');
        foreach ([(new App($this->project))->hot(), (new App($this->project))->admin()->hot(), (new App($this->project))->hot()->admin()] as $app) {
            foreach (['', '/login', '/api/schema', '/api/login'] as $path) {
                $answer = $app->handle($path === '/api/login' ? 'POST' : 'GET', self::PREFIX . $path, self::CALL + ['host' => 'rebound.example.com'], '{}');
                Assert::true($answer->status === 403, "{$path}: {$answer->status}");
                Assert::contains('rebound.example.com', $answer->body, 'the answer names the host to allow');
            }
            foreach (['localhost', 'app.localhost', '127.0.0.1:8080', '192.168.1.20:8080', '[::1]:80'] as $host) {
                Assert::same(200, $app->handle('GET', self::PREFIX . '/login', ['host' => $host])->status, $host);
            }
        }
        Env::set(AdminPanel::HOSTS_ENV, 'myapp.test');
        $app = (new App($this->project))->hot();
        Assert::same(200, $app->handle('GET', self::PREFIX . '/login', ['host' => 'myapp.test'])->status, 'an allowed name');
        Assert::same(200, $app->handle('GET', self::PREFIX . '/login', self::LOCAL)->status, 'and localhost stays');
        Assert::same(403, $app->handle('GET', self::PREFIX . '/login', ['host' => 'other.test'])->status);
    }

    /** In production (or staging, without hot()) the site is reached by its own name: nothing to set */
    private function aPasswordOnAServerLeavesTheHostAlone(): void
    {
        foreach (['production', 'staging'] as $env) {
            Env::set('APP_ENV', $env);
            Env::set('LYN_ADMIN_PASSWORD', 'a-real-password');
            $app = (new App($this->project))->admin();
            Assert::same(200, $app->handle('GET', self::PREFIX . '/login', ['host' => 'admin.acme.com'])->status, $env);
            Env::set(AdminPanel::HOSTS_ENV, 'admin.acme.com');
            Assert::same(200, $app->handle('GET', self::PREFIX . '/login', ['host' => 'admin.acme.com'])->status);
            Assert::same(403, $app->handle('GET', self::PREFIX . '/login', ['host' => 'other.acme.com'])->status, 'with names given, only those');
            self::clear();
        }
    }

    private function accessRulesAndHosts(): void
    {
        $app = (new App($this->project))->hot()->admin(ability: 'admin');
        Assert::same(200, $app->handle('GET', self::PREFIX . '/login', ['host' => 'myapp.test'])->status, "an ability is the app's own rule");
        $app = (new App($this->project))->hot()->admin(ability: 'admin', allowedHosts: ['myapp.test']);
        Assert::same(200, $app->handle('GET', self::PREFIX . '/login', ['host' => 'myapp.test'])->status);
        Assert::same(403, $app->handle('GET', self::PREFIX . '/login', ['host' => 'other.test'])->status);
    }

    /** The quick sign-in's session lasts as long as what let it in */
    private function changedAccountsAreSignedOut(): void
    {
        $schema = fn (): int => (new App($this->project))->hot()->handle('GET', self::PREFIX . '/api/schema', self::CALL + self::LOCAL)->status;
        $changes = [
            'demoted' => fn () => Db::table('users')->where('id', $this->adminId)->update(['role' => 'member']),
            'deleted' => fn () => Db::table('users')->where('id', $this->adminId)->delete(),
            'a new password' => fn () => Db::table('users')->where('id', $this->adminId)->update(['password' => Auth::hash('another-pass')]),
            'a password configured' => fn () => Env::set('LYN_ADMIN_PASSWORD', 'a-real-password'),
        ];
        foreach ($changes as $what => $change) {
            self::clear();
            Db::table('users')->where('id', $this->adminId)->delete();
            Db::table('users')->insert(['id' => $this->adminId, 'name' => 'Maya', 'email' => 'maya@example.com', 'password' => Auth::hash('s3cret-pass'), 'role' => 'admin']);
            Assert::same(200, $this->devLogin((new App($this->project))->hot(), self::LOCAL)->status);
            Assert::same(200, $schema(), $what);
            $change();
            Assert::same(401, $schema(), $what . ': signed out');
        }
        // Accounts that aren't in the users table (accountsResolver) have nothing to compare
        self::clear();
        Auth::configure(accountsResolver: static fn (): array => [['id' => 'ext-7', 'name' => 'Ext', 'role' => 'owner'], 'junk', ['id' => 'ext-8', 'role' => 'member']]);
        Assert::same(200, $this->devLogin((new App($this->project))->hot(), self::LOCAL, 'ext-7')->status);
        Assert::same(200, $schema());
        Env::set('LYN_ADMIN_PASSWORD', 'a-real-password');
        Assert::same(401, $schema(), 'until a password is asked for');
    }

    private function wrongTypedIds(): void
    {
        $app = (new App($this->project))->hot();
        foreach (['', '{', 'null', '[]', '{"id":null}', '{"id":""}', '{"id":["1"]}', '{"id":{"a":1}}', '{"id":true}', '"1"'] as $body) {
            $answer = $app->handle('POST', self::PREFIX . '/api/dev-login', self::CALL + self::LOCAL, $body);
            Assert::true(in_array($answer->status, [400, 422], true) && is_string(json_decode($answer->body, true)['error'] ?? null), "{$body}: {$answer->status} {$answer->body}");
        }
        Assert::same(403, $this->devLogin($app, self::LOCAL, 999)->status, 'no such account');
        Assert::same(200, $this->devLogin($app, self::LOCAL, (string) $this->adminId)->status, 'an id as text is the same account');
    }

    /** Whether the app has accounts can't be told then: "none" would open the console to whoever asks */
    private function closedWhileTheDatabaseIsDown(): void
    {
        Session::put('_lyn_admin_auth', ['id' => $this->adminId, 'name' => 'Maya', 'email' => 'maya@example.com', 'role' => 'admin']);
        Db::register('sqlite:' . $this->dir . '/ui/pages/index.lyn/app.sqlite'); // (below a file: can't be opened)
        $app = (new App($this->project))->hot();
        $log = $this->dir . '/errors.log';
        $before = ini_set('error_log', $log);
        try {
            foreach (['GET /api/schema', 'GET /api/me', 'POST /api/invoke', 'POST /api/login'] as $call) {
                [$method, $path] = explode(' ', $call);
                $answer = $app->handle($method, self::PREFIX . $path, self::CALL + self::LOCAL, '{"email":"maya@example.com","password":"s3cret-pass","fn":"x"}');
                Assert::same(503, $answer->status, "{$call}: {$answer->body}");
                Assert::contains("The database can't be reached", $answer->body, $call);
                Assert::notContains('SQLSTATE', $answer->body, $call);
            }
            $page = $app->handle('GET', self::PREFIX, self::LOCAL);
            Assert::same(403, $page->status, $page->body);
            Assert::contains('The database can&#039;t be reached', $page->body);
            Assert::notContains('SQLSTATE', $page->body);
            Assert::same(200, $app->handle('GET', self::PREFIX . '/login', self::LOCAL)->status, 'the sign-in page itself');
            Assert::same(403, $this->devLogin($app, self::LOCAL)->status);

            // What doesn't need the accounts goes on: a password of its own, or the app's choice to ask for none
            $open = (new App($this->project))->hot()->admin(requireLogin: false)->handle('GET', self::PREFIX . '/api/schema', self::CALL + self::LOCAL);
            Assert::same(200, $open->status, $open->body);
            putenv('LYN_ADMIN_PASSWORD=long-enough-password');
            Env::reset();
            $app = (new App($this->project))->hot();
            Assert::same(401, $app->handle('GET', self::PREFIX . '/api/schema', self::CALL + self::LOCAL)->status);
            Assert::same(200, $app->handle('POST', self::PREFIX . '/api/login', self::CALL + self::LOCAL, '{"email":"admin","password":"long-enough-password"}')->status);
            $open = $app->handle('GET', self::PREFIX . '/api/schema', self::CALL + self::LOCAL);
            Assert::same(200, $open->status, $open->body);
        } finally {
            ini_set('error_log', (string) $before);
        }
    }

    /** lyn-hmr passes every request on, and says for whom: X-Forwarded-For has one address, a tunnel's visitor's too */
    private function behindTheHmrBinary(): void
    {
        $saved = getenv(HmrBinary::PROXY_ENV);
        $ask = function (string $visitor): string {
            $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8080', 'HTTP_X_FORWARDED_FOR' => $visitor, 'HTTP_X_FORWARDED_HOST' => 'localhost:8080',
                'HTTP_X_FORWARDED_PROTO' => 'http'] + array_filter($_SERVER, static fn (int|string $key): bool => !str_starts_with((string) $key, 'HTTP_'), ARRAY_FILTER_USE_KEY);
            HmrBinary::trustProxiedClient();
            $request = \Lyn\Runtime\RpcRequest::fromGlobals(100);
            $status = $this->devLogin((new App($this->project))->hot(), $request->headers)->status;
            Session::reset();
            return $status . ' ' . $_SERVER['REMOTE_ADDR'];
        };
        try {
            putenv(HmrBinary::PROXY_ENV . '=1');
            Assert::same('200 127.0.0.1', $ask('127.0.0.1'), "the developer's browser");
            Assert::same('200 ::1', $ask('::1'));
            Assert::same('403 203.0.113.9', $ask('203.0.113.9'), "a tunnel's visitor, or somebody on the network");
            Assert::same('403 ', $ask('unknown'), 'one who hides the address');
            putenv(HmrBinary::PROXY_ENV);
            Assert::same('403 127.0.0.1', $ask('203.0.113.9'), 'without the binary the header still counts against the visitor');
        } finally {
            putenv($saved === false ? HmrBinary::PROXY_ENV : HmrBinary::PROXY_ENV . '=' . $saved);
        }
    }
}

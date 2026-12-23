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
use Lyn\Dev\Studio;
use Lyn\Http\App;
use Lyn\Http\LocalVisitor;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;

/**
 * Who counts as the developer at this computer. A tunnel (ngrok, cloudflared, a forwarded port) connects from
 * 127.0.0.1 for visitors anywhere: they must not get Studio, the Admin Console without a password, or its quick
 * sign-in.
 */
final class LocalVisitorTest
{
    /** What visitors of a tunnel send: its own name, or the Host rewritten to localhost, with each kind of header */
    private const TUNNELS = [
        'its own name' => ['host' => 'abc.example-tunnel.dev', 'x-forwarded-for' => '203.0.113.9', 'origin' => 'https://abc.example-tunnel.dev'],
        'Host rewritten' => ['host' => 'localhost:8080', 'x-forwarded-for' => '203.0.113.9'],
        'a visitor who says 127.0.0.1' => ['host' => 'localhost', 'x-forwarded-for' => '127.0.0.1, 203.0.113.9'],
        'IPv6' => ['host' => 'localhost', 'x-forwarded-for' => '2001:db8::7'],
        'X-Real-IP' => ['host' => 'localhost', 'x-real-ip' => '203.0.113.9'],
        'CF-Connecting-IP' => ['host' => '127.0.0.1:8080', 'cf-connecting-ip' => '203.0.113.9'],
        'True-Client-IP' => ['host' => 'localhost', 'true-client-ip' => '203.0.113.9'],
        'X-Client-IP' => ['host' => 'localhost', 'x-client-ip' => '203.0.113.9'],
        'X-Cluster-Client-IP' => ['host' => 'localhost', 'x-cluster-client-ip' => '203.0.113.9'],
        'Fly-Client-IP' => ['host' => 'localhost', 'fly-client-ip' => '203.0.113.9'],
        'X-Original-Forwarded-For' => ['host' => 'localhost', 'x-original-forwarded-for' => '203.0.113.9'],
        'Fastly-Client-IP' => ['host' => 'localhost', 'fastly-client-ip' => '203.0.113.9'],
        'X_Envoy.Connecting IP, another spelling' => ['host' => 'localhost', 'x_envoy.connecting_ip' => '203.0.113.9'],
        'a tunnel in front of a local proxy' => ['host' => 'localhost', 'x-forwarded-for' => '203.0.113.9:4000, 127.0.0.1'],
        'Forwarded after a quote the visitor left open' => ['host' => 'localhost', 'forwarded' => 'for="127.0.0.1:, for="203.0.113.9:4711";host="localhost:8080"'],
        'the same with a bracket' => ['host' => 'localhost', 'forwarded' => 'for="[::1], for="[2001:db8::7]:4711"'],
        'the same without quotes of its own' => ['host' => 'localhost', 'forwarded' => 'for="127.0.0.1:, for=203.0.113.9'],
        'text after an address in Forwarded' => ['host' => 'localhost', 'forwarded' => 'for=127.0.0.1 evil'],
        'text after an address in quotes' => ['host' => 'localhost', 'forwarded' => 'for="127.0.0.1"x'],
        'a quote that isn\'t closed' => ['host' => 'localhost', 'forwarded' => 'for="127.0.0.1'],
        'an open quote around the proxy\'s own' => ['host' => 'localhost', 'forwarded' => 'for=127.0.0.1;ext="a, for=203.0.113.9'],
        'for= after a space' => ['host' => 'localhost', 'forwarded' => 'proto=https for=203.0.113.9'],
        'for= that isn\'t in front' => ['host' => 'localhost', 'forwarded' => 'proto=https;by=127.0.0.1; for=203.0.113.9'],
        'for= without an address' => ['host' => 'localhost', 'forwarded' => 'for='],
        'for= with an empty text' => ['host' => 'localhost', 'forwarded' => 'for=""'],
        'no pairs' => ['host' => 'localhost', 'forwarded' => '127.0.0.1'],
        'an open quote in X-Forwarded-For' => ['host' => 'localhost', 'x-forwarded-for' => '"127.0.0.1'],
        'a quote at its end' => ['host' => 'localhost', 'x-forwarded-for' => '127.0.0.1"'],
        'an open quote around a name' => ['host' => 'localhost', 'x-forwarded-host' => '"localhost'],
        'more than an address' => ['host' => 'localhost', 'x-forwarded-for' => '127.0.0.1:80 203.0.113.9'],
        'Forwarded' => ['host' => 'localhost', 'forwarded' => 'for=127.0.0.1, for="[2001:db8::7]:4711";proto=https'],
        'an address it hides' => ['host' => 'localhost', 'x-forwarded-for' => 'unknown'],
        'only the name' => ['host' => 'localhost', 'x-forwarded-host' => 'abc.example-tunnel.dev'],
        'only the name, in Forwarded' => ['host' => 'localhost', 'forwarded' => 'proto=https;Host="abc.example-tunnel.dev:443"'],
    ];

    private const LOCAL = [
        'localhost' => ['host' => 'localhost:8080', 'origin' => 'http://localhost:8080', 'sec-fetch-site' => 'same-origin'],
        '127.0.0.1' => ['host' => '127.0.0.1:8080'],
        '[::1]' => ['host' => '[::1]:8080'],
        'app.localhost' => ['host' => 'app.localhost'],
        'no Host' => [],
        'behind lyn-hmr' => ['host' => 'localhost:8080', 'x-forwarded-for' => '127.0.0.1', 'x-forwarded-host' => 'localhost:8080', 'x-forwarded-proto' => 'http'],
        'a local proxy' => ['host' => 'localhost', 'forwarded' => 'for="[::1]:4711";proto=http;host=localhost:8080', 'x-real-ip' => '::1'],
        'Forwarded in every way it may be written' => ['host' => 'localhost', 'forwarded' => 'ext="a\\"b, for=203.0.113.9";FOR = "127.0.0.\\1" , ,for=[::1]:80;by=203.0.113.9;'],
        'quotes in pairs' => ['host' => 'localhost', 'x-forwarded-for' => '"127.0.0.1", "[::1]:80"', 'x-forwarded-host' => '"localhost:8080"'],
        'an empty header' => ['host' => 'localhost', 'x-forwarded-for' => ''],
    ];

    /** @var list<string> */
    private array $dirs = [];

    private ?Project $project = null;

    public function run(): void
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? null;
        $path = [getenv('LYN_HMR_BIN'), getenv('LYN_ADMIN_HOSTS')];
        try {
            Env::reset();
            $this->testAddressesAndHosts();
            $this->testHeadersUnderEveryName();
            $this->testQuickSignInIsOnlyForThisComputer();
            $this->testQuickSignInIsOffWhenSomethingElseDecides();
            $this->testQuickSessionsStayHere();
            $this->testConsoleWithoutAPasswordStaysHere();
            $this->testStudioStaysHere();
            $this->testTrustedProxiesDontMakeVisitorsLocal();
            $this->testNamesThatAreNotText();
            $this->testRealRequests();
            $this->testAnOlderHmrBinaryIsNotUsed();
        } finally {
            putenv($path[0] === false ? 'LYN_HMR_BIN' : 'LYN_HMR_BIN=' . $path[0]);
            putenv($path[1] === false ? 'LYN_ADMIN_HOSTS' : 'LYN_ADMIN_HOSTS=' . $path[1]);
            if ($remote === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $remote;
            }
            Env::reset();
            Db::reset();
            Auth::reset();
            Session::reset();
            foreach ($this->dirs as $dir) {
                foreach (glob($dir . '/{,ui/,ui/Pages/}*.*', GLOB_BRACE) ?: [] as $file) {
                    is_file($file) && unlink($file);
                }
            }
        }
    }

    private function testAddressesAndHosts(): void
    {
        foreach (['127.0.0.1', '127.8.9.10', '::1', '0:0:0:0:0:0:0:1', '::ffff:127.0.0.1', ' 127.0.0.1 ', 'localhost'] as $ip) {
            Assert::true(LocalVisitor::isLoopback($ip), "{$ip} is this computer");
        }
        foreach (['', '128.0.0.1', '10.0.0.1', '0.0.0.0', '::', '::2', '::ffff:10.0.0.1', '2001:db8::1', '127.0.0.1.evil.test', '127.1', '2130706433', 'unknown'] as $ip) {
            Assert::same(false, LocalVisitor::isLoopback($ip), "'{$ip}' isn't");
        }
        foreach (['localhost', 'LOCALHOST:8080', 'a.localhost', '127.0.0.1:80', '[::1]', '[::1]:80', '::1'] as $host) {
            Assert::true(LocalVisitor::isLocalHost($host), "{$host} names this computer");
        }
        $app = $this->app();
        // The last ones: a browser sends none of these, and what a server in between makes of them isn't known
        $odd = ['[::1].evil.test', '[::1]evil.test', '[::1]:80x', '[127.0.0.1]', 'localhost:80evil.test', 'localhost:80:80', '127.0.0.1:80@evil.test', 'user:pw@localhost',
            'localhost:abc', 'localhost/x', 'localhost.', '.localhost', '*.localhost', 'a b.localhost', "localhost\n"];
        foreach (['', ':80', '[]', '[::1', 'evil.test', 'localhost.evil.test', 'evillocalhost', 'localhost@evil.test', '192.168.1.5', '0.0.0.0', '[2001:db8::1]', ...$odd] as $host) {
            Assert::same(false, LocalVisitor::isLocalHost($host), "{$host} doesn't");
        }
        foreach ($odd as $host) {
            $this->session();
            Assert::same(403, $this->quickSignIn($app, ['host' => $host])->status, "quick sign-in at {$host}");
            Assert::same(403, $app->handle('GET', Studio::PREFIX . '/api/overview', ['host' => $host])->status, "Studio at {$host}");
        }
        // Headers never make someone who connects from elsewhere local
        Assert::same(false, LocalVisitor::isLocal('192.168.1.20', ['x-forwarded-for' => '127.0.0.1', 'host' => 'localhost']));
        Assert::same(false, LocalVisitor::isLocal('', []), 'lyn-hmr gave no address');
    }

    private function testHeadersUnderEveryName(): void
    {
        foreach (self::TUNNELS as $case => $headers) {
            Assert::true(LocalVisitor::remoteHeader($headers) !== null, "a tunnel's visitor: {$case}");
            Assert::same(false, LocalVisitor::isLocal('127.0.0.1', $headers), $case);
        }
        foreach (self::LOCAL as $case => $headers) {
            Assert::same(null, LocalVisitor::remoteHeader($headers), "at this computer: {$case}");
            Assert::true(LocalVisitor::isLocal('::1', $headers), $case);
        }
        // The same name in $_SERVER: the visitor's X_Forwarded_For replaced the tunnel's
        Assert::same('X-Forwarded-For: 203.0.113.9', LocalVisitor::remoteHeader(
            ['x-forwarded-for' => '127.0.0.1'],
            ['X-Forwarded-For' => '203.0.113.9', 'X_Forwarded_For' => '127.0.0.1'],
        ));
        Assert::same('X-Real-Ip: 203.0.113.9', LocalVisitor::remoteHeader(['X_REAL_IP' => '203.0.113.9']));
        Assert::same('X-Forwarded-For: 203.0.113.9', LocalVisitor::remoteHeader([], ['X.Forwarded.For' => '203.0.113.9']));
        Assert::true(LocalVisitor::remoteHeader([], [' cX-Forwarded-For' => '127.0.0.1']) !== null, 'glued to a folded line');
        Assert::true(LocalVisitor::remoteHeader([], ['X-AX-Forwarded-For' => '203.0.113.9']) !== null, 'glued to a line without a colon');
        Assert::same(null, LocalVisitor::remoteHeader([], ['X-AX-Forwarded-For' => '127.0.0.1']));
        // The name the app is known by, passed on by a local proxy
        Assert::same(null, LocalVisitor::remoteHeader(['host' => 'myapp.test', 'x-forwarded-host' => 'myapp.test:443']));
        Assert::true(LocalVisitor::remoteHeader(['x-forwarded-host' => 'no name']) !== null, 'nor a name, and no Host to compare it with');
        Assert::same(null, LocalVisitor::remoteHeader(['x-forwarded-for' => ['203.0.113.9'], 'x-forwarded-proto' => 'https']), 'not a value');
        Assert::same('', LocalVisitor::reason([]));
        Assert::contains('gave another host name or hid the address', LocalVisitor::reason(['x-forwarded-for' => 'unknown']), 'as lyn-hmr says it');
        Assert::contains('(X-Forwarded-For: 203.0.113.9)', LocalVisitor::reason(['x-forwarded-for' => '203.0.113.9']));
        Assert::true(strlen(LocalVisitor::reason(['x-forwarded-for' => str_repeat('9', 5000)])) < 300);
    }

    private function testQuickSignInIsOnlyForThisComputer(): void
    {
        $app = $this->app();
        foreach (self::LOCAL as $case => $headers) {
            $this->session();
            Assert::contains('maya@example.com', $app->handle('GET', AdminPanel::PREFIX . '/login', $headers)->body, "listed: {$case}");
            Assert::same(200, $this->quickSignIn($app, $headers)->status, $case);
        }
        foreach ([[], ['LYN_ADMIN_HOSTS' => 'abc.example-tunnel.dev, evil.test']] as $env) {
            foreach ($env as $name => $value) {
                Env::set($name, $value); // what the refusal of an unknown Host suggests
            }
            foreach (self::TUNNELS + ['DNS rebinding' => ['host' => 'evil.test'], 'a LAN name' => ['host' => '192.168.1.5']] as $case => $headers) {
                $this->session();
                Assert::true(!str_contains($app->handle('GET', AdminPanel::PREFIX . '/login', $headers)->body, 'maya@example.com'), "not listed: {$case}");
                Assert::same(403, $this->quickSignIn($app, $headers)->status, $case);
                Assert::same(false, Session::has('_lyn_admin_auth'), "no session: {$case}");
            }
        }
        // The developer at a name of their own is told where it works; nobody else is
        Env::set('LYN_ADMIN_HOSTS', 'myapp.test,abc.example-tunnel.dev');
        $hint = '"openAtLocalhost":true'; // (what the page shows for it: SharedPagesTest)
        Assert::contains($hint, $app->handle('GET', AdminPanel::PREFIX . '/login', ['host' => 'myapp.test'])->body);
        foreach ([self::LOCAL['localhost'], ['host' => 'myapp.test', 'x-forwarded-for' => '203.0.113.9']] as $headers) {
            Assert::true(!str_contains($app->handle('GET', AdminPanel::PREFIX . '/login', $headers)->body, $hint));
        }
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        Assert::same(403, $this->quickSignIn($app, ['host' => 'localhost', 'x-forwarded-for' => '127.0.0.1'])->status, 'from the network');
        unset($_SERVER['REMOTE_ADDR']);
        Env::reset();
    }

    private function testQuickSignInIsOffWhenSomethingElseDecides(): void
    {
        $app = $this->app();
        foreach (['LYN_ADMIN_PASSWORD' => 'supersecret', 'LYN_ADMIN_PASSWORD_HASH' => password_hash('supersecret', PASSWORD_BCRYPT, ['cost' => 4])] as $name => $value) {
            Env::set($name, $value);
            foreach (self::LOCAL + self::TUNNELS as $case => $headers) {
                $this->session();
                Assert::true(!str_contains($app->handle('GET', AdminPanel::PREFIX . '/login', $headers)->body, 'maya@example.com'), "{$name}: {$case}");
                Assert::same(403, $this->quickSignIn($app, $headers)->status, "{$name}: {$case}");
            }
            // The password itself still works, through a tunnel too once its name is allowed: a password doesn't switch
            // the Host check off while the app is developed
            $refused = $this->post($app, 'login', self::TUNNELS['its own name'], ['email' => 'admin', 'password' => 'supersecret']);
            Assert::same(403, $refused->status, $name);
            Assert::contains('does not answer to Host', $refused->body);
            Env::set('LYN_ADMIN_HOSTS', 'abc.example-tunnel.dev');
            $signIn = $this->post($app, 'login', self::TUNNELS['its own name'], ['email' => 'admin', 'password' => 'supersecret']);
            Assert::same(200, $signIn->status, "{$name}: {$signIn->body}");
            Assert::same(200, $this->schema($app, self::TUNNELS['its own name'])->status);
            Env::reset();
        }
        Env::set('APP_ENV', 'production');
        $this->session();
        Assert::same(403, $this->quickSignIn($app, self::LOCAL['localhost'])->status, 'production');
        Env::reset();
    }

    private function testQuickSessionsStayHere(): void
    {
        $app = $this->app();
        $this->session();
        Assert::same(200, $this->quickSignIn($app, self::LOCAL['localhost'])->status);
        Assert::same(200, $this->schema($app, self::LOCAL['localhost'])->status);
        $kept = Session::all();

        Assert::same(403, $this->schema($app, self::TUNNELS['Host rewritten'])->status, 'its cookie used elsewhere');
        $this->session($kept);
        Env::set('LYN_ADMIN_PASSWORD', 'supersecret');
        Assert::same(401, $this->schema($app, self::LOCAL['localhost'])->status, 'a password was set since');
        Assert::same(false, Session::has('_lyn_admin_auth'), 'and the session is over');
        Env::reset();

        // One that 0.13.0 gave to a visitor of a tunnel has no mark, and doesn't outlive the update
        $this->session(array_diff_key($kept, ['_lyn_admin_auth_mark' => 1]));
        Assert::same(401, $this->schema($app, self::LOCAL['localhost'])->status, 'from before quick sessions were marked');

        // An authenticator's session has no mark either, and stays
        $own = (new App($this->project()))->admin(authenticate: static fn (string $user, string $password): bool => $password === 'pw');
        $this->session();
        Assert::same(200, $this->post($own, 'login', self::LOCAL['localhost'], ['email' => 'ops', 'password' => 'pw'])->status);
        Assert::same(200, $this->schema($own, self::LOCAL['localhost'])->status);
        Assert::same(200, $this->schema($own, self::TUNNELS['its own name'])->status);
        $this->session();
    }

    private function testConsoleWithoutAPasswordStaysHere(): void
    {
        Db::reset();
        $this->session();
        $app = (new App($this->project()))->hot();
        foreach (self::LOCAL as $case => $headers) {
            Assert::same(200, $this->schema($app, $headers)->status, $case);
        }
        foreach (self::TUNNELS as $case => $headers) {
            Assert::same(403, $this->schema($app, $headers)->status, $case);
        }
        Env::set('LYN_ADMIN_HOSTS', 'abc.example-tunnel.dev,myapp.test');
        $refused = $this->schema($app, self::TUNNELS['its own name']);
        Assert::same(403, $refused->status, "an allowed name isn't an allowed visitor");
        Assert::contains('X-Forwarded-For: 203.0.113.9', $refused->body);
        Assert::same(200, $this->schema($app, ['host' => 'myapp.test'])->status, 'a name from /etc/hosts still works');
        Env::reset();
    }

    private function testStudioStaysHere(): void
    {
        $app = (new App($this->project()))->hot();
        $studio = static fn (App $app, array $headers): Response => $app->handle('GET', Studio::PREFIX . '/api/overview', $headers + ['x-lyn-studio' => '1']);
        foreach (self::LOCAL as $case => $headers) {
            Assert::same(200, $studio($app, $headers)->status, $case);
        }
        Env::set('LYN_STUDIO_HOSTS', 'abc.example-tunnel.dev,myapp.test');
        foreach (self::TUNNELS as $case => $headers) {
            Assert::same(403, $studio($app, $headers)->status, $case);
        }
        Assert::contains('X-Real-Ip: 203.0.113.9', $studio($app, self::TUNNELS['X-Real-IP'])->body, 'says why');
        Assert::same(200, $studio($app, ['host' => 'myapp.test', 'x-forwarded-for' => '127.0.0.1', 'x-forwarded-host' => 'myapp.test'])->status, 'behind a local proxy');
        Env::reset();
        // A guard decides on its own
        $guarded = (new App($this->project()))->studio(guard: static fn (): bool => true);
        Assert::same(200, $studio($guarded, self::TUNNELS['its own name'])->status);
    }

    /** Whom the app trusts to name its visitors (trustProxies()) says nothing about who the developer is. */
    private function testTrustedProxiesDontMakeVisitorsLocal(): void
    {
        Request::trustProxies(['192.168.0.0/16', '127.0.0.1']);
        try {
            foreach ([$this->app(), (new App($this->project()))->hot()] as $i => $app) {
                if ($i === 1) {
                    Db::reset(); // no users table: the console asks for no sign-in
                }
                $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
                $_SERVER['HTTP_X_FORWARDED_FOR'] = '127.0.0.1';
                Assert::same('127.0.0.1', Request::clientIp(), 'the app believes it');
                $headers = ['host' => 'localhost', 'x-forwarded-for' => '127.0.0.1'];
                $this->session();
                Assert::same(403, $app->handle('GET', Studio::PREFIX . '/api/overview', $headers + ['x-lyn-studio' => '1'])->status, 'Studio does not');
                Assert::same(403, $this->schema($app, $headers)->status, 'nor does the console');
                Assert::same(403, $this->quickSignIn($app, $headers)->status);
                // Behind a trusted proxy on this computer it is still the visitor's address that counts
                $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
                $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
                Assert::same(403, $this->quickSignIn($app, ['host' => 'localhost', 'x-forwarded-for' => '203.0.113.9'])->status);
            }
        } finally {
            unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
            Request::resetTrustedProxies();
        }
    }

    /** Header values are bytes: one that isn't UTF-8, or has a NUL, is refused with an answer that is still JSON. */
    private function testNamesThatAreNotText(): void
    {
        $junk = ["\xff\xfe", "localhost\xff", "localhost\0", "\0", "loc\0alhost", "\xe2\x98", "\u{202e}localhost", '<script>', "a b", str_repeat('a', 9000)];
        foreach ($junk as $value) {
            foreach (['host' => ['host' => $value], 'origin' => ['host' => 'localhost', 'origin' => "http://{$value}"], 'sec-fetch-site' => ['host' => 'localhost', 'sec-fetch-site' => $value],
                'x-forwarded-for' => ['host' => 'localhost', 'x-forwarded-for' => $value], 'x-forwarded-host' => ['host' => 'localhost', 'x-forwarded-host' => $value]] as $name => $headers) {
                $shown = "{$name}: " . rawurlencode(substr($value, 0, 40));
                $app = $this->app();
                $quick = $this->quickSignIn($app, $headers);
                Db::reset(); // the console asks for no sign-in then
                $answers = [
                    'quick sign-in' => $quick,
                    'Studio' => $app->handle('GET', Studio::PREFIX . '/api/overview', $headers + ['x-lyn-studio' => '1']),
                    'a change in Studio' => $app->handle('POST', Studio::PREFIX . '/api/cache/flush', $headers + ['x-lyn-studio' => '1'], '{}'),
                    'the console' => $this->schema($app, $headers),
                ];
                foreach ($answers as $what => $answer) {
                    Assert::same(403, $answer->status, "{$what}, {$shown}: {$answer->body}");
                    Assert::true(is_string(json_decode($answer->body, true)['error'] ?? null), "{$what}, {$shown}: '{$answer->body}'");
                }
            }
        }
    }

    /**
     * Over a socket, to the server `lyn serve` starts: the headers PHP's server reads differently from what was sent.
     */
    private function testRealRequests(): void
    {
        $dir = $this->dir();
        $this->files($dir);
        $port = HmrBinary::freePort();
        // As behind lyn-hmr, which connects from this computer and says who for in X-Forwarded-For
        foreach (['polling' => [], 'behind lyn-hmr' => [HmrBinary::PROXY_ENV => '1']] as $mode => $env) {
            $server = proc_open([Assert::php(), dirname(__DIR__) . '/bin/lyn', 'serve', $dir, "--port={$port}", '--poll'],
                [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir, $env + getenv());
            Assert::true(is_resource($server));
            try {
                $status = static fn (string ...$headers): int => (int) (explode(' ', self::raw($port, $headers))[1] ?? 0);
                for ($i = 0; $i < 100 && $status() === 0; $i++) {
                    usleep(100_000);
                }
                $forwarded = $mode === 'polling' ? [] : ['X-Forwarded-For: 127.0.0.1'];
                Assert::same(200, $status(...$forwarded), "{$mode}: the developer");
                foreach (['X_Forwarded_For', 'X.Forwarded.For', 'x-forwarded_for'] as $name) {
                    Assert::same(403, $status('X-Forwarded-For: 203.0.113.9', "{$name}: 127.0.0.1"), "{$mode}: {$name} last");
                    Assert::same(403, $status("{$name}: 127.0.0.1", 'X-Forwarded-For: 203.0.113.9'), "{$mode}: {$name} first");
                }
                foreach (['X-Forwarded-For', 'X-Real-IP', 'Forwarded'] as $name) {
                    [$here, $there] = $name === 'Forwarded' ? ['for=127.0.0.1', 'for=203.0.113.9'] : ['127.0.0.1', '203.0.113.9'];
                    foreach ([[$here, $there], [$there, $here]] as [$first, $last]) {
                        Assert::same(403, $status(...($name === 'X-Forwarded-For' ? [] : $forwarded), ...["{$name}: {$first}", "{$name}: {$last}"]), "{$mode}: {$name} twice, {$first} first");
                    }
                }
                if ($mode !== 'polling') {
                    // What sign-in attempts are counted by: not an address the visitor chose
                    foreach (['X_Forwarded_For', 'X.Forwarded.For'] as $name) {
                        Assert::contains('from .', self::raw($port, ['X-Forwarded-For: 203.0.113.9', "{$name}: 9.9.9.9"], '/'), $name);
                    }
                    Assert::contains('from 203.0.113.9.', self::raw($port, ['X-Forwarded-For: 203.0.113.9'], '/'));
                }
                Assert::same(403, $status('X-A: b', ' c', 'X-Forwarded-For: 203.0.113.9'), "{$mode}: after a folded line");
                Assert::same(403, $status('X-A', 'X-Forwarded-For: 203.0.113.9'), "{$mode}: after a line without a colon");
            } finally {
                proc_terminate($server);
                proc_close($server);
            }
            $port = HmrBinary::freePort();
        }
    }

    /**
     * @param list<string> $headers header lines, sent as they are
     * @return string the answer, '' without one
     */
    private static function raw(int $port, array $headers, string $path = Studio::PREFIX . '/api/overview'): string
    {
        $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $error, 1);
        if ($socket === false) {
            return '';
        }
        stream_set_timeout($socket, 10);
        fwrite($socket, implode("\r\n", ["GET {$path} HTTP/1.1", "Host: localhost:{$port}", 'X-Lyn-Studio: 1', 'Connection: close', ...$headers]) . "\r\n\r\n");
        $answer = (string) stream_get_contents($socket);
        fclose($socket);
        return $answer;
    }

    private function testAnOlderHmrBinaryIsNotUsed(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return; // the stand-in binary is a shell script
        }
        $dir = $this->dir();
        $binary = "{$dir}/lyn-hmr.sh";
        foreach (['v0.13.0 (protocol 1)' => false, 'v0.13.1 (protocol 2)' => false, 'v0.14.0 (protocol 3)' => true, 'v9 (protocol 10)' => true, 'something else' => false] as $version => $names) {
            file_put_contents($binary, "#!/bin/sh\necho 'lyn-hmr {$version}'\n");
            chmod($binary, 0755);
            Assert::same($names, HmrBinary::isCurrent($binary), $version);
        }
        file_put_contents($binary, "#!/bin/sh\nexit 126\n");
        putenv('LYN_HMR_BIN');
        Assert::same("{$binary} doesn't run on this machine, so it isn't used: pages poll for changes. Update it with `lyn hmr install`.", HmrBinary::problem($binary));
        // `lyn serve` says so and polls
        file_put_contents($binary, "#!/bin/sh\necho 'lyn-hmr v0.13.0 (protocol 1)'\n");
        $port = HmrBinary::freePort();
        $this->files($dir);
        $command = [Assert::php(), dirname(__DIR__) . '/bin/lyn', 'serve', $dir, '--host=0.0.0.0', "--port={$port}"];
        $server = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir, ['LYN_HMR_BIN' => $binary] + getenv());
        Assert::true(is_resource($server));
        $out = '';
        while (!str_contains($out, 'Press Ctrl+C') && ($line = fgets($pipes[1])) !== false) {
            $out .= $line;
        }
        for ($i = 0; $i < 100 && self::raw($port, []) === ''; $i++) {
            usleep(100_000); // it stops its PHP server too, once that one runs
        }
        proc_terminate($server);
        proc_close($server);
        Assert::contains('hot reloading: polling', $out);
        Assert::contains("{$binary} is older than this Lyn", $out);
        Assert::contains('LYN_HMR_BIN names it', $out);
        Assert::contains("Lyn Admin UI:  http://localhost:{$port}/", $out, 'where the quick sign-in works');
    }

    /** @param array<string, mixed> $values */
    private function session(array $values = []): void
    {
        Session::reset();
        Session::useMemory(true);
        Auth::clearCache();
        foreach ($values as $name => $value) {
            Session::put($name, $value);
        }
    }

    /** @param array<string, string> $headers */
    private function quickSignIn(App $app, array $headers): Response
    {
        return $this->post($app, 'dev-login', $headers, ['id' => 1]);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     */
    private function post(App $app, string $action, array $headers, array $body): Response
    {
        return $app->handle('POST', AdminPanel::PREFIX . '/api/' . $action, $headers + ['x-lyn-admin' => '1', 'content-type' => 'application/json'], (string) json_encode($body));
    }

    /** @param array<string, string> $headers */
    private function schema(App $app, array $headers): Response
    {
        return $app->handle('GET', AdminPanel::PREFIX . '/api/schema', $headers + ['x-lyn-admin' => '1']);
    }

    /** `lyn serve`'s app, with a users table that has one administrator */
    private function app(): App
    {
        Db::reset();
        Db::connect('sqlite::memory:');
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role');
        });
        Db::table('users')->insert(['name' => 'Maya', 'email' => 'maya@example.com', 'password' => Auth::hash('secret123'), 'role' => 'admin']);
        return (new App($this->project()))->hot();
    }

    /** One for all the tests: PHP can't declare its functions twice */
    private function project(): Project
    {
        return $this->project ??= Project::fromConfigFile($this->files($this->dir()));
    }

    /** @return string its lyn.json */
    private function files(string $dir): string
    {
        mkdir("{$dir}/ui/Pages", 0775, true);
        file_put_contents("{$dir}/ui/Pages/Index.lyn", "<?php\nnamespace LocalV\\Ui\\Pages;\nfunction Index(): mixed { \$ip = \\Lyn\\Http\\Request::clientIp(); return <h1>from {\$ip}.</h1>; }\n");
        file_put_contents("{$dir}/lyn.json", (string) json_encode(['sources' => ['ui' => 'LocalV\\Ui'], 'cache' => '.lyn-cache']));
        return "{$dir}/lyn.json";
    }

    private function dir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_local_' . bin2hex(random_bytes(5));
        mkdir($dir, 0775, true);
        return $this->dirs[] = $dir;
    }
}

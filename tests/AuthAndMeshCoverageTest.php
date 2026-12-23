<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\FileTokenRevocations;
use Lyn\Auth\OAuth;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Dev\HmrBinary;
use Lyn\Permissions;
use Lyn\Service\Mesh;
use Lyn\Service\ServiceAuth;

/**
 * Comprehensive coverage for Auth, Session, OAuth, RateLimiter, FileTokenRevocations,
 * Mesh, and ServiceAuth edge cases and real loopback HTTP paths.
 */
final class AuthAndMeshCoverageTest
{
    /** @var list<string> */
    private array $dirs = [];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    public function run(): void
    {
        foreach (['APP_KEY', 'INTERNAL_SERVICE_KEY', 'LYN_SERVICE_PUBLIC_KEYS', 'LYN_SERVICE_SIGNING_KEY'] as $k) {
            $this->savedEnv[$k] = getenv($k);
        }

        try {
            $this->testSessionEdgeCases();
            $this->testAuthAndImpersonationEdgeCases();
            $this->testOAuthErrorsAndLoopbackHttp();
            $this->testRateLimiterAndRevocations();
            $this->testMeshAndServiceAuth();
        } finally {
            foreach ($this->savedEnv as $k => $v) {
                putenv($v === false ? $k : "{$k}={$v}");
            }
            Env::reset();
            Auth::reset();
            Session::reset();
            OAuth::reset();
            RateLimiter::reset();
            Permissions::reset();
            Mesh::reset();
            ServiceAuth::useKeys(null, null);
            ServiceAuth::allowReplay();
            Db::reset();
            foreach ($this->dirs as $d) {
                self::rmdir($d);
            }
        }
    }

    private function testSessionEdgeCases(): void
    {
        Session::reset();
        Session::useMemory(true);
        Session::start(); // hits memoryMode early return
        Session::put('k', 'v');
        Assert::true(Session::has('k'));
        Assert::same('v', Session::all()['k'] ?? null);
        Session::forget('k');
        Assert::true(!Session::has('k'));

        // verifyCsrf with null/empty and when no CSRF token exists yet
        Assert::true(!Session::verifyCsrf(null));
        Assert::true(!Session::verifyCsrf(''));
        Assert::true(!Session::verifyCsrf('nonempty-before-token'));

        // assertWritable() when $tooLate is set
        $tooLateRef = new \ReflectionProperty(Session::class, 'tooLate');
        $tooLateRef->setValue(null, 'index.php:12');
        Assert::throws(static fn () => Session::put('x', 1), "The session can't be saved: output was sent");
        $tooLateRef->setValue(null, null);

        // Non-memory store() when started=true and memoryMode=false (OwnSessionTest: with a real session)
        $savedSession = $_SESSION ?? null;
        $_SESSION = ['foo' => 'bar'];
        $memRef = new \ReflectionProperty(Session::class, 'memoryMode');
        $startedRef = new \ReflectionProperty(Session::class, 'started');
        $memRef->setValue(null, false);
        $startedRef->setValue(null, true);
        Assert::same('bar', Session::get('foo'));
        if ($savedSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $savedSession;
        }
        Session::reset();
    }

    private function testAuthAndImpersonationEdgeCases(): void
    {
        Db::reset();
        Auth::reset();
        Session::reset();
        Permissions::reset();
        putenv('APP_KEY');
        Env::reset();

        // No secret configured -> issueToken throws
        Assert::throws(static fn () => Auth::issueToken(['id' => 1]), 'No signing secret configured');

        // Configure all callbacks and columns
        $impersonated = [];
        $stopped = 0;
        Auth::configure(
            table: 'accounts',
            idColumn: 'uid',
            passwordColumn: 'pw_hash',
            loginRedirect: '/signin',
            secret: 'test-auth-secret-32-chars-minimum!!',
            userResolver: static fn (int|string $id): ?array => ['uid' => $id, 'name' => "Resolved {$id}", 'pw_hash' => 'secret'],
            currentUserResolver: null,
            accountsResolver: static fn (): array => [
                ['uid' => 1, 'name' => 'A', 'pw_hash' => 'hide-me'],
                ['uid' => 2, 'name' => 'B', 'pw_hash' => 'hide-me-2'],
            ],
            impersonateHandler: static function (mixed $u) use (&$impersonated): void {
                $impersonated[] = $u;
            },
            stopImpersonatingHandler: static function () use (&$stopped): void {
                $stopped++;
            },
        );
        Assert::same('accounts', Auth::tableName());
        Assert::same('uid', Auth::idColumn());
        Assert::same('pw_hash', Auth::passwordColumn());
        Assert::same('/signin', Auth::loginRedirect());

        // impersonatableAccounts via custom resolver strips password column
        $accs = Auth::impersonatableAccounts(1);
        Assert::same(1, count($accs));
        Assert::true(!isset($accs[0]['pw_hash']));

        // Guest authorize throws 401; guest can() is false
        Assert::true(!Auth::can('anything'));
        Assert::throws(static fn () => Auth::authorize(), 'Unauthenticated');

        // Login by scalar ID -> userResolver resolves it
        Auth::login(55);
        $u = Auth::user();
        Assert::same(55, $u['uid'] ?? null);
        Assert::same('Resolved 55', $u['name'] ?? null);

        // can() falls back to Permissions::allowed() when no gate and no extra args; false with extra args
        Permissions::grant(['posts.edit']);
        Assert::true(Auth::can('posts.edit'));
        Assert::true(!Auth::can('posts.edit', ['extra' => 1]));
        Assert::throws(static fn () => Auth::authorize('posts.delete'), 'Forbidden');
        Permissions::grant(null);

        // Impersonation with custom handlers
        Auth::impersonate(99);
        Assert::true(Auth::isImpersonating());
        Assert::same(55, Auth::impersonatorId());
        Assert::same([99], $impersonated);
        Auth::stopImpersonating();
        Assert::same(1, $stopped);
        Assert::true(!Auth::isImpersonating());
        Assert::same(null, Auth::impersonatorId());

        // Impersonation WITHOUT custom handlers (logged-in -> impersonate -> stop restores original; guest -> impersonate -> stop logs out)
        Auth::reset();
        Session::reset();
        Auth::configure(secret: 'test-auth-secret-32-chars-minimum!!');
        Db::connect('sqlite::memory:');
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('name');
        });
        $pwHash = Auth::hash('correct-pw');
        Db::table('users')->insert(['email' => 'u1@test.io', 'password' => $pwHash, 'name' => 'One']);
        Db::table('users')->insert(['email' => 'u2@test.io', 'password' => $pwHash, 'name' => 'Two']);

        // attempt() edge cases: empty credentials, missing password, invalid password
        Assert::true(!Auth::attempt([]));
        Assert::true(!Auth::attempt(['password' => 'only']));
        Assert::true(!Auth::attempt(['email' => 'u1@test.io', 'password' => 'wrong']));
        Assert::true(Auth::attempt(['email' => 'u1@test.io', 'password' => 'correct-pw']));

        // impersonatableAccounts via DB
        $dbAccs = Auth::impersonatableAccounts(10);
        Assert::same(2, count($dbAccs));
        Assert::true(!isset($dbAccs[0]['password']));

        // Impersonate user 2 from user 1, then stop -> back to user 1 (loaded from DB via id)
        Auth::impersonate(2);
        Assert::same(2, Auth::id());
        Assert::same(1, Auth::impersonatorId());
        Auth::stopImpersonating();
        Assert::same(1, Auth::id());
        Assert::same('One', Auth::user()['name'] ?? null);

        // Impersonate as guest -> stop logs out
        Auth::logout();
        Auth::impersonate(2);
        Assert::same(null, Auth::impersonatorId());
        Auth::stopImpersonating();
        Assert::true(Auth::guest());

        // No DB & no accountsResolver -> impersonatableAccounts returns []
        Db::reset();
        Assert::same([], Auth::impersonatableAccounts());

        // verifyToken invalid formats + claimsValid with integer iat (no iat_us)
        Assert::same(null, Auth::verifyToken('not-a-jwt'));
        $badPayload = rtrim(strtr(base64_encode('not-json'), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', "hdr.{$badPayload}", 'test-auth-secret-32-chars-minimum!!', true)), '+/', '-_'), '=');
        Assert::same(null, Auth::verifyToken("hdr.{$badPayload}.{$sig}"));

        $now = time();
        Assert::true(Auth::claimsValid(['typ' => 'access', 'sub' => 1, 'iat' => $now, 'exp' => $now + 60], 'access', null));
    }

    private function testOAuthErrorsAndLoopbackHttp(): void
    {
        OAuth::reset();
        putenv('APP_KEY');
        Env::reset();

        // Missing provider fields
        Assert::throws(static fn () => OAuth::registerProvider('bad', ['name' => 'Bad']), 'OAuth provider requires');
        // Unknown / unconfigured provider
        Assert::throws(static fn () => OAuth::configure('nonexistent', 'cid', 'sec', 'https://a.test/cb'), "Unknown OAuth provider 'nonexistent'");
        Assert::throws(static fn () => OAuth::authorization('github'), 'is not configured');
        // Missing clientId/redirectUri
        Assert::throws(static fn () => OAuth::configure('github', '', 'sec', ''), 'requires clientId and redirectUri');
        // Missing APP_KEY, state secret, and clientSecret
        OAuth::configure('github', 'cid', '', 'https://app.test/cb');
        Assert::throws(static fn () => OAuth::authorization('github'), 'Set APP_KEY or OAuth::setStateSecret()');
        OAuth::configure('github', 'cid', 'csec', 'https://app.test/cb');

        OAuth::setStateSecret('oauth-secret-key-for-tests-32bytes!');
        // Missing code or state on callback
        Assert::throws(static fn () => OAuth::handleCallback('github', new \Lyn\Http\Request('GET', '/cb')), 'missing code or state');

        // verifyStatePayload invalid formats via ReflectionMethod
        $secret = 'oauth-secret-key-for-tests-32bytes!';
        $vState = new \ReflectionMethod(OAuth::class, 'verifyStatePayload');
        Assert::same(null, $vState->invoke(null, 'nodot', $secret));
        $badB64 = '***invalid-b64***';
        $sigB64 = rtrim(strtr(base64_encode(hash_hmac('sha256', $badB64, $secret, true)), '+/', '-_'), '=');
        Assert::same(null, $vState->invoke(null, "{$badB64}.{$sigB64}", $secret));
        $badJson = rtrim(strtr(base64_encode('not-json'), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $badJson, $secret, true)), '+/', '-_'), '=');
        Assert::same(null, $vState->invoke(null, "{$badJson}.{$sig}", $secret));
        // Expired state
        $expBody = rtrim(strtr(base64_encode(json_encode(['provider' => 'github', 'nonce' => 'n', 'exp' => time() - 10]) ?: ''), '+/', '-_'), '=');
        $expSig = rtrim(strtr(base64_encode(hash_hmac('sha256', $expBody, $secret, true)), '+/', '-_'), '=');
        Assert::same(null, $vState->invoke(null, "{$expBody}.{$expSig}", $secret));

        // Token & user profile failure paths using useHttpSender
        $auth = OAuth::authorization('github');
        $cbReq = new \Lyn\Http\Request('GET', '/cb', ['code' => 'c', 'state' => $auth['state']], [], '', [OAuth::STATE_COOKIE => $auth['cookieToken']]);

        OAuth::useHttpSender(static fn (string $m, string $u): array => ['status' => 500, 'body' => 'err']);
        Assert::throws(
            static fn () => OAuth::handleCallback('github', $cbReq),
            'token exchange failed (HTTP 500)',
        );

        OAuth::useHttpSender(static fn (string $m, string $u): array => ['status' => 200, 'body' => '{"token_type":"bearer"}']);
        Assert::throws(
            static fn () => OAuth::handleCallback('github', $cbReq),
            'did not include access_token',
        );

        $step = 0;
        OAuth::useHttpSender(static function () use (&$step): array {
            $step++;
            return $step === 1
                ? ['status' => 200, 'body' => '{"access_token":"tok1"}']
                : ['status' => 403, 'body' => 'denied'];
        });
        Assert::throws(
            static fn () => OAuth::handleCallback('github', $cbReq),
            'user profile request failed (HTTP 403)',
        );

        $step = 0;
        OAuth::useHttpSender(static function () use (&$step): array {
            $step++;
            return $step === 1
                ? ['status' => 200, 'body' => '{"access_token":"tok1"}']
                : ['status' => 200, 'body' => 'not-json'];
        });
        Assert::throws(
            static fn () => OAuth::handleCallback('github', $cbReq),
            'was not valid JSON',
        );

        // Real loopback HTTP request through OAuth::httpRequest()
        OAuth::useHttpSender(null);
        $srvDir = $this->tempDir();
        file_put_contents("{$srvDir}/r.php", "<?php http_response_code(201); echo '{\"ok\":true}'; return true;\n");
        $port = HmrBinary::freePort();
        $proc = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", "{$srvDir}/r.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $httpRef = new \ReflectionMethod(OAuth::class, 'httpRequest');
        try {
            Assert::true(self::waitForPort($port), 'oauth test server started');
            $res = $httpRef->invoke(null, 'POST', "http://127.0.0.1:{$port}/tok", ['Accept' => 'application/json'], 'a=1');
            Assert::same(201, $res['status']);
            Assert::same('{"ok":true}', $res['body']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
        $deadPort = HmrBinary::freePort();
        Assert::throws(
            static fn () => $httpRef->invoke(null, 'GET', "http://127.0.0.1:{$deadPort}/nope", [], ''),
            'OAuth HTTP request failed to connect',
        );
    }

    private function testRateLimiterAndRevocations(): void
    {
        RateLimiter::reset();

        // availableIn on missing bucket -> 0
        Assert::same(0, RateLimiter::availableIn('no-such-bucket'));

        // File-backed directory mode
        $rlDir = $this->tempDir() . '/rl-default';
        RateLimiter::useDirectory($rlDir);
        Assert::same($rlDir, RateLimiter::directory());

        // File-backed hit (fresh & increment) + removeExpired cleanup
        $now = 1_700_000_000;
        Assert::same(1, RateLimiter::hit('file-bucket', 60, $now));
        Assert::same(2, RateLimiter::hit('file-bucket', 60, $now));
        Assert::same(60, RateLimiter::availableIn('file-bucket', $now));

        // Write an expired bucket file and invoke removeExpired()
        file_put_contents("{$rlDir}/rl_expired_test.json", json_encode(['hits' => 1, 'resetAt' => $now - 10]));
        $remRef = new \ReflectionMethod(RateLimiter::class, 'removeExpired');
        $remRef->invoke(null, $now);
        Assert::true(!is_file("{$rlDir}/rl_expired_test.json"));

        // write() in file mode and memory mode via ReflectionMethod
        $putRef = new \ReflectionMethod(RateLimiter::class, 'write');
        $putRef->invoke(null, 'direct-put', ['hits' => 5, 'resetAt' => $now + 30]);
        Assert::same(30, RateLimiter::availableIn('direct-put', $now));
        $cbRan = 0;
        Assert::true(RateLimiter::attempt('file-cb', 5, 60, static function () use (&$cbRan): void { $cbRan++; }, $now));
        Assert::same(1, $cbRan);
        RateLimiter::useDirectory(null);
        $putRef->invoke(null, 'mem-put', ['hits' => 2, 'resetAt' => $now + 30]);
        Assert::true(RateLimiter::attempt('mem-cb', 5, 60, static function () use (&$cbRan): void { $cbRan++; }, $now));
        Assert::same(2, $cbRan);

        RateLimiter::useDefaultDirectory(null);
        RateLimiter::reset();

        // FileTokenRevocations put/get/prune
        $revDir = $this->tempDir();
        $store = new FileTokenRevocations($revDir);
        // (the expired one last: put() prunes first, one time in a hundred)
        $store->put('jti:active', 1, time() + 60);
        $store->put('jti:expired', 1, time() - 10);
        Assert::same(1, $store->get('jti:active'));
        Assert::same(1, $store->prune());
    }

    private function testMeshAndServiceAuth(): void
    {
        Mesh::reset();
        ServiceAuth::useKeys(null, null);
        ServiceAuth::allowReplay();

        Assert::throws(static fn () => Mesh::register('empty', []), 'requires at least one URL');
        Assert::true(!Mesh::has('billing'));
        Mesh::register('billing', ['http://127.0.0.1:1/_lyn/rpc']);
        Assert::true(Mesh::has('billing'));
        Assert::throws(static fn () => Mesh::call('unknown_svc', 'fn', []), "Unknown microservice 'unknown_svc'");

        // Real loopback HTTP POST through Mesh::httpPost()
        $srvDir = $this->tempDir();
        file_put_contents("{$srvDir}/rpc.php", "<?php http_response_code(200); header('Content-Type: application/json'); echo '{\"result\":7}'; return true;\n");
        $port = HmrBinary::freePort();
        $proc = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", "{$srvDir}/rpc.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $postRef = new \ReflectionMethod(Mesh::class, 'send');
        try {
            Assert::true(self::waitForPort($port), 'mesh test server started');
            $res = $postRef->invoke(null, "http://127.0.0.1:{$port}/_lyn/rpc", ['Content-Type' => 'application/json'], '{"fn":"x"}', 2);
            Assert::same(200, $res['status']);
            Assert::same('{"result":7}', $res['body']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
        $deadPort = HmrBinary::freePort();
        Assert::throws(
            static fn () => $postRef->invoke(null, "http://127.0.0.1:{$deadPort}/_lyn/rpc", [], '{}', 1),
            'HTTP POST to',
        );

        // ServiceAuth: hasPublicKeys(), useKeys(), preventReplay()
        ServiceAuth::useKeys(null, null);
        ServiceAuth::allowReplay();
        $kp = ServiceAuth::generateKeypair();
        Assert::true(!ServiceAuth::hasPublicKeys());
        ServiceAuth::useKeys($kp['secret'], ['gateway' => $kp['public']]);
        Assert::true(ServiceAuth::hasPublicKeys());
        $tok = ServiceAuth::issue('billing', '{"a":1}', caller: 'gateway', ttlSeconds: 60);
        ServiceAuth::preventReplay();
        Assert::same('gateway', ServiceAuth::check($tok, '{"a":1}', audience: 'billing')['svc'] ?? null);
        // Replay rejected
        Assert::throws(static fn () => ServiceAuth::check($tok, '{"a":1}', audience: 'billing'), 'already used');
        ServiceAuth::allowReplay();
        ServiceAuth::useKeys(null, null);
    }

    private static function waitForPort(int $port): bool
    {
        for ($i = 0; $i < 60; $i++) {
            $s = @stream_socket_client("tcp://127.0.0.1:{$port}", $en, $es, 0.1);
            if ($s !== false) {
                fclose($s);
                return true;
            }
            usleep(50_000);
        }
        return false;
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_authcov_' . bin2hex(random_bytes(5));
        mkdir($dir, 0775, true);
        $dir = (string) realpath($dir);
        $this->dirs[] = $dir;
        return $dir;
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Cli\AppScaffold;
use Lyn\Config\Env;
use Lyn\Context;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Dev\Profiler;
use Lyn\Dev\Studio;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\RpcRequest;
use Lyn\Runtime\ServerRegistry;
use Lyn\Service\Mesh;
use Lyn\Service\ServiceAuth;

/** A function an isolated billing node serves */
#[\Lyn\Service('billing')]
function feedback3_charge(int $n): string
{
    return "charged {$n}";
}

/** A server function with a password parameter, for the profiler test */
function feedback3_sign_in(string $email, string $password): bool
{
    return $email !== '' && $password !== '';
}

/**
 * Feedback #3, auth and mesh items: #10 (isolated nodes without INTERNAL_SERVICE_KEY), #16 (token typ/aud,
 * service tokens bound to service and body), #25 (login timing, rehash) and the auth parts of #26.
 */
final class Feedback3AuthTest
{
    private const RPC_HEADERS = ['x-lyn-rpc' => '1', 'content-type' => 'application/json'];

    public function run(): void
    {
        $this->reset();
        $logged = ini_get('error_log');
        // The refusals below log on purpose: keep them out of the test output
        ini_set('error_log', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null');
        try {
            $this->isolatedNodeWithoutServiceKeyRefusesCalls();
            $this->tokensHaveTypeAndAudience();
            $this->serviceTokensAreBoundToServiceAndBody();
            $this->clockSkewLeeway();
            $this->loginTimingAndRehash();
            $this->guardsFailClosed();
            $this->secureCookieOverride();
            $this->profilerRedactsArgumentsAndBindings();
            $this->meshHidesTransportErrorsAndPassesDeclaredName();
            $this->rpcTypeAndOriginChecks();
        } finally {
            ini_set('error_log', (string) $logged);
            $this->reset();
        }
    }

    private function reset(): void
    {
        Auth::reset();
        Session::reset();
        Session::useMemory(true);
        Mesh::reset();
        ServiceAuth::allowReplay();
        ServerRegistry::reset();
        Context::resetAll();
        Env::reset();
        Db::reset();
        putenv('LYN_SERVICE');
        putenv('INTERNAL_SERVICE_KEY');
        putenv('APP_KEY');
        putenv('SESSION_SECURE_COOKIE');
        unset($_COOKIE['lyn_token'], $_SERVER['HTTP_AUTHORIZATION']);
    }

    /** #10: with only APP_KEY set, an isolated node refused nothing; now it refuses every call */
    private function isolatedNodeWithoutServiceKeyRefusesCalls(): void
    {
        putenv('APP_KEY=only-the-app-key');
        Mesh::identify('billing', isolated: true);
        ServerRegistry::register('Lyn\\Tests\\feedback3_charge', feedback3_charge(...));
        $body = (string) json_encode(['fn' => 'Lyn\\Tests\\feedback3_charge', 'args' => [7]]);

        $unsigned = ServerRegistry::handle(new RpcRequest('POST', self::RPC_HEADERS, $body));
        Assert::same(500, $unsigned['status'], 'isolated node without INTERNAL_SERVICE_KEY refuses an unsigned call');
        Assert::same(false, $unsigned['body']['ok']);

        // A token signed with APP_KEY (what the gateway used to fall back to) doesn't open it either
        $appSigned = ServiceAuth::issue('billing', $body, secret: 'only-the-app-key', caller: 'gateway');
        $resp = ServerRegistry::handle(new RpcRequest('POST', self::RPC_HEADERS + ['authorization' => "Bearer {$appSigned}"], $body));
        Assert::same(500, $resp['status'], 'APP_KEY is never used to check service tokens');

        // The gateway doesn't sign with APP_KEY either: it refuses to call rather than send a token nobody checks
        Mesh::reset();
        Mesh::register('billing', 'http://10.0.0.5:8081/_lyn/rpc');
        $sent = false;
        Mesh::setTransport(static function () use (&$sent): array {
            $sent = true;
            return ['status' => 200, 'body' => '{"ok":true,"result":1}'];
        });
        Assert::throws(static fn () => Mesh::call('billing', 'Billing\\charge', [1]), 'unavailable', 'gateway without a service key fails');
        Assert::same(false, $sent, 'nothing is sent without a service key');
        Assert::same(false, Mesh::services()[0]['signed'], 'Studio no longer shows an APP_KEY-only service as signed');
        Assert::same(null, ServiceAuth::verify(new Request('POST', '/rpc', [], ['Authorization' => "Bearer {$appSigned}"])), 'ServiceAuth has no APP_KEY fallback');

        $this->reset();
    }

    /** #16.1: a password-reset token is not a login */
    private function tokensHaveTypeAndAudience(): void
    {
        Auth::configure(secret: 'user-secret');
        Auth::useStatelessToken();

        $reset = Auth::issueToken(['id' => 1, 'email' => 'a@b.test'], 3600);
        $_COOKIE['lyn_token'] = $reset;
        Auth::clearCache();
        Assert::same(false, Auth::check(), 'a generic (password-reset) token does not sign anyone in');

        $_COOKIE['lyn_token'] = Auth::issueToken(['id' => 1], 3600, type: Auth::TOKEN_ACCESS);
        Auth::clearCache();
        Assert::true(Auth::check(), 'an access token signs the user in');
        unset($_COOKIE['lyn_token']);

        $named = Auth::issueToken(['sub' => 1], 600, type: 'password-reset');
        Assert::same(1, Auth::verifyToken($named, type: 'password-reset')['sub'] ?? null, 'same type verifies');
        Assert::same(null, Auth::verifyToken($named), 'another type is refused');
        Assert::same(null, Auth::verifyToken($named, type: Auth::TOKEN_ACCESS), 'and so is an access check');

        // The payload can't change the type or the audience
        $sneaky = Auth::issueToken(['typ' => Auth::TOKEN_ACCESS, 'aud' => 'x'], 600);
        Assert::same(null, Auth::verifyToken($sneaky, type: Auth::TOKEN_ACCESS), 'typ in the payload is ignored');
        Assert::true(Auth::verifyToken($sneaky) !== null, 'and so is aud');

        $forApi = Auth::issueToken(['sub' => 1], 600, audience: 'api');
        Assert::true(Auth::verifyToken($forApi, audience: 'api') !== null, 'matching audience verifies');
        Assert::same(null, Auth::verifyToken($forApi, audience: 'admin'), 'other audience is refused');
        Assert::same(null, Auth::verifyToken($forApi), 'a token with an audience needs it checked');
        Assert::same(null, Auth::verifyToken(Auth::issueToken(['sub' => 1]), audience: 'api'), 'a token without one is refused where one is required');

        $this->reset();
    }

    /** #16.2: a service token works only for the service and the call it was made for */
    private function serviceTokensAreBoundToServiceAndBody(): void
    {
        putenv('INTERNAL_SERVICE_KEY=mesh-key');
        Mesh::identify('billing', isolated: true);
        ServerRegistry::register('Lyn\\Tests\\feedback3_charge', feedback3_charge(...));
        $body = (string) json_encode(['fn' => 'Lyn\\Tests\\feedback3_charge', 'args' => [7]]);
        $call = static fn (string $token, string $b): array => ServerRegistry::handle(
            new RpcRequest('POST', self::RPC_HEADERS + ['authorization' => "Bearer {$token}"], $b),
        );

        $forReports = ServiceAuth::issue('reports', $body, ['id' => 1, 'role' => 'admin'], caller: 'gateway');
        Assert::same(401, $call($forReports, $body)['status'], 'a token minted for reports is refused by billing');

        $token = ServiceAuth::issue('billing', $body, caller: 'gateway');
        Assert::same(200, $call($token, $body)['status'], 'a token for this service and body is accepted');
        Assert::same('charged 7', $call($token, $body)['body']['result'] ?? null, 'without preventReplay it can be repeated');

        $other = (string) json_encode(['fn' => 'Lyn\\Tests\\feedback3_charge', 'args' => [7000]]);
        Assert::same(401, $call($token, $other)['status'], 'the token does not work for another body');

        $plainUserToken = Auth::issueToken(['svc' => 'gateway', 'bh' => hash('sha256', $body)], 60, 'mesh-key', audience: 'billing');
        Assert::same(401, $call($plainUserToken, $body)['status'], 'a non-service token signed with the key is refused');

        $seen = [];
        ServiceAuth::preventReplay(static function (string $jti) use (&$seen): bool {
            if (isset($seen[$jti])) {
                return false;
            }
            return $seen[$jti] = true;
        });
        $once = ServiceAuth::issue('billing', $body, caller: 'gateway');
        Assert::same(200, $call($once, $body)['status'], 'first use accepted');
        $again = $call($once, $body);
        Assert::same(401, $again['status'], 'replay refused');
        Assert::contains('already used', (string) $again['body']['error']);

        // The built-in file store works across calls in this process the same way
        ServiceAuth::preventReplay();
        $fileOnce = ServiceAuth::issue('billing', $body, caller: 'gateway');
        Assert::same(200, $call($fileOnce, $body)['status'], 'file store: first use accepted');
        Assert::same(401, $call($fileOnce, $body)['status'], 'file store: replay refused');

        $this->reset();
    }

    /** #26: a receiver whose clock is a little ahead still accepts fresh tokens */
    private function clockSkewLeeway(): void
    {
        $secret = 's';
        Assert::true(Auth::verifyToken(Auth::issueToken(['exp' => time() - 10], secret: $secret), $secret) !== null, 'expired 10 s ago: within the leeway');
        Assert::same(null, Auth::verifyToken(Auth::issueToken(['exp' => time() - 40], secret: $secret), $secret), 'expired 40 s ago: refused');
        Assert::same(null, Auth::verifyToken(Auth::issueToken(['exp' => time() - 10], secret: $secret), $secret, leeway: 0), 'no leeway when asked');
        Assert::true(Auth::verifyToken(Auth::issueToken(['iat' => time() + 20], secret: $secret), $secret) !== null, 'issued 20 s in the future: within the leeway');
        Assert::same(null, Auth::verifyToken(Auth::issueToken(['nbf' => time() + 120], secret: $secret), $secret), 'not valid before 2 minutes from now: refused');
        Assert::same(null, Auth::verifyToken(Auth::issueToken(['iat' => 'yesterday'], secret: $secret), $secret), 'a non-integer iat is refused');
    }

    /** #25: unknown users take as long as wrong passwords; old hashes are upgraded on login */
    private function loginTimingAndRehash(): void
    {
        Db::connect('sqlite::memory:');
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('email')->unique();
            $t->string('password');
        });
        Db::table('users')->insert(['email' => 'known@example.com', 'password' => Auth::hash('right')]);
        Db::table('users')->insert(['email' => 'old@example.com', 'password' => password_hash('legacy', PASSWORD_BCRYPT, ['cost' => 4])]);

        // Warm up: the first unknown login makes the dummy hash
        Auth::attempt(['email' => 'nobody@example.com', 'password' => 'x']);
        // In turns, and the fastest of each: what else the machine does then slows neither of the two
        $fastest = ['nobody@example.com' => INF, 'known@example.com' => INF];
        for ($i = 0; $i < 7; $i++) {
            foreach ($fastest as $email => $best) {
                $t = hrtime(true);
                Auth::attempt(['email' => $email, 'password' => 'wrong']);
                $fastest[$email] = min($best, (float) (hrtime(true) - $t));
            }
        }
        $ratio = $fastest['nobody@example.com'] / $fastest['known@example.com'];
        // About 1 when fixed; the old fixed bcrypt-10 dummy against an argon2id hash was about 0.4. The wide band
        // keeps a busy machine (CI, parallel runs) from failing it
        Assert::true($ratio > 0.6 && $ratio < 1 / 0.6, 'an unknown user takes about as long as a wrong password (ratio ' . round($ratio, 2) . ')');

        Assert::true(Auth::attempt(['email' => 'old@example.com', 'password' => 'legacy']), 'bcrypt login works');
        $stored = (string) Db::table('users')->where('email', 'old@example.com')->first()['password'];
        Assert::same(false, Auth::needsRehash($stored), 'the bcrypt hash was upgraded after a successful login');
        Assert::true(Auth::verify('legacy', $stored), 'the new hash checks the same password');
        Auth::logout();
        Assert::true(Auth::attempt(['email' => 'old@example.com', 'password' => 'legacy']), 'and logging in again works');

        $this->reset();
    }

    /** #26: a guard that returns something other than true denies */
    private function guardsFailClosed(): void
    {
        Context::set('admin.flags', ['beta' => true], guard: static fn (): mixed => Auth::user());
        Assert::same(false, Context::canAccess('admin.flags'), 'a guard returning null (guest) denies');
        Assert::throws(static fn () => Context::get('admin.flags'), 'must return true or false', 'and says why');
        Context::set('signed.in', 1, guard: static fn (): mixed => ['id' => 1]);
        Assert::same(false, Context::canAccess('signed.in'), 'a guard returning a user array denies too');
        Context::set('open', 1, guard: static fn (): bool => true);
        Assert::same(1, Context::get('open'), 'a guard returning true allows');
        Context::set('closed', 1, guard: static fn (): bool => false);
        Assert::throws(static fn () => Context::get('closed'), 'forbidden');

        $dir = sys_get_temp_dir() . '/lyn_f3_studio_' . bin2hex(random_bytes(4));
        try {
            AppScaffold::createApp($dir);
            $project = Project::fromConfigFile($dir . '/lyn.json');
            $profiler = new Profiler($project->cacheDir());
            $req = new Request('GET', Studio::PREFIX, [], ['host' => 'studio.example.com'], '', [], '203.0.113.9');
            $guest = new Studio($project, $profiler, guard: static fn (): mixed => Auth::user());
            Assert::same(403, $guest->handle($req)->status, 'a Studio guard returning null keeps guests out');
            $truthy = new Studio($project, $profiler, guard: static fn (): mixed => 1);
            Assert::same(403, $truthy->handle($req)->status, 'only true opens Studio');
            $open = new Studio($project, $profiler, guard: static fn (): bool => true);
            Assert::same(200, $open->handle($req)->status, 'a guard returning true opens it');
        } finally {
            self::rmDir($dir);
        }

        $this->reset();
    }

    /** #26: Secure cookies behind a proxy that terminates TLS without X-Forwarded-Proto */
    private function secureCookieOverride(): void
    {
        $saved = [$_SERVER['HTTPS'] ?? null, $_SERVER['SERVER_PORT'] ?? null, $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null];
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        $_SERVER['SERVER_PORT'] = 8080;
        try {
            Assert::same(false, Session::isSecure(), 'plain HTTP: not Secure');
            Env::set('SESSION_SECURE_COOKIE', 'true');
            Assert::same(true, Session::isSecure(), 'SESSION_SECURE_COOKIE=true forces Secure');
            Session::secureCookie(false);
            Assert::same(false, Session::isSecure(), 'Session::secureCookie() wins over .env');
        } finally {
            [$https, $port, $proto] = $saved;
            foreach (['HTTPS' => $https, 'SERVER_PORT' => $port, 'HTTP_X_FORWARDED_PROTO' => $proto] as $k => $v) {
                if ($v === null) {
                    unset($_SERVER[$k]);
                } else {
                    $_SERVER[$k] = $v;
                }
            }
            $this->reset();
        }
    }

    /** #26: the profiler kept RPC passwords (sent by position) and SQL bindings in clear */
    private function profilerRedactsArgumentsAndBindings(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_f3_prof_' . bin2hex(random_bytes(4));
        try {
            $profiler = new Profiler($dir);
            $body = (string) json_encode(['fn' => 'Lyn\\Tests\\feedback3_sign_in', 'args' => ['bob@example.com', 'hunter2-secret']]);
            $hash = password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]);
            $queries = [
                ['connection' => 'default', 'sql' => 'SELECT * FROM "users" WHERE "email" = ? AND "api_token" = ? LIMIT 1', 'bindings' => ['bob@example.com', 'tok-123'], 'durationMs' => 0.1, 'rows' => 1, 'time' => 0.0],
                ['connection' => 'default', 'sql' => 'INSERT INTO "users" ("email", "password") VALUES (?, ?)', 'bindings' => ['bob@example.com', 'whatever'], 'durationMs' => 0.1, 'rows' => 1, 'time' => 0.0],
                ['connection' => 'default', 'sql' => 'UPDATE "audit" SET "note" = ? WHERE "id" = ?', 'bindings' => ['hunter2-secret', 3], 'durationMs' => 0.1, 'rows' => 1, 'time' => 0.0],
                ['connection' => 'default', 'sql' => 'UPDATE "users" SET "hash" = ?', 'bindings' => [$hash], 'durationMs' => 0.1, 'rows' => 1, 'time' => 0.0],
                ['connection' => 'default', 'sql' => 'SELECT * FROM t WHERE secret_key = :secret_key', 'bindings' => [':secret_key' => 'k'], 'durationMs' => 0.1, 'rows' => 0, 'time' => 0.0],
            ];
            $profiler->recordRequest(
                new Request('POST', '/_lyn/rpc', [], ['content-type' => 'application/json'], $body),
                Response::json(['ok' => true, 'result' => true]),
                1.0,
                $queries,
            );
            $saved = (string) json_encode($profiler->entries(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            Assert::notContains('hunter2-secret', $saved, 'positional RPC password redacted (also where SQL binds it again)');
            Assert::contains('bob@example.com', $saved, 'other arguments kept');
            Assert::notContains('tok-123', $saved, 'binding compared with a token column redacted');
            Assert::notContains('whatever', $saved, 'binding inserted into the password column redacted');
            Assert::notContains($hash, $saved, 'a password hash in a binding redacted');
            Assert::same(['bob@example.com', '••••••••'], $profiler->entries()[0]['queries'][0]['bindings'] ?? null);
            Assert::same([':secret_key' => '••••••••'], $profiler->entries()[0]['queries'][4]['bindings'] ?? null, 'named binding redacted by name');
        } finally {
            self::rmDir($dir);
        }
    }

    /** #26: mesh transport errors named internal URLs; mesh guards saw the caller's spelling */
    private function meshHidesTransportErrorsAndPassesDeclaredName(): void
    {
        putenv('INTERNAL_SERVICE_KEY=mesh-key');
        Mesh::identify('gateway');
        Mesh::register('admin', 'http://10.0.0.5:8081/_lyn/rpc', prefixes: ['F3Admin\\'], retries: 0);
        $forwarded = [];
        Mesh::setTransport(static function (string $url, array $headers, string $body) use (&$forwarded): array {
            $forwarded[] = json_decode($body, true)['fn'] ?? null;
            throw new \RuntimeException("HTTP POST to {$url} failed");
        });

        $resp = ServerRegistry::dispatch((string) json_encode(['fn' => 'F3Admin\\wipe', 'args' => []]));
        Assert::same(502, $resp['status']);
        Assert::notContains('10.0.0.5', (string) $resp['body']['error'], 'internal URL not shown with debug off');
        ServerRegistry::configure(debug: true);
        $debug = ServerRegistry::dispatch((string) json_encode(['fn' => 'F3Admin\\wipe', 'args' => []]));
        Assert::contains('10.0.0.5', (string) $debug['body']['error'], 'debug mode still shows it');
        ServerRegistry::configure(debug: false);

        $seen = null;
        ServerRegistry::configure(guard: static function (string $fn) use (&$seen): bool {
            $seen = $fn;
            return !str_starts_with($fn, 'F3Admin\\');
        });
        $lower = ServerRegistry::dispatch((string) json_encode(['fn' => 'f3admin\\wipe', 'args' => []]));
        Assert::same('F3Admin\\wipe', $seen, 'the guard sees the registered spelling');
        Assert::same(403, $lower['status'], 'a prefix guard can no longer be bypassed with lowercase');

        ServerRegistry::configure(resetGuard: true);
        Assert::same('Lyn\\Tests\\feedback3_sign_in', Mesh::canonicalName('LYN\\TESTS\\FEEDBACK3_SIGN_IN'), 'loaded functions get their declared name');
        $forwarded = [];
        ServerRegistry::dispatch((string) json_encode(['fn' => 'f3admin\\wipe', 'args' => []]));
        Assert::same(['F3Admin\\wipe'], $forwarded, 'the remote node is sent the same name');

        $this->reset();
    }

    /** #26: integral floats past the int range, and Origin: null */
    private function rpcTypeAndOriginChecks(): void
    {
        ServerRegistry::register('f3_int', static fn (int $n): int => $n);
        $big = ServerRegistry::dispatch('{"fn":"f3_int","args":[9223372036854775808.0]}');
        Assert::same(400, $big['status'], '2**63 is not an int');
        $min = ServerRegistry::dispatch('{"fn":"f3_int","args":[-9223372036854775808.0]}');
        Assert::same(PHP_INT_MIN, $min['body']['result'] ?? null, '-2**63 still is');
        Assert::same(7, ServerRegistry::dispatch('{"fn":"f3_int","args":[7.0]}')['body']['result'] ?? null, '7.0 is 7');

        $body = '{"fn":"f3_int","args":[1]}';
        $null = ServerRegistry::handle(new RpcRequest('POST', self::RPC_HEADERS + ['origin' => 'null', 'host' => 'app.test'], $body));
        Assert::same(403, $null['status'], 'Origin: null is cross-origin');
        $same = ServerRegistry::handle(new RpcRequest('POST', self::RPC_HEADERS + ['origin' => 'http://app.test', 'host' => 'app.test'], $body));
        Assert::same(200, $same['status'], 'same origin still works');

        $this->reset();
    }

    private static function rmDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}

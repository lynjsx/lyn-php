<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\FileTokenRevocations;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Auth\TokenRevocations;
use Lyn\Cli\Application;
use Lyn\Config\Env;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Runtime\RpcRequest;
use Lyn\Runtime\ServerRegistry;
use Lyn\Service;
use Lyn\Service\Mesh;
use Lyn\Service\ServiceAuth;
use Throwable;

/** A billing function that shows who and what it was called for, for ServiceKeysAndRevocationTest. */
#[Service('billing')]
function skr_charge(int $amount): array
{
    $user = Auth::user();
    return ['amount' => $amount, 'user' => is_array($user) ? ($user['id'] ?? null) : null, 'ip' => Request::clientIp()];
}

/** A billing function that calls on to the reports service (a chained hop). */
#[Service('billing')]
function skr_forward(int $amount): mixed
{
    return Mesh::call('reports', 'Lyn\Tests\skr_report', [$amount]);
}

/**
 * Finding #16, the two limits left open:
 *  - Ed25519 service tokens: each caller signs with its own key and each node lists the public keys it accepts,
 *    so a node holding only public keys can't sign calls, and a caller can only sign as itself.
 *  - Revoking stateless sign-ins before they expire: one token (jti), every token of a user, logout().
 *
 * Each case runs on its own and the failures are reported together, so a run against code without the change
 * shows which cases fail.
 */
final class ServiceKeysAndRevocationTest
{
    private const SHARED = 'skr-shared-internal-key';
    private const USER_SECRET = 'skr-user-secret';
    private const RPC_HEADERS = ['x-lyn-rpc' => '1', 'content-type' => 'application/json'];

    /** @var array<string, array{secret: string, public: string}> raw keys, made with sodium in the test */
    private array $keys = [];

    /** @var list<string> */
    private array $tempDirs = [];

    public function run(): void
    {
        foreach (['gateway', 'billing', 'reports', 'rogue'] as $name) {
            $pair = sodium_crypto_sign_keypair();
            $this->keys[$name] = [
                'secret' => sodium_crypto_sign_secretkey($pair),
                'public' => sodium_crypto_sign_publickey($pair),
            ];
        }
        $logged = ini_get('error_log');
        ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
        $server = $_SERVER;

        $cases = [
            'nodeWithPublicKeysAcceptsOnlyListedCallers',
            'nodeWithOnlyPublicKeysCannotSignCalls',
            'malformedPublicKeysRefuseEveryCall',
            'callerSignsWithItsOwnKey',
            'chainedHopSignsWithTheNodesOwnKey',
            'allowedServicesStillNarrowsCallers',
            'keygenCommandPrintsAWorkingKeypair',
            'accessTokensHaveAnIdAndCanBeRevokedOneByOne',
            'everyTokenOfAUserIssuedBeforeNowCanBeRevoked',
            'logoutRevokesTheStatelessToken',
            'revocationStoreIsPluggable',
            'revocationRecordsExpire',
            'aListThatCantBeReadRefuses',
            'onWindowsNoFolderIsExecutable',
            'defaultStoreOutlivesTheProcessAndIsPerSecret',
        ];
        $failures = [];
        try {
            foreach ($cases as $case) {
                $this->reset();
                try {
                    $this->{$case}();
                } catch (Throwable $e) {
                    $failures[] = "{$case}: " . get_class($e) . ': ' . $e->getMessage();
                }
            }
        } finally {
            ini_set('error_log', (string) $logged);
            $this->reset();
            $_SERVER = $server;
            foreach ($this->tempDirs as $dir) {
                self::removeDir($dir);
            }
        }
        if ($failures !== []) {
            throw new \RuntimeException(count($failures) . ' of ' . count($cases) . " cases failed:\n  - " . implode("\n  - ", $failures));
        }
    }

    private function reset(): void
    {
        Auth::reset();
        Session::reset();
        Session::useMemory(true);
        Mesh::reset();
        ServiceAuth::allowReplay();
        if (method_exists(ServiceAuth::class, 'useKeys')) {
            ServiceAuth::useKeys();
        }
        ServerRegistry::reset();
        RateLimiter::reset();
        Request::meshClient(null);
        Env::reset();
        foreach (['LYN_SERVICE', 'INTERNAL_SERVICE_KEY', 'LYN_SERVICE_SIGNING_KEY', 'LYN_SERVICE_PUBLIC_KEYS', 'APP_KEY'] as $var) {
            putenv($var);
        }
        unset($_COOKIE['lyn_token'], $_SERVER['HTTP_AUTHORIZATION']);
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
    }

    // --- Ed25519 service tokens ---------------------------------------------------------------------------

    private function nodeWithPublicKeysAcceptsOnlyListedCallers(): void
    {
        $this->billingNode();
        putenv('INTERNAL_SERVICE_KEY=' . self::SHARED); // held too: it must not open the node any more
        putenv('LYN_SERVICE_PUBLIC_KEYS=gateway:' . $this->pub('gateway') . ', reports:' . $this->pub('reports'));
        $body = self::body('Lyn\Tests\skr_charge', [5]);

        $ok = $this->send($body, $this->edToken('gateway', $body, extra: ['user' => ['id' => 9], 'sub' => 9, 'ip' => '203.0.113.7']));
        Assert::same(200, $ok['status'], 'a token signed by the gateway\'s key: ' . json_encode($ok['body']));
        Assert::same(['amount' => 5, 'user' => 9, 'ip' => '203.0.113.7'], $ok['body']['result'] ?? null, 'user and visitor address are passed on');
        Assert::same(null, Auth::user(), 'the propagated user is cleared after the call');

        $hmac = $this->send($body, ServiceAuth::issue('billing', $body, ['id' => 9], self::SHARED, 'gateway'));
        Assert::same(401, $hmac['status'], 'an HMAC token signed with INTERNAL_SERVICE_KEY is refused');
        Assert::contains('Ed25519', (string) ($hmac['body']['error'] ?? ''), 'and the error says why');

        Assert::same(401, $this->send($body, $this->edToken('gateway', $body, signer: 'reports'))['status'], 'a listed caller\'s key can\'t sign as another listed caller');
        Assert::same(200, $this->send($body, $this->edToken('reports', $body))['status'], 'but signs as itself');
        Assert::same(401, $this->send($body, $this->edToken('rogue', $body))['status'], 'an unlisted caller is refused');
        Assert::same(401, $this->send($body, $this->edToken('gateway', $body, signer: 'rogue'))['status'], 'an unlisted key claiming to be the gateway is refused');
        Assert::same(401, $this->send($body, null)['status'], 'no token');

        // Every claim the HMAC tokens are checked for is checked here too
        Assert::same(401, $this->send(self::body('Lyn\Tests\skr_charge', [500]), $this->edToken('gateway', $body))['status'], 'bh: signed for another body');
        Assert::same(401, $this->send($body, $this->edToken('gateway', $body, extra: ['aud' => 'reports']))['status'], 'aud: meant for another service');
        Assert::same(401, $this->send($body, $this->edToken('gateway', $body, extra: ['typ' => Auth::TOKEN_ACCESS]))['status'], 'typ: not a service token');
        Assert::same(401, $this->send($body, $this->edToken('gateway', $body, extra: ['exp' => time() - 40]))['status'], 'exp: expired beyond the leeway');
        Assert::same(200, $this->send($body, $this->edToken('gateway', $body, extra: ['exp' => time() - 10]))['status'], 'exp: within the 30 s leeway');
        Assert::same(401, $this->send($body, $this->edToken('gateway', $body, extra: ['iat' => time() + 40]))['status'], 'iat: issued too far in the future');
        Assert::same(200, $this->send($body, $this->edToken('gateway', $body, extra: ['iat' => time() + 20]))['status'], 'iat: within the leeway');

        // A changed payload breaks the signature
        $token = $this->edToken('gateway', $body);
        [$prefix, $payload, $sig] = explode('.', $token);
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
        $claims['user'] = ['id' => 1, 'role' => 'admin'];
        Assert::same(401, $this->send($body, "{$prefix}." . self::b64url((string) json_encode($claims)) . ".{$sig}")['status'], 'tampered claims');
        Assert::same(401, $this->send($body, substr($token, strlen('ed25519.')))['status'], 'the same token without its prefix');

        // jti: with preventReplay() a token works once
        ServiceAuth::preventReplay(static function (string $jti) use (&$seen): bool {
            $seen ??= [];
            if (isset($seen[$jti])) {
                return false;
            }
            $seen[$jti] = true;
            return true;
        });
        $once = $this->edToken('gateway', $body);
        Assert::same(200, $this->send($body, $once)['status'], 'first use');
        Assert::same(401, $this->send($body, $once)['status'], 'replayed');
        ServiceAuth::allowReplay();
    }

    private function nodeWithOnlyPublicKeysCannotSignCalls(): void
    {
        $this->billingNode();
        putenv('LYN_SERVICE_PUBLIC_KEYS=gateway:' . $this->pub('gateway'));
        $body = self::body('Lyn\Tests\skr_charge', [7]);
        Assert::same(200, $this->send($body, $this->edToken('gateway', $body))['status'], 'no INTERNAL_SERVICE_KEY is needed to check Ed25519 tokens');

        // ...and with nothing to sign with, the node can't call anyone, let alone as the gateway
        Assert::throws(static fn () => ServiceAuth::issue('reports', $body, ['id' => 1], caller: 'gateway'), 'not configured', 'issue() without a key');
        Mesh::register('reports', 'http://10.0.0.13:8082/_lyn/rpc');
        $sent = false;
        Mesh::setTransport(static function () use (&$sent): array {
            $sent = true;
            return ['status' => 200, 'body' => '{"ok":true,"result":1}'];
        });
        Assert::throws(static fn () => Mesh::call('reports', 'Reports\\x'), 'unavailable', 'Mesh::call() without a key');
        Assert::same(false, $sent, 'nothing is sent');
    }

    private function malformedPublicKeysRefuseEveryCall(): void
    {
        $this->billingNode();
        putenv('INTERNAL_SERVICE_KEY=' . self::SHARED);
        $body = self::body('Lyn\Tests\skr_charge', [1]);
        $hmac = ServiceAuth::issue('billing', $body, null, self::SHARED, 'gateway');
        foreach (['gateway:not-base64!', 'gateway:' . base64_encode('too short'), $this->pub('gateway'), ' , '] as $bad) {
            putenv('LYN_SERVICE_PUBLIC_KEYS=' . $bad);
            $resp = $this->send($body, $hmac);
            Assert::same(500, $resp['status'], "a malformed key list ('{$bad}') refuses every call instead of falling back to HMAC");
        }
    }

    private function callerSignsWithItsOwnKey(): void
    {
        putenv('LYN_SERVICE_SIGNING_KEY=' . base64_encode($this->keys['gateway']['secret']));
        Mesh::identify('gateway');
        Mesh::register('billing', 'http://10.0.0.11:8081/_lyn/rpc'); // no INTERNAL_SERVICE_KEY anywhere
        $sent = [];
        Mesh::setTransport(static function (string $url, array $headers, string $body) use (&$sent): array {
            $sent[] = [$headers, $body];
            return ['status' => 200, 'body' => '{"ok":true,"result":"done"}'];
        });
        Assert::same(true, Mesh::services()[0]['signed'], 'Studio shows the service as signed');
        $_SERVER['REMOTE_ADDR'] = '198.51.100.4';
        Assert::same('done', Mesh::call('billing', 'Lyn\Tests\skr_charge', [3], ['id' => 4, 'name' => 'Ann']));

        [$headers, $body] = $sent[0];
        $token = substr((string) $headers['Authorization'], strlen('Bearer '));
        $claims = $this->openEdToken($token, 'gateway');
        Assert::true($claims !== null, 'an ed25519. token, signed by the gateway\'s own key');
        Assert::same(['service', 'billing', 'gateway', hash('sha256', $body), 4, 4, '198.51.100.4', 60], [
            $claims['typ'] ?? null, $claims['aud'] ?? null, $claims['svc'] ?? null, $claims['bh'] ?? null,
            $claims['user']['id'] ?? null, $claims['sub'] ?? null, $claims['ip'] ?? null, ($claims['exp'] ?? 0) - ($claims['iat'] ?? 0),
        ], 'it carries every claim of the HMAC tokens');
        Assert::true(is_string($claims['jti'] ?? null) && strlen($claims['jti']) === 32, 'and a token id');

        // The process's own key wins over a shared secret given to register()
        Mesh::register('reports', 'http://10.0.0.13:8082/_lyn/rpc', secret: self::SHARED);
        Mesh::call('reports', 'Reports\\x');
        Assert::true(str_starts_with(substr((string) $sent[1][0]['Authorization'], 7), 'ed25519.'), 'Ed25519 even with a secret registered');
    }

    private function chainedHopSignsWithTheNodesOwnKey(): void
    {
        // billing: takes calls from the gateway, and calls reports with its own key
        $this->billingNode();
        ServerRegistry::register('Lyn\Tests\skr_forward', 'Lyn\Tests\skr_forward');
        putenv('LYN_SERVICE_PUBLIC_KEYS=gateway:' . $this->pub('gateway'));
        putenv('LYN_SERVICE_SIGNING_KEY=' . base64_encode($this->keys['billing']['secret']));
        Mesh::register('reports', 'http://10.0.0.13:8082/_lyn/rpc');

        $reportsKeys = ['billing' => $this->pub('billing')];
        $seen = [];
        Mesh::setTransport(function (string $url, array $headers, string $body) use ($reportsKeys, &$seen): array {
            $token = substr((string) $headers['Authorization'], strlen('Bearer '));
            // reports lists billing's key: the call passes; a reports that only lists the gateway refuses it
            $claims = ServiceAuth::check($token, $body, audience: 'reports', publicKeys: $reportsKeys);
            try {
                ServiceAuth::check($token, $body, audience: 'reports', publicKeys: ['gateway' => $this->pub('gateway')]);
                $seen['gatewayOnly'] = 'accepted';
            } catch (\Lyn\Runtime\RpcError $e) {
                $seen['gatewayOnly'] = $e->status;
            }
            $seen['hop'] = $headers['X-Lyn-Hop'] ?? null;
            return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'result' => [
                'svc' => $claims['svc'], 'user' => $claims['user']['id'] ?? null, 'ip' => $claims['ip'] ?? null,
            ]])];
        });

        $body = self::body('Lyn\Tests\skr_forward', [12]);
        $resp = $this->send($body, $this->edToken('gateway', $body, extra: ['user' => ['id' => 9], 'sub' => 9, 'ip' => '203.0.113.7']), ['x-lyn-hop' => '1']);
        Assert::same(200, $resp['status'], json_encode($resp['body']));
        Assert::same(['svc' => 'billing', 'user' => 9, 'ip' => '203.0.113.7'], $resp['body']['result'] ?? null, 'reports sees billing as the caller, and the same user and visitor');
        Assert::same(401, $seen['gatewayOnly'] ?? null, 'billing\'s key can\'t pass as the gateway\'s');
        Assert::same('2', $seen['hop'] ?? null, 'the hop count goes on');
    }

    private function allowedServicesStillNarrowsCallers(): void
    {
        $keys = ['gateway' => $this->pub('gateway'), 'reports' => [$this->pub('rogue'), $this->pub('reports')]];
        $mw = new ServiceAuth(allowedServices: ['gateway'], audience: 'billing', publicKeys: $keys);
        $call = function (string $caller) use ($mw): Response {
            $req = new Request('POST', '/internal', [], ['Authorization' => 'Bearer ' . $this->edToken($caller, '', extra: ['user' => ['id' => 3]])], '');
            return $mw($req, static fn (Request $r): Response => Response::json(['svc' => $r->attribute('service'), 'user' => Auth::user()['id'] ?? null]));
        };
        $ok = $call('gateway');
        Assert::same(200, $ok->status, 'the allowed caller');
        Assert::contains('"user":3', $ok->body, 'with its user');
        Assert::same(403, $call('reports')->status, 'a caller with a listed key but not allowed');
        Assert::throws(fn () => ServiceAuth::check($this->edToken('reports', ''), '', allowedServices: ['gateway'], audience: 'billing', publicKeys: $keys), 'not authorized', 'check() too');
        Assert::same('reports', ServiceAuth::check($this->edToken('reports', ''), '', audience: 'billing', publicKeys: $keys)['svc'], 'the second of two keys listed for a caller (a key change) works');
    }

    private function keygenCommandPrintsAWorkingKeypair(): void
    {
        if (!class_exists(StderrCapture::class)) {
            require_once __DIR__ . '/CliTest.php';
        }
        $filter = StderrCapture::start();
        ob_start();
        try {
            $code = (new Application())->run(['lyn', 'service:keygen', 'billing']);
            $bad = (new Application())->run(['lyn', 'service:keygen', 'bad name,']);
        } finally {
            $out = (string) ob_get_clean();
            $err = StderrCapture::stop($filter);
        }
        Assert::same(0, $code, $err);
        Assert::same(1, $bad, 'a name that would break the key list is refused');
        Assert::true(preg_match('/^LYN_SERVICE_SIGNING_KEY=(\S+)\nLYN_SERVICE_PUBLIC_KEYS=billing:(\S+)\n$/', $out, $m) === 1, "two env lines on stdout, got: {$out}");
        $secret = base64_decode($m[1], true);
        $public = base64_decode($m[2], true);
        Assert::same([64, 32], [strlen((string) $secret), strlen((string) $public)], 'an Ed25519 secret and public key');
        Assert::same($public, sodium_crypto_sign_publickey_from_secretkey((string) $secret), 'that belong together');

        // Set as printed, they work end to end
        putenv('LYN_SERVICE_SIGNING_KEY=' . $m[1]);
        $token = ServiceAuth::issue('reports', '{}', caller: 'billing');
        putenv('LYN_SERVICE_SIGNING_KEY');
        putenv(explode("\n", $out)[1]);
        Assert::same('billing', ServiceAuth::check($token, '{}', audience: 'reports')['svc'] ?? null);
    }

    // --- Revoking stateless sign-ins ----------------------------------------------------------------------

    private function accessTokensHaveAnIdAndCanBeRevokedOneByOne(): void
    {
        Auth::useRevocationStore($this->memoryStore());
        Auth::configure(secret: self::USER_SECRET);
        Auth::useStatelessToken();
        $a = Auth::issueToken(['id' => 5, 'role' => 'admin'], 900, type: Auth::TOKEN_ACCESS);
        $b = Auth::issueToken(['id' => 5, 'role' => 'admin'], 900, type: Auth::TOKEN_ACCESS);
        $claims = Auth::verifyToken($a, type: Auth::TOKEN_ACCESS);
        Assert::true(is_string($claims['jti'] ?? null) && $claims['jti'] !== '', 'access tokens have an id');
        Assert::true($claims['jti'] !== Auth::verifyToken($b, type: Auth::TOKEN_ACCESS)['jti'], 'a different one each');

        Assert::true($this->signedInWith($a), 'signed in before');
        Auth::revokeToken($claims['jti'], $claims['exp']);
        Assert::same(false, $this->signedInWith($a), 'the revoked token no longer signs in (cookie)');
        Assert::same(false, $this->signedInWith($a, bearer: true), '(Bearer)');
        Assert::true($this->signedInWith($b), 'the user\'s other token still does');
        Assert::same(null, Auth::verifyToken($a, type: Auth::TOKEN_ACCESS, checkRevoked: true), 'verifyToken(checkRevoked: true) refuses it');
        Assert::true(Auth::verifyToken($a, type: Auth::TOKEN_ACCESS) !== null, 'without checkRevoked, verifyToken() is unchanged');

        // Any type can be revoked: a password-reset link used once
        $reset = Auth::issueToken(['sub' => 5], 3600, type: 'password-reset');
        $rc = Auth::verifyToken($reset, type: 'password-reset', checkRevoked: true);
        Auth::revokeToken($rc['jti'], $rc['exp']);
        Assert::same(null, Auth::verifyToken($reset, type: 'password-reset', checkRevoked: true), 'a used reset link');
    }

    private function everyTokenOfAUserIssuedBeforeNowCanBeRevoked(): void
    {
        Auth::useRevocationStore($this->memoryStore());
        Auth::configure(secret: self::USER_SECRET);
        Auth::useStatelessToken();
        $earlier = time() - 5;
        $byId = Auth::issueToken(['id' => 5, 'iat' => $earlier], 900, type: Auth::TOKEN_ACCESS);
        $bySub = Auth::issueToken(['sub' => 5, 'name' => 'Five', 'iat' => $earlier], 900, type: Auth::TOKEN_ACCESS);
        $stringId = Auth::issueToken(['id' => '5', 'iat' => $earlier], 900, type: Auth::TOKEN_ACCESS);
        $other = Auth::issueToken(['id' => 6, 'iat' => $earlier], 900, type: Auth::TOKEN_ACCESS);
        Assert::true($this->signedInWith($byId) && $this->signedInWith($bySub), 'signed in before');

        Auth::revokeUserTokens(5);
        Assert::same(false, $this->signedInWith($byId), 'a token of the user (id claim)');
        Assert::same(false, $this->signedInWith($bySub), 'a token of the user (sub claim)');
        Assert::same(false, $this->signedInWith($stringId), 'the same id as a string');
        Assert::true($this->signedInWith($other), 'another user\'s token');
        $fresh = Auth::issueToken(['id' => 5], 900, type: Auth::TOKEN_ACCESS);
        Assert::true($this->signedInWith($fresh), 'a token issued after the call (a new sign-in) works');

        // Within one second: a token from just before the call is revoked, the one handed back right after works
        $before = Auth::issueToken(['id' => 5], 900, type: Auth::TOKEN_ACCESS);
        usleep(2);
        Auth::revokeUserTokens(5);
        usleep(2);
        $after = Auth::issueToken(['id' => 5], 900, type: Auth::TOKEN_ACCESS);
        Assert::same(false, $this->signedInWith($before), 'revoked even in the same second');
        Assert::true($this->signedInWith($after), 'the new token right after the revocation works');
        // A token with only a whole-second iat counts from the start of its second
        $wholeSecond = Auth::issueToken(['id' => 5, 'iat' => time()], 900, type: Auth::TOKEN_ACCESS);
        Assert::same(false, $this->signedInWith($wholeSecond), 'an iat of this second, without iatu, is from before the call');

        // The id column of configure() names the user when there is no sub
        Auth::reset();
        Auth::useRevocationStore($this->memoryStore());
        Auth::configure(secret: self::USER_SECRET, idColumn: 'uid');
        Auth::useStatelessToken();
        $uid = Auth::issueToken(['uid' => 'u-77', 'iat' => $earlier], 900, type: Auth::TOKEN_ACCESS);
        Auth::revokeUserTokens('u-77');
        Assert::same(false, $this->signedInWith($uid), 'keyed by the configured id column');
    }

    private function logoutRevokesTheStatelessToken(): void
    {
        Auth::useRevocationStore($this->memoryStore());
        Auth::configure(secret: self::USER_SECRET);
        Auth::useStatelessToken();
        $token = Auth::issueToken(['id' => 8], 900, type: Auth::TOKEN_ACCESS);
        $_SERVER['HTTP_AUTHORIZATION'] = "Bearer {$token}";
        Auth::clearCache();
        Assert::same(8, Auth::user()['id'] ?? null, 'signed in');
        Auth::logout();
        Assert::same(null, Auth::user(), 'signed out in this request');
        Auth::clearCache(); // the next request, with the same token
        Assert::same(null, Auth::user(), 'and the token no longer works');
        Assert::same(null, Auth::verifyToken($token, type: Auth::TOKEN_ACCESS, checkRevoked: true), 'for anyone who checks');
        unset($_SERVER['HTTP_AUTHORIZATION']);

        // From the cookie: logout drops it for the rest of the request (and, outside the CLI, expires it)
        $cookieToken = Auth::issueToken(['id' => 9], 900, type: Auth::TOKEN_ACCESS);
        $_COOKIE['lyn_token'] = $cookieToken;
        Auth::clearCache();
        Assert::same(9, Auth::user()['id'] ?? null);
        Auth::logout();
        Assert::true(!isset($_COOKIE['lyn_token']), 'the cookie is gone from this request');
        Assert::same(null, Auth::verifyToken($cookieToken, type: Auth::TOKEN_ACCESS, checkRevoked: true), 'and its token is revoked');

        Auth::clearCache();
        Auth::logout(); // no token: nothing to revoke, no error
        Assert::same(null, Auth::user());
    }

    private function revocationStoreIsPluggable(): void
    {
        $store = $this->memoryStore();
        Auth::useRevocationStore($store);
        Auth::configure(secret: self::USER_SECRET);
        $claims = Auth::verifyToken(Auth::issueToken(['id' => 2], 600, type: Auth::TOKEN_ACCESS), type: Auth::TOKEN_ACCESS);
        Auth::revokeToken($claims['jti'], $claims['exp']);
        $before = time();
        Auth::revokeUserTokens(2, longestTtl: 3600);
        Assert::same(['jti:' . $claims['jti'], 'sub:2'], array_keys($store->entries), 'the app\'s store gets both kinds of entry');
        Assert::same($claims['exp'] + Auth::CLOCK_LEEWAY, $store->entries['jti:' . $claims['jti']][1], 'a token is kept until it expires (plus the leeway)');
        Assert::true($store->entries['sub:2'][0] >= $before * 1_000_000 && $store->entries['sub:2'][0] < (time() + 1) * 1_000_000, 'a user\'s entry holds the time of the call, in microseconds');
        Assert::same(intdiv($store->entries['sub:2'][0], 1_000_000) + 3600 + Auth::CLOCK_LEEWAY, $store->entries['sub:2'][1], 'and is kept for longestTtl');

        Auth::revokeToken('gone', time() - Auth::CLOCK_LEEWAY - 1);
        Assert::same(false, isset($store->entries['jti:gone']), 'a token that has expired anyway is not stored');
    }

    private function revocationRecordsExpire(): void
    {
        $dir = $this->tempDir();
        $store = new FileTokenRevocations($dir);
        $store->put('jti:live', 1, time() + 60);
        $store->put('sub:5', 1234, time() + 60);
        // Written while still valid and dated back afterwards: put() prunes expired entries now and then, at random
        $store->put('jti:old', 1, time() + 60);
        $store->put('jti:older', 1, time() + 60);
        touch($dir . '/' . hash('sha256', 'jti:old'), time() - 1);
        touch($dir . '/' . hash('sha256', 'jti:older'), time() - 100);
        Assert::same([1, 1234], [$store->get('jti:live'), $store->get('sub:5')], 'entries are read back');
        Assert::same(4, count(glob($dir . '/*') ?: []));
        Assert::same(null, $store->get('jti:old'), 'an expired entry is gone');
        Assert::same(3, count(glob($dir . '/*') ?: []), 'and its file removed when read');
        Assert::same(1, $store->prune(), 'prune() removes the other expired one');
        Assert::same(2, count(glob($dir . '/*') ?: []));
        $store->put('sub:5', 2000, time() + 60);
        Assert::same(2000, $store->get('sub:5'), 'a new value replaces the old');
        Assert::same(null, (new FileTokenRevocations($dir))->get('missing'));

        // Through Auth: once its token has expired, the record goes too
        Auth::useRevocationStore($store);
        Auth::configure(secret: self::USER_SECRET);
        $claims = Auth::verifyToken(Auth::issueToken(['id' => 3], 600, type: Auth::TOKEN_ACCESS), type: Auth::TOKEN_ACCESS);
        Auth::revokeToken($claims['jti'], $claims['exp']);
        $file = $dir . '/' . hash('sha256', 'jti:' . $claims['jti']);
        Assert::same($claims['exp'] + Auth::CLOCK_LEEWAY, filemtime($file), 'the file is dated with when it can go');
        touch($file, time() - 1); // as if that time had come
        Assert::same(1, $store->prune());
        Assert::same(false, file_exists($file));
    }

    /** A file of the list that is damaged, or that this user may not read, doesn't make a token good again. */
    private function aListThatCantBeReadRefuses(): void
    {
        $dir = $this->tempDir();
        Auth::useRevocationStore(new FileTokenRevocations($dir));
        Auth::configure(secret: self::USER_SECRET);
        $issue = static fn (int $id): string => Auth::issueToken(['id' => $id], 600, type: Auth::TOKEN_ACCESS);
        $good = static fn (string $token): bool => Auth::verifyToken($token, type: Auth::TOKEN_ACCESS, checkRevoked: true) !== null;
        [$one, $all, $other] = [$issue(3), $issue(4), $issue(5)];
        $claims = Auth::verifyToken($one, type: Auth::TOKEN_ACCESS);
        Auth::revokeToken($claims['jti'], $claims['exp']);
        Auth::revokeUserTokens(4);
        $files = glob($dir . '/*') ?: [];
        Assert::same(2, count($files));
        foreach (['', '{', 'soon'] as $damage) {
            foreach ($files as $file) {
                $until = filemtime($file);
                file_put_contents($file, $damage);
                touch($file, $until);
            }
            Assert::same([false, false, true], array_map($good, [$one, $all, $other]), "a file with '{$damage}' in it");
        }
        $modes = DIRECTORY_SEPARATOR === '/' && (!function_exists('posix_geteuid') || posix_geteuid() !== 0) ? [[$files, 0], [[$dir], 0600]] : [];
        foreach ($modes as [$paths, $mode]) {
            foreach ($paths as $path) {
                chmod($path, $mode);
            }
            $found = array_map($good, [$one, $all]);
            foreach ($paths as $path) {
                chmod($path, 0700);
            }
            Assert::same([false, false], $found, 'without the right to read ' . implode(', ', $paths));
        }
        // Revoked anew, the file is whole again
        Auth::revokeUserTokens(4);
        usleep(10);
        Assert::same(true, $good($issue(4)));
    }

    /** PHP's is_executable() is false for every folder of Windows: one sign-out would have refused everybody's token there */
    private function onWindowsNoFolderIsExecutable(): void
    {
        file_put_contents($script = $this->tempDir() . '/windows.php', '<?php
            namespace Lyn\Auth { const PHP_OS_FAMILY = "Windows"; function is_executable(string $path): bool { return !is_dir($path); } }
            namespace {
                require $argv[1] . "/src/Autoloader.php"; \Lyn\Autoloader::register();
                $list = new \Lyn\Auth\FileTokenRevocations(__DIR__ . "/list");
                $list->put("jti:gone", 1, time() + 60);
                echo json_encode([$list->get("jti:gone"), $list->get("jti:good")]);
            }');
        exec(implode(' ', array_map(escapeshellarg(...), [Assert::php(), $script, dirname(__DIR__)])) . ' 2>&1', $out);
        Assert::same('[1,null]', implode("\n", $out));
    }

    private function defaultStoreOutlivesTheProcessAndIsPerSecret(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lyn-token-revocations';
        $existing = glob($root . '/*') ?: [];
        $secretA = 'skr-a-' . bin2hex(random_bytes(6));
        $secretB = 'skr-b-' . bin2hex(random_bytes(6));
        try {
            Auth::configure(secret: $secretA);
            Auth::useStatelessToken();
            $a = Auth::issueToken(['id' => 5, 'iat' => time() - 5], 900, type: Auth::TOKEN_ACCESS);
            Auth::revokeUserTokens(5);

            // Another worker on this host: nothing in memory, same files
            Auth::reset();
            Auth::configure(secret: $secretA);
            Auth::useStatelessToken();
            Assert::same(false, $this->signedInWith($a), 'revoked for every worker of the host');

            // An app with another secret doesn't share the revocations (nor the tokens)
            Auth::reset();
            Auth::configure(secret: $secretB);
            Auth::useStatelessToken();
            $b = Auth::issueToken(['id' => 5, 'iat' => time() - 5], 900, type: Auth::TOKEN_ACCESS);
            Assert::true($this->signedInWith($b), 'another app\'s user 5 is untouched');
        } finally {
            foreach (array_diff(glob($root . '/*') ?: [], $existing) as $dir) {
                self::removeDir($dir);
            }
        }
    }

    // --- Helpers ------------------------------------------------------------------------------------------

    private function billingNode(): void
    {
        Mesh::identify('billing', isolated: true);
        ServerRegistry::register('Lyn\Tests\skr_charge', 'Lyn\Tests\skr_charge');
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: array<string, mixed>}
     */
    private function send(string $body, ?string $token, array $headers = []): array
    {
        $headers += self::RPC_HEADERS;
        if ($token !== null) {
            $headers['authorization'] = "Bearer {$token}";
        }
        return ServerRegistry::handle(new RpcRequest('POST', $headers, $body));
    }

    /**
     * An Ed25519 service token, made here rather than by ServiceAuth so the format is pinned:
     * `ed25519.` base64url(JSON claims) `.` base64url(signature of everything before the last dot).
     *
     * @param array<string, mixed> $extra claims to add or override
     */
    private function edToken(string $caller, string $body, ?string $signer = null, array $extra = [], string $audience = 'billing'): string
    {
        $claims = $extra + [
            'svc' => $caller, 'bh' => hash('sha256', $body), 'jti' => bin2hex(random_bytes(16)),
            'iat' => time(), 'exp' => time() + 60, 'typ' => Auth::TOKEN_SERVICE, 'aud' => $audience,
        ];
        $signed = 'ed25519.' . self::b64url((string) json_encode($claims));
        return $signed . '.' . self::b64url(sodium_crypto_sign_detached($signed, $this->keys[$signer ?? $caller]['secret']));
    }

    /** @return array<string, mixed>|null the claims of an Ed25519 token signed by $signer's key */
    private function openEdToken(string $token, string $signer): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== 'ed25519') {
            return null;
        }
        $sig = base64_decode(strtr($parts[2], '-_', '+/'), true);
        if ($sig === false || !sodium_crypto_sign_verify_detached($sig, "ed25519.{$parts[1]}", $this->keys[$signer]['public'])) {
            return null;
        }
        return json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
    }

    private function pub(string $name): string
    {
        return base64_encode($this->keys[$name]['public']);
    }

    private function signedInWith(string $token, bool $bearer = false): bool
    {
        unset($_COOKIE['lyn_token'], $_SERVER['HTTP_AUTHORIZATION']);
        if ($bearer) {
            $_SERVER['HTTP_AUTHORIZATION'] = "Bearer {$token}";
        } else {
            $_COOKIE['lyn_token'] = $token;
        }
        Auth::clearCache();
        try {
            return Auth::check();
        } finally {
            unset($_COOKIE['lyn_token'], $_SERVER['HTTP_AUTHORIZATION']);
            Auth::clearCache();
        }
    }

    private function memoryStore(): TokenRevocations
    {
        return new class () implements TokenRevocations {
            /** @var array<string, array{0: int, 1: int}> key => [value, until] */
            public array $entries = [];

            public function put(string $key, int $value, int $until): void
            {
                $this->entries[$key] = [$value, $until];
            }

            public function get(string $key): ?int
            {
                $e = $this->entries[$key] ?? null;
                return $e !== null && $e[1] >= time() ? $e[0] : null;
            }
        };
    }

    /** @param list<mixed> $args */
    private static function body(string $fn, array $args): string
    {
        return (string) json_encode(['fn' => $fn, 'args' => $args]);
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lyn-skr-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $this->tempDirs[] = $dir;
        return $dir;
    }

    private static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            is_dir($file) ? self::removeDir($file) : @unlink($file);
        }
        @rmdir($dir);
    }
}

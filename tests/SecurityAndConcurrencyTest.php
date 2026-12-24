<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Closure;
use InvalidArgumentException;
use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Cli\AppScaffold;
use Lyn\Cli\UiScaffold;
use Lyn\Db\Db;
use Lyn\Dev\Profiler;
use Lyn\Dev\Studio;
use Lyn\Http\App;
use Lyn\Http\Cors;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Middleware;
use Lyn\Project;
use Lyn\Runtime\PrivateDir;
use Lyn\Runtime\ServerRegistry;
use PDOException;

#[Middleware(DenyRpcMiddleware::class)]
function sec_guarded_rpc(): string
{
    return 'never-reached';
}

final class DenyRpcMiddleware
{
    public function __invoke(Request $req, Closure $next): Response
    {
        return Response::json(['error' => 'Blocked by RPC middleware'], 403);
    }
}

final class SecurityAndConcurrencyTest
{
    public function run(): void
    {
        $this->foldersNobodyElseCanChange();
        Db::reset();
        Auth::reset();
        RateLimiter::reset();
        ServerRegistry::reset();

        // 1. UiScaffold field type injection blocked
        Assert::throws(static fn () => UiScaffold::parseFields("name:string']; system('id'); //,price:float"), 'Unknown type', 'code in a type is refused');
        Assert::throws(static fn () => UiScaffold::parseFields("name:string:nullable']; system('id'); //"), 'after its type comes');
        Assert::same('float', UiScaffold::parseFields('price:float')[0]['type']);

        // 2. CORS wildcard + allowCredentials rejected
        $corsThrew = false;
        try {
            new Cors(allowedOrigins: ['*'], allowCredentials: true);
        } catch (InvalidArgumentException) {
            $corsThrew = true;
        }
        Assert::true($corsThrew, 'Cors rejects allowCredentials=true with wildcard *');

        // 3. Auth::verifyToken strictly requires exp claim
        Auth::configure(secret: 'audit-secret-key');
        $payload = rtrim(strtr(base64_encode('{"sub":1}'), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'audit-secret-key', true)), '+/', '-_'), '=');
        Assert::same(null, Auth::verifyToken("{$payload}.{$sig}"), 'token without exp claim rejected');

        // 4. #[Middleware] enforced on Server Functions (RPC)
        ServerRegistry::register('Lyn\\Tests\\sec_guarded_rpc', 'Lyn\\Tests\\sec_guarded_rpc');
        $rpcRes = ServerRegistry::dispatch(json_encode(['fn' => 'Lyn\\Tests\\sec_guarded_rpc', 'args' => []]));
        Assert::same(403, $rpcRes['status'], '#[Middleware] enforced on RPC server function');
        Assert::same('Blocked by RPC middleware', $rpcRes['body']['error'] ?? null, 'middleware error propagated');

        // 5. File-backed RateLimiter atomic flock
        $rlDir = sys_get_temp_dir() . '/lyn_rl_' . bin2hex(random_bytes(4));
        RateLimiter::useDirectory($rlDir);
        try {
            Assert::true(RateLimiter::attempt('burst:k', 2, 60, null, 2000), 'file RL hit 1');
            Assert::true(RateLimiter::attempt('burst:k', 2, 60, null, 2001), 'file RL hit 2');
            Assert::same(false, RateLimiter::attempt('burst:k', 2, 60, null, 2002), 'file RL hit 3 blocked');
        } finally {
            RateLimiter::clear('burst:k');
            @rmdir($rlDir);
            RateLimiter::reset();
        }

        // 6. Db::transaction() BEGIN IMMEDIATE + automatic retry on transient lock error
        Db::connect('sqlite::memory:');
        $tries = 0;
        $txResult = Db::transaction(static function () use (&$tries): string {
            $tries++;
            if ($tries === 1) {
                throw new PDOException('SQLSTATE[HY000]: General error: 5 database is locked', 0);
            }
            return 'committed-on-retry';
        }, attempts: 3);
        Assert::same(2, $tries, 'Db::transaction retried transient SQLITE_BUSY');
        Assert::same('committed-on-retry', $txResult, 'Db::transaction succeeded after retry');

        // 7. Studio security hardening: loopback-only, Origin vs Host, X-Frame-Options, ui/export, db/query
        $dir = sys_get_temp_dir() . '/lyn_sec_studio_' . bin2hex(random_bytes(4));
        try {
            AppScaffold::createApp($dir);
            $project = Project::fromConfigFile($dir . '/lyn.json');
            $profiler = new Profiler($project->cacheDir());
            $studio = new Studio($project, $profiler);

            // Non-loopback IP blocked by default
            $lanReq = new Request('GET', Studio::PREFIX, [], [], '', [], '192.168.1.50');
            Assert::same(403, $studio->handle($lanReq)->status, 'Studio blocks non-loopback IP without explicit guard');

            // Loopback allowed + clickjacking headers set
            $localResp = $studio->handle(new Request('GET', Studio::PREFIX, [], [], '', [], '127.0.0.1'));
            Assert::same(200, $localResp->status, 'Studio allows 127.0.0.1');
            Assert::same('DENY', $localResp->headers['X-Frame-Options'] ?? null, 'Studio sets X-Frame-Options: DENY');
            Assert::same('no-referrer', $localResp->headers['Referrer-Policy'] ?? null, 'Studio sets Referrer-Policy: no-referrer');

            // Cross-origin mutation rejected via Origin vs Host
            $crossOrigin = new Request('POST', Studio::PREFIX . '/api/migrations/run', [], [
                'x-lyn-studio' => '1',
                'origin' => 'https://evil.example',
                'host' => '127.0.0.1:8090',
            ], '', [], '127.0.0.1');
            Assert::same(403, $studio->handle($crossOrigin)->status, 'Studio rejects cross-origin Origin header');

            // DNS rebinding: attacker.example re-pointed at 127.0.0.1 is same-origin with itself, so the request
            // comes from loopback with Studio's header, Sec-Fetch-Site: same-origin and Origin matching Host
            $rebound = static fn (string $method, string $path, string $body = ''): Request => new Request($method, Studio::PREFIX . $path, [], [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
                'sec-fetch-site' => 'same-origin',
                'origin' => 'http://rebind.attacker.example:8080',
                'host' => 'rebind.attacker.example:8080',
            ], $body, [], '127.0.0.1');
            $createTable = $studio->handle($rebound('POST', '/api/db/query', (string) json_encode(['sql' => 'CREATE TABLE pwned (x)', 'allowWrite' => true])));
            Assert::same(403, $createTable->status, 'Studio refuses a write from a DNS-rebinding host name');
            Assert::contains('LYN_STUDIO_HOSTS=rebind.attacker.example', $createTable->body, 'the refusal says how to allow a host name');
            Assert::same(403, $studio->handle($rebound('GET', '/api/db/tables'))->status, 'Studio refuses a read from a DNS-rebinding host name');
            Assert::same(403, $studio->handle($rebound('GET', ''))->status, 'Studio refuses its page to a DNS-rebinding host name');
            Assert::same(403, $studio->handle(new Request('GET', Studio::PREFIX, [], ['host' => 'localhost.attacker.example'], '', [], '127.0.0.1'))->status, 'a name merely starting with localhost is refused');
            Assert::same(403, $studio->handle(new Request('GET', Studio::PREFIX, [], ['host' => '[::1'], '', [], '127.0.0.1'))->status, 'a malformed IPv6 Host is refused');

            // Names that can't be re-pointed: localhost, *.localhost, IP addresses, any port; no Host (not a browser)
            foreach (['localhost', 'localhost:8080', 'LocalHost:8080', 'myapp.localhost:8080', '127.0.0.1:8080', '[::1]:8080', '192.168.1.20:8080', null] as $host) {
                $headers = $host === null ? [] : ['host' => $host];
                $resp = $studio->handle(new Request('GET', Studio::PREFIX, [], $headers, '', [], '127.0.0.1'));
                Assert::same(200, $resp->status, 'Studio answers to host ' . ($host ?? '(none)'));
            }

            // Names the developer allows: as a constructor list, or LYN_STUDIO_HOSTS (what lyn serve --host sets)
            $named = new Request('GET', Studio::PREFIX, [], ['host' => 'MyApp.test:8080'], '', [], '127.0.0.1');
            Assert::same(403, $studio->handle($named)->status, 'an unlisted /etc/hosts name is refused');
            Assert::same(200, (new Studio($project, $profiler, allowedHosts: ['myapp.test']))->handle($named)->status, 'allowedHosts adds a name');
            putenv(Studio::HOSTS_ENV . '=other.test, myapp.test:9000');
            try {
                Assert::same(200, $studio->handle($named)->status, 'LYN_STUDIO_HOSTS adds names, ignoring case and port');
            } finally {
                putenv(Studio::HOSTS_ENV);
            }

            // Behind a guard (Studio opened at a real domain), Host is checked only when names are listed
            $staging = new Request('GET', Studio::PREFIX, [], ['host' => 'studio.example.com'], '', [], '203.0.113.9');
            $allowAll = static fn (): bool => true;
            Assert::same(200, (new Studio($project, $profiler, guard: $allowAll))->handle($staging)->status, 'a guard without allowedHosts answers to any name');
            $listed = new Studio($project, $profiler, guard: $allowAll, allowedHosts: ['studio.example.com']);
            Assert::same(200, $listed->handle($staging)->status, 'a guard with allowedHosts answers to a listed name');
            $other = new Request('GET', Studio::PREFIX, [], ['host' => 'rebind.attacker.example'], '', [], '203.0.113.9');
            Assert::same(403, $listed->handle($other)->status, 'a guard with allowedHosts refuses other names');
            $ipHost = new Request('GET', Studio::PREFIX, [], ['host' => '127.0.0.1:8080'], '', [], '127.0.0.1');
            Assert::same(403, $listed->handle($ipHost)->status, 'a guard with allowedHosts answers only to them');

            // ui/export blocks non-.lyn files like .env
            $exportEnv = new Request('POST', Studio::PREFIX . '/api/ui/export', [], [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['file' => '.env']), [], '127.0.0.1');
            Assert::same(404, $studio->handle($exportEnv)->status, 'Studio ui/export refuses .env');

            // db/query blocks mutating PRAGMA and multi-statement SQL when allowWrite=false
            $pragmaWrite = new Request('POST', Studio::PREFIX . '/api/db/query', [], [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['sql' => 'PRAGMA writable_schema = ON']), [], '127.0.0.1');
            Assert::same(403, $studio->handle($pragmaWrite)->status, 'Studio blocks mutating PRAGMA');

            $multiStmt = new Request('POST', Studio::PREFIX . '/api/db/query', [], [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['sql' => 'SELECT 1; DROP TABLE users']), [], '127.0.0.1');
            Assert::same(403, $studio->handle($multiStmt)->status, 'Studio blocks multi-statement SQL');

            // Profiler file permissions 0600
            $profiler->recordRequest(new Request('GET', '/test'), Response::text('ok'), 1.2);
            $profFile = $project->cacheDir() . '/studio-profiler.json';
            Assert::true(is_file($profFile), 'profiler file written');
            Os::assertMode(0600, $profFile, 'profiler file restricted to 0600');
        } finally {
            self::rmDir($dir);
            Db::reset();
            Auth::reset();
            ServerRegistry::reset();
        }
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

    /** Compiled code, locks and revoked tokens are in the temp folder: one that another account could change is refused */
    private function foldersNobodyElseCanChange(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return; // no modes there
        }
        $root = sys_get_temp_dir() . '/lyn_private_' . bin2hex(random_bytes(4));
        mkdir($root, 0700);
        try {
            Assert::same("{$root}/new", PrivateDir::ensure("{$root}/new"));
            Assert::same(0700, fileperms("{$root}/new") & 0777);
            chmod("{$root}/new", 0755);
            Assert::same("{$root}/new", PrivateDir::ensure("{$root}/new"), 'others may read it');
            foreach ([0770, 0707, 0720, 0702] as $mode) {
                chmod("{$root}/new", $mode);
                Assert::throws(static fn () => PrivateDir::ensure("{$root}/new"), "{$root}/new can't be used", decoct($mode));
            }
            chmod("{$root}/new", 0700);
            symlink("{$root}/new", "{$root}/link");
            symlink("{$root}/nowhere", "{$root}/dangling");
            file_put_contents("{$root}/file", '');
            foreach (['link', 'dangling', 'file', 'no/such/parent'] as $name) {
                Assert::throws(static fn () => PrivateDir::ensure("{$root}/{$name}"), "{$name} can't be used", $name);
            }
            Assert::true(!file_exists("{$root}/nowhere"), 'nothing is made where a link leads');
            // Without ext-posix the account is that of a new file
            file_put_contents("{$root}/temp.php", '<?php require ' . var_export(dirname(__DIR__) . '/src/Runtime/PrivateDir.php', true) . '; echo Lyn\Runtime\PrivateDir::temp("x");');
            file_put_contents("{$root}/no-posix.ini", 'disable_functions=posix_geteuid');
            $command = 'PHP_INI_SCAN_DIR=:' . escapeshellarg($root) . ' TMPDIR=' . escapeshellarg($root) . ' ' . Assert::phpCommand() . ' ' . escapeshellarg("{$root}/temp.php");
            Assert::same("{$root}/lyn-" . fileowner($root) . '/x', (string) shell_exec($command . ' 2>&1'));
        } finally {
            Os::remove($root);
        }
    }
}

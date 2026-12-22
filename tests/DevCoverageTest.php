<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Dev\Hmr;
use Lyn\Dev\HmrBinary;
use Lyn\Dev\Profiler;
use Lyn\Dev\Studio;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;
use Lyn\Queue\Queue;
use Lyn\Runtime\Loader;
use Lyn\Ui\UiKit;

/**
 * Comprehensive coverage for src/Dev/*: Studio API endpoints & security checks,
 * Profiler request/exception/redaction/truncation paths, Hmr scanning & response,
 * and HmrBinary PATH discovery & checksum error paths.
 */
final class DevCoverageTest
{
    /** @var list<string> */
    private array $dirs = [];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    public function run(): void
    {
        foreach (['LYN_HMR_BIN', 'LYN_HMR_RELEASES', 'PATH', Studio::HOSTS_ENV] as $k) {
            $this->savedEnv[$k] = getenv($k);
        }

        try {
            $this->testStudioApiAndSecurity();
            $this->testProfilerPaths();
            $this->testHmrAndHmrBinary();
        } finally {
            foreach ($this->savedEnv as $k => $v) {
                putenv($v === false ? $k : "{$k}={$v}");
            }
            Auth::reset();
            Session::reset();
            Db::reset();
            Queue::reset();
            Loader::use(null);
            foreach ($this->dirs as $d) {
                self::rmdir($d);
            }
        }
    }

    private function testStudioApiAndSecurity(): void
    {
        Db::reset();
        Auth::reset();
        Session::reset();
        Queue::reset();

        $dir = $this->tempDir();
        @mkdir("{$dir}/ui/Pages", 0775, true);
        @mkdir("{$dir}/public", 0775, true);
        @mkdir("{$dir}/database/migrations", 0775, true);
        file_put_contents("{$dir}/lyn.json", '{"sources": {"ui": "DevStu\\\\Ui"}}');
        file_put_contents("{$dir}/ui/Pages/Index.lyn", <<<'PHP'
            <?php
            namespace DevStu\Ui\Pages;
            use Lyn\Auth;
            use Lyn\Route;
            #[Auth]
            function save_note(string $msg): string { return $msg; }
            #[Route('/api/dev-ping', method: 'GET')]
            #[Auth]
            function dev_ping(): array { return ['ok' => true]; }
            function Index(): mixed { $n = state(''); return <button onClick={() => save_note($n)}>go</button>; }
            PHP);

        $project = Project::fromConfigFile("{$dir}/lyn.json");
        $profiler = new Profiler($project->cacheDir());
        $studio = new Studio($project, $profiler, '/_lyn/studio');
        $hdr = ['host' => '127.0.0.1:8080', Studio::HEADER => '1'];

        // Unknown subpath -> 404
        Assert::same(404, $studio->handle(new Request('GET', '/_lyn/studio/unknown', [], $hdr, '', [], '127.0.0.1'))->status);

        // Services, routes, security matrix (covers endpoints + pages + RPC symbols)
        $rSvc = $studio->handle(new Request('GET', '/_lyn/studio/api/services', [], $hdr, '', [], '127.0.0.1'));
        Assert::same(200, $rSvc->status);
        Assert::contains('"services"', $rSvc->body);

        $rRoutes = $studio->handle(new Request('GET', '/_lyn/studio/api/routes', [], $hdr, '', [], '127.0.0.1'));
        Assert::same(200, $rRoutes->status);
        Assert::contains('/api/dev-ping', $rRoutes->body);

        $rSec = $studio->handle(new Request('GET', '/_lyn/studio/api/middlewares', [], $hdr, '', [], '127.0.0.1'));
        Assert::same(200, $rSec->status);
        Assert::contains('endpoint', $rSec->body);

        // Origin / Host normalization branches (same-origin IPv6, implicit default port, malformed origin, bare IPv6 host)
        $rIpv6 = $studio->handle(new Request('POST', '/_lyn/studio/api/profiler/clear', [], [
            'host' => '[::1]:8080',
            'origin' => 'http://[::1]:8080',
            Studio::HEADER => '1',
        ], '{}', [], '::1'));
        Assert::same(200, $rIpv6->status);

        $rDefPort = $studio->handle(new Request('POST', '/_lyn/studio/api/profiler/clear', [], [
            'host' => '127.0.0.1',
            'origin' => 'http://127.0.0.1',
            Studio::HEADER => '1',
        ], '{}', [], '127.0.0.1'));
        Assert::same(200, $rDefPort->status);

        $rBadOrigin = $studio->handle(new Request('POST', '/_lyn/studio/api/profiler/clear', [], [
            'host' => '127.0.0.1',
            'origin' => 'not-a-valid-url',
            Studio::HEADER => '1',
        ], '{}', [], '127.0.0.1'));
        Assert::same(403, $rBadOrigin->status);

        $rBareV6 = $studio->handle(new Request('GET', '/_lyn/studio/api/services', [], [
            'host' => '::1',
            Studio::HEADER => '1',
        ], '', [], '::1'));
        Assert::same(200, $rBareV6->status);

        // DB/Migration/Queue endpoints when NOT connected
        Assert::contains('"connected":false', $studio->handle(new Request('GET', '/_lyn/studio/api/db/tables', [], $hdr, '', [], '127.0.0.1'))->body);
        Assert::same(400, $studio->handle(new Request('GET', '/_lyn/studio/api/db/rows', [], $hdr, '', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/db/query', [], $hdr, '{"sql":"SELECT 1"}', [], '127.0.0.1'))->status);
        Assert::contains('"connected":false', $studio->handle(new Request('GET', '/_lyn/studio/api/migrations', [], $hdr, '', [], '127.0.0.1'))->body);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/migrations/run', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/migrations/rollback', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::contains('"connected":false', $studio->handle(new Request('GET', '/_lyn/studio/api/queue', [], $hdr, '', [], '127.0.0.1'))->body);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/queue/work', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/queue/retry', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/queue/forget', [], $hdr, '{}', [], '127.0.0.1'))->status);

        // Connect DB and test DB tables, rows, non-SELECT SQL, quoted strings, migrations, queue retry/delete all & error paths, impersonate
        Db::connect('sqlite::memory:');
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role')->default('admin');
        });
        Db::table('users')->insert([
            'name' => 'Dev User',
            'email' => 'dev@example.test',
            'password' => Auth::hash('secret'),
            'role' => 'admin',
        ]);

        $rTables = $studio->handle(new Request('GET', '/_lyn/studio/api/db/tables', [], $hdr, '', [], '127.0.0.1'));
        Assert::same(200, $rTables->status);
        Assert::contains('"users"', $rTables->body);

        Assert::same(404, $studio->handle(new Request('GET', '/_lyn/studio/api/db/rows', ['table' => 'nope'], $hdr, '', [], '127.0.0.1'))->status);
        $rRows = $studio->handle(new Request('GET', '/_lyn/studio/api/db/rows', ['table' => 'users', 'page' => '1', 'perPage' => '10'], $hdr, '', [], '127.0.0.1'));
        Assert::same(200, $rRows->status);
        Assert::contains('dev@example.test', $rRows->body);

        // Empty SQL -> 400; INSERT statement (non-SELECT) + single/double quotes in SQL -> statement response
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/db/query', [], $hdr, '{"sql":""}', [], '127.0.0.1'))->status);
        $rStmt = $studio->handle(new Request('POST', '/_lyn/studio/api/db/query', [], $hdr, json_encode([
            'sql' => 'UPDATE "users" SET name = \'Updated Dev\' WHERE id = 1',
            'allowWrite' => true,
        ]) ?: '', [], '127.0.0.1'));
        Assert::same(200, $rStmt->status);
        Assert::contains('"type":"statement"', $rStmt->body);

        // Migrations status when connected
        $rMigs = $studio->handle(new Request('GET', '/_lyn/studio/api/migrations', [], $hdr, '', [], '127.0.0.1'));
        Assert::same(200, $rMigs->status);
        Assert::contains('"connected":true', $rMigs->body);

        // Queue retry all, retry missing id, delete-failed all, delete-failed missing id
        Queue::ensureTables();
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/queue/retry', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::same(200, $studio->handle(new Request('POST', '/_lyn/studio/api/queue/retry', [], $hdr, '{"all":true}', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/queue/forget', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::same(200, $studio->handle(new Request('POST', '/_lyn/studio/api/queue/forget', [], $hdr, '{"all":true}', [], '127.0.0.1'))->status);

        // Impersonate: empty -> 400, by matching email in accounts, by numeric ID not in accounts
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/impersonation/start', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::same(200, $studio->handle(new Request('POST', '/_lyn/studio/api/impersonation/start', [], $hdr, '{"email":"dev@example.test"}', [], '127.0.0.1'))->status);
        // Nobody has this id: the session stays with the account it was given
        Assert::same(404, $studio->handle(new Request('POST', '/_lyn/studio/api/impersonation/start', [], $hdr, '{"id":"999"}', [], '127.0.0.1'))->status);

        // UI & remote validation errors + ui/install + catch(Throwable) -> 500
        Assert::same(400, $studio->handle(new Request('GET', '/_lyn/studio/api/ui/remote/preview', [], $hdr, '', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('GET', '/_lyn/studio/api/ui/remote/demo', [], ['host' => '127.0.0.1:8080', 'sec-fetch-site' => 'same-origin'], '', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/ui/remote/install', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/ui/add', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/ui/crud', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/ui/export', [], $hdr, '{}', [], '127.0.0.1'))->status);
        Assert::same(400, $studio->handle(new Request('POST', '/_lyn/studio/api/ui/install', [], $hdr, '{}', [], '127.0.0.1'))->status);

        // Export a real bundle and install via /api/ui/install
        $compPath = UiKit::add('Pagination', "{$dir}/ui/Components", 'DevStu\\Ui\\Components', overwrite: true);
        $bundleJson = json_encode(UiKit::export($compPath, "{$dir}/tmp.lyn-ui.json", ['name' => 'StuPager'])) ?: '';
        // A bundle under another name with the same component: two of them would break the build
        $twice = $studio->handle(new Request('POST', '/_lyn/studio/api/ui/install', [], $hdr, json_encode(['bundle' => $bundleJson]) ?: '', [], '127.0.0.1'));
        Assert::same(500, $twice->status);
        Assert::contains('is already declared in', $twice->body);
        unlink($compPath);
        $rInstall = $studio->handle(new Request('POST', '/_lyn/studio/api/ui/install', [], $hdr, json_encode(['bundle' => $bundleJson, 'force' => true]) ?: '', [], '127.0.0.1'));
        Assert::same(200, $rInstall->status);
        Assert::contains('"ok":true', $rInstall->body);

        // Invalid bundle JSON triggers catch(Throwable) -> 500
        $r500 = $studio->handle(new Request('POST', '/_lyn/studio/api/ui/install', [], $hdr, json_encode(['bundle' => '{bad-json']) ?: '', [], '127.0.0.1'));
        Assert::same(500, $r500->status);

        // Diagnostics with a broken .lyn file
        file_put_contents("{$dir}/ui/Broken.lyn", "<?php\nnamespace DevStu\\Ui;\nfunction Broken(): mixed { return <div>; }\n");
        $rDiag = $studio->handle(new Request('GET', '/_lyn/studio/api/diagnostics', [], $hdr, '', [], '127.0.0.1'));
        Assert::same(200, $rDiag->status);
        Assert::contains('Broken.lyn', $rDiag->body);
    }

    private function testProfilerPaths(): void
    {
        Auth::reset();
        Session::reset();

        $dir = $this->tempDir();
        $cacheDir = "{$dir}/nested/prof-cache";
        $profiler = new Profiler($cacheDir);

        // Non-existent cache dir & file -> empty entries, clear is safe
        Assert::same([], $profiler->entries());
        $profiler->clear();

        // Log in a user so userSummary() runs
        Auth::login(['id' => 10, 'name' => 'Prof User', 'email' => 'p@example.test', 'role' => 'admin']);

        // Form-urlencoded body with secret + query binding redaction
        $formReq = new Request(
            'POST',
            '/login',
            [],
            ['content-type' => 'application/x-www-form-urlencoded'],
            'email=p%40example.test&password=UltraSecretValue99',
            [],
            '127.0.0.1',
        );
        $profiler->recordRequest(
            $formReq,
            Response::text('ok'),
            12.3,
            [['sql' => 'INSERT INTO users (email, password) VALUES (?, ?)', 'bindings' => ['p@example.test', 'UltraSecretValue99'], 'ms' => 1.2]],
            ['route' => '/login'],
        );

        // Plain-text oversized body (> MAX_BODY_CHARS) + empty body
        $bigReq = new Request('POST', '/upload', [], ['content-type' => 'text/plain'], str_repeat('X', 20000), [], '127.0.0.1');
        $profiler->recordRequest($bigReq, Response::text('ok'), 3.1, [], []);
        $emptyReq = new Request('GET', '/empty', [], [], '', [], '127.0.0.1');
        $profiler->recordRequest($emptyReq, Response::text('ok'), 1.0, [], []);

        // RPC batch payload (including invalid function name and missing fn)
        $batchReq = new Request(
            'POST',
            '/_lyn/rpc',
            [],
            ['content-type' => 'application/json'],
            json_encode([
                'batch' => [
                    ['fn' => '123-invalid!!', 'args' => ['a' => 1]],
                    ['args' => ['only' => true]],
                ],
            ]) ?: '',
            [],
            '127.0.0.1',
        );
        $profiler->recordRequest($batchReq, Response::json(['ok' => true]), 2.5, [], []);

        // recordException()
        $projDir = $this->tempDir();
        @mkdir("{$projDir}/ui", 0775, true);
        file_put_contents("{$projDir}/lyn.json", '{"sources": {"ui": "ProfEx\\\\Ui"}}');
        $proj = Project::fromConfigFile("{$projDir}/lyn.json");
        $profiler->recordException(new \RuntimeException('profiled crash'), $proj, $emptyReq, 5.0, [], ['route' => '/boom']);

        // sanitizeValue edge cases via ReflectionMethod: deep nesting, >100 items, sensitive key, >1024 string, object
        $san = new \ReflectionMethod(Profiler::class, 'sanitizeValue');
        $deep = ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => ['g' => ['h' => 'too-deep']]]]]]]];
        Assert::contains('…', json_encode($san->invoke(null, $deep), JSON_UNESCAPED_UNICODE) ?: '');

        $bigArr = [];
        for ($i = 0; $i < 105; $i++) {
            $bigArr["k{$i}"] = $i;
        }
        $bigArr['api_token'] = 'secret-val';
        $sanBig = $san->invoke(null, $bigArr);
        Assert::true(isset($sanBig['…']));
        $sanSec = $san->invoke(null, ['api_token' => 'secret-val', 'long' => str_repeat('a', 1200), 'obj' => new \stdClass()]);
        Assert::same('••••••••', $sanSec['api_token']);
        Assert::true(str_ends_with((string) $sanSec['long'], '…'));
        Assert::same('stdClass', $sanSec['obj']);

        // Exceed MAX_ENTRIES (100) to hit array_slice trimming
        for ($i = 0; $i < 102; $i++) {
            $profiler->recordRequest($emptyReq, Response::text('ok'), 0.1, [], []);
        }
        Assert::same(80, count($profiler->entries()));

        $profiler->clear();
        Assert::same([], $profiler->entries());
    }

    private function testHmrAndHmrBinary(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        // Hmr scanning project .lyn + extra PHP views dir + public CSS dir + response()
        $dir = $this->tempDir();
        @mkdir("{$dir}/ui", 0775, true);
        @mkdir("{$dir}/views", 0775, true);
        @mkdir("{$dir}/public", 0775, true);
        file_put_contents("{$dir}/lyn.json", '{"sources": {"ui": "HmrCov\\\\Ui"}}');
        file_put_contents("{$dir}/ui/A.lyn", "<?php\nnamespace HmrCov\\Ui;\nfunction A(): mixed { return <p>a</p>; }\n");
        file_put_contents("{$dir}/views/home.php", "<?php echo 'hi';\n");
        file_put_contents("{$dir}/public/app.css", "body { color: red; }\n");

        $proj = Project::fromConfigFile("{$dir}/lyn.json");
        $hmr = new Hmr($proj, "{$dir}/public", ["{$dir}/views"]);
        $res = $hmr->response();
        Assert::same(200, $res->status);
        $fp = json_decode($res->body, true);
        Assert::true(is_array($fp) && isset($fp['code'], $fp['css']));

        // HmrBinary::find() searching PATH when LYN_HMR_BIN is unset
        $binDir = $this->tempDir();
        $fakeBin = "{$binDir}/lyn-hmr";
        file_put_contents($fakeBin, "#!/bin/sh\necho 'lyn-hmr v1.0.0 (protocol 1)'\n");
        chmod($fakeBin, 0755);
        putenv('LYN_HMR_BIN');
        putenv('PATH=' . $binDir . PATH_SEPARATOR . (string) getenv('PATH'));
        $found = HmrBinary::find();
        Assert::true($found !== null && is_file($found));

        // HmrBinary::install() when checksums file lacks the binary entry
        $mirror = "{$binDir}/mirror/latest/download";
        mkdir($mirror, 0775, true);
        file_put_contents("{$mirror}/lyn-hmr-linux-arm64", "binary-bytes");
        file_put_contents("{$mirror}/" . HmrBinary::CHECKSUMS, str_repeat('a', 64) . "  other-binary\n");
        $port = HmrBinary::freePort();
        $server = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", '-t', "{$binDir}/mirror"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        putenv("LYN_HMR_RELEASES=http://127.0.0.1:{$port}");
        try {
            $ready = false;
            for ($i = 0; $i < 60; $i++) {
                $s = @stream_socket_client("tcp://127.0.0.1:{$port}", $en, $es, 0.1);
                if ($s !== false) {
                    fclose($s);
                    $ready = true;
                    break;
                }
                usleep(50_000);
            }
            Assert::true($ready, 'hmr mirror ready');
            Assert::throws(
                static fn () => HmrBinary::install(null, "{$binDir}/out", 'linux', 'arm64'),
                'no checksum for lyn-hmr-linux-arm64',
            );
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_devcov_' . bin2hex(random_bytes(5));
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

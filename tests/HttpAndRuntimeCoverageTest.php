<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\FileTokenRevocations;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Model;
use Lyn\Db\Relation;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Http\App;
use Lyn\Http\Attributes;
use Lyn\Middleware;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Http\UploadedFile;
use Lyn\Integration\Islands;
use Lyn\Permission;
use Lyn\Permissions;
use Lyn\Project;
use Lyn\RateLimit;
use Lyn\Routing\Endpoints;
use Lyn\Runtime\ComponentContext;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;
use Lyn\Ui\ZIndex;
use Lyn\Validation\ValidationError;
use Lyn\Validation\Validator;
use ReflectionFunction;
use RuntimeException;

/** @internal */
final class HttpCovAuthor extends Model
{
    protected static string $table = 'hcov_authors';
    protected static bool $timestamps = false;
    protected static array $fillable = ['name'];

    public function books(): Relation
    {
        return $this->hasMany(HttpCovBook::class, 'author_id');
    }

    public function tags(): Relation
    {
        return $this->belongsToMany(HttpCovTag::class, 'hcov_author_tag', 'author_id', 'tag_id');
    }
}

/** @internal */
final class HttpCovBook extends Model
{
    protected static string $table = 'hcov_books';
    protected static bool $timestamps = false;
    protected static array $fillable = ['author_id', 'title'];
}

/** @internal */
final class HttpCovTag extends Model
{
    protected static string $table = 'hcov_tags';
    protected static bool $timestamps = false;
    protected static array $fillable = ['label'];

    public function notes(): Relation
    {
        return $this->hasMany(HttpCovNote::class, 'tag_id');
    }
}

/** @internal */
final class HttpCovNote extends Model
{
    protected static string $table = 'hcov_notes';
    protected static bool $timestamps = false;
    protected static array $fillable = ['tag_id', 'body'];
}

/** @internal */
final class HttpCovCallableMw
{
    public function __invoke(Request $req, \Closure $next): Response
    {
        return $next($req);
    }

    public function handle(Request $req, \Closure $next): Response
    {
        return $next($req);
    }
}

/** @internal */
final class HttpCovPlainRejectMw
{
    public function __invoke(Request $req, \Closure $next): Response
    {
        return Response::text('Plain denied', 403);
    }
}

/** @internal */
final class HttpCovEmptyOkMw
{
    public function __invoke(Request $req, \Closure $next): Response
    {
        return new Response(200, [], '');
    }
}

/** @internal */
final class HttpCovThrowRpcMw
{
    public function __invoke(Request $req, \Closure $next): Response
    {
        throw new RpcError('mw rpc err', 418);
    }
}

/** @internal */
final class HttpCovThrowMappedMw
{
    public function __invoke(Request $req, \Closure $next): Response
    {
        throw new \DomainException('mw mapped err');
    }
}

/** @internal */
final class HttpCovThrowUnexpectedMw
{
    public function __invoke(Request $req, \Closure $next): Response
    {
        throw new RuntimeException('mw boom');
    }
}

#[RateLimit(max: 1, decaySeconds: 60, key: 'hcov_page_rl')]
function hcov_page_rl(): Response
{
    return Response::text('ok');
}

#[Auth('hcov.admin')]
function hcov_page_auth(): Response
{
    return Response::text('secret');
}

#[Permission('hcov.noop', enforce: false)]
#[Permission('hcov.edit')]
function hcov_perm_action(): Response
{
    return Response::text('allowed');
}

#[RateLimit(max: 2, decaySeconds: 60, key: 'hcov_by_data', by: 'data')]
function hcov_rpc_by_data(mixed $data = null): string
{
    return 'ok';
}

#[Middleware(HttpCovPlainRejectMw::class)]
function hcov_rpc_plain_reject(): string
{
    return 'never';
}

#[Middleware(HttpCovEmptyOkMw::class)]
function hcov_rpc_empty_ok(): string
{
    return 'never';
}

/**
 * Targeted coverage for Http\Request, Http\UploadedFile, Http\App, Http\Attributes,
 * Routing\Endpoints, Runtime\helpers.php, Validation\Validator, Db\Relation,
 * Config\Env, and Auth\FileTokenRevocations.
 */
final class HttpAndRuntimeCoverageTest
{
    public function run(): void
    {
        $this->testRequestAndUploadedFile();
        $this->testAppAndEndpoints();
        $this->testAttributes();
        $this->testRuntimeHelpers();
        $this->testValidatorEnvAndRevocations();
        $this->testDbRelations();
    }

    private function testRequestAndUploadedFile(): void
    {
        // Request: single UploadedFile passed to constructor + allFiles()
        $fake = UploadedFile::fake('doc.txt', 'hello', 'text/plain');
        $req = new Request('POST', '/up?q=fromquery', ['q' => 'fromquery'], ['cookie' => 'malformed; a=1'], '{"j":"fromjson"}', [], '127.0.0.1', [], ['pic' => $fake]);
        Assert::same(1, count($req->allFiles()['pic']));
        Assert::same('fromjson', $req->input('j'));
        Assert::same('fromquery', $req->input('q'));
        Assert::same('fallback', $req->input('missing', 'fallback'));
        Assert::same(['a' => '1'], $req->cookies);

        // Request::normalizePhpFiles edge cases
        $norm = Request::normalizePhpFiles([
            'bad' => 'not-an-array',
            'empty' => ['name' => 'x.txt', 'tmp_name' => '', 'type' => '', 'size' => 0, 'error' => UPLOAD_ERR_NO_FILE],
            'one' => ['name' => 'a.txt', 'tmp_name' => '', 'type' => 'text/plain', 'size' => 3, 'error' => UPLOAD_ERR_OK],
        ]);
        Assert::same(['one'], array_keys($norm));

        // Request::parseMultipart edge cases: missing boundary, LF-only, bad part, missing name, empty file, list field
        Assert::same([[], []], Request::parseMultipart('multipart/form-data', 'body'));
        $lfBody = "--B\nno-header-sep\n--B\nContent-Disposition: form-data\n\nno-name\n--B\nContent-Disposition: form-data; name=\"emptyfile\"; filename=\"\"\n\n\n--B\nContent-Disposition: form-data; name=\"tags[]\"\n\none\n--B\nContent-Disposition: form-data; name=\"tags[]\"\n\ntwo\n--B--";
        [$fields, $files] = Request::parseMultipart('multipart/form-data; boundary=B', $lfBody);
        Assert::same(['tags' => ['one', 'two']], $fields);
        Assert::same([], $files);

        // Request::isCrossSite with Origin and empty Host
        $noHost = new Request('POST', '/x', [], ['origin' => 'https://example.com']);
        Assert::true($noHost->isCrossSite());

        // Request::clientIp / bareIp / ipInRanges (untrusted peer, [::1]:80, 1.2.3.4:5678, invalid IP, /20 CIDR)
        try {
            Request::trustProxies(['10.0.0.0/20']);
            Assert::same('192.0.2.9', Request::clientIp('192.0.2.9', '203.0.113.5'));
            Assert::same('::1', Request::clientIp('10.0.15.2', '[::1]:80'));
            Assert::same('1.2.3.4', Request::clientIp('10.0.15.2', '1.2.3.4:5678'));
            Assert::same('not-an-ip', Request::clientIp('not-an-ip', '1.2.3.4'));
        } finally {
            Request::resetTrustedProxies();
        }

        // UploadedFile: fromPhpFile on real temp file, contents(), validate(), moveTo() error & rename paths
        $tmp = sys_get_temp_dir() . '/lyn_up_cov_' . bin2hex(random_bytes(4));
        mkdir($tmp, 0777, true);
        try {
            $src = "{$tmp}/sample.txt";
            file_put_contents($src, "hello world\n");
            $realUpload = UploadedFile::fromPhpFile([
                'name' => 'sample.txt',
                'tmp_name' => $src,
                'type' => 'application/octet-stream',
                'size' => 12,
                'error' => UPLOAD_ERR_OK,
            ]);
            Assert::true($realUpload->isValid());
            Assert::same("hello world\n", $realUpload->contents());
            $dest = "{$tmp}/moved/sample.txt";
            Assert::same($dest, $realUpload->moveTo($dest));
            Assert::same("hello world\n", file_get_contents($dest));

            // Invalid uploaded file branches
            $broken = new UploadedFile('bad.txt', '', 'text/plain', 0, UPLOAD_ERR_PARTIAL);
            Assert::true(!$broken->isValid());
            Assert::throws(static fn () => $broken->contents(), 'Cannot read invalid uploaded file');
            Assert::throws(static fn () => $broken->validate(), 'only partly uploaded');
            Assert::throws(static fn () => $broken->moveTo("{$tmp}/nope.txt"), 'Cannot move invalid uploaded file');

            // Unreadable tmp file for contents() failure
            $unreadable = "{$tmp}/unreadable.txt";
            file_put_contents($unreadable, 'secret');
            chmod($unreadable, 0000);
            $uFile = new UploadedFile('unreadable.txt', $unreadable, 'text/plain', 6, UPLOAD_ERR_OK);
            if (@file_get_contents($unreadable) === false) {
                Assert::throws(static fn () => $uFile->contents(), 'Failed to read uploaded file');
            }
            chmod($unreadable, 0644);

            // moveTo() mkdir failure (parent is an existing file) & write/rename into directory failures
            $blocker = "{$tmp}/blocker";
            file_put_contents($blocker, 'x');
            Assert::throws(static fn () => $fake->moveTo("{$blocker}/sub/file.txt"), 'Could not create upload directory');
            mkdir("{$tmp}/asdir", 0777, true);
            Assert::throws(static fn () => $fake->moveTo("{$tmp}/asdir"), 'Failed to write uploaded file');

            $src2 = "{$tmp}/src2.txt";
            file_put_contents($src2, 'abc');
            $u2 = new UploadedFile('src2.txt', $src2, 'text/plain', 3, UPLOAD_ERR_OK);
            Assert::throws(static fn () => $u2->moveTo("{$tmp}/asdir"), 'Failed to move uploaded file');
        } finally {
            Os::remove($tmp);
        }
    }

    private function testAppAndEndpoints(): void
    {
        $tmp = sys_get_temp_dir() . '/lyn_app_cov_' . bin2hex(random_bytes(4));
        mkdir("{$tmp}/ui/Pages", 0777, true);
        mkdir("{$tmp}/cache", 0777, true);

        try {
            file_put_contents("{$tmp}/ui/Pages/Index.lyn", <<<'PHP'
                <?php
                namespace AppCov\Ui\Pages;

                function Index(): mixed
                {
                    return <p>Home</p>;
                }
                PHP);
            file_put_contents("{$tmp}/ui/Pages/Boom.lyn", <<<'PHP'
                <?php
                namespace AppCov\Ui\Pages;

                function Boom(): mixed
                {
                    throw new \RuntimeException('page exploded');
                }
                PHP);
            file_put_contents("{$tmp}/ui/api.lyn", <<<'PHP'
                <?php
                namespace AppCov\Ui;

                use Lyn\Middleware;
                use Lyn\Http\UploadedFile;
                use Lyn\Route;

                #[Route('/api/ping')]
                function ping(string $q = 'ok'): array
                {
                    return ['q' => $q];
                }

                #[Route('/api/up-req', method: 'POST')]
                function up_req(UploadedFile $doc, ?UploadedFile $opt = null, int $count = 1): array
                {
                    return ['doc' => $doc->name, 'opt' => $opt?->name, 'count' => $count];
                }

                #[Route('/api/mw-rpc')]
                #[Middleware(\Lyn\Tests\HttpCovThrowRpcMw::class)]
                function mw_rpc(): array
                {
                    return [];
                }

                #[Route('/api/mw-mapped')]
                #[Middleware(\Lyn\Tests\HttpCovThrowMappedMw::class)]
                function mw_mapped(): array
                {
                    return [];
                }

                #[Route('/api/mw-boom')]
                #[Middleware(\Lyn\Tests\HttpCovThrowUnexpectedMw::class)]
                function mw_boom(): array
                {
                    return [];
                }
                PHP);

            $project = new Project(["{$tmp}/ui" => 'AppCov\\Ui'], "{$tmp}/cache", $tmp, pages: "{$tmp}/ui/Pages");
            $mwObj = new HttpCovCallableMw();
            $app = (new App($project))
                ->use(HttpCovCallableMw::class)
                ->use(static fn (Request $r, \Closure $next): Response => $next($r))
                ->use($mwObj)
                ->use([$mwObj, 'handle'])
                ->hot();

            $names = $app->describeMiddlewares();
            Assert::same([HttpCovCallableMw::class, 'Closure', HttpCovCallableMw::class, 'callable'], $names);

            // HMR endpoint via App::handle
            $hmrResp = $app->handle('GET', '/_lyn/hmr');
            Assert::same(200, $hmrResp->status);

            // Live too many channels (>32)
            $tooMany = implode(',', array_map(static fn (int $i): string => "c{$i}", range(1, 33)));
            $liveResp = $app->handle('GET', '/_lyn/live?channels=' . $tooMany);
            Assert::same(400, $liveResp->status);
            Assert::contains('Too many channels', $liveResp->body);

            // Exception during handle() with profiler + HMR renders ErrorPage (500 HTML)
            $errPage = $app->handle('GET', '/boom');
            Assert::same(500, $errPage->status);
            Assert::contains('page exploded', $errPage->body);

            // Exception without HMR rethrows after recording profiler exception
            $appNoHmr = (new App($project))->studio();
            Assert::throws(static fn () => $appNoHmr->handle('GET', '/boom'), 'page exploded');

            // resolveRouteInfo catch block when project scan throws
            $brokenDir = "{$tmp}/broken_proj";
            mkdir("{$brokenDir}/ui", 0777, true);
            $brokenProj = new Project(["{$brokenDir}/ui" => 'AppCovBroken\\Ui'], "{$tmp}/cache2", $brokenDir);
            file_put_contents("{$brokenDir}/ui/Bad.lyn", "<?php\nnamespace AppCovBroken\\Ui;\nfunction Bad(): mixed { return <div>; }\n");
            $brokenApp = (new App($brokenProj))->studio();
            $brokenResp = $brokenApp->handle('GET', '/anything');
            Assert::true($brokenResp->status >= 400);

            // Endpoints::handle() without explicit $request (hits lines 87-91)
            $endpoints = new Endpoints(new Islands($project));
            $resNoReq = $endpoints->handle('GET', '/api/ping', ['q' => 'hi']);
            Assert::true($resNoReq !== null && $resNoReq->status === 200);
            Assert::same('{"q":"hi"}', $resNoReq->body);

            // POST multipart: missing required UploadedFile -> 400; nullable ?UploadedFile -> null; bad int cast -> 400
            $missFile = $endpoints->handle('POST', '/api/up-req', [], ['content-type' => 'multipart/form-data; boundary=B'], "--B\r\nContent-Disposition: form-data; name=\"count\"\r\n\r\n2\r\n--B--");
            Assert::same(400, $missFile?->status);
            Assert::contains('Missing', (string) $missFile?->body);
            Assert::contains('doc', (string) $missFile?->body);

            $okNullable = $endpoints->handle('POST', '/api/up-req', [], ['content-type' => 'multipart/form-data; boundary=B'], "--B\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\nhi\r\n--B--");
            Assert::same(200, $okNullable?->status);
            Assert::same('{"doc":"a.txt","opt":null,"count":1}', $okNullable?->body);

            $badInt = $endpoints->handle('POST', '/api/up-req', [], ['content-type' => 'multipart/form-data; boundary=B'], "--B\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\nhi\r\n--B\r\nContent-Disposition: form-data; name=\"count\"\r\n\r\nnot-a-number\r\n--B--");
            Assert::same(400, $badInt?->status);
            Assert::contains("Form field 'count'", (string) $badInt?->body);

            // Outer try/catch in Endpoints::call (middleware throws RpcError, mapped DomainException, unexpected RuntimeException)
            $resRpc = $endpoints->handle('GET', '/api/mw-rpc');
            Assert::same(418, $resRpc?->status);

            ServerRegistry::configure(
                debug: true,
                logger: static function (\Throwable $e): void {},
                exceptionMapper: static fn (\Throwable $e): ?RpcError => $e instanceof \DomainException ? new RpcError($e->getMessage(), 422) : null,
            );
            try {
                $resMapped = $endpoints->handle('GET', '/api/mw-mapped');
                Assert::same(422, $resMapped?->status);
                Assert::contains('mw mapped err', (string) $resMapped?->body);

                $resBoomDebug = $endpoints->handle('GET', '/api/mw-boom');
                Assert::same(500, $resBoomDebug?->status);
                Assert::contains('mw boom', (string) $resBoomDebug?->body);

                ServerRegistry::configure(debug: false, logger: static function (\Throwable $e): void {});
                $resBoomProd = $endpoints->handle('GET', '/api/mw-boom');
                Assert::same(500, $resBoomProd?->status);
                Assert::contains('Internal Server Error', (string) $resBoomProd?->body);
            } finally {
                ServerRegistry::reset();
            }
        } finally {
            Os::remove($tmp);
        }
    }

    private function testAttributes(): void
    {
        $rlDir = sys_get_temp_dir() . '/lyn_attr_rl_' . bin2hex(random_bytes(4));
        mkdir($rlDir, 0777, true);
        $savedRlDir = (new \ReflectionProperty(RateLimiter::class, 'defaultDir'))->getValue();
        RateLimiter::useDefaultDirectory($rlDir);
        Db::connect('sqlite::memory:');
        Permissions::reset();
        Auth::reset();
        Session::reset();
        Session::useMemory(true);

        try {
            // Page #[RateLimit] plain-text 429
            $rlRef = new ReflectionFunction('Lyn\\Tests\\hcov_page_rl');
            $reqPage = new Request('GET', '/p', [], ['accept' => 'text/html'], '', [], '10.9.8.7');
            Assert::same(200, Attributes::wrapHttp($rlRef, $reqPage, static fn () => Response::text('ok'), isPage: true)->status);
            $r429 = Attributes::wrapHttp($rlRef, $reqPage, static fn () => Response::text('ok'), isPage: true);
            Assert::same(429, $r429->status);
            Assert::contains('Too Many Requests', $r429->body);

            // Page #[Auth('hcov.admin')] logged in without ability -> plain text 403
            Auth::defineGate('hcov.admin', static fn (array $u): bool => false);
            Auth::setPropagatedUser(['id' => 1, 'role' => 'user']);
            $authRef = new ReflectionFunction('Lyn\\Tests\\hcov_page_auth');
            $r403 = Attributes::wrapHttp($authRef, $reqPage, static fn () => Response::text('ok'), isPage: true);
            Assert::same(403, $r403->status);
            Assert::same('Forbidden', $r403->body);

            // #[Permission] on HTTP (enforce=false skipped, guest 302/401, user without perm 403 page/JSON, allowed 200)
            $permRef = new ReflectionFunction('Lyn\\Tests\\hcov_perm_action');
            $reqJson = new Request('GET', '/p', [], ['accept' => 'application/json'], '', [], '10.9.8.7');
            Auth::clearPropagatedUser();
            Assert::same(302, Attributes::wrapHttp($permRef, $reqPage, static fn () => Response::text('ok'), isPage: true)->status);
            Assert::same(401, Attributes::wrapHttp($permRef, $reqJson, static fn () => Response::text('ok'), isPage: false)->status);

            Auth::setPropagatedUser(['id' => 2, 'role' => 'viewer']);
            Assert::same(403, Attributes::wrapHttp($permRef, $reqPage, static fn () => Response::text('ok'), isPage: true)->status);
            $rPermJson = Attributes::wrapHttp($permRef, $reqJson, static fn () => Response::text('ok'), isPage: false);
            Assert::same(403, $rPermJson->status);
            Assert::contains('hcov.edit', $rPermJson->body);

            // RPC #[Permission] guest 401 and denied 403
            Auth::clearPropagatedUser();
            Assert::throws(static fn () => Attributes::callForRpc($permRef, [], static fn () => 'ok', '10.9.8.7'), 'Unauthenticated');
            Auth::setPropagatedUser(['id' => 2, 'role' => 'viewer']);
            Assert::throws(static fn () => Attributes::callForRpc($permRef, [], static fn () => 'ok', '10.9.8.7'), "Missing permission 'hcov.edit'");

            // Grant permission -> HTTP 200 and RPC succeeds
            Permissions::grant(['hcov.edit']);
            Assert::same(200, Attributes::wrapHttp($permRef, $reqJson, static fn () => Response::text('ok'), isPage: false)->status);
            Assert::same('ok', Attributes::callForRpc($permRef, [], static fn () => 'ok', '10.9.8.7'));

            // RPC #[RateLimit(by: 'data')] with $args === null (via enforceForRpc) AND with array argument (sha256 hash)
            $byDataRef = new ReflectionFunction('Lyn\\Tests\\hcov_rpc_by_data');
            Attributes::enforceForRpc($byDataRef, '10.9.8.7', null);
            Assert::same('ok', Attributes::callForRpc($byDataRef, [['a' => 1]], static fn () => 'ok', '10.9.8.7'));

            // RPC middleware returning plain text 403 (refusal non-JSON branch) and empty 200 (returns null)
            $rejectRef = new ReflectionFunction('Lyn\\Tests\\hcov_rpc_plain_reject');
            Assert::throws(static fn () => Attributes::callForRpc($rejectRef, [], static fn () => 'ok', '10.9.8.7'), 'Plain denied');
            Assert::throws(static fn () => Attributes::enforceForRpc($rejectRef, '10.9.8.7'), 'Plain denied');
            $emptyOkRef = new ReflectionFunction('Lyn\\Tests\\hcov_rpc_empty_ok');
            Assert::same(null, Attributes::callForRpc($emptyOkRef, [], static fn () => 'ok', '10.9.8.7'));

            // Attributes::describe() includes #[Permission('...')]
            $badges = Attributes::describe('Lyn\\Tests\\hcov_perm_action');
            Assert::true(in_array("#[Permission('hcov.edit')]", $badges, true));
        } finally {
            Session::reset();
            Auth::reset();
            Permissions::reset();
            Db::disconnect();
            RateLimiter::useDefaultDirectory(is_string($savedRlDir) ? $savedRlDir : null);
            Os::remove($rlDir);
        }
    }

    private function testRuntimeHelpers(): void
    {
        Db::connect('sqlite::memory:');
        Permissions::reset();
        Auth::reset();
        Session::reset();
        Session::useMemory(true);
        ZIndex::reset();

        try {
            // state() & useState() outside and inside ComponentContext
            Assert::same(42, \state(42, 'n'));
            Assert::same('hi', \useState('hi', 's'));

            // state(), useState(), live() inside a real ComponentRegistry::render context
            ComponentRegistry::register('HttpCovHelperComp', static function (): string {
                $v = \state(7, 'count');
                $l = \live('chan_a', 'live-init');
                return "{$v}:{$l}";
            });
            $rendered = (string) ComponentRegistry::render('HttpCovHelperComp');
            Assert::contains('7:live-init', $rendered);

            // live() 1-arg and 2-arg outside context
            Assert::same(['rows'], \live(['rows']));
            Assert::same('fallback', \live('chan_b', 'fallback'));

            // call() SSR stub
            $tuple = \call('/api/x', initial: ['a']);
            Assert::same(['a'], $tuple[0]);
            Assert::same('idle', $tuple[1]);
            Assert::same(null, ($tuple[4])('arg'));

            // db() helper
            Schema::create('hcov_tmp', static function (Table $t): void {
                $t->id();
                $t->string('v');
            });
            \db('hcov_tmp')->insert(['v' => 'hello']);
            Assert::same(1, \db('hcov_tmp')->count());

            // z_index* helpers
            $base = \z_index('modal', 5);
            Assert::same(ZIndex::layer('modal', 5), $base);
            $top = \z_index_next('modal');
            Assert::same($top, \z_index_current('modal'));
            Assert::true(\z_index_release('modal', $top));

            // job_progress(), is_allowed(), isAllowed()
            Assert::same(null, \job_progress(999999));
            Assert::same(false, \is_allowed('anything.here'));
            Assert::same(false, \isAllowed('anything.here'));
        } finally {
            ZIndex::reset();
            Session::reset();
            Auth::reset();
            Permissions::reset();
            Db::disconnect();
        }
    }

    private function testValidatorEnvAndRevocations(): void
    {
        // Validator wildcard gaps (non-array intermediate & missing intermediate key) + missing leaf
        [, $e1] = Validator::check(['items' => 'not-array'], ['items.*.name' => 'required']);
        Assert::true(isset($e1['items']));
        Assert::contains('must be an array', $e1['items'][0]);

        [, $e2] = Validator::check(['a' => []], ['a.b.*.c' => 'required']);
        Assert::true(isset($e2['a.b']));
        Assert::contains('is required', $e2['a.b'][0]);

        [, $e3] = Validator::check(['items' => [['id' => 1]]], ['items.*.name' => 'required']);
        Assert::true(isset($e3['items.0.name']));

        // Validator regex parsing edge cases (leading space, escaped delimiter, nested paired delimiter, empty/invalid/unclosed)
        Assert::same(['code' => 'a/b'], Validator::validate(['code' => 'a/b'], ['code' => '  regex:/a\/b|c/|required']));
        Assert::same(['code' => 'ab'], Validator::validate(['code' => 'ab'], ['code' => 'regex:(a(b)|c)|required']));
        Assert::throws(static fn () => Validator::validate(['x' => '1'], ['x' => 'regex:']), 'format is invalid');
        Assert::throws(static fn () => Validator::validate(['x' => '1'], ['x' => 'regex:abc']), 'format is invalid');
        Assert::throws(static fn () => Validator::validate(['x' => '1'], ['x' => 'regex:/unclosed']), 'format is invalid');

        // Env::parse edge cases: line without '=', interpolation reading pre-existing non-empty and empty env vars
        Env::set('HCOV_EXIST', 'present');
        Env::set('HCOV_EMPTY', '');
        try {
            $parsed = Env::parse("MALFORMED_LINE\nA=\${HCOV_EXIST:-fb}\nB=\${HCOV_EMPTY:-fb2}\n");
            Assert::same('present', $parsed['A']);
            Assert::same('fb2', $parsed['B']);
        } finally {
            Env::reset();
        }

        // FileTokenRevocations write error branch (dir path is actually a file)
        $tmpFile = sys_get_temp_dir() . '/lyn_rev_file_' . bin2hex(random_bytes(4));
        file_put_contents($tmpFile, 'not-a-dir');
        try {
            $rev = new FileTokenRevocations($tmpFile);
            Assert::throws(static fn () => $rev->put('k1', 1, time() + 60), "can't write token revocations");
        } finally {
            @unlink($tmpFile);
        }
    }

    private function testDbRelations(): void
    {
        Db::connect('sqlite::memory:');
        try {
            Schema::create('hcov_authors', static function (Table $t): void {
                $t->id();
                $t->string('name');
            });
            Schema::create('hcov_books', static function (Table $t): void {
                $t->id();
                $t->integer('author_id');
                $t->string('title');
            });
            Schema::create('hcov_tags', static function (Table $t): void {
                $t->id();
                $t->string('label');
            });
            Schema::create('hcov_notes', static function (Table $t): void {
                $t->id();
                $t->integer('tag_id');
                $t->string('body');
            });
            Schema::create('hcov_author_tag', static function (Table $t): void {
                $t->integer('author_id');
                $t->integer('tag_id')->nullable();
            });

            $author = HttpCovAuthor::create(['name' => 'Ada']);
            HttpCovBook::create(['author_id' => $author->getKey(), 'title' => 'Book 1']);
            $tag = HttpCovTag::create(['label' => 'php']);
            HttpCovNote::create(['tag_id' => $tag->getKey(), 'body' => 'Fast']);

            // Lazy hasMany getResults()
            $books = $author->books()->getResults();
            Assert::same(1, count($books));

            // eagerLoad with empty parents list and with unsaved parent (null localKey)
            $unsaved = new HttpCovAuthor(['name' => 'Unsaved']);
            $author->books()->eagerLoad([], 'books');
            $author->books()->eagerLoad([$unsaved], 'books');
            Assert::same([], $unsaved->books);

            // detach() on unsaved model returns 0
            Assert::same(0, $unsaved->tags()->detach());

            // Pivot row with null related key hits empty $relatedIds guard
            Db::table('hcov_author_tag')->insert(['author_id' => $author->getKey(), 'tag_id' => null]);
            Assert::same([], $author->tags()->getResults());

            // belongsToMany with nested eager-loaded relation (tags.notes)
            $author->tags()->sync([$tag->getKey()]);
            $loaded = HttpCovAuthor::query()->with('tags.notes')->get();
            Assert::same(1, count($loaded));
            $loadedTags = $loaded[0]->tags;
            Assert::same(1, count($loadedTags));
            Assert::same(1, count($loadedTags[0]->notes));
        } finally {
            Db::disconnect();
        }
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Closure;
use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Dev\HmrBinary;
use Lyn\Http\App;
use Lyn\Http\Attributes;
use Lyn\Http\Cors;
use Lyn\Http\Pipeline;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Http\UploadedFile;
use Lyn\Middleware;
use Lyn\RateLimit;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;
use Lyn\Storage\Storage;

/** Records what #[Middleware] saw, and when, for Feedback3HttpTest. */
final class F3Recorder
{
    /** @var list<string> */
    public static array $log = [];
    public static ?Request $seen = null;

    public function __invoke(Request $request, Closure $next): Response
    {
        self::$seen = $request;
        self::$log[] = 'before';
        $response = $next($request);
        self::$log[] = "after {$response->status}";
        return $response;
    }
}

/** Refuses every request, for Feedback3HttpTest. */
final class F3Refuse
{
    public function __invoke(Request $request, Closure $next): Response
    {
        return Response::json(['error' => 'Bad API key'], 401);
    }
}

/**
 * Feedback #3, HTTP items: #7 (rate limits that work, keyed on the real client or an argument), #12 (no
 * cross-site form posts to endpoints), #15 (upload types and extensions), #19 (middleware sees the real request
 * and wraps the call), and from #3/#26: hot()/studio() in production, the production 500 page, PUT uploads
 * over 1 MB, Cors' Vary, and #[Auth] on a layout.
 */
final class Feedback3HttpTest
{
    private string $dir = '';

    /** @var array<string, mixed> */
    private array $server = [];

    public function run(): void
    {
        $this->dir = sys_get_temp_dir() . '/lyn_f3http_' . bin2hex(random_bytes(4));
        $this->server = $_SERVER;
        Session::reset();
        Session::useMemory(true);
        Auth::reset();
        RateLimiter::reset();
        ServerRegistry::reset();
        Storage::reset();
        try {
            $this->writeProject();
            $this->rateLimitsKeyOnTheClientBehindTrustedProxies();
            $this->rateLimitsKeyOnAnArgument();
            $this->endpointsRefuseCrossSiteBodies();
            $this->uploadsTakeTheirTypeFromTheirBytes();
            $this->middlewareSeesTheRealRequest();
            $this->serverFunctionMiddlewareWrapsTheCall();
            $this->layoutAuthProtectsItsPages();
            $this->corsAddsToVary();
            $this->devToolsRefuseProduction();
            $this->overRealHttp();
        } finally {
            $_SERVER = $this->server;
            Request::resetTrustedProxies();
            Session::reset();
            Auth::reset();
            RateLimiter::reset();
            ServerRegistry::reset();
            Storage::reset();
            self::rmDir($this->dir);
        }
    }

    private function writeProject(): void
    {
        $files = [
            'lyn.json' => json_encode(['sources' => ['ui' => 'F3h\\Ui'], 'cache' => '.lyn-cache', 'pages' => 'ui/Pages']),
            'public/index.php' => "<?php\nrequire " . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . ";\n"
                . "\\Lyn\\Autoloader::register();\n\\Lyn\\Http\\App::fromConfig(__DIR__ . '/../lyn.json')->run();\n",
            'ui/Pages/Index.lyn' => "<?php\nnamespace F3h\\Ui\\Pages;\nfunction Index(): mixed { return <p>home</p>; }\n",
            'ui/Pages/Boom.lyn' => "<?php\nnamespace F3h\\Ui\\Pages;\nfunction Boom(): mixed { throw new \\RuntimeException('db password=hunter2'); }\n",
            'ui/Pages/Watched.lyn' => <<<'PHP'
<?php
namespace F3h\Ui\Pages;

use Lyn\Middleware;

#[Middleware(\Lyn\Tests\F3Recorder::class)]
function Watched(): mixed { return <p>watched</p>; }
PHP,
            'ui/Pages/Admin/Layout.lyn' => <<<'PHP'
<?php
namespace F3h\Ui\Pages\Admin;

use Lyn\Auth;

#[Auth]
function Layout(mixed $children = null): mixed { return <main>{$children}</main>; }
PHP,
            'ui/Pages/Admin/Index.lyn' => "<?php\nnamespace F3h\\Ui\\Pages\\Admin;\nfunction Index(): mixed { return <p>admin only</p>; }\n",
            'ui/Api/Api.lyn' => <<<'PHP'
<?php
namespace F3h\Ui\Api;

use Lyn\Http\Request;
use Lyn\Http\UploadedFile;
use Lyn\Middleware;
use Lyn\RateLimit;
use Lyn\Route;

#[RateLimit(max: 2, decaySeconds: 60)]
#[Route('/api/limited')]
function limited(): array { return ['ok' => true]; }

#[RateLimit(max: 2, decaySeconds: 60, by: 'email')]
#[Route('/api/login', method: 'POST')]
function login(string $email, string $password): array { return ['ok' => false]; }

#[Route('/api/note', method: 'POST')]
function note(Request $req): array { return ['note' => $req->input('note'), 'uri' => $req->uri]; }

#[Route('/api/avatar', method: 'POST')]
function avatar(UploadedFile $file): array { return ['mime' => $file->mimeType, 'path' => $file->store('avatars')]; }

#[Route('/api/put', method: 'PUT')]
function put_upload(UploadedFile $file): array { return ['size' => $file->size]; }

#[Middleware(\Lyn\Tests\F3Recorder::class)]
#[Route('/api/loans/{id}')]
function loan(int $id, Request $req): array { return ['id' => $id, 'uri' => $req->uri, 'path' => $req->path]; }
PHP,
        ];
        foreach ($files as $path => $content) {
            if (!is_dir(dirname("{$this->dir}/{$path}"))) {
                mkdir(dirname("{$this->dir}/{$path}"), 0777, true);
            }
            file_put_contents("{$this->dir}/{$path}", $content);
        }
    }

    private function app(): App
    {
        return App::fromConfig($this->dir . '/lyn.json');
    }

    /** #7: behind a trusted proxy each visitor has a bucket; X-Forwarded-For from anyone else is ignored */
    private function rateLimitsKeyOnTheClientBehindTrustedProxies(): void
    {
        RateLimiter::reset();
        $app = $this->app();
        $get = function (string $peer, string $forwarded) use ($app): int {
            $_SERVER['REMOTE_ADDR'] = $peer;
            $_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded;
            return $app->handle('GET', '/api/limited')->status;
        };

        // Without trusted proxies, the header is the client's to write: it can't get a fresh bucket with it
        Assert::same([200, 200, 429], [$get('203.0.113.9', '1.1.1.1'), $get('203.0.113.9', '2.2.2.2'), $get('203.0.113.9', '3.3.3.3')],
            'X-Forwarded-For from an untrusted address is ignored');

        // Behind the proxy: one visitor is limited, another one isn't locked out with them
        Request::trustProxies(['10.0.0.0/8']);
        Assert::same([200, 200, 429], [$get('10.0.0.2', '198.51.100.1'), $get('10.0.0.3', '198.51.100.1'), $get('10.0.0.2', '198.51.100.1')],
            'the same visitor through two proxies shares a bucket');
        Assert::same(200, $get('10.0.0.2', '198.51.100.2'), 'another visitor behind the same proxy has their own');
        Assert::same(200, $get('10.0.0.2', '198.51.100.1, 198.51.100.3'), 'what the visitor wrote left of their address is not believed');
        Assert::same('198.51.100.3', Request::clientIp('10.0.0.2', '6.6.6.6, 198.51.100.3, 10.9.9.9'), 'read from the right, past our proxies');
        Assert::same('10.0.0.2', Request::clientIp('10.0.0.2', 'unknown'), 'a value that is not an address is not believed');
        Request::trustProxies(['*']);
        Assert::same('198.51.100.3', Request::clientIp('192.0.2.1', '6.6.6.6, 198.51.100.3'), "'*' believes only the last address");
        Request::resetTrustedProxies();

        // Server functions too: ServerRegistry passes REMOTE_ADDR, and the proxy is resolved from it
        putenv('LYN_TRUSTED_PROXIES=10.0.0.0/8');
        try {
            $limited = new \ReflectionFunction(#[RateLimit(max: 1)] static fn (): bool => true);
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
            Attributes::enforceForRpc($limited, '10.0.0.2');
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.8';
            Attributes::enforceForRpc($limited, '10.0.0.2');
            Assert::throws(static fn () => Attributes::enforceForRpc($limited, '10.0.0.3'), 'Too many requests');
        } finally {
            putenv('LYN_TRUSTED_PROXIES');
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        }
    }

    /** #7: by: 'email' counts guesses at one account from every address together */
    private function rateLimitsKeyOnAnArgument(): void
    {
        RateLimiter::reset();
        $app = $this->app();
        $login = function (string $ip, string $email) use ($app): int {
            $_SERVER['REMOTE_ADDR'] = $ip;
            return $app->handle('POST', '/api/login', ['content-type' => 'application/json'],
                (string) json_encode(['email' => $email, 'password' => 'guess']))->status;
        };
        Assert::same([200, 200, 429], [$login('192.0.2.1', 'ann@x.test'), $login('192.0.2.2', 'ANN@x.test '), $login('192.0.2.3', 'ann@x.test')],
            'guesses at one account from three addresses share a bucket');
        Assert::same(200, $login('192.0.2.3', 'bob@x.test'), 'another account is not locked');

        // Server functions: by the argument as the browser sent it, named or by position
        $fn = new \ReflectionFunction(#[RateLimit(max: 1, by: 'email')] static fn (string $email, string $password): string => $email);
        Assert::same('a@x.test', Attributes::callForRpc($fn, ['a@x.test', 'p'], static fn (): string => 'a@x.test', '192.0.2.1'));
        Assert::throws(static fn () => Attributes::callForRpc($fn, ['email' => 'A@x.test', 'password' => 'p'], static fn () => null, '192.0.2.9'),
            'Too many requests');
        Assert::same('c', Attributes::callForRpc($fn, ['c@x.test', 'p'], static fn (): string => 'c', '192.0.2.1'));
        $wrong = new \ReflectionFunction(#[RateLimit(by: 'mail')] static fn (string $email): bool => true);
        Assert::throws(static fn () => Attributes::callForRpc($wrong, ['x'], static fn () => null), "it has no parameter \$mail");

        // Repeatable: one limit per address and one per account, each with its own bucket
        RateLimiter::reset();
        $both = new \ReflectionFunction(
            #[RateLimit(max: 3, decaySeconds: 60)] #[RateLimit(max: 1, decaySeconds: 3600, by: 'email')]
            static fn (string $email): bool => true,
        );
        Attributes::callForRpc($both, ['a@x.test'], static fn () => true, '192.0.2.1');
        Attributes::callForRpc($both, ['b@x.test'], static fn () => true, '192.0.2.1');
        Assert::throws(static fn () => Attributes::callForRpc($both, ['a@x.test'], static fn () => true, '192.0.2.1'), 'Too many requests');
        RateLimiter::reset();
    }

    /** #12: endpoints that take a form, multipart or text body only take it from their own site */
    private function endpointsRefuseCrossSiteBodies(): void
    {
        $app = $this->app();
        $form = ['content-type' => 'application/x-www-form-urlencoded', 'host' => 'bank.test'];
        $post = static fn (array $headers, string $body = 'note=hi'): Response => $app->handle('POST', '/api/note?x=1', $headers, $body);

        $evil = $post($form + ['origin' => 'https://evil.test']);
        Assert::same(403, $evil->status, 'a form on another site is refused');
        Assert::contains('Cross-site', $evil->body);
        Assert::same(403, $post($form + ['sec-fetch-site' => 'cross-site'])->status, 'Sec-Fetch-Site: cross-site is refused');
        Assert::same(403, $post($form + ['sec-fetch-site' => 'same-site', 'origin' => 'https://sub.bank.test'])->status, 'a sibling subdomain is refused');
        Assert::same(403, $post(['content-type' => 'text/plain', 'host' => 'bank.test', 'origin' => 'null'])->status, 'Origin: null is refused');
        Assert::same(403, $post(['content-type' => 'text/plain', 'host' => 'bank.test', 'origin' => 'http://bank.test:8080'])->status, 'another port is another site');

        $same = $post($form + ['origin' => 'http://bank.test', 'sec-fetch-site' => 'same-origin']);
        Assert::same(200, $same->status, "the site's own form is taken: {$same->body}");
        Assert::same(['note' => 'hi', 'uri' => '/api/note?x=1'], json_decode($same->body, true));
        Assert::same(200, $post($form)->status, 'without Origin or Sec-Fetch-Site (curl, servers) it is taken');

        // Uploads too
        $boundary = 'f3b';
        $multipart = "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\nhello\r\n--{$boundary}--\r\n";
        Storage::fake('local');
        $upload = $app->handle('POST', '/api/avatar', ['content-type' => "multipart/form-data; boundary={$boundary}", 'host' => 'bank.test', 'origin' => 'https://evil.test'], $multipart);
        Assert::same(403, $upload->status, 'an upload from another site is refused');

        // JSON keeps working as before: browsers can't send it cross-site without CORS saying yes
        Assert::same(200, $app->handle('POST', '/api/login', ['content-type' => 'application/json', 'host' => 'bank.test', 'origin' => 'https://app.partner.test'],
            '{"email":"z@x.test","password":"p"}')->status, 'JSON bodies are not checked here');
        RateLimiter::reset();
    }

    /** #15: a part's type is read from its bytes; store() picks a safe extension; SVG isn't an image/* */
    private function uploadsTakeTheirTypeFromTheirBytes(): void
    {
        $disk = Storage::fake('local');
        $boundary = 'f3u';
        $part = static fn (string $name, string $type, string $bytes): string => "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{$name}\"\r\n"
            . "Content-Type: {$type}\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";

        [, $files] = Request::parseMultipart("multipart/form-data; boundary={$boundary}", $part('shell.php', 'image/png', '<?php system($_GET["c"]);'));
        $shell = $files['file'][0];
        Assert::same('text/x-php', $shell->mimeType, 'the declared image/png is not believed');
        Assert::throws(static fn () => $shell->validate(allowedMimes: ['image/*']), 'Unsupported file type');
        Assert::same('bin', $shell->safeExtension(), 'a PHP file is never stored as .php');

        [, $files] = Request::parseMultipart("multipart/form-data; boundary={$boundary}", $part('x.phtml', 'image/gif', 'GIF89a<?php echo 1;'));
        $polyglot = $files['file'][0];
        Assert::same('image/gif', $polyglot->mimeType);
        $stored = $polyglot->validate(allowedMimes: ['image/*'])->store('avatars');
        Assert::true(str_starts_with($stored, 'avatars/') && str_ends_with($stored, '.gif'), "a GIF named x.phtml is stored as .gif: {$stored}");

        Assert::same('png', UploadedFile::fake('shell.php', 'x', 'image/png')->safeExtension(), "the type's extension, not the name's");
        Assert::same('jpeg', UploadedFile::fake('me.jpeg', 'x', 'image/jpeg')->safeExtension(), "the client's when it names the same type");
        Assert::same('bin', UploadedFile::fake('page.html', 'x', 'text/html')->safeExtension());
        Assert::same('bin', UploadedFile::fake('.htaccess', 'x', 'application/octet-stream')->safeExtension());
        Assert::same('bin', UploadedFile::fake('x.PHP5', 'x', 'application/x-httpd-php')->safeExtension());
        Assert::same('txt', UploadedFile::fake('notes.html', 'x', 'text/plain')->safeExtension());
        Assert::same('dat', UploadedFile::fake('save.dat', 'x', 'application/octet-stream')->safeExtension(), 'a harmless unknown extension is kept');

        $svg = UploadedFile::fromBytes('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml');
        Assert::same('image/svg+xml', $svg->mimeType);
        Assert::throws(static fn () => $svg->validate(allowedMimes: ['image/*']), 'Unsupported file type');
        $svg->validate(allowedMimes: ['image/svg+xml']);
        Assert::same('bin', $svg->safeExtension(), 'an SVG is not stored to be opened inline');

        // Through an endpoint: the stored name has the detected type's extension
        $app = $this->app();
        $res = $app->handle('POST', '/api/avatar', ['content-type' => "multipart/form-data; boundary={$boundary}"], $part('cat.php', 'image/png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0"));
        $data = json_decode($res->body, true);
        Assert::same('image/png', $data['mime'] ?? null, $res->body);
        Assert::true(str_ends_with((string) $data['path'], '.png'), 'stored as .png');
        Assert::true(is_file($disk->root() . '/' . $data['path']));

        // The default local disk is beside public/, never in it
        Storage::reset();
        $cwd = getcwd();
        chdir($this->dir . '/public');
        try {
            \Lyn\Runtime\Loader::use(null);
            Assert::same(realpath($this->dir) . '/storage', realpath(dirname(Storage::defaultRoot())) . '/storage', 'from public/, the folder beside it');
            Assert::true(!str_contains(Storage::defaultRoot(), '/public/'));
        } finally {
            chdir((string) $cwd);
        }
        Storage::reset();
    }

    /** #19: global, page and endpoint middleware see the request's cookies, headers and real URI */
    private function middlewareSeesTheRealRequest(): void
    {
        $seen = null;
        $app = $this->app()->use(static function (Request $req, Closure $next) use (&$seen): Response {
            $seen = $req;
            return $next($req->withAttribute('tenant', 'acme'));
        });
        $headers = ['cookie' => 'sid=abc%20def; theme=dark', 'authorization' => 'Bearer t0k', 'accept' => 'text/html'];

        $app->handle('GET', '/', $headers);
        Assert::same(['sid' => 'abc def', 'theme' => 'dark'], $seen?->cookies, 'global middleware gets the cookies');

        F3Recorder::$seen = null;
        $page = $app->handle('GET', '/watched?tab=2', $headers);
        Assert::same(200, $page->status);
        Assert::same('t0k', F3Recorder::$seen?->bearerToken(), "a page's #[Middleware] gets the headers");
        Assert::same('dark', F3Recorder::$seen?->cookies['theme'] ?? null, "and the cookies");
        Assert::same('/watched?tab=2', F3Recorder::$seen?->uri);

        F3Recorder::$seen = null;
        $loan = $app->handle('GET', '/api/loans/7?full=1', $headers);
        Assert::same(['id' => 7, 'uri' => '/api/loans/7?full=1', 'path' => '/api/loans/7'], json_decode($loan->body, true), "an endpoint's Request has the real URI, not the pattern");
        Assert::same('acme', F3Recorder::$seen?->attribute('tenant'), "what global middleware added reaches the endpoint's middleware");
        Assert::same('abc def', F3Recorder::$seen?->cookies['sid'] ?? null);
    }

    /** #19: a server function's #[Middleware] sees the real request and runs around the call */
    private function serverFunctionMiddlewareWrapsTheCall(): void
    {
        F3Recorder::$log = [];
        $ref = new \ReflectionFunction(#[Middleware(F3Recorder::class)] static function (int $n): int {
            F3Recorder::$log[] = 'call';
            return $n * 2;
        });
        $request = new Request('POST', '/_lyn/rpc', [], ['cookie' => 'sid=s1', 'authorization' => 'Bearer key'], '{"fn":"double","args":[4]}');
        $result = Attributes::withRequest($request, static fn () => Attributes::callForRpc($ref, [4], static fn () => $ref->invoke(4)));
        Assert::same(8, $result);
        Assert::same(['before', 'call', 'after 200'], F3Recorder::$log, 'the function runs inside $next');
        Assert::same('key', F3Recorder::$seen?->bearerToken(), 'the middleware sees the Authorization header');
        Assert::same('s1', F3Recorder::$seen?->cookies['sid'] ?? null, 'and the cookies');
        Assert::same('{"fn":"double","args":[4]}', F3Recorder::$seen?->body, 'and the body');

        // A failing call: the middleware sees its status, then the exception goes on as usual
        F3Recorder::$log = [];
        Assert::throws(static fn () => Attributes::callForRpc($ref, [], static fn () => throw new RpcError('Nope', 409)), 'Nope');
        Assert::same(['before', 'after 409'], F3Recorder::$log);
        F3Recorder::$log = [];
        Assert::throws(static fn () => Attributes::callForRpc($ref, [], static fn () => throw new \RuntimeException('secret')), 'secret');
        Assert::same(['before', 'after 500'], F3Recorder::$log, 'other exceptions are a 500 to the middleware');

        // A refusing middleware: the function never runs
        $ran = false;
        $refused = new \ReflectionFunction(#[Middleware(F3Refuse::class)] static fn (): bool => true);
        Assert::throws(static function () use ($refused, &$ran): void {
            Attributes::callForRpc($refused, [], static function () use (&$ran): bool {
                return $ran = true;
            });
        }, 'Bad API key');
        Assert::same(false, $ran);

        // Through App: the middleware of a registered server function sees the call's cookies and headers
        F3Recorder::$seen = null;
        $app = $this->app();
        ServerRegistry::register('f3_echo', #[Middleware(F3Recorder::class)] static fn (string $s): string => $s);
        $res = $app->handle('POST', '/_lyn/rpc', ['content-type' => 'application/json', 'x-lyn-rpc' => '1', 'cookie' => 'sid=rpc1', 'authorization' => 'Bearer rpc-key'],
            '{"fn":"f3_echo","args":["hi"]}');
        Assert::same(200, $res->status, $res->body);
        Assert::same('rpc-key', F3Recorder::$seen?->bearerToken(), 'API-key middleware can read the header');
        Assert::same('rpc1', F3Recorder::$seen?->cookies['sid'] ?? null);

        // ServerRegistry runs the registered function inside $next, and the middleware sees its failure
        F3Recorder::$log = [];
        ServerRegistry::register('f3_logged', #[Middleware(F3Recorder::class)] static function (bool $fail): string {
            F3Recorder::$log[] = 'call';
            if ($fail) {
                throw new RpcError('Conflict', 409);
            }
            return 'ok';
        });
        Assert::same('ok', ServerRegistry::invoke('f3_logged', [false]));
        Assert::same(['before', 'call', 'after 200'], F3Recorder::$log, 'a registered server function runs inside its middleware');
        F3Recorder::$log = [];
        Assert::throws(static fn () => ServerRegistry::invoke('f3_logged', [true]), 'Conflict');
        Assert::same(['before', 'call', 'after 409'], F3Recorder::$log, 'its middleware sees the error status');
    }

    /** #26: #[Auth] on a layout protects the pages inside it */
    private function layoutAuthProtectsItsPages(): void
    {
        Auth::reset();
        $app = $this->app();
        $guest = $app->handle('GET', '/admin', ['accept' => 'text/html']);
        Assert::same(302, $guest->status, "a guest doesn't see a page whose layout has #[Auth]");
        Assert::true(!str_contains($guest->body, 'admin only'));
        Auth::login(['id' => 5, 'email' => 'a@x.test']);
        $member = $app->handle('GET', '/admin', ['accept' => 'text/html']);
        Assert::same(200, $member->status);
        Assert::contains('admin only', $member->body);
        Auth::reset();
    }

    /** #26: Cors adds Origin to Vary instead of dropping it when the page set Vary */
    private function corsAddsToVary(): void
    {
        $cors = [new Cors(allowedOrigins: ['https://a.test'])];
        $page = static fn (): Response => new Response(200, ['Vary' => 'X-Lyn-Navigate'], 'page');
        $allowed = Pipeline::run(new Request('GET', '/', [], ['origin' => 'https://a.test']), $cors, $page);
        Assert::same('X-Lyn-Navigate, Origin', $allowed->headers['Vary'] ?? null);
        Assert::same('https://a.test', $allowed->headers['Access-Control-Allow-Origin'] ?? null);
        $other = Pipeline::run(new Request('GET', '/', [], ['origin' => 'https://b.test']), $cors, $page);
        Assert::same('X-Lyn-Navigate, Origin', $other->headers['Vary'] ?? null, 'the answer without CORS headers depends on Origin too');
        $none = Pipeline::run(new Request('GET', '/'), $cors, static fn (): Response => Response::text('x'));
        Assert::same('Origin', $none->headers['Vary'] ?? null);
        $twice = Pipeline::run(new Request('GET', '/', [], ['origin' => 'https://a.test']), $cors,
            static fn (): Response => new Response(200, ['vary' => 'origin'], ''));
        Assert::same('origin', $twice->headers['vary'] ?? null, 'not added twice');
        Assert::true(!isset($twice->headers['Vary']));
        $any = Pipeline::run(new Request('GET', '/', [], ['origin' => 'https://b.test']), [new Cors()], $page);
        Assert::same('X-Lyn-Navigate', $any->headers['Vary'] ?? null, "'*' doesn't depend on Origin");
    }

    /** #3: hot() and studio() refuse APP_ENV=production */
    private function devToolsRefuseProduction(): void
    {
        // Env's values win over the process environment, so set APP_ENV there (and put them back after)
        $values = new \ReflectionProperty(\Lyn\Config\Env::class, 'values');
        $saved = $values->getValue();
        $savedEnv = $_ENV['APP_ENV'] ?? null;
        try {
            \Lyn\Config\Env::set('APP_ENV', 'production');
            Assert::throws(fn () => $this->app()->hot(), 'APP_ENV is production');
            Assert::throws(fn () => $this->app()->studio(static fn (): bool => true), 'Lyn Studio ($app->studio()) is for development');
            \Lyn\Config\Env::set('APP_ENV', 'local');
            $this->app()->studio(); // elsewhere it starts
        } finally {
            $values->setValue(null, $saved);
            if ($savedEnv === null) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $savedEnv;
            }
            \Lyn\Db\Db::enableQueryLog(false);
        }
    }

    /**
     * Over real HTTP (php -S and public/index.php, a new PHP request each time): #[RateLimit] counts across
     * requests, a throwing page is a plain 500, a PUT upload over 1 MB arrives whole, and a cross-site form
     * post is refused.
     */
    private function overRealHttp(): void
    {
        $port = HmrBinary::freePort();
        $server = proc_open(
            [Assert::php(), '-d', 'display_errors=1', '-S', "127.0.0.1:{$port}", '-t', $this->dir . '/public', $this->dir . '/public/index.php'],
            [1 => ['file', Os::NOTHING, 'w'], 2 => ['file', Os::NOTHING, 'w']],
            $pipes,
        );
        try {
            Assert::true(self::waitFor("127.0.0.1:{$port}"), 'php -S starts');
            $request = static function (string $method, string $path, array $headers = [], string $body = '') use ($port): array {
                $lines = [];
                foreach ($headers as $name => $value) {
                    $lines[] = "{$name}: {$value}";
                }
                $context = stream_context_create(['http' => [
                    'method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body,
                    'ignore_errors' => true, 'timeout' => 30, 'follow_location' => 0,
                ]]);
                $responseBody = (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context);
                $status = 0;
                $out = [];
                foreach ($http_response_header ?? [] as $line) {
                    if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m) === 1) {
                        $status = (int) $m[1];
                    } elseif (str_contains($line, ':')) {
                        [$k, $v] = explode(':', $line, 2);
                        $out[strtolower(trim($k))] = trim($v);
                    }
                }
                return [$status, $out, $responseBody];
            };

            $statuses = [];
            for ($i = 0; $i < 3; $i++) {
                $statuses[] = $request('GET', '/api/limited')[0];
            }
            Assert::same([200, 200, 429], $statuses, '#[RateLimit(max: 2)] blocks the third request, each a new PHP request');
            Assert::true(glob($this->dir . '/.lyn-cache/ratelimit/rl_*.json') !== [], 'counted under the cache folder');

            [$status, $headers, $body] = $request('GET', '/boom');
            Assert::same(500, $status, 'a throwing page is a 500');
            Assert::true(!str_contains($body, 'hunter2'), "the exception's message is not shown: {$body}");
            Assert::contains('Something went wrong', $body);
            Assert::same('SAMEORIGIN', $headers['x-frame-options'] ?? null, 'with the security headers');

            $boundary = 'f3put';
            $big = str_repeat('a', 3_000_000);
            [$status, , $body] = $request('PUT', '/api/put', ['Content-Type' => "multipart/form-data; boundary={$boundary}"],
                "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"big.txt\"\r\nContent-Type: text/plain\r\n\r\n{$big}\r\n--{$boundary}--\r\n");
            Assert::same(200, $status, $body);
            Assert::same(['size' => 3_000_000], json_decode($body, true), 'a 3 MB PUT upload arrives whole');

            [$status] = $request('POST', '/api/note', ['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => 'https://evil.test'], 'note=x');
            Assert::same(403, $status, 'a cross-site form post is refused');
            [$status, , $body] = $request('POST', '/api/note', ['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => "http://127.0.0.1:{$port}"], 'note=x');
            Assert::same(200, $status, "the site's own: {$body}");
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    private static function waitFor(string $address): bool
    {
        for ($i = 0; $i < 400; $i++) {
            $socket = @stream_socket_client("tcp://{$address}", $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);
                return true;
            }
            usleep(50_000);
        }
        return false;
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

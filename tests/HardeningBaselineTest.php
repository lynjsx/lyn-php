<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Auth\OAuth;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Cli\AppScaffold;
use Lyn\Cli\Application;
use Lyn\Config\Env;
use Lyn\Dev\HmrBinary;
use Lyn\Http\App;
use Lyn\Http\Cors;
use Lyn\Http\Outbound;
use Lyn\Http\Request;
use Lyn\Http\SecurityHeaders;
use Lyn\Http\UploadedFile;
use Lyn\Lyn;
use Lyn\Mail\LogTransport;
use Lyn\Mail\Message;
use Lyn\Mail\SmtpTransport;
use Lyn\Routing\Redirect;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Html;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;
use Lyn\Service\ServiceAuth;
use Lyn\Storage\LocalDisk;

/**
 * The cross-port hardening baseline (feedback/hardening-baseline.md): one test per gap it found in this port. Each
 * method names the items it covers.
 */
final class HardeningBaselineTest
{
    private string $dir = '';

    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        $this->dir = $this->tempDir();
        Session::reset();
        Session::useMemory(true);
        Auth::reset();
        RateLimiter::reset();
        ServerRegistry::reset();
        try {
            $this->writeProject();
            $this->devEndpointsRefuseOtherSites();
            $this->productionIsDetectedAndSecretsChecked();
            $this->securityHeadersByDefault();
            $this->overRealHttp();
            $this->devServerHidesDotfiles();
            $this->multipartPartsAreLimited();
            $this->redirectsStayOnTheSite();
            $this->urlAttributes();
            $this->browserRedirectsAndAttributes();
            $this->rateLimitMemoryIsBounded();
            $this->oauthStateHasItsOwnPurpose();
            $this->serviceTokensWorkOnce();
            $this->smtpNormalizesLineEndings();
            $this->uploadNamesAreSanitized();
            $this->storageStaysInItsRoot();
            $this->outboundRequestsDontFollowRedirects();
            $this->healthDoesNotShowVersions();
        } finally {
            Session::reset();
            Auth::reset();
            RateLimiter::reset();
            ServerRegistry::reset();
            ServiceAuth::allowReplay();
            ComponentRegistry::debug(false);
            \Lyn\Db\Db::enableQueryLog(false);
            foreach ($this->dirs as $dir) {
                self::rmDir($dir);
            }
        }
    }

    private function writeProject(): void
    {
        $files = [
            'lyn.json' => json_encode(['sources' => ['ui' => 'Hb\\Ui'], 'cache' => '.lyn-cache', 'pages' => 'ui/Pages']),
            'public/index.php' => "<?php\nrequire " . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . ";\n"
                . "\\Lyn\\Autoloader::register();\n\\Lyn\\Http\\App::fromConfig(__DIR__ . '/../lyn.json')->run();\n",
            'public/app.css' => 'body{color:red}',
            'public/.env' => 'SECRET=hunter2',
            'public/.well-known/security.txt' => 'Contact: https://example.test',
            'ui/Pages/Index.lyn' => "<?php\nnamespace Hb\\Ui\\Pages;\nfunction Index(): mixed { return <p>home</p>; }\n",
            'ui/Pages/Go.lyn' => "<?php\nnamespace Hb\\Ui\\Pages;\nuse Lyn\\Page;\nfunction Go(string \$to = '/'): mixed { Page::redirect(\$to); }\n",
            'ui/Pages/Out.lyn' => "<?php\nnamespace Hb\\Ui\\Pages;\nuse Lyn\\Page;\nfunction Out(string \$to = '/'): mixed { Page::redirect(\$to, external: true); }\n",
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

    /** H-01: Studio and /_lyn/hmr refuse other sites and rebinding hosts, and app-wide CORS doesn't reach /_lyn/hmr */
    private function devEndpointsRefuseOtherSites(): void
    {
        $app = $this->app()->use(new Cors(['*']))->hot();
        $local = ['host' => 'localhost:8080'];
        $hmr = $app->handle('GET', '/_lyn/hmr', $local);
        Assert::same(200, $hmr->status, $hmr->body);
        Assert::true(isset(json_decode($hmr->body, true)['code']), 'the fingerprint');
        $same = $app->handle('GET', '/_lyn/hmr', $local + ['origin' => 'http://localhost:8080', 'sec-fetch-site' => 'same-origin']);
        Assert::same(200, $same->status);
        Assert::true(!isset(array_change_key_case($same->headers)['access-control-allow-origin']), "Cors(['*']) doesn't open it");
        Assert::same(403, $app->handle('GET', '/_lyn/hmr', ['host' => 'rebind.evil.test:8080'])->status, 'a rebinding host');
        Assert::same(403, $app->handle('GET', '/_lyn/hmr', $local + ['sec-fetch-site' => 'cross-site'])->status, 'another site');
        Assert::same(403, $app->handle('GET', '/_lyn/hmr', $local + ['origin' => 'https://evil.test'])->status, 'a foreign Origin');

        Assert::same(200, $app->handle('GET', '/_lyn/studio', $local + ['sec-fetch-site' => 'none'])->status, 'Studio opened directly');
        Assert::same(403, $app->handle('GET', '/_lyn/studio', $local + ['sec-fetch-site' => 'cross-site'])->status, 'a link on another site');
        Assert::same(403, $app->handle('GET', '/_lyn/studio/api/db/tables', $local + ['sec-fetch-site' => 'cross-site'])->status,
            'a read from another site');
        Assert::same(403, $app->handle('GET', '/_lyn/studio/api/overview', $local + ['origin' => 'https://evil.test'])->status);
    }

    /** H-02, H-03, H-11: LYN_ENV/APP_ENV production turns debug output off, refuses short secrets, makes cookies Secure */
    private function productionIsDetectedAndSecretsChecked(): void
    {
        $values = new \ReflectionProperty(Env::class, 'values');
        $saved = $values->getValue();
        $savedEnv = [$_ENV['APP_ENV'] ?? null, $_ENV['LYN_ENV'] ?? null, $_ENV['SESSION_SECURE_COOKIE'] ?? null];
        $restore = static function () use ($values, $saved, $savedEnv): void {
            $values->setValue(null, $saved);
            foreach (['APP_ENV', 'LYN_ENV', 'SESSION_SECURE_COOKIE'] as $i => $name) {
                if ($savedEnv[$i] === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $savedEnv[$i];
                }
            }
        };
        $long = bin2hex(random_bytes(32));
        try {
            Env::set('APP_ENV', 'local');
            Env::set('LYN_ENV', '');
            Assert::true(!Env::isProduction(), 'local');
            ServerRegistry::configure(debug: true);
            ComponentRegistry::debug();
            Assert::true(ServerRegistry::isDebug() && ComponentRegistry::isDebug(), 'debug where configured');
            Assert::true(is_string(Auth::issueToken(['sub' => 1], 60, 'short')), 'short secrets work in development');
            Assert::true(!Session::isSecure(), 'no Secure cookie over plain HTTP in development');

            foreach ([['APP_ENV', 'production'], ['APP_ENV', 'prod'], ['LYN_ENV', 'Production']] as [$name, $value]) {
                Env::set('APP_ENV', 'local');
                Env::set($name, $value);
                Assert::true(Env::isProduction(), "{$name}={$value} is production");
                Env::set('LYN_ENV', '');
            }
            Env::set('LYN_ENV', 'production');
            Assert::true(!ServerRegistry::isDebug(), 'exception messages never reach the browser in production');
            Assert::true(!ComponentRegistry::isDebug(), 'nor source maps with server code');
            Assert::throws(static fn () => Auth::issueToken(['sub' => 1], 60, 'short'), 'at least 32 bytes in production');
            Assert::throws(static fn () => Auth::verifyToken('x.y', 'short'), 'at least 32 bytes');
            Assert::true(Auth::verifyToken(Auth::issueToken(['sub' => 1], 60, $long), $long) !== null, 'a 32-byte secret works');
            Assert::throws(fn () => (new LocalDisk($this->dir . '/disk', '/s', 'short'))->temporaryUrl('a.txt'), 'at least 32 bytes');
            Assert::throws(static fn () => ServiceAuth::issue('billing', '{}', secret: 'short'), 'at least 32 bytes');
            Assert::true(Session::isSecure(), 'the session cookie is Secure in production, behind any proxy');
            Env::set('SESSION_SECURE_COOKIE', 'false');
            Assert::true(!Session::isSecure(), 'unless SESSION_SECURE_COOKIE=false says otherwise');
        } finally {
            $restore();
            ServerRegistry::reset();
            ComponentRegistry::debug(false);
        }
    }

    /** H-05: App sends the security headers (now with COOP) without SecurityHeaders being registered */
    private function securityHeadersByDefault(): void
    {
        $res = $this->app()->handle('GET', '/', ['host' => 'app.test']);
        Assert::same(200, $res->status, $res->body);
        foreach (['X-Frame-Options' => 'SAMEORIGIN', 'X-Content-Type-Options' => 'nosniff', 'Cross-Origin-Opener-Policy' => 'same-origin',
            'Referrer-Policy' => 'strict-origin-when-cross-origin'] as $name => $value) {
            Assert::same($value, $res->headers[$name] ?? null, $name);
        }
        Assert::true(!isset($res->headers['Strict-Transport-Security']), 'no HSTS over plain HTTP');
        $rpc = $this->app()->handle('POST', '/_lyn/rpc', ['host' => 'app.test', 'content-type' => 'application/json'], '{}');
        Assert::same('SAMEORIGIN', $rpc->headers['X-Frame-Options'] ?? null, 'server function responses too');

        $off = $this->app()->withoutSecurityHeaders()->handle('GET', '/', ['host' => 'app.test']);
        Assert::true(!isset($off->headers['X-Frame-Options']) && !isset($off->headers['Cross-Origin-Opener-Policy']), 'withoutSecurityHeaders()');
        $own = $this->app()->use(new SecurityHeaders(['X-Frame-Options' => '']))->handle('GET', '/', ['host' => 'app.test']);
        Assert::true(!isset($own->headers['X-Frame-Options']), "the app's own SecurityHeaders decides");
        Assert::same('same-origin', $own->headers['Cross-Origin-Opener-Policy'] ?? null);
    }

    /** H-04, H-05 over real HTTP (php -S, public/index.php): no X-Powered-By, default security headers */
    private function overRealHttp(): void
    {
        [$server, $port] = $this->serve(['-d', 'expose_php=1', '-t', $this->dir . '/public'], $this->dir . '/public/index.php');
        try {
            [$status, $headers, $body] = self::request($port, 'GET', '/');
            Assert::same(200, $status, $body);
            Assert::true(!isset($headers['x-powered-by']), 'no X-Powered-By: ' . json_encode($headers));
            Assert::same('same-origin', $headers['cross-origin-opener-policy'] ?? null);
            Assert::same('SAMEORIGIN', $headers['x-frame-options'] ?? null);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** H-10: `lyn serve` serves files in public/, but not dotfiles (.well-known excepted) */
    private function devServerHidesDotfiles(): void
    {
        $cli = (new \ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        $router = (new \ReflectionMethod(Application::class, 'pagesRouter'))->invoke(
            $cli,
            dirname(__DIR__),
            '\\Lyn\\Project::fromConfigFile(' . var_export($this->dir . '/lyn.json', true) . ')',
            $this->dir . '/public',
            false,
        );
        file_put_contents($this->dir . '/router.php', $router);
        [$server, $port] = $this->serve(['-t', $this->dir . '/public'], $this->dir . '/router.php');
        try {
            [$status, , $body] = self::request($port, 'GET', '/app.css');
            Assert::same([200, 'body{color:red}'], [$status, $body], 'a file in public/');
            [$status, , $body] = self::request($port, 'GET', '/.env');
            Assert::true($status !== 200 && !str_contains($body, 'hunter2'), "a dotfile isn't served: {$status} {$body}");
            [$status, , $body] = self::request($port, 'GET', '/.well-known/security.txt');
            Assert::same(200, $status, '.well-known is');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** H-06: a raw multipart body is read up to Request::MAX_MULTIPART_PARTS parts */
    private function multipartPartsAreLimited(): void
    {
        $build = static function (int $n): string {
            $body = '';
            for ($i = 0; $i < $n; $i++) {
                $body .= "--b\r\nContent-Disposition: form-data; name=\"f{$i}\"\r\n\r\nv\r\n";
            }
            return $body . "--b--\r\n";
        };
        [$fields] = Request::parseMultipart('multipart/form-data; boundary=b', $build(1500));
        Assert::same(Request::MAX_MULTIPART_PARTS, count($fields), 'parts past the limit are ignored');
        [$fields] = Request::parseMultipart('multipart/form-data; boundary=b', $build(Request::MAX_MULTIPART_PARTS));
        Assert::same(Request::MAX_MULTIPART_PARTS, count($fields), 'up to the limit, all of them');
        [$fields] = Request::parseMultipart('multipart/form-data; boundary=b', $build(3));
        Assert::same(['f0' => 'v', 'f1' => 'v', 'f2' => 'v'], $fields);
    }

    /** H-08, H-09: Page::redirect() stays on the site unless external: true, and refuses control characters */
    private function redirectsStayOnTheSite(): void
    {
        $go = fn (string $to, string $page = 'go') => $this->app()->handle('GET', "/{$page}?to=" . rawurlencode($to), ['host' => 'app.test:8080']);
        foreach (['/inside?x=1', 'relative', '?tab=2', 'https://app.test/abs', '//app.test/abs'] as $to) {
            $res = $go($to);
            Assert::same([302, $to], [$res->status, $res->headers['Location'] ?? null], "{$to} is this site");
        }
        foreach (['https://evil.test/x', '//evil.test/x', '/\\evil.test/x', '\\\\evil.test', 'HTTPS://EVIL.test', 'javascript:alert(1)', ' //evil.test', ' /inside', ' https://app.test/abs'] as $to) {
            Assert::throws(static fn () => $go($to), 'another site', json_encode($to) . ' is refused');
        }
        Assert::throws(static fn () => $go("/a\r\nSet-Cookie: s=1"), 'control characters', 'CR/LF would split the header');
        foreach (["/a\0b", "\x01//evil.test", "\x01/inside", "/\t/evil.test", "\t/inside", "/inside\x7F"] as $to) {
            Assert::throws(static fn () => $go($to), 'control characters', (string) json_encode($to));
            Assert::same('', Redirect::targetHost($to), 'nor does targetHost() take it for this site: ' . json_encode($to));
        }
        $out = $go('https://pay.test/checkout', 'out');
        Assert::same([302, 'https://pay.test/checkout'], [$out->status, $out->headers['Location'] ?? null], 'external: true');

        Assert::same(null, Redirect::targetHost('/a//b'));
        Assert::same([null, '', ''], [Redirect::targetHost('/a b'), Redirect::targetHost(' /a'), Redirect::targetHost(' //evil.test')]);
        Assert::same('evil.test', Redirect::targetHost('/\\evil.test'));
        Assert::same('', Redirect::targetHost('mailto:a@b.c'));

        // In browser code: the compiled call asks navigate() for this origin only, unless external: true
        $js = Lyn::compileSource(<<<'PHP'
            <?php
            use Lyn\Page;
            function HbCompile(string $u = '/'): mixed
            {
                return <div><button onClick={() => Page::redirect($u)}>a</button><button onClick={() => Page::redirect($u, external: true)}>b</button></div>;
            }
            PHP)->jsCode;
        Assert::contains('{replace: true, sameOrigin: true}', $js);
        Assert::contains('{replace: true, sameOrigin: !(true)}', $js);
    }

    /** H-25: srcset checked, data:image/ only where an image loads, no srcdoc from data */
    private function urlAttributes(): void
    {
        Assert::same(' src="data:image/png;base64,AA"', Html::attribute('src', 'data:image/png;base64,AA'));
        Assert::same(' href="about:blank"', Html::attribute('href', 'data:image/svg+xml,<svg onload=alert(1)>'), 'not on a link');
        Assert::same(' srcset="/a.png 1x, https://cdn.test/b.png 2x"', Html::attribute('srcset', '/a.png 1x, https://cdn.test/b.png 2x'));
        Assert::same(' srcset="about:blank"', Html::attribute('srcset', '/a.png 1x, javascript:alert(1) 2x'));
        Assert::same(' srcSet="about:blank"', Html::attribute('srcSet', ' JavaScript:x'));
        Assert::throws(static fn () => Lyn::compileSource("<?php\nfunction HbFrame(string \$h = ''): mixed { return <iframe srcdoc={\$h} />; }\n"), 'srcdoc');
        Assert::contains('srcdoc', Lyn::compileSource("<?php\nfunction HbFrame2(): mixed { return <iframe srcdoc=\"<p>hi</p>\" />; }\n")->phpCode,
            "a literal srcdoc is the developer's own");
    }

    /** H-09, H-25 in the browser runtime: Page::redirect() to another origin, srcset and data: URLs */
    private function browserRedirectsAndAttributes(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            echo "  (HardeningBaselineTest browser part skipped: node not found)\n";
            return;
        }
        ComponentRegistry::reset();
        $compiled = Lyn::compileSource(<<<'PHP'
            <?php
            use Lyn\Page;
            function HbGo(string $next = 'https://evil.test/x'): mixed
            {
                $n = state(0);
                return <div>
                    <button class="redir" onClick={() => Page::redirect($next)}>r</button>
                    <button class="ext" onClick={() => Page::redirect($next, external: true)}>e</button>
                    <button class="home" onClick={() => Page::redirect('/home')}>h</button>
                    <button class="inc" onClick={() => $n++}>+</button>
                    <img class="set" srcset={$n > 0 ? '/a.png 1x, javascript:x 2x' : '/a.png 1x, /b.png 2x'} src={$n > 0 ? 'data:text/html,x' : 'data:image/png;base64,AA'} />
                    <a class="img" href={$n > 0 ? 'data:image/png;base64,AA' : '/ok'}>i</a>
                </div>;
            }
            PHP);
        $dir = $this->tempDir();
        file_put_contents("{$dir}/components.php", $compiled->phpCode);
        file_put_contents("{$dir}/components.js", \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
        require "{$dir}/components.php";
        $html = (string) ComponentRegistry::render('HbGo', []);
        Assert::contains('srcset="/a.png 1x, /b.png 2x" src="data:image/png;base64,AA"', $html);

        $fakeDom = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $components = json_encode("{$dir}/components.js");
        $htmlJs = json_encode($html);
        $script = <<<JS
            const assert = require('assert');
            const { install, settle } = require({$fakeDom});
            const { \$, errors } = install({$htmlJs});
            console.error = () => {};
            (async () => {
              const loads = [];
              global.location = {
                href: 'https://app.test/here',
                assign(url) { loads.push(['assign', url]); },
                replace(url) { loads.push(['replace', url]); },
              };
              require({$runtime});
              require({$components});
              \$('button[class="redir"]').click();
              await settle();
              assert.deepStrictEqual(loads, [], 'Page::redirect() to another site goes nowhere');
              assert.strictEqual(errors.length, 1);
              assert.ok(/another site/.test(errors[0].error.message), errors[0].error.message);
              \$('button[class="ext"]').click();
              \$('button[class="home"]').click();
              await settle();
              assert.deepStrictEqual(loads, [['replace', 'https://evil.test/x'], ['replace', 'https://app.test/home']]);
              // navigate() itself still goes to other sites (a link may)
              window.__lyn.navigate('https://elsewhere.test/');
              assert.deepStrictEqual(loads[2], ['assign', 'https://elsewhere.test/']);
              \$('button[class="inc"]').click();
              await settle();
              assert.strictEqual(\$('img[class="set"]').getAttribute('srcset'), 'about:blank', 'one unsafe srcset URL blanks it');
              assert.strictEqual(\$('img[class="set"]').getAttribute('src'), 'about:blank');
              assert.strictEqual(\$('a[class="img"]').getAttribute('href'), 'about:blank', 'no data: on a link');
              // on* and srcdoc are never bound from data, whatever path reaches applyAttr (blocks, spreads, modules)
              let applyAttr;
              window.__lyn.extend('hb-probe', (rt) => { applyAttr = rt.applyAttr; });
              const probe = document.createElement('iframe');
              applyAttr(probe, 'onload', 'alert(1)');
              applyAttr(probe, 'onClick', 'alert(1)');
              applyAttr(probe, 'srcdoc', '<script>alert(1)<\/script>');
              applyAttr(probe, 'open', true);
              assert.strictEqual(probe.getAttribute('onload'), null);
              assert.strictEqual(probe.getAttribute('onClick'), null);
              assert.strictEqual(probe.getAttribute('srcdoc'), null);
              assert.strictEqual(probe.getAttribute('open'), '', 'boolean open still works');
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
        $file = $this->tempDir() . '/scenario.js';
        file_put_contents($file, $script);
        exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "the browser scenario failed:\n" . implode("\n", $out));
        Assert::same(['ok'], $out);
    }

    /** H-14: the in-memory rate-limit store (CLI, long-running workers) keeps at most MAX_MEMORY_BUCKETS buckets */
    private function rateLimitMemoryIsBounded(): void
    {
        RateLimiter::reset();
        Assert::same(null, RateLimiter::directory(), 'the command line keeps buckets in memory');
        $now = 1_000_000;
        for ($i = 0; $i < RateLimiter::MAX_MEMORY_BUCKETS + 50; $i++) {
            RateLimiter::hit("k{$i}", 60, $now);
        }
        $buckets = (new \ReflectionProperty(RateLimiter::class, 'buckets'))->getValue();
        Assert::same(RateLimiter::MAX_MEMORY_BUCKETS, count($buckets), 'bounded');
        Assert::true(isset($buckets['k' . (RateLimiter::MAX_MEMORY_BUCKETS + 49)]) && !isset($buckets['k0']), 'the oldest go first');
        RateLimiter::hit('fresh', 60, $now + 120);
        $buckets = (new \ReflectionProperty(RateLimiter::class, 'buckets'))->getValue();
        Assert::true(count($buckets) <= RateLimiter::MAX_MEMORY_BUCKETS, 'expired buckets are dropped');
        RateLimiter::reset();
    }

    /** H-17: the OAuth state cookie carries its own purpose, so another token signed with APP_KEY isn't one */
    private function oauthStateHasItsOwnPurpose(): void
    {
        $secret = bin2hex(random_bytes(32));
        $verify = new \ReflectionMethod(OAuth::class, 'verifyStatePayload');
        $sign = new \ReflectionMethod(OAuth::class, 'signStatePayload');
        $state = ['typ' => OAuth::STATE_TYPE, 'p' => 'github', 's' => 'abc', 'v' => 'ver', 'exp' => time() + 60];
        Assert::same('abc', $verify->invoke(null, $sign->invoke(null, $state, $secret), $secret)['s'] ?? null, 'a state verifies');
        $unTyped = $state;
        unset($unTyped['typ']);
        Assert::same(null, $verify->invoke(null, $sign->invoke(null, $unTyped, $secret), $secret), 'a payload without the purpose');
        $authToken = Auth::issueToken(['p' => 'github', 's' => 'abc', 'v' => 'ver'], 60, $secret);
        Assert::same(null, $verify->invoke(null, $authToken, $secret), 'an Auth::issueToken() token is not a state');
        OAuth::configure('github', 'id', 'sec', 'https://app.test/cb');
        OAuth::setStateSecret($secret);
        try {
            $cookie = OAuth::authorization('github')['cookieToken'];
            Assert::same(OAuth::STATE_TYPE, $verify->invoke(null, $cookie, $secret)['typ'] ?? null, 'authorization() signs the purpose');
        } finally {
            OAuth::reset();
        }
    }

    /** H-18: a service token works once by default; allowReplay() opts out */
    private function serviceTokensWorkOnce(): void
    {
        $secret = bin2hex(random_bytes(32));
        $body = '{"fn":"charge","args":[7]}';
        $replay = new \ReflectionProperty(ServiceAuth::class, 'replayAllowed');
        $firstUse = new \ReflectionProperty(ServiceAuth::class, 'firstUse');
        $replay->setValue(null, false);
        $firstUse->setValue(null, null); // the default, as in a fresh process
        $token = ServiceAuth::issue('billing', $body, secret: $secret, caller: 'gateway');
        Assert::same('gateway', ServiceAuth::check($token, $body, $secret, audience: 'billing')['svc'] ?? null, 'first use');
        Assert::throws(static fn () => ServiceAuth::check($token, $body, $secret, audience: 'billing'), 'already used', 'a replay is refused');
        ServiceAuth::allowReplay();
        $token = ServiceAuth::issue('billing', $body, secret: $secret, caller: 'gateway');
        ServiceAuth::check($token, $body, $secret, audience: 'billing');
        Assert::same('gateway', ServiceAuth::check($token, $body, $secret, audience: 'billing')['svc'] ?? null, 'allowReplay()');
        try {
            ServiceAuth::check('bad', $body, $secret, audience: 'billing');
        } catch (RpcError $e) {
            Assert::same(401, $e->status);
        }
    }

    /** H-28: bare CR and bare LF both become CRLF before dot-stuffing (no SMTP smuggling); TLS is verified */
    private function smtpNormalizesLineEndings(): void
    {
        $data = SmtpTransport::dataSection("Subject: x\r\n\r\nline one\r.\rMAIL FROM:<x@evil.test>\n.\nend");
        Assert::true(preg_match('/\r(?!\n)|(?<!\r)\n/', $data) !== 1, 'only CRLF line endings: ' . json_encode($data));
        Assert::same("Subject: x\r\n\r\nline one\r\n..\r\nMAIL FROM:<x@evil.test>\r\n..\r\nend\r\n", $data, 'every line that starts with . is stuffed');
        Assert::same("..\r\n..x\r\n", SmtpTransport::dataSection(".\r\n.x"), 'a first line too');

        // A real send over a socket pair ends the message once
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_timeout($client, 3);
        fwrite($server, "220 mail.test ESMTP\r\n250 mail.test\r\n250 OK\r\n250 OK\r\n354 Go\r\n250 Queued\r\n");
        (new SmtpTransport(host: 'mail.test', port: 25, encryption: 'none', streamFactory: static fn () => $client))
            ->send(Message::make()->from('a@lyn.test')->to('b@lyn.test')->subject('Hi')->text("a\r.\rb"));
        stream_set_blocking($server, false);
        $wire = (string) stream_get_contents($server);
        fclose($server);
        Assert::same(1, substr_count($wire, "\r\n.\r\n"), 'one end of message');

        $tls = SmtpTransport::tlsOptions('mail.test');
        Assert::same([true, true, false, 'mail.test'], [$tls['verify_peer'], $tls['verify_peer_name'], $tls['allow_self_signed'], $tls['peer_name']]);
    }

    /** H-29: upload names lose directories, control characters and leading dots */
    private function uploadNamesAreSanitized(): void
    {
        foreach (['../../etc/passwd' => 'passwd', '..\\..\\shell.php' => 'shell.php', 'C:\\fakepath\\cat.gif' => 'cat.gif',
            '.htaccess' => 'htaccess', "a\0b\r\n.png" => 'ab.png', '' => 'upload.bin', ' .. ' => 'upload.bin', 'résumé.pdf' => 'résumé.pdf'] as $in => $out) {
            Assert::same($out, UploadedFile::safeName((string) $in), json_encode($in));
        }
        Assert::same(200, strlen(UploadedFile::safeName(str_repeat('é', 150))), 'long names are cut on a character boundary');
        [, $files] = Request::parseMultipart('multipart/form-data; boundary=b',
            "--b\r\nContent-Disposition: form-data; name=\"f\"; filename=\"..\\\\..\\\\x.php\"\r\nContent-Type: image/png\r\n\r\nhello\r\n--b--\r\n");
        Assert::same('x.php', $files['f'][0]->name ?? null, 'a raw multipart file name');
        Assert::same('passwd', UploadedFile::fromPhpFile(['name' => '../passwd', 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_OK])->name);
    }

    /** H-30: a link inside a disk that leads outside is refused like ..; the mail log is private */
    private function storageStaysInItsRoot(): void
    {
        $root = $this->tempDir();
        $outside = $this->tempDir();
        file_put_contents("{$outside}/secret.txt", 'top secret');
        symlink($outside, "{$root}/out");
        $disk = new LocalDisk($root, '/s');
        Assert::true($disk->put('in/a.txt', 'ok') && $disk->get('in/a.txt') === 'ok', 'normal paths work');
        Assert::throws(static fn () => $disk->get('out/secret.txt'), 'outside the disk');
        Assert::throws(static fn () => $disk->put('out/new.txt', 'x'), 'outside the disk');
        Assert::true(!is_file("{$outside}/new.txt"), 'nothing written outside');
        Assert::same(null, (new LocalDisk($root . '/not-yet', '/s'))->get('a.txt'), 'a root that does not exist yet');

        $log = $this->tempDir() . '/logs/mail.log';
        (new LogTransport($log))->send(Message::make()->from('a@lyn.test')->to('b@lyn.test')->subject('Reset')->text('https://app.test/reset/abc'));
        Assert::same('0600', substr(sprintf('%o', fileperms($log)), -4), 'the mail log (reset links) is private');
        Assert::same('0700', substr(sprintf('%o', fileperms(dirname($log))), -4));
    }

    /** H-31, H-08: outgoing requests check TLS, never follow redirects, and refuse header injection */
    private function outboundRequestsDontFollowRedirects(): void
    {
        $o = Outbound::options('POST', ['Authorization' => 'Bearer t', 'Content-Type' => 'application/json'], '{}', 5.0);
        Assert::same(0, $o['http']['follow_location'], 'no redirects (they would carry the Authorization header)');
        Assert::same([true, true], [$o['ssl']['verify_peer'], $o['ssl']['verify_peer_name']]);
        Assert::same("Authorization: Bearer t\r\nContent-Type: application/json\r\n", $o['http']['header']);
        Assert::throws(static fn () => Outbound::options('GET', ['X-A' => "v\r\nX-Injected: 1"], '', 1.0), 'Invalid outgoing HTTP header');
        Assert::throws(static fn () => Outbound::options('GET', ["X\nB" => 'v'], '', 1.0), 'Invalid outgoing HTTP header');

        // Over HTTP: a 302 from the server is returned as it is, not followed
        file_put_contents($this->dir . '/public/redir.php', "<?php\nheader('Location: http://127.0.0.1:1/stolen', true, 302);\necho 'moved';\n");
        [$server, $port] = $this->serve(['-t', $this->dir . '/public']);
        try {
            $fp = @fopen("http://127.0.0.1:{$port}/redir.php", 'rb', false, Outbound::context('GET', ['Authorization' => 'Bearer t'], '', 5.0));
            Assert::true(is_resource($fp), 'the request ran');
            $meta = stream_get_meta_data($fp);
            $body = (string) stream_get_contents($fp);
            fclose($fp);
            Assert::contains('302', (string) ($meta['wrapper_data'][0] ?? ''), 'the redirect itself is the answer');
            Assert::same('moved', $body);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** H-04: the API starter's health endpoint doesn't name the PHP version */
    private function healthDoesNotShowVersions(): void
    {
        $target = $this->tempDir() . '/api';
        AppScaffold::createApp($target, 'api');
        $health = (string) file_get_contents($target . '/ui/api/Health.lyn');
        Assert::contains("'ok' => true", $health);
        Assert::notContains('PHP_VERSION', $health);
    }

    /**
     * @param list<string> $options php options before -S
     * @return array{0: resource, 1: int}
     */
    private function serve(array $options, ?string $router = null): array
    {
        $port = HmrBinary::freePort();
        $server = proc_open(
            [Assert::php(), ...$options, '-S', "127.0.0.1:{$port}", ...($router !== null ? [$router] : [])],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        Assert::true(is_resource($server), 'php -S started');
        for ($i = 0; $i < 100; $i++) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);
                return [$server, $port];
            }
            usleep(50_000);
        }
        throw new \RuntimeException('php -S did not start');
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(int $port, string $method, string $path): array
    {
        $context = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 30, 'follow_location' => 0]]);
        $body = (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context);
        $status = 0;
        $headers = [];
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m) === 1) {
                $status = (int) $m[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
        return [$status, $headers, $body];
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_hardening_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $this->dirs[] = $dir;
        return (string) realpath($dir);
    }

    private static function rmDir(string $dir): void
    {
        if (is_link($dir)) {
            unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $path = "{$dir}/{$entry}";
                is_dir($path) && !is_link($path) ? self::rmDir($path) : unlink($path);
            }
        }
        rmdir($dir);
    }
}

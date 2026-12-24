<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Http\App;
use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Html;
use Lyn\Runtime\Loader;

/**
 * The browser-side findings of feedback #3 (items 13 and 26): URLs and other attribute values rendered the same
 * safe way by the server and the browser, island markers inside html={...} content, and navigation (javascript:
 * URLs, redirects to another site, prefetching sign-out links, a % in a #fragment).
 */
final class Feedback3BrowserTest
{
    private const SOURCE = <<<'PHP'
<?php
use Lyn\Page;

function F3Attrs(string $url = 'javascript:alert(1)', string $color = 'red;position:fixed', bool $startOpen = false): mixed
{
    $on = state(true);
    $open = state($startOpen);
    return <div>
        <button class="flip" onClick={() => $on = !$on}>flip</button>
        <button class="open" onClick={() => $open = !$open}>open</button>
        {$on ? <div class="shown">
            <a class="u1" href={$url}>x</a>
            <a class="u2" href="javascript:void(0)">s</a>
            <img src={"data:image/png;base64,AA"} />
            <a class="ok" href={"/path?q=1#top"}>ok</a>
            <a class="mail" href={"mailto:a@b.c"}>m</a>
            <form action={" JaVa\tScRiPt:x"}><button formaction={"data:text/html,<b>"}>go</button></form>
            <span class="flags" aria-expanded={$open} aria-hidden={true} draggable={true} spellcheck={false} contenteditable={$open} title={false}>b</span>
            <span class="list" rel={['noopener', 'nofollow' => $open, 'x' => true]} data-n={[1, 2]}>l</span>
            <span class="st" style={['color' => $color, 'background' => 'url(data:image/png;base64,AA)', 'margin' => null, 'content' => '"\\201C"', 'x' => 'a\\']}>s</span>
        </div> : <i>off</i>}
        <a class="top" href={$url} aria-expanded={$open}>top</a>
    </div>;
}

function F3Victim(): mixed
{
    $hits = state(0);
    return <div class="victim"><button class="hit" onClick={() => $hits++}>hit</button><p class="hits">{$hits}</p></div>;
}

function F3Static(string $bio): mixed
{
    return <article class="bio" html={$bio}></article>;
}

function F3Btn(?\Lyn\Runtime\Handler $onPress = null): mixed
{
    return <button class="press" onClick={$onPress}>p</button>;
}

function F3Host(): mixed
{
    $n = state(0);
    $pressed = state(0);
    $body = state('<p>safe</p>');
    return <div class="hostisland">
        <button class="inc" onClick={() => $n++}>inc</button>
        <p class="n">{$n}</p>
        <div class="host" html={$body}></div>
        <F3Btn onPress={() => $pressed++} />
        <p class="pressed">{$pressed}</p>
    </div>;
}

function F3Rows(): mixed
{
    $rows = state([['id' => 1, 'html' => '<b class="forge">click me</b>']]);
    $hits = state(0);
    return <div>
        <ul>{array_map(fn($r) => <li key={$r['id']}><span html={$r['html']}></span><button class="del" onClick={() => $hits++}>x</button></li>, $rows)}</ul>
        <p class="rowhits">{$hits}</p>
        <button class="add" onClick={() => $rows[] = ['id' => 2, 'html' => '<b class="forge2">me too</b>']}>add</button>
    </div>;
}

function F3Go(string $next = 'javascript:alert(1)'): mixed
{
    $n = state(0);
    return <div>
        <button class="go" onClick={() => navigate($next)}>go</button>
        <button class="redir" onClick={() => Page::redirect($next)}>redirect</button>
    </div>;
}
PHP;

    private const SITE = [
        'ui/Pages/Layout.lyn' => <<<'PHP'
            <?php
            namespace F3\Ui\Pages;
            use Lyn\Page;
            function Layout(mixed $children = null): mixed
            {
                Page::title('Site');
                Page::meta('description', 'Tom "&" <b>');
                Page::meta('og:title', "It's <here>");
                return <div class="site">
                    <nav>
                        <a href="/docs">Docs</a> <a href="/logout">Out</a> <a href="/account/Sign-Out/">Leave</a>
                        <a href="/signouts">Signouts</a> <a href="/away">Away</a>
                    </nav>
                    <main>{$children}</main>
                </div>;
            }
            PHP,
        'ui/Pages/Index.lyn' => <<<'PHP'
            <?php
            namespace F3\Ui\Pages;
            function Index(): mixed { return <h1>Home</h1>; }
            PHP,
        'ui/Pages/Docs.lyn' => <<<'PHP'
            <?php
            namespace F3\Ui\Pages;
            function Docs(): mixed { return <article><h1>Docs</h1><p id="café">accents</p><p id="100%">percent</p></article>; }
            PHP,
    ];

    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        $this->serverAttributes();
        $node = Os::node();
        if ($node === '') {
            echo "  (Feedback3BrowserTest skipped: node not found)\n";
            return;
        }
        try {
            $this->islands($node);
            $this->navigation($node);
        } finally {
            Loader::use(null);
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    /** What Html::attribute() writes (the compiler writes static markup with it, so static values too). */
    private function serverAttributes(): void
    {
        $href = static fn (string $url): string => Html::attribute('href', $url);
        // data:image/ only where an image loads (hardening baseline H-25), never on a link
        foreach (['javascript:alert(1)', 'JavaScript:x', " \x01java\tscript:x", "jav\nascript:x", 'vbscript:x', 'data:text/html,<b>', 'file:///etc/passwd', 'chrome:x', 'data:image/png;base64,AA'] as $url) {
            Assert::same(' href="about:blank"', $href($url), json_encode($url) . ' is neutralized');
        }
        foreach (['/a?b=c:d#e', 'b/c:d', '?x', '#top', '//cdn.test/x', 'https://a.test/', 'HTTP://a.test/', 'mailto:a@b.c', 'tel:+1', 'sms:+1', 'blob:https://a.test/1', '1:2', ''] as $url) {
            Assert::same(' href="' . htmlspecialchars($url, ENT_QUOTES) . '"', $href($url), json_encode($url) . ' is kept');
        }
        foreach (['src', 'SRC', 'action', 'formAction', 'xlink:href', 'poster', 'cite'] as $name) {
            Assert::same(" {$name}=\"about:blank\"", Html::attribute($name, 'javascript:x'), "{$name} holds a URL");
        }
        Assert::same(' title="javascript:x"', Html::attribute('title', 'javascript:x'), 'other attributes are text');
        Assert::same(' href', Html::attribute('href', true));

        Assert::same(' aria-expanded="false" aria-hidden="true" spellcheck="false" draggable="true" contentEditable="false"',
            Html::attribute('aria-expanded', false) . Html::attribute('aria-hidden', true) . Html::attribute('spellcheck', false)
            . Html::attribute('draggable', true) . Html::attribute('contentEditable', false));
        Assert::same(' aria-label="x"', Html::attribute('aria-label', 'x') . Html::attribute('aria-busy', null));
        Assert::same(' title', Html::attribute('title', true) . Html::attribute('title', false), 'other attributes: present or absent');

        Assert::same(' rel="noopener x" data-n="1 2"', Html::attribute('rel', ['noopener', 'nofollow' => false, 'x' => true]) . Html::attribute('data-n', [1, 2]),
            'an array is a list, as class takes it, not "Array"');
        Assert::same(
            ' style="color:red\;position:fixed;background:url(data:image/png\;base64,AA);content:&quot;\201C&quot;;a\{b:c\}\\\\;x:a\\\\"',
            Html::attribute('style', ['color' => 'red;position:fixed', 'background' => 'url(data:image/png;base64,AA)', 'content' => '"\201C"', 'a{b' => 'c}\\\\', 'm' => null, 'x' => 'a\\']),
            'a ; { } in a style value is escaped, and so is a backslash that ends it; escapes in it are kept',
        );
    }

    private function islands(string $node): void
    {
        ComponentRegistry::reset();
        $compiled = Lyn::compileSource(self::SOURCE);
        $dir = $this->tempDir();
        file_put_contents("{$dir}/components.php", $compiled->phpCode);
        file_put_contents("{$dir}/components.js", \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
        require "{$dir}/components.php";

        // The server: unsafe URLs neutralized, static ones too; booleans, lists and style maps as the browser has them
        $closed = (string) ComponentRegistry::render('F3Attrs', []);
        $open = (string) ComponentRegistry::render('F3Attrs', ['startOpen' => true]);
        foreach (['<a class="u1" href="about:blank">', '<a class="u2" href="about:blank">', '<img src="data:image/png;base64,AA">',
            '<a class="ok" href="/path?q=1#top">', '<form action="about:blank"><button formaction="about:blank">',
            'aria-expanded="false" aria-hidden="true" draggable="true" spellcheck="false" contenteditable="false">',
            'rel="noopener x" data-n="1 2"', 'style="color:red\;position:fixed;background:url(data:image/png\;base64,AA);content:&quot;\201C&quot;;x:a\\\\"'] as $part) {
            Assert::contains($part, $closed);
        }
        Assert::contains('rel="noopener nofollow x"', $open);
        Assert::contains('contenteditable="true"', $open);
        Assert::notContains('javascript', (string) preg_replace('~<script.*?</script>~s', '', $closed . $open), 'only the props have it');
        Assert::notContains('Array', $closed);

        $this->runScenario($node, $dir, 'attributes', $closed, <<<JS
            // The browser renders the block again as the server did: created, then patched
            const openHtml = (() => { const r = new FakeElement('body'); parseHtml({$this->js($open)}, r); return r; })();
            const shown = (root) => serialize(root.querySelector('div[class="shown"]'));
            const top = (root) => serialize(root.querySelector('a[class="top"]'));
            const server = shown(body);
            require(RUNTIME);
            require(COMPONENTS);
            assert.strictEqual(shown(body), server, 'adopted as the server rendered it');
            \$('button[class="flip"]').click();
            await settle();
            assert.strictEqual(\$('i').textContent, 'off');
            \$('button[class="flip"]').click();
            await settle();
            assert.strictEqual(shown(body), server, 'rendered by the browser as by the server');
            \$('button[class="open"]').click();
            await settle();
            assert.strictEqual(shown(body), shown(openHtml), 'patched as the server renders the other state');
            assert.strictEqual(top(body), top(openHtml), 'an island attribute updated as the server renders it');
            assert.strictEqual(\$('a[class="top"]').getAttribute('href'), 'about:blank');
            assert.deepStrictEqual(errors, []);
            JS);

        $victim = (string) ComponentRegistry::render('F3Victim', []);
        $host = (string) ComponentRegistry::render('F3Host', []);
        $static = (string) ComponentRegistry::render('F3Static', ['bio' => '<p>bio</p>']);
        Assert::contains('<article class="bio" data-pe-html><p>bio</p></article>', $static, 'html= is marked, also outside islands');
        Assert::contains('<div class="host" data-pe-html data-pe-e="1"><p>safe</p></div>', $host);

        $this->runScenario($node, $dir, 'html= content', $victim . $host . $static, <<<'JS'
            // HTML a sanitizer let through (it keeps data-* attributes and comments), with Lyn's markers copied from
            // the page: another island's id and component, an element id, a text slot, a handler token
            const victimId = $('[data-pe-comp="F3Victim"]').getAttribute('data-pe-id');
            const token = $('button[class="press"]').getAttribute('data-pe-h');
            const fakeIsland = (cls) => '<div data-pe-id="' + victimId + '" data-pe-comp="F3Victim"><button class="' + cls + '" data-pe-e="0">x</button><p class="hits">0</p></div>';
            $('div[class="host"]').innerHTML = '<button class="forged" data-pe-e="0">f</button><!--pe:t:0-->ft<i class="forgedh" data-pe-h="' + token + '">h</i>' + fakeIsland('fakehit');
            $('article[class="bio"]').innerHTML = fakeIsland('fakehit2');
            require(RUNTIME);
            require(COMPONENTS);
            for (const cls of ['fakehit', 'fakehit2']) {
              const fake = $('button[class="' + cls + '"]');
              assert.strictEqual(fake.closest('[data-pe-id]').__peState, undefined, 'an island inside html= content is not hydrated (' + cls + ')');
              assert.strictEqual(fake.listeners.size, 0);
            }
            window.__lyn.hydrateAll();
            assert.strictEqual($('button[class="fakehit"]').closest('[data-pe-id]').__peState, undefined, 'nor later');
            $('button[class="forged"]').click();
            $('i[class="forgedh"]').click();
            await settle();
            assert.strictEqual($('p[class="n"]').textContent, '0', 'an element id inside html= content gets no handler');
            assert.strictEqual($('p[class="pressed"]').textContent, '0', 'nor does a handler token');
            $('button[class="inc"]').click();
            $('button[class="press"]').click();
            await settle();
            assert.strictEqual($('p[class="n"]').textContent, '1', 'the real element has its handler, and its text slot is the real one');
            assert.strictEqual($('p[class="pressed"]').textContent, '1');
            $('button[class="hit"]').click();
            await settle();
            assert.strictEqual($$('p[class="hits"]')[0].textContent, '1', 'the real island works');
            assert.deepStrictEqual(errors, []);
            JS);

        $this->runScenario($node, $dir, 'html= in a row', (string) ComponentRegistry::render('F3Rows', []), <<<'JS'
            require(RUNTIME);
            require(COMPONENTS);
            assert.ok($('b[class="forge"]').closest('[data-pe-html]'), 'adopting a row keeps the mark the server wrote');
            // A row the browser adds is marked as the server marks one
            $('button[class="add"]').click();
            await settle();
            assert.ok($('b[class="forge2"]').parentNode.hasAttribute('data-pe-html'));
            assert.strictEqual(serialize($$('li')[1]), '<li><span data-pe-html><b class="forge2">me too</b></span><button class="del">x</button></li>');
            $$('button[class="del"]')[1].click();
            await settle();
            assert.strictEqual($('p[class="rowhits"]').textContent, '1');
            assert.deepStrictEqual(errors, []);
            JS);

        // navigate() without the nav module (lyn.js), from a handler: javascript: is refused, pages and links aren't
        $this->runScenario($node, $dir, 'navigate', (string) ComponentRegistry::render('F3Go', []), <<<'JS'
            const loads = [];
            global.location = {
              href: 'https://app.test/here',
              assign(url) { loads.push(['assign', url]); },
              replace(url) { loads.push(['replace', url]); },
            };
            require(RUNTIME);
            require(COMPONENTS);
            $('button[class="go"]').click();
            $('button[class="redir"]').click();
            await settle();
            for (const url of ['data:text/html,<script>alert(1)</script>', ' java\tscript:alert(1)', 'vbscript:x']) window.__lyn.navigate(url);
            assert.deepStrictEqual(loads, [], 'nothing loaded');
            assert.strictEqual(errors.length, 5);
            assert.ok(errors.every((e) => e.where === 'navigate()'), 'each refusal is reported');
            assert.strictEqual(errors[0].error.message, 'a javascript: URL is not a page to go to');
            window.__lyn.navigate('/next?x=1');
            window.__lyn.navigate('https://elsewhere.test/', { replace: true });
            window.__lyn.navigate('mailto:a@b.c');
            assert.deepStrictEqual(loads, [['assign', 'https://app.test/next?x=1'], ['replace', 'https://elsewhere.test/'], ['assign', 'mailto:a@b.c']]);
            // A page opened from a file: its own files are pages too, a javascript: URL still isn't
            global.location.href = 'file:///site/index.html';
            window.__lyn.navigate('about.html');
            window.__lyn.navigate('javascript:alert(1)');
            assert.deepStrictEqual(loads.slice(3), [['assign', 'file:///site/about.html']]);
            assert.strictEqual(errors.length, 6);
            JS);
    }

    private function navigation(string $node): void
    {
        $app = new App($this->project(self::SITE));
        $pages = [];
        foreach (['/', '/docs'] as $uri) {
            $res = $app->handle('GET', $uri);
            Assert::same(200, $res->status, "{$uri} renders: {$res->body}");
            $pages[$uri] = ['status' => $res->status, 'headers' => $res->headers, 'body' => $res->body];
        }
        Assert::contains('<meta name="description" content="Tom &quot;&amp;&quot; &lt;b&gt;">', $pages['/']['body'], 'Page::meta() escapes');
        Assert::contains('<meta property="og:title" content="It&#039;s &lt;here&gt;">', $pages['/']['body'], 'Open Graph names are properties');
        // A page that redirects to another site, which answers with a Lyn page of its own
        $pages['/away'] = ['status' => 302, 'headers' => ['Location' => 'https://evil.test/landing'], 'body' => ''];
        $pages['/landing'] = $pages['/docs'];

        $script = $this->scenario(<<<'JS'
            // Hover prefetching leaves sign-out links alone
            for (const text of ['Out', 'Leave']) link(text).dispatchEvent({ type: 'touchstart' });
            await settle(5);
            assert.deepStrictEqual(b.fetches, [], 'a sign-out link is not prefetched');
            link('Signouts').dispatchEvent({ type: 'touchstart' });
            await settle(5);
            assert.deepStrictEqual(b.fetches.map((f) => f.url), ['/signouts'], 'a path that only starts like one is');

            // A redirect to another site: loaded there in full, never swapped into this page
            await window.__lyn.navigate('/away');
            assert.strictEqual(location.href, 'https://app.test/');
            assert.deepStrictEqual(b.fullLoads, ['https://evil.test/landing']);
            assert.strictEqual(b.$('h1').textContent, 'Home');

            // Fragments: as written, decoded, or with a % that starts no escape (no URIError after the swap)
            await window.__lyn.navigate('/docs#café');
            assert.strictEqual(location.hash, '#caf%C3%A9');
            assert.strictEqual(scrolls[scrolls.length - 1], b.$('p[id="café"]'), 'a percent-encoded fragment is decoded');
            await window.__lyn.navigate('/docs#100%');
            assert.strictEqual(scrolls[scrolls.length - 1], b.$('p[id="100%"]'), 'a fragment is first looked for as written');
            await window.__lyn.navigate('/#50%');
            assert.deepStrictEqual(scrolls[scrolls.length - 1], [0, 0], 'a % that starts no escape: no such element');
            assert.strictEqual(b.$('h1').textContent, 'Home');

            // javascript: and data: are not pages: refused (and reported), whatever the options
            const loads = b.fullLoads.length;
            await window.__lyn.navigate('javascript:alert(1)');
            await window.__lyn.navigate('javascript:alert(1)', { replace: true });
            await window.__lyn.navigate('data:text/html,<script>alert(1)</script>', { reload: true });
            await window.__lyn.navigate('javascript:alert(1)', { shallow: true });
            assert.strictEqual(b.fullLoads.length, loads);
            assert.strictEqual(location.href, 'https://app.test/#50%');
            assert.strictEqual(b.errors.filter((e) => e.where === 'navigate()').length, 4);
            await window.__lyn.navigate('mailto:a@b.c');
            assert.strictEqual(b.fullLoads[b.fullLoads.length - 1], 'mailto:a@b.c', 'a link a page may have is gone to');
            JS, $pages);
        $this->runNode($node, $script, 'navigation');
    }

    /** A Node script that renders $html into src/Testing/js/fake-dom.js and runs $body (with await) on it. */
    private function runScenario(string $node, string $dir, string $name, string $html, string $body): void
    {
        $fakeDom = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js');
        $fakeBrowser = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-browser.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $components = json_encode("{$dir}/components.js");
        $script = <<<JS
            const assert = require('assert');
            const { install, settle, parseHtml, FakeElement } = require({$fakeDom});
            const { serialize } = require({$fakeBrowser});
            const { body, \$, \$\$, errors } = install({$this->js($html)});
            const RUNTIME = {$runtime};
            const COMPONENTS = {$components};
            console.error = () => {};
            (async () => {
            {$body}
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
        $this->runNode($node, $script, $name);
    }

    /** A Node script showing $pages['/'] in src/Testing/js/fake-browser.js, then running $body (with await) on it. */
    private function scenario(string $body, array $pages): string
    {
        $dir = $this->tempDir();
        file_put_contents("{$dir}/pages.json", json_encode($pages));
        $browser = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-browser.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $pagesJson = json_encode("{$dir}/pages.json");
        return <<<JS
            const assert = require('assert');
            const { installBrowser, settle } = require({$browser});
            const pages = JSON.parse(require('fs').readFileSync({$pagesJson}, 'utf8'));
            const b = installBrowser(pages, '/');
            console.error = () => {};
            b.start({$runtime});
            const link = (text) => b.\$\$('a[href]').find((a) => a.textContent === text);
            (async () => {
            {$body}
            })().then(() => console.log('ok'), (e) => { console.log(e && e.stack || String(e)); process.exit(1); });
            JS;
    }

    private function runNode(string $node, string $script, string $what): void
    {
        $file = $this->tempDir() . '/scenario.js';
        file_put_contents($file, $script);
        exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
        Assert::same(0, $rc, "the {$what} scenario failed:\n" . implode("\n", $out));
        Assert::same(['ok'], $out, "the {$what} scenario ran to the end");
    }

    private function js(string $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, string> $files */
    private function project(array $files): Project
    {
        $dir = $this->tempDir();
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname("{$dir}/{$path}"))) {
                mkdir(dirname("{$dir}/{$path}"), 0777, true);
            }
            file_put_contents("{$dir}/{$path}", $contents);
        }
        return new Project(["{$dir}/ui" => 'F3\\Ui'], "{$dir}/cache", $dir, null, null, 'spa');
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_f3_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $this->dirs[] = $dir;
        return (string) realpath($dir);
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

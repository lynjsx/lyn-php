<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Runtime\ComponentRegistry;

/**
 * Conditions of a component's ifs that read no state (`if (!$admin) return ...`): the server decides them, the page
 * carries the answer, and a value only the other branch reads isn't on the page. Every component here is rendered for
 * a guest and an admin, and the guest's whole page is searched for what only an admin gets.
 */
final class ServerDecidesTest
{
    private const SOURCE = <<<'PHP'
<?php
use Lyn\Page;

function SdGuard(bool $admin): mixed
{
    $open = state(false);
    $name = 'Ann';
    if (!$admin) {
        return <p class="denied" onClick={() => $open = !$open}>{$name} may not {$open ? 'look' : 'enter'}</p>;
    }
    $secret = 'TOPSECRET';
    if ($open) {
        return <p class="secret" onClick={() => $open = false}>{$secret}</p>;
    }
    return <button onClick={() => $open = true}>open</button>;
}

function SdValue(bool $admin): mixed
{
    $n = state(0);
    $secret = 'TOPSECRET';
    $label = 'guest';
    if ($admin): // who is asking?
        $label = $secret;
    endif;
    if ($n > 1) $label = 'many';
    return <p onClick={() => $n++}>{$label} {$n}</p>;
}

function SdAnd(bool $admin): mixed
{
    $open = state(false);
    $secret = 'TOPSECRET';
    if ($open && $admin) {
        return <p onClick={() => $open = false}>{$secret}</p>;
    }
    return <button onClick={() => $open = !$open}>{$open ? 'nothing here' : 'open'}</button>;
}

function SdOperand(bool $admin): mixed
{
    $try = state('');
    $secret = 'TOPSECRET';
    $word = 'locked';
    if (($admin && ($try === $secret))) { $word = 'unlocked'; }
    return <p onClick={() => $try = 'TOP' . 'SECRET'}>{$word}</p>;
}

function SdOr(bool $admin): mixed
{
    $n = state(0);
    $secret = 'TOPSECRET';
    if (!$admin || $n > 0) {
        return <p onClick={() => $n = 0}>closed {$n}</p>;
    }
    return <p onClick={() => $n++}>{$secret}</p>;
}

function SdInner(bool $admin): mixed
{
    $open = state(false);
    $secret = 'TOPSECRET';
    $rows = [];
    if ($open) {
        if ($rows !== [] && $rows[0]['ok']) return <i>rows</i>;
        if ($admin) return <p onClick={() => $open = false}>{$secret}</p>;
        return <p onClick={() => $open = false}>for guests</p>;
    }
    return <button onClick={() => $open = true}>open</button>;
}

function SdFields(bool $admin): mixed
{
    $n = state(0);
    $user = ['name' => 'Ann', 'ssn' => 'TOPSECRET'];
    $line = $user['name'] . ' ' . $n;
    if ($admin) { $line = $user['ssn'] . ' ' . $n; }
    return <p onClick={() => $n++}>{$line}</p>;
}

function SdMarkup(bool $admin): mixed
{
    $n = state(0);
    $user = ['name' => 'Ann', 'ssn' => 'TOPSECRET'];
    if (!$admin) {
        return <p onClick={() => $n++}>{$user['name'] . ' ' . $n}</p>;
    }
    return <p onClick={() => $n++}>{$user['ssn'] . ' ' . $n}</p>;
}

function SdHandler(bool $admin): mixed
{
    $said = state('');
    $n = state(0);
    $secret = 'TOPSECRET';
    if ($admin) { $word = $secret . $n; } else { $word = 'guest' . $n; }
    return <p onClick={() => { $n++; $said = $word; }}>{$said}</p>;
}

function SdPage(bool $admin): mixed
{
    $n = state(0);
    $secret = 'TOPSECRET';
    $next = '/TOPSECRET';
    if (!$admin) {
        return <p onClick={() => $n++}>denied {$n}</p>;
    }
    Page::title($secret . ' ' . $n);
    if ($n > 5) { Page::redirect($next); }
    return <p onClick={() => $n++}>{$secret} {$n}</p>;
}

function SdTitle(bool $admin): mixed
{
    $n = state(0);
    if ($n > 1) {
        return <p onClick={() => $n = 0}>high</p>;
    }
    Page::title($n > 0 ? 'one' : 'none');
    return <p onClick={() => $n++}>low</p>;
}

function SdLocal(bool $admin): mixed
{
    $n = state(0);
    $secret = 'TOPSECRET';
    $open = $n > 0;
    $show = ($open && $admin);
    $same = $show;
    if ($same) return <p onClick={() => $n++}>{$secret} {$n}</p>;
    return <p onClick={() => $n++}>closed {$n}</p>;
}

function SdNot(bool $admin): mixed
{
    $n = state(0);
    $secret = 'TOPSECRET';
    $hide = !$admin || $n === 0;
    if (!$hide) return <p onClick={() => $n++}>{$secret} {$n}</p>;
    if (!(!$admin || $n > 0)) return <p onClick={() => $n++}>{$secret}!</p>;
    return <p onClick={() => $n++}>closed {$n}</p>;
}

function SdTernary(bool $admin): mixed
{
    $n = state(0);
    $secret = 'TOPSECRET';
    $word = $admin && $n > 0 ? $secret : 'no' . $n;
    return $n > 1 ? ($admin ? <p>{$secret}</p> : <p onClick={() => $n++}>nothing</p>) : <p onClick={() => $n++}>{$word}</p>;
}

function sdAdmin(bool $admin): bool
{
    return $admin && getenv('HOME') !== null;
}

function SdFunction(bool $admin): mixed
{
    $n = state(0);
    if (!sdAdmin($admin)) return <p onClick={() => $n++}>denied {$n}</p>;
    $secret = 'TOPSECRET';
    if ($n > 0) return <p onClick={() => $n++}>{$secret} {$n}</p>;
    return <button onClick={() => $n++}>open</button>;
}
PHP;

    /** What a click, and then another, shows: [for a guest, for an admin], each from the first render on */
    private const PAGES = [
        'SdGuard' => [['Ann may not enter', 'Ann may not look', 'Ann may not enter'], ['open', 'TOPSECRET', 'open']],
        'SdValue' => [['guest 0', 'guest 1', 'many 2'], ['TOPSECRET 0', 'TOPSECRET 1', 'many 2']],
        'SdAnd' => [['open', 'nothing here', 'open'], ['open', 'TOPSECRET', 'open']],
        'SdOperand' => [['locked', 'locked', 'locked'], ['locked', 'unlocked', 'unlocked']],
        'SdOr' => [['closed 0', 'closed 0', 'closed 0'], ['TOPSECRET', 'closed 1', 'TOPSECRET']],
        'SdInner' => [['open', 'for guests', 'open'], ['open', 'TOPSECRET', 'open']],
        'SdFields' => [['Ann 0', 'Ann 1', 'Ann 2'], ['TOPSECRET 0', 'TOPSECRET 1', 'TOPSECRET 2']],
        'SdMarkup' => [['Ann 0', 'Ann 1', 'Ann 2'], ['TOPSECRET 0', 'TOPSECRET 1', 'TOPSECRET 2']],
        'SdHandler' => [['', 'guest1', 'guest2'], ['', 'TOPSECRET1', 'TOPSECRET2']],
        'SdPage' => [['denied 0', 'denied 1', 'denied 2'], ['TOPSECRET 0', 'TOPSECRET 1', 'TOPSECRET 2']],
        'SdTitle' => [['low', 'low', 'high'], ['low', 'low', 'high']],
        'SdLocal' => [['closed 0', 'closed 1', 'closed 2'], ['closed 0', 'TOPSECRET 1', 'TOPSECRET 2']],
        'SdNot' => [['closed 0', 'closed 1', 'closed 2'], ['TOPSECRET!', 'TOPSECRET 1', 'TOPSECRET 2']],
        'SdTernary' => [['no0', 'no1', 'nothing'], ['no0', 'TOPSECRET', 'TOPSECRET']],
        'SdFunction' => [['denied 0', 'denied 1', 'denied 2'], ['open', 'TOPSECRET 1', 'TOPSECRET 2']],
    ];

    /** The document's title after each click (the first one is in the server's <head>) */
    private const TITLES = [
        'SdPage' => [['', ''], ['TOPSECRET 1', 'TOPSECRET 2']],
        'SdTitle' => [['one', ''], ['one', '']],
    ];

    public function run(): void
    {
        $this->testPages();
        $this->testCompiled();
        $this->testFlags();
        $this->testLocalsAfterAReturn();
    }

    private function testPages(): void
    {
        ComponentRegistry::reset();
        $compiled = Lyn::compileSource(self::SOURCE);
        $dir = sys_get_temp_dir() . '/lyn_sd_' . bin2hex(random_bytes(4));
        mkdir($dir);
        set_error_handler(static function (int $no, string $message): never {
            throw new \ErrorException($message, 0, $no);
        }, E_ALL & ~E_DEPRECATED);
        try {
            $phpFile = "{$dir}/components.php";
            file_put_contents($phpFile, $compiled->phpCode);
            file_put_contents("{$dir}/components.js", \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
            require $phpFile;

            $pages = [];
            foreach (self::PAGES as $name => [$guest, $admin]) {
                foreach ([$guest, $admin] as $who => $texts) {
                    $html = (string) ComponentRegistry::render($name, ['admin' => $who === 1]);
                    if ($who === 0) {
                        Assert::notContains('TOPSECRET', $html, "{$name}: a guest's page doesn't have it");
                        Assert::notContains('"admin"', $html, "{$name}: nor what the server decided from");
                    }
                    Assert::contains($texts[0] === '' ? '<p' : $texts[0], strip_tags($html) . $html, "{$name}: the first render");
                    $pages[] = ['name' => $name . ($who === 1 ? ' (admin)' : ' (guest)'), 'html' => $html, 'texts' => $texts, 'titles' => self::TITLES[$name][$who] ?? null];
                }
            }
            $this->click($dir, $pages);
        } finally {
            restore_error_handler();
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    /** @param list<array{name: string, html: string, texts: list<string>, titles: list<string>|null}> $pages */
    private function click(string $dir, array $pages): void
    {
        $node = Os::node();
        if ($node === '') {
            echo "  (ServerDecidesTest: browser scenarios skipped, node not found)\n";
            return;
        }
        $fakeDom = json_encode(dirname(__DIR__) . '/src/Testing/js/fake-dom.js');
        $runtime = json_encode(\Lyn\Runtime\BrowserRuntime::path());
        $componentsJs = json_encode("{$dir}/components.js");
        foreach ($pages as $i => $page) {
            $json = json_encode($page, JSON_UNESCAPED_UNICODE);
            file_put_contents("{$dir}/{$i}.js", <<<JS
                const assert = require('assert');
                const { install, settle } = require({$fakeDom});
                const page = {$json};
                const { \$, errors } = install(page.html);
                document.title = '';
                require({$runtime});
                require({$componentsJs});
                (async () => {
                  const shown = [], titles = [];
                  for (let k = 0; k < 3; k++) {
                    await settle();
                    const el = \$('p') || \$('button');
                    shown.push(el.textContent);
                    titles.push(document.title);
                    el.click();
                  }
                  assert.deepStrictEqual(shown, page.texts);
                  if (page.titles) assert.deepStrictEqual(titles.slice(1), page.titles);
                  assert.strictEqual(errors.length, 0);
                })().then(() => console.log('ok'), (e) => { console.log(page.name + ': ' + (e && e.stack || e)); process.exit(1); });
                JS);
            $out = [];
            exec(escapeshellarg($node) . ' ' . escapeshellarg("{$dir}/{$i}.js") . ' 2>&1', $out, $code);
            Assert::same('ok', implode("\n", $out), $page['name']);
        }
    }

    private function testCompiled(): void
    {
        $php = static fn (string $src): string => Lyn::compileSource("<?php\n" . $src)->phpCode;
        $js = static fn (string $src): string => Lyn::compileSource("<?php\n" . $src)->jsCode;

        // The if records the decision; what is captured asks for it
        $src = 'function A(bool $big, string $x) { $n = state(0); if ($big /* so */) { $v = $x . $n; } else { $v = $n; } return <p onClick={() => $n++}>{$v}</p>; }';
        Assert::contains('if ($__pe->decide(1, ($big)) /* so */)', $php($src));
        Assert::contains("['if:1' => (\$__pe->decisions[1] ?? \$__pe->decide(1, @(\$big)))], [], [(\$__pe->decisions[1] ?? \$__pe->decide(1, @(\$big))) ? [['x' => \$x]] : null]", $php($src));
        Assert::contains('(p["if:1"] ? ', $js($src));
        Assert::notContains('p.big', $js($src));

        Assert::contains("if (\$__pe->decide(1, (\$big)) // so\n)", $php(str_replace('/* so */', "// so\n", $src)), 'a comment after it');

        // Only where the browser needs it: these are plain PHP
        Assert::notContains('decide', $php('function B(bool $big) { $n = state(0); if ($big) { return <b>{$n}</b>; } return <i>{$n}</i>; }'));
        Assert::notContains('decide', $php('function C(bool $big) { if ($big) { $a = 1; } else { $a = 2; } return <i>{$a}</i>; }'));

        // Operators that bind looser than && and || (and don't do the same): the condition is the browser's, and the
        // server only answers the && in it
        foreach (['$n xor $big' => 'p.big', '$big && $n ?: $big' => 'p.big', '$n ?? $big && $big' => 's.n ?? p["if:'] as $cond => $code) {
            Assert::contains($code, $js(str_replace('COND', $cond, 'function D(bool $big) { $n = state(0); if (COND) { $v = 1; } else { $v = 2; } return <i onClick={() => $n++}>{$v}</i>; }')), $cond);
        }
        Assert::contains('((p["if:1"] && __pe.php.bool(s.n)) ? 1 : 2)', $js('function E(bool $big) { $n = state(0); if ($big && $n) { $v = 1; } else { $v = 2; } return <i onClick={() => $n++}>{$v}</i>; }'));

        Assert::contains('((__pe.php.bool(s.n) && p["if:1"]) ? 1 : 2)', $js('function E(bool $big) { $n = state(0); if ($n and $big) { $v = 1; } else { $v = 2; } return <i onClick={() => $n++}>{$v}</i>; }'));

        // A condition that asks the same as one further out isn't asked again
        Assert::notContains('never', $js('function G(bool $big) { $n = state(0); $v = 0; if ($big) { if (!$big) { $v = "never"; } else { $v = $n; } } return <i onClick={() => $n++}>{$v}</i>; }'));

        // A local with one value is seen through; one that gets its value in branches keeps its own code
        $f = static fn (string $body): string => "function F(bool \$big) { \$n = state(0); {$body} if (\$s) { \$v = 1; } else { \$v = 2; } return <i onClick={() => \$n++}>{\$v}</i>; }";
        Assert::notContains('p.big', $js($f('$s = $big && $n;')));
        Assert::contains('p["if:', $js($f('$s = false; if ($big) { $s = $n > 0; }')));
        Assert::throws(fn () => $js($f('$s = $s && $n && $big;')), 'is defined in terms of itself');
        Assert::contains('? 1 : 2)', $js($f('$s = $n ?: $big;')), 'an elvis is not a ?:');

        // In markup the browser renders, the props are its own: it decides
        $src = 'function Row(bool $big) { $o = state(0); if ($big) { $v = "B" . $o; } else { $v = "S" . $o; } return <i onClick={() => $o++}>{$v}</i>; } function L() { $n = state([1, 2]); return <div onClick={() => $n = []}>{array_map(fn($x) => <Row big={$x > 1} />, $n)}</div>; }';
        Assert::contains('__pe.php.bool(p.big)', $js($src));
    }

    /** `$show` set in several steps: whether it can be true for this visitor decides what the page carries. */
    private function testFlags(): void
    {
        $leak = '$v = "no"; if ($show) { $v = $secret; }';
        $forms = [
            '$show = false; if ($admin) { $show = $n > 0; } ' . $leak,
            'if ($admin) { $show = $n > 0; } else { $show = false; } ' . $leak,
            '$show = $n > 0; if (!$admin) $show = false; ' . $leak,
            '$show = $admin ? $n > 0 : false; $v = $show ? $secret : "no";',
            '$show = $n > 0; if (!$admin) { $show = false; } $also = $show; if ($also && $n < 9) { $v = $secret; } else { $v = "no"; }',
            '$hide = false; if (!$admin) $hide = true; elseif ($n === 0) $hide = true; $v = "no"; if (!$hide) { $v = $secret; }',
            '$show = $admin ? $n > 0 : false; $v = "no"; if ($show !== false) { $v = $secret; }',
            '$show = $admin && $n > 0; $v = "no"; if ($show === true) { $v = $secret; }',
            '$show = $admin; if ($n === 0) $show = false; $v = "no"; if ((bool) $show) { $v = $secret; }',
            '$v = "no"; if (($n > 0 && $admin) || ($n > 1 && $admin)) { $v = $secret; }',
            '$v = "no"; if ($n > 0 and $admin) { $v = $secret; }',
            '$show = $n > 0; if (!$admin) { $show = false; } if (!$show) { return <p onClick={() => $n++}>no</p>; } return <p onClick={() => $n++}>{$secret}</p>;',
        ];
        // The same question twice: past `$n > 0 && !$admin`, `$n > 0` is for admins only
        $denied = '{ return <p onClick={() => $n++}>denied</p>; }';
        $twice = [
            '$v = "no"; if ($n > 0 && !$admin) ' . $denied . ' if ($n > 0) { return <p onClick={() => $n++}>{$secret}</p>; }',
            '$v = "no"; if ($n > 0 && !$admin) { $v = "denied"; } elseif ($n > 0) { $v = $secret; }',
            '$v = "no"; if ($n > 0) { if (!$admin) ' . $denied . ' } if ($n > 0) { $v = $secret; }',
            '$open = $n > 0; $v = "no"; if ($open && !$admin) { $v = "denied"; } elseif ($n > 0) { $v = $secret; }',
            '$v = "no"; if ($n === 0) { $v = "no"; } elseif (!$admin) { $v = "denied"; } else { $v = $secret; }',
            '$v = "no"; if ($n !== 0 && !$admin) { $v = "denied"; } elseif (!($n === 0)) { $v = $secret; }',
            '$l = str_repeat("x", $n); $v = "no"; if (strlen($l) > 0 && !$admin) { $v = "denied"; } elseif (strlen($l) > 0) { $v = $secret; }',
        ];
        $dir = sys_get_temp_dir() . '/lyn_sf_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $src = "<?php\n";
            foreach ([...$forms, ...$twice] as $i => $body) {
                $src .= "function Sf{$i}(bool \$admin) { \$n = state(0); \$secret = strrev('TERCESPOT'); {$body} return <p onClick={() => \$n++}>{\$v}</p>; }\n";
            }
            // A condition isn't asked before the one that guards it, also when the browser needs both answers
            $src .= 'function SfOrder(?\\ArrayObject $user) { $n = state(0); $show = $n > 0; if ($user === null) { $show = false; } elseif ($user->count() > 5) { $show = true; }'
                . ' if ($n > 8) { return <p onClick={() => $n++}>{$show ? "a" : "b"}</p>; } return <p onClick={() => $n++}>{$show ? "yes" : "no"}</p>; }';
            // What these guard can be shown: the conditions are different ones, or a handler changes the state in between
            $src .= 'function SfOther(bool $admin) { $n = state(0); $m = state(0); $v = "no"; if ($n > 0 && !$admin) { $v = "denied"; } elseif ($m > 0) { $v = strrev("TERCESPOT"); } return <p onClick={() => $m++}>{$v}</p>; }'
                . ' function SfLater() { $n = state(0); $seen = state(""); if (!($n > 0)) { $v = "x"; } else { $v = strrev("TERCESPOT"); } if (!($n > 0)) { return <p onClick={() => { $n = 1; $seen = $v; }}>no</p>; } return <p onClick={() => $n++}>{$seen}</p>; }';
            $compiled = Lyn::compileSource($src);
            file_put_contents("{$dir}/components.php", $compiled->phpCode);
            file_put_contents("{$dir}/components.js", \Lyn\Runtime\BrowserRuntime::withComponents(\Lyn\Compiler\JsMinifier::minify($compiled->jsCode)));
            require "{$dir}/components.php";
            $pages = [];
            foreach ([...$forms, ...$twice] as $i => $body) {
                $guest = (string) ComponentRegistry::render("Sf{$i}", ['admin' => false]);
                Assert::notContains('TOPSECRET', $guest, "a guest's page: {$body}");
                $admin = (string) ComponentRegistry::render("Sf{$i}", ['admin' => true]);
                $pages[] = ['name' => "{$body} (guest)", 'html' => $guest, 'texts' => $i < count($forms) ? ['no', 'no', 'no'] : ['no', 'denied', 'denied'], 'titles' => null];
                $pages[] = ['name' => "{$body} (admin)", 'html' => $admin, 'texts' => ['no', 'TOPSECRET', 'TOPSECRET'], 'titles' => null];
            }
            $pages[] = ['name' => 'another condition', 'html' => (string) ComponentRegistry::render('SfOther', ['admin' => false]), 'texts' => ['no', 'TOPSECRET', 'TOPSECRET'], 'titles' => null];
            $pages[] = ['name' => 'a handler', 'html' => (string) ComponentRegistry::render('SfLater', []), 'texts' => ['no', 'TOPSECRET', 'TOPSECRET'], 'titles' => null];
            $pages[] = ['name' => 'no user', 'html' => (string) ComponentRegistry::render('SfOrder', ['user' => null]), 'texts' => ['no', 'no', 'no'], 'titles' => null];
            $pages[] = ['name' => 'a user', 'html' => (string) ComponentRegistry::render('SfOrder', ['user' => new \ArrayObject([1])]), 'texts' => ['no', 'yes', 'yes'], 'titles' => null];
            $this->click($dir, $pages);
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    /** A local computed after a return is there when the server, not the browser, chose that return. */
    private function testLocalsAfterAReturn(): void
    {
        $compile = static fn (string $body): \Closure => static fn () => Lyn::compileSource("<?php\nfunction A(bool \$admin, array \$rows) { \$n = state(0);\n{$body}\n}");
        $compile('if (!$admin) return null; $s = count($rows); if ($n) return <b>{$s}</b>; return <i onClick={() => $n++}>{$n}</i>;')();
        Assert::throws($compile('if ($n > 1) return null; $s = count($rows); if ($n) return <b>{$s}</b>; return <i onClick={() => $n++}>{$n}</i>;'), '$s is computed after this return');
        Assert::throws($compile('if ($n > 1) return null; $s = count($rows); if ($s) return <b>{$n}</b>; return <i onClick={() => $n++}>{$n}</i>;'), '$s is computed after this return', 'read by a condition');
        Assert::throws($compile('$s = 1; if ($n > 1) return <u>{$s}</u>; $s = 2; return <i onClick={() => $n++}>{$s}</i>;'), '$s is computed after this return', 'or gets another value there');
    }
}

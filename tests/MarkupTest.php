<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\Html;
use Lyn\Runtime\Loader;
use Lyn\Runtime\RawHtml;

/**
 * Markup rendered on the server. The compiler writes static markup out as HTML and joins it with the values
 * known only at runtime into one string, rather than calling Html::element() for each element: the HTML has to
 * be what Html::element() would give.
 */
final class MarkupTest
{
    public function run(): void
    {
        $this->testHelpers();
        $this->testCompiledForm();
        $this->testRendering();
    }

    private function testHelpers(): void
    {
        Assert::same(' a="x&amp;y"', Html::attribute('a', 'x&y'));
        Assert::same('', Html::attribute('a', null) . Html::attribute('a', false));
        Assert::same(' a', Html::attribute('a', true));
        Assert::same(' for="i" class="b c"', Html::attribute('htmlFor', 'i') . Html::attribute('className', ['b', 'x' => false, 'c' => 1]));
        Assert::same(' hidden', Html::attribute('hidden', 'yes'));
        Assert::same(' hidden="0"', Html::attribute('hidden', '0'), 'a falsy value of a boolean attribute is written out');

        // What code compiled by earlier versions calls
        Assert::same('<br class="x">', (string) Html::element('br', ['key' => 1, 'className' => 'x'], 'ignored'));
        Assert::same('a&amp;<i>b</i>', (string) Html::fragment('a&', new RawHtml('<i>b</i>'), null));
        // Compiled markup passes the tag names written in its source; anything else as a tag name would be markup
        Assert::same('<my-el_2 a="1"></my-el_2>', (string) Html::element('my-el_2', ['a' => 1]));
        $object = new class () implements \Stringable {
            public function __toString(): string
            {
                return "\nb";
            }
        };
        // Browsers leave out the first line break of a textarea, whatever kind of value it is from
        foreach ([[null, ''], [false, ''], ['', ''], [true, '1'], [0, '0'], [1.5, '1.5'], ["a\n", "a\n"], ["\na", "\n\na"], ["\r\n<", "\n\r\n&lt;"], ["\ra", "\n\ra"], [$object, "\n\nb"], [new RawHtml("\n&lt;"), "\n\n&lt;"]] as [$value, $text]) {
            Assert::same("<textarea>{$text}</textarea>", (string) Html::element('textarea', ['value' => $value], 'child'), json_encode($text));
        }
        foreach (['img src=x onerror=alert(1)', 'p><script>alert(1)</script', '', '1p', "p\n", '#node', 'svg:script'] as $tag) {
            Assert::throws(static fn () => Html::element($tag, [], 'x'), 'Not a tag name', 'tag ' . json_encode($tag));
        }

        $stringable = new class () {
            public function __toString(): string
            {
                return '<s>';
            }
        };
        $values = ['a<b', 7, 1.5, null, true, false, new RawHtml('<i>'), [1, [null, '&']], $stringable, new \stdClass()];
        foreach ($values as $i => $value) {
            Assert::same(Html::renderChildren([$value]), Html::child($value), "value {$i}");
        }
    }

    private function testCompiledForm(): void
    {
        $php = Lyn::compileSource(<<<'PHP'
            <?php
            function Card(string $title, array $tags): mixed
            {
                return <article class="card">
                    <h2>{$title}</h2>
                    <p>Tags & more: <b>{count($tags)}</b></p>
                    <hr />
                </article>;
            }
            PHP)->phpCode;
        Assert::contains(
            "return new \\Lyn\\Runtime\\RawHtml('<article class=\"card\"><h2>' . \\Lyn\\Runtime\\Html::child((\$title)) . '</h2><p>Tags &amp; more: <b>' . \\Lyn\\Runtime\\Html::child((count(\$tags))) . '</b></p><hr></article>');",
            $php,
            'nested markup is one string: static parts written out and escaped, values between them',
        );
        Assert::notContains('Html::element', $php);

        $php = Lyn::compileSource("<?php\nfunction Still(): mixed { return <p>a <i>b</i></p>; }")->phpCode;
        Assert::contains("return new \\Lyn\\Runtime\\RawHtml('<p>a <i>b</i></p>');", $php, 'markup without values is a literal');
    }

    /**
     * Attributes (static, computed, arrays, boolean, renamed, key), void tags, text and values of each kind,
     * fragments, component children (a lone text stays a string), and the elements Html::element() still renders:
     * value on textarea and select, html, style.
     */
    private function testRendering(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_markup_' . bin2hex(random_bytes(4));
        mkdir("{$dir}/ui", 0777, true);
        $dir = (string) realpath($dir);
        file_put_contents("{$dir}/ui/Markup.lyn", <<<'PHP'
            <?php
            namespace Mk\Ui;

            function Shout(string $children): mixed
            {
                return <b>{strtoupper($children)}</b>;
            }

            function Box(mixed $children = null): mixed
            {
                return <section>{$children}</section>;
            }

            function Markup(array $rows, string $css, ?string $none = null): mixed
            {
                $on = true;
                $off = false;
                return <div id="m" class={['a' => true, 'b' => false, 'c']} style={['color' => 'red', 'margin' => null]} data-x="<&'&quot;>" hidden={$off}>
                    <input type="checkbox" checked disabled={$on} readonly="" required="0" value={$none} />
                    <br />
                    <label htmlFor="i" className="l">Tom &amp; "Jerry" &lt;3</label>
                    <textarea value={"a < b"}>ignored</textarea>
                    <select value="2"><option value="1">One</option><option value="2">Two</option></select>
                    <p html={'<i>raw</i>'}></p>
                    <style>{$css}</style>
                    <ul>{array_map(fn($r) => <li key={$r['id']} data-id={$r['id']}>{$r['n']}</li>, $rows)}</ul>
                    <>frag {1} {2.5} {true} {null} {false} {[1, [2, 'x<']]}</>
                    <Shout>hey</Shout>
                    <Box><i>one</i></Box>
                    <Box>two <i>parts</i></Box>
                    <Box>{'<raw?>'}</Box>
                    <Box />
                    <p title={'b'} className="z">last</p>
                </div>;
            }
            PHP);
        try {
            $html = (string) (new Project(["{$dir}/ui" => 'Mk\Ui'], "{$dir}/cache", $dir))->render('Mk\Ui\Markup', [
                'rows' => [['id' => 1, 'n' => 'one & <two>'], ['id' => 2, 'n' => 2]],
                'css' => 'a > b { color: red }',
            ]);
            // As Html::element() renders it (checked against it when the compiler stopped calling it)
            Assert::same(
                '<div id="m" class="a c" style="color:red" data-x="&lt;&amp;&#039;&quot;&gt;">'
                . '<input type="checkbox" checked disabled readonly="" required="0"><br>'
                . '<label for="i" class="l">Tom &amp; &quot;Jerry&quot; &lt;3</label>'
                . '<textarea>a &lt; b</textarea>'
                . '<select><option value="1">One</option><option value="2" selected>Two</option></select>'
                . '<p data-pe-html><i>raw</i></p>'
                . '<style>a > b { color: red }</style>'
                . '<ul><li data-id="1">one &amp; &lt;two&gt;</li><li data-id="2">2</li></ul>'
                . 'frag 1 2.5    12x&lt;'
                . '<b>HEY</b>'
                . '<section><i>one</i></section><section>two <i>parts</i></section><section>&lt;raw?&gt;</section><section></section>'
                . '<p title="b" class="z">last</p></div>',
                $html,
            );
        } finally {
            Loader::use(null);
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($dir);
        }
    }
}

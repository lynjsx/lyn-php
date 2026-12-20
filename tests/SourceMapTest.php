<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\SourceMap;
use Lyn\Integration\Islands;
use Lyn\Project;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Loader;
use Lyn\Runtime\PageRenderer;

/**
 * Components' browser code for debugging (ComponentRegistry::debug(), on under lyn serve): readable, a script
 * for each component named after its .lyn file, with a source map to the .lyn lines, and `debugger;` kept.
 */
final class SourceMapTest
{
    private const BASE64 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

    public function run(): void
    {
        $this->testMarks();
        $this->testMappings();
        $this->testPages();
    }

    private function testMarks(): void
    {
        $js = "a();\n  " . SourceMap::debugger() . "\n" . SourceMap::mark(3, 'x.lyn') . "b();";
        Assert::same("a();\nb();", SourceMap::strip($js), 'without marks and without debugger; statements');
        $debug = SourceMap::debugCode($js, 'lyn:///x.js', static fn (string $path): array => ['lyn:///' . $path, "abc\n"]);
        Assert::true(str_starts_with($debug, "a();\n  debugger;\nb();\n//# sourceURL=lyn:///x.js\n//# sourceMappingURL=data:application/json;charset=utf-8;base64,"), $debug);
        $map = self::map($debug);
        Assert::same(['lyn:///x.lyn'], $map['sources']);
        Assert::same(["abc\n"], $map['sourcesContent'], 'the .lyn source goes with the map');
        Assert::same('lyn:///x.js', $map['file']);
        Assert::same(';;AAAG', $map['mappings']);
        Assert::same('', SourceMap::strip(''));

        // Files on disk as file:// URLs; a path that isn't absolute has none
        Assert::same('file:///app/my%20ui/P%C3%A9.lyn', SourceMap::fileUrl('/app/my ui/Pé.lyn'));
        Assert::same('file:///C:/app/ui/Page.lyn', SourceMap::fileUrl('C:\\app\\ui\\Page.lyn'));
        Assert::same('file:///x%23y%3F.lyn', SourceMap::fileUrl('/x#y?.lyn'));
        Assert::same(null, SourceMap::fileUrl('<source>'));
        Assert::same(null, SourceMap::fileUrl('ui/Page.lyn'));

        // Code compiled without a file
        $php = \Lyn\Lyn::compileSource("<?php\nfunction NoFile(): mixed { \$on = state(false); return <b onClick={() => \$on = !\$on}>{\$on ? 1 : 0}</b>; }")->phpCode;
        Assert::contains('//# sourceURL=lyn:///component.lyn.NoFile.js', $php);
        $map = self::map(explode("\n__LYN_JS__", $php)[1] ?? '');
        Assert::same(['lyn:///component.lyn'], $map['sources']);
    }

    private function testMappings(): void
    {
        // Two sources, columns after non-ASCII text (counted in UTF-16 units, an emoji is two), lines and
        // columns going back, and numbers past one base64 digit
        $sources = ['a.lyn' => "éé\n" . str_repeat("\n", 40) . '  😀x', 'b.lyn' => 'abc'];
        $offsetX = strlen("éé\n" . str_repeat("\n", 40) . '  😀');
        $js = 'ü' . SourceMap::mark($offsetX, 'a.lyn') . 'x;' . SourceMap::mark(2, 'a.lyn') . 'y;'
            . "\n\n" . str_repeat(' ', 20) . SourceMap::mark(1, 'b.lyn') . 'z;';
        $debug = SourceMap::debugCode($js, 'lyn:///c.js', static fn (string $path): array => ['lyn:///' . $path, $sources[$path]]);
        Assert::true(str_starts_with($debug, "üx;y;\n\n" . str_repeat(' ', 20) . "z;\n"), $debug);
        $map = self::map($debug);
        Assert::same(['lyn:///a.lyn', 'lyn:///b.lyn'], $map['sources']);
        Assert::same([
            [[1, 0, 41, 4], [3, 0, 0, 1]],
            [],
            [[20, 1, 0, 1]],
        ], self::decode($map['mappings']));
    }

    private function testPages(): void
    {
        $dir = sys_get_temp_dir() . '/lyn_sourcemap_' . bin2hex(random_bytes(4));
        mkdir("{$dir}/ui", 0777, true);
        file_put_contents("{$dir}/ui/Counter.lyn", <<<'PHP'
            <?php
            namespace Sm\Ui;

            function Counter(int $start): mixed
            {
                $n = state($start);
                return <div>
                    <p>{$n}</p>
                    <button onClick={() => {
                        $n++;
                        debugger;
                    }}>Add</button>
                    <i onClick={() => $n = twice($n)}>{twice($n)}</i>
                </div>;
            }
            PHP);
        file_put_contents("{$dir}/ui/util.lyn", <<<'PHP'
            <?php
            namespace Sm\Ui;

            function twice(int $n): int
            {
                return $n * 2;
            }
            PHP);
        file_put_contents("{$dir}/ui/Plain.lyn", <<<'PHP'
            <?php
            namespace Sm\Ui;

            function Plain(): mixed
            {
                $on = state(false);
                return <b onClick={() => $on = !$on}>{$on ? 'on' : 'off'}</b>;
            }

            function Still(): mixed
            {
                return <b>still</b>;
            }
            PHP);
        $dir = (string) realpath($dir);
        $project = new Project(["{$dir}/ui" => 'Sm\Ui'], "{$dir}/cache", $dir);
        $islands = new Islands($project, nonce: static fn (): string => 'n1');
        try {
            // Production: one script, minified, without debugger;
            $islands->reset();
            $islands->render('Counter', ['start' => 1]);
            $islands->render('Plain');
            $page = $islands->scripts();
            Assert::same(1, substr_count($page, '<script data-lyn-components'), 'one script for all components');
            Assert::notContains('debugger', $page, 'debugger; is left out of the code pages get');
            Assert::notContains('sourceURL', $page);
            Assert::notContains("\x01", $page, 'no marks');

            ComponentRegistry::debug();
            Assert::true(ComponentRegistry::isDebug());
            $islands->reset();
            Assert::same([], ComponentRegistry::scriptChunks(), 'nothing without interactive components');
            Assert::same('', $islands->scripts());
            $islands->reset();
            $islands->render('Still');
            Assert::same([], ComponentRegistry::scriptChunks(), 'nor with static ones only');

            $islands->reset();
            $islands->render('Counter', ['start' => 1]);
            $islands->render('Plain');
            $page = $islands->scripts();
            preg_match_all('#<script data-lyn-components nonce="n1">\n(.*?)\n</script>#s', $page, $scripts);
            Assert::same(3, count($scripts[1]), 'the runtime part, then a script for each component: ' . $page);
            [$prelude, $counter, $plain] = $scripts[1];
            Assert::true(str_starts_with($prelude, 'window.__lyn && (window.__lyn.rpcUrl = "/_lyn/rpc");'), 'the settings first');
            Assert::contains('window.__lyn.islands = ', $prelude, 'the islands inspector');
            Assert::matches('/__lyn\.extend\(["\']server["\']/', $prelude, 'the runtime modules the components use');
            Assert::notContains('rpcUrl', $counter);
            Assert::contains("      s.n = __pe.php.inc(s.n);\n      debugger;\n", $counter, 'readable, with debugger;');
            Assert::contains('//# sourceURL=lyn:///ui/Counter.lyn.Counter.js', $counter);
            Assert::contains('//# sourceURL=lyn:///ui/Plain.lyn.Plain.js', $plain);

            $map = self::map($counter);
            $sources = $map['sources'];
            sort($sources);
            $counterUrl = SourceMap::fileUrl("{$dir}/ui/Counter.lyn");
            $utilUrl = SourceMap::fileUrl("{$dir}/ui/util.lyn");
            Assert::same([$counterUrl, $utilUrl], $sources, 'the files on disk its code came from, where an editor sets breakpoints');
            // The map carries the functions the code came from; the rest of the file is blanked, lines kept
            $utilSource = (string) file_get_contents("{$dir}/ui/util.lyn");
            $function = substr($utilSource, (int) strpos($utilSource, 'function twice'));
            Assert::same(str_repeat(' ', 5) . "\n" . str_repeat(' ', 16) . "\n\n" . $function, $map['sourcesContent'][array_search($utilUrl, $map['sources'], true)]);
            $lines = explode("\n", $counter);
            $where = [];
            $source = 0;
            $line = 0;
            foreach (self::decode($map['mappings']) as $i => $segments) {
                foreach ($segments as [$col, $source, $line]) {
                    $where[trim(substr($lines[$i], $col))] = [$map['sources'][$source], $line + 1];
                }
            }
            Assert::same([$counterUrl, 10], $where['s.n = __pe.php.inc(s.n);']);
            Assert::same([$counterUrl, 11], $where['debugger;']);
            foreach (['s.n = __pe.php.inc(s.n);', 'debugger;'] as $statement) {
                // A breakpoint there must not stop while the page loads: no code that runs then is on that line
                Assert::true(in_array($statement, array_map('trim', $lines), true), "{$statement} has a line of its own");
            }
            Assert::same([$utilUrl, 6], $where['return ($n * 2);'], 'a function from another file maps to it');
            Assert::same([$counterUrl, 8], $where['s.n),'], 'markup bindings map to their place');
            Assert::same([$counterUrl, 13], $where['__pe.fn["Sm\\\\Ui\\\\twice"](s.n))'], 'a call in markup');

            // A page rendered whole
            $islands->reset();
            $islands->render('Plain');
            $html = PageRenderer::renderDocument('<main></main>');
            Assert::same(2, substr_count($html, '<script data-lyn-components>'), $html);
            Assert::contains('//# sourceURL=lyn:///ui/Plain.lyn.Plain.js', $html);
            Assert::true(preg_match('/__lyn\.extend\(["\']server["\']/', $html) === 0, 'only the modules these components use');
        } finally {
            ComponentRegistry::debug(false);
            Loader::use(null);
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($dir);
        }
    }

    /** @return array<string, mixed> the source map inline in $js */
    private static function map(string $js): array
    {
        Assert::true(preg_match('#//\# sourceMappingURL=data:application/json;charset=utf-8;base64,(\S+)$#', $js, $m) === 1, 'an inline source map: ' . $js);
        return json_decode((string) base64_decode($m[1]), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<list<array{0: int, 1: int, 2: int, 3: int}>> each line's segments, with absolute values */
    private static function decode(string $mappings): array
    {
        $lines = [];
        $state = [0, 0, 0];
        foreach (explode(';', $mappings) as $text) {
            $col = 0;
            $segments = [];
            foreach ($text === '' ? [] : explode(',', $text) as $segment) {
                $values = [];
                $value = 0;
                $shift = 0;
                foreach (str_split($segment) as $char) {
                    $digit = strpos(self::BASE64, $char);
                    $value += ($digit & 31) << $shift;
                    if ($digit & 32) {
                        $shift += 5;
                        continue;
                    }
                    $values[] = $value & 1 ? -($value >> 1) : $value >> 1;
                    $value = 0;
                    $shift = 0;
                }
                $col += $values[0];
                $state = [$state[0] + $values[1], $state[1] + $values[2], $state[2] + $values[3]];
                $segments[] = [$col, ...$state];
            }
            $lines[] = $segments;
        }
        return $lines;
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\Application;
use Lyn\Cli\AppScaffold;
use Lyn\Cli\Scaffold;
use Lyn\Cli\UiScaffold;
use Lyn\Compiler\CompileError;
use Lyn\Compiler\SourceFile;
use Lyn\Db\Db;
use Lyn\Dev\Hmr;
use Lyn\Dev\PortInfo;
use Lyn\Http\App;
use Lyn\Lsp\Analyzer;
use Lyn\Lyn;
use Lyn\Project;
use Lyn\Ui\RemoteRegistry;
use Lyn\Ui\UiKit;
use ReflectionMethod;

/** Source files end in .lyn or .lphp: both are read, side by side, and lyn.json says which one the generators write. */
final class SourceExtensionTest
{
    private string $dir;

    private static int $apps = 0;

    public function run(): void
    {
        require_once __DIR__ . '/CliTest.php'; // StderrCapture
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/lyn_ext_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        try {
            $this->testNames();
            $this->testAProjectOfBoth();
            $this->testAComponentInTwoFiles();
            $this->testPageFilesThatDontFit();
            $this->testTheSetting();
            $this->testGenerators();
            $this->testNewApps();
            $this->testInstallingFromARepository();
            $this->testReloading();
            $this->testAFileOnItsOwn();
            $this->testCommandLine();
            $this->testEditor();
        } finally {
            RemoteRegistry::reset();
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    private function testNames(): void
    {
        foreach ([
            'ui/pages/Index.lyn' => 'Index', 'ui/pages/Index.lphp' => 'Index', '/a.lyn/B.lphp' => 'B', 'Two.lyn.lphp' => 'Two.lyn',
            'Kärtchen.lphp' => 'Kärtchen',
        ] as $path => $name) {
            Assert::true(SourceFile::is($path), $path);
            Assert::same($name, SourceFile::name($path), $path);
        }
        foreach (['Card.php', 'Card.lyn.bak', 'Card.lphp~', 'Card.lyn-ui.json', 'Card.LPHP', 'lphp', '.lphp', '.lyn', 'Cardlphp', '', 'x.lyn/'] as $path) {
            Assert::same($path === 'x.lyn/', SourceFile::is($path), $path); // (a trailing slash doesn't count for basename())
        }
    }

    /** @param array<string, string> $files */
    private function project(array $files, string $settings = ''): Project
    {
        $root = $this->dir . '/p' . ++self::$apps;
        $ns = 'Ext' . self::$apps;
        foreach ($files + ['lyn.json' => '{"sources": {"ui": "' . $ns . '\\\\Ui"}' . $settings . '}'] as $path => $code) {
            @mkdir(dirname("{$root}/{$path}"), 0777, true);
            file_put_contents("{$root}/{$path}", str_replace('NS\\', $ns . '\\', $code));
        }
        @mkdir($root . '/ui', 0777, true);
        return Project::fromConfigFile($root . '/lyn.json');
    }

    private static function problems(Project $project): string
    {
        return implode("\n", array_map(static fn (CompileError $e): string => $e->getMessage(), $project->check()));
    }

    private static function page(string $name, string $body, string $use = ''): string
    {
        return "<?php\nnamespace NS\\Ui\\Pages;\n{$use}\nfunction {$name}(): mixed { return {$body}; }\n";
    }

    private function testAProjectOfBoth(): void
    {
        $card = static fn (string $name, string $uses = ''): string => "<?php\nnamespace NS\\Ui\\Components;\n"
            . "function {$name}(string \$text): mixed { \$n = state(0); return <b onClick={() => \$n++}>{$name}: {\$text} {\$n}{$uses}</b>; }\n";
        $project = $this->project([
            'ui/pages/Layout.lphp' => "<?php\nnamespace NS\\Ui\\Pages;\nfunction Layout(mixed \$children): mixed { return <main id=\"own\">{\$children}</main>; }\n",
            'ui/pages/Index.lyn' => self::page('Index', '<New text="from lyn" />', 'use function NS\Ui\Components\New_ as New;'),
            'ui/pages/Blog/Post.lphp' => "<?php\nnamespace NS\\Ui\\Pages\\Blog;\nuse function NS\\Ui\\Components\\Old;\nfunction Post(string \$slug): mixed { return <Old text={\$slug} />; }\n",
            'ui/pages/NotFound.lphp' => self::page('NotFound', '<p>nothing here</p>'),
            'ui/components/New_.lphp' => $card('New_', '<i>x</i>'),
            'ui/components/Old.lyn' => $card('Old'),
            'ui/components/notes.lphp.txt' => 'not a source',
        ]);
        // (New is a word of PHP: the alias is only to have an import across the two)
        file_put_contents($project->basePath() . '/ui/pages/Index.lyn', str_replace([' as New', '<New '], ['', '<New_ '], (string) file_get_contents($project->basePath() . '/ui/pages/Index.lyn')));
        Assert::same([], $project->check(), 'no problems');
        Assert::same(6, count($project->files()));
        $app = new App($project);
        $get = static fn (string $path): string => $app->handle('GET', $path)->body;
        Assert::contains('<main id="own">', $get('/'));
        Assert::contains('New_: from lyn', $get('/'));
        Assert::contains('Old: hello', $get('/blog/post/hello'));
        $missing = $app->handle('GET', '/nothing');
        Assert::same(404, $missing->status);
        Assert::contains('nothing here', $missing->body);
        // A rename changes no address and leaves nothing of the old file
        rename($project->basePath() . '/ui/components/Old.lyn', $project->basePath() . '/ui/components/Old.lphp');
        $again = Project::fromConfigFile($project->basePath() . '/lyn.json');
        Assert::same([], $again->check());
        Assert::contains('Old: hi', (new App($again))->handle('GET', '/blog/post/hi')->body);
        // A frozen cache holds both
        Assert::same([], $again->freeze());
    }

    private function testAComponentInTwoFiles(): void
    {
        $project = $this->project([
            'ui/pages/About.lyn' => self::page('About', '<p>one</p>'),
            'ui/pages/About.lphp' => self::page('About', '<p>two</p>'),
        ]);
        $problems = self::problems($project);
        Assert::contains('is already declared in', $problems);
        Assert::contains('About.lyn', $problems);
        Assert::contains('About.lphp', $problems);
    }

    private function testPageFilesThatDontFit(): void
    {
        $project = $this->project([
            'ui/pages/Layout.lphp' => self::page('Frame', '<p>x</p>'),
            'ui/pages/Contact.lphp' => self::page('Other', '<p>x</p>'),
        ]);
        $problems = self::problems($project);
        Assert::contains('Layout.lphp in the pages folder must declare the component Layout', $problems);
        Assert::contains('Contact.lphp is in the pages folder, so it should declare the page component Contact', $problems);
    }

    private function testTheSetting(): void
    {
        foreach (['' => 'lyn', ', "extension": "lyn"' => 'lyn', ', "extension": "lphp"' => 'lphp', ', "extension": null' => 'lyn'] as $setting => $extension) {
            $project = $this->project([], $setting);
            Assert::same($extension, $project->extension(), $setting);
            Assert::same('.' . $extension, PortInfo::framework($project)['fileExt']);
        }
        Assert::same('.lyn', PortInfo::framework()['fileExt']);
        foreach (['"php"', '".lphp"', '"LPHP"', '7', '["lyn"]', '""', '"../lyn"'] as $wrong) {
            // One wrong key is named once, and its default used
            ob_start();
            $project = $this->project([], ', "extension": ' . $wrong);
            ob_end_clean();
            Assert::same('lyn', $project->extension(), $wrong);
            Assert::contains('"extension" is "lyn" or "lphp"', self::problems($project), $wrong);
        }
    }

    private function testGenerators(): void
    {
        $project = $this->project([], ', "extension": "lphp"');
        $ui = $project->basePath() . '/ui';
        $ns = 'Ext' . self::$apps . '\\Ui';
        Assert::same("{$ui}/components/Badge.lphp", Scaffold::component('components/Badge', $ui, $ns, true, $project->extension()));
        // The component is there already, in a file with the other extension
        Assert::throws(static fn () => Scaffold::component('components/Badge', $ui, $ns, true, 'lyn'), 'Badge.lphp already exists');

        [$dir, $components] = $project->componentsTarget();
        Assert::same("{$ui}/components/DataTable.lphp", UiKit::add('DataTable', $dir, $components, extension: $project->extension()));
        Assert::throws(static fn () => UiKit::add('DataTable', $dir, $components), 'DataTable.lphp');
        Assert::same("{$ui}/components/DataTable.lphp", UiKit::add('DataTable', $dir, $components, overwrite: true), 'replaced in place, not a second file');
        foreach (['Pagination', 'VirtualList'] as $name) {
            UiKit::add($name, $dir, $components, extension: $project->extension());
        }

        $bundle = UiKit::export("{$ui}/components/Badge.lphp", null, [], $project);
        Assert::same('Badge', $bundle['name']);
        unlink("{$ui}/components/Badge.lphp");
        Assert::same("{$ui}/components/Badge.lphp", UiKit::install((string) json_encode($bundle), $dir, $components, project: $project));

        Db::connect('sqlite::memory:');
        try {
            [$pages, $namespace] = $project->pagesTarget();
            $made = UiScaffold::generateCrud('Gadget', $pages, $namespace, UiScaffold::parseFields('name:string'), project: $project);
            Assert::same("{$ui}/pages/Gadgets.lphp", $made['path']);
            Assert::throws(static fn () => UiScaffold::generateCrud('Gadget', $pages, $namespace, UiScaffold::parseFields('name:string')), 'already exists');
            Assert::same([], Project::fromConfigFile($project->basePath() . '/lyn.json')->check());
        } finally {
            Db::disconnect();
        }
        Assert::same([], glob($ui . '/*/*.lyn'), 'nothing with the other extension');
    }

    private function testNewApps(): void
    {
        foreach (AppScaffold::PRESETS as $preset) {
            $root = "{$this->dir}/new-{$preset}";
            $files = AppScaffold::createApp($root, $preset, 'lphp');
            Assert::same([], array_values(array_filter($files, static fn (string $f): bool => str_ends_with($f, '.lyn'))), $preset);
            Assert::true(array_filter($files, static fn (string $f): bool => str_ends_with($f, '.lphp')) !== [], $preset);
            foreach ($files as $file) {
                Assert::true(is_file("{$root}/{$file}"), $file);
            }
            Assert::same('lphp', json_decode((string) file_get_contents("{$root}/lyn.json"), true)['extension']);
            $project = Project::fromConfigFile("{$root}/lyn.json");
            Assert::same('lphp', $project->extension());
            $project->runBootstrap();
            Assert::same([], $project->check(), $preset);
            Db::disconnect();
        }
        AppScaffold::createApp("{$this->dir}/new-usual", 'minimal');
        Assert::same('lyn', json_decode((string) file_get_contents("{$this->dir}/new-usual/lyn.json"), true)['extension']);
        Assert::true(is_file("{$this->dir}/new-usual/ui/pages/Index.lyn"));
        foreach (['php', '.lphp', '', '../x', '1'] as $wrong) {
            Assert::throws(fn () => AppScaffold::createApp("{$this->dir}/new-wrong", 'minimal', $wrong), "Unknown extension '{$wrong}': Lyn's source files end in .lyn or .lphp");
        }
        Assert::true(!is_dir("{$this->dir}/new-wrong"));
    }

    private function testInstallingFromARepository(): void
    {
        $sha = str_repeat('a', 40);
        $source = "<?php\nnamespace Shared;\nfunction Chip(string \$text): mixed { return <i>{\$text}</i>; }\n";
        RemoteRegistry::setFetcher(static fn (string $url): array => ['status' => 200, 'body' => str_contains($url, '/commits/') ? '{"sha":"' . $sha . '"}' : $source]);
        $project = $this->project([], ', "extension": "lphp"');
        [$dir, $ns] = $project->componentsTarget();
        // The project's extension counts, not the repository's
        $done = RemoteRegistry::installPinned('components/Chip.lyn', $dir, $ns, 'someone/components', 'main', project: $project);
        Assert::same($dir . '/Chip.lphp', $done['path']);
        $plain = $this->project([]);
        [$dir, $ns] = $plain->componentsTarget();
        $done = RemoteRegistry::installPinned('components/Chip/component/Chip.lphp', $dir, $ns, 'someone/components', 'main', project: $plain);
        Assert::same($dir . '/Chip.lyn', $done['path']);
        Assert::contains('function Chip(', (string) file_get_contents($done['path']));
        foreach (['components/Chip.php', 'components/../Chip.lphp', 'Chip.lphp.php'] as $wrong) {
            Assert::throws(static fn () => RemoteRegistry::installPinned($wrong, $dir, $ns, 'someone/components', 'main', project: $plain), 'can be installed');
        }
    }

    private function testReloading(): void
    {
        $project = $this->project(['ui/pages/Index.lphp' => self::page('Index', '<p>one</p>'), 'ui/pages/notes.txt' => 'a']);
        $file = $project->basePath() . '/ui/pages/Index.lphp';
        $print = static fn (): string => (new Hmr($project))->fingerprint()['code'];
        $before = $print();
        Assert::same($before, $print());
        file_put_contents($project->basePath() . '/ui/pages/notes.txt', 'b');
        Assert::same($before, $print(), 'not a source');
        file_put_contents($file, str_replace('one', 'two', (string) file_get_contents($file)));
        $changed = $print();
        Assert::true($before !== $changed, 'a save is seen');
        file_put_contents($project->basePath() . '/ui/pages/More.lphp', self::page('More', '<p>x</p>'));
        Assert::true($changed !== $print(), 'a new file is seen');
    }

    private function testAFileOnItsOwn(): void
    {
        file_put_contents("{$this->dir}/Alone.lphp", "<?php\nnamespace ExtAlone;\nfunction Alone(): mixed { return <p>alone</p>; }\n");
        Assert::contains('/Alone.', Lyn::compileFile("{$this->dir}/Alone.lphp", "{$this->dir}/cache"));
        Assert::contains('alone', Lyn::renderPage("{$this->dir}/Alone.lphp", 'ExtAlone\Alone'));
        file_put_contents("{$this->dir}/Wrong.lphp", "<?php\nfunction Wrong(): mixed { return <p>x</b>; }\n");
        Assert::throws(fn () => Lyn::compileFile("{$this->dir}/Wrong.lphp", "{$this->dir}/cache"), 'Wrong.lphp');
        // Two files that differ in their extension have a compiled file each
        $name = new ReflectionMethod(Project::class, 'compiledName');
        Assert::true($name->invoke(null, 'ui/A.lyn', '/x/ui/A.lyn') !== $name->invoke(null, 'ui/A.lphp', '/x/ui/A.lphp'));
        Assert::true(str_starts_with($name->invoke(null, 'ui/A.lphp', '/x/ui/A.lphp'), 'ui_A.'));
    }

    private function testCommandLine(): void
    {
        $lyn = static function (string ...$args): array {
            $stderr = StderrCapture::start();
            ob_start();
            try {
                $code = (new Application())->run(['lyn', ...$args]);
            } finally {
                $out = (string) ob_get_clean();
                $err = StderrCapture::stop($stderr);
            }
            return [$code, $out, $err];
        };
        $app = $this->dir . '/cli';
        [$code, $out, $err] = $lyn('new', $app, '--minimal', '--ext=php');
        Assert::same([1, ''], [$code, $out]);
        Assert::contains("Unknown extension 'php'", $err);
        [$code, $out] = $lyn('new', $app, '--minimal', '--ext=lphp');
        Assert::same(0, $code);
        Assert::contains('+ ui/pages/Index.lphp', $out);
        Assert::contains('ui/Shop/Basket.lphp', $lyn('make', 'Shop/Basket', $app)[1]);
        Assert::contains('DataTable.lphp', $lyn('ui:add', 'DataTable', $app)[1]);
        Assert::same(0, $lyn('check', $app)[0]);
        Assert::same(0, $lyn('ui:export', "{$app}/ui/Shop/Basket.lphp", "--out={$app}/b.lyn-ui.json")[0]);
        Assert::same('Basket', json_decode((string) file_get_contents("{$app}/b.lyn-ui.json"), true)['name']);
        Assert::contains('Basket.lphp', $lyn('ui:install', "{$app}/b.lyn-ui.json", $app)[1]);
    }

    private function testEditor(): void
    {
        $project = $this->project([
            'ui/pages/Index.lyn' => self::page('Index', '<Tag />', 'use function NS\Ui\Components\Tag;'),
            'ui/components/Tag.lphp' => "<?php\nnamespace NS\\Ui\\Components;\nfunction Tag(): mixed { return <i>x</i>; }\n",
        ]);
        $page = $project->basePath() . '/ui/pages/Index.lyn';
        $tag = $project->basePath() . '/ui/components/Tag.lphp';
        $analyzer = new Analyzer();
        $text = (string) file_get_contents($page);
        Assert::same([], $analyzer->diagnostics('file://' . $page, $text));
        $line = explode("\n", $text)[3];
        $found = $analyzer->definition('file://' . $page, $text, 3, (int) strpos($line, '<Tag') + 2);
        Assert::contains('ui/components/Tag.lphp', (string) json_encode($found, JSON_UNESCAPED_SLASHES));
        $wrong = $analyzer->diagnostics('file://' . $tag, str_replace('</i>', '</b>', (string) file_get_contents($tag)));
        Assert::true($wrong !== [], 'a mistake in a .lphp file is shown');
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\CompileError;
use Lyn\Project;
use Lyn\Runtime\Loader;

/**
 * The rest of Project: configuration, the editor entry points, the cache's life (files settling, duplicates
 * going away, files changing under a running project, a cache that can't be written), and the questions
 * tools ask (components, broken files, compiled files' sources).
 */
final class ProjectCoverageTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        require_once __DIR__ . '/CliTest.php'; // StderrCapture
        try {
            $this->testConstruction();
            $this->testConfigFile();
            $this->testLocate();
            $this->testEditorChecksUnsavedText();
            $this->testLookupInTextThatDoesNotCompile();
            $this->testNames();
            $this->testImportedComponentMissing();
            $this->testQualifiedCallsAcrossFiles();
            $this->testBrokenFilesAndCompiledSources();
            $this->testProductionCacheWithErrors();
            $this->testServerFunctionParameters();
            $this->testUnchangedFilesAreNotRead();
            $this->testDuplicateGoesAway();
            $this->testFilesChangingUnderAProject();
            $this->testCacheThatCannotBeWritten();
        } finally {
            Loader::use(null);
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    private function testConstruction(): void
    {
        $dir = $this->dir([
            'ui/Card.lyn' => "<?php\nnamespace Pc\\Make;\nfunction Card(): mixed { return <p>card</p>; }\n",
            'ui/Screens/Home.lyn' => "<?php\nnamespace Pc\\Make\\Screens;\nfunction Home(): mixed { return <h1>home</h1>; }\n",
            'one/Solo.lyn' => "<?php\nfunction PcSolo(): mixed { return <p>solo</p>; }\n",
        ]);
        $optional = null; // a folder some installs have: null leaves it out
        $project = new Project(["{$dir}/ui", $optional], "{$dir}/cache", $dir);
        Assert::same(["{$dir}/ui" => null], $project->sources());
        Assert::same($dir, $project->basePath());

        Assert::throws(static fn () => new Project(["{$dir}/nope"], "{$dir}/cache"), "Lyn source directory not found: {$dir}/nope");

        $single = new Project(["{$dir}/one/Solo.lyn"], "{$dir}/cache-one", $dir);
        Assert::same(["{$dir}/one/Solo.lyn"], $single->files(), 'a source can be a single file');
        Assert::same('<p>solo</p>', (string) $single->render('PcSolo'));

        Assert::same(null, (new Project(["{$dir}/ui"], "{$dir}/cache", $dir, pages: false))->pagesDir(), 'pages: false turns the pages folder off');
        Assert::same("{$dir}/ui/Screens", (new Project(["{$dir}/ui"], "{$dir}/cache", $dir, pages: "{$dir}/ui/Screens"))->pagesDir());
        Assert::throws(
            static fn () => (new Project(["{$dir}/ui"], "{$dir}/cache", $dir, pages: "{$dir}/ui/Pages"))->pagesDir(),
            "The pages folder {$dir}/ui/Pages does not exist",
        );
        Assert::same('/elsewhere/x.lyn', $project->display('/elsewhere/x.lyn'), 'a path outside the base path is shown whole');
    }

    private function testConfigFile(): void
    {
        $dir = $this->dir([
            'ui/Screens/Home.lyn' => "<?php\nnamespace Pc\\Cfg\\Screens;\nfunction Home(): mixed { return <h1>home</h1>; }\n",
            'boot.php' => "<?php\n",
            'bad.json' => '{"cache": "cache"}',
            'list.json' => '{"sources": ["ui"], "pages": "ui/Screens", "bootstrap": "boot.php", "navigation": "ssr"}',
            'pages.json' => '{"sources": ["ui"], "pages": 5}',
            'boot.json' => '{"sources": ["ui"], "bootstrap": ["boot.php"]}',
        ]);
        // Without "sources", ui/ is the source folder (App\Ui); with no ui/ folder either, lyn.json is incomplete
        Assert::same(["{$dir}/ui" => 'App\\Ui'], Project::fromConfigFile("{$dir}/bad.json")->sources(), 'no "sources": ui/ => App\\Ui');
        $noUi = $this->dir(['lyn.json' => '{"cache": "cache"}', 'list.json' => '["ui"]']);
        Assert::throws(static fn () => Project::fromConfigFile("{$noUi}/lyn.json"), "{$noUi}/lyn.json must be a JSON object with a \"sources\" key");
        Assert::throws(static fn () => Project::fromConfigFile("{$noUi}/list.json"), 'must be a JSON object');
        // Reported, and the default used (ProjectFormatTest has every key); a wrong bootstrap would run the app without its rules
        $stderr = StderrCapture::start();
        try {
            $wrong = array_map(static fn ($e): string => $e->getMessage(), Project::fromConfigFile("{$dir}/pages.json")->check());
        } finally {
            $said = StderrCapture::stop($stderr);
        }
        Assert::contains("{$dir}/pages.json: \"pages\" is a folder path, or false for none (the default is used)", $said);
        Assert::contains('"pages" is a folder path, or false for none', $wrong[0] ?? '');
        Assert::throws(static fn () => Project::fromConfigFile("{$dir}/boot.json"), "{$dir}/boot.json: \"bootstrap\" is the path of a PHP file");

        $project = Project::fromConfigFile("{$dir}/list.json");
        Assert::same(["{$dir}/ui" => null], $project->sources(), 'sources as a list: folders without a namespace rule');
        Assert::same("{$dir}/ui/Screens", $project->pagesDir());
        Assert::same('ssr', $project->navigation());
        Assert::same("{$dir}/.lyn-cache", $project->cacheDir(), 'the default cache folder');
    }

    /** A Laravel app (artisan and resources/lyn) is a project without a lyn.json. */
    private function testLocate(): void
    {
        $dir = $this->dir([
            'artisan' => "<?php\n",
            'resources/lyn/Hello.lyn' => "<?php\nnamespace App\\Ui;\nfunction Hello(): mixed { return <p>hi</p>; }\n",
            'app/Models/User.php' => "<?php\n",
        ]);
        $project = Project::locate("{$dir}/resources/lyn/Hello.lyn");
        Assert::true($project !== null, 'the app is found from a file in resources/lyn');
        Assert::same(["{$dir}/resources/lyn" => 'App\Ui'], $project->sources());
        Assert::same("{$dir}/storage/framework/lyn", $project->cacheDir());
        Assert::same(null, Project::locate("{$dir}/app/Models/User.php"), 'a file of the app outside resources/lyn');

        $loose = $this->dir(['Loose.lyn' => "<?php\n"]);
        Assert::same(null, Project::locate("{$loose}/Loose.lyn"), 'a file in no project');
    }

    /** compileFile() for editors: unreadable files, duplicates in unsaved text, new files not saved yet. */
    private function testEditorChecksUnsavedText(): void
    {
        $dir = $this->dir([
            'ui/Card.lyn' => "<?php\nnamespace Pc\\Ed;\n\nfunction Card(): mixed { return <p>card</p>; }\n",
            'ui/Broken.lyn' => "<?php\nnamespace Pc\\Ed;\nfunction Broken(): mixed { return <div>; }\n",
        ]);
        $project = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        Assert::throws(static fn () => $project->compileFile("{$dir}/ui/Gone.lyn"), "Cannot read {$dir}/ui/Gone.lyn");

        try {
            $project->compileFile("{$dir}/ui/Other.lyn", "<?php\nnamespace Pc\\Ed;\nfunction Card(): mixed { return <p>again</p>; }\n");
            Assert::true(false, 'a name declared in another file');
        } catch (CompileError $e) {
            Assert::same('ui/Other.lyn:3:10: Component <Card> (Pc\Ed\Card) is already declared in ui/Card.lyn:4', $e->getMessage());
        }

        $new = "{$dir}/ui/Fresh.lyn";
        $compiled = $project->compileFile($new, "<?php\nnamespace Pc\\Ed;\nfunction Fresh(): mixed { return <Card />; }\n");
        Assert::same(['Pc\Ed\Fresh'], $compiled->componentNames, 'a file not saved yet compiles against the project');
        try {
            $project->compileFile($new, "<?php\nnamespace Pc\\Ed;\nfunction Fresh(): mixed { return <Nope />; }\n");
            Assert::true(false, 'an unknown component');
        } catch (CompileError $e) {
            Assert::contains('These files have errors and were skipped, which may be why: ui/Broken.lyn', $e->getMessage(), 'the project\'s broken files are still known');
        }
        Assert::same(false, $project->loadComponent('Pc\Ed\Fresh'), 'the unsaved file is not part of the project');
    }

    /** Go to definition while the file has an error: names unique in the project still resolve. */
    private function testLookupInTextThatDoesNotCompile(): void
    {
        $dir = $this->dir([
            'ui/Kit.lyn' => "<?php\nnamespace Pc\\Lk;\n\nfunction Badge(): mixed { return <b>x</b>; }\n",
            'ui/Page.lyn' => "<?php\nnamespace Pc\\Lk;\nfunction Page(): mixed { return <Badge />; }\n",
        ]);
        $project = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        $typing = "<?php\nnamespace Pc\\Lk;\nfunction Page(): mixed { return <div><Badge /></span>; }\n";
        $found = $project->lookup("{$dir}/ui/Page.lyn", $typing, 'Badge');
        Assert::same(['Pc\Lk\Badge', 4], [$found['fqn'] ?? null, $found['line'] ?? null]);
        Assert::same(null, $project->lookup("{$dir}/ui/Page.lyn", $typing, 'Nothing'));
    }

    private function testNames(): void
    {
        $dir = $this->dir([
            'ui/A/Card.lyn' => "<?php\nnamespace Pc\\Nm\\A;\nfunction Card(): mixed { return <p>a</p>; }\nfunction helper(): int { return 1; }\n",
            'ui/B/Card.lyn' => "<?php\nnamespace Pc\\Nm\\B;\nfunction Card(): mixed { return <p>b</p>; }\n",
        ]);
        $project = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        Assert::throws(static fn () => $project->resolveComponentName('Nope'), 'No component named Nope in the project');
        Assert::throws(static fn () => $project->resolveComponentName('Card'), 'Several components are named Card: Pc\Nm\A\Card, Pc\Nm\B\Card. Use the full name');
        Assert::throws(static fn () => $project->requireSymbol('Pc\Nm\nope'), 'No .lyn file in the project declares Pc\Nm\nope()');
        Assert::same(false, $project->loadComponent('Pc\Nm\Nope'));
        Assert::same(false, $project->loadComponent('Pc\Nm\A\helper'), 'a plain function is no component');
    }

    /** A component imported with `use function` from where it isn't: the message says where it is. */
    private function testImportedComponentMissing(): void
    {
        $dir = $this->dir([
            'ui/Kit/Card.lyn' => "<?php\nnamespace Pc\\Im\\Kit;\nfunction Card(): mixed { return <p>card</p>; }\n",
            'ui/Page.lyn' => "<?php\nnamespace Pc\\Im;\nuse function Pc\\Im\\Old\\Card;\nuse function Pc\\Im\\Old\\Panel;\nfunction Page(): mixed { return <Card />; }\nfunction Other(): mixed { return <Panel />; }\n",
        ]);
        $project = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        $messages = array_map(static fn (CompileError $e): string => $e->getMessage(), $project->check());
        Assert::same(
            ['ui/Page.lyn:5:33: Unknown component <Card>. It is imported with `use function Pc\Im\Old\Card;`, but no .lyn file in the project declares Pc\Im\Old\Card. Pc\Im\Kit\Card is declared in ui/Kit/Card.lyn; import that instead: `use function Pc\Im\Kit\Card;`'],
            $messages,
            'the first error of the file',
        );
        try {
            $project->compileFile("{$dir}/ui/Page.lyn", "<?php\nnamespace Pc\\Im;\nuse function Pc\\Im\\Old\\Panel;\nfunction Other(): mixed { return <Panel />; }\n");
            Assert::true(false, 'expected an error');
        } catch (CompileError $e) {
            Assert::same('ui/Page.lyn:4:34: Unknown component <Panel>. It is imported with `use function Pc\Im\Old\Panel;`, but no .lyn file in the project declares Pc\Im\Old\Panel.', $e->getMessage());
        }
    }

    /** Calls written `Sub\fn()`: relative to an imported namespace, or to the file's own. */
    private function testQualifiedCallsAcrossFiles(): void
    {
        $dir = $this->dir([
            'ui/Text/format.lyn' => "<?php\nnamespace Pc\\Q\\Text;\nfunction upper(string \$s): string { return strtoupper(\$s); }\n",
            'ui/Lib/math.lyn' => "<?php\nnamespace Pc\\Lib;\nfunction twice(int \$n): int { return 2 * \$n; }\n",
            'ui/Show.lyn' => "<?php\nnamespace Pc\\Q;\nuse Pc\\Lib;\nfunction Show(): mixed { return <p>{Text\\upper('a')} {Lib\\twice(2)}</p>; }\n",
        ]);
        $project = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        Assert::same('<p>A 4</p>', (string) $project->render('Pc\Q\Show'), 'the files declaring them are loaded');
    }

    private function testBrokenFilesAndCompiledSources(): void
    {
        $dir = $this->dir([
            'ui/Bad.lyn' => "<?php\nnamespace Pc\\Br;\n\nfunction Bad(): mixed { return <p class=x>; }\n",
            'ui/One.lyn' => "<?php\nnamespace Pc\\Br;\nfunction Same(): mixed { return <p>1</p>; }\n",
            'ui/Two.lyn' => "<?php\nnamespace Pc\\Br;\nfunction Same(): mixed { return <p>2</p>; }\n",
        ]);
        $project = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        Assert::same([
            'ui/Bad.lyn:4:41' => "The value of 'class' must be in quotes or in {...}",
            'ui/Two.lyn' => 'Component <Same> (Pc\Br\Same) is already declared in ui/One.lyn:3. Rename one of them or put them in different namespaces',
        ], $project->brokenFiles(), 'where the error is, when it is in the file itself');

        $compiled = glob("{$dir}/cache/compiled/*.php") ?: [];
        Assert::same(1, count($compiled));
        Assert::same('ui/One.lyn', $project->sourceOfCompiled($compiled[0]));
        Assert::same(null, $project->sourceOfCompiled("{$dir}/cache/compiled/unknown.php"), 'not a file of the cache');
        Assert::same(null, $project->sourceOfCompiled('/elsewhere/One.php'), 'not in the cache at all');
    }

    /**
     * A cache compiled with errors, used without watching the sources (watch: false): the broken file's
     * functions are left out, even those other files call from event handlers.
     */
    private function testProductionCacheWithErrors(): void
    {
        $dir = $this->dir([
            'ui/actions.lyn' => "<?php\nnamespace Pc\\Prod;\nfunction save(int \$n): int { return \$n; }\nfunction Broken(): mixed { return <Nope />; }\n",
            'ui/Form.lyn' => "<?php\nnamespace Pc\\Prod;\nfunction Form(): mixed {\n    \$n = state(0);\n    return <button onClick={() => \$n = save(\$n + 1)}>{\$n}</button>;\n}\n",
        ]);
        $dev = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        Assert::same(1, count($dev->check()));
        Assert::same(['Pc\Prod\save'], array_keys($dev->serverFunctions()));

        $production = new Project(["{$dir}/ui"], "{$dir}/cache", $dir, watch: false);
        Assert::same([], $production->serverFunctions(), 'save() is in a file with errors');
        Assert::same(['Pc\Prod\Form'], array_keys($production->components()));
        Assert::same(false, $production->loadServerFunction('Pc\Prod\save'));
    }

    private function testServerFunctionParameters(): void
    {
        $dir = $this->dir([
            'ui/actions.lyn' => "<?php\nnamespace Pc\\Sp;\n\nfunction keep(\$value): string { return (string) \$value; }\nfunction fill(array &\$list): int { \$list[] = 1; return count(\$list); }\n",
            'ui/Form.lyn' => "<?php\nnamespace Pc\\Sp;\nfunction Form(): mixed {\n    \$s = state('');\n    \$l = state([]);\n    return <button onClick={() => \$s = keep(\$s) . fill(\$l)}>{\$s}</button>;\n}\n",
        ]);
        $project = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        Assert::same(
            ["ui/actions.lyn:5:10: Pc\\Sp\\fill() is called from an event handler (ui/Form.lyn:6), so the browser sends its arguments, but parameter \$list is passed by reference, which the browser can't do"],
            array_map(static fn (CompileError $e): string => $e->getMessage(), $project->check()),
            'a parameter without a type is fine',
        );
    }

    /** Files that haven't changed for a while are not read again. */
    private function testUnchangedFilesAreNotRead(): void
    {
        $dir = $this->dir(['ui/Old.lyn' => "<?php\nnamespace Pc\\Old;\nfunction Old(): mixed { return <p>old</p>; }\n"]);
        touch("{$dir}/ui/Old.lyn", time() - 60);
        $project = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        $project->refresh();
        Assert::same(['ui/Old.lyn'], $project->recompiled());
        chmod("{$dir}/ui/Old.lyn", 0222);
        try {
            $project->refresh();
            Assert::same([], $project->recompiled());
            Assert::same('<p>old</p>', (string) $project->render('Pc\Old\Old'), 'same size and time, long ago: not read again');
        } finally {
            chmod("{$dir}/ui/Old.lyn", 0644);
        }
    }

    /** The second of two files declaring a name works again once the first is gone. */
    private function testDuplicateGoesAway(): void
    {
        $dir = $this->dir([
            'ui/A.lyn' => "<?php\nnamespace Pc\\Dup;\nfunction Thing(): mixed { return <p>a</p>; }\n",
            'ui/B.lyn' => "<?php\nnamespace Pc\\Dup;\nfunction Thing(): mixed { return <p>b</p>; }\n",
        ]);
        $project = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        Assert::same(1, count($project->check()));
        unlink("{$dir}/ui/A.lyn");
        $project->refresh();
        Assert::same(['ui/B.lyn'], $project->recompiled());
        Assert::same([], $project->problems());
        Assert::same('<p>b</p>', (string) $project->render('Pc\Dup\Thing'));
    }

    /**
     * An editor checks a file after another file changed on disk, before the project noticed: the function
     * the file calls is gone, or its whole file is.
     */
    private function testFilesChangingUnderAProject(): void
    {
        $files = [
            'ui/labels.lyn' => "<?php\nnamespace Pc\\Chg;\nfunction label(int \$n): string { return '#' . \$n; }\n",
            'ui/Tag.lyn' => "<?php\nnamespace Pc\\Chg;\nfunction Tag(): mixed {\n    \$n = state(1);\n    return <p>{label(\$n)}</p>;\n}\n",
        ];
        $dir = $this->dir($files);
        (new Project(["{$dir}/ui"], "{$dir}/cache", $dir))->refresh();
        // Projects that found the cache up to date, and so read no file yet
        $first = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        $first->refresh();
        $second = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        $second->refresh();

        file_put_contents("{$dir}/ui/labels.lyn", "<?php\nnamespace Pc\\Chg;\nfunction title(int \$n): string { return '#' . \$n; }\n");
        try {
            $first->compileFile("{$dir}/ui/Tag.lyn");
            Assert::true(false, 'expected an error');
        } catch (CompileError $e) {
            Assert::same('ui/Tag.lyn:5:16: Pc\Chg\label() could not be found in ui/labels.lyn', $e->getMessage());
        }

        unlink("{$dir}/ui/labels.lyn");
        Assert::throws(static fn () => $second->compileFile("{$dir}/ui/Tag.lyn"), "Cannot read {$dir}/ui/labels.lyn");
    }

    private function testCacheThatCannotBeWritten(): void
    {
        $dir = $this->dir([
            'ui/Hi.lyn' => "<?php\nnamespace Pc\\Ro;\nfunction Hi(): mixed { return <p>hi</p>; }\n",
            'not-a-folder' => 'a file',
        ]);
        Assert::throws(
            static fn () => (new Project(["{$dir}/ui"], "{$dir}/not-a-folder/cache", $dir))->refresh(),
            "Cannot create the Lyn cache directory {$dir}/not-a-folder/cache/compiled",
        );

        if (Os::WINDOWS || (function_exists('posix_getuid') && posix_getuid() === 0)) {
            return; // root writes anywhere, and on Windows a mode closes no folder
        }
        mkdir("{$dir}/cache/compiled", 0777, true);
        chmod("{$dir}/cache/compiled", 0555);
        try {
            Assert::throws(static fn () => (new Project(["{$dir}/ui"], "{$dir}/cache", $dir))->refresh(), "Cannot write {$dir}/cache/compiled/ui_Hi.");
        } finally {
            chmod("{$dir}/cache/compiled", 0777);
        }
    }

    // ---------------------------------------------------------------------------------------------

    /** @param array<string, string> $files @return string the folder they are in */
    private function dir(array $files): string
    {
        $dir = sys_get_temp_dir() . '/lyn_projcov_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $dir = (string) realpath($dir);
        $this->dirs[] = $dir;
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname("{$dir}/{$path}"))) {
                mkdir(dirname("{$dir}/{$path}"), 0777, true);
            }
            file_put_contents("{$dir}/{$path}", $contents);
        }
        return $dir;
    }

    private static function rmdir(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

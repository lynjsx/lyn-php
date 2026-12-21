<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Compiler\CompileError;
use Lyn\Project;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Loader;
use Lyn\Runtime\ServerRegistry;

/**
 * Multi-file projects: names shared across files through namespaces, caching, and the checks teams rely on.
 */
final class ProjectTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $this->testComponentsAndFunctionsAcrossFiles();
            $this->testServerFunctionsAcrossFiles();
            $this->testIncrementalRecompilation();
            $this->testDuplicateNames();
            $this->testNamespaceFollowsFolder();
            $this->testComponentShadowingABuiltinAcrossFiles();
            $this->testBootstrapFile();
            $this->testPropsAreCheckedAtCompileTime();
            $this->testBrokenFileDoesNotBreakOthers();
            $this->testHelperErrorInAnotherFile();
            $this->testFreeze();
            $this->testCheckReportsServerParameterTypes();
            $this->testEditorTooling();
            $this->testComponentGraph();
        } finally {
            Loader::use(null);
            ServerRegistry::reset();
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    private function testComponentsAndFunctionsAcrossFiles(): void
    {
        $project = $this->project([
            'ui/Design.lyn' => <<<'PHP'
                <?php
                namespace Pt\R\Ui;

                function Button(string $label, string $kind = 'primary'): mixed
                {
                    return <button class={"btn btn-{$kind}"}>{$label}</button>;
                }

                function Panel(string $title, mixed $children = null): mixed
                {
                    return <section><h2>{$title}</h2>{$children}</section>;
                }

                function shout(string $s): string
                {
                    return strtoupper($s) . '!';
                }
                PHP,
            'ui/Pages/Footer.lyn' => <<<'PHP'
                <?php
                namespace Pt\R\Ui\Pages;

                function Footer(): mixed
                {
                    return <footer>{legal_line()}</footer>;
                }
                PHP,
            'ui/legal.lyn' => <<<'PHP'
                <?php
                // Global namespace: visible everywhere without an import
                function legal_line(): string
                {
                    return '(c) Team';
                }
                PHP,
            'ui/Pages/Home.lyn' => <<<'PHP'
                <?php
                namespace Pt\R\Ui\Pages;

                use function Pt\R\Ui\{Button, Panel, shout};

                function Home(): mixed
                {
                    $n = state(1);
                    return <div>
                        <Panel title={shout('hi')}><Button label="Go" kind="ghost" /></Panel>
                        <p>{$n . shout('clicks')}</p>
                        <button onClick={() => $n++}>+</button>
                        <Footer />
                    </div>;
                }
                PHP,
        ]);

        Assert::same([], self::messages($project->check()));
        $html = (string) $project->render('Pt\R\Ui\Pages\Home');
        Assert::contains('<h2>HI!</h2>', $html, 'imported function called in PHP');
        Assert::contains('<button class="btn btn-ghost">Go</button>', $html, 'imported component');
        Assert::contains('<footer>(c) Team</footer>', $html, 'same-namespace component, global function');
        Assert::contains('data-pe-comp="Pt\R\Ui\Pages\Home"', $html);

        $js = ComponentRegistry::collectScripts();
        Assert::contains('__pe.fn["Pt\\\\R\\\\Ui\\\\shout"]=function($s)', $js, 'a function from another file is compiled to JS');
        Assert::contains('register("Pt\\\\R\\\\Ui\\\\Pages\\\\Home"', $js);

        $components = $project->components();
        Assert::same(['Pt\R\Ui\Button', 'Pt\R\Ui\Pages\Footer', 'Pt\R\Ui\Pages\Home', 'Pt\R\Ui\Panel'], array_keys($components));
        Assert::same('ui/Design.lyn', $components['Pt\R\Ui\Button']['path']);
        Assert::same(4, $components['Pt\R\Ui\Button']['line']);
        Assert::true($components['Pt\R\Ui\Pages\Home']['interactive']);
        Assert::true(!$components['Pt\R\Ui\Button']['interactive']);
    }

    private function testServerFunctionsAcrossFiles(): void
    {
        $project = $this->project([
            'src/actions.lyn' => <<<'PHP'
                <?php
                namespace Pt\S\Notes;

                function save_note(string $text): string
                {
                    return 'saved ' . normalize($text);
                }

                function normalize(string $text): string
                {
                    return trim($text);
                }

                function delete_everything(): string
                {
                    return 'should never be reachable';
                }
                PHP,
            'src/Editor.lyn' => <<<'PHP'
                <?php
                namespace Pt\S\Notes;

                function Editor(): mixed
                {
                    $text = state('');
                    $status = state('');
                    return <div>
                        <input value={$text} onInput={(e) => $text = e.target.value} />
                        <button onClick={() => $status = save_note($text)}>Save</button>
                        <p>{normalize($status)}</p>
                    </div>;
                }
                PHP,
        ]);
        Assert::same([], self::messages($project->check()));

        $functions = $project->serverFunctions();
        Assert::same(['Pt\S\Notes\save_note'], array_keys($functions), 'only what handlers call is exposed');
        Assert::same(['src/Editor.lyn:10'], $functions['Pt\S\Notes\save_note']['callers']);
        Assert::same('src/actions.lyn', $functions['Pt\S\Notes\save_note']['path']);

        ServerRegistry::reset();
        $project->boot();
        $ok = ServerRegistry::dispatch('{"fn":"Pt\\\\S\\\\Notes\\\\save_note","args":["  hi "]}');
        Assert::same(['ok' => true, 'result' => 'saved hi'], $ok['body'], 'loaded on demand, calls a function of its own file');
        foreach (['normalize', 'delete_everything'] as $name) {
            $res = ServerRegistry::dispatch('{"fn":"Pt\\\\S\\\\Notes\\\\' . $name . '","args":["x"]}');
            Assert::same(404, $res['status'], "{$name}() must not be reachable");
        }
    }

    private function testIncrementalRecompilation(): void
    {
        $files = [
            'a/format.lyn' => "<?php\nnamespace Pt\\I;\nfunction label(int \$n): string { return \$n . ' items'; }\n",
            'a/Badge.lyn' => "<?php\nnamespace Pt\\I;\nfunction Badge(string \$text): mixed { return <b>{\$text}</b>; }\n",
            'a/List.lyn' => "<?php\nnamespace Pt\\I;\nfunction Counter(): mixed {\n    \$n = state(0);\n    return <p>{label(\$n)} <Badge text=\"x\" /></p>;\n}\n",
            'a/Other.lyn' => "<?php\nnamespace Pt\\I;\nfunction Other(): mixed { return <i>other</i>; }\n",
        ];
        [$project, $dir] = $this->projectWithDir($files);
        $project->refresh();
        Assert::same(['a/Badge.lyn', 'a/List.lyn', 'a/Other.lyn', 'a/format.lyn'], $project->recompiled());

        $project->refresh();
        Assert::same([], $project->recompiled(), 'nothing changed, nothing compiled');

        file_put_contents("{$dir}/a/Other.lyn", "<?php\nnamespace Pt\\I;\nfunction Other(): mixed { return <i>changed other</i>; }\n");
        $project->refresh();
        Assert::same(['a/Other.lyn'], $project->recompiled(), 'an unrelated change compiles one file');

        file_put_contents("{$dir}/a/format.lyn", "<?php\nnamespace Pt\\I;\nfunction label(int \$n): string { return \$n . ' things'; }\n");
        $project->refresh();
        Assert::same(['a/List.lyn', 'a/format.lyn'], self::sorted($project->recompiled()), 'a function compiled into another file\'s JS recompiles that file');

        file_put_contents("{$dir}/a/Badge.lyn", "<?php\nnamespace Pt\\I;\nfunction Badge(string \$text, string \$tone = 'x'): mixed { return <b>{\$text}</b>; }\n");
        $project->refresh();
        Assert::same(['a/Badge.lyn', 'a/List.lyn'], self::sorted($project->recompiled()), 'new props recompile users of the component');

        file_put_contents("{$dir}/a/Badge.lyn", "<?php\nnamespace Pt\\I;\nfunction Badge(string \$text, string \$tone = 'x'): mixed { return <em>{\$text}</em>; }\n");
        $project->refresh();
        Assert::same(['a/Badge.lyn'], $project->recompiled(), 'a component body change does not affect its users');

        file_put_contents("{$dir}/a/Late.lyn", "<?php\nnamespace Pt\\I;\nfunction Late(): mixed { return <Missing />; }\n");
        $project->refresh();
        Assert::same(1, count($project->problems()));
        file_put_contents("{$dir}/a/Missing.lyn", "<?php\nnamespace Pt\\I;\nfunction Missing(): mixed { return <i>now here</i>; }\n");
        $project->refresh();
        Assert::same(['a/Late.lyn', 'a/Missing.lyn'], self::sorted($project->recompiled()), 'a file that failed on a missing name recompiles when it appears');
        Assert::same([], self::messages($project->problems()));

        unlink("{$dir}/a/Missing.lyn");
        $project->refresh();
        Assert::same(['a/Late.lyn'], $project->recompiled(), 'deleting a file recompiles its users');
        Assert::contains('Unknown component <Missing>', implode("\n", self::messages($project->problems())));
    }

    private function testDuplicateNames(): void
    {
        $project = $this->project([
            'x/A.lyn' => "<?php\nnamespace Pt\\D;\nfunction Thing(): mixed { return <i>a</i>; }\n",
            'x/B.lyn' => "<?php\nnamespace Pt\\D;\n\nfunction thing(): mixed { return <i>b</i>; }\nfunction Other(): mixed { return <i>other</i>; }\n",
        ]);
        $messages = self::messages($project->check());
        Assert::same(1, count($messages));
        Assert::contains('x/B.lyn:4:10: Function thing() (Pt\D\thing) is already declared in x/A.lyn:3', $messages[0], 'PHP function names are case-insensitive');
        Assert::contains('<i>a</i>', (string) $project->render('Pt\D\Thing'), 'the first declaration still works');
    }

    private function testComponentShadowingABuiltinAcrossFiles(): void
    {
        $project = $this->project([
            'x/Time.lyn' => "<?php\nnamespace Pt\\T;\nfunction Time(int \$ts): mixed { return <time>{\$ts}</time>; }\n",
            'x/Clock.lyn' => "<?php\nnamespace Pt\\T;\n\nfunction Clock(): mixed {\n    \$now = time();\n    return <p><Time ts={\$now} /></p>;\n}\n",
        ]);
        $messages = self::messages($project->check());
        Assert::same(1, count($messages));
        Assert::contains("x/Clock.lyn:5:12: time() here calls the component Time, not PHP's time()", $messages[0]);
    }

    private function testBootstrapFile(): void
    {
        $dir = $this->tempDir();
        self::write($dir, [
            'ui/Hello.lyn' => "<?php\nnamespace Pt\\B;\nfunction Hello(): mixed { return <p>{\\Lyn\\Context::get('who')}</p>; }\n",
            'app/boot.php' => "<?php\n\\Lyn\\Context::set('who', 'booted');\n\$GLOBALS['lyn_test_boots'] = (\$GLOBALS['lyn_test_boots'] ?? 0) + 1;\n",
            'lyn.json' => json_encode(['sources' => ['ui' => 'Pt\\B'], 'cache' => 'cache', 'pages' => false, 'bootstrap' => 'app/boot.php']),
        ]);
        $project = Project::fromConfigFile("{$dir}/lyn.json");
        Assert::same(null, $GLOBALS['lyn_test_boots'] ?? null, 'Opening a project (lyn check) does not run the bootstrap');
        new \Lyn\Http\App($project);
        new \Lyn\Http\App($project);
        Assert::same(1, $GLOBALS['lyn_test_boots'] ?? null, 'App runs the bootstrap once');
        Assert::contains('<p>booted</p>', (string) $project->render('Pt\\B\\Hello'));
        unset($GLOBALS['lyn_test_boots']);
        \Lyn\Context::reset();

        file_put_contents("{$dir}/lyn.json", json_encode(['sources' => ['ui' => 'Pt\\B'], 'bootstrap' => 'missing.php']));
        Assert::throws(fn () => Project::fromConfigFile("{$dir}/lyn.json"), 'The bootstrap file');
    }

    private function testNamespaceFollowsFolder(): void
    {
        $dir = $this->tempDir();
        self::write($dir, [
            'ui/Forms/Input.lyn' => "<?php\nnamespace Pt\\N\\Forms;\nfunction Input(): mixed { return <input />; }\n",
            'ui/Forms/Wrong.lyn' => "<?php\nnamespace Pt\\N;\nfunction Wrong(): mixed { return <input />; }\n",
            'ui/Root.lyn' => "<?php\nfunction Root(): mixed { return <input />; }\n",
        ]);
        $project = new Project(["{$dir}/ui" => 'Pt\N'], "{$dir}/cache", $dir);
        $messages = self::messages($project->check());
        Assert::same(2, count($messages));
        Assert::contains('ui/Forms/Wrong.lyn:1:1: This file declares namespace Pt\N, but files in this folder belong to `namespace Pt\N\Forms;`', $messages[0]);
        Assert::contains('ui/Root.lyn:1:1: This file declares no namespace, but files in this folder belong to `namespace Pt\N;`', $messages[1]);
    }

    private function testPropsAreCheckedAtCompileTime(): void
    {
        $lib = "<?php\nnamespace Pt\\P\\Lib;\nfunction Button(string \$label, string \$variant = 'primary'): mixed { return <button>{\$label}</button>; }\n"
            . "function Card(string \$title, mixed \$children): mixed { return <div>{\$children}</div>; }\n"
            . "function Anything(array \$props): mixed { return <div />; }\n"
            . "function Many(string ...\$rest): mixed { return <div />; }\n";
        $cases = [
            'unknown prop' => ['<Button label="x" varient="ghost" />', "<Button> has no prop 'varient'. Did you mean 'variant'? Its props are: label, variant."],
            'missing prop' => ['<Button />', "<Button> is missing the required prop 'label'"],
            'children not accepted' => ['<Button label="x">text</Button>', "<Button> doesn't take children. Add a `mixed \$children = null` parameter"],
            'children required' => ['<Card title="t" />', '<Card> needs children'],
            'not imported' => ['<Toggle />', 'Unknown component <Toggle>. Pt\P\Lib\Toggle is declared in lib.lyn; import it with `use function Pt\P\Lib\Toggle;`'],
            'typo' => ['<Buton label="x" />', 'Unknown component <Buton>. Did you mean <Button> (Pt\P\Lib\Button)?'],
            'handler on component' => ['<Button label="x" onClick={() => 1} />', "<Button> has no prop 'onClick'"],
        ];
        foreach ($cases as $name => [$jsx, $expected]) {
            $page = "<?php\nnamespace Pt\\P;\nuse function Pt\\P\\Lib\\{Button, Card, Anything, Many};\nfunction Page(): mixed {\n    return {$jsx};\n}\n";
            $project = $this->project(['lib.lyn' => $lib . "function Toggle(): mixed { return <i />; }\n", 'page.lyn' => $page]);
            $messages = self::messages($project->check());
            Assert::same(1, count($messages), "{$name}: " . implode("\n", $messages));
            Assert::contains('page.lyn:5:', $messages[0], $name);
            Assert::contains($expected, $messages[0], $name);
        }

        $ok = "<?php\nnamespace Pt\\P;\nuse function Pt\\P\\Lib\\{Button, Card, Anything, Many};\nfunction Page(): mixed {\n    return <div><Button label=\"x\" variant=\"ghost\" /><Card title=\"t\">hi</Card><Anything a=\"1\" b /><Many x=\"1\" /></div>;\n}\n";
        $project = $this->project(['lib.lyn' => $lib, 'page.lyn' => $ok]);
        Assert::same([], self::messages($project->check()));
    }

    private function testBrokenFileDoesNotBreakOthers(): void
    {
        $project = $this->project([
            'b/Broken.lyn' => "<?php\nnamespace Pt\\B;\nfunction Broken(): mixed { return <div><p></div>; }\n",
            'b/Fine.lyn' => "<?php\nnamespace Pt\\B;\nfunction Fine(): mixed { return <i>fine</i>; }\n",
            'b/User.lyn' => "<?php\nnamespace Pt\\B;\nfunction User(): mixed { return <Broken />; }\n",
        ]);
        $messages = self::messages($project->check());
        Assert::same(2, count($messages));
        Assert::contains('b/Broken.lyn:3:', $messages[0]);
        Assert::contains('b/User.lyn:3:', $messages[1]);
        Assert::contains('These files have errors and were skipped, which may be why: b/Broken.lyn', $messages[1]);
        Assert::contains('<i>fine</i>', (string) $project->render('Pt\B\Fine'));
        try {
            $project->render('Pt\B\User');
            Assert::true(false, 'rendering a broken component should fail');
        } catch (CompileError $e) {
            Assert::contains('b/User.lyn:3:', $e->getMessage());
        }
    }

    private function testHelperErrorInAnotherFile(): void
    {
        $project = $this->project([
            'h/dates.lyn' => "<?php\nnamespace Pt\\H;\n\nfunction stamp(int \$n): string\n{\n    return date('Y') . \$n;\n}\n",
            'h/Clock.lyn' => "<?php\nnamespace Pt\\H;\nfunction Clock(): mixed {\n    \$n = state(0);\n    return <p>{stamp(\$n)}</p>;\n}\n",
        ]);
        Assert::same([], self::messages($project->check()), 'a function that can\'t run in the browser runs on the server');
        $html = (string) $project->render('Pt\H\Clock');
        Assert::contains('<!--pe:t:0-->' . date('Y') . '0<!--/pe:t:0-->', $html);
        Assert::contains('"calls":{"Pt\\\\H\\\\stamp:[0]":"' . date('Y') . '0"}', $html, 'the page carries its result');

        // Given as a callback, it has to run in the browser
        $project = $this->project([
            'h/dates.lyn' => "<?php\nnamespace Pt\\H;\n\nfunction stamp(int \$n): string\n{\n    return date('Y') . \$n;\n}\n",
            'h/Clock.lyn' => "<?php\nnamespace Pt\\H;\nfunction Clock(): mixed {\n    \$n = state([0]);\n    return <p>{implode(',', array_map('Pt\\H\\stamp', \$n))}</p>;\n}\n",
        ]);
        $messages = self::messages($project->check());
        Assert::same(1, count($messages));
        Assert::contains('h/Clock.lyn:5:39: stamp() is called from markup that updates in the browser, so it is compiled to JavaScript, but at h/dates.lyn:6:12: PHP\'s date() is not available in the browser', $messages[0]);
    }

    private function testFreeze(): void
    {
        [$project, $dir] = $this->projectWithDir([
            'f/Hello.lyn' => "<?php\nnamespace Pt\\F;\nfunction Hello(): mixed { return <i>v1</i>; }\n",
        ]);
        Assert::same([], self::messages($project->freeze()));
        Assert::true($project->isFrozen());

        file_put_contents("{$dir}/f/Hello.lyn", "<?php\nnamespace Pt\\F;\nfunction Hello(): mixed { return <i>version two</i>; }\n");
        $production = new Project(["{$dir}/f"], "{$dir}/cache", $dir);
        $production->refresh();
        Assert::same([], $production->recompiled(), 'a frozen project never looks at the sources');
        Assert::contains('<i>v1</i>', (string) $production->render('Pt\F\Hello'));

        $production->clear();
        $empty = new Project(["{$dir}/f"], "{$dir}/cache", $dir, watch: false);
        try {
            $empty->refresh();
            Assert::true(false, 'a production project without a compiled cache should fail loudly');
        } catch (\RuntimeException $e) {
            Assert::contains('Compile the project first', $e->getMessage());
        }

        file_put_contents("{$dir}/f/Broken.lyn", "<?php\nnamespace Pt\\F;\nfunction Broken(): mixed { return <Nope />; }\n");
        Assert::same(1, count($production->freeze()));
        Assert::true(!$production->isFrozen(), 'a project with errors is not frozen');
    }

    private function testCheckReportsServerParameterTypes(): void
    {
        $project = $this->project([
            't/actions.lyn' => "<?php\nnamespace Pt\\T;\n\nfunction schedule(\\DateTimeImmutable \$at, int|string \$id): string { return 'ok'; }\n",
            't/Form.lyn' => "<?php\nnamespace Pt\\T;\nfunction Form(): mixed {\n    \$s = state('');\n    return <button onClick={() => \$s = schedule('2026-01-01', 1)}>{\$s}</button>;\n}\n",
        ]);
        $messages = self::messages($project->check());
        Assert::same(1, count($messages));
        Assert::contains('t/actions.lyn:4:10: Pt\T\schedule() is called from an event handler (t/Form.lyn:5), so the browser sends its arguments, but parameter $at has type \DateTimeImmutable', $messages[0]);
    }

    /** What editors use: find the project of a file, check unsaved text, resolve names as the file sees them. */
    private function testEditorTooling(): void
    {
        $dir = $this->tempDir();
        self::write($dir, [
            'lyn.json' => '{"sources": {"ui": "Pt\\\\E"}, "cache": "cache"}',
            'ui/Kit.lyn' => "<?php\nnamespace Pt\\E;\n\nfunction Tag(string \$text): mixed { return <b>{\$text}</b>; }\nfunction label(int \$n): string { return \"#{\$n}\"; }\n",
            'ui/Page/Page.lyn' => "<?php\nnamespace Pt\\E\\Page;\n\nuse function Pt\\E\\{Tag, label};\n\nfunction Page(): mixed { return <Tag text={label(1)} />; }\n",
            'other/Loose.lyn' => "<?php\nfunction Loose(): mixed { return <p>x</p>; }\n",
        ]);
        $page = "{$dir}/ui/Page/Page.lyn";

        Assert::same(null, Project::locate("{$dir}/other/Loose.lyn"), 'a file outside the sources belongs to no project');
        $tooling = "{$dir}/editor-cache";
        $project = Project::locate($page, true, $tooling);
        Assert::true($project !== null, 'lyn.json above the file is found');
        Assert::same($tooling, $project->cacheDir(), 'editors can keep their own cache');

        $tag = $project->lookup($page, (string) file_get_contents($page), 'Tag');
        Assert::same('Pt\E\Tag', $tag['fqn'] ?? null, 'names resolve through use function');
        Assert::same(["{$dir}/ui/Kit.lyn", 4, 'component'], [$tag['path'], $tag['line'], $tag['kind']]);
        Assert::same('Pt\E\label', $project->lookup($page, (string) file_get_contents($page), 'label')['fqn'] ?? null);
        Assert::same(null, $project->lookup($page, (string) file_get_contents($page), 'Nope'));

        $unsaved = str_replace('text={label(1)}', 'txt={label(1)}', (string) file_get_contents($page));
        try {
            $project->compileFile($page, $unsaved);
            Assert::true(false, 'unsaved text is checked against the project');
        } catch (CompileError $e) {
            Assert::contains("<Tag> has no prop 'txt'. Did you mean 'text'?", $e->reason);
            Assert::same(strpos($unsaved, 'txt='), $e->offset, 'the error points at the prop');
        }
        $compiled = $project->compileFile($page);
        Assert::same(['Pt\E\Page\Page'], $compiled->componentNames);
        Assert::true(!is_dir("{$dir}/cache"), "the project's own cache is not touched");
    }

    // ---------------------------------------------------------------------------------------------

    /** @param array<string, string> $files */
    private function project(array $files): Project
    {
        return $this->projectWithDir($files)[0];
    }

    /** The graph Lyn Studio draws: props, what renders what (with the props passed), pages, layouts and contexts. */
    private function testComponentGraph(): void
    {
        $dir = $this->tempDir();
        self::write($dir, [
            'ui/Components/Card.lyn' => "<?php\nnamespace Pg\\Ui\\Components;\n\nfunction Card(string \$title, ?int \$count = 0, mixed \$children = null): mixed\n{\n    \$locale = \\Lyn\\Context::get('locale');\n    return <div><h2>{\$title}</h2>{\$children}</div>;\n}\n\nfunction Unused(): mixed { return <p>x</p>; }\n",
            'ui/Pages/Layout.lyn' => "<?php\nnamespace Pg\\Ui\\Pages;\n\nfunction Layout(mixed \$children = null): mixed\n{\n    \$cart = context('cart', []);\n    return <main><span>{count(\$cart)}</span>{\$children}</main>;\n}\n",
            'ui/Pages/Index.lyn' => "<?php\nnamespace Pg\\Ui\\Pages;\n\nuse function Pg\\Ui\\Components\\Card;\n\nfunction Index(): mixed\n{\n    \$cart = context('cart', []);\n    return (\n        <section>\n            <Card title=\"Cart\" count={count(\$cart)}>\n                <button onClick={() => \$cart[] = 1}>Add</button>\n            </Card>\n            {array_map(fn (\$i) => <Card title={\$i} />, [1, 2])}\n        </section>\n    );\n}\n",
            'app/boot.php' => "<?php\n\\Lyn\\Context::define('locale', fn () => 'en');\n",
            'lyn.json' => json_encode(['sources' => ['ui' => 'Pg\\Ui'], 'cache' => 'cache', 'bootstrap' => 'app/boot.php']),
        ]);
        $graph = Project::fromConfigFile("{$dir}/lyn.json")->graph();
        $byId = array_column($graph['components'], null, 'id');
        Assert::same([], $graph['problems']);
        $ids = array_keys($byId);
        sort($ids);
        Assert::same(['Pg\\Ui\\Components\\Card', 'Pg\\Ui\\Components\\Unused', 'Pg\\Ui\\Pages\\Index', 'Pg\\Ui\\Pages\\Layout'], $ids);

        $card = $byId['Pg\\Ui\\Components\\Card'];
        Assert::same('component', $card['kind']);
        Assert::same('ui/Components/Card.lyn', $card['file']);
        Assert::same(4, $card['line']);
        Assert::same([
            ['name' => 'title', 'type' => 'string', 'required' => true, 'default' => null],
            ['name' => 'count', 'type' => '?int', 'required' => false, 'default' => '0'],
            ['name' => 'children', 'type' => 'mixed', 'required' => false, 'default' => 'null'],
        ], $card['props']);
        Assert::same([['id' => 'server:locale', 'key' => 'locale', 'kind' => 'server', 'access' => 'read']], $card['contexts']);

        $index = $byId['Pg\\Ui\\Pages\\Index'];
        Assert::same('page', $index['kind']);
        Assert::same('/', $index['route']);
        Assert::same(['Pg\\Ui\\Pages\\Layout'], $index['layouts']);
        Assert::same([
            ['component' => 'Pg\\Ui\\Components\\Card', 'tag' => 'Card', 'props' => ['title', 'count', 'children'], 'line' => 11],
            ['component' => 'Pg\\Ui\\Components\\Card', 'tag' => 'Card', 'props' => ['title'], 'line' => 14],
        ], $index['renders'], 'tags inside {...} count too');
        Assert::same([['id' => 'client:cart', 'key' => 'cart', 'kind' => 'client', 'access' => 'write', 'variable' => '$cart']], $index['contexts'], 'a handler assigns to it');
        Assert::same('layout', $byId['Pg\\Ui\\Pages\\Layout']['kind']);
        Assert::same('read', $byId['Pg\\Ui\\Pages\\Layout']['contexts'][0]['access']);

        $contexts = array_column($graph['contexts'], null, 'id');
        Assert::same(['client:cart', 'server:locale'], array_keys($contexts));
        Assert::same('[]', $contexts['client:cart']['default']);
        Assert::same(['Pg\\Ui\\Pages\\Index'], $contexts['client:cart']['writers']);
        Assert::same(['Pg\\Ui\\Pages\\Index', 'Pg\\Ui\\Pages\\Layout'], $contexts['client:cart']['readers']);
        Assert::same(['app/boot.php'], $contexts['server:locale']['writers'], 'the bootstrap file sets it');
        Assert::same(['Pg\\Ui\\Components\\Card'], $contexts['server:locale']['readers']);

        // A broken file is reported and the rest is still drawn
        file_put_contents("{$dir}/ui/Components/Broken.lyn", "<?php\nnamespace Pg\\Ui\\Components;\nfunction Broken(): mixed { return <div>; }\n");
        $graph = Project::fromConfigFile("{$dir}/lyn.json")->graph();
        Assert::same(1, count($graph['problems']));
        Assert::same('ui/Components/Broken.lyn', $graph['problems'][0]['file']);
        Assert::same(4, count($graph['components']));
    }

    /**
     * @param array<string, string> $files
     * @return array{0: Project, 1: string}
     */
    private function projectWithDir(array $files): array
    {
        $dir = $this->tempDir();
        self::write($dir, $files);
        $roots = array_values(array_unique(array_map(static fn (string $f): string => $dir . '/' . explode('/', $f)[0], array_keys($files))));
        $roots = array_map(static fn (string $r): string => str_ends_with($r, '.lyn') ? dirname($r) : $r, $roots);
        return [new Project(array_values(array_unique($roots)), "{$dir}/cache", $dir), $dir];
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_project_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $this->dirs[] = $dir;
        return (string) realpath($dir);
    }

    /** @param array<string, string> $files */
    private static function write(string $dir, array $files): void
    {
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname("{$dir}/{$path}"))) {
                mkdir(dirname("{$dir}/{$path}"), 0777, true);
            }
            file_put_contents("{$dir}/{$path}", $contents);
        }
    }

    /**
     * @param list<CompileError> $errors
     * @return list<string>
     */
    private static function messages(array $errors): array
    {
        $out = array_map(static fn (CompileError $e): string => $e->getMessage(), $errors);
        sort($out);
        return $out;
    }

    /** @param list<string> $list */
    private static function sorted(array $list): array
    {
        sort($list);
        return $list;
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

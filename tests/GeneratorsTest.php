<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Cli\Scaffold;
use Lyn\Cli\UiScaffold;
use Lyn\Db\Db;
use Lyn\Dev\Profiler;
use Lyn\Dev\Studio;
use Lyn\Http\App;
use Lyn\Http\Request;
use Lyn\Project;

/**
 * `lyn make`, `lyn make:crud` and Studio's CRUD generator in projects of the standard layout and in older ones: the
 * folders and namespaces they use, the tables that are there already, and that the project still builds afterwards.
 */
final class GeneratorsTest
{
    /** @var list<string> a test each */
    public const CASES = [
        'makeUsesTheFoldersThatAreThere', 'makeInANewProject', 'crudUsesATableAsItIs', 'crudForATableItCannotUse', 'crudInTheConfiguredFolders',
        'crudWithoutAPagesFolder', 'crudKeepsTheProjectBuilding', 'crudWithTheDatabaseOfLynJson', 'namesPhpHasTaken',
    ];

    private string $dir = '';
    private string $ns = '';

    public function run(): void
    {
        foreach (self::CASES as $case) {
            $this->case($case);
        }
    }

    public function case(string $name): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/lyn_gen_' . bin2hex(random_bytes(5));
        $this->ns = 'Gn' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/ui', 0777, true);
        Db::reset();
        Auth::reset();
        try {
            $this->$name();
        } finally {
            Db::reset();
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /** @param array<string, mixed> $keys of lyn.json */
    private function project(array $keys = []): Project
    {
        $this->file('lyn.json', (string) json_encode($keys + ['sources' => ['ui' => $this->ns . '\Ui']]));
        return Project::fromConfigFile($this->dir . '/lyn.json');
    }

    private function file(string $path, string $contents): void
    {
        if (!is_dir(dirname("{$this->dir}/{$path}"))) {
            mkdir(dirname("{$this->dir}/{$path}"), 0777, true);
        }
        file_put_contents("{$this->dir}/{$path}", $contents);
    }

    /** @return array{0: int, 1: string} the exit code, and what it printed */
    private function lyn(string ...$args): array
    {
        exec(Assert::phpCommand() . ' ' . implode(' ', array_map(escapeshellarg(...), [dirname(__DIR__) . '/bin/lyn', ...$args])) . ' 2>&1', $out, $code);
        return [$code, implode("\n", $out)];
    }

    /** @return array<string, mixed> */
    private function studio(Project $project, array $body): array
    {
        $studio = new Studio($project, new Profiler($this->dir . '/profiler'));
        $answer = $studio->handle(new Request('POST', '/_lyn/studio/api/ui/crud', [], ['host' => 'localhost', 'x-lyn-studio' => '1'], (string) json_encode($body), [], '127.0.0.1'));
        return ['status' => $answer->status] + json_decode($answer->body, true);
    }

    /** @return list<string> */
    private static function names(string $dir): array
    {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }

    /** One folder whatever case it is typed in, and the namespace the project expects of it */
    private function makeUsesTheFoldersThatAreThere(): void
    {
        $project = $this->project();
        $ui = $this->dir . '/ui';
        mkdir($ui . '/components');
        mkdir($ui . '/Billing'); // a folder of their own
        foreach ([
            'components/Card' => ['components/Card.lyn', 'Components'],
            'Components/Badge' => ['components/Badge.lyn', 'Components'],
            'COMPONENTS/deep/Er' => ['components/deep/Er.lyn', 'Components\Deep'],
            'components\Deep\Est' => ['components/deep/Est.lyn', 'Components\Deep'],
            'billing/Invoice' => ['Billing/Invoice.lyn', 'Billing'],
            'Cart/LineItem' => ['Cart/LineItem.lyn', 'Cart'],
            'cart/Total' => ['Cart/Total.lyn', 'Cart'],
        ] as $typed => [$file, $namespace]) {
            Assert::same("{$ui}/{$file}", Scaffold::component($typed, $ui, $this->ns . '\Ui', false), $typed);
            Assert::contains("namespace {$this->ns}\\Ui\\{$namespace};\n", (string) file_get_contents("{$ui}/{$file}"), $typed);
        }
        Assert::same(['Billing', 'Cart', 'components'], self::names($ui), 'no second folder that differs only in case');
        Assert::same([], $project->check(), 'every file is where its namespace says');
        Assert::throws(static fn () => Scaffold::component('Components/Card', $ui, null, false), "{$ui}/components/Card.lyn already exists");

        // An older project keeps its folders
        rename($ui . '/components', $ui . '/tmp');
        rename($ui . '/tmp', $ui . '/Components');
        Assert::same("{$ui}/Components/Late.lyn", Scaffold::component('components/Late', $ui, $this->ns . '\Ui', true));
        Assert::same([], $project->check());

        [$code, $out] = $this->lyn('make', 'components/FromCli', $this->dir);
        Assert::same([0, 'Created ui/Components/FromCli.lyn'], [$code, $out]);
    }

    private function makeInANewProject(): void
    {
        $ui = $this->dir . '/ui';
        Assert::same("{$ui}/components/Card.lyn", Scaffold::component('Components/Card', $ui, 'App\Ui', false), 'the standard folders are lowercase');
        Assert::same("{$ui}/pages/About.lyn", Scaffold::component('Pages/About', $ui, 'App\Ui', false));
        Assert::same("{$ui}/Shop/Components/Price.lyn", Scaffold::component('Shop/Components/Price', $ui, 'App\Ui', false), 'a folder inside another is as it is typed');
        Assert::contains("namespace App\\Ui\\Pages;\n", (string) file_get_contents("{$ui}/pages/About.lyn"));
    }

    private function crudUsesATableAsItIs(): void
    {
        $project = $this->project();
        mkdir($this->dir . '/ui/pages');
        Db::connect('sqlite::memory:');
        foreach (['order_items', 'person', 'news', 'box', 'categories', 'Staff'] as $table) {
            Db::statement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, label TEXT NOT NULL, amount NUMERIC, \"odd name\" TEXT, created_at TEXT)");
        }
        foreach ([
            'order_items' => ['order_items', 'OrderItems', 'save_order_item'],
            'OrderItem' => ['order_items', 'OrderItems', 'save_order_item'],
            'person' => ['person', 'Person', 'save_person'],
            'Person' => ['person', 'Persons', 'save_person'],
            'news' => ['news', 'News', 'save_news'],
            'box' => ['box', 'Box', 'save_box'],
            'categories' => ['categories', 'Categories', 'save_category'],
            'Category' => ['categories', 'Categories', 'save_category'],
            'Staff' => ['Staff', 'Staff', 'save_staff'],
            ' news ' => ['news', 'News', 'save_news'],
        ] as $typed => [$table, $component, $save]) {
            $made = UiScaffold::generateCrud($typed, $this->dir . '/ui/pages', $this->ns . '\Ui\Pages', overwrite: true, project: $project);
            Assert::same([$table, "{$this->ns}\\Ui\\Pages\\{$component}"], [$made['table'], $made['component']], $typed);
            Assert::same([['label', 'string', true], ['amount', 'float', false]], array_map(static fn (array $f): array => [$f['name'], $f['type'], $f['required']], $made['fields']), 'its own columns, but the ones no query can name');
            Assert::contains("function {$save}(", (string) file_get_contents($made['path']));
            unlink($made['path']);
        }
        Assert::same(['Staff', 'box', 'categories', 'news', 'order_items', 'person'], \Lyn\Db\Schema::tables(), 'and no other table is made');
        // A table that isn't there yet gets the usual name
        Assert::same('invoices', UiScaffold::generateCrud('Invoice', $this->dir . '/ui/pages', $this->ns . '\Ui\Pages')['table']);
    }

    private function crudForATableItCannotUse(): void
    {
        $project = $this->project();
        mkdir($this->dir . '/ui/pages');
        Db::connect('sqlite::memory:');
        Db::statement('CREATE TABLE "order-items" (id INTEGER PRIMARY KEY, label TEXT)');
        Db::statement('CREATE TABLE codes (code TEXT, label TEXT)');
        foreach ([
            'order-items' => "The generator can't write a page for the table 'order-items'",
            'codes' => "The table 'codes' has no id column",
            'Code' => "The table 'codes' has no id column",
            '日本' => "Invalid model name: '日本'",
            '9lives' => "Invalid model name: '9lives'",
            '../../etc' => null,
            "x'); drop" => null,
        ] as $typed => $error) {
            $answer = $this->studio($project, ['model' => $typed]);
            if ($error !== null) {
                Assert::same(500, $answer['status'], $typed);
                Assert::contains($error, $answer['error']);
            }
        }
        // What was typed is only ever a name: everything it made is in the pages folder, and builds
        Assert::same(['Etcs.lyn', 'XDrops.lyn'], self::names($this->dir . '/ui/pages'));
        Assert::same([], $project->check());
        Assert::same(400, $this->studio($project, ['model' => '  '])['status']);
        Assert::same(422, $this->studio($project, ['model' => 'Task', 'fields' => ['a']])['status']);
    }

    private function crudInTheConfiguredFolders(): void
    {
        $this->file('ui/screens/Index.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Screens;\nfunction Index(): mixed { return <p>x</p>; }\n");
        $project = $this->project(['pages' => 'ui/screens', 'components' => 'ui/kit']);
        $answer = $this->studio($project, ['model' => 'Task', 'fields' => 'title:string,done:bool:nullable', 'virtual' => true, 'auth' => true]);
        Assert::same([200, 'ui/screens/Tasks.lyn', "{$this->ns}\\Ui\\Screens\\Tasks", 'tasks', '/tasks', 'VirtualList'], [$answer['status'], $answer['path'] ?? $answer['error'], $answer['component'], $answer['table'], $answer['route'], $answer['mode']]);
        Assert::same([$this->dir . '/ui/kit', $this->ns . '\Ui\Kit'], $project->componentsTarget());
        [$code, $out] = $this->lyn('make:crud', 'Note', $this->dir, '--fields=body:text');
        Assert::same(0, $code, $out);
        Assert::same(['Index.lyn', 'Notes.lyn', 'Tasks.lyn'], self::names($this->dir . '/ui/screens'));
        Assert::same(['screens'], self::names($this->dir . '/ui'));
        Assert::same([], $project->check());
        $again = $this->studio($project, ['model' => 'Task']);
        Assert::same(500, $again['status']);
        Assert::contains('CRUD page already exists', $again['error']);
        Assert::same(200, $this->studio($project, ['model' => 'Task', 'force' => true])['status']);
        // A folder list without namespace rules
        $this->file('src/x.lyn', "<?php\n");
        $this->file('lyn.json', '{"sources": ["src"]}');
        Assert::same([$this->dir . '/src/pages', 'Pages'], Project::fromConfigFile($this->dir . '/lyn.json')->pagesTarget());
    }

    /** The folder it makes is the standard one: ui/Pages would be a second one beside it on a case-sensitive disk */
    private function crudWithoutAPagesFolder(): void
    {
        $answer = $this->studio($this->project(), ['model' => 'Task', 'fields' => 'title:string']);
        Assert::same([200, 'ui/pages/Tasks.lyn', "{$this->ns}\\Ui\\Pages\\Tasks"], [$answer['status'], $answer['path'] ?? $answer['error'], $answer['component']]);
        Assert::same(['pages'], self::names($this->dir . '/ui'));
        $this->file('ui/pages/Old.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Pages;\nfunction Old(): mixed { return <p>old</p>; }\n");
        rename($this->dir . '/ui/pages', $this->dir . '/ui/tmp');
        rename($this->dir . '/ui/tmp', $this->dir . '/ui/Pages');
        Assert::same('ui/Pages/Notes.lyn', $this->studio($this->project(), ['model' => 'Note'])['path'] ?? null, 'an older project keeps its folder');
    }

    private function crudKeepsTheProjectBuilding(): void
    {
        $ns = $this->ns;
        $this->file('ui/pages/Board.lyn', "<?php\nnamespace {$ns}\\Ui\\Pages;\nfunction save_task(string \$title): bool { return true; }\nfunction Board(): mixed { return <p>board</p>; }\n");
        $this->file('ui/api/Notes.lyn', "<?php\nnamespace {$ns}\\Ui\\Api;\nuse Lyn\\Route;\n#[Route('/notes')]\nfunction NotePage(): mixed { return <p>notes</p>; }\n");
        $project = $this->project();
        Assert::same([], $project->check());

        // A helper it writes is another page's already
        $answer = $this->studio($project, ['model' => 'Task']);
        Assert::same(500, $answer['status'], (string) json_encode($answer));
        Assert::contains('save_task() (' . $ns . '\Ui\Pages\save_task) is already declared in ui/pages/Board.lyn', $answer['error']);
        // Another page has its URL
        $answer = $this->studio($project, ['model' => 'Note']);
        Assert::same(500, $answer['status'], (string) json_encode($answer));
        Assert::contains('The page would not work here, so it was not kept', $answer['error']);
        Assert::same(['Board.lyn'], self::names($this->dir . '/ui/pages'));
        Assert::same([], $project->check(), 'nothing is left behind');

        // --force puts the page that was there back
        $this->file('ui/pages/Plans.lyn', $mine = "<?php\nnamespace {$ns}\\Ui\\Pages;\n#[\\Lyn\\Route('/my-plans')]\nfunction Plans(): mixed { return <p>mine</p>; }\n");
        $this->file('ui/api/Plan.lyn', "<?php\nnamespace {$ns}\\Ui\\Api;\nuse Lyn\\Route;\n#[Route('/plans')]\nfunction PlanPage(): mixed { return <p>plans</p>; }\n");
        Assert::contains('was not kept', $this->studio($project, ['model' => 'Plan', 'force' => true])['error'] ?? '');
        Assert::same($mine, file_get_contents($this->dir . '/ui/pages/Plans.lyn'));
        Assert::same([], $project->check());

        // A project with a problem of its own elsewhere can still get pages
        $this->file('ui/pages/Broken.lyn', "<?php\nnamespace {$ns}\\Ui\\Pages;\nfunction Broken(): mixed { return <Nope />; }\n");
        Assert::same(200, $this->studio($project, ['model' => 'Invoice'])['status']);
        Assert::same(1, count($project->check()));
    }

    /** An app that has only lyn.json's "database": the generator reads its tables, and the page works */
    private function crudWithTheDatabaseOfLynJson(): void
    {
        $this->file('ui/pages/Index.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Pages;\nfunction Index(): mixed { return <p>home</p>; }\n");
        $project = $this->project(['database' => 'data/shop.sqlite']);
        mkdir($this->dir . '/data');
        $pdo = new \PDO('sqlite:' . $this->dir . '/data/shop.sqlite');
        $pdo->exec('CREATE TABLE staff (id INTEGER PRIMARY KEY, full_name TEXT NOT NULL)');
        $pdo->exec("INSERT INTO staff (full_name) VALUES ('Zoë \"☕\" </script>')");

        [$code, $out] = $this->lyn('make:crud', 'staff', $this->dir);
        Assert::same(0, $code, $out);
        Assert::contains('Table:     staff', $out);
        Assert::contains("'full_name'", (string) file_get_contents($this->dir . '/ui/pages/Staff.lyn'));
        unlink($this->dir . '/ui/pages/Staff.lyn');

        $app = (new App($project))->hot();
        $call = static fn (array $body): array => (array) json_decode($app->handle('POST', '/_lyn/studio/api/ui/crud', ['host' => 'localhost', 'x-lyn-studio' => '1', 'content-type' => 'application/json'], (string) json_encode($body))->body, true);
        $answer = $call(['model' => 'staff']);
        Assert::same(['staff', '/staff'], [$answer['table'] ?? $answer, $answer['route'] ?? null]);
        $page = $app->handle('GET', '/staff', ['host' => 'localhost']);
        Assert::same(200, $page->status);
        Assert::contains('Zoë &quot;☕&quot; &lt;/script&gt;', $page->body);
    }

    private function namesPhpHasTaken(): void
    {
        $project = $this->project();
        Db::connect('sqlite::memory:');
        Db::statement('CREATE TABLE list (id INTEGER PRIMARY KEY, label TEXT)');
        Db::table('list')->insert(['label' => 'first']);
        mkdir($this->dir . '/ui/pages');
        $answer = $this->studio($project, ['model' => 'list']);
        Assert::same([200, 'list', "{$this->ns}\\Ui\\Pages\\ListPage", '/list-page'], [$answer['status'], $answer['table'] ?? $answer['error'], $answer['component'], $answer['route']]);
        Assert::contains('first', (new App($project))->handle('GET', '/list-page', ['host' => 'localhost'])->body, 'PHP can load it');
    }
}

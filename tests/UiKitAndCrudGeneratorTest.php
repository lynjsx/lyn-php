<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\UiScaffold;
use Lyn\Db\Db;
use Lyn\Db\Model;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Http\App;
use Lyn\Project;
use Lyn\Ui\UiKit;
use RuntimeException;

final class UiKitAndCrudGeneratorTest
{
    public function run(): void
    {
        Db::reset();
        Db::connect('sqlite::memory:');
        Schema::create('gen_products', static function (Table $t): void {
            $t->id();
            $t->string('title');
            $t->float('price');
            $t->string('category');
        });
        Db::table('gen_products')->insert([
            ['title' => 'Espresso Machine', 'price' => 499.0, 'category' => 'Kitchen'],
            ['title' => 'Pour Over Kettle', 'price' => 79.5, 'category' => 'Kitchen'],
            ['title' => 'Desk Lamp', 'price' => 45.0, 'category' => 'Office'],
        ]);

        $dir = sys_get_temp_dir() . '/lyn_uikit_test_' . bin2hex(random_bytes(4));
        mkdir($dir . '/ui/Components', 0775, true);
        mkdir($dir . '/ui/Pages', 0775, true);
        file_put_contents($dir . '/lyn.json', json_encode([
            'sources' => ['ui' => 'KitApp\\Ui'],
            'cache' => '.lyn-cache',
            'pages' => 'ui/Pages',
        ]));

        try {
            // 1. Catalog & ui:add for all 4 shareable components with namespace rewriting
            $catalog = UiKit::catalog();
            Assert::same(4, count($catalog), '4 built-in shareable UI components');

            foreach (array_keys($catalog) as $name) {
                $path = UiKit::add($name, $dir . '/ui/Components', 'KitApp\\Ui\\Components');
                Assert::true(is_file($path), "UiKit::add created {$name}.lyn");
                Assert::contains('namespace KitApp\\Ui\\Components;', (string) file_get_contents($path), "{$name} namespace rewritten");
            }

            // 2. Export a component to a shareable .lyn-ui.json bundle & install into another namespace
            $bundlePath = $dir . '/dist/DataTable.lyn-ui.json';
            $bundle = UiKit::export($dir . '/ui/Components/DataTable.lyn', $bundlePath, [
                'name' => 'SharedTable',
                'version' => '1.2.0',
                'author' => 'lyn-community',
                'tags' => ['table', 'data'],
            ]);
            Assert::same(UiKit::SCHEMA, $bundle['schema'], 'bundle schema lyn-ui/v1');
            Assert::true(is_file($bundlePath), 'exported .lyn-ui.json');

            $installed = UiKit::install($bundlePath, $dir . '/ui/Components/Shared', 'KitApp\\Ui\\Components\\Shared');
            Assert::true(is_file($installed), 'UiKit::install wrote SharedTable.lyn');
            Assert::contains('namespace KitApp\\Ui\\Components\\Shared;', (string) file_get_contents($installed), 'UiKit::install rewrote namespace');

            // Security: rejects path traversal & bad schema
            $badSchema = false;
            try {
                UiKit::install('{"schema":"evil/v1","name":"../hack","source":"<?php"}', $dir . '/ui/Components');
            } catch (RuntimeException) {
                $badSchema = true;
            }
            Assert::true($badSchema, 'UiKit::install rejects invalid schema/path');

            // 3. Model-driven CRUD generator (Paginated DataTable mode)
            $crud = UiScaffold::generateCrud(
                GenProduct::class,
                $dir . '/ui/Pages',
                'KitApp\\Ui\\Pages',
            );
            Assert::same('gen_products', $crud['table'], 'introspected Model::tableName()');
            $fieldNames = array_map(static fn (array $f): string => $f['name'], $crud['fields']);
            Assert::same(['title', 'price', 'category'], $fieldNames, 'introspected $fillable and excluded $hidden');

            // 4. VirtualList CRUD generator mode
            $vCrud = UiScaffold::generateCrud(
                'Ticket',
                $dir . '/ui/Pages',
                'KitApp\\Ui\\Pages',
                fields: UiScaffold::parseFields('subject:string,priority:int,notes:string:nullable'),
                virtual: true,
            );
            Assert::true(is_file($vCrud['path']), 'generated VirtualList CRUD page');
            Assert::contains('onScroll', (string) file_get_contents($vCrud['path']), 'VirtualList CRUD uses onScroll windowing');

            // 5. Verify EVERY added UI component + generated CRUD page passes `lyn check` with 0 problems!
            $project = Project::fromConfigFile($dir . '/lyn.json');
            $problems = $project->check();
            Assert::same([], $problems, 'All UI kit components and generated CRUD pages have 0 compile errors');

            // 6. Render generated Paginated CRUD page end-to-end via App & test live server functions!
            $app = new App($project);
            $pageResp = $app->handle('GET', '/gen-products');
            Assert::same(200, $pageResp->status, 'Generated CRUD page renders HTTP 200');
            Assert::contains('Espresso Machine', $pageResp->body, 'Generated CRUD SSR shows DB records');
            Assert::contains('Desk Lamp', $pageResp->body, 'Generated CRUD SSR shows all seeded records');

            // Live RPC call: save_gen_product + list_gen_products search + delete_gen_product
            $saveResp = $app->handle('POST', '/_lyn/rpc', [
                'content-type' => 'application/json',
                'x-lyn-rpc' => '1',
            ], json_encode([
                'fn' => 'KitApp\\Ui\\Pages\\save_gen_product',
                'args' => [['title' => 'Mechanical Keyboard', 'price' => 129.0, 'category' => 'Office']],
            ]));
            Assert::same(200, $saveResp->status, 'Generated save RPC succeeds');
            $saved = json_decode($saveResp->body, true);
            Assert::true($saved['ok'], 'save_gen_product returned ok');
            $newId = (int) ($saved['result']['id'] ?? 0);
            Assert::true($newId > 0, 'new record inserted in SQLite');

            // Search via generated list RPC
            $listResp = $app->handle('POST', '/_lyn/rpc', [
                'content-type' => 'application/json',
                'x-lyn-rpc' => '1',
            ], json_encode([
                'fn' => 'KitApp\\Ui\\Pages\\list_gen_products',
                'args' => ['Keyboard', 'price', 'ASC', 1, 15],
            ]));
            $listed = json_decode($listResp->body, true);
            Assert::same(1, $listed['result']['total'] ?? 0, 'search filter matched 1 record');

            // A key column is only left out of the form when the database makes its value
            Db::statement('CREATE TABLE gen_seats (tenant_id INTEGER NOT NULL, id INTEGER NOT NULL, title TEXT, PRIMARY KEY (tenant_id, id))');
            Db::statement('CREATE TABLE gen_countries (id INTEGER, code TEXT PRIMARY KEY, name TEXT NOT NULL)');
            Db::statement('CREATE TABLE gen_counters (id INTEGER, counter_no INTEGER PRIMARY KEY, name TEXT)');
            Db::statement("CREATE TABLE gen_tokens (id INTEGER, token TEXT NOT NULL PRIMARY KEY DEFAULT (hex(randomblob(8))), name TEXT)");
            $introspect = new \ReflectionMethod(UiScaffold::class, 'introspect');
            foreach ([
                'gen_seats' => ['tenant_id' => true, 'title' => false],
                'gen_countries' => ['code' => true, 'name' => true],
                'gen_counters' => ['name' => false],
                'gen_tokens' => ['name' => false],
            ] as $table => $expected) {
                Assert::same($expected, array_column($introspect->invoke(null, $table, null)[3], 'required', 'name'), $table);
            }

            // Columns that hold secrets or rights are neither shown, nor asked for, nor sent to the browser
            Db::statement('CREATE TABLE gen_users (id INTEGER PRIMARY KEY, name TEXT, email TEXT NOT NULL, password_hash TEXT NOT NULL, remember_token TEXT, joined_by TEXT, footprint TEXT, role TEXT NOT NULL DEFAULT \'member\', is_admin INTEGER, otp_code TEXT)');
            Db::table('gen_users')->insert(['name' => 'Ada', 'email' => 'ada@example.com', 'password_hash' => '$2y$12$THEHASH', 'remember_token' => 'REMEMBERME']);
            $users = UiScaffold::generateCrud('gen_users', $dir . '/ui/Pages', 'KitApp\\Ui\\Pages', project: $project);
            Assert::same(['name', 'email', 'joined_by', 'footprint'], array_column($users['fields'], 'name'), 'the fields of the page');
            $source = (string) file_get_contents($users['path']);
            Assert::contains("// Left out, as they hold secrets or rights: password_hash (can't be empty), remember_token, role, is_admin, otp_code.\n", $source);
            Assert::contains('set it in save_gen_user()', $source);
            Assert::same([], $project->check(), 'the page with the comment compiles');
            $page = (new App($project))->handle('GET', '/gen-users');
            Assert::same(200, $page->status);
            Assert::contains('ada@example.com', $page->body);
            $rpc = static fn (string $fn, array $args): string => $app->handle('POST', '/_lyn/rpc', ['content-type' => 'application/json', 'x-lyn-rpc' => '1'],
                (string) json_encode(['fn' => 'KitApp\\Ui\\Pages\\' . $fn, 'args' => $args]))->body;
            $list = $rpc('list_gen_users', ['', 'id', 'ASC', 1, 15]);
            Assert::contains('ada@example.com', $list);
            $saved = $rpc('save_gen_user', [['id' => 1, 'name' => 'Ada L.', 'email' => 'ada@example.com', 'joined_by' => null, 'footprint' => 'small', 'password_hash' => 'mine', 'role' => 'admin']]);
            Assert::contains('Ada L.', $saved);
            foreach ([$page->body, $list, $saved] as $answer) {
                Assert::notContains('THEHASH', $answer, 'the hash stays on the server');
                Assert::notContains('REMEMBERME', $answer);
            }
            $row = Db::table('gen_users')->find(1);
            Assert::same(['$2y$12$THEHASH', 'member', 'small'], [$row['password_hash'], $row['role'], $row['footprint']], 'and nobody sets it, or a role, from here');

            $named = UiScaffold::generateCrud('gen_users', $dir . '/ui/Pages', 'KitApp\\Ui\\Pages', fields: UiScaffold::parseFields('email:email,remember_token:string'), overwrite: true, project: $project);
            Assert::same(['email', 'remember_token'], array_column($named['fields'], 'name'), 'what the developer names is on the page');
            Assert::notContains('Left out', (string) file_get_contents($named['path']));

            Db::statement('CREATE TABLE gen_keys (id INTEGER PRIMARY KEY, api_key TEXT, client_secret TEXT)');
            Assert::throws(static fn () => UiScaffold::generateCrud('gen_keys', $dir . '/ui/Pages', 'KitApp\\Ui\\Pages', project: $project), 'name the ones the page shows with --fields');
            Assert::same(['title', 'price'], array_column($introspect->invoke(null, GenSecretive::class, null)[3], 'name'), "a model's fillable columns, too");

            // Delete via generated delete RPC
            $delResp = $app->handle('POST', '/_lyn/rpc', [
                'content-type' => 'application/json',
                'x-lyn-rpc' => '1',
            ], json_encode([
                'fn' => 'KitApp\\Ui\\Pages\\delete_gen_product',
                'args' => [$newId],
            ]));
            $deleted = json_decode($delResp->body, true);
            Assert::same(true, $deleted['result'] ?? false, 'delete_gen_product removed record');
        } finally {
            self::rmDir($dir);
            Db::reset();
        }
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

final class GenProduct extends Model
{
    protected static array $fillable = ['title', 'price', 'category', 'secret_token'];
    protected static array $hidden = ['secret_token'];
    protected static array $casts = ['price' => 'float'];
}

final class GenSecretive extends Model
{
    protected static string $table = 'gen_products';
    protected static array $fillable = ['title', 'price', 'api_token'];
}

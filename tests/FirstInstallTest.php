<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Cli\Application;
use Lyn\Cli\AppScaffold;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Dev\ErrorPage;
use Lyn\Http\App;
use Lyn\Project;

/**
 * The first hour with Lyn, as the guides and the printed next steps say it: `lyn new` with each preset, signing up,
 * a page of `lyn make:crud`, migrations and what refuses to run. Everything happens in folders below the temp folder.
 */
final class FirstInstallTest
{
    private string $root = '';
    private string $cwd = '';
    private static string $namespace = 'App';
    private const CLIENT = ['content-type' => 'application/json', 'x-lyn-rpc' => '1'];

    public function run(): void
    {
        require_once __DIR__ . '/CliTest.php'; // StderrCapture
        $this->cwd = (string) getcwd();
        $this->root = sys_get_temp_dir() . '/lyn_first_' . bin2hex(random_bytes(5));
        mkdir($this->root);
        $this->root = (string) realpath($this->root);
        try {
            foreach (['nextSteps', 'secretsAndIgnored', 'signUp', 'ownProjects', 'api', 'guidePage', 'crud', 'crudAccess', 'crudRefusals', 'noSignIn',
                'migrationOrder', 'migrationsWait', 'refusals', 'noApp', 'generators', 'buildSaysWhatItIsFor', 'titles', 'cacheFolder',
                'builtIsProduction', 'movedApp', 'missingDriver', 'linkedCommand'] as $test) {
                $this->clean();
                $this->$test();
            }
        } finally {
            $this->clean();
            chdir($this->cwd);
            self::remove($this->root);
        }
    }

    private function clean(): void
    {
        chdir($this->root);
        Db::reset();
        Env::reset();
        Auth::reset();
        \Lyn\Auth\Session::reset();
        \Lyn\Auth\RateLimiter::reset();
    }

    private function nextSteps(): void
    {
        [$code, $out] = self::lyn('new', 'my shop');
        Assert::same(0, $code);
        $quoted = PHP_OS_FAMILY === 'Windows' ? '"my shop"' : "'my shop'";
        Assert::contains("Next steps:\n  cd {$quoted}\n  composer install\n  vendor/bin/lyn serve\n  Open http://127.0.0.1:8080 and http://127.0.0.1:8080/_lyn/studio\n  Make your account at http://127.0.0.1:8080/register\n", $out);
        Assert::contains("\n  cd plain\n", self::lyn('new', 'plain', '--minimal')[1]);
        $out = self::lyn('new', "it's", '--api')[1];
        Assert::contains("Open http://127.0.0.1:8080/api/items and", $out);
        Assert::contains(PHP_OS_FAMILY === 'Windows' ? "  cd \"it's\"\n" : "  cd 'it'\\''s'\n", $out);
        Assert::true(is_file("{$this->root}/it's/lyn.json"));
        // the printed line, in a shell
        if (PHP_OS_FAMILY !== 'Windows') {
            Assert::same("{$this->root}/my shop\n", shell_exec("cd 'my shop' && pwd -P"));
        }
        [$code, , $err] = self::lyn('new', 'plain');
        Assert::same(1, $code);
        Assert::contains('already exists and is not empty', $err);
        mkdir('git/.git', 0777, true);
        Assert::same(0, self::lyn('new', 'git')[0], 'a folder with .git alone is as good as empty');
    }

    private function secretsAndIgnored(): void
    {
        foreach (AppScaffold::PRESETS as $preset) {
            AppScaffold::createApp("s-{$preset}", $preset);
            if (PHP_OS_FAMILY !== 'Windows') {
                Assert::same('600', decoct(fileperms("s-{$preset}/.env") & 0777), $preset);
                Assert::same('0', decoct(fileperms("s-{$preset}/lyn.json") & 0111));
            }
            $ignored = file("s-{$preset}/.gitignore", FILE_IGNORE_NEW_LINES) ?: [];
            Assert::same([], array_diff(['.env', '.lyn-cache/', 'vendor/', 'dist/', 'build/', '*.sqlite'], $ignored), $preset);
        }
    }

    private function signUp(): void
    {
        $app = $this->app('auth');
        foreach (['/' => 200, '/login' => 200, '/register' => 200, '/dashboard' => 302] as $path => $status) {
            Assert::same($status, $app->handle('GET', $path)->status, $path);
        }
        Assert::same('/login', $app->handle('GET', '/dashboard')->headers['Location']);
        Assert::contains('href="/register"', $app->handle('GET', '/login')->body);

        Assert::same(422, self::call($app, 'register_user', 'Ann', 'ann@example.com', 'seven77')[0], 'a password of 7 characters');
        Assert::same([200, '/dashboard'], self::call($app, 'register_user', 'Ann', ' Ann@Example.com ', 'long enough'));
        $user = Db::table('users')->first();
        Assert::same(['ann@example.com', 'member'], [$user['email'], $user['role']]);
        Assert::true(Auth::verify('long enough', $user['password']) && $user['password'] !== 'long enough');
        Assert::contains('ann@example.com', $app->handle('GET', '/dashboard')->body);
        Assert::contains('/dashboard', $app->handle('GET', '/')->body);

        Assert::same([200, '/'], self::call($app, 'sign_out'));
        Assert::same(302, $app->handle('GET', '/dashboard')->status);
        Assert::same(422, self::call($app, 'register_user', 'Eve', 'ANN@example.com', 'long enough')[0], 'one account for an address');
        Assert::same(1, Db::table('users')->count());
        Assert::same(401, self::call($app, 'sign_in', 'ann@example.com', 'wrong')[0]);
        Assert::same(401, self::call($app, 'sign_in', 'nobody@example.com', 'wrong')[0]);
        Assert::same([200, '/dashboard'], self::call($app, 'sign_in', 'Ann@example.com', 'long enough'));

        // limited tries
        for ($i = 0, $status = 0; $i < 12 && $status !== 429; $i++) {
            $status = self::call($app, 'sign_in', 'ann@example.com', 'wrong')[0];
        }
        Assert::same(429, $status);

        // an address without an account is answered as late as one with: one hash each. The fastest of a few tries in turns,
        // in new processes, as PHP answers requests
        $code = '$t = hrtime(true); \Lyn\Auth::attempt(["email" => getenv("WHO"), "password" => "wrong"]); echo (hrtime(true) - $t) / 1e6;';
        $best = ['ann@example.com' => INF, 'nobody@example.com' => INF];
        for ($i = 0; $i < 6; $i++) {
            foreach ($best as $email => $ms) {
                $best[$email] = min($ms, (float) self::php('auth', $code, "WHO={$email}"));
            }
        }
        [$known, $unknown] = array_values($best);
        Assert::true($known > 0 && $unknown > $known * 0.55 && $unknown < $known * 1.6, "known {$known} ms, unknown {$unknown} ms");
    }

    private function ownProjects(): void
    {
        $app = $this->app('saas', 'saas');
        foreach (['/projects', '/settings', '/dashboard'] as $path) {
            $answer = $app->handle('GET', $path);
            Assert::same([302, '/login'], [$answer->status, $answer->headers['Location'] ?? ''], $path);
        }
        Assert::same(401, self::call($app, 'addProject', 'Theirs', 'free')[0]);
        Assert::same(0, Db::table('projects')->count());
        Assert::throws(static fn () => \FirstSaas\Ui\Pages\fetchProjects(), 'Unauthenticated');

        self::call($app, 'register_user', 'Ann', 'ann@example.com', 'long enough');
        [$status, $items] = self::call($app, 'addProject', "Ann's", 'pro');
        Assert::same([200, 1, "Ann's"], [$status, count($items), $items[0]['name']]);
        Assert::same(422, self::call($app, 'addProject', '  ', 'pro')[0]);
        Assert::same(422, self::call($app, 'addProject', 'x', 'gratis')[0]);
        Assert::contains('Ann&#039;s', $app->handle('GET', '/projects')->body);

        self::call($app, 'sign_out');
        self::call($app, 'register_user', 'Bob', 'bob@example.com', 'long enough');
        Assert::notContains('Ann&#039;s', $app->handle('GET', '/projects')->body);
        [, $items] = self::call($app, 'addProject', "Bob's", 'free');
        Assert::same(["Bob's"], array_column($items, 'name'), 'only their own');
        Assert::same(200, $app->handle('GET', '/settings')->status);
    }

    private function api(): void
    {
        $app = $this->app('json', 'api');
        $ask = static function (string $method, string $path, ?array $body = null) use ($app): array {
            $answer = $app->handle($method, $path, ['content-type' => 'application/json', 'accept' => 'application/json'], $body === null ? '' : (string) json_encode($body));
            return [$answer->status, json_decode($answer->body, true)];
        };
        Assert::same([200, true], [$ask('GET', '/api/health')[0], $ask('GET', '/api/health')[1]['ok']]);
        Assert::same([200, ['items' => []]], $ask('GET', '/api/items'));
        Assert::same([200, ['ok' => true, 'id' => 1]], $ask('POST', '/api/items', ['title' => 'First']));
        Assert::same(422, $ask('POST', '/api/items', ['title' => 'x'])[0]);
        Assert::same('First', $ask('GET', '/api/items')[1]['items'][0]['title']);
        Assert::same([200, ['ok' => true, 'deleted' => 1]], $ask('DELETE', '/api/items/1'));
        Assert::same([200, ['items' => []]], $ask('GET', '/api/items'));
    }

    /** The guide's first page, pasted over the one of each preset with pages. */
    private function guidePage(): void
    {
        $guide = (string) file_get_contents(dirname(__DIR__) . '/docs/getting-started.md');
        Assert::same(1, preg_match('/```php\n(<\?php\nnamespace App\\\\Ui\\\\Pages;.*?)```/s', $guide, $m));
        foreach (['minimal', 'default', 'saas', 'api'] as $preset) {
            $this->clean();
            AppScaffold::createApp("guide-{$preset}", $preset);
            file_put_contents("guide-{$preset}/ui/pages/Index.lyn", $m[1]);
            [$code, , $err] = self::lyn('check', "guide-{$preset}");
            Assert::same([0, 1], [$code, substr_count($err, 'No problems')], $preset . $err);
        }
        // (one page of one name in this process: its functions are PHP functions)
        $out = self::php('guide-minimal', '$r = $app->handle("GET", "/"); echo $r->status, $r->body;');
        Assert::contains('200<!DOCTYPE html>', $out);
        Assert::contains('<title>Hello, Lyn</title>', $out);
        Assert::contains('-->stranger<!--', $out);
        Assert::same(1, substr_count($out, '<html'), 'one document');
    }

    private function crud(): void
    {
        self::create('crud');
        chdir('crud');
        [$code, $out] = self::lyn('make:crud', 'Product', '--fields=name:string,price:float,sold:bool,left:int,notes:text:nullable,created_at:string');
        Assert::same(0, $code);
        $files = glob('database/migrations/*_create_products_table.php') ?: [];
        Assert::same(1, count($files));
        Assert::contains("Migration: {$files[0]}", $out);
        Assert::same(1, preg_match("/\nNext steps:\n  (\S+) migrate\n  \\1 serve\n  Open http:\/\/127\.0\.0\.1:8080\/products\n/", $out, $m), $out);
        Assert::contains('Whoever is signed in may open the page and change its rows: sign up at http://127.0.0.1:8080/register.', $out);
        $migration = (string) file_get_contents($files[0]);
        foreach (["string('name');", "float('price');", "boolean('sold');", "integer('left');", "text('notes')->nullable();"] as $column) {
            Assert::contains('$t->' . $column, $migration);
        }
        Assert::notContains("'created_at'", $migration);

        // the printed steps
        if (PHP_OS_FAMILY !== 'Windows') {
            $run = (string) shell_exec(escapeshellarg(Assert::php()) . ' ' . $m[1] . ' migrate 2>&1');
            Assert::contains('Migrated: ' . basename($files[0]), $run);
        } else {
            self::lyn('migrate');
        }
        $app = App::fromConfig('lyn.json');
        Assert::same([302, '/login'], [$app->handle('GET', '/products')->status, $app->handle('GET', '/products')->headers['Location']]);
        foreach (['list_products' => [], 'save_product' => [['name' => 'Tea', 'price' => 2]], 'delete_product' => [1]] as $function => $args) {
            Assert::same(401, self::call($app, $function, ...$args)[0], $function);
        }
        self::call($app, 'register_user', 'Ann', 'ann@example.com', 'long enough');
        [$status, $row] = self::call($app, 'save_product', ['name' => 'Tea', 'price' => 2.5, 'sold' => true, 'left' => 3, 'created_at' => '2026-12-24']);
        Assert::same([200, 'Tea'], [$status, $row['name'] ?? $row]);
        Assert::contains('Tea', $app->handle('GET', '/products')->body);
        // a second page for a table that is there writes no migration
        Assert::notContains('Migration:', self::lyn('make:crud', 'Product', '--force')[1]);
    }

    private function crudAccess(): void
    {
        self::create('access');
        chdir('access');
        [$code, , $err] = self::lyn('make:crud', 'User');
        Assert::same(1, $code);
        Assert::contains("create_users_table.php makes the table 'users': run `lyn migrate` first", $err);
        self::lyn('migrate');
        [$code, $out] = self::lyn('make:crud', 'User');
        Assert::same(0, $code);
        Assert::contains('Only an account with the role admin may open the page: sign up at http://127.0.0.1:8080/register, then give your account the role:', $out);
        $page = (string) file_get_contents('ui/pages/Users.lyn');
        Assert::same(4, substr_count($page, "#[Auth('admin')]\n"), 'the page and its three functions');

        // the way in, as it is printed
        Assert::same(1, preg_match("/^  (php -r '.*') you@example\.com$/m", $out, $m));
        $app = App::fromConfig('lyn.json');
        self::call($app, 'register_user', 'Ann', 'ann@example.com', 'long enough');
        Assert::same(403, $app->handle('GET', '/users')->status);
        Assert::same(403, self::call($app, 'list_users')[0]);
        mkdir('vendor');
        file_put_contents('vendor/autoload.php', '<?php require_once ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . "; \\Lyn\\Autoloader::register();\n");
        if (PHP_OS_FAMILY !== 'Windows') {
            Assert::same("1 account changed\n", shell_exec(escapeshellarg(Assert::php()) . substr($m[1], 3) . ' ann@example.com'));
            Auth::startRequest();
            Auth::clearCache();
            Assert::same(200, $app->handle('GET', '/users')->status);
        }

        [$code, $out] = self::lyn('make:crud', 'User', '--public', '--force');
        Assert::same(0, $code);
        Assert::contains('Everybody may open the page', $out);
        Assert::notContains('#[Auth', (string) file_get_contents('ui/pages/Users.lyn'));
        self::lyn('make:crud', 'Tea', '--fields=name:string');
        Assert::same(4, substr_count((string) file_get_contents('ui/pages/Teas.lyn'), "#[Auth]\n"), '--auth is what it does by itself');
        Assert::same(0, self::lyn('make:crud', 'Tea', '--fields=name:string', '--auth', '--force')[0]);
        Assert::same(1, count(glob('database/migrations/*_create_teas_table.php') ?: []), 'one migration, though the page was made twice');
    }

    private function crudRefusals(): void
    {
        AppScaffold::createApp('refuse');
        chdir('refuse');
        $before = self::tree('.');
        foreach ([['--fields=name:blob', "Unknown type 'blob' for the field name. There are: string, text"], ['--fields=name:string:maybe', "not 'maybe'"],
            ['--colour=red', 'Unknown option --colour for `lyn make:crud`. It takes --fields, --virtual, --auth, --public, --force'], ] as [$flag, $why]) {
            [$code, , $err] = self::lyn('make:crud', 'Tea', $flag);
            Assert::same(1, $code);
            Assert::contains($why, $err);
        }
        Assert::contains('give one of them', self::lyn('make:crud', 'Tea', '--auth', '--public')[2]);
        Assert::same($before, self::tree('.'), 'nothing was written');
        self::lyn('make:model', 'Order', '-m');
        Assert::same(1, count(glob('database/migrations/*_create_orders_table.php') ?: []));
        Assert::contains('run `lyn migrate` first', self::lyn('make:crud', 'Order')[2]);
        Assert::same(0, self::lyn('make:crud', 'Order', '--fields=code:string')[0]);
        Assert::same(1, count(glob('database/migrations/*_create_orders_table.php') ?: []));
    }

    private function noSignIn(): void
    {
        AppScaffold::createApp('mini', 'minimal');
        chdir('mini');
        [$code, $out] = self::lyn('make:crud', 'Tea', '--fields=name:string');
        Assert::same(0, $code);
        Assert::contains('this app has no sign-in page yet (/login)', $out);
        Assert::contains('--public --force', $out);
        [, $out] = self::lyn('make:crud', 'Tea', '--fields=name:string', '--public', '--force');
        Assert::contains('Everybody may open the page', $out);
        self::lyn('migrate');
        Assert::contains('200', self::php('.', '$r = $app->handle("GET", "/teas"); echo $r->status;'));
    }

    private function migrationOrder(): void
    {
        $dir = $this->root . '/m';
        $zone = date_default_timezone_get();
        try {
            date_default_timezone_set('Asia/Singapore');
            $a = basename(AppScaffold::createMigration('create_notes', $dir));
            $b = basename(AppScaffold::createMigration('add_color_to_notes', $dir));
            Assert::true(abs(time() - (int) gmmktime(...array_map(intval(...), [substr($a, 11, 2), substr($a, 13, 2), substr($a, 15, 2), substr($a, 5, 2), substr($a, 8, 2), substr($a, 0, 4)]))) < 10, "in UTC: {$a}");
        } finally {
            date_default_timezone_set($zone);
        }
        Assert::true($a < $b, "{$a} runs before {$b}");
        touch("{$dir}/2099_12_31_235959_late.sql");
        Assert::same('2100_01_01_000000', AppScaffold::migrationStamp($dir), 'a second after the newest');
        Assert::same('1970_01_01_000005', AppScaffold::migrationStamp($this->root . '/none', 5));
        unlink("{$dir}/2099_12_31_235959_late.sql");

        // adding a column and taking it back leaves the table
        Db::connect('sqlite::memory:');
        $migrator = new \Lyn\Db\Migrator($dir);
        $migrator->migrate();
        Assert::true(in_array('color', array_column(Schema::columns('notes'), 'name'), true));
        Db::table(\Lyn\Db\Migrator::TABLE)->where('migration', $b)->update(['batch' => 2]);
        Assert::same([$b], $migrator->rollback());
        Assert::same(['id', 'created_at', 'updated_at'], array_column(Schema::columns('notes'), 'name'));
    }

    /** What the bootstrap migrates waits in commands, so rolling back isn't undone by the next one. */
    private function migrationsWait(): void
    {
        self::create('waits');
        chdir('waits');
        $name = '2026_01_01_000001_create_users_table.php';
        $lyn = static fn (string $command): string => (string) shell_exec(escapeshellarg(Assert::php()) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/lyn') . " {$command} 2>&1");
        Assert::contains("[pending] {$name}", $lyn('migrate:status'));
        Assert::contains("Migrated: {$name}", $lyn('migrate'));
        Assert::contains("Rolled back: {$name}", $lyn('migrate:rollback'));
        Assert::contains("[pending] {$name}", $lyn('migrate:status'));
        Assert::contains('No failed jobs', $lyn('queue:failed'));
        Assert::contains("[pending] {$name}", $lyn('migrate:status'));
        App::fromConfig('lyn.json')->handle('GET', '/');
        Assert::contains("[ran    ] {$name}", $lyn('migrate:status'), 'the app that is served migrates');
    }

    private function refusals(): void
    {
        foreach ([['new', 'p2', '--blog'], ['new', 'p2', '-x'], ['serve', '--prot=1'], ['check', '--fix'], ['ui:list', '--all'], ['version', '--long']] as $args) {
            [$code, $out, $err] = self::lyn(...$args);
            Assert::same([1, ''], [$code, $out], implode(' ', $args));
            Assert::contains('Unknown option -', $err);
            Assert::same(1, substr_count($err, "\n"), 'one line');
        }
        Assert::true(!file_exists('p2'));
        Assert::contains('It takes none', self::lyn('clear', '--all')[2]);
        Assert::notContains('studio', self::lyn('schedule:run', '--now')[2]);
        [$code, , $err] = self::lyn('nosuch');
        Assert::same([1, 1], [$code, substr_count($err, "\n")]);
        Assert::contains('Unknown command: nosuch. There are: new, ', $err);
        Assert::contains('Usage:', self::lyn('new', '--help')[1]);
        Assert::contains('Lyn PHP', self::lyn('-V')[1]);
        Assert::same(0, self::lyn('new', 'spaced', '--preset', 'minimal', '--ext', 'lphp')[0]);
        Assert::true(is_file('spaced/ui/pages/Index.lphp'));
    }

    private function noApp(): void
    {
        mkdir('empty/below', 0777, true);
        chdir('empty');
        $here = str_replace('/', DIRECTORY_SEPARATOR, (string) getcwd());
        foreach (['check', 'serve', 'build', 'list', 'cache', 'clear', 'migrate', 'migrate:rollback', 'migrate:status', 'make:page X', 'make:component X',
            'make X', 'make:migration x', 'make:crud X', 'make:model X', 'ui:add DataTable', 'queue:failed'] as $command) {
            [$code, , $err] = self::lyn(...explode(' ', $command));
            Assert::same([1, "[lyn] Error: There is no lyn.json in {$here} or above: lyn new my-app makes an app\n"], [$code, $err], $command);
        }
        foreach (['check .', 'serve .', 'migrate below'] as $command) {
            Assert::contains('There is no lyn.json in', self::lyn(...explode(' ', $command))[2], $command);
        }
        Assert::contains('Not found: nowhere', self::lyn('migrate', 'nowhere')[2]);
        Assert::contains('Not found: nowhere', self::lyn('check', 'nowhere')[2]);
        Assert::same(['.', '..', 'below'], scandir('.'), 'and nothing was made');
        // a folder with components needs no lyn.json
        file_put_contents('below/One.lyn', "<?php\nfunction FirstOne(): mixed { return <p>1</p>; }\n");
        Assert::same(0, self::lyn('check', '.')[0]);
    }

    private function generators(): void
    {
        AppScaffold::createApp('gen', 'minimal');
        chdir('gen');
        [$code, $out] = self::lyn('make:page', 'Reports/MonthlySales');
        Assert::same(0, $code);
        Assert::contains('Created ui/pages/Reports/MonthlySales.lyn', $out);
        Assert::contains('http://127.0.0.1:8080/reports/monthly-sales', $out);
        Assert::contains("Page::title('Monthly Sales');", (string) file_get_contents('ui/pages/Reports/MonthlySales.lyn'));
        self::lyn('make:component', 'Card');
        self::lyn('make:component', 'components/Forms/Field', '--island');
        self::lyn('make', 'Billing/Invoice');
        Assert::true(is_file('ui/components/Card.lyn') && is_file('ui/components/Forms/Field.lyn') && is_file('ui/Billing/Invoice.lyn'));
        [$code, $out] = self::lyn('ui:add', '--all');
        Assert::same([0, 4], [$code, substr_count($out, 'Added UI component')]);
        [$code, $out] = self::lyn('ui:add', '--all');
        Assert::same([0, 4], [$code, substr_count($out, 'Kept ')]);
        Assert::same(4, substr_count(self::lyn('ui:add', '--all', '--force')[1], 'Added UI component'));
        Assert::same(0, self::lyn('check')[0]);
        foreach (['make:page', 'make:component', 'make', 'ui:add'] as $command) {
            [$code, , $err] = self::lyn($command);
            Assert::same(1, $code);
            Assert::contains("Usage: lyn {$command} ", $err);
        }
    }

    private function buildSaysWhatItIsFor(): void
    {
        AppScaffold::createApp('b', 'minimal');
        chdir('b');
        [$code, , $err] = self::lyn('build');
        Assert::same(1, $code);
        Assert::contains('none named App here', $err);
        Assert::contains('vendor/bin/lyn cache, vendor/bin/lyn migrate', $err);
        Assert::true(!is_dir('dist'));
    }

    private function titles(): void
    {
        mkdir('Corner Shop/ui/pages', 0777, true);
        file_put_contents('Corner Shop/ui/pages/Index.lyn', "<?php\nnamespace TitleT\\Pages;\nfunction Index(): mixed { return <p>1</p>; }\n");
        $title = function (string $json, string $env = ''): string {
            Env::reset();
            file_put_contents('Corner Shop/lyn.json', $json);
            file_put_contents('Corner Shop/.env', $env);
            Env::load('Corner Shop/.env');
            return Project::fromConfigFile($this->root . '/Corner Shop/lyn.json')->title();
        };
        Assert::same('Corner Shop', $title('{"sources": {"ui": "TitleT"}}'));
        Assert::same('From env', $title('{"sources": {"ui": "TitleT"}}', "APP_NAME=\"From env\"\n"));
        Assert::same('A <b>', $title('{"name": "A <b>", "sources": {"ui": "TitleT"}}', "APP_NAME=x\n"));
        Assert::contains('<title>A &lt;b&gt;</title>', App::fromConfig($this->root . '/Corner Shop/lyn.json')->handle('GET', '/')->body);
    }

    private function cacheFolder(): void
    {
        AppScaffold::createApp('cached', 'minimal');
        self::lyn('check', 'cached');
        Assert::same("*\n", file_get_contents('cached/.lyn-cache/.gitignore'));
        // one of the app's own folders gets nothing
        mkdir('own/ui/pages', 0777, true);
        file_put_contents('own/lyn.json', '{"sources": {"ui": "OwnT"}, "cache": "."}');
        self::lyn('check', 'own');
        Assert::true(!is_file('own/.gitignore') && is_dir('own/compiled'));
    }

    private function builtIsProduction(): void
    {
        AppScaffold::createApp('built', 'minimal');
        unlink('built/.env');
        $stage = 'echo \Lyn\Config\Env::isProduction() ? "production" : "development";';
        Assert::same('development', self::php('built', $stage));
        self::lyn('cache', 'built');
        Assert::same('production', self::php('built', $stage));
        Assert::same('development', self::php('built', $stage, 'APP_ENV=local'), 'what is set counts');
        Assert::same('development', self::php('built', $stage, '', '\Lyn\Dev\ErrorPage::startRequest();'), 'lyn serve is for development');
        self::lyn('clear', 'built');
        Assert::same('development', self::php('built', $stage));
    }

    private function movedApp(): void
    {
        AppScaffold::createApp('here', 'minimal');
        self::lyn('check', 'here');
        $render = 'echo $app->handle("GET", "/")->body;';
        Assert::contains('Welcome to Here', self::php('here', $render));
        rename('here/.env', 'here/.env.off');
        Assert::contains('Welcome to Here', self::php('here', $render), 'its name without .env');
        rename('here/.env.off', 'here/.env');
        rename('here', 'there');
        file_put_contents('there/ui/pages/Index.lyn', str_replace('Welcome to', 'Moved to', (string) file_get_contents('there/ui/pages/Index.lyn')));
        Assert::contains('Moved to Here', self::php('there', $render));
        self::lyn('cache', 'there');
        rename('there', 'server');
        Assert::contains('Moved to Here', self::php('server', $render), 'a frozen cache too');
    }

    private function missingDriver(): void
    {
        $why = new \ReflectionMethod(Db::class, 'missingDriver');
        $e = new \PDOException('could not find driver');
        Assert::same(null, $why->invoke(null, 'sqlite::memory:', $e), 'the driver is there: another error');
        Assert::same(null, $why->invoke(null, 'odbc:x', $e));
        foreach (['mysql' => 'php-mysql', 'pgsql' => 'php-pgsql'] as $driver => $package) {
            if (!in_array($driver, \PDO::getAvailableDrivers(), true)) {
                Assert::contains("sudo apt install {$package}", $why->invoke(null, "{$driver}:host=x", $e)->getMessage());
            }
        }
    }

    /** ln -s .../bin/lyn ~/.local/bin/lyn, and then its plain name in what is printed. */
    private function linkedCommand(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        mkdir('bin');
        mkdir('home');
        symlink(dirname(__DIR__) . '/bin/lyn', 'bin/lyn');
        AppScaffold::createApp('linked', 'minimal');
        $run = fn (string $path): string => (string) shell_exec('cd linked && HOME=' . escapeshellarg($this->root . '/home') . ' PATH=' . escapeshellarg($path . ':' . getenv('PATH'))
            . ' lyn make:page About' . bin2hex(random_bytes(2)) . ' 2>&1');
        Assert::contains('once `lyn serve` runs', $run($this->root . '/bin'));
        Assert::same(['.', '..'], scandir('home'), 'nothing in the home folder');
        // another program of that name comes first: the whole path
        mkdir('other');
        file_put_contents('other/lyn', "#!/bin/sh\n");
        chmod('other/lyn', 0755);
        $path = getenv('PATH');
        putenv('PATH=' . $this->root . '/other:' . $path);
        try {
            chdir('linked');
            Assert::contains(dirname(__DIR__) . '/bin/lyn', self::lyn('make:page', 'Contact')[1]);
            mkdir('vendor/bin', 0777, true);
            touch('vendor/bin/lyn');
            Assert::contains('once `vendor/bin/lyn serve` runs', self::lyn('make:page', 'Imprint')[1]);
        } finally {
            putenv('PATH=' . $path);
        }
    }

    /** A new app of that preset, in this process: with a namespace of its own, as other tests load new apps too. */
    private function app(string $name, string $preset = 'default'): App
    {
        self::create($name, $preset);
        return App::fromConfig("{$this->root}/{$name}/lyn.json");
    }

    private static function create(string $name, string $preset = 'default'): void
    {
        AppScaffold::createApp($name, $preset);
        self::$namespace = 'First' . ucfirst($name);
        foreach (self::tree($name) as $file) {
            $code = (string) file_get_contents($file);
            $own = preg_replace('/(?<![\\w\\\\])App(?=\\\\)/', self::$namespace, $code);
            if ($own !== $code) {
                file_put_contents($file, $own);
            }
        }
    }

    /** @return array{0: int, 1: mixed} the status, and the result or the error */
    private static function call(App $app, string $function, mixed ...$args): array
    {
        $answer = $app->handle('POST', '/_lyn/rpc', self::CLIENT, (string) json_encode(['fn' => self::$namespace . "\\Ui\\Pages\\{$function}", 'args' => $args]));
        $body = json_decode($answer->body, true);
        return [$answer->status, $body['result'] ?? $body['error'] ?? null];
    }

    /** Runs code with $app, the app in that folder, in a PHP of its own. */
    private static function php(string $dir, string $code, string $env = '', string $before = ''): string
    {
        $script = 'require ' . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . "; \\Lyn\\Autoloader::register(); {$before} \$app = \\Lyn\\Http\\App::fromConfig("
            . var_export((string) realpath($dir) . '/lyn.json', true) . "); {$code}";
        if ($env !== '') {
            $script = "putenv('{$env}'); {$script}";
        }
        $file = $dir . '/.run-' . bin2hex(random_bytes(3)) . '.php';
        file_put_contents($file, "<?php {$script}");
        try {
            return (string) shell_exec(escapeshellarg(Assert::php()) . ' ' . escapeshellarg($file) . ' 2>&1');
        } finally {
            unlink($file);
        }
    }

    /** @return array{0: int, 1: string, 2: string} exit code, output, errors */
    private static function lyn(string ...$args): array
    {
        $stderr = StderrCapture::start();
        ob_start();
        try {
            $code = (new Application())->run(['lyn', ...$args]);
        } finally {
            $out = (string) ob_get_clean();
            $err = StderrCapture::stop($stderr);
        }
        return [$code, $out, $err];
    }

    /** @return list<string> */
    private static function tree(string $dir): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!str_contains((string) $file, '.lyn-cache')) {
                $out[] = (string) $file;
            }
        }
        sort($out);
        return $out;
    }

    private static function remove(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? @rmdir((string) $file) : @unlink((string) $file);
        }
        @rmdir($dir);
    }
}

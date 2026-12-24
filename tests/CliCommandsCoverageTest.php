<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\AppScaffold;
use Lyn\Cli\Application;
use Lyn\Cli\UiScaffold;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Model;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Queue\Queue;
use Lyn\Runtime\Loader;
use Lyn\Schedule\Schedule;

/**
 * In-process coverage for all remaining CLI commands in Lyn\Cli\Application
 * (new, make:model, make:crud, make:migration, ui:*, migrate*, queue:*, schedule:*, split:plan, serve --split/--service/--host)
 * plus UiScaffold and AppScaffold edge cases.
 */
final class CliCommandsCoverageTest
{
    /** @var list<string> */
    private array $dirs = [];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    public function run(): void
    {
        require_once __DIR__ . '/CliTest.php';

        $cwd = (string) getcwd();
        foreach (['LYN_HMR_BIN', 'LYN_SERVICE', 'LYN_SPLIT_SERVICES', 'INTERNAL_SERVICE_KEY', \Lyn\Dev\Studio::HOSTS_ENV] as $k) {
            $this->savedEnv[$k] = getenv($k);
        }

        try {
            $this->testAppScaffoldAndNew();
            $this->testMakeModelAndMigration();
            $this->testUiScaffoldAndMakeCrud();
            $this->testUiCommands();
            $this->testMigrateCommands();
            $this->testQueueCommands();
            $this->testScheduleCommands();
            $this->testSplitPlanAndServeSplitAndService();
        } finally {
            chdir($cwd);
            foreach ($this->savedEnv as $k => $v) {
                putenv($v === false ? $k : "{$k}={$v}");
            }
            Env::reset();
            Db::reset();
            Queue::reset();
            Schedule::reset();
            Loader::use(null);
            if (function_exists('pcntl_signal')) {
                pcntl_signal(SIGINT, SIG_DFL);
                pcntl_signal(SIGTERM, SIG_DFL);
            }
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    private function testAppScaffoldAndNew(): void
    {
        $root = $this->tempDir();

        // Missing directory arg
        [$code, , $err] = self::lyn('new');
        Assert::same(1, $code);
        Assert::contains('Usage: lyn new', $err);

        // All presets via flags
        [$code, $out] = self::lyn('new', "{$root}/app-default");
        Assert::same(0, $code);
        Assert::contains('(default preset)', $out);

        [$code, $out] = self::lyn('new', "{$root}/app-min", '--minimal');
        Assert::same(0, $code);
        Assert::contains('(minimal preset)', $out);

        [$code, $out] = self::lyn('new', "{$root}/app-api", '--api');
        Assert::same(0, $code);
        Assert::contains('(api preset)', $out);

        [$code, $out] = self::lyn('new', "{$root}/app-saas", '--saas');
        Assert::same(0, $code);
        Assert::contains('(saas preset)', $out);

        [$code, $out] = self::lyn('new', "{$root}/app-preset", '--preset=minimal');
        Assert::same(0, $code);
        Assert::contains('(minimal preset)', $out);

        // composer.json makes `composer install` enough
        $composer = json_decode((string) file_get_contents("{$root}/app-saas/composer.json"), true);
        Assert::true(preg_match('/^(\^\d+\.\d+|\*)$/', $composer['require']['lynjsx/lyn-php']) === 1);
        Assert::same(['App\\' => 'app/'], $composer['autoload']['psr-4']);

        // A folder where composer or git ran first: their files stay, and .env is ignored there too
        mkdir("{$root}/after/vendor", 0777, true);
        file_put_contents("{$root}/after/composer.json", '{"name":"mine/app"}');
        file_put_contents("{$root}/after/.gitignore", "node_modules/\nvendor/\n");
        AppScaffold::createApp("{$root}/after");
        Assert::same('{"name":"mine/app"}', file_get_contents("{$root}/after/composer.json"));
        $ignored = file("{$root}/after/.gitignore", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        Assert::true(in_array('node_modules/', $ignored, true) && in_array('.env', $ignored, true));
        Assert::same(1, count(array_keys($ignored, 'vendor/', true)));

        // AppScaffold errors: unknown preset, non-empty target, invalid migration/model names, existing model
        Assert::throws(fn () => AppScaffold::createApp("{$root}/bad", 'nope'), 'Unknown starter preset');
        Assert::throws(fn () => AppScaffold::createApp("{$root}/app-min", 'minimal'), 'already exists and is not empty');
        Assert::throws(fn () => AppScaffold::createMigration('!!!', "{$root}/migs"), 'Invalid migration name');
        Assert::throws(fn () => AppScaffold::createModel('123Bad', "{$root}/models"), 'Invalid model name');

        $mPath = AppScaffold::createModel('Invoice', "{$root}/models");
        Assert::true(is_file($mPath));
        Assert::throws(fn () => AppScaffold::createModel('Invoice', "{$root}/models"), 'Model already exists');
    }

    private function testMakeModelAndMigration(): void
    {
        $proj = $this->makeDbProject();

        [$code, , $err] = self::lyn('make:model');
        Assert::same(1, $code);
        Assert::contains('Usage: lyn make:model', $err);

        [$code, $out] = self::lyn('make:model', 'BlogPost', $proj, '--migration');
        Assert::same(0, $code);
        Assert::contains('Created model:', $out);
        Assert::contains('Created migration:', $out);
        Assert::true(is_file("{$proj}/app/Models/BlogPost.php"));

        [$code, , $err] = self::lyn('make:migration');
        Assert::same(1, $code);
        Assert::contains('Usage: lyn make:migration', $err);

        [$code, $out] = self::lyn('make:migration', 'add_slug_column', $proj);
        Assert::same(0, $code);
        Assert::contains('Created migration:', $out);

        // Outside an app there is nothing to make it in
        $plain = $this->tempDir();
        file_put_contents("{$plain}/Solo.lyn", "<?php\nfunction CliSoloM(): mixed { return <p>x</p>; }\n");
        chdir($plain);
        [$code, , $err] = self::lyn('make:migration', 'standalone_mig', "{$plain}/Solo.lyn");
        Assert::same([1, ['.', '..', 'Solo.lyn']], [$code, scandir($plain)]);
        Assert::contains('There is no lyn.json in ' . str_replace('/', DIRECTORY_SEPARATOR, $plain) . ' or above', $err);
    }

    private function testUiScaffoldAndMakeCrud(): void
    {
        // parseFields edge cases: empty segment, id skipped, email type
        $parsed = UiScaffold::parseFields(' , id:int, email:email, title:string:nullable ');
        Assert::same(2, count($parsed));
        Assert::same('email', $parsed[0]['type']);
        Assert::same(false, $parsed[1]['required']);

        // Invalid model name
        $dir = $this->tempDir();
        Assert::throws(fn () => UiScaffold::generateCrud('123Invalid', "{$dir}/Pages", 'App\\Ui\\Pages'), 'Invalid model name');

        // Auto-create pagesDir + default fallback fields (no DB table) + pluralize 'y' -> 'ies' & ending in 's'
        $cat = UiScaffold::generateCrud('Category', "{$dir}/auto/Pages", 'App\\Ui\\Pages', fields: null);
        Assert::same('categories', $cat['table']);
        Assert::true(is_file($cat['path']));
        // Overwrite guard
        Assert::throws(fn () => UiScaffold::generateCrud('Category', "{$dir}/auto/Pages", 'App\\Ui\\Pages'), 'already exists');

        $news = UiScaffold::generateCrud('News', "{$dir}/auto/Pages", 'App\\Ui\\Pages', fields: [['name' => 'contact', 'type' => 'email', 'label' => 'Contact', 'required' => true]]);
        Assert::same('news', $news['table']);
        Assert::contains("'email'", (string) file_get_contents($news['path']));

        // DB introspection: (1) Model subclass with empty $fillable, (2) plain table name without Model class
        Db::reset();
        Db::connect('sqlite::memory:');
        Schema::create('cli_widgets', static function (Table $t): void {
            $t->id();
            $t->string('title');
            $t->integer('qty');
            $t->float('price');
            $t->boolean('active');
            $t->text('secret_token')->nullable();
            $t->timestamps();
        });
        Db::statement('CREATE TABLE cli_plain_items (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT NOT NULL, rank INTEGER NOT NULL, weight REAL NOT NULL, enabled BOOLEAN NOT NULL)');

        $fromModel = UiScaffold::generateCrud(CliWidgetModel::class, "{$dir}/db/Pages", 'App\\Ui\\Pages');
        Assert::same('cli_widgets', $fromModel['table']);
        $modelCode = (string) file_get_contents($fromModel['path']);
        Assert::contains("'qty'", $modelCode);
        Assert::contains("'price'", $modelCode);
        Assert::contains("'active'", $modelCode);
        Assert::notContains("'secret_token'", $modelCode);

        $fromTable = UiScaffold::generateCrud('CliPlainItem', "{$dir}/db/Pages", 'App\\Ui\\Pages');
        Assert::same('cli_plain_items', $fromTable['table']);
        Assert::contains("'weight'", (string) file_get_contents($fromTable['path']));

        Db::reset();

        // CLI make:crud: usage, inside project, and outside project with --virtual --auth --force
        [$code, , $err] = self::lyn('make:crud');
        Assert::same(1, $code);
        Assert::contains('Usage: lyn make:crud', $err);

        $proj = $this->makeDbProject();
        [$code, $out] = self::lyn('make:crud', 'Product', $proj, '--fields=name:string,price:float,email:email', '--virtual', '--auth', '--force');
        Assert::same(0, $code);
        Assert::contains('Generated CRUD page:', $out);
        Assert::contains('VirtualList', $out);

        $outside = $this->tempDir();
        file_put_contents("{$outside}/Solo.lyn", "<?php\nfunction CliSoloC(): mixed { return <p>x</p>; }\n");
        chdir($outside);
        [$code, , $err] = self::lyn('make:crud', 'Note', "{$outside}/Solo.lyn", '--fields=body:text');
        Assert::same([1, ['.', '..', 'Solo.lyn']], [$code, scandir($outside)]);
        Assert::contains('There is no lyn.json in ' . str_replace('/', DIRECTORY_SEPARATOR, $outside) . ' or above', $err);
    }

    private function testUiCommands(): void
    {
        $proj = $this->makeDbProject();

        [$code, $out] = self::lyn('ui:list');
        Assert::same(0, $code);
        Assert::contains('Shareable Lyn UI Components', $out);
        Assert::contains('DataTable', $out);

        [$code, , $err] = self::lyn('ui:add');
        Assert::same(1, $code);
        Assert::contains('Usage: lyn ui:add', $err);

        [$code, $out] = self::lyn('ui:add', 'Pagination', $proj, '--force');
        Assert::same(0, $code);
        Assert::contains('Added UI component:', $out);
        Assert::true(is_file("{$proj}/ui/components/Pagination.lyn"));

        // Outside project fallback for componentsTarget()
        $outside = $this->tempDir();
        file_put_contents("{$outside}/Solo.lyn", "<?php\nfunction CliSoloU(): mixed { return <p>x</p>; }\n");
        chdir($outside);
        [$code, $out] = self::lyn('ui:add', 'Pagination', "{$outside}/Solo.lyn");
        Assert::same(0, $code);
        Assert::contains('App\\Ui\\Components', $out);

        [$code, , $err] = self::lyn('ui:export');
        Assert::same(1, $code);
        Assert::contains('Usage: lyn ui:export', $err);

        $bundlePath = "{$proj}/dist/Pagination.lyn-ui.json";
        [$code, $out] = self::lyn(
            'ui:export',
            "{$proj}/ui/components/Pagination.lyn",
            "--out={$bundlePath}",
            '--name=MyPager',
            '--version=1.2.3',
            '--author=Test',
            '--description=Pager',
            '--tags=nav,pager',
        );
        Assert::same(0, $code);
        Assert::contains('Exported shareable UI bundle:', $out);
        Assert::true(is_file($bundlePath));

        [$code, , $err] = self::lyn('ui:install');
        Assert::same(1, $code);
        Assert::contains('Usage: lyn ui:install', $err);

        // The project it comes from has that component already: a second one would break its build
        [$code, , $err] = self::lyn('ui:install', $bundlePath, $proj, '--force');
        Assert::same(1, $code);
        Assert::contains('is already declared in ui/components/Pagination.lyn', $err);
        Assert::true(!file_exists("{$proj}/ui/components/MyPager.lyn"));

        [$code, $out] = self::lyn('ui:install', $bundlePath, $this->makeDbProject(), '--force');
        Assert::same(0, $code);
        Assert::contains('Installed UI component:', $out);
    }

    private function testMigrateCommands(): void
    {
        $proj = $this->makeDbProject();
        Db::reset();

        // Empty status, empty migrate, empty rollback
        [$code, $out] = self::lyn('migrate:status', $proj);
        Assert::same(0, $code);
        Assert::contains('No migrations found.', $out);

        [$code, $out] = self::lyn('migrate', $proj);
        Assert::same(0, $code);
        Assert::contains('Nothing to migrate.', $out);

        [$code, $out] = self::lyn('migrate:rollback', $proj);
        Assert::same(0, $code);
        Assert::contains('Nothing to roll back.', $out);

        // Add a real migration, check status -> migrate -> status -> rollback
        $migFile = "{$proj}/database/migrations/2026_01_01_000001_create_cli_notes.php";
        @mkdir(dirname($migFile), 0775, true);
        file_put_contents($migFile, <<<'PHP'
            <?php
            use Lyn\Db\Schema;
            use Lyn\Db\Table;
            return [
                'up' => static function (): void {
                    Schema::create('cli_notes', static function (Table $t): void {
                        $t->id();
                        $t->string('title');
                    });
                },
                'down' => static function (): void {
                    Schema::dropIfExists('cli_notes');
                },
            ];
            PHP);

        [$code, $out] = self::lyn('migrate:status', $proj);
        Assert::same(0, $code);
        Assert::contains('pending', $out);

        [$code, $out] = self::lyn('migrate', $proj);
        Assert::same(0, $code);
        Assert::contains('Migrated:', $out);

        [$code, $out] = self::lyn('migrate:status', $proj);
        Assert::same(0, $code);
        Assert::contains('batch 1', $out);

        [$code, $out] = self::lyn('migrate:rollback', $proj, '--steps=1');
        Assert::same(0, $code);
        Assert::contains('Rolled back:', $out);
    }

    private function testQueueCommands(): void
    {
        $proj = $this->makeDbProject();
        Db::reset();
        Queue::reset();

        // First call boots DB from project bootstrap
        [$code, $out] = self::lyn('queue:failed', $proj);
        Assert::same(0, $code);
        Assert::contains('No failed jobs.', $out);

        // Register a working job and a failing job
        $ran = [];
        Queue::register('cli_ok', static function (array $p) use (&$ran): void {
            $ran[] = $p['v'] ?? null;
        });
        Queue::register('cli_fail', static function (): void {
            throw new \RuntimeException('job exploded');
        });
        Queue::dispatch('cli_ok', ['v' => 42], queue: 'emails');
        Queue::dispatch('cli_fail', [], queue: 'default', maxAttempts: 1);

        // queue:status with active queues
        [$code, $out] = self::lyn('queue:status', $proj);
        Assert::same(0, $code);
        Assert::contains('Lyn Queue Status:', $out);
        Assert::contains('emails', $out);

        // queue:work --once on emails
        [$code, $out] = self::lyn('queue:work', $proj, '--queue=emails', '--once', '--sleep=10', '--lease=30');
        Assert::same(0, $code);
        Assert::contains('Processed 1 job(s)', $out);
        Assert::same([42], $ran);

        // queue:work --stop-when-empty on default (causes cli_fail to fail)
        [$code, $out] = self::lyn('queue:work', $proj, '--queue=default', '--stop-when-empty', '--sleep=10');
        Assert::same(0, $code);
        Assert::contains('Processed 1 job(s)', $out);

        // queue:failed now lists the failure
        [$code, $out] = self::lyn('queue:failed', $proj);
        Assert::same(0, $code);
        Assert::contains('cli_fail', $out);
        Assert::contains('job exploded', $out);

        // queue:retry usage error, by ID, and all
        [$code, , $err] = self::lyn('queue:retry');
        Assert::same(1, $code);
        Assert::contains('Usage: lyn queue:retry', $err);

        $failedRows = Queue::failed(10);
        $fid = (int) $failedRows[0]['id'];
        [$code, $out] = self::lyn('queue:retry', (string) $fid, $proj);
        Assert::same(0, $code);
        Assert::contains("Re-queued failed job #{$fid}", $out);

        // Fail another one and test retry all
        Queue::dispatch('cli_fail', [], queue: 'default', maxAttempts: 1);
        self::lyn('queue:work', $proj, '--queue=default', '--stop-when-empty', '--sleep=10');
        [$code, $out] = self::lyn('queue:retry', 'all', $proj);
        Assert::same(0, $code);
        Assert::contains('Re-queued', $out);
    }

    private function testScheduleCommands(): void
    {
        $proj = $this->makeDbProject();
        $emptyDir = $this->tempDir();
        Schedule::reset();

        // Without lyn.json in cwd & no tasks registered
        chdir($emptyDir);
        [$code, $out] = self::lyn('schedule:list');
        Assert::same(0, $code);
        Assert::contains('No scheduled tasks registered.', $out);

        [$code, $out] = self::lyn('schedule:run');
        Assert::same(0, $code);
        Assert::contains('No scheduled tasks are due.', $out);

        // Register ok, failing, and locked (skipped_lock) tasks + boot from project
        $lockDir = $this->tempDir();
        Schedule::setLockDir($lockDir);
        Schedule::call(static fn () => null, 'cli_ok_task')->everyMinute()->withoutOverlapping()->description('Healthy task');
        Schedule::call(static function (): void {
            throw new \RuntimeException('sched boom');
        }, 'cli_fail_task')->everyMinute();
        Schedule::call(static fn () => null, 'cli_locked_task')->everyMinute()->withoutOverlapping();

        // Hold lock for cli_locked_task so it triggers skipped_lock
        $lockFile = $lockDir . '/' . sha1('cli_locked_task') . '.lock';
        $fh = fopen($lockFile, 'c+b');
        Assert::true($fh !== false);
        Assert::true(flock($fh, LOCK_EX | LOCK_NB));

        try {
            [$code, $out] = self::lyn('schedule:list', $proj);
            Assert::same(0, $code);
            Assert::contains('cli_ok_task', $out);
            Assert::contains('[no-overlap]', $out);
            Assert::contains('Healthy task', $out);

            // One that is never due and one that can't be read don't hide those after them
            foreach (['0 0 31 2 *' => 'no run date', 'not a cron' => 'not a cron'] as $expression => $why) {
                Schedule::reset();
                Schedule::setLockDir($lockDir);
                Schedule::call(static fn () => null, 'cli_odd_task')->expression = $expression;
                Schedule::call(static fn () => null, 'cli_after_it')->everyMinute();
                [$code, $out] = self::lyn('schedule:list', $proj);
                Assert::same(0, $code);
                Assert::same(1, preg_match('/cli_odd_task +next: never \(.*' . $why . '.*\)\n.*cli_after_it/', $out), $out);
            }
            Schedule::reset();
            Schedule::setLockDir($lockDir);
            Schedule::call(static fn () => null, 'cli_ok_task')->everyMinute()->withoutOverlapping();
            Schedule::call(static function (): void {
                throw new \RuntimeException('sched boom');
            }, 'cli_fail_task')->everyMinute();
            Schedule::call(static fn () => null, 'cli_locked_task')->everyMinute()->withoutOverlapping();

            [$code, $out, $err] = self::lyn('schedule:run', $proj);
            Assert::same(1, $code);
            Assert::contains('[OK]   cli_ok_task', $out);
            Assert::contains('[SKIP] cli_locked_task', $out);
            Assert::contains('[FAIL] cli_fail_task', $err);

            [$code, $out] = self::lyn('schedule:work', $proj, '--once');
            Assert::same(0, $code);
            Assert::contains('cli_ok_task', $out);
            Assert::contains('sched boom', $out);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
            Schedule::reset();
        }
    }

    private function testSplitPlanAndServeSplitAndService(): void
    {
        // split:plan on a single file (no project) -> error
        $singleDir = $this->tempDir();
        file_put_contents("{$singleDir}/Solo.lyn", "<?php\nfunction CliSplitSolo(): mixed { return <p>hi</p>; }\n");
        [$code, , $err] = self::lyn('split:plan', "{$singleDir}/Solo.lyn");
        Assert::same(1, $code);
        Assert::contains('split:plan requires a Lyn project', $err);

        // Project without #[Service]
        $noSvc = $this->tempDir();
        @mkdir("{$noSvc}/ui/Pages", 0775, true);
        file_put_contents("{$noSvc}/lyn.json", '{"sources": {"ui": "CliNoSvc\\\\Ui"}}');
        file_put_contents("{$noSvc}/ui/Pages/Index.lyn", "<?php\nnamespace CliNoSvc\\Ui\\Pages;\nfunction Index(): mixed { return <h1>hi</h1>; }\n");
        [$code, $out] = self::lyn('split:plan', $noSvc);
        Assert::same(0, $code);
        Assert::contains("No #[Service('name')] server functions found", $out);

        // Project WITH #[Service('billing')]
        $svcProj = $this->tempDir();
        @mkdir("{$svcProj}/ui/Pages", 0775, true);
        @mkdir("{$svcProj}/public", 0775, true);
        file_put_contents("{$svcProj}/lyn.json", '{"sources": {"ui": "CliSvcP\\\\Ui"}}');
        file_put_contents("{$svcProj}/ui/Pages/Index.lyn", <<<'PHP'
            <?php
            namespace CliSvcP\Ui\Pages;
            use Lyn\Service;
            #[Service('billing')]
            function charge_card(int $cents): array { return ['charged' => $cents]; }
            function Index(): mixed { $n = state(0); return <button onClick={() => charge_card($n)}>{$n}</button>; }
            PHP);

        [$code, $out] = self::lyn('split:plan', $svcProj, '--port=8100', '--replicas=2', '--host=127.0.0.1');
        Assert::same(0, $code);
        Assert::contains('Discovered services (1):', $out);
        Assert::contains('LYN_SERVICE=billing', $out);
        Assert::contains('LYN_SPLIT_SERVICES=', $out);

        // serve with --host=<hostname> (triggers Studio HOSTS_ENV), --service=billing (warns no key), --split (no services & with services)
        putenv('LYN_HMR_BIN=' . $svcProj . '/missing-hmr');
        putenv('INTERNAL_SERVICE_KEY');
        Env::reset();

        // --host=dev.local (non-IP) + --service=billing
        [$code, $out, $err] = self::lyn('serve', $svcProj, '--host=dev.local', '--port=99999', '--service=billing');
        Assert::same(1, $code);
        Assert::contains("Lyn service node 'billing' starting", $out);
        Assert::contains('INTERNAL_SERVICE_KEY is not set', $err);
        Assert::contains('dev.local', (string) getenv(\Lyn\Dev\Studio::HOSTS_ENV));

        // --split on project with no #[Service]
        [$code, $out] = self::lyn('serve', $noSvc, '--port=99999', '--split');
        Assert::same(1, $code);
        Assert::contains('running in single-process mode', $out);

        // --split on project WITH #[Service('billing')]: spawns worker then tears down when gateway fails on port 99999
        putenv('INTERNAL_SERVICE_KEY');
        Env::reset();
        [$code, $out] = self::lyn('serve', $svcProj, '--port=99999', '--split', '--replicas=1');
        Assert::same(1, $code);
        Assert::contains('Lyn split cluster:', $out);
        Assert::contains('billing', $out);
    }

    private function makeDbProject(): string
    {
        $dir = $this->tempDir();
        @mkdir("{$dir}/ui/Pages", 0775, true);
        $dbPath = "{$dir}/app.sqlite";
        file_put_contents("{$dir}/lyn.json", json_encode([
            'sources' => ['ui' => 'CliDbP\\Ui'],
            'bootstrap' => 'bootstrap.php',
        ]));
        file_put_contents("{$dir}/bootstrap.php", "<?php\n\\Lyn\\Db\\Db::connect('sqlite:" . addslashes($dbPath) . "');\n");
        file_put_contents("{$dir}/ui/Pages/Index.lyn", "<?php\nnamespace CliDbP\\Ui\\Pages;\nfunction Index(): mixed { return <h1>DB</h1>; }\n");
        return $dir;
    }

    /** @return array{0: int, 1: string, 2: string} */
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

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_clicov_' . bin2hex(random_bytes(5));
        mkdir($dir, 0775, true);
        $dir = (string) realpath($dir);
        $this->dirs[] = $dir;
        return $dir;
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

final class CliWidgetModel extends Model
{
    protected static string $table = 'cli_widgets';
    protected static array $fillable = [];
    protected static array $hidden = ['secret_token'];
}

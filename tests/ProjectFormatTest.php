<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\AppScaffold;
use Lyn\Cli\Application;
use Lyn\Db\Db;
use Lyn\Http\App;
use Lyn\Project;
use Lyn\Runtime\Loader;

/**
 * The standard project format every Lyn port shares (docs/project-structure.md): the lyn.json keys, the
 * lowercase folders, older projects that keep working, and what `lyn new` writes for each preset.
 */
final class ProjectFormatTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        require_once __DIR__ . '/CliTest.php'; // StderrCapture
        try {
            $this->everyStandardKey();
            $this->defaultsWhenKeysAreLeftOut();
            $this->sourcesDefaultToUi();
            $this->olderProjectsKeepWorking();
            $this->badValues();
            $this->lowercaseFoldersWithStudlyNamespaces();
            $this->databaseKeyConnectsLazily();
            $this->cliUsesTheKeys();
            $this->scaffoldWritesTheStandardLayout();
        } finally {
            Loader::use(null);
            Db::reset();
            foreach ($this->dirs as $dir) {
                self::rmdir($dir);
            }
        }
    }

    private function everyStandardKey(): void
    {
        $dir = $this->dir([
            'lyn.json' => (string) json_encode([
                'name' => 'My app',
                'sources' => ['ui' => 'Pf\\Ui'],
                'pages' => 'ui/pages',
                'components' => 'ui/components',
                'extension' => 'lyn',
                'public' => 'public',
                'cache' => '.lyn-cache',
                'navigation' => 'mpa',
                'bootstrap' => 'app/boot.php',
                'database' => 'database/app.sqlite',
                'migrations' => 'database/migrations',
                'port' => 8080,
            ]),
            'app/boot.php' => "<?php\n",
            'ui/pages/Index.lyn' => "<?php\nnamespace Pf\\Ui\\Pages;\nfunction Index(): mixed { return <h1>home</h1>; }\n",
            'ui/components/Card.lyn' => "<?php\nnamespace Pf\\Ui\\Components;\nfunction Card(): mixed { return <p>card</p>; }\n",
            'public/robots.txt' => '',
            'database/migrations/.gitkeep' => '',
        ]);
        $project = Project::fromConfigFile("{$dir}/lyn.json");
        Assert::same('My app', $project->name());
        Assert::same(["{$dir}/ui" => 'Pf\\Ui'], $project->sources());
        Assert::same("{$dir}/ui/pages", $project->pagesDir());
        Assert::same("{$dir}/ui/components", $project->componentsDir());
        Assert::same('Pf\\Ui\\Components', $project->componentsNamespace());
        Assert::same("{$dir}/public", $project->publicDir());
        Assert::same("{$dir}/.lyn-cache", $project->cacheDir());
        Assert::same('ssr', $project->navigation(), '"mpa" is lyn-php\'s "ssr"');
        Assert::same("{$dir}/database/app.sqlite", $project->databasePath());
        Assert::same("{$dir}/database/migrations", $project->migrationsDir());
        Assert::same(8080, $project->port());
        Assert::same([], $project->check());
        Assert::same(['/'], array_map(static fn ($r): string => $r->path, $project->routes()->all()));

        // withCache() keeps every key
        $copy = $project->withCache("{$dir}/other-cache");
        Assert::same(['My app', 8080, "{$dir}/database/app.sqlite", "{$dir}/ui/components"],
            [$copy->name(), $copy->port(), $copy->databasePath(), $copy->componentsDir()]);

        // Paths may be absolute; a port may be written as a string of digits; a configured folder that doesn't
        // exist yet is still the folder (tools create it)
        $abs = $this->dir([
            'lyn.json' => (string) json_encode(['sources' => ['src'], 'components' => "{$dir}/elsewhere", 'migrations' => "{$dir}/m", 'port' => '9001']),
            'src/A.lyn' => "<?php\nfunction PfA(): mixed { return <p>a</p>; }\n",
        ]);
        $project = Project::fromConfigFile("{$abs}/lyn.json");
        Assert::same("{$dir}/elsewhere", $project->componentsDir());
        Assert::same(null, $project->componentsNamespace(), 'a folder outside the sources has no namespace');
        Assert::same("{$dir}/m", $project->migrationsDir());
        Assert::same(9001, $project->port());
    }

    private function defaultsWhenKeysAreLeftOut(): void
    {
        $dir = $this->dir([
            'lyn.json' => '{"sources": {"ui": "Pd\\\\Ui"}}',
            'ui/pages/Index.lyn' => "<?php\nnamespace Pd\\Ui\\Pages;\nfunction Index(): mixed { return <h1>home</h1>; }\n",
            'ui/components/Card.lyn' => "<?php\nnamespace Pd\\Ui\\Components;\nfunction Card(): mixed { return <p>card</p>; }\n",
        ]);
        $project = Project::fromConfigFile("{$dir}/lyn.json");
        Assert::same(null, $project->name());
        Assert::same("{$dir}/ui/pages", $project->pagesDir(), 'ui/pages without "pages"');
        Assert::same("{$dir}/ui/components", $project->componentsDir(), 'ui/components without "components"');
        Assert::same('Pd\\Ui\\Components', $project->componentsNamespace());
        Assert::same(null, $project->publicDir(), 'no public/ folder');
        Assert::same(null, $project->databasePath());
        Assert::same("{$dir}/database/migrations", $project->migrationsDir());
        Assert::same(null, $project->port());
        Assert::same('spa', $project->navigation());

        mkdir("{$dir}/public");
        Assert::same("{$dir}/public", Project::fromConfigFile("{$dir}/lyn.json")->publicDir(), 'public/ when it exists');

        // A project built in code has the same defaults
        $built = new Project(["{$dir}/ui" => 'Pd\\Ui'], "{$dir}/cache", $dir);
        Assert::same(["{$dir}/database/migrations", null, null], [$built->migrationsDir(), $built->port(), $built->name()]);
        $plain = new Project(["{$dir}/ui"], "{$dir}/cache", $dir);
        Assert::same(null, $plain->componentsNamespace(), 'sources without a namespace rule');
        Assert::same(null, (new Project([], "{$dir}/cache", $dir))->componentsDir(), 'no sources, no components folder');
    }

    private function sourcesDefaultToUi(): void
    {
        $dir = $this->dir([
            'lyn.json' => '{"name": "No sources"}',
            'ui/pages/Index.lyn' => "<?php\nnamespace App\\Ui\\Pages;\nfunction Index(): mixed { return <h1>home</h1>; }\n",
        ]);
        $project = Project::fromConfigFile("{$dir}/lyn.json");
        Assert::same(["{$dir}/ui" => 'App\\Ui'], $project->sources(), 'ui/ => App\\Ui');
        Assert::same([], $project->check());

        $empty = $this->dir(['lyn.json' => '{}', 'ui/pages/.gitkeep' => '']);
        Assert::same(["{$empty}/ui" => 'App\\Ui'], Project::fromConfigFile("{$empty}/lyn.json")->sources(), '{} with a ui/ folder');
    }

    /** Projects made before the standard format: ui/Pages, ui/Components, "ssr", no new keys. */
    private function olderProjectsKeepWorking(): void
    {
        $dir = $this->dir([
            'lyn.json' => '{"sources": {"ui": "Po\\\\Ui"}, "cache": "cache", "pages": "ui/Pages", "navigation": "ssr"}',
            'ui/Pages/Index.lyn' => "<?php\nnamespace Po\\Ui\\Pages;\nuse function Po\\Ui\\Components\\Card;\nfunction Index(): mixed { return <Card />; }\n",
            'ui/Components/Card.lyn' => "<?php\nnamespace Po\\Ui\\Components;\nfunction Card(): mixed { return <p>card</p>; }\n",
        ]);
        $project = Project::fromConfigFile("{$dir}/lyn.json");
        Assert::same("{$dir}/ui/Pages", $project->pagesDir());
        Assert::same("{$dir}/ui/Components", $project->componentsDir(), 'ui/Components, its name as on disk');
        Assert::same('Po\\Ui\\Components', $project->componentsNamespace());
        Assert::same('ssr', $project->navigation());
        Assert::same("{$dir}/cache", $project->cacheDir());
        Assert::same([], $project->check());
        Assert::contains('<p>card</p>', (string) $project->render('Po\\Ui\\Pages\\Index'));

        // Without "pages", the first source folder's Pages (or pages) folder
        file_put_contents("{$dir}/lyn.json", '{"sources": {"ui": "Po\\\\Ui"}, "cache": "cache"}');
        Assert::same("{$dir}/ui/Pages", Project::fromConfigFile("{$dir}/lyn.json")->pagesDir());
    }

    /** One wrong key is reported by its name, once, and fails `lyn check`; the others and the app still work. */
    private function badValues(): void
    {
        $dir = $this->dir(['ui/A.lyn' => "<?php\nfunction PbA(): mixed { return <p>a</p>; }\n"]);
        $bad = [
            '"port": 0' => '"port" is a port number (1-65535)',
            '"port": 70000' => '"port" is a port number (1-65535)',
            '"port": 8080.5' => '"port" is a port number (1-65535)',
            '"port": "http"' => '"port" is a port number (1-65535)',
            '"port": {"dev": 1}' => '"port" is a port number (1-65535)',
            '"components": ["ui/components"]' => '"components" is the path of a folder',
            '"components": "a\u0000b"' => '"components" is the path of a folder',
            '"database": ""' => '"database" is the path of a SQLite file',
            '"migrations": false' => '"migrations" is the path of a folder',
            '"public": 1' => '"public" is the path of a folder',
            '"cache": ["x"]' => '"cache" is the path of a folder',
            '"pages": true' => '"pages" is a folder path, or false for none',
            '"navigation": 1' => '"navigation" is "spa" or "mpa"',
            '"navigation": "static"' => '"navigation" is "spa" or "mpa"',
        ];
        foreach ($bad as $json => $message) {
            file_put_contents("{$dir}/lyn.json", "{\"sources\": [\"ui\"], \"name\": \"Shop\", {$json}, \"theme\": [\"not a key Lyn knows\"]}");
            [$said, $project] = self::reading("{$dir}/lyn.json");
            Assert::same("{$dir}/lyn.json: {$message} (the default is used)\n", $said);
            Assert::same('Shop', $project->name(), 'the rest of the file counts');
            Assert::same(["lyn.json: {$message}"], array_map(static fn ($e): string => $e->getMessage(), $project->check()), '`lyn check` fails');
            Assert::same(true, array_key_exists('PbA', $project->components()), 'the app works');
            Assert::same([null, 'spa', "{$dir}/.lyn-cache", "{$dir}/database/migrations", null, null, null, null], [
                $project->port(), $project->navigation(), $project->cacheDir(), $project->migrationsDir(),
                $project->componentsDir(), $project->publicDir(), $project->pagesDir(), $project->databasePath(),
            ], 'the defaults');
            Assert::same(1, count($project->freeze()), 'and it is not built for production');
        }
        Assert::same('', self::reading("{$dir}/lyn.json")[0], 'said once');

        // Two wrong keys, and a name that isn't one
        file_put_contents("{$dir}/lyn.json", '{"sources": ["ui"], "name": 5, "port": -1}');
        [$said, $project] = self::reading("{$dir}/lyn.json");
Assert::contains('"name" is the app\'s name, a string; "port" is a port number (1-65535) (the default is used)', $said);
        Assert::same([null, null, 2], [$project->name(), $project->port(), count($project->check())]);

        // No source folders, no app; no bootstrap, no access rules
        foreach ([
            '{"sources": 5}' => '"sources" maps folders to namespaces, or is a list of folders',
            '{"sources": {"ui": ["App"]}}' => '"sources" maps folders to namespaces, or is a list of folders',
            '{"sources": ["ui"], "bootstrap": ["app/boot.php"]}' => '"bootstrap" is the path of a PHP file',
            '{"sources": ["ui"], "bootstrap": "app/none.php"}' => 'app/none.php does not exist',
            '{"sources": ["ui"],}' => 'lyn.json is not valid JSON: Syntax error',
            '' => 'lyn.json is not valid JSON',
            '"ui"' => 'must be a JSON object',
            'null' => 'must be a JSON object',
        ] as $json => $message) {
            file_put_contents("{$dir}/lyn.json", $json);
            Assert::throws(static fn () => Project::fromConfigFile("{$dir}/lyn.json"), $message);
        }

        // As a Windows editor may save it
        file_put_contents("{$dir}/lyn.json", "\xEF\xBB\xBF{\r\n  \"sources\": [\"ui\"],\r\n  \"name\": \"Café ☕\"\r\n}\r\n");
        Assert::same('Café ☕', Project::fromConfigFile("{$dir}/lyn.json")->name());
    }

    /** @return array{0: string, 1: Project} what reading a lyn.json says on the command line, and the project */
    private static function reading(string $config): array
    {
        $stderr = StderrCapture::start();
        try {
            $project = Project::fromConfigFile($config);
        } finally {
            $said = StderrCapture::stop($stderr);
        }
        return [$said, $project];
    }

    /**
     * The folder-case rule: Lyn loads .lyn files itself (not through Composer's PSR-4), and PHP namespaces ignore
     * case, so ui/pages holds namespace App\Ui\Pages. The namespace check suggests StudlyCase.
     */
    private function lowercaseFoldersWithStudlyNamespaces(): void
    {
        $dir = $this->dir([
            'lyn.json' => '{"sources": {"ui": "Pl\\\\Ui"}, "pages": "ui/pages"}',
            'ui/pages/Index.lyn' => "<?php\nnamespace Pl\\Ui\\Pages;\nuse function Pl\\Ui\\Components\\Card;\nfunction Index(): mixed { return <Card />; }\n",
            'ui/pages/blog/Post.lyn' => "<?php\nnamespace Pl\\Ui\\Pages\\Blog;\nfunction Post(): mixed { return <p>post</p>; }\n",
            'ui/components/Card.lyn' => "<?php\nnamespace Pl\\Ui\\Components;\nfunction Card(): mixed { return <p>card</p>; }\n",
        ]);
        $project = Project::fromConfigFile("{$dir}/lyn.json");
        Assert::same([], $project->check());
        Assert::same(['/', '/blog/post'], array_map(static fn ($r): string => $r->path, $project->routes()->all()));
        Assert::same('Pl\\Ui\\Pages\\Blog', $project->namespaceOf("{$dir}/ui/pages/blog"));
        Assert::same('Pl\\Ui', $project->namespaceOf("{$dir}/ui"));
        Assert::same(null, $project->namespaceOf($dir), 'outside the sources');

        file_put_contents("{$dir}/ui/components/Wrong.lyn", "<?php\nnamespace Pl\\Ui\\Widgets;\nfunction Wrong(): mixed { return <p>w</p>; }\n");
        $problems = Project::fromConfigFile("{$dir}/lyn.json")->check();
        Assert::same(1, count($problems));
        Assert::contains('files in this folder belong to `namespace Pl\\Ui\\Components;`', $problems[0]->getMessage());
    }

    private function databaseKeyConnectsLazily(): void
    {
        Db::reset();
        $dir = $this->dir([
            'lyn.json' => '{"sources": {"ui": "Pz\\\\Ui"}, "database": "database/app.sqlite"}',
            'ui/pages/Index.lyn' => "<?php\nnamespace Pz\\Ui\\Pages;\nfunction Index(): mixed { return <h1>home</h1>; }\n",
        ]);
        $app = App::fromConfig("{$dir}/lyn.json");
        Assert::true(Db::hasConnection() && !Db::isConnected(), 'registered, not opened');
        Assert::true(!is_file("{$dir}/database/app.sqlite"), 'starting the app opens no database');
        Assert::same(1, (int) Db::selectOne('SELECT 1 AS x')['x']);
        Assert::true(is_file("{$dir}/database/app.sqlite"), 'the first query creates the file and its folder');
        Assert::same(200, $app->handle('GET', '/')->status);

        // A connection the bootstrap made wins
        Db::reset();
        Db::connect('sqlite::memory:');
        $other = $this->dir([
            'lyn.json' => '{"database": "db.sqlite"}',
            'ui/pages/Index.lyn' => "<?php\nnamespace App\\Ui\\Pages;\nfunction Index(): mixed { return <h1>home</h1>; }\n",
        ]);
        Project::fromConfigFile("{$other}/lyn.json")->runBootstrap();
        Db::selectOne('SELECT 1');
        Assert::true(!is_file("{$other}/db.sqlite"));
        Db::reset();
    }

    private function cliUsesTheKeys(): void
    {
        Db::reset();
        $dir = $this->dir([
            'lyn.json' => '{"name": "Cli keys", "sources": {"ui": "Pk\\\\Ui"}, "components": "ui/widgets", "migrations": "db/changes", "database": "db/app.sqlite"}',
            'ui/pages/Index.lyn' => "<?php\nnamespace Pk\\Ui\\Pages;\nfunction Index(): mixed { return <h1>home</h1>; }\n",
        ]);
        [$code, $out] = self::lyn('make:migration', 'create_things_table', $dir);
        Assert::same(0, $code);
        Assert::contains("{$dir}/db/changes/", $out, 'make:migration writes into "migrations"');
        [$code, $out] = self::lyn('migrate', $dir);
        Assert::same(0, $code);
        Assert::contains('Migrated: ', $out);
        Assert::true(is_file("{$dir}/db/app.sqlite"), 'migrate uses "database" when the bootstrap connects none');
        [$code, $out] = self::lyn('migrate:status', $dir);
        Assert::same(0, $code);
        Assert::contains('create_things_table', $out);
        Db::reset();

        [$code, $out] = self::lyn('ui:add', 'Pagination', $dir);
        Assert::same(0, $code);
        Assert::contains('(namespace Pk\\Ui\\Widgets)', $out, 'ui:add uses "components" and its namespace');
        Assert::true(is_file("{$dir}/ui/widgets/Pagination.lyn"));
        Assert::same([], Project::fromConfigFile("{$dir}/lyn.json")->check());

        // The admin console is named after the app
        $app = App::fromConfig("{$dir}/lyn.json")->admin(guard: static fn (): bool => true);
        $schema = json_decode($app->handle('GET', '/_lyn/admin/api/schema', ['x-lyn-admin' => '1'])->body, true);
        Assert::same('Cli keys Admin', $schema['title'] ?? null);
        $named = App::fromConfig("{$dir}/lyn.json")->admin(guard: static fn (): bool => true, title: 'Back office');
        Assert::same('Back office', json_decode($named->handle('GET', '/_lyn/admin/api/schema', ['x-lyn-admin' => '1'])->body, true)['title'] ?? null, 'a title given wins');
        Db::reset();
    }

    private function scaffoldWritesTheStandardLayout(): void
    {
        $root = $this->dir([]);
        $keys = ['name', 'sources', 'pages', 'components', 'extension', 'public', 'cache', 'navigation', 'bootstrap', 'database', 'migrations', 'port'];
        foreach (AppScaffold::PRESETS as $preset) {
            $dir = "{$root}/my-{$preset}-app";
            AppScaffold::createApp($dir, $preset);
            foreach (['lyn.json', '.env', '.gitignore', 'app/boot.php', 'public/index.php', 'composer.json'] as $file) {
                Assert::true(is_file("{$dir}/{$file}"), "{$preset}: {$file}");
            }
            foreach (AppScaffold::STANDARD_DIRS as $folder) {
                Assert::true(is_dir("{$dir}/{$folder}"), "{$preset}: {$folder}/");
            }
            Assert::true(!is_dir("{$dir}/ui/Pages") || in_array('pages', scandir("{$dir}/ui") ?: [], true), "{$preset}: ui/pages is lowercase");
            Assert::same([], array_values(array_diff(scandir("{$dir}/ui") ?: [], ['.', '..', 'pages', 'components', 'api'])), "{$preset}: only the standard folders in ui/");

            $config = json_decode((string) file_get_contents("{$dir}/lyn.json"), true);
            Assert::same($keys, array_keys($config), "{$preset}: lyn.json has every standard key, in order");
            Assert::same([
                'name' => 'My ' . ucfirst($preset) . ' App',
                'sources' => ['ui' => 'App\\Ui'],
                'pages' => 'ui/pages',
                'components' => 'ui/components',
                'extension' => 'lyn',
                'public' => 'public',
                'cache' => '.lyn-cache',
                'navigation' => 'spa',
                'bootstrap' => 'app/boot.php',
                'database' => 'database/app.sqlite',
                'migrations' => 'database/migrations',
                'port' => 8080,
            ], $config);

            $env = (string) file_get_contents("{$dir}/.env");
            Assert::contains('APP_NAME="My ' . ucfirst($preset) . " App\"\n", $env);
            Assert::contains("APP_ENV=local\n", $env);
            Assert::true(preg_match('/^APP_KEY=[0-9a-f]{64}$/m', $env) === 1, "{$preset}: a random APP_KEY");
            Assert::contains("DB_DSN=sqlite:database/app.sqlite\n", $env);
            $ignored = file("{$dir}/.gitignore", FILE_IGNORE_NEW_LINES);
            foreach (['.env', 'database/*.sqlite', '.lyn-cache/', 'vendor/'] as $line) {
                Assert::true(in_array($line, $ignored, true), "{$preset}: .gitignore has {$line}");
            }

            $project = Project::fromConfigFile("{$dir}/lyn.json");
            Assert::same([], $project->check(), "{$preset}: lyn check passes");
            Assert::same("{$dir}/ui/components", $project->componentsDir());
            Assert::same('App\\Ui\\Components', $project->componentsNamespace());
            Assert::same("{$dir}/database/migrations", $project->migrationsDir());
        }
        Assert::true(is_file("{$root}/my-api-app/ui/pages/.gitkeep") && is_file("{$root}/my-api-app/ui/components/.gitkeep"), 'api: empty standard folders are kept');
        Assert::true(is_file("{$root}/my-minimal-app/database/migrations/.gitkeep") && !is_file("{$root}/my-minimal-app/database/.gitkeep"), 'minimal: database/migrations kept, no extra .gitkeep');
        Assert::same('Lyn App', json_decode((string) file_get_contents(self::scaffold($root . '/___', 'minimal') . '/lyn.json'), true)['name'], 'a folder name without letters: the default name');
    }

    private static function scaffold(string $dir, string $preset): string
    {
        AppScaffold::createApp($dir, $preset);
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

    /** @param array<string, string> $files */
    private function dir(array $files): string
    {
        $dir = sys_get_temp_dir() . '/lyn_projfmt_' . bin2hex(random_bytes(5));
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
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}

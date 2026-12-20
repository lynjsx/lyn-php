<?php

declare(strict_types=1);

namespace Lyn\Cli;

use RuntimeException;

/**
 * Full-stack Lyn application & migration scaffolding (`lyn new` and `lyn make:migration`).
 */
final class AppScaffold
{
    /** @var list<string> */
    public const PRESETS = ['default', 'minimal', 'api', 'saas'];

    /** What may be in the folder of a new app already */
    private const KEPT = ['composer.json', 'composer.lock', 'vendor', '.git', '.gitignore', '.vscode', 'README.md', 'LICENSE'];

    /**
     * Scaffolds a ready-to-run Lyn app using one of the built-in presets:
     * - `default`: Full-stack app (.env, SQLite DB, migrations, Auth, Validation, SecurityHeaders, Pages, Studio)
     * - `minimal`: Lean starter with zero DB/Auth boilerplate (Layout + reactive Index page)
     * - `api`: Headless JSON REST API starter (SQLite, migrations, Cors, RateLimit, CRUD endpoints)
     * - `saas`: Multi-page SaaS starter (default + Projects CRUD, ORM model, Settings & Billing pages)
     *
     * All but `api`, which sends no code to the browser, get the files for debugging in VS Code.
     *
     * @return list<string> created relative file paths
     */
    public static function createApp(string $targetDir, string $preset = 'default'): array
    {
        $preset = strtolower(trim($preset));
        if (!in_array($preset, self::PRESETS, true)) {
            throw new RuntimeException("Unknown starter preset '{$preset}'. Valid presets: " . implode(', ', self::PRESETS));
        }

        $targetDir = rtrim($targetDir, '/\\');
        if ($targetDir === '') {
            throw new RuntimeException('Name a directory for the app.');
        }
        // A folder where `composer require` or `git init` ran first is fine: their files stay as they are
        if (is_dir($targetDir) && array_diff(scandir($targetDir) ?: [], ['.', '..', ...self::KEPT]) !== []) {
            throw new RuntimeException("Directory '{$targetDir}' already exists and is not empty.");
        }

        if ($preset === 'minimal') {
            return self::writeFiles($targetDir, self::minimalFiles() + self::vscodeFiles());
        }
        if ($preset === 'api') {
            return self::writeFiles($targetDir, self::apiFiles());
        }

        $appKey = bin2hex(random_bytes(32));
        $files = [
            '.env' => "APP_NAME=\"Lyn App\"\nAPP_ENV=local\nAPP_DEBUG=true\nAPP_KEY={$appKey}\nDB_DSN=sqlite:database/app.sqlite\n",
            '.gitignore' => ".lyn-cache/\ndatabase/*.sqlite\ndatabase/*.sqlite-*\n.env\nvendor/\n",
            'lyn.json' => "{\n    \"sources\": {\n        \"ui\": \"App\\\\Ui\"\n    },\n    \"cache\": \".lyn-cache\",\n    \"pages\": \"ui/Pages\",\n    \"navigation\": \"spa\",\n    \"bootstrap\": \"app/boot.php\"\n}\n",
            'app/boot.php' => <<<'PHP'
<?php

declare(strict_types=1);

use Lyn\Auth;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Migrator;

$root = dirname(__DIR__);
Env::load($root . '/.env');

$dsn = (string) Env::get('DB_DSN', 'sqlite:' . $root . '/database/app.sqlite');
if (str_starts_with($dsn, 'sqlite:') && !str_starts_with($dsn, 'sqlite:/') && $dsn !== 'sqlite::memory:') {
    $dsn = 'sqlite:' . $root . '/' . substr($dsn, 7);
}

if (!Db::hasConnection()) {
    Db::connect($dsn);
    (new Migrator($root . '/database/migrations'))->migrate();
}

Auth::configure(
    table: 'users',
    loginRedirect: '/login',
    secret: (string) Env::get('APP_KEY', ''),
);
Auth::defineGate('admin', static fn (array $user): bool => ($user['role'] ?? '') === 'admin');
PHP,
            'database/migrations/2026_01_01_000001_create_users_table.php' => <<<'PHP'
<?php

declare(strict_types=1);

use Lyn\Db\Schema;
use Lyn\Db\Table;

return [
    'up' => static function (): void {
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role')->default('member');
            $t->timestamps();
        }, ifNotExists: true);
    },
    'down' => static function (): void {
        Schema::dropIfExists('users');
    },
];
PHP,
            'public/index.php' => <<<'PHP'
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

\Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')
    ->use(new \Lyn\Http\SecurityHeaders())
    ->run();
PHP,
            'ui/Pages/Index.lyn' => <<<'PHP'
<?php

namespace App\Ui\Pages;

use Lyn\Auth;
use Lyn\Page;

function Index(): mixed
{
    Page::title((string) env('APP_NAME', 'Lyn App'));
    $user = Auth::user();
    $count = state(0);

    return (
        <main style="max-width:640px;margin:48px auto;font-family:system-ui,sans-serif;padding:0 16px">
            <h1>Welcome to {env('APP_NAME', 'Lyn App')}</h1>
            <p>
                {$user !== null ? 'Signed in as ' . $user['email'] : 'Full-stack PHP without the bloat.'}
            </p>
            <div style="display:flex;gap:12px;align-items:center;margin:20px 0">
                <button onClick={() => $count++}>Clicked {$count} times</button>
                <a href="/login">Sign in</a>
                <a href="/dashboard">Dashboard</a>
                <a href="/_lyn/studio">Lyn Studio</a>
            </div>
        </main>
    );
}
PHP,
            'ui/Pages/Login.lyn' => <<<'PHP'
<?php

namespace App\Ui\Pages;

use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Page;
use Lyn\RateLimit;
use Lyn\Runtime\RpcError;

#[RateLimit(max: 10, decaySeconds: 60)]
function sign_in(string $email, string $password): string
{
    $clean = validate(['email' => $email, 'password' => $password], [
        'email' => 'required|email',
        'password' => 'required|string|min:6',
    ]);

    if (!Auth::attempt($clean)) {
        throw new RpcError('Invalid email or password.', 401);
    }
    return '/dashboard';
}

#[RateLimit(max: 5, decaySeconds: 60)]
function register_user(string $name, string $email, string $password): string
{
    $clean = validate(['name' => $name, 'email' => $email, 'password' => $password], [
        'name' => 'required|string|min:2|max:80',
        'email' => 'required|email|unique:users,email',
        'password' => 'required|string|min:8',
    ]);

    $id = Db::table('users')->insertGetId([
        'name' => $clean['name'],
        'email' => $clean['email'],
        'password' => Auth::hash($clean['password']),
        'role' => 'member',
    ]);
    Auth::login((int) $id);
    return '/dashboard';
}

function Login(): mixed
{
    Page::title('Sign In');
    $email = state('');
    $password = state('');
    $error = state('');

    return (
        <main style="max-width:420px;margin:48px auto;font-family:system-ui,sans-serif;padding:0 16px">
            <h1>Sign In</h1>
            {$error !== '' ? <p style="color:#dc2626">{$error}</p> : null}
            <div style="display:flex;flex-direction:column;gap:10px">
                <input type="email" placeholder="Email" value={$email} onInput={(e) => $email = e.target.value} />
                <input type="password" placeholder="Password" value={$password} onInput={(e) => $password = e.target.value} />
                <button onClick={() => {
                    try {
                        $dest = sign_in($email, $password);
                        navigate($dest, reload: true);
                    } catch (\Throwable $e) {
                        $error = $e->getMessage();
                    }
                }}>Sign In</button>
            </div>
        </main>
    );
}
PHP,
            'ui/Pages/Dashboard.lyn' => <<<'PHP'
<?php

namespace App\Ui\Pages;

use Lyn\Auth;
use Lyn\Page;

#[Auth]
function sign_out(): string
{
    Auth::logout();
    return '/';
}

#[Auth]
function Dashboard(): mixed
{
    Page::title('Dashboard');
    $user = Auth::user();

    return (
        <main style="max-width:640px;margin:48px auto;font-family:system-ui,sans-serif;padding:0 16px">
            <h1>Dashboard</h1>
            <p>Hello, {$user['name'] ?? 'User'} ({$user['email'] ?? ''})!</p>
            <button onClick={() => navigate(sign_out(), reload: true)}>Sign out</button>
        </main>
    );
}
PHP,
        ];

        if ($preset === 'saas') {
            $files = array_merge($files, self::saasOverlayFiles());
        }

        return self::writeFiles($targetDir, $files + self::vscodeFiles());
    }

    /**
     * @param array<string, string> $files
     * @return list<string>
     */
    private static function writeFiles(string $targetDir, array $files): array
    {
        $created = [];
        $files = ['composer.json' => self::composerJson($targetDir)] + $files;
        foreach ($files as $rel => $content) {
            $full = $targetDir . DIRECTORY_SEPARATOR . $rel;
            if ($rel === '.gitignore' && is_file($full)) {
                // .env holds the app's key: it must be ignored in a repository that was there first, too
                $has = preg_split('/\R/', (string) file_get_contents($full)) ?: [];
                $missing = array_diff(explode("\n", trim($content)), array_map('trim', $has));
                if ($missing !== []) {
                    file_put_contents($full, "\n" . implode("\n", $missing) . "\n", FILE_APPEND);
                }
                continue;
            }
            if (is_file($full)) {
                continue;
            }
            $dir = dirname($full);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            file_put_contents($full, $content);
            $created[] = $rel;
        }
        return $created;
    }

    private static function composerJson(string $targetDir): string
    {
        $name = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(basename((string) (realpath($targetDir) ?: $targetDir)))) ?? '', '-');
        $version = preg_match('/^v?(\d+\.\d+)\.\d+/', \Lyn\Lyn::version(), $m) === 1 ? "^{$m[1]}" : '*';
        return json_encode([
            'name' => 'app/' . ($name !== '' ? $name : 'lyn-app'),
            'type' => 'project',
            'require' => ['php' => '>=8.2', 'lynjsx/lyn-php' => $version],
            'autoload' => ['psr-4' => ['App\\' => 'app/']],
            'config' => ['sort-packages' => true],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array<string, string> */
    private static function vscodeFiles(): array
    {
        return [
            '.vscode/launch.json' => <<<'JSON'
{
  "version": "0.2.0",
  "configurations": [
    {
      "name": "Lyn: browser only",
      "type": "chrome",
      "request": "launch",
      "url": "http://127.0.0.1:8080",
      "webRoot": "${workspaceFolder}",
      "preLaunchTask": "lyn serve",
      "skipFiles": [
        "**/_lyn/**",
        "**/lyn.js*"
      ]
    }
  ]
}

JSON,
            '.vscode/tasks.json' => <<<'JSON'
{
  "version": "2.0.0",
  "tasks": [
    {
      "label": "lyn serve",
      "type": "shell",
      "command": "php vendor/bin/lyn serve --reuse",
      "options": {
        "cwd": "${workspaceFolder}"
      },
      "isBackground": true,
      "problemMatcher": {
        "owner": "lyn",
        "pattern": {
          "regexp": "^(__lyn_none__)(\\d+)(.*)$",
          "file": 1,
          "line": 2,
          "message": 3
        },
        "background": {
          "activeOnStart": true,
          "beginsPattern": "^__lyn_none__$",
          "endsPattern": "Lyn dev server (already )?running at"
        }
      }
    }
  ]
}

JSON,
            '.vscode/settings.json' => <<<'JSON'
{
  "debug.allowBreakpointsEverywhere": true
}

JSON,
        ];
    }

    /** @return array<string, string> */
    private static function minimalFiles(): array
    {
        return [
            '.gitignore' => ".lyn-cache/\nvendor/\n",
            'lyn.json' => "{\n    \"sources\": {\n        \"ui\": \"App\\\\Ui\"\n    },\n    \"cache\": \".lyn-cache\",\n    \"pages\": \"ui/Pages\",\n    \"navigation\": \"spa\"\n}\n",
            'public/index.php' => <<<'PHP'
<?php

declare(strict_types=1);

$vendor = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendor)) {
    require $vendor;
}
\Lyn\Http\App::fromConfig(dirname(__DIR__) . '/lyn.json')
    ->use(new \Lyn\Http\SecurityHeaders())
    ->run();
PHP,
            'ui/Pages/Layout.lyn' => <<<'PHP'
<?php

namespace App\Ui\Pages;

function Layout(mixed $children): mixed
{
    return (
        <html lang="en">
            <head>
                <meta charset="utf-8" />
                <meta name="viewport" content="width=device-width, initial-scale=1" />
                <title>Lyn App</title>
            </head>
            <body style="margin:0;font-family:system-ui,-apple-system,sans-serif;background:#f8fafc;color:#0f172a">
                <main style="max-width:720px;margin:56px auto;padding:0 20px">{$children}</main>
            </body>
        </html>
    );
}
PHP,
            'ui/Pages/Index.lyn' => <<<'PHP'
<?php

namespace App\Ui\Pages;

function Index(): mixed
{
    $count = state(0);

    return (
        <section style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:28px">
            <h1 style="margin:0 0 8px">Welcome to Lyn</h1>
            <p style="margin:0 0 18px;color:#475569">Minimal zero-dependency PHP 8.2+ reactive starter.</p>
            <div style="display:flex;align-items:center;gap:12px">
                <button type="button" onClick={() => { if ($count > 0) { $count--; } }} style="padding:8px 14px;cursor:pointer">− 1</button>
                <strong style="font-size:20px;min-width:32px;text-align:center">{$count}</strong>
                <button type="button" onClick={() => { $count++; }} style="padding:8px 14px;cursor:pointer">+ 1</button>
            </div>
        </section>
    );
}
PHP,
        ];
    }

    /** @return array<string, string> */
    private static function apiFiles(): array
    {
        $appKey = bin2hex(random_bytes(32));
        return [
            '.env' => "APP_NAME=\"Lyn API\"\nAPP_ENV=local\nAPP_DEBUG=true\nAPP_KEY={$appKey}\nDB_DSN=sqlite:database/api.sqlite\n",
            '.gitignore' => ".lyn-cache/\ndatabase/*.sqlite\ndatabase/*.sqlite-*\n.env\nvendor/\n",
            'lyn.json' => "{\n    \"sources\": {\n        \"ui\": \"App\\\\Api\"\n    },\n    \"cache\": \".lyn-cache\",\n    \"pages\": false,\n    \"bootstrap\": \"app/boot.php\"\n}\n",
            'app/boot.php' => <<<'PHP'
<?php

declare(strict_types=1);

use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Migrator;

$root = dirname(__DIR__);
Env::load($root . '/.env');

$dsn = (string) Env::get('DB_DSN', 'sqlite:' . $root . '/database/api.sqlite');
if (str_starts_with($dsn, 'sqlite:') && !str_starts_with($dsn, 'sqlite:/') && $dsn !== 'sqlite::memory:') {
    $dsn = 'sqlite:' . $root . '/' . substr($dsn, 7);
}
if (!Db::hasConnection()) {
    Db::connect($dsn);
    (new Migrator($root . '/database/migrations'))->migrate();
}
PHP,
            'database/migrations/2026_01_01_000001_create_items_table.php' => <<<'PHP'
<?php

declare(strict_types=1);

use Lyn\Db\Schema;
use Lyn\Db\Table;

return [
    'up' => static function (): void {
        Schema::create('items', static function (Table $t): void {
            $t->id();
            $t->string('title');
            $t->string('status')->default('open');
            $t->timestamps();
        }, ifNotExists: true);
    },
    'down' => static function (): void {
        Schema::dropIfExists('items');
    },
];
PHP,
            'public/index.php' => <<<'PHP'
<?php

declare(strict_types=1);

$vendor = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendor)) {
    require $vendor;
}
\Lyn\Http\App::fromConfig(dirname(__DIR__) . '/lyn.json')
    ->use(new \Lyn\Http\SecurityHeaders())
    ->use(new \Lyn\Http\Cors(['*']))
    ->run();
PHP,
            'ui/Api/Health.lyn' => <<<'PHP'
<?php

namespace App\Api\Api;

use Lyn\Route;

#[Route('/api/health', method: 'GET')]
function health(): array
{
    // No PHP or framework version: it would tell anyone which published vulnerabilities to try
    return ['ok' => true, 'service' => 'lyn-api'];
}
PHP,
            'ui/Api/Items.lyn' => <<<'PHP'
<?php

namespace App\Api\Api;

use Lyn\Db\Db;
use Lyn\RateLimit;
use Lyn\Route;
use Lyn\Validation\Validator;

#[Route('/api/items', method: 'GET')]
function listItems(): array
{
    return ['items' => Db::table('items')->orderBy('id', 'desc')->get()];
}

#[Route('/api/items', method: 'POST')]
#[RateLimit(max: 60, per: 60)]
function createItem(string $title, string $status = 'open'): array
{
    $data = Validator::validate(['title' => trim($title), 'status' => $status], [
        'title' => 'required|min:2|max:120',
        'status' => 'in:open,done',
    ]);
    $id = Db::table('items')->insert([
        'title' => $data['title'],
        'status' => $data['status'],
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
    return ['ok' => true, 'id' => $id];
}

#[Route('/api/items/{id}', method: 'DELETE')]
function deleteItem(int $id): array
{
    $deleted = Db::table('items')->where('id', $id)->delete();
    return ['ok' => $deleted > 0, 'deleted' => $deleted];
}
PHP,
        ];
    }

    /** @return array<string, string> */
    private static function saasOverlayFiles(): array
    {
        return [
            'database/migrations/2026_01_01_000002_create_projects_table.php' => <<<'PHP'
<?php

declare(strict_types=1);

use Lyn\Db\Schema;
use Lyn\Db\Table;

return [
    'up' => static function (): void {
        Schema::create('projects', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('plan')->default('free');
            $t->string('status')->default('active');
            $t->timestamps();
        }, ifNotExists: true);
    },
    'down' => static function (): void {
        Schema::dropIfExists('projects');
    },
];
PHP,
            'app/Models/ProjectRecord.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use Lyn\Db\Model;

final class ProjectRecord extends Model
{
    protected static string $table = 'projects';
    protected static array $fillable = ['name', 'plan', 'status'];
}
PHP,
            'ui/Pages/Projects.lyn' => <<<'PHP'
<?php

namespace App\Ui\Pages;

use Lyn\Db\Db;

function fetchProjects(): array
{
    return Db::table('projects')->orderBy('id', 'desc')->get();
}

function addProject(string $name, string $plan = 'free'): array
{
    $clean = trim($name);
    if ($clean === '') {
        return ['ok' => false, 'error' => 'Project name is required.'];
    }
    Db::table('projects')->insert([
        'name' => $clean,
        'plan' => in_array($plan, ['free', 'pro', 'enterprise'], true) ? $plan : 'free',
        'status' => 'active',
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
    return ['ok' => true, 'items' => fetchProjects()];
}

function Projects(): mixed
{
    $items = state(fetchProjects());
    $name = state('');
    $plan = state('pro');
    $err = state('');

    return (
        <main style="max-width:780px;margin:40px auto;font-family:system-ui,sans-serif;padding:0 16px">
            <h1>Projects</h1>
            <div style="display:flex;gap:8px;margin-bottom:16px">
                <input type="text" value={$name} onInput={($e) => { $name = $e->target->value; }} placeholder="New project name..." style="flex:1;padding:8px 10px" />
                <select value={$plan} onChange={($e) => { $plan = $e->target->value; }} style="padding:8px 10px">
                    <option value="free">Free</option>
                    <option value="pro">Pro</option>
                    <option value="enterprise">Enterprise</option>
                </select>
                <button type="button" onClick={() => {
                    $res = addProject($name, $plan);
                    if ($res['ok']) {
                        $items = $res['items'];
                        $name = '';
                        $err = '';
                    } else {
                        $err = $res['error'] ?? 'Failed';
                    }
                }} style="padding:8px 14px;cursor:pointer">Create</button>
            </div>
            {$err !== '' ? <p style="color:#b91c1c">{$err}</p> : null}
            <ul style="list-style:none;padding:0;display:grid;gap:8px">
                {array_map(fn($p) => (
                    <li style="border:1px solid #e2e8f0;border-radius:6px;padding:12px 14px;display:flex;justify-content:space-between">
                        <strong>{$p['name']}</strong>
                        <span style="color:#475569;font-size:13px">{$p['plan']} · {$p['status']}</span>
                    </li>
                ), $items)}
            </ul>
        </main>
    );
}
PHP,
            'ui/Pages/Settings.lyn' => <<<'PHP'
<?php

namespace App\Ui\Pages;

use Lyn\Auth;

#[Auth]
function Settings(): mixed
{
    $user = Auth::user() ?? [];

    return (
        <main style="max-width:640px;margin:40px auto;font-family:system-ui,sans-serif;padding:0 16px">
            <h1>Workspace Settings</h1>
            <p>Signed in as <strong>{$user['email'] ?? 'member'}</strong>.</p>
            <p><a href="/projects">Manage Projects →</a></p>
        </main>
    );
}
PHP,
        ];
    }

    /**
     * Generates a timestamped migration file in $migrationsDir.
     */
    public static function createMigration(string $name, string $migrationsDir): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $name), '_'));
        if ($slug === '') {
            throw new RuntimeException("Invalid migration name: '{$name}'");
        }
        if (!is_dir($migrationsDir)) {
            mkdir($migrationsDir, 0775, true);
        }
        $filename = date('Y_m_d_His') . '_' . $slug . '.php';
        $path = rtrim($migrationsDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
        $tableGuess = preg_replace('/^(create_|add_.*_to_|drop_)/', '', $slug);
        $tableGuess = preg_replace('/_table$/', '', (string) $tableGuess) ?: 'items';

        $stub = <<<PHP
<?php

declare(strict_types=1);

use Lyn\Db\Schema;
use Lyn\Db\Table;

return [
    'up' => static function (): void {
        Schema::create('{$tableGuess}', static function (Table \$t): void {
            \$t->id();
            \$t->timestamps();
        }, ifNotExists: true);
    },
    'down' => static function (): void {
        Schema::dropIfExists('{$tableGuess}');
    },
];
PHP;

        file_put_contents($path, $stub);
        return $path;
    }

    /**
     * Generates a Lyn ORM Model class file (e.g. `app/Models/Post.php`).
     */
    public static function createModel(string $name, string $modelsDir, string $namespace = 'App\\Models'): string
    {
        $class = preg_replace('/[^A-Za-z0-9_]/', '', $name) ?? '';
        if ($class === '' || !ctype_alpha($class[0])) {
            throw new RuntimeException("Invalid model name: '{$name}'");
        }
        $class = ucfirst($class);
        if (!is_dir($modelsDir)) {
            mkdir($modelsDir, 0775, true);
        }
        $path = rtrim($modelsDir, '/\\') . DIRECTORY_SEPARATOR . $class . '.php';
        if (is_file($path)) {
            throw new RuntimeException("Model already exists: {$path}");
        }

        $stub = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use Lyn\Db\Model;

final class {$class} extends Model
{
    // The columns create(), fill() and update() may set from request data, e.g. ['title', 'body'].
    // Until you list them those calls throw, so a form can't set is_admin, user_id or timestamps.
    // Set such columns one by one instead: \$model->user_id = \$userId;
    protected static array \$fillable = [];
    // Columns left out of toArray() and JSON, e.g. ['password']
    protected static array \$hidden = [];
    protected static array \$casts = [];
}
PHP;

        file_put_contents($path, $stub);
        return $path;
    }
}

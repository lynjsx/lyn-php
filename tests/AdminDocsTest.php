<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Admin;
use Lyn\Admin\AdminPanel;
use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Db\Db;
use Lyn\Dev\PortInfo;
use Lyn\Http\App;
use Lyn\Http\UploadedFile;
use Lyn\Permissions;
use Lyn\Project;
use Lyn\Ui\UiKit;

require_once __DIR__ . '/SharedUiFixture.php';

/**
 * Every code sample people copy from the Admin Console's Docs tab (admin-docs.json), from the texts of PortInfo and
 * from docs/admin.md is one that works: it is compiled in a project, run, or looked up. A sample of a new kind fails
 * until there is a check for it.
 */
final class AdminDocsTest
{
    public const CASES = [
        'everySampleWorks', 'theQuickstartRuns', 'theImportTakesIncompleteFiles', 'theDocumentedPasswordSignsIn', 'everyNamedMethodExists', 'theTextsOfThePagesWork',
        'nothingNamesTheOldLayout', 'whatTheDocsSayAboutThePages',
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
        SharedUiFixture::clear();
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/lyn_admindocs_' . bin2hex(random_bytes(5));
        $this->ns = 'Ad' . bin2hex(random_bytes(4));
        foreach (['ui/pages', 'ui/api', 'app', 'public'] as $folder) {
            mkdir("{$this->dir}/{$folder}", 0777, true);
        }
        file_put_contents($this->dir . '/lyn.json', (string) json_encode(['name' => 'Acme', 'sources' => ['ui' => $this->ns]]));
        try {
            $this->$name();
        } finally {
            SharedUiFixture::clear();
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /** @return array<string, string> each sample's code, by where it is */
    private static function samples(): array
    {
        $out = [];
        foreach (PortInfo::adminDocs()['sections'] as $section) {
            preg_match_all('/<pre[^>]*>(.*?)<\/pre>/s', $section['html'], $m);
            Assert::same(substr_count($section['html'], '<pre'), count($m[1]), $section['id'] . ': every sample is read');
            foreach ($m[1] as $i => $html) {
                $out["Docs tab, {$section['id']} " . ($i + 1)] = html_entity_decode($html, ENT_QUOTES | ENT_HTML5);
            }
        }
        $md = (string) file_get_contents(dirname(__DIR__) . '/docs/admin.md');
        preg_match_all('/^( *)```(\w*)\n(.*?)^\1```$/ms', $md, $m, PREG_SET_ORDER);
        Assert::same(substr_count($md, '```'), 2 * count($m), 'docs/admin.md: every sample is read');
        foreach ($m as $i => [, $indent, , $code]) {
            $out['docs/admin.md, sample ' . ($i + 1)] = (string) preg_replace("/^{$indent}/m", '', $code);
        }
        return $out;
    }

    /** What a sample is: where it goes in a project */
    private static function kind(string $code): string
    {
        $plain = trim((string) preg_replace('/^\s*(\/\/|#(?!\[)).*$/m', '', $code));
        return match (true) {
            str_starts_with($plain, 'vendor/bin/lyn ') => 'shell',
            str_starts_with($plain, 'proxy_set_header ') => 'nginx',
            str_contains($plain, '$app->') => 'front',
            preg_match('/^function \w+\(/m', $plain) === 1 => 'lyn',
            preg_match('/^Admin::(group|register)\(/m', $plain) === 1 => 'boot',
            str_starts_with($plain, 'return [') => 'answer',
            preg_match('/^(<\w|\{is_?allowed\()/i', $plain) === 1 => 'markup',
            preg_match('/^\$\w+ = is_?allowed\(/i', $plain) === 1 => 'body',
            default => 'unknown',
        };
    }

    /** nginx's lines for a local proxy: the developer stays local behind it, and its other visitors don't become it */
    private static function nginx(string $where, string $code): void
    {
        foreach (['127.0.0.1' => true, '203.0.113.9' => false] as $visitor => $local) {
            preg_match_all('/^proxy_set_header (\S+) (.+);$/m', $code, $lines, PREG_SET_ORDER);
            $headers = [];
            foreach ($lines as [, $name, $value]) {
                $headers[strtolower($name)] = strtr($value, ['$host' => 'myapp.test', '$proxy_add_x_forwarded_for' => $visitor]);
                Assert::notContains('$', $headers[strtolower($name)], $where);
            }
            Assert::same($local, \Lyn\Http\LocalVisitor::isLocal('127.0.0.1', $headers), "{$where}, visited from {$visitor}");
            Assert::same('myapp.test', $headers['host'], $where);
        }
        Assert::contains($code, (string) preg_replace('/^  /m', '', (string) file_get_contents(dirname(__DIR__) . '/docs/studio.md')), 'docs/studio.md has the same lines');
    }

    private function everySampleWorks(): void
    {
        $samples = self::samples();
        $kinds = [];
        foreach ($samples as $where => $code) {
            $kind = self::kind($code);
            $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
            match ($kind) {
                'shell' => $this->shell($where, $code),
                'nginx' => self::nginx($where, $code),
                'front' => $this->front($where, $code),
                'lyn' => $this->compiles($where, $code),
                'boot' => $this->boots($where, $code),
                'answer' => Assert::true(is_array(eval($code)), "{$where} is an answer"),
                'markup' => $this->compiles($where, "function Sample(array \$task, int \$projectId): mixed\n{\n    \$creating = state(false);\n    return <section>\n"
                    . preg_replace('/^\s*\/\/.*$/m', '', $code) . "\n</section>;\n}\n"),
                'body' => $this->compiles($where, "function Sample(): mixed\n{\n{$code}\n    return <p>{\$canManageColumns ? 'yes' : 'no'}</p>;\n}\n"),
                default => Assert::true(false, "{$where} is a sample this test has no check for:\n{$code}"),
            };
        }
        foreach (['front' => 3, 'lyn' => 7, 'boot' => 4, 'answer' => 3, 'markup' => 3, 'shell' => 1, 'body' => 1] as $kind => $least) {
            Assert::true(($kinds[$kind] ?? 0) >= $least, "there are samples of the kind {$kind}");
        }
    }

    /** A .lyn file with the sample in it compiles in a project, and its functions can be loaded. */
    private function compiles(string $where, string $code, ?string $name = null): Project
    {
        $code = trim((string) preg_replace('/^<\?php\s*(declare\(strict_types=1\);\s*)?/', '', trim($code)));
        $code = trim((string) preg_replace('/^namespace [\w\\\\]+;\s*/', '', $code));
        // Bodies the sample leaves out
        $code = (string) preg_replace('/(\): mixed)\s*\{ \.\.\. \}/', '$1 { return <p>...</p>; }', $code);
        $code = (string) preg_replace('/(\): array)\s*\{ \.\.\. \}/', '$1 { return []; }', $code);
        $uses = '';
        foreach ([\Lyn\Admin::class, Auth::class, \Lyn\Permission::class, \Lyn\Route::class] as $class) {
            $uses .= str_contains($code, "use {$class};") ? '' : "use {$class};\n";
        }
        $helpers = '';
        foreach (['delete_task' => 'function delete_task(int $id): void {}', 'SprintAnalyticsCard' => 'function SprintAnalyticsCard(int $projectId): mixed { return <p>{$projectId}</p>; }',
            'BillingPanel' => 'function BillingPanel(): mixed { return <p>Billing</p>; }'] as $helper => $source) {
            $helpers .= str_contains($code, $helper) && !str_contains($code, "function {$helper}(") ? "\n\n{$source}" : '';
        }
        $name ??= 'S' . substr(hash('sha256', $where . $code), 0, 10);
        file_put_contents("{$this->dir}/ui/api/{$name}.lyn", "<?php\nnamespace {$this->ns}\\Api\\{$name};\n{$uses}\n{$code}{$helpers}\n");
        // Its own project per sample: several define the same component and the same address
        file_put_contents($this->dir . '/lyn.json', (string) json_encode(['sources' => ['ui/api' => "{$this->ns}\\Api\\{$name}"], 'pages' => false]));
        foreach (glob($this->dir . '/ui/api/*.lyn') ?: [] as $other) {
            if (basename($other, '.lyn') !== $name) {
                unlink($other);
            }
        }
        $project = Project::fromConfigFile($this->dir . '/lyn.json');
        Assert::same([], array_map(static fn (\Throwable $e): string => $e->getMessage(), $project->check()), "{$where} compiles");
        $declared = 0;
        foreach ([...array_keys($project->functions()), ...array_keys($project->components())] as $symbol) {
            $project->requireSymbol((string) $symbol);
            $declared += function_exists((string) $symbol) ? 1 : 0;
        }
        Assert::same(preg_match_all('/^\s*function \w+\(/m', $code . $helpers), $declared, "{$where}: its functions are there");
        return $project;
    }

    private function boots(string $where, string $code): void
    {
        Admin::reset();
        $boot = $this->dir . '/app/boot' . substr(hash('sha256', $where . $code), 0, 10) . '.php'; // (a new name: opcache may keep one for a second)
        file_put_contents($boot, str_starts_with(trim($code), '<?php') ? $code : "<?php\n{$code}");
        (static function (string $file): void {
            require $file;
        })($boot);
        preg_match_all('/^Admin::group\(\s*(?:name: )?(\'[^\']+\'|"(?:[^"\\\\]|\\\\.)+")/m', $code, $groups);
        $has = array_column(Admin::groups(), 'name');
        foreach ($groups[1] as $group) {
            Assert::true(in_array($group[0] === '"' ? json_decode($group) : substr($group, 1, -1), $has, true), "{$where} sets up {$group}");
        }
        Assert::same(preg_match_all('/^Admin::register\(/m', $code), count(Admin::registered()), "{$where} registers what it says");
    }

    /** public/index.php (or the part of it that says who may come in): every option starts an app with a console. */
    private function front(string $where, string $code): void
    {
        file_put_contents($this->dir . '/lyn.json', (string) json_encode(['name' => 'Acme', 'sources' => ['ui' => $this->ns]]));
        $code = trim((string) preg_replace('/^<\?php\s*/', '', trim($code)));
        if (!str_contains($code, 'App::fromConfig(')) {
            $code = "\$app = \\Lyn\\Http\\App::fromConfig(__DIR__ . '/../lyn.json');\n{$code}";
        }
        // What the sample's app has: its own check of a password
        $own = "use Lyn\\Auth;\nif (!class_exists(AuthService::class)) { final class AuthService { public static function verifyAdmin(string \$e, string \$p): ?array { return null; } } }\n"
            . "if (!function_exists(__NAMESPACE__ . '\\verifyAdmin')) { function verifyAdmin(string \$e, string \$p): ?array { return null; } }\n";
        Assert::true(preg_match('/^(#\[|function )/m', $code) !== 1, "{$where} is one file: a .lyn file and public/index.php are two samples");
        $code = str_replace('$app->run();', '', $code);
        $calls = preg_split('/^(?=\$app->admin\()/m', $code) ?: [];
        Assert::true(count($calls) > 1, "{$where} says who may come in");
        $before = (string) array_shift($calls);
        putenv('LYN_ADMIN_PASSWORD_HASH=' . password_hash('x', PASSWORD_BCRYPT, ['cost' => 4])); // Option 4's, in .env
        foreach ($calls as $i => $call) {
            $front = "{$this->dir}/public/index" . substr(hash('sha256', $where), 0, 10) . $i . '.php';
            file_put_contents($front, "<?php\nnamespace {$this->ns}\\Front;\n{$own}{$before}\n{$call}\nreturn \$app;\n");
            $app = require $front;
            Assert::true($app instanceof App, $where);
            $prefix = str_contains($call, "prefix: '/internal/admin'") ? '/internal/admin' : AdminPanel::PREFIX;
            $host = preg_match("/allowedHosts: \['([^']+)'\]/", $call, $m) === 1 ? $m[1] : 'localhost';
            $answer = $app->handle('GET', $prefix, ['Host' => $host]);
            Assert::true(in_array($answer->status, [200, 302, 403], true) && $answer->status !== 404, "{$where}, option " . ($i + 1) . ": {$answer->status}");
            if ($host !== 'localhost') {
                Assert::same(403, $app->handle('GET', $prefix, ['Host' => 'elsewhere.example'])->status, "{$where}: only for {$host}");
            }
        }
        putenv('LYN_ADMIN_PASSWORD_HASH');
    }

    private function shell(string $where, string $code): void
    {
        preg_match_all('/^vendor\/bin\/lyn (\S+)/m', $code, $commands);
        $help = (string) shell_exec(escapeshellarg(Assert::php()) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/lyn') . ' help 2>&1');
        foreach ($commands[1] as $command) {
            Assert::contains($command, $help, "{$where}: lyn {$command}");
        }
    }

    private static function sample(string $where, string $with): string
    {
        foreach (self::samples() as $name => $code) {
            if (str_starts_with($name, $where) && str_contains($code, $with)) {
                return $code;
            }
        }
        Assert::true(false, "{$where} has a sample with {$with}");
        return '';
    }

    private function users(): void
    {
        Db::connect('sqlite::memory:');
        Db::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, role TEXT, title TEXT, password_hash TEXT)');
        Db::statement('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT)');
        Db::statement('CREATE TABLE tickets (id INTEGER PRIMARY KEY, status TEXT)');
        Db::table('users')->insert(['name' => 'Ada', 'email' => 'ada@example.com', 'role' => 'admin']);
        Db::table('users')->insert(['name' => 'Bob', 'email' => 'bob@example.com', 'role' => 'member']);
        Db::table('orders')->insert(['status' => 'open']);
        Db::table('tickets')->insert(['status' => 'closed']);
    }

    /** The first sample does what it is there for: its search field searches, its form makes a user. */
    private function theQuickstartRuns(): void
    {
        foreach (['Docs tab, quickstart' => ['openOrders', 1], 'docs/admin.md' => ['openTickets', 0]] as $where => [$count, $open]) {
            SharedUiFixture::clear();
            $this->users();
            $code = (string) preg_replace('/\{\n    \/\/ \.\.\.\n\}/', '{ return []; }', self::sample($where, 'function admin_kpis'));
            $name = 'Quick' . substr(md5($where), 0, 6);
            $project = $this->compiles($where, $code, $name);
            $fn = "\\{$this->ns}\\Api\\{$name}\\";
            Assert::same(2, ($fn . 'admin_kpis')()['users']);
            Assert::same($open, ($fn . 'admin_kpis')()[$count]);
            Assert::same(['Ada', 'Bob'], array_column(($fn . 'list_admin_users')()['items'], 'name'));
            Assert::same(['Bob'], array_column(($fn . 'list_admin_users')(role: 'member')['items'], 'name'));
            Assert::same(['Ada'], array_column(($fn . 'list_admin_users')(search: 'ad')['items'], 'name'), "{$where}: the search finds");
            Assert::same(3, ($fn . 'create_admin_user')(' Cy ', 'CY@example.com')['id']);
            Assert::same('cy@example.com', Db::table('users')->find(3)['email']);

            // And the console shows them where the sample says
            Db::reset(); // (its users table would ask for a sign-in)
            $app = (new App($project))->hot();
            $schema = json_decode($app->handle('GET', AdminPanel::PREFIX . '/api/schema', ['Host' => 'localhost', 'X-Lyn-Admin' => '1'])->body, true);
            $items = array_column($schema['items'], null, 'title');
            Assert::same(['Dashboard', 'stats', '/api/admin/kpis'], [$items['Workspace KPIs']['group'], $items['Workspace KPIs']['type'], $items['Workspace KPIs']['path']]);
            Assert::same(['admin_rpc', null, 'Create Account'], [$items['Create User']['kind'], $items['Create User']['path'], $items['Create User']['submitLabel']]);
        }
    }

    /** The import takes files without the optional columns, and gives nobody a password that is in the docs. */
    private function theImportTakesIncompleteFiles(): void
    {
        $this->users();
        $code = self::sample('Docs tab, csv', 'function import_admin_users');
        $this->compiles('csv', $code, 'Csv');
        $import = "\\{$this->ns}\\Api\\Csv\\import_admin_users";
        $file = static fn (string $csv): UploadedFile => UploadedFile::fake('members.csv', $csv, 'text/csv');
        set_error_handler(static fn (int $no, string $message): never => throw new \ErrorException($message));
        try {
            $answer = $import($file("\xEF\xBB\xBFName,Email\r\nZoë \"☕\",zoe@example.com\r\n\r\nNo mail,\r\nAda,ada@example.com\r\n"));
            Assert::same([3, 1, 2], [$answer['totalRows'], $answer['imported'], $answer['skipped']]);
            Assert::same(['Invalid name or email', 'Email already exists'], array_column($answer['errors'], 'reason'));
            $zoe = Db::table('users')->where('email', 'zoe@example.com')->first();
            Assert::same(['Zoë "☕"', 'member', 'Member'], [$zoe['name'], $zoe['role'], $zoe['title']]);
            preg_match_all("/'([^']{4,40})'/", $code, $texts);
            foreach ($texts[1] as $text) {
                Assert::true(!password_verify($text, $zoe['password_hash']), "'{$text}' isn't the new account's password");
            }
            Assert::same([true, 1], [$import($file("name,email\nx,x@example.com"), true)['dryRun'], $import($file("name,email\nx,x@example.com"), true)['imported']]);
            Assert::same(null, Db::table('users')->where('email', 'x@example.com')->first(), 'a dry run saves nothing');
            Assert::throws(static fn (): array => $import($file('name,email')), 'header row');
        } finally {
            restore_error_handler();
        }
    }

    /** The commands and .env lines the docs give for an admin password make one that signs in. */
    private function theDocumentedPasswordSignsIn(): void
    {
        $seen = 0;
        foreach (['Docs tab' => html_entity_decode((string) json_encode(array_column(PortInfo::adminDocs()['sections'], 'html'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES),
            'docs/admin.md' => (string) file_get_contents(dirname(__DIR__) . '/docs/admin.md')] as $where => $text) {
            $text = stripslashes(str_replace('\n', "\n", $text));
            Assert::true(preg_match('/php -r "([^"]*password_hash\(\'([^\']+)\'[^"]*)"/', $text, $command) === 1, "{$where} says how to make a hash");
            Assert::true(preg_match('/LYN_ADMIN_PASSWORD_HASH=(\'\$2y\$12\$\.\.\.\')/', $text, $line) === 1, "{$where} shows the line in .env");
            $made = trim((string) shell_exec(escapeshellarg(Assert::php()) . ' -r "' . $command[1] . '"')); // as it is typed
            Assert::true(password_get_info($made)['algoName'] !== 'unknown', "{$where}: the command makes a hash");

            SharedUiFixture::clear();
            file_put_contents($this->dir . '/.env', "LYN_ADMIN_EMAIL=ops@acme.com\nLYN_ADMIN_PASSWORD_HASH=" . str_replace('$2y$12$...', $made, $line[1]) . "\n");
            \Lyn\Config\Env::load($this->dir . '/.env');
            $app = App::fromConfig($this->dir . '/lyn.json')->admin();
            $signIn = static fn (string $password): int => $app->handle('POST', AdminPanel::PREFIX . '/api/login', ['Host' => 'localhost', 'X-Lyn-Admin' => '1', 'Content-Type' => 'application/json'],
                (string) json_encode(['email' => 'ops@acme.com', 'password' => $password]))->status;
            Assert::same([401, 200], [$signIn('wrong'), $signIn($command[2])], "{$where}: the password signs in");
            $seen++;
        }
        Assert::same(2, $seen);
        // The other kind of hash the docs name
        if (defined('PASSWORD_ARGON2ID')) {
            Assert::true(password_verify('x', password_hash('x', PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1])));
        }
    }

    /** `Class::method(named: ...)` anywhere in the docs and texts: the method and its parameters exist. */
    private function everyNamedMethodExists(): void
    {
        $text = html_entity_decode(implode("\n", [...array_column(PortInfo::adminDocs()['sections'], 'html'), ...array_values(PortInfo::studioText()), ...array_values(PortInfo::adminText())]), ENT_QUOTES)
            . file_get_contents(dirname(__DIR__) . '/docs/admin.md');
        $classes = ['Admin' => Admin::class, 'Auth' => Auth::class, 'Permissions' => Permissions::class, 'Db' => Db::class, 'Cache' => \Lyn\Cache\Cache::class, 'Env' => \Lyn\Config\Env::class,
            'Mesh' => \Lyn\Service\Mesh::class, 'Endpoints' => \Lyn\Routing\Endpoints::class, 'App' => App::class, 'Request' => \Lyn\Http\Request::class, 'Queue' => \Lyn\Queue\Queue::class,
            'Live' => \Lyn\Live\Live::class, 'Schedule' => \Lyn\Schedule\Schedule::class, 'Mailer' => \Lyn\Mail\Mailer::class];
        preg_match_all('/(?<![\w\\\\])(\w+)::(\w+)\(/', $text, $calls, PREG_SET_ORDER);
        $checked = [];
        foreach ($calls as [$call, $class, $method]) {
            if (in_array($class, ['AuthService', 'JSON'], true)) {
                continue; // the sample's own
            }
            Assert::true(isset($classes[$class]), "{$call}: what is {$class}?");
            Assert::true(method_exists($classes[$class], $method), "{$call}...) exists");
            $checked["{$class}::{$method}"] = true;
        }
        foreach (['Admin::register', 'Permissions::createRole', 'Auth::defineGate', 'Cache::remember', 'Mesh::register'] as $expected) {
            Assert::true(isset($checked[$expected]), "the docs name {$expected}()");
        }
        preg_match_all('/(?:\$app->|App::)?(admin|group|register|configure)\((\w+): /', $text, $named, PREG_SET_ORDER);
        $of = ['admin' => [App::class, 'admin'], 'group' => [Admin::class, 'group'], 'configure' => [Auth::class, 'configure']];
        foreach ($named as [, $method, $param]) {
            if (isset($of[$method])) {
                $names = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), (new \ReflectionMethod(...$of[$method]))->getParameters());
                Assert::true(in_array($param, $names, true), "{$method}({$param}: ...) is a parameter");
            }
        }
        foreach (PortInfo::studioText() as $key => $value) {
            preg_match_all('/\$job->(\w+)\(/', $value, $m);
            foreach ($m[1] as $method) {
                Assert::true(method_exists(\Lyn\Queue\Job::class, $method), "{$key}: \$job->{$method}()");
            }
        }
        Assert::true(function_exists('dispatch') || function_exists('Lyn\dispatch'), 'dispatch() of queueEmpty');
        // The tables of parameters are complete, and say what the code says
        $md = (string) file_get_contents(dirname(__DIR__) . '/docs/admin.md');
        $html = implode('', array_column(PortInfo::adminDocs()['sections'], 'html'));
        foreach (['Admin' => (new \ReflectionClass(Admin::class))->getConstructor(), 'app' => new \ReflectionMethod(App::class, 'admin')] as $what => $ref) {
            foreach ($ref?->getParameters() ?? [] as $param) {
                Assert::contains("| `{$param->getName()}` |", $md, "docs/admin.md, {$what}");
                Assert::contains("<code>{$param->getName()}</code>", $html, "Docs tab, {$what}");
            }
        }
        $title = (new \ReflectionParameter([App::class, 'admin'], 'title'))->getDefaultValue();
        Assert::same(null, $title, 'the title comes from lyn.json');
        Assert::notContains("'Lyn Admin'", $md);
        Assert::notContains("'Lyn Admin'", html_entity_decode($html, ENT_QUOTES));
    }

    /** The samples of PortInfo's texts, filled in as the pages do. */
    private function theTextsOfThePagesWork(): void
    {
        $text = PortInfo::adminText();
        $this->compiles('emptyCode', $text['emptyCode']);

        foreach (["R&D \"☕\" 'x'" => 'r-d-x', 'Users' => 'users', '東京' => 'general'] as $name => $slug) {
            $code = strtr($text['groupSnippet'], ['{name}' => $name, '{nameJson}' => (string) json_encode($name, JSON_UNESCAPED_UNICODE), '{iconJson}' => '"users"', '{descriptionJson}' => '""',
                '{order}' => '3', '{nextOrder}' => '4', '{slug}' => $slug, '{slugIdent}' => str_replace('-', '_', $slug)]);
            Assert::notContains('{name', $code);
            [$boot, $endpoint] = explode("\n\n", $code, 2);
            Assert::contains('app/boot.php', $boot);
            $this->boots("groupSnippet for {$name}", "use Lyn\\Admin;\n{$boot}");
            Assert::same([$name], array_column(Admin::groups(), 'name'));
            $project = $this->compiles("groupSnippet for {$name}", $endpoint);
            Assert::same("/api/admin/{$slug}/example", $project->routes()->endpoints()[0]->path);
        }

        $bundle = json_decode(PortInfo::studioText()['bundlePlaceholder'], true, 8, JSON_THROW_ON_ERROR);
        Assert::same(UiKit::SCHEMA, $bundle['schema']);
        // <code>Mesh::register(...)</code> with what the text says, the way it is shown in HTML
        preg_match('/<code>(Mesh::register\(.*?\))<\/code>/', PortInfo::studioText()['servicesEmpty'], $m);
        eval('\Lyn\Service\\' . html_entity_decode($m[1]) . ';');
        Assert::same([['billing', ['Billing\\']]], array_map(static fn (array $s): array => [$s['name'], $s['prefixes']], \Lyn\Service\Mesh::services()));
    }

    private function nothingNamesTheOldLayout(): void
    {
        $root = dirname(__DIR__);
        $texts = ['admin-docs.json' => (string) file_get_contents($root . '/src/Admin/admin-docs.json'), 'PortInfo.php' => (string) file_get_contents($root . '/src/Dev/PortInfo.php')];
        foreach (glob($root . '/docs/*.md') ?: [] as $file) {
            $texts[basename($file)] = (string) file_get_contents($file);
        }
        foreach ($texts as $name => $text) {
            // These two say how an older project is upgraded
            if (in_array($name, ['project-structure.md', 'projects.md', 'pages.md'], true)) {
                continue;
            }
            foreach (['bootstrap.php', 'ui/Api', 'ui/Pages', 'ui/Components', 'make Components/', 'up to 8 rows', 'Untrusted Host'] as $old) {
                Assert::notContains($old, $text, "{$name} names {$old}");
            }
        }
    }

    /** What the Docs tab says the console does. */
    private function whatTheDocsSayAboutThePages(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__) . '/src/Dev/ui/admin.html');
        $docs = html_entity_decode(implode("\n", array_column(PortInfo::adminDocs()['sections'], 'html')), ENT_QUOTES);
        Assert::true(preg_match('/previews the first (\d+) rows/', $docs, $said) === 1, 'the docs say how much of a file is shown');
        Assert::contains("slice(0, {$said[1]})", $page, 'and the page shows that');

        // The message in the troubleshooting table is the one people get
        $app = (new App(Project::fromConfigFile($this->dir . '/lyn.json')))->hot();
        $error = json_decode($app->handle('GET', AdminPanel::PREFIX, ['Host' => 'staging.example.com'])->body, true)['error'];
        Assert::true(preg_match('/403 "(Lyn Admin does not answer to Host \')\.\.\.\'"/', $docs, $said) === 1, 'the docs name the message');
        Assert::contains($said[1], $error);

        // The title they give
        $this->users();
        Assert::contains('Acme Admin', $app->handle('GET', AdminPanel::PREFIX, ['Host' => 'localhost'])->body . $app->handle('GET', AdminPanel::PREFIX . '/login', ['Host' => 'localhost'])->body);
        Assert::contains('Acme Admin', $docs);
        Session::reset();
    }
}

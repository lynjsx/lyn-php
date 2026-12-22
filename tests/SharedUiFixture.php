<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Admin;
use Lyn\Admin\AdminPanel;
use Lyn\Auth;
use Lyn\Auth\RateLimiter;
use Lyn\Auth\Session;
use Lyn\Cache\Cache;
use Lyn\Config\Env;
use Lyn\Context;
use Lyn\Db\Db;
use Lyn\Dev\ActivityStore;
use Lyn\Dev\Studio;
use Lyn\Http\App;
use Lyn\Http\Response;
use Lyn\Live\Live;
use Lyn\Mail\ArrayTransport;
use Lyn\Mail\Mailer;
use Lyn\Mail\Message;
use Lyn\Permissions;
use Lyn\Project;
use Lyn\Queue\Queue;
use Lyn\Schedule\Schedule;
use Lyn\Service\Mesh;
use Lyn\Ui\RemoteRegistry;

/**
 * An app with something in every section of Studio and the Admin Console, and what their APIs answer about it: the
 * shared pages are run with these answers, and docs/studio-api.md is compared with them.
 */
final class SharedUiFixture
{
    /**
     * What docs/studio-api.md describes and the shared page shows, and lyn-php doesn't have: durable workflows and
     * traces. Its Studio must not claim them, and answers 404 to their actions.
     */
    public const NOT_HERE = [
        'features' => ['activity.workflows', 'activity.traces'],
        'text' => ['workflowsEmpty', 'tracesEmpty'],
        'actions' => ['workflows', 'workflows/run', 'traces', 'traces/trace', 'traces/clear'],
        'fields' => ['diagnostics.problems[].severity'], // (lyn check has no warnings)
    ];

    public const COMMIT = 'a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4';

    public readonly string $dir;
    public readonly string $ns;
    public readonly App $app;

    public function __construct()
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/lyn_sharedui_' . bin2hex(random_bytes(5));
        $this->ns = $ns = 'Sf' . bin2hex(random_bytes(4));
        self::clear();
        $files = [
            'lyn.json' => (string) json_encode(['name' => 'Shop', 'sources' => ['ui' => $ns . '\Ui'], 'migrations' => 'database/migrations']),
            '.env' => "APP_NAME=Shop\nAPP_SECRET=0123456789abcdef0123456789abcdef\n",
            'ui/pages/Layout.lyn' => "<?php\nnamespace {$ns}\\Ui\\Pages;\nfunction Layout(mixed \$children = null): mixed\n{\n    \$cart = context('cart', []);\n    return <main><span>{count(\$cart)}</span>{\$children}</main>;\n}\n",
            'ui/pages/Index.lyn' => "<?php\nnamespace {$ns}\\Ui\\Pages;\nuse Lyn\\Auth;\nuse function {$ns}\\Ui\\Components\\Card;\nuse function {$ns}\\Ui\\Components\\save_card;\nfunction Index(): mixed\n{\n    \$cart = context('cart', []);\n    return <section><Card title=\"Cart\" count={count(\$cart)}><button onClick={() => \$cart[] = save_card('x')}>Add</button></Card></section>;\n}\n",
            'ui/components/Card.lyn' => <<<LYN
                <?php
                namespace {$ns}\\Ui\\Components;

                use Lyn\\Admin;
                use Lyn\\Auth;

                function Card(string \$title, ?int \$count = 0, mixed \$children = null): mixed
                {
                    \$locale = \\Lyn\\Context::get('locale');
                    return <div permission="cards.view"><h2>{\$title}</h2>{\$children}</div>;
                }

                #[Auth('admin')]
                #[Admin(group: 'Cards', type: Admin::ACTION, title: 'Save a card', confirm: 'Sure?', danger: true)]
                function save_card(string \$title, int \$copies = 1): string
                {
                    return str_repeat(\$title, \$copies);
                }
                LYN,
            'ui/api/Cards.lyn' => <<<LYN
                <?php
                namespace {$ns}\\Ui\\Api;

                use Lyn\\Admin;
                use Lyn\\Auth;
                use Lyn\\Http\\UploadedFile;
                use Lyn\\Route;

                #[Admin(group: 'Cards', type: Admin::TABLE, title: 'All cards', columns: ['title', 'n'], fields: [
                    'status' => ['label' => 'Status', 'input' => 'select', 'options' => ['open' => 'Open', 'done' => 'Done'], 'help' => 'Which ones', 'placeholder' => 'any'],
                ])]
                #[Route('/api/cards')]
                #[Auth]
                function cards(string \$status = 'open', int \$page = 1): array
                {
                    return ['items' => [['id' => 1, 'title' => 'One', 'n' => 5], ['id' => 2, 'title' => 'Two', 'n' => 7]]];
                }

                #[Admin(group: 'Cards', type: Admin::IMPORT, title: 'Import cards', columns: ['title', 'n'])]
                #[Route('/api/cards/import', method: 'POST')]
                function import_cards(UploadedFile \$file, bool \$dryRun = false): array
                {
                    return ['imported' => 0];
                }

                #[Admin(group: 'Reports', type: Admin::STATS, title: 'Numbers', icon: 'chart', groupOrder: 3)]
                function card_numbers(): array
                {
                    return ['cards' => 2, 'open' => true];
                }
                LYN,
            'database/migrations/2026_01_01_000001_create_notes.php' => "<?php\nreturn new class {\n    public function up(): void { \\Lyn\\Db\\Db::statement('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)'); }\n    public function down(): void { \\Lyn\\Db\\Db::statement('DROP TABLE notes'); }\n};\n",
        ];
        foreach ($files as $path => $contents) {
            if (!is_dir(dirname("{$this->dir}/{$path}"))) {
                mkdir(dirname("{$this->dir}/{$path}"), 0777, true);
            }
            file_put_contents("{$this->dir}/{$path}", $contents);
        }
        Env::load($this->dir . '/.env');
        Db::connect('sqlite::memory:');
        Db::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, role TEXT, password TEXT)');
        foreach ([[1, 'Ada', 'admin'], [2, 'Bob', 'editor'], [3, 'Cy', 'viewer']] as [$id, $name, $role]) {
            Db::table('users')->insert(['id' => $id, 'name' => $name, 'email' => strtolower($name) . '@example.com', 'role' => $role, 'password' => 'x']);
        }
        Mesh::register('billing', 'http://127.0.0.1:9/rpc', 'a secret of more than thirty-two characters', ['Billing\\']);
        Context::define('locale', static fn (): string => 'en');
        Admin::group('Cards', 'tasks', 1, 'Every card');
        Admin::register('rebuild', static fn (): array => ['ok' => true], group: 'Maintenance', title: 'Rebuild the index');
        Cache::fake();
        Cache::put('cards.all', [1, 2], 60);
        Cache::put('cards.kept', [1]);

        $this->app = (new App(Project::fromConfigFile($this->dir . '/lyn.json')))->hot()->use(static fn (mixed $request, callable $next): mixed => $next($request));
        $this->app->studio();

        // A job that waits, one that failed, one that says how far it is
        Queue::ensureTables();
        Queue::setBackoffBase(0);
        Queue::register('fails', static fn () => throw new \RuntimeException('No paper'));
        Queue::register('counts', static function (mixed $payload, mixed $job): void {
            $job->progress(50, 'Half');
        });
        Queue::dispatch('fails', ['n' => 1], maxAttempts: 1);
        Queue::dispatch('counts', ['n' => 2]);
        while (Queue::workNext() !== 'empty') {
        }
        Queue::dispatch('waits', ['n' => 3], delaySeconds: 3600);

        // Roles, a group and a permission of its own
        Permissions::ensureTables();
        Permissions::saveCustomPermission('cards.print', 'Print cards', 'Cards', 'On paper');
        $role = Permissions::createRole('Editors', null, 'Who edit', ['cards.view', 'cards.print']);
        Permissions::createUserGroup('Desk', null, 'The desk', [(int) $role['id']], ['2']);

        // Events, tasks that ran, failed and can't run, and mail of every kind
        Live::channel('orders', static fn (?array $user): bool => true);
        Live::channel('orders:{id}', static fn (?array $user): bool => true);
        Live::publish('orders', ['id' => 1, 'note' => '</script>']);
        Live::publish('job:17', null, 'finished');
        ActivityStore::keepIn($this->app->project()->cacheDir());
        (new ActivityStore($this->app->project()->cacheDir()))->renew();
        Schedule::call(static fn (): int => 1, 'clean-up')->dailyAt('03:00')->description('Old <files> go')->timezone('Asia/Tokyo');
        Schedule::call(static fn () => throw new \RuntimeException('No space left'), 'report')->cron('0 0 31 2 *');
        Schedule::call(static fn (): int => 1, 'odd')->expression = 'not a cron'; // (cron() refuses it)
        foreach (array_slice(Schedule::all(), 0, 2) as $task) {
            Schedule::runNow($task);
        }
        Mailer::configure(new ArrayTransport(), 'shop@example.com', 'Shop');
        Mailer::send(Message::make()->to('ann@example.com', 'Ann')->to('bob@example.com')->cc('cy@example.com')->bcc('di@example.com')->replyTo('desk@example.com', 'Desk')
            ->subject('Your order')->text('It is on its way')->html('<h1>Hello</h1><p><a href="https://shop.example/reset?token=abc">Choose a new password</a></p>')
            ->header('X-Order', '7')->attachData('%PDF-1.7 secret content', 'invoice.pdf', 'application/pdf'));
        Mailer::configure(new class implements \Lyn\Mail\TransportInterface {
            public function send(Message $message): string
            {
                throw new \RuntimeException('smtp://app:S3cr/et@1@mail.example.com doesn\'t answer');
            }
        });
        try {
            Mailer::send(Message::make()->from('shop@example.com')->to('eve@example.com')->subject('')->text('Hi'));
        } catch (\RuntimeException) {
        }

        // Requests for the profiler: a page, a server function and one that fails
        $this->app->handle('GET', '/?q=1', ['Host' => 'localhost:8080']);
        $this->app->handle('POST', '/_lyn/rpc', ['Host' => 'localhost:8080', 'Content-Type' => 'application/json', 'X-Lyn-Rpc' => '1'],
            (string) json_encode(['fn' => $ns . '\Ui\Components\save_card', 'args' => ['x']]));
        $this->app->handle('GET', '/api/cards', ['Host' => 'localhost:8080']);

        RemoteRegistry::reset();
        RemoteRegistry::setFetcher(self::gitHub(...));
    }

    /** What GitHub has: a library with one component, its demo, docs and picture */
    public static function gitHub(string $url): array
    {
        $files = [
            '/registry.json' => (string) json_encode(['components' => [[
                'name' => 'StatusBadge', 'version' => '1.1.0', 'category' => 'Feedback', 'author' => 'Jane Dev', 'website' => 'https://janedev.example',
                'contributedAt' => '2026-12-10', 'description' => 'A small pill', 'tags' => ['badge', 'status'],
                'file' => 'components/Feedback/StatusBadge/component/StatusBadge.lyn', 'demo' => 'components/Feedback/StatusBadge/demo/Demo.lyn',
                'docs' => 'components/Feedback/StatusBadge/docs/README.md', 'faq' => 'components/Feedback/StatusBadge/faq/FAQ.md',
                'image' => 'components/Feedback/StatusBadge/preview.png',
            ]]]),
            '/component/StatusBadge.lyn' => "<?php\nnamespace Remote\\Ui;\nfunction StatusBadge(string \$label): mixed { return <span>{\$label}</span>; }\n",
            '/demo/Demo.lyn' => "<?php\nnamespace Remote\\Demo;\nfunction Demo(): mixed { return <StatusBadge label=\"Online\" />; }\n",
            '/docs/README.md' => "# StatusBadge\n\nA **pill**.\n",
            '/faq/FAQ.md' => "## Why?\n\nBecause.\n",
        ];
        if (str_starts_with($url, 'https://api.github.com/repos/')) {
            return ['status' => 200, 'body' => (string) json_encode(['sha' => self::COMMIT])];
        }
        foreach ($files as $end => $body) {
            if (str_ends_with($url, $end)) {
                return ['status' => 200, 'body' => $body];
            }
        }
        return ['status' => 404, 'body' => 'Not Found'];
    }

    public static function clear(): void
    {
        foreach (['LYN_ADMIN_PASSWORD', 'LYN_ADMIN_PASSWORD_HASH', 'APP_ENV', AdminPanel::HOSTS_ENV, 'APP_NAME', 'APP_SECRET'] as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
        Db::reset();
        Env::reset();
        Auth::reset();
        Session::reset();
        Queue::reset();
        Live::reset();
        Schedule::reset();
        Mailer::reset();
        ActivityStore::keepIn(null);
        Cache::reset();
        Mesh::reset();
        Admin::reset();
        Context::resetAll();
        Permissions::clearCache();
        RateLimiter::reset();
        RemoteRegistry::reset();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    public function remove(): void
    {
        self::clear();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function studio(string $action, ?array $body = null): Response
    {
        return $this->app->handle($body === null ? 'GET' : 'POST', Studio::PREFIX . '/api/' . $action,
            ['Host' => 'localhost:8080', 'X-Lyn-Studio' => '1', 'Sec-Fetch-Site' => 'same-origin', 'Content-Type' => 'application/json'],
            $body === null ? '' : (string) json_encode((object) $body));
    }

    public function admin(string $action, ?array $body = null, string $method = 'POST'): Response
    {
        return $this->app->handle($body === null ? 'GET' : $method, AdminPanel::PREFIX . '/api/' . $action,
            ['Host' => 'localhost:8080', 'X-Lyn-Admin' => '1', 'Content-Type' => 'application/json'],
            $body === null ? '' : (string) json_encode((object) $body));
    }

    /**
     * Every answer the pages read, by the address they ask (without the API's prefix).
     *
     * @return array{studio: array<string, mixed>, admin: array<string, mixed>}
     */
    public function answers(): array
    {
        $studio = [];
        foreach (['overview', 'routes', 'services', 'middlewares', 'impersonation', 'db/connections', 'db/tables', 'db/rows?table=users&page=1', 'migrations', 'queue',
            'live', 'schedules', 'mail', 'cache', 'ui/catalog', 'ui/remote?repo=lynjsx/php-components&branch=main'] as $action) {
            $studio[$action] = self::data($this->studio($action), $action);
        }
        foreach ($studio['mail']->messages as $mail) {
            $studio['mail/message?id=' . $mail->id] = self::data($this->studio('mail/message?id=' . $mail->id), 'mail/message');
        }
        // With a file that doesn't compile and one that uses a component there isn't
        file_put_contents($this->dir . '/ui/components/Broken.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Components;\nfunction Broken(): mixed { return <div>; }\n");
        file_put_contents($this->dir . '/ui/components/Lost.lyn', "<?php\nnamespace {$this->ns}\\Ui\\Components;\nfunction Lost(): mixed { return <Missing title=\"x\" />; }\n");
        foreach (['graph', 'diagnostics'] as $action) {
            $studio[$action] = self::data($this->studio($action), $action);
        }
        unlink($this->dir . '/ui/components/Broken.lyn');
        unlink($this->dir . '/ui/components/Lost.lyn');
        foreach (['component/StatusBadge.lyn', 'demo/Demo.lyn', 'docs/README.md', 'faq/FAQ.md'] as $file) {
            $action = 'ui/remote/preview?file=components/Feedback/StatusBadge/' . $file . '&repo=lynjsx/php-components&branch=' . self::COMMIT;
            $studio[$action] = self::data($this->studio($action), $action);
        }
        // After the others: they are requests too
        $studio['profiler'] = self::data($this->studio('profiler'), 'profiler');

        $signedIn = self::data($this->admin('dev-login', ['id' => '1']), 'dev-login');
        Assert::same(true, $signedIn->ok ?? null, 'the quick sign-in of a developer');
        $admin = ['dev-login' => $signedIn];
        foreach (['schema', 'docs', 'rbac', 'rbac/inspect?userId=2&check=cards.view'] as $action) {
            $admin[$action] = self::data($this->admin($action), $action);
        }
        return ['studio' => $studio, 'admin' => $admin];
    }

    /**
     * What an app with nothing in it answers: no pages, .env, jobs, mail or panels, and no database, or an empty one ($dsn).
     *
     * @return array{studio: array<string, mixed>, admin: array<string, mixed>}
     */
    public static function answersOfNothing(?string $dsn = null): array
    {
        self::clear();
        $dir = (string) realpath(sys_get_temp_dir()) . '/lyn_sharedui_' . bin2hex(random_bytes(5));
        mkdir($dir . '/ui', 0777, true);
        file_put_contents($dir . '/lyn.json', (string) json_encode(['name' => 'Empty', 'sources' => ['ui' => 'Sn' . bin2hex(random_bytes(4))]]));
        if ($dsn !== null) {
            Db::connect($dsn);
        }
        RemoteRegistry::setFetcher(static fn (string $url): array => str_ends_with($url, '/registry.json') ? ['status' => 200, 'body' => '{"components":[]}'] : self::gitHub($url));
        try {
            $app = (new App(Project::fromConfigFile($dir . '/lyn.json')))->hot();
            $answers = ['studio' => [], 'admin' => []];
            foreach ([
                'studio' => ['overview', 'routes', 'graph', 'services', 'middlewares', 'impersonation', 'db/connections', 'db/tables', 'migrations', 'queue', 'live', 'schedules', 'mail', 'cache', 'profiler', 'ui/catalog',
                    'ui/remote?repo=lynjsx/php-components&branch=main', 'diagnostics'],
                'admin' => ['schema', 'docs', 'rbac'],
            ] as $side => $actions) {
                foreach ($actions as $action) {
                    $answers[$side][$action] = self::data($app->handle('GET', "/_lyn/{$side}/api/{$action}", ['Host' => 'localhost', 'X-Lyn-' . $side => '1', 'Sec-Fetch-Site' => 'same-origin']), $action);
                }
            }
            foreach (['studio/api/db/rows?table=users' => $dsn === null ? 400 : 404, 'studio/api/mail/message?id=1' => 404, 'admin/api/rbac/inspect?userId=1&check=a.b' => 404, 'admin/login' => 200, 'admin' => 200, 'studio' => 200] as $path => $status) {
                $answer = $app->handle('GET', '/_lyn/' . $path, ['Host' => 'localhost', 'X-Lyn-Admin' => '1', 'X-Lyn-Studio' => '1']);
                Assert::same($status, $answer->status, "{$path}: " . substr($answer->body, 0, 300));
            }
            return $answers;
        } finally {
            self::clear();
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /** The answer's data. Objects stay objects: {} and [] are different answers */
    public static function data(Response $answer, string $what): mixed
    {
        Assert::same(200, $answer->status, "{$what}: {$answer->body}");
        return json_decode($answer->body, false, 512, JSON_THROW_ON_ERROR);
    }
}

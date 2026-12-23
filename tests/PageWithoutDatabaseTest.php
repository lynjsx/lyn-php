<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Http\App;
use Lyn\Lyn;
use Lyn\Permissions;
use Lyn\Project;

/** With Db::register() the database is opened by the first query: a page that asks nothing of it must not open it */
final class PageWithoutDatabaseTest
{
    private string $dir;

    public function run(): void
    {
        $this->dir = sys_get_temp_dir() . '/lyn_nodb_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/ui/Pages', 0777, true);
        try {
            $this->pages();
        } finally {
            Db::reset();
            Auth::reset();
            Permissions::reset();
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    private function pages(): void
    {
        $ns = 'NoDb' . bin2hex(random_bytes(4));
        $files = [
            'Plain' => 'return <p>Plain</p>;',
            'Counter' => '$n = state(0); return <button onClick={fn() => $n++}>{$n}</button>;',
            'Gated' => '$n = state(0); return <div><button onClick={fn() => $n++}>{$n}</button>{$n > 0 ? <b permission="tasks.edit">Edit</b> : null}</div>;',
            'Asks' => '$n = state(0); return <button onClick={fn() => $n++}>{$n > 0 && isAllowed("tasks.edit") ? "may" : "may not"}</button>;',
            'OnServer' => 'return <p>{isAllowed("tasks.edit") ? "may" : "may not"}</p>;',
        ];
        foreach ($files as $name => $body) {
            file_put_contents("{$this->dir}/ui/Pages/{$name}.lyn", "<?php\nnamespace {$ns}\\Pages;\nuse Lyn\\Route;\n#[Route('/" . strtolower($name) . "')]\nfunction {$name}() { {$body} }\n");
        }
        $app = new App(new Project([$this->dir . '/ui' => $ns], $this->dir . '/cache', $this->dir));
        $file = $this->dir . '/app.sqlite';
        $user = null;
        Auth::configure(currentUserResolver: static function () use (&$user): ?array {
            return $user;
        });
        $get = function (string $path) use ($app, $file): array {
            Db::reset();
            Db::register('sqlite:' . $file);
            Permissions::clearCache();
            $answer = $app->handle('GET', $path);
            preg_match('/<meta name="lyn-permissions" content="([^"]*)">/', $answer->body, $m);
            return [$answer->status, Db::isConnected(), isset($m[1]) ? html_entity_decode($m[1]) : null];
        };

        // Nobody has asked anything of the database: it isn't even made
        foreach (['/plain', '/counter', '/nowhere'] as $path) {
            Assert::same([$path === '/nowhere' ? 404 : 200, false, null], $get($path), $path);
        }
        Assert::same(false, is_file($file));

        // Without the tables of roles there is no list; the page looked for them
        Assert::same([200, true, null], $get('/gated'));

        // With them, only the pages that ask in the browser carry the list
        Db::reset();
        Db::register('sqlite:' . $file);
        $role = Permissions::createRole('Editor', permissions: ['tasks.edit']);
        Permissions::createUserGroup('Editors', roleIds: [(int) $role['id']], memberIds: ['7']);
        Assert::same([200, true, '[]'], $get('/gated'), 'a visitor may nothing');
        $user = ['id' => 7];
        foreach (['/gated', '/asks'] as $path) {
            Assert::same([200, true, '["tasks.edit"]'], $get($path), $path);
        }
        foreach (['/plain', '/counter'] as $path) {
            Assert::same([200, false, null], $get($path), "{$path}, with roles and somebody signed in");
        }
        Assert::same([200, true, null], $get('/onserver'), 'what the server alone asks stays on the server');

        // A list of the app's own needs no database, and is sent to the same pages
        Permissions::resolveUsing(static fn (): array => ['reports.view']);
        Assert::same([200, false, '["reports.view"]'], $get('/asks'));
        Assert::same([200, false, null], $get('/counter'));
        Permissions::reset();

        // A page rendered without App
        foreach (['Counter' => [false, false], 'Asks' => [true, true]] as $name => $expected) {
            Db::reset();
            Db::register('sqlite:' . $file);
            $html = Lyn::renderPage(new Project([$this->dir . '/ui' => $ns], $this->dir . '/cache', $this->dir), "{$ns}\\Pages\\{$name}");
            Assert::same($expected, [str_contains($html, 'name="lyn-permissions"'), Db::isConnected()], $name);
        }
        Db::reset();
        Db::register('sqlite:' . $file);
        $html = Lyn::renderPage(new Project([$this->dir . '/ui' => $ns], $this->dir . '/cache', $this->dir), "{$ns}\\Pages\\Counter", compiledBundlePath: '/app.js');
        Assert::contains('name="lyn-permissions"', $html, 'a bundle may hold components that ask');
    }
}

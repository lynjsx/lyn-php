<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Admin\AdminPanel;
use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Dev\PortInfo;
use Lyn\Dev\Studio;
use Lyn\Http\App;
use Lyn\Http\Request;
use Lyn\Project;

require_once __DIR__ . '/SharedUiFixture.php';

/**
 * Studio's and the Admin Console's pages are the files in src/Dev/ui, which every Lyn port serves unchanged: what
 * is served is the file with only its documented placeholders filled in (docs/studio-api.md), the files say
 * nothing about PHP, and what differs between ports comes from the API.
 */
final class SharedUiTest
{
    private const UI = __DIR__ . '/../src/Dev/ui/';

    /** The placeholders each file may have, and nothing else */
    private const PLACEHOLDERS = [
        'studio.html' => ['__STUDIO_GRAPH_JS__'],
        'studio-graph.js' => [],
        'admin.html' => ['__BASE_JSON__', '__ADMIN_TITLE__', '__ADMIN_PREFIX__'],
        'admin-login.html' => ['__BASE_JSON__', '__ADMIN_TITLE__', '__ADMIN_PREFIX__', '__LOGIN_JSON__'],
        'admin-forbidden.html' => ['__BASE_JSON__', '__ADMIN_TITLE__', '__REASON__'],
    ];

    /**
     * The files' SHA-256, which every port's test compares its copies with. This is the only place that has them: a
     * change of a page is a change here and a new copy in every port.
     */
    public const HASHES = [
        'studio.html' => 'b61b1208f682976271e48c3f02322f0183cafb99852bbd93ff229bcf3c431403',
        'studio-graph.js' => '69291bbca5b3c031b65b1c10d7aaad0e07db6b8586d3515fb286b7e72dd87d3c',
        'admin.html' => '9db13d259400e20d6bf354fabc84efa76c0f2383d833af903db3b1ad12124925',
        'admin-login.html' => '6bf88d207a20a44813e0b7640e2326c5bbe7a8d5819b4a17a820387a6501e530',
        'admin-forbidden.html' => 'c0b658c5f8856905640bf945a088e5dd4a6d3075995d7f436e794ab0940e8bcc',
    ];

    public function run(): void
    {
        $this->testFilesAreShared();

        Db::reset();
        Env::reset();
        Auth::reset();
        Session::reset();
        Session::useMemory(true);
        $dir = sys_get_temp_dir() . '/lyn_shared_ui_' . bin2hex(random_bytes(4));
        mkdir($dir . '/ui/pages', 0775, true);
        file_put_contents($dir . '/ui/pages/Index.lyn', "<?php\nnamespace SuApp\\Ui\\Pages;\nfunction Index(): mixed { return <h1>Hi</h1>; }\n");
        try {
            $project = new Project([$dir . '/ui' => 'SuApp\\Ui'], $dir . '/.lyn-cache', $dir);
            $this->testStudio($project);
            $this->testAdmin($project);
        } finally {
            Db::reset();
            Env::reset();
            Auth::reset();
            Session::reset();
            self::rmTree($dir);
        }
    }

    private function testFilesAreShared(): void
    {
        $files = array_values(array_diff(scandir(self::UI) ?: [], ['.', '..']));
        sort($files);
        $expected = array_keys(self::PLACEHOLDERS);
        sort($expected);
        Assert::same($expected, $files, 'src/Dev/ui holds exactly the shared files');
        foreach (self::PLACEHOLDERS as $file => $allowed) {
            $src = (string) file_get_contents(self::UI . $file);
            preg_match_all('/__[A-Z][A-Z_]*[A-Z]__/', $src, $m);
            $found = array_values(array_unique($m[0]));
            sort($found);
            sort($allowed);
            Assert::same($allowed, $found, "{$file} has only its documented placeholders");
            // Nothing about PHP: no language name, PHP syntax or PHP API in the shared files
            Assert::true(stripos($src, 'php') === false, "{$file} doesn't mention PHP");
            foreach (['$app', 'Db::', 'Env::', 'Admin::', '#[Admin', '#[Auth', '.lyn<', '.lyn ', '.lyn"', "'.lyn'", 'bootstrap.php', 'App\\'] as $needle) {
                Assert::true(!str_contains($src, $needle), "{$file} has no '{$needle}'");
            }
            Assert::true(!str_contains($src, "\r"), "{$file} has LF line ends (ports compare it by hash)");
            Assert::same(self::HASHES[$file], hash('sha256', $src), "{$file} is the version every port has: after changing it, put its hash here and copy it to the ports");
        }
        foreach (['studio.html', 'admin.html', 'admin-login.html', 'admin-forbidden.html'] as $page) {
            preg_match_all('/<script>([\s\S]*?)<\/script>/', (string) file_get_contents(self::UI . $page), $scripts);
            Assert::true($scripts[1] !== [], "{$page} has its script inline");
        }
    }

    private function testStudio(Project $project): void
    {
        $app = (new App($project))->hot();
        $page = $app->handle('GET', Studio::PREFIX);
        Assert::same(200, $page->status, 'Studio page');
        $expected = strtr((string) file_get_contents(self::UI . 'studio.html'), [
            '__STUDIO_GRAPH_JS__' => (string) file_get_contents(self::UI . 'studio-graph.js'),
        ]);
        Assert::same($expected, $page->body, 'Studio serves studio.html byte for byte, with the graph view put in');
        Assert::same($expected, Studio::renderHtml(), 'renderHtml() is the served page');

        $ov = json_decode($app->handle('GET', Studio::PREFIX . '/api/overview')->body, true);
        Assert::same(PortInfo::framework(), $ov['framework'] ?? null, 'overview carries framework');
        foreach (['name', 'id', 'lang', 'version', 'fileExt', 'runtime', 'runtimeVersion', 'componentsRepo', 'keywords'] as $key) {
            Assert::true(array_key_exists($key, $ov['framework']), "framework.{$key}");
        }
        Assert::same('.lyn', $ov['framework']['fileExt']);
        Assert::same(PortInfo::STUDIO_FEATURES, $ov['features'] ?? null, 'overview lists every Studio feature');
        Assert::same(29, count($ov['features']), 'the 29 Studio sections of lyn-php');
        Assert::same([], array_intersect(SharedUiFixture::NOT_HERE['features'], $ov['features']), 'and not those it has nothing for');
        Assert::same(PortInfo::studioText(), $ov['text'] ?? null, 'overview carries the port\'s texts');
        $studioPage = (string) file_get_contents(self::UI . 'studio.html');
        preg_match_all("/T\\('([A-Za-z]+)'\\)/", $studioPage, $used);
        foreach (array_unique($used[1]) as $key) {
            Assert::same(!in_array($key, SharedUiFixture::NOT_HERE['text'], true), isset($ov['text'][$key]), "Studio's text '{$key}' comes from the API");
        }
        preg_match_all('/data-f="([a-z.]+)"/', $studioPage, $f);
        foreach (array_unique($f[1]) as $feature) {
            Assert::true(in_array($feature, PortInfo::STUDIO_FEATURES, true), "Studio feature '{$feature}' is a known one");
        }
        // The sections in the page's own list, tab by tab, are the features
        preg_match('/const SECTIONS = \{(.*?)\};/s', $studioPage, $m);
        preg_match_all("/^  (\\w+): \\[(.*?)\\],$/m", $m[1] ?? '', $tabs, PREG_SET_ORDER);
        $sections = [];
        foreach ($tabs as [, $tab, $names]) {
            preg_match_all("/'(\\w+)'/", $names, $of);
            array_push($sections, ...array_map(static fn (string $name): string => "{$tab}.{$name}", $of[1]));
        }
        $listed = array_filter([...PortInfo::STUDIO_FEATURES, ...SharedUiFixture::NOT_HERE['features']], static fn (string $f): bool => str_contains($f, '.') && !in_array($f, ['db.connections', 'diagnostics.files'], true));
        sort($sections);
        sort($listed);
        Assert::same($listed, $sections, 'the page has every section, and no other');
        foreach (['overview', 'routes', 'graph', 'auth', 'db', 'activity', 'ui', 'profiler', 'diagnostics'] as $tab) {
            Assert::contains('data-tab="' . $tab . '"', $studioPage, "Studio tab {$tab}");
        }
    }

    private function testAdmin(Project $project): void
    {
        $vars = static fn (string $title, string $prefix = AdminPanel::PREFIX): array => [
            '__BASE_JSON__' => json_encode($prefix, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            '__ADMIN_TITLE__' => htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
            '__ADMIN_PREFIX__' => htmlspecialchars($prefix, ENT_QUOTES, 'UTF-8'),
        ];
        $local = static fn (string $path, array $headers = []): Request => new Request('GET', $path, [], $headers, '', [], '127.0.0.1');

        // The console: admin.html, with the title and prefix put in
        $title = 'Acme <Ops> & "Co" __LOGIN_JSON__';
        $panel = new AdminPanel($project, title: $title, guard: static fn (): bool => true, prefix: '/ops');
        $page = $panel->handle($local('/ops'));
        Assert::same(200, $page->status, 'Admin page');
        Assert::same(strtr((string) file_get_contents(self::UI . 'admin.html'), $vars($title, '/ops')), $page->body,
            'Admin serves admin.html byte for byte apart from its placeholders (filled in one pass)');

        // The sign-in page: admin-login.html, with what the server knows as JSON
        $login = $panel->handle($local('/ops/login'));
        Assert::same(200, $login->status, 'Admin sign-in page');
        $loginJson = json_encode(['studioUrl' => null, 'devAccounts' => []]);
        Assert::same(strtr((string) file_get_contents(self::UI . 'admin-login.html'), $vars($title, '/ops') + ['__LOGIN_JSON__' => $loginJson]),
            $login->body, 'Admin serves admin-login.html byte for byte apart from its placeholders');
        $withStudio = new AdminPanel($project, guard: static fn (): bool => true, studioUrl: '/_lyn/studio?x=</script>');
        $body = $withStudio->handle($local(AdminPanel::PREFIX . '/login'))->body;
        Assert::contains('const LOGIN = {"studioUrl":"/_lyn/studio?x=\u003C/script\u003E","devAccounts":[]};', $body, 'the Studio link travels as script-safe JSON');

        // Access denied: admin-forbidden.html
        $denied = (new AdminPanel($project, title: 'Ops', guard: static fn (): bool => false))->handle($local(AdminPanel::PREFIX));
        Assert::same(403, $denied->status, 'Admin forbidden page');
        Assert::same(strtr((string) file_get_contents(self::UI . 'admin-forbidden.html'), $vars('Ops') + [
            '__REASON__' => 'Your request was rejected by the configured admin guard.',
        ]), $denied->body, 'Admin serves admin-forbidden.html byte for byte apart from its placeholders');

        // The schema carries framework, features and texts; the docs come from api/docs
        $call = ['x-lyn-admin' => '1'];
        $schema = json_decode($panel->handle($local('/ops/api/schema', $call))->body, true);
        Assert::same(PortInfo::framework(), $schema['framework'] ?? null, 'schema carries framework');
        Assert::same(PortInfo::ADMIN_FEATURES, $schema['features'] ?? null, 'schema lists every Admin feature');
        Assert::same(PortInfo::adminText(), $schema['text'] ?? null, 'schema carries the port\'s texts');
        $adminPage = (string) file_get_contents(self::UI . 'admin.html');
        preg_match_all("/T\\('([A-Za-z]+)'\\)/", $adminPage, $used);
        foreach (array_unique($used[1]) as $key) {
            Assert::true(isset($schema['text'][$key]), "Admin's text '{$key}' comes from the API");
        }
        $docs = json_decode($panel->handle($local('/ops/api/docs', $call))->body, true);
        Assert::same(true, $docs['ok'] ?? null, 'docs API');
        Assert::same(['quickstart', 'discovery', 'attributes', 'groups', 'types', 'fields', 'csv', 'rbac', 'security'],
            array_column($docs['sections'], 'id'), 'the nine Docs sections');
        foreach ($docs['sections'] as $section) {
            foreach (['id', 'label', 'icon', 'keywords', 'html'] as $key) {
                Assert::true(is_string($section[$key] ?? null), "docs section {$section['id']}.{$key}");
            }
            preg_match_all('/\{\{([^{}]*)\}\}/', $section['html'], $tokens);
            foreach ($tokens[1] as $token) {
                Assert::true(preg_match('/^(icon:[a-z0-9-]+:\d+|copy|prefix|rpcPath|mode|count:(total|endpoints|groups|rpcsAll)|widget:discoveryRows)$/', $token) === 1,
                    "docs token {{{$token}}} is a documented one");
            }
        }
        Assert::same(403, $panel->handle($local('/ops/api/docs'))->status, 'docs API needs X-Lyn-Admin');
    }

    private static function rmTree(string $dir): void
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

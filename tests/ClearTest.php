<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\Application;
use Lyn\Dev\ActivityStore;
use Lyn\Http\App;
use Lyn\Mail\Message;
use Lyn\Project;
use Lyn\Runtime\Loader;
use Lyn\Runtime\Path;

/** `lyn clear` and `lyn cache` never delete the app's or somebody else's files, whatever folder lyn.json's "cache" names. */
final class ClearTest
{
    private const MINE = '<?php return ["mine"];';

    /** @var list<string> */
    private array $boxes = [];

    public function run(): void
    {
        require_once __DIR__ . '/CliTest.php'; // StderrCapture
        try {
            $this->foldersOfTheApp();
            $this->otherFolders();
            $this->links();
            $this->whatCannotBeDeleted();
            $this->cacheKeepsTheAppsFiles();
            $this->studiosMails();
        } finally {
            Loader::use(null);
            array_map(self::remove(...), $this->boxes);
        }
    }

    /** A throwaway app in <box>/outer/app, with <box>/outside beside it. Everything below stays in the box. */
    private function app(?string $cache): string
    {
        $temp = Path::of(sys_get_temp_dir());
        $box = $temp . '/lyn clear ü ' . bin2hex(random_bytes(5));
        Assert::true(strlen($temp) > 2 && mkdir($box) && Path::real($box) === $box, "{$box} is in the temp folder");
        $this->boxes[] = $box;
        $app = $box . '/outer/app';
        foreach ([
            'ui/pages/Index.lyn' => "<?php\nnamespace Clr\\Ui\\Pages;\nfunction Index(): mixed { return <p>home</p>; }", 'public/style.css' => 'p {}', 'data/app.sqlite' => '',
            'database/migrations/.gitkeep' => '', 'app/boot.php' => '<?php', 'storage/up.txt' => 'an upload', '.git/HEAD' => 'ref',
            'compiled/mine.php' => self::MINE, 'compiled/ui_mine.php' => self::MINE, 'studio/mail/welcome.json' => '{}',
        ] as $file => $text) {
            self::write("{$app}/{$file}", $text);
        }
        self::write("{$box}/outside/precious.php", 'precious');
        self::cache($app, $cache);
        return $app;
    }

    private static function cache(string $app, ?string $cache): void
    {
        self::write($app . '/lyn.json', (string) json_encode(['sources' => ['ui' => 'Clr\\Ui'], 'pages' => 'ui/pages', 'database' => 'data/app.sqlite'] + ($cache === null ? [] : ['cache' => $cache])));
    }

    private static function write(string $file, string $text): void
    {
        is_dir(dirname($file)) || mkdir(dirname($file), 0777, true);
        file_put_contents($file, $text);
    }

    /** @return array<string, string> everything two levels above the app, with what is in the files */
    private static function all(string $app): array
    {
        $box = dirname($app, 2);
        $out = [];
        $walk = static function (string $dir) use (&$walk, &$out, $box): void {
            foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
                $path = "{$dir}/{$name}";
                $out[substr($path, strlen($box) + 1)] = is_link($path) ? '-> ' . readlink($path) : (is_dir($path) ? 'folder' : (string) file_get_contents($path));
                if (is_dir($path) && !is_link($path)) {
                    $walk($path);
                }
            }
        };
        $walk($box);
        return $out;
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            @chmod($path, 0700);
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
                self::remove("{$path}/{$name}");
            }
            rmdir($path);
        } elseif (!@unlink($path)) {
            @rmdir($path); // a link to a folder on Windows
        }
    }

    /** What a command said, after its exit code: errors on stderr, all else on stdout. */
    private static function lyn(string ...$args): string
    {
        $filter = StderrCapture::start();
        ob_start();
        try {
            $code = (new Application())->run(['lyn', ...$args]);
        } finally {
            $out = (string) ob_get_clean();
            $err = StderrCapture::stop($filter);
        }
        Assert::same([$code !== 0, $code === 0], [$err !== '', $out !== ''], "stdout: {$out} stderr: {$err}");
        return trim("{$code} {$out}{$err}");
    }

    private function refused(string $app, string $cache, string $holds): void
    {
        self::cache($app, $cache);
        $before = self::all($app);
        $said = "lyn.json's \"cache\" is {$cache}, which holds {$holds}: nothing was deleted";
        Assert::same("1 {$said}", self::lyn('clear', $app));
        Assert::throws(static fn () => Project::fromConfigFile($app . '/lyn.json')->clear(), $said);
        Assert::same($before, self::all($app), "every file is there: {$cache}");
    }

    private function foldersOfTheApp(): void
    {
        $app = $this->app(null);
        foreach (['.', './', '..', '../..', 'ui/..', $app] as $self) {
            $this->refused($app, $self, 'the app itself');
        }
        foreach (['ui' => 'ui', 'ui/pages/..' => 'ui', 'public' => 'public', 'data' => 'data/app.sqlite', 'data/app.sqlite' => 'data/app.sqlite',
            'database' => 'database/migrations', 'database/migrations' => 'database/migrations', 'app' => 'app', 'storage' => 'storage', '.git' => '.git',
            'lyn.json' => 'lyn.json'] as $cache => $holds) {
            $this->refused($app, $cache, "the app's {$holds}");
        }
        if (is_dir($app . '/UI')) { // a file system where upper and lower case are the same
            $this->refused($app, 'UI', "the app's ui");
        }
        if (@symlink($app, dirname($app) . '/link') && symlink('public/../ui', $app . '/sources')) {
            $this->refused($app, '../link', 'the app itself');
            $this->refused($app, 'sources', "the app's ui");
        }
        // A database that isn't made yet counts as well, and ".." in its path is no folder of its own
        $app = $this->app(null);
        self::write($app . '/.lyn-cache/other.txt', 'x');
        self::write($app . '/lyn.json', '{"sources": "ui", "database": "public/../.lyn-cache/app.sqlite"}');
        $before = self::all($app);
        Assert::same("1 lyn.json's \"cache\" is .lyn-cache, which holds the app's public/../.lyn-cache/app.sqlite: nothing was deleted", self::lyn('clear', $app));
        Assert::same($before, self::all($app));
        self::write($app . '/tmp/x.txt', 'x');
        self::write($app . '/lyn.json', '{"sources": "ui", "database": "tmp/../data/app.sqlite", "cache": "tmp"}');
        Assert::same("0 Cleared {$app}/tmp.", self::lyn('clear', $app));
    }

    private function otherFolders(): void
    {
        foreach ([null, 'tmp/lyn', '../shared', 'storage/cache'] as $cache) {
            $app = $this->app($cache);
            $dir = $app . '/' . ($cache ?? '.lyn-cache');
            $said = "0 Cleared {$dir}.";
            Assert::same($said, self::lyn('clear', $app), 'without a cache folder');
            Assert::true(!is_dir($dir), 'none is made');

            mkdir($dir, 0777, true);
            foreach (['README.txt', 'manifest.txt', 'Budget/2026.txt', 'compiled/readme.txt', 'data/x', 'studio/on.json'] as $theirs) {
                self::write("{$dir}/{$theirs}", 'theirs');
            }
            if ($cache !== null) {
                self::write("{$dir}/compiled/page.php", self::MINE);
            }
            $before = self::all($app);
            Assert::contains('Compiled 1 file into', self::lyn('cache', $app));
            $made = array_keys(array_diff_key(self::all($app), $before));
            Assert::true(count(preg_grep('~/(manifest|runtime-bundle|compiled/\w+\.[0-9a-f]{10})\.php$~', $made) ?: []) === 3, implode(' ', $made));
            self::write("{$dir}/compiled/ui_a.0123456789.php.0123456789ab.tmp", 'half');
            Assert::same($said, self::lyn('clear', $app));
            $after = self::all($app);
            $kept = preg_grep('~/(\.lock|runtime-version\.php)$~', array_keys($after)) ?: []; // neither is compiled from the app
            if ($cache === null) {
                unset($before['outer/app/.lyn-cache/compiled/ui_a.0123456789.php.0123456789ab.tmp']);
            }
            Assert::same($before, array_diff_key($after, array_flip($kept)), "only what Lyn compiled is gone: {$dir}");
            Assert::contains('home', (new App(Project::fromConfigFile($app . '/lyn.json')))->handle('GET', '/')->body, 'the app runs on');
        }
        $app = $this->app(null);
        self::lyn('cache', $app);
        self::write($app . '/.lyn-cache/compiled/of_an_older_lyn.php', '<?php');
        self::lyn('clear', $app);
        Assert::same([], glob($app . '/.lyn-cache/compiled/*'), 'in .lyn-cache every compiled file goes');
    }

    private function links(): void
    {
        foreach (['.lyn-cache', 'tmp/lyn'] as $cache) {
            $app = $this->app($cache);
            $outside = dirname($app, 2) . '/outside';
            self::write("{$outside}/ui_a.0123456789.php", 'theirs');
            mkdir("{$app}/{$cache}", 0777, true);
            if (!@symlink($outside, "{$app}/{$cache}/compiled")) {
                return; // Windows asks for a right to make links
            }
            symlink("{$outside}/precious.php", "{$app}/{$cache}/manifest.php");
            Assert::same("0 Cleared {$app}/{$cache}.", self::lyn('clear', $app));
            Assert::same(['precious', 'theirs'], [file_get_contents("{$outside}/precious.php"), file_get_contents("{$outside}/ui_a.0123456789.php")], 'no link is followed');
            Assert::same($cache !== '.lyn-cache', is_link("{$app}/{$cache}/compiled"), 'in .lyn-cache the link goes');
        }
        $app = $this->app('tmp');
        symlink(dirname($app, 2) . '/outside', $app . '/tmp');
        self::lyn('cache', $app);
        Assert::same("0 Cleared {$app}/tmp.", self::lyn('clear', $app));
        Assert::same([true, 'precious', false], [is_link($app . '/tmp'), file_get_contents($app . '/tmp/precious.php'), is_file($app . '/tmp/manifest.php')], 'a cache folder that is a link stays one');
    }

    private function whatCannotBeDeleted(): void
    {
        $app = $this->app('notes.txt');
        self::write($app . '/notes.txt', 'mine');
        Assert::same("1 lyn.json's \"cache\" is notes.txt, which isn't a folder: nothing was deleted", self::lyn('clear', $app));
        Assert::same('mine', file_get_contents($app . '/notes.txt'));

        $app = $this->app(null);
        self::lyn('cache', $app);
        chmod($app . '/.lyn-cache/compiled', 0500);
        if (PHP_OS_FAMILY !== 'Windows' && !is_writable($app . '/.lyn-cache/compiled')) { // root writes anyway, and Windows deletes from a read-only folder
            [$file] = glob($app . '/.lyn-cache/compiled/*.php') ?: [''];
            Assert::same("1 Couldn't delete {$file}", self::lyn('clear', $app));
            Assert::true(!is_file($app . '/.lyn-cache/manifest.php'), 'the rest is gone');
        }
        chmod($app . '/.lyn-cache/compiled', 0700);
    }

    private function cacheKeepsTheAppsFiles(): void
    {
        $app = $this->app('.');
        self::lyn('cache', $app);
        self::lyn('cache', $app);
        foreach (['mine', 'ui_mine'] as $name) {
            Assert::same(self::MINE, file_get_contents("{$app}/compiled/{$name}.php"), 'lyn cache deletes only compiled files');
        }
        foreach (['manifest.php', 'runtime-bundle.php', 'runtime-version.php'] as $file) {
            $app = $this->app('.');
            self::write("{$app}/{$file}", self::MINE);
            if ($file === 'runtime-version.php') {
                self::lyn('cache', $app); // it can do without this one
            } else {
                Assert::contains("{$file} isn't one of Lyn's files, and Lyn would write over it: give \"cache\" in lyn.json a folder of its own", self::lyn('cache', $app));
            }
            Assert::same(self::MINE, file_get_contents("{$app}/{$file}"), "{$file} is the app's");
        }
    }

    /** Studio empties its list of mails: with "cache": "." that is the app's own studio/mail. */
    private function studiosMails(): void
    {
        $app = $this->app('.');
        $studio = new ActivityStore($app);
        $studio->renew();
        $studio->addMail((new Message())->to('a@example.com')->subject('Hi')->text('x'), 'log', 'sent', microtime(true));
        Assert::same(1, count($studio->mails()));
        $studio->clearMails();
        Assert::same([[], '{}'], [$studio->mails(), file_get_contents($app . '/studio/mail/welcome.json')], 'the app\'s file stays');
    }
}

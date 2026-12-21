<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cache\ApcuStore;
use Lyn\Cache\ArrayStore;
use Lyn\Cache\Cache;
use Lyn\Cache\FileStore;
use Lyn\Cache\LaravelStore;
use Lyn\Cache\Listing;
use Lyn\Cache\RedisStore;
use Lyn\Cache\Store;
use Lyn\Dev\HmrBinary;
use Lyn\Dev\Studio;
use Lyn\Http\App;
use Lyn\Project;
use Lyn\Schedule\Schedule;
use RuntimeException;
use UnexpectedValueException;

/** The cache: what it keeps and refuses, the same rules on every store, and what happens when the store is down. */
final class CacheTest
{
    private string $dir;

    public function run(): void
    {
        $this->dir = sys_get_temp_dir() . '/lyn_cache_' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0700);
        $log = ini_set('error_log', $this->dir . '/errors.log');
        $redis = null;
        try {
            $this->testValues();
            $this->testArrayStore();
            $this->testFiles();

            $now = 1_800_000_000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $sleep = static function (int $s) use (&$now): void {
                $now += $s;
            };
            $this->rules(new ArrayStore(clock: $clock), $sleep);
            $this->rules(new FileStore("{$this->dir}/rules", $clock), $sleep);

            $dsn = getenv('LYN_TEST_REDIS_DSN');
            if (!is_string($dsn) || $dsn === '') {
                $port = HmrBinary::freePort();
                $redis = proc_open([Assert::php(), __DIR__ . '/redis-server.php', (string) $port], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
                for ($i = 0; $i < 100 && !($up = @fsockopen('127.0.0.1', $port)); $i++) {
                    usleep(50_000);
                }
                $dsn = "redis://127.0.0.1:{$port}/0";
            }
            $this->testRedis($dsn);
            if (function_exists('apcu_enabled') && apcu_enabled()) {
                // APCu tells the time by the request's start on the command line, so nothing ends within one test
                $this->rules(new ApcuStore('lyn:test:' . bin2hex(random_bytes(4)) . ':'), null);
            } else {
                Assert::throws(static fn () => new ApcuStore(), 'APCu is not available');
            }
            $this->testLaravel();
            $this->testFailingStore();
            $this->testDefaultAndStudio();
            $this->testOneServer();
            $this->testAdminColumns();
        } finally {
            Cache::reset();
            Cache::useDefault(null);
            Schedule::reset();
            ini_set('error_log', (string) $log);
            if (is_resource($redis)) {
                proc_terminate($redis);
                proc_close($redis);
            }
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    private function testValues(): void
    {
        $mem = Cache::fake();
        $runs = 0;
        $make = static function () use (&$runs): array {
            $runs++;
            return ['name' => 'Ünïcode', 'price' => 2.0, 'tags' => [], 'on' => false, 'none' => null];
        };
        $first = Cache::remember('p:1', 60, $make);
        $second = Cache::remember('p:1', 60, $make);
        Assert::same(1, $runs);
        Assert::same($make(), $first);
        Assert::same($first, $second, 'a hit and a miss give the same value');

        // false, 0 and '' are values; null is none
        foreach ([false, 0, '', []] as $value) {
            Assert::same($value, Cache::remember('v', 60, static fn (): mixed => $value));
            Assert::same($value, Cache::remember('v', 60, static fn (): mixed => 'again'));
            Assert::true(Cache::has('v'));
            Cache::forget('v');
        }
        Assert::same(null, Cache::remember('n', 60, static fn (): mixed => null));
        Assert::same(false, Cache::has('n'));
        Assert::same('other', Cache::get('n', 'other'));

        // An error keeps nothing
        Assert::throws(static fn () => Cache::remember('e', 60, static fn () => throw new RuntimeException('API is down')), 'API is down');
        Assert::same(false, Cache::has('e'));

        // 0 seconds forgets, and so does null
        Cache::put('z', 1, 60);
        Assert::true(Cache::put('z', 2, 0));
        Assert::same(null, Cache::get('z'));
        Cache::put('z', 1);
        Cache::put('z', null);
        Assert::same(null, Cache::get('z'));

        // No objects: what came back would be something else
        foreach ([new \ArrayObject([1]), ['row' => (object) ['a' => 1]], static fn (): int => 1] as $bad) {
            Assert::throws(static fn () => Cache::put('bad', $bad, 60), 'the cache keeps strings, numbers');
        }
        Assert::throws(static fn () => Cache::put('bad', "\xff", 60), "can't be kept as JSON");
        Assert::throws(static fn () => Cache::increment('c', 1, 0), 'seconds must be >= 1');
        Assert::same(['p:1'], array_column($mem->entries(10), 'key'));
    }

    private function testArrayStore(): void
    {
        $store = new ArrayStore(maxItems: 20);
        for ($i = 0; $i < 100; $i++) {
            $store->put("k{$i}", 'x', 60);
        }
        Assert::true(count($store->entries(1000)) <= 20, 'the store stays within maxItems');
        Assert::same('x', $store->get('k99'));
        Assert::same(null, $store->get('k0'));
        Assert::throws(static fn () => new ArrayStore(0), 'maxItems must be >= 1');
    }

    private function testFiles(): void
    {
        $store = new FileStore("{$this->dir}/a/files");
        $store->put('../../escape', 'kept', null);
        Assert::same('kept', $store->get('../../escape'));
        Assert::same([], glob("{$this->dir}/*escape*"));
        Assert::same(0700, fileperms("{$this->dir}/a/files") & 0777);
        $hash = hash('sha256', '../../escape');
        $file = "{$this->dir}/a/files/" . substr($hash, 0, 2) . "/{$hash}";
        Assert::same(0600, fileperms($file) & 0777);

        // A damaged file is a miss, and the next value replaces it
        foreach (['', 'garbage', "- 999\nshort", "- 12\n"] as $text) {
            file_put_contents($file, $text);
            Assert::same(null, $store->get('../../escape'));
        }
        $store->put('../../escape', 'new', null);
        Assert::same('new', $store->get('../../escape'));

        // flush() leaves what isn't the cache's
        file_put_contents("{$this->dir}/a/files/notes.txt", 'mine');
        file_put_contents(dirname($file) . '/notes.txt', 'mine');
        $store->flush();
        Assert::same(null, $store->get('../../escape'));
        Assert::true(is_file("{$this->dir}/a/files/notes.txt") && is_file(dirname($file) . '/notes.txt'));

        // A folder others can write to could hold their values
        mkdir("{$this->dir}/open");
        chmod("{$this->dir}/open", 0777);
        Assert::throws(fn () => (new FileStore("{$this->dir}/open"))->get('k'), "can't be used");

        // prune() deletes what is over, and only that
        $now = 1000;
        $old = new FileStore("{$this->dir}/old", static function () use (&$now): int {
            return $now;
        });
        $old->put('short', 'x', 10);
        $old->put('long', 'x', 1000);
        $old->put('ever', 'x', null);
        $now = 1020;
        Assert::same(1, $old->prune());
        Assert::same(2, count($old->entries(10)));

        // Processes that add at once all count
        $script = "{$this->dir}/count.php";
        file_put_contents($script, "<?php\nrequire " . var_export(dirname(__DIR__) . '/src/Autoloader.php', true) . ";\n\\Lyn\\Autoloader::register();\n"
            . '$s = new \Lyn\Cache\FileStore($argv[1]);' . "\nfor (\$i = 0; \$i < 200; \$i++) { \$s->increment('n', 1, 60); }\n");
        $procs = [];
        for ($p = 0; $p < 4; $p++) {
            $procs[] = proc_open([Assert::php(), $script, "{$this->dir}/count"], [], $pipes);
        }
        foreach ($procs as $proc) {
            Assert::same(0, proc_close($proc));
        }
        Assert::same('800', (new FileStore("{$this->dir}/count"))->get('n'));
    }

    /** What every store does the same. $sleep lets seconds pass, or is null where that can't be tested. */
    private function rules(Store $store, ?\Closure $sleep): void
    {
        $name = $store::class;
        Assert::same(null, $store->get('k'), $name);
        $store->put('k', 'one', 10);
        $store->put('other', "two\r\n\0 lines", null);
        Assert::same('one', $store->get('k'), $name);
        Assert::same("two\r\n\0 lines", $store->get('other'), $name);
        $store->put('k', 'three', 10);
        Assert::same('three', $store->get('k'), $name);
        $store->forget('k');
        $store->forget('never there');
        Assert::same(null, $store->get('k'), $name);

        Assert::same(1, $store->increment('n', 1, 10), $name);
        Assert::same(6, $store->increment('n', 5, 1000), $name);
        Assert::same(4, $store->increment('n', -2, null), $name);
        Assert::same('4', $store->get('n'), $name);
        $store->put('set', '41', 10);
        Assert::same(42, $store->increment('set', 1, null), $name);
        $store->put('text', '"a"', 10);
        try {
            $store->increment('text', 1, null);
            throw new RuntimeException("{$name} added to text");
        } catch (UnexpectedValueException $e) {
            Assert::contains("isn't a whole number", $e->getMessage());
        }

        if ($store instanceof Listing) {
            $keys = array_column($store->entries(100), 'key');
            sort($keys);
            Assert::same(['n', 'other', 'set', 'text'], $keys, $name);
            Assert::same(2, count($store->entries(2)), $name);
        }
        if ($sleep !== null) {
            $store->put('ends', 'x', 10);
            $sleep(9);
            Assert::same('x', $store->get('ends'), $name);
            $sleep(1);
            Assert::same(null, $store->get('ends'), $name);
            Assert::same(null, $store->get('n'), "{$name}: adding keeps the time the number had");
            Assert::same(1, $store->increment('n', 1, 10), $name);
            Assert::same("two\r\n\0 lines", $store->get('other'), $name);
        }
        $store->flush();
        Assert::same(null, $store->get('other'), $name);
    }

    private function testRedis(string $dsn): void
    {
        $prefix = 'lyn[test]*' . bin2hex(random_bytes(4)) . ':';
        $this->rules(new RedisStore($dsn, $prefix), null);

        // flush() deletes this cache's keys, also the many, and no one else's
        $mine = new RedisStore($dsn, $prefix);
        $other = new RedisStore($dsn, 'lynt' . substr($prefix, 9));
        $other->put('k', 'stays', 60);
        for ($i = 0; $i < 25; $i++) {
            $mine->put("k{$i}", 'x', 60);
        }
        $mine->flush();
        Assert::same([], $mine->entries(100));
        Assert::same('stays', $other->get('k'));
        $other->flush();

        $mine->put('short', 'x', 1);
        Assert::same(1, $mine->increment('count', 1, 1));
        usleep(1_200_000);
        Assert::same(null, $mine->get('short'));
        Assert::same(null, $mine->get('count'));

        Assert::throws(static fn () => new RedisStore($dsn, ''), 'needs a prefix');
        Assert::throws(static fn () => Cache::useRedis('not a dsn'), 'Invalid Redis DSN');
    }

    private function testLaravel(): void
    {
        // Laravel's repository in as many methods as the store calls
        $laravel = new class {
            /** @var array<string, mixed> */
            public array $all = [];
            public function get(string $k): mixed { return $this->all[$k] ?? null; }
            public function put(string $k, mixed $v, int $s): bool { $this->all[$k] = $v; return true; }
            public function forever(string $k, mixed $v): bool { $this->all[$k] = $v; return true; }
            public function add(string $k, mixed $v, ?int $s = null): bool { $new = !isset($this->all[$k]); $this->all[$k] ??= $v; return $new; }
            public function forget(string $k): bool { unset($this->all[$k]); return true; }
            public function increment(string $k, int $by): int { return $this->all[$k] += $by; }
        };
        $laravel->all['app'] = 'stays';
        $this->rules(new LaravelStore(static fn (): mixed => $laravel), null);
        Assert::same('stays', $laravel->all['app']);
    }

    private function testFailingStore(): void
    {
        Cache::useRedis('redis://127.0.0.1:' . HmrBinary::freePort());
        $runs = 0;
        for ($i = 0; $i < 2; $i++) {
            Assert::same('fresh', Cache::remember('k', 60, static function () use (&$runs): string {
                $runs++;
                return 'fresh';
            }));
        }
        Assert::same(2, $runs, 'without its store the page still works');
        Assert::same(false, Cache::put('k', 1, 60));
        Assert::same(false, Cache::forget('k'));
        Assert::same(false, Cache::flush());
        Assert::throws(static fn () => Cache::increment('k'), 'Redis connection failed');
        Assert::same(1, substr_count((string) file_get_contents("{$this->dir}/errors.log"), 'Lyn cache:'), 'logged once, not at every call');
    }

    private function testDefaultAndStudio(): void
    {
        $root = "{$this->dir}/app";
        mkdir("{$root}/ui/Pages", 0777, true);
        file_put_contents("{$root}/ui/Pages/Index.lyn", "<?php\nnamespace CacheT\\Pages;\nuse Lyn\\Cache\\Cache;\nfunction Index(): mixed { \$n = Cache::remember('n', 60, static fn () => random_int(1, PHP_INT_MAX)); return <p>{\$n}</p>; }\n");
        Cache::reset();
        $app = (new App(new Project(["{$root}/ui" => 'CacheT'], "{$root}/.lyn-cache", $root, true)))->hot();
        $one = $app->handle('GET', '/');
        Assert::same(200, $one->status);
        preg_match('/<p>(\d+)/', $one->body, $m);
        Assert::contains("<p>{$m[1]}", $app->handle('GET', '/')->body, 'kept between requests');
        Assert::true(is_dir("{$root}/.lyn-cache/data"), "files in the project's cache folder are the default");

        $local = ['Host' => '127.0.0.1', 'X-Lyn-Studio' => '1', 'Content-Type' => 'application/json'];
        $list = json_decode($app->handle('GET', Studio::PREFIX . '/api/cache', $local)->body, true);
        Assert::same(['FileStore', 'n'], [$list['store'], $list['entries'][0]['key'] ?? null]);
        Assert::true(!str_contains(json_encode($list), $m[1]), 'Studio lists keys, not values');
        $noHeader = $app->handle('POST', Studio::PREFIX . '/api/cache/flush', ['Host' => '127.0.0.1'], '{}');
        Assert::true($noHeader->status >= 400 && Cache::has('n'), 'another site cannot empty the cache');
        $app->handle('POST', Studio::PREFIX . '/api/cache/forget', $local, '{"key":"n"}');
        Assert::same(false, Cache::has('n'));
    }

    /** Whole rows of a users table don't show their secrets in the admin console. */
    private function testAdminColumns(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            return;
        }
        $page = escapeshellarg(dirname(__DIR__) . '/src/Dev/ui/admin.html');
        $out = shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/js/admin-columns.js') . " < {$page}");
        Assert::same([['id', 'email', 'hash', 'tokens_used'], ['id', 'email', 'api_token', 'hash', 'tokens_used']], json_decode((string) $out, true));
    }

    private function testOneServer(): void
    {
        Cache::fake(); // stands for the cache the servers share
        Schedule::reset();
        $runs = 0;
        $task = static function () use (&$runs): void {
            $runs++;
        };
        Schedule::call($task, 'report')->everyMinute()->onOneServer();
        $at = new \DateTimeImmutable('2026-12-19 10:00:05');
        Assert::same('ran', Schedule::runDue($at)[0]['status']);
        Assert::same('skipped_server', Schedule::runDue($at->modify('+20 seconds'))[0]['status']);
        Assert::same('ran', Schedule::runDue($at->modify('+1 minute'))[0]['status']);
        Assert::same(2, $runs);

        // Without the cache nobody knows who runs it: an error, not two runs
        Cache::useRedis('redis://127.0.0.1:' . HmrBinary::freePort());
        $r = Schedule::runDue($at->modify('+2 minutes'))[0];
        Assert::same('failed', $r['status']);
        Assert::same(2, $runs);
    }
}

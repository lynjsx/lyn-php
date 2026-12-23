<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Dev\HmrBinary;
use Lyn\Ui\RemoteRegistry;
use Lyn\Ui\UiKit;

/**
 * Comprehensive coverage for Lyn\Ui\RemoteRegistry and Lyn\Ui\UiKit edge cases,
 * caching, flat & standalone tree layouts, GitHub API fallback, real loopback HTTP fetch retries,
 * and UiKit validation/error branches.
 */
final class UiCoverageTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $this->testUiKitErrorsAndNoNamespace();
            $this->testRemoteRegistryLayoutsCacheFallbackAndErrors();
            $this->testRemoteRegistryRealHttpFetch();
        } finally {
            RemoteRegistry::reset();
            foreach ($this->dirs as $d) {
                self::rmdir($d);
            }
        }
    }

    private function testUiKitErrorsAndNoNamespace(): void
    {
        $dir = $this->tempDir();

        // Unknown built-in component
        Assert::throws(static fn () => UiKit::add('NoSuchWidget', $dir, 'App\\Ui'), 'Unknown UI component');

        // Export missing file & file with no components
        Assert::throws(static fn () => UiKit::export("{$dir}/missing.lyn", "{$dir}/out.json"), 'Component file not found');
        file_put_contents("{$dir}/empty.lyn", "<?php\nfunction helper_only(): int { return 1; }\n");
        Assert::throws(static fn () => UiKit::export("{$dir}/empty.lyn", "{$dir}/out.json"), 'No Lyn components found');

        // Install invalid JSON, missing source, invalid component names
        Assert::throws(static fn () => UiKit::install('{not-json', $dir, 'App\\Ui'), 'Invalid .lyn-ui.json bundle');
        Assert::throws(static fn () => UiKit::install('{"schema":"lyn-ui/v1","name":"Card"}', $dir, 'App\\Ui'), 'missing component source');
        Assert::throws(static fn () => UiKit::install('{"schema":"lyn-ui/v1","name":"!!!","source":"<?php\nfunction X(): mixed { return <p>x</p>; }"}', $dir, 'App\\Ui'), 'Invalid component name');
        Assert::throws(static fn () => UiKit::install('{"schema":"lyn-ui/v1","name":"123Bad","source":"<?php\nfunction X(): mixed { return <p>x</p>; }"}', $dir, 'App\\Ui'), 'Invalid component name');

        // Install source without existing namespace declaration -> inserts namespace; second call without overwrite throws
        $bundle = json_encode([
            'schema' => 'lyn-ui/v1',
            'name' => 'Chip',
            'source' => "<?php\nfunction Chip(): mixed { return <span>ok</span>; }\n",
        ]) ?: '';
        $path = UiKit::install($bundle, $dir, 'UiCov\\Components');
        Assert::contains('namespace UiCov\\Components;', (string) file_get_contents($path));
        Assert::throws(static fn () => UiKit::install($bundle, $dir, 'UiCov\\Components', overwrite: false), 'Component already exists');
    }

    private function testRemoteRegistryLayoutsCacheFallbackAndErrors(): void
    {
        $cacheDir = $this->tempDir();
        $sha = str_repeat('a', 40);

        // 1. Flat layout + category preview image + standalone .lyn + standalone .lyn-ui.json + caching
        $tree = [
            'tree' => [
                ['type' => 'blob', 'path' => 'components/Forms/Input/component/Input.lyn'],
                ['type' => 'blob', 'path' => 'components/Forms/Input/preview/shot.png'],
                ['type' => 'blob', 'path' => 'components/Card/component/Card.lyn'],
                ['type' => 'blob', 'path' => 'components/Card/demo/Demo.lyn'],
                ['type' => 'blob', 'path' => 'components/Card/docs/README.md'],
                ['type' => 'blob', 'path' => 'components/Card/faq/FAQ.md'],
                ['type' => 'blob', 'path' => 'components/Card/preview/card.svg'],
                ['type' => 'blob', 'path' => 'widgets/Badge.lyn'],
                ['type' => 'blob', 'path' => 'bundles/Pill.lyn-ui.json'],
                ['type' => 'blob', 'path' => 'components/EmptyFolder/docs/only.md'],
            ],
        ];
        RemoteRegistry::setFetcher(static function (string $url) use ($sha, $tree): array {
            if (str_contains($url, '/commits/')) {
                return ['status' => 200, 'body' => json_encode(['sha' => $sha]) ?: ''];
            }
            if (str_contains($url, 'registry.json')) {
                return ['status' => 404, 'body' => 'not found'];
            }
            if (str_contains($url, '/git/trees/')) {
                return ['status' => 200, 'body' => json_encode($tree) ?: ''];
            }
            return ['status' => 404, 'body' => ''];
        });

        $first = RemoteRegistry::list('acme/ui', 'main', $cacheDir, refresh: false);
        Assert::same(false, $first['cached'] ?? false);
        $names = array_column($first['items'], 'name');
        Assert::true(in_array('Input', $names, true));
        Assert::true(in_array('Card', $names, true));
        Assert::true(in_array('Badge', $names, true));
        Assert::true(in_array('Pill', $names, true));

        // Second list hits disk cache
        $cached = RemoteRegistry::list('acme/ui', 'main', $cacheDir, refresh: false);
        Assert::same(true, $cached['cached'] ?? false);

        // 2. Empty tree (404 on tree) vs HTTP 500 error on tree
        RemoteRegistry::setFetcher(static function (string $url) use ($sha): array {
            if (str_contains($url, '/commits/')) {
                return ['status' => 200, 'body' => json_encode(['sha' => $sha]) ?: ''];
            }
            if (str_contains($url, '/git/trees/')) {
                return ['status' => 404, 'body' => ''];
            }
            return ['status' => 404, 'body' => ''];
        });
        $empty = RemoteRegistry::list('acme/empty', 'main', $cacheDir, refresh: true);
        Assert::same([], $empty['items']);

        RemoteRegistry::setFetcher(static function (string $url) use ($sha): array {
            if (str_contains($url, '/commits/')) {
                return ['status' => 200, 'body' => json_encode(['sha' => $sha]) ?: ''];
            }
            if (str_contains($url, '/git/trees/')) {
                return ['status' => 500, 'body' => 'boom'];
            }
            return ['status' => 404, 'body' => ''];
        });
        Assert::throws(
            static fn () => RemoteRegistry::list('acme/broken', 'main', $cacheDir, refresh: true),
            'Could not query GitHub repository acme/broken (HTTP 500)',
        );

        // 3. preview: invalid path, raw 404 -> GitHub API /contents/ base64 fallback, and both failing
        Assert::throws(
            static fn () => RemoteRegistry::preview('../secret.lyn', 'acme/ui', 'main'),
            'Invalid remote component file path',
        );

        $fallbackSrc = "<?php\nfunction RawFallback(): mixed { return <b>ok</b>; }\n";
        RemoteRegistry::setFetcher(static function (string $url) use ($sha, $fallbackSrc): array {
            if (str_contains($url, '/commits/')) {
                return ['status' => 200, 'body' => json_encode(['sha' => $sha]) ?: ''];
            }
            if (str_contains($url, 'raw.githubusercontent.com')) {
                return ['status' => 502, 'body' => 'cdn transient 502'];
            }
            if (str_contains($url, '/contents/')) {
                return ['status' => 200, 'body' => json_encode(['content' => base64_encode($fallbackSrc)]) ?: ''];
            }
            return ['status' => 404, 'body' => ''];
        });
        $got = RemoteRegistry::preview('widgets/RawFallback.lyn', 'acme/ui', 'main');
        Assert::same($fallbackSrc, $got['source']);

        RemoteRegistry::setFetcher(static function (string $url) use ($sha): array {
            if (str_contains($url, '/commits/')) {
                return ['status' => 200, 'body' => json_encode(['sha' => $sha]) ?: ''];
            }
            return ['status' => 404, 'body' => 'missing'];
        });
        Assert::throws(
            static fn () => RemoteRegistry::preview('widgets/Gone.lyn', 'acme/ui', 'main'),
            'Could not fetch widgets/Gone.lyn',
        );

        // 4. installPinned() validation errors & no-namespace rewrite & overwrite guard
        $dest = $this->tempDir();
        Assert::throws(
            static fn () => RemoteRegistry::installPinned('readme.txt', $dest, 'UiCov\\Rem', 'acme/ui', 'main', commit: $sha),
            'Only .lyn, .lphp or .lyn-ui.json component files',
        );
        Assert::throws(
            static fn () => RemoteRegistry::installPinned('widgets/Badge.lyn', $dest, 'UiCov\\Rem', 'acme/ui', 'main', commit: 'not-a-sha'),
            'Not a commit SHA',
        );

        // Install .lyn with no namespace declaration -> rewrites namespace; second install without overwrite throws
        RemoteRegistry::setFetcher(static function (string $url) use ($fallbackSrc): array {
            return ['status' => 200, 'body' => $fallbackSrc];
        });
        $inst = RemoteRegistry::installPinned('widgets/RawFallback.lyn', $dest, 'UiCov\\Rem', 'acme/ui', 'main', commit: $sha);
        Assert::contains('namespace UiCov\\Rem;', (string) file_get_contents($inst['path']));
        Assert::throws(
            static fn () => RemoteRegistry::installPinned('widgets/RawFallback.lyn', $dest, 'UiCov\\Rem', 'acme/ui', 'main', overwrite: false, commit: $sha),
            'Component already exists',
        );
        Assert::throws(
            static fn () => RemoteRegistry::installPinned('widgets/123-bad.lyn', $dest, 'UiCov\\Rem', 'acme/ui', 'main', commit: $sha),
            'Invalid component filename',
        );

        // 5. Private validation helper edge cases via ReflectionMethod
        Assert::throws(static fn () => RemoteRegistry::list('acme/ui', 'bad..branch'), 'Invalid branch name');
        $mAsset = new \ReflectionMethod(RemoteRegistry::class, 'isAllowedAssetFile');
        Assert::same(false, $mAsset->invoke(null, '../evil.md'));
        $mImg = new \ReflectionMethod(RemoteRegistry::class, 'isAllowedImageFile');
        Assert::same(false, $mImg->invoke(null, '../evil.png'));
        $mUrl = new \ReflectionMethod(RemoteRegistry::class, 'sanitizeHttpUrl');
        Assert::same(null, $mUrl->invoke(null, '   '));
    }

    private function testRemoteRegistryRealHttpFetch(): void
    {
        RemoteRegistry::reset();

        $srvDir = $this->tempDir();
        $router = "{$srvDir}/router.php";
        $counterFile = "{$srvDir}/count.txt";
        file_put_contents($counterFile, '0');
        file_put_contents($router, <<<PHP
            <?php
            \$path = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
            if (\$path === '/flaky') {
                \$n = (int) file_get_contents({$this->export($counterFile)}) + 1;
                file_put_contents({$this->export($counterFile)}, (string) \$n);
                if (\$n === 1) {
                    http_response_code(503);
                    echo 'busy';
                    return true;
                }
                http_response_code(200);
                echo 'recovered';
                return true;
            }
            if (\$path === '/always503') {
                http_response_code(503);
                echo 'still-busy';
                return true;
            }
            http_response_code(200);
            echo 'ok';
            return true;
            PHP);

        $port = HmrBinary::freePort();
        $proc = proc_open([Assert::php(), '-S', "127.0.0.1:{$port}", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $fetch = new \ReflectionMethod(RemoteRegistry::class, 'fetch');
        try {
            $ready = false;
            for ($i = 0; $i < 60; $i++) {
                $s = @stream_socket_client("tcp://127.0.0.1:{$port}", $en, $es, 0.1);
                if ($s !== false) {
                    fclose($s);
                    $ready = true;
                    break;
                }
                usleep(50_000);
            }
            Assert::true($ready, 'remote registry test server started');

            // 503 on attempt 1 -> retries -> 200 on attempt 2
            $res = $fetch->invoke(null, "http://127.0.0.1:{$port}/flaky");
            Assert::same(200, $res['status']);
            Assert::same('recovered', $res['body']);

            // 503 on all 3 attempts -> returns 503
            $res503 = $fetch->invoke(null, "http://127.0.0.1:{$port}/always503");
            Assert::same(503, $res503['status']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }

        // Unreachable port throws after 3 attempts
        $deadPort = HmrBinary::freePort();
        Assert::throws(
            static fn () => $fetch->invoke(null, "http://127.0.0.1:{$deadPort}/unreachable"),
            'Failed to fetch',
        );
    }

    private function export(string $s): string
    {
        return var_export($s, true);
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_uicov_' . bin2hex(random_bytes(5));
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

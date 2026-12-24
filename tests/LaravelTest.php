<?php

declare(strict_types=1);

namespace Lyn\Tests;

/**
 * The Laravel adapter as a whole, in an app made of stand-ins for Laravel's classes (Laravel itself is not a
 * dependency): the service provider, its routes, controllers, middleware and artisan commands. It runs in a
 * process of its own (tests/laravel/app.php), so the stand-ins never meet the other tests.
 */
final class LaravelTest
{
    private string $base = '';

    public function run(): void
    {
        $this->base = sys_get_temp_dir() . '/lyn_laravel_' . bin2hex(random_bytes(4));
        try {
            $this->makeApp();
            $r = $this->runApp();
            $this->provider($r);
            $this->controllers($r);
            $this->routesFile($r);
            $this->commands($r);
        } finally {
            Os::remove($this->base);
        }
    }

    private function makeApp(): void
    {
        $files = [
            'resources/lyn/Hello.lyn' => <<<'PHP'
                <?php
                namespace App\Ui;

                function Hello(string $name): mixed
                {
                    $n = state(0);
                    return <p>Hello {$name} <button onClick={() => $n++}>{$n}</button></p>;
                }
                PHP,
            'resources/lyn/Pages/Index.lyn' => <<<'PHP'
                <?php
                namespace App\Ui\Pages;

                function Index(): mixed
                {
                    return <main><h1>Home page</h1></main>;
                }
                PHP,
            'resources/lyn/Pages/NotFound.lyn' => <<<'PHP'
                <?php
                namespace App\Ui\Pages;

                function NotFound(): mixed
                {
                    return <p>No such page</p>;
                }
                PHP,
            'resources/lyn/api.lyn' => <<<'PHP'
                <?php
                namespace App\Ui;

                use Lyn\Route;

                #[Route('/api/ping')]
                function ping(): array
                {
                    return ['ok' => true];
                }
                PHP,
            'broken/Pages/Index.lyn' => "<?php\nnamespace Broken\\Ui\\Pages;\n\nfunction Index(): mixed\n{\n    return <p>;\n}\n",
            'resources/views/.keep' => '',
            'public/.keep' => '',
            // Stands in for lyn-hmr: writes down how it was started
            'fake-hmr' => "#!/bin/sh\necho \"\$@\" > \"\$0.args\"\n",
        ];
        foreach ($files as $path => $content) {
            @mkdir(dirname("{$this->base}/{$path}"), 0777, true);
            file_put_contents("{$this->base}/{$path}", $content);
        }
        chmod("{$this->base}/fake-hmr", 0755);
        $this->base = (string) realpath($this->base);
    }

    /** @return array<string, mixed> */
    private function runApp(): array
    {
        [$output, $rc] = Os::php([__DIR__ . '/laravel/app.php', $this->base]);
        Assert::same(0, $rc, "tests/laravel/app.php failed:\n{$output}");
        $r = json_decode($output, true);
        Assert::true(is_array($r), "tests/laravel/app.php printed no JSON:\n{$output}");
        return $r;
    }

    /** @param array<string, mixed> $r */
    private function provider(array $r): void
    {
        Assert::same(['/_lyn/rpc', true, true, false], $r['config'], "config/lyn.php's defaults under the app's own values");
        Assert::same([true, false], $r['debugScripts'], 'components\' code for debugging: LYN_DEBUG, or lyn.assets.debug');
        Assert::same(['/resources/lyn' => 'App\Ui'], $r['sources'], 'source folders that do not exist are left out');
        Assert::same(['Lyn\Laravel\Http\InjectAssets'], $r['middleware'], 'the middleware is pushed onto the kernel');
        Assert::true($r['rateLimitDir'], "#[RateLimit] buckets under the app's storage/framework");
        Assert::same(['optimize' => 'lyn:cache', 'clear' => 'lyn:clear', 'key' => 'lyn'], $r['optimizes'], 'part of php artisan optimize');
        Assert::same(['lyn.php'], $r['published']);
        Assert::same([
            'Lyn\Laravel\Console\CacheCommand', 'Lyn\Laravel\Console\ClearCommand', 'Lyn\Laravel\Console\CheckCommand',
            'Lyn\Laravel\Console\ListCommand', 'Lyn\Laravel\Console\MakeComponentCommand', 'Lyn\Laravel\Console\ServeCommand',
        ], $r['commands']);
        Assert::same([
            "<?php echo app(\\Lyn\\Integration\\Islands::class)->render('App\\Ui\\Hello', ['name' => \$name]); ?>",
            '<?php echo app(\Lyn\Integration\Islands::class)->scripts(); ?>',
        ], $r['directives']);
        Assert::same([true, false, false, false], $r['hmr'], 'hot reloading: on for local debug apps, off when configured, in production and in unit tests');
        Assert::same(['/_lyn/rpc', '/_lyn/hmr', null, 'n0nce'], $r['islands'], "the islands service, with Vite's CSP nonce when Vite is there");
        Assert::contains('Hello Ann', $r['helper'], 'lyn() renders a component');
        Assert::same([['/resources/lyn' => 'App\Ui'], true], $r['fromJson'], 'lyn.json wins over config, and its bootstrap file runs');
    }

    /** @param array<string, mixed> $r */
    private function controllers(array $r): void
    {
        Assert::same([200, true], $r['hmrController']);
        Assert::same([200, true, true, true], $r['page'], 'a page, with the CSRF token for server functions and the app locale');
        Assert::same([404, true, false], $r['notFound'], 'NotFound.lyn for unknown URLs; no token without a session');
        Assert::same([404, '{"error":"Not Found"}'], $r['endpoint404']);
        Assert::same(404, $r['runtime404'], 'only the runtime parts are served');
        Assert::same([200, 'no-cache'], $r['runtimeOld'], 'an old ?v= is not cached for a year');
        Assert::true($r['noIslands'], 'a page without islands gets no scripts');
        Assert::true($r['streamed'], 'streamed responses are left alone');
    }

    /** @param array<string, mixed> $r */
    private function routesFile(array $r): void
    {
        Assert::same([
            ['post', '/_lyn/rpc', 'Lyn\Laravel\Http\RpcController', 'web', 'name:lyn.rpc'],
            ['get', '/_lyn/lyn.js', 'Lyn\Laravel\Http\RuntimeController', 'name:lyn.runtime'],
            ['get', '/_lyn/hmr', 'Lyn\Laravel\Http\HmrController', 'name:lyn.hmr'],
            ['match', 'GET,HEAD', '/api/ping', 'Lyn\Laravel\Http\EndpointController', 'api'],
            ['get', '/', 'Lyn\Laravel\Http\PageController', 'web'],
            ['fallback', 'Lyn\Laravel\Http\PageController', 'web'],
        ], $r['routes'], 'the runtime, server functions, hot reloading, endpoints, pages and NotFound');
        Assert::same(['post', 'get', 'get'], $r['pagesOff'], 'pages off: no pages and no endpoints');
        Assert::same(['post', 'get', 'get'], $r['brokenInConsole'], 'a project whose routes cannot be read leaves artisan working');
        Assert::same('RuntimeException', $r['brokenInRequest'], 'and fails a request');
    }

    /** @param array<string, mixed> $r */
    private function commands(array $r): void
    {
        [$code, , $lines] = $r['check'];
        Assert::same(0, $code);
        Assert::same(1, count($lines));
        Assert::true(str_starts_with($lines[0], 'info: '), 'lyn:check: ' . implode("\n", $lines));

        [$code, $printed, $lines] = $r['checkBroken'];
        Assert::same(1, $code);
        Assert::true(is_array(json_decode($printed, true)), 'lyn:check --format=json prints JSON: ' . $printed);
        Assert::same([], $lines, 'and nothing else');

        [$code, $printed] = $r['list'];
        Assert::same(0, $code);
        Assert::true(is_array($printed), 'lyn:list --json');

        [$code, , $lines] = $r['cacheBroken'];
        Assert::same(1, $code);
        Assert::same('error: Lyn components were not cached: fix the problems above first.', end($lines));
        Assert::same([0, '', ['info: Lyn components cached successfully.'], []], $r['cache']);
        Assert::same([0, '', ['info: Compiled Lyn components cleared successfully.'], []], $r['clear']);

        Assert::same([0, '', ['info: Component [made/Cart/LineItem.lyn] created successfully.'], []], $r['make']);
        Assert::contains('namespace App\Made\Cart;', (string) $r['madeFile']);
        Assert::contains('state(', (string) $r['madeFile'], '--island: with state');
        Assert::same(0, $r['makePlain'][0]);
        Assert::true(!str_contains((string) $r['plainFile'], 'namespace'), 'a folder without a namespace');
        Assert::same([1, '', ['error: No source directory is configured in config/lyn.php'], []], $r['makeNoSources']);

        [$code, , $lines, $calls] = $r['serveFallback'];
        Assert::same(0, $code);
        Assert::contains('Hot reloading is off here', $lines[0]);
        Assert::contains('No lyn-hmr binary', $lines[1]);
        Assert::same([['serve', ['--host' => '127.0.0.1', '--port' => '8123']]], $calls, 'falls back to php artisan serve');
        Assert::same(1, $r['serveUpstreamNoBinary'][0], 'with --upstream there is nothing to fall back to');
        if (Os::WINDOWS) {
            return; // the stand-in for lyn-hmr is a shell script
        }
        [$code, $printed, $lines] = $r['serve'];
        Assert::same(0, $code);
        Assert::contains('Server running on [http://127.0.0.1:8123]', implode("\n", $lines));
        Assert::contains('Ctrl+C', $printed);
        Assert::true(preg_match('~^-listen 127\.0\.0\.1:8123 -upstream 127\.0\.0\.1:\d+ -quiet .* -- \S+ ' . preg_quote($this->base, '~') . '/artisan serve --host=127\.0\.0\.1 --port=\d+$~', trim($r['serveArgs'])) === 1, 'lyn-hmr in front of php artisan serve: ' . $r['serveArgs']);
    }
}

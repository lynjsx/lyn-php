<?php

declare(strict_types=1);

namespace Lyn\Cli;

use Lyn\Compiler\CompileError;
use Lyn\Compiler\SourceFile;
use Lyn\Dev\Hmr;
use Lyn\Dev\HmrBinary;
use Lyn\Lyn;
use Lyn\Project;
use RuntimeException;
use Throwable;

final class Application
{
    /** Every command and the options it takes; null: its own business (an editor starts lsp with options of its own) */
    private const COMMANDS = [
        'new' => ['minimal', 'api', 'saas', 'preset', 'ext'],
        'serve' => ['host', 'port', 'root', 'title', 'no-hot', 'poll', 'split', 'replicas', 'worker-ports', 'service'],
        'check' => ['format'],
        'list' => ['json'],
        'build' => ['out', 'root', 'title'],
        'cache' => [],
        'clear' => [],
        'compile' => ['out-php', 'out-js'],
        'migrate' => ['dir'],
        'migrate:rollback' => ['dir', 'steps'],
        'migrate:status' => ['dir'],
        'make:page' => [],
        'make:component' => ['island'],
        'make' => ['island'],
        'make:migration' => ['dir'],
        'make:model' => ['migration', 'm', 'dir'],
        'make:crud' => ['fields', 'virtual', 'auth', 'public', 'force'],
        'ui:list' => [],
        'ui:add' => ['all', 'force'],
        'ui:export' => ['out', 'name', 'version', 'author', 'description', 'tags'],
        'ui:install' => ['force'],
        'schedule:list' => [],
        'schedule:run' => ['studio'],
        'schedule:work' => ['once'],
        'queue:work' => ['queue', 'sleep', 'lease', 'once', 'stop-when-empty', 'max-jobs'],
        'queue:status' => [],
        'queue:failed' => [],
        'queue:retry' => ['all'],
        'split:plan' => ['host', 'port', 'replicas'],
        'service:keygen' => [],
        'hmr' => ['release', 'to', 'os', 'arch'],
        'lsp' => null,
        'version' => [],
        'help' => null,
    ];

    /** Options of a command that isn't for everybody to use */
    private const INTERNAL_OPTIONS = ['studio'];

    public function run(array $argv): int
    {
        $args = array_slice($argv, 1);
        $command = $args[0] ?? 'help';
        $command = ['--help' => 'help', '-h' => 'help', '--version' => 'version', '-V' => 'version'][$command] ?? $command;
        $rest = array_slice($args, 1);
        if ($command !== 'lsp' && array_intersect($rest, ['--help', '-h']) !== []) {
            $command = 'help';
        }

        try {
            $this->refuseUnknownOptions($command, $rest);
            return match ($command) {
                'new' => $this->handleNew($rest),
                'compile' => $this->handleCompile($rest),
                'build' => $this->handleBuild($rest),
                'serve' => $this->handleServe($rest),
                'check' => $this->handleCheck($rest),
                'list' => $this->handleList($rest),
                'cache' => $this->handleCache($rest),
                'clear' => $this->handleClear($rest),
                'make' => $this->handleMake($rest),
                'make:component' => $this->handleMake($rest, true),
                'make:page' => $this->handleMakePage($rest),
                'make:model' => $this->handleMakeModel($rest),
                'make:crud' => $this->handleMakeCrud($rest),
                'make:migration' => $this->handleMakeMigration($rest),
                'ui:list' => $this->handleUiList(),
                'ui:add' => $this->handleUiAdd($rest),
                'ui:export' => $this->handleUiExport($rest),
                'ui:install' => $this->handleUiInstall($rest),
                'migrate' => $this->handleMigrate($rest),
                'migrate:rollback' => $this->handleMigrateRollback($rest),
                'migrate:status' => $this->handleMigrateStatus($rest),
                'queue:work' => $this->handleQueueWork($rest),
                'queue:status' => $this->handleQueueStatus($rest),
                'queue:failed' => $this->handleQueueFailed($rest),
                'queue:retry' => $this->handleQueueRetry($rest),
                'schedule:list' => $this->handleScheduleList($rest),
                'schedule:run' => $this->handleScheduleRun($rest),
                'schedule:work' => $this->handleScheduleWork($rest),
                'split:plan' => $this->handleSplitPlan($rest),
                'service:keygen' => $this->handleServiceKeygen($rest),
                'lsp' => $this->handleLsp($rest),
                'hmr' => $this->handleHmr($rest),
                'help' => $this->handleHelp(),
                'version' => $this->handleVersion(),
                default => $this->handleUnknown($command),
            };
        } catch (CompileError $e) {
            fwrite(STDERR, "[lyn] Compile error: {$e->getMessage()}\n");
            return 1;
        } catch (Throwable $e) {
            fwrite(STDERR, "[lyn] Error: {$e->getMessage()}\n");
            return 1;
        }
    }

    /** A misspelled option would leave out what was asked for, and nothing would say so. */
    private function refuseUnknownOptions(string $command, array $args): void
    {
        $known = self::COMMANDS[$command] ?? null;
        if ($known === null) {
            return;
        }
        [, $flags] = $this->parseArgs($args);
        foreach (array_keys($flags) as $flag) {
            if (!in_array((string) $flag, $known, true)) {
                $dash = static fn (string $name): string => (strlen($name) === 1 ? '-' : '--') . $name;
                $shown = array_map($dash, array_values(array_diff($known, self::INTERNAL_OPTIONS)));
                throw new RuntimeException('Unknown option ' . $dash((string) $flag) . " for `lyn {$command}`. "
                    . ($shown === [] ? 'It takes none' : 'It takes ' . implode(', ', $shown)) . '; see `lyn help`');
            }
        }
    }

    private function handleCompile(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $file = $positional[0] ?? null;
        if ($file === null) {
            fwrite(STDERR, "Usage: lyn compile <file.lyn> [--out-php=path] [--out-js=path]\n");
            return 1;
        }
        if (!is_file($file)) {
            fwrite(STDERR, "File not found: {$file}\n");
            return 1;
        }

        [$project] = $this->open($file);
        if ($project !== null) {
            $compiled = $project->compileFile($file);
        } else {
            try {
                // (with its path: the browser code's source map points at the file)
                $compiled = Lyn::compileSource((string) file_get_contents($file), \Lyn\Runtime\Path::of($file));
            } catch (CompileError $e) {
                throw $e->withPath($file);
            }
        }

        if (isset($flags['out-php'])) {
            file_put_contents($flags['out-php'], $compiled->phpCode);
            echo "Wrote compiled PHP -> {$flags['out-php']}\n";
        }
        if (isset($flags['out-js'])) {
            file_put_contents($flags['out-js'], $compiled->jsCode);
            echo "Wrote compiled JS  -> {$flags['out-js']}\n";
        }

        if (!isset($flags['out-php']) && !isset($flags['out-js'])) {
            echo "=== Components ===\n";
            echo implode(', ', $compiled->componentNames) ?: '(none)';
            echo "\n\n=== Server Functions (called from event handlers) ===\n";
            echo implode(', ', $compiled->serverFunctions) ?: '(none)';
            echo "\n\n=== Compiled PHP ===\n{$compiled->phpCode}\n";
            echo "\n=== Compiled JS ===\n" . ($compiled->jsCode !== '' ? $compiled->jsCode : '(static, zero JS)') . "\n";
        }

        return 0;
    }

    private function handleBuild(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        [$project, $file] = $this->open($positional[0] ?? null, preferProject: true);

        $outDir = $flags['out'] ?? 'dist';
        $root = $flags['root'] ?? 'App';
        $title = $flags['title'] ?? $project?->title() ?? 'Lyn App';
        if ($project !== null && !isset($flags['root'])) {
            $project->refresh();
            $names = array_map(static fn (string $fqn): string => substr((string) strrchr('\\' . $fqn, '\\'), 1), array_keys($project->components()));
            if (!in_array('App', $names, true)) {
                fwrite(STDERR, "`lyn build` writes one component as static files (lyn build --root=Counter), and there is none named App here.\n"
                    . "An app with pages needs PHP and no build. On the server: composer install --no-dev, vendor/bin/lyn cache, vendor/bin/lyn migrate, and serve public/.\n");
                return 1;
            }
        }

        $artifacts = Lyn::build(
            sourcePath: $project ?? $file,
            outDir: $outDir,
            rootComponent: $root,
            title: $title,
        );

        echo "Built Lyn app into {$outDir}/:\n";
        echo "  HTML:    {$artifacts['html']}\n";
        echo "  JS:      {$artifacts['js']}\n";
        echo "  Runtime: {$artifacts['runtime']}\n";

        if ($artifacts['serverFunctions'] !== []) {
            $list = implode('(), ', $artifacts['serverFunctions']) . '()';
            $target = $project !== null ? 'your Lyn\\Project' : "'{$file}'";
            fwrite(STDERR, "\n[lyn] Warning: event handlers call server functions ({$list}).\n"
                . "  A static build has no PHP backend, so these calls will fail unless the page is served by PHP\n"
                . "  and POST /_lyn/rpc is routed to \\Lyn\\Lyn::serveRpc({$target}).\n");
        }

        return 0;
    }

    private function handleCheck(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        [$project, $file] = $this->open($positional[0] ?? null, preferProject: true);
        $format = $flags['format'] ?? 'text';

        if ($project === null) {
            try {
                Lyn::compileSource((string) file_get_contents($file));
                $problems = [];
            } catch (CompileError $e) {
                $problems = [$e->withPath($file)];
            }
            $fileCount = 1;
        } else {
            $problems = $project->check();
            $fileCount = count($project->files());
        }

        [$out, $summary, $code] = Reports::check($problems, $format, $fileCount, $project);
        echo $out;
        fwrite(STDERR, $summary);
        return $code;
    }

    private function handleList(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        [$project] = $this->open($positional[0] ?? null, preferProject: true, requireProject: true);
        $project->refresh();
        echo Reports::list($project, isset($flags['json']));

        $problems = $project->problems();
        if ($problems !== []) {
            fwrite(STDERR, "\n" . count($problems) . " file(s) have problems; run `lyn check` to see them.\n");
        }
        return 0;
    }

    private function handleCache(array $args): int
    {
        [$positional] = $this->parseArgs($args);
        [$project] = $this->open($positional[0] ?? null, preferProject: true, requireProject: true);
        $problems = $project->freeze();
        foreach ($problems as $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
        }
        if ($problems !== []) {
            fwrite(STDERR, "Not cached: fix the problems above first.\n");
            return 1;
        }
        $n = count($project->files());
        echo "Compiled {$n} file" . ($n === 1 ? '' : 's') . " into {$project->cacheDir()} (frozen: sources are no longer checked for changes; run `lyn clear` to undo).\n";
        return 0;
    }

    private function handleClear(array $args): int
    {
        [$positional] = $this->parseArgs($args);
        [$project] = $this->open($positional[0] ?? null, preferProject: true, requireProject: true);
        try {
            $project->clear();
        } catch (RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            return 1;
        }
        echo "Cleared {$project->cacheDir()}.\n";
        return 0;
    }

    /** `make` counts folders from the first source folder, `make:component` from the components folder. */
    private function handleMake(array $args, bool $inComponents = false): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $name = $positional[0] ?? null;
        if ($name === null) {
            fwrite(STDERR, "Usage: lyn " . ($inComponents ? 'make:component' : 'make') . " <Folder/ComponentName> [target] [--island]\n");
            return 1;
        }
        [$project] = $this->open($positional[1] ?? null, preferProject: true, requireProject: true);
        $sources = $project->sources();
        $dir = array_key_first($sources);
        $namespace = $sources[$dir];
        if ($inComponents) {
            [$dir, $namespace] = $project->componentsTarget();
            $name = (string) preg_replace('~^[/\\\\]*components[/\\\\]+~i', '', $name);
        }
        $path = Scaffold::component($name, $dir, $namespace, isset($flags['island']), $project->extension());
        echo 'Created ' . $project->display($path) . "\n";
        return 0;
    }

    private function handleMakePage(array $args): int
    {
        [$positional] = $this->parseArgs($args);
        $name = $positional[0] ?? null;
        if ($name === null) {
            fwrite(STDERR, "Usage: lyn make:page <Folder/PageName> [target]\n");
            return 1;
        }
        [$project] = $this->openApp($positional[1] ?? null);
        [$pagesDir, $namespace] = $project->pagesTarget();
        $path = Scaffold::component($name, $pagesDir, $namespace, false, $project->extension(), page: true);
        $project->refresh();
        echo 'Created ' . $project->display($path) . "\n";
        $url = $this->urlOf($project, $path);
        if ($url !== null) {
            echo "Its address, once `" . $this->command($project) . " serve` runs: {$url}\n";
        }
        return 0;
    }

    /** Where `lyn serve` shows the page in that file, or null. */
    private function urlOf(Project $project, string $path): ?string
    {
        $route = $project->routes()->forComponent($project->namespaceOf(dirname($path)) . '\\' . SourceFile::name($path));
        return $route === null ? null : 'http://127.0.0.1:' . ($project->port() ?? 8080) . $route->path;
    }

    /**
     * The lyn command as it can be typed in the current folder: vendor/bin/lyn, or `lyn` when that name on the PATH is
     * this program, or else its whole path.
     */
    private function command(?Project $project = null): string
    {
        $self = dirname(__DIR__, 2) . '/bin/lyn';
        if ($project !== null && is_file('vendor/bin/lyn')) {
            return 'vendor/bin/lyn';
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_file($dir . '/lyn') && is_executable($dir . '/lyn')) {
                return realpath($dir . '/lyn') === realpath($self) ? 'lyn' : self::quote($self);
            }
        }
        return self::quote($self);
    }

    /** One word for a shell, quoted when it needs to be. */
    private static function quote(string $word): string
    {
        if (preg_match('~^[A-Za-z0-9_./:@%+,-]+\z~', $word) === 1 && $word[0] !== '-') {
            return $word;
        }
        $word = $word !== '' && $word[0] === '-' ? './' . $word : $word;
        return PHP_OS_FAMILY === 'Windows' ? '"' . $word . '"' : "'" . str_replace("'", "'\\''", $word) . "'";
    }

    private function handleServe(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $host = $flags['host'] ?? '127.0.0.1';
        $rootComponent = $flags['root'] ?? 'App';
        $hot = !isset($flags['no-hot']);
        if ($hot && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false) {
            // Lyn Studio answers only to localhost and IP addresses unless told otherwise (against DNS
            // rebinding); a name given with --host is the developer's own, so Studio answers to it too
            $studioHosts = getenv(\Lyn\Dev\Studio::HOSTS_ENV);
            putenv(\Lyn\Dev\Studio::HOSTS_ENV . '=' . ltrim((is_string($studioHosts) ? $studioHosts : '') . ',' . $host, ','));
        }

        // (in a checkout of Lyn itself: its first example)
        $target = $positional[0] ?? (Project::findConfig((string) getcwd()) === null && is_file('examples/app.lyn') ? 'examples/app.lyn' : null);
        [$project, $file, $projectCode] = $this->open($target, preferProject: true);
        $title = $flags['title'] ?? $project?->title() ?? 'Lyn Dev Server';
        // --port, else "port" in lyn.json, else 8080
        $port = $flags['port'] ?? (string) ($project?->port() ?? 8080);
        if (self::portIsTaken($host, $port)) {
            fwrite(STDERR, "[lyn] Port {$port} is already in use on {$host}, perhaps by another `lyn serve`. Stop that program, or choose another port: --port=" . ((int) $port < 65535 ? (int) $port + 1 : 8081) . "\n");
            return 1;
        }
        if ($project !== null) {
            $project->refresh();
            $sourceCode = $projectCode;
            $label = "project {$project->cacheDir()}";
        } else {
            $sourceCode = var_export((string) \Lyn\Runtime\Path::real($file), true);
            $label = "entry: {$file}";
        }

        $frameworkRoot = dirname(__DIR__, 2);
        $routerPath = \Lyn\Runtime\PrivateDir::temp('dev') . '/router_' . getmypid() . '.php';
        $docRoot = null;

        if ($project !== null && ($project->routes()->all() !== [] || $project->routes()->endpoints() !== [])) {
            // A project with pages or endpoints: serve the whole app, the way public/index.php with \Lyn\Http\App does
            $public = $project->publicDir();
            $docRoot = $public !== null && is_dir($public) ? $public : null;
            $routerCode = $this->pagesRouter($frameworkRoot, $projectCode, $docRoot, $hot);
            $pages = count($project->routes()->all());
            $endpoints = count($project->routes()->endpoints());
            $label = "{$pages} page" . ($pages === 1 ? '' : 's')
                . ($endpoints > 0 ? ", {$endpoints} endpoint" . ($endpoints === 1 ? '' : 's') : '')
                . ", navigation: {$project->navigation()}"
                . ($docRoot !== null ? ', static files from ' . $project->display($docRoot) : '');
            $rootComponent = null;
        } else {
            if ($project !== null) {
                $rootComponent = $project->resolveComponentName($rootComponent);
            }
            $routerCode = $this->componentRouter($frameworkRoot, $sourceCode, $rootComponent, $title, $hot);
        }

        file_put_contents($routerPath, $routerCode);
        register_shutdown_function(static fn () => @unlink($routerPath));

        $splitChildren = [];
        $serviceFlag = isset($flags['service']) && trim($flags['service']) !== '' ? trim($flags['service']) : null;
        $splitFlag = isset($flags['split']);
        $replicas = max(1, min(8, (int) ($flags['replicas'] ?? 1)));

        if ($serviceFlag !== null) {
            putenv('LYN_SERVICE=' . $serviceFlag);
            echo "Lyn service node '{$serviceFlag}' starting on http://{$host}:{$port}\n";
            $key = getenv('INTERNAL_SERVICE_KEY');
            if (!is_string($key) || trim($key) === '') {
                $key = \Lyn\Config\Env::get('INTERNAL_SERVICE_KEY');
            }
            if ((!is_string($key) || trim($key) === '') && !\Lyn\Service\ServiceAuth::hasPublicKeys()) {
                fwrite(STDERR, "[lyn] Warning: INTERNAL_SERVICE_KEY is not set, so this node refuses every call. Set the gateway's key in its environment or .env.\n");
            }
        } elseif ($splitFlag && $project !== null) {
            $discovered = \Lyn\Service\Mesh::discoverServices($project);
            if ($discovered === []) {
                echo "[lyn] --split: no #[Service('name')] server functions found; running in single-process mode.\n";
            } else {
                $secret = getenv('INTERNAL_SERVICE_KEY');
                if (!is_string($secret) || trim($secret) === '') {
                    $secret = \Lyn\Config\Env::get('INTERNAL_SERVICE_KEY');
                }
                if (!is_string($secret) || trim($secret) === '') {
                    $secret = bin2hex(random_bytes(24));
                }
                putenv('INTERNAL_SERVICE_KEY=' . $secret);

                $splitMap = [];
                $workerPorts = isset($flags['worker-ports'])
                    ? self::portRange((string) $flags['worker-ports'], count($discovered) * $replicas) : null;
                echo "Lyn split cluster:\n";
                echo "  gateway    -> http://{$host}:{$port} (primary)\n";

                foreach ($discovered as $svcName => $fns) {
                    $svcUrls = [];
                    for ($r = 0; $r < $replicas; $r++) {
                        $svcPort = $workerPorts !== null ? array_shift($workerPorts) : HmrBinary::freePort();
                        $svcAddr = "{$host}:{$svcPort}";
                        $svcUrls[] = "http://{$svcAddr}/_lyn/rpc";

                        $workerCmd = [self::php(), '-S', $svcAddr];
                        if ($docRoot !== null) {
                            array_push($workerCmd, '-t', $docRoot);
                        }
                        $workerCmd[] = $routerPath;

                        $env = array_merge($_ENV, getenv() ?: [], [
                            'LYN_SERVICE' => $svcName,
                            'INTERNAL_SERVICE_KEY' => $secret,
                        ]);
                        $proc = @proc_open($workerCmd, [0 => ['pipe', 'r'], 1 => ['file', 'php://stdout', 'w'], 2 => ['file', 'php://stderr', 'w']], $pipes, null, $env);
                        if (is_resource($proc)) {
                            if (isset($pipes[0]) && is_resource($pipes[0])) {
                                fclose($pipes[0]);
                            }
                            $splitChildren[] = $proc;
                        }
                    }
                    $splitMap[$svcName] = $svcUrls;
                    $fnCount = count($fns);
                    echo sprintf("  %-10s -> %s (%d fn%s, %d replica%s)\n", $svcName, implode(', ', $svcUrls), $fnCount, $fnCount === 1 ? '' : 's', $replicas, $replicas === 1 ? '' : 's');
                }

                putenv('LYN_SERVICE=gateway');
                putenv('LYN_SPLIT_SERVICES=' . json_encode($splitMap, JSON_UNESCAPED_SLASHES));

                register_shutdown_function(static function () use (&$splitChildren): void {
                    foreach ($splitChildren as $proc) {
                        if (is_resource($proc)) {
                            @proc_terminate($proc);
                            @proc_close($proc);
                        }
                    }
                    $splitChildren = [];
                });
            }
        }

        // Pushed hot reloading: the lyn-hmr binary takes the port and runs PHP behind it
        $binary = $hot && !isset($flags['poll']) ? HmrBinary::find() : null;
        $problem = $binary !== null ? HmrBinary::problem($binary) : null;
        $binary = $problem === null ? $binary : null;
        $reload = !$hot ? '' : ($binary !== null ? ', hot reloading: push' : ', hot reloading: polling');

        echo "Lyn dev server running at http://{$host}:{$port} ({$label}"
            . ($rootComponent !== null ? ", root: <{$rootComponent} />" : '') . $reload . ")\n";
        if ($hot && $project !== null && $rootComponent === null) {
            // Both are for this computer: with --host=0.0.0.0 (a phone on the network), open them at localhost
            $here = in_array($host, ['0.0.0.0', '::', '[::]'], true) ? 'localhost' : $host;
            echo "Lyn Studio UI: http://{$here}:{$port}/_lyn/studio\n";
            $activity = new \Lyn\Dev\ActivityStore($project->cacheDir());
            $activity->renew();
            $activity->pruneMails();
            echo "Lyn Admin UI:  http://{$here}:{$port}/_lyn/admin\n";
        }
        if ($problem !== null) {
            echo $problem . "\n";
        } elseif ($hot && $binary === null && !isset($flags['poll'])) {
            echo "Run `lyn hmr install` to push changes to the browser the moment you save, instead of polling.\n";
        }
        echo "Press Ctrl+C to stop.\n";

        if ($binary !== null) {
            $internal = '127.0.0.1:' . HmrBinary::freePort();
            $server = [self::php(), '-S', $internal];
            if ($docRoot !== null) {
                array_push($server, '-t', $docRoot);
            }
            $server[] = $routerPath;
            $hmr = new Hmr($project ?? (string) \Lyn\Runtime\Path::real((string) $file), $docRoot);
            // The binary starts PHP, which inherits this: its router takes the client's address from the binary
            putenv(HmrBinary::PROXY_ENV . '=1');
            $exitCode = HmrBinary::run(HmrBinary::command($binary, $hmr, "{$host}:{$port}", $internal, $server));
            @unlink($routerPath);
            return $exitCode;
        }

        $server = [self::php(), '-S', "{$host}:{$port}"];
        if ($docRoot !== null) {
            array_push($server, '-t', $docRoot);
        }
        $server[] = $routerPath;
        // Waits so the router file is removed after Ctrl+C, and passes a SIGTERM on to the server
        $exitCode = HmrBinary::run($server);
        foreach ($splitChildren as $proc) {
            if (is_resource($proc)) {
                @proc_terminate($proc);
                @proc_close($proc);
            }
        }
        @unlink($routerPath);

        return $exitCode;
    }

    /**
     * Inspects `#[Service('...')]` functions and prints a ready-to-run split cluster plan
     * (worker commands + `LYN_SPLIT_SERVICES` env var for production or local scaling).
     */
    /** Prints a new Ed25519 keypair for a mesh caller named $name, as the two env lines to set. */
    private function handleServiceKeygen(array $args): int
    {
        [$positional] = $this->parseArgs($args);
        $name = trim((string) ($positional[0] ?? 'gateway'));
        if ($name === '' || preg_match('/^[A-Za-z0-9_.-]+$/', $name) !== 1) {
            fwrite(STDERR, "[lyn] service:keygen: the service name may use letters, digits, '.', '_' and '-'.\n");
            return 1;
        }
        $pair = \Lyn\Service\ServiceAuth::generateKeypair();
        fwrite(STDERR, "# On '{$name}' only (keep it secret):\n");
        echo "LYN_SERVICE_SIGNING_KEY={$pair['secret']}\n";
        fwrite(STDERR, "# On every service '{$name}' calls (add to the list, comma-separated):\n");
        echo "LYN_SERVICE_PUBLIC_KEYS={$name}:{$pair['public']}\n";
        return 0;
    }

    private function handleSplitPlan(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        [$project] = $this->open($positional[0] ?? null, preferProject: true);
        if ($project === null) {
            fwrite(STDERR, "[lyn] split:plan requires a Lyn project (lyn.json).\n");
            return 1;
        }
        $host = $flags['host'] ?? '127.0.0.1';
        $basePort = max(1024, (int) ($flags['port'] ?? $project->port() ?? 8080));
        $replicas = max(1, min(16, (int) ($flags['replicas'] ?? 1)));

        $discovered = \Lyn\Service\Mesh::discoverServices($project);
        if ($discovered === []) {
            echo "No #[Service('name')] server functions found in this project.\n";
            return 0;
        }

        $nextPort = $basePort + 1;
        $map = [];
        echo "Discovered services (" . count($discovered) . "):\n";
        foreach ($discovered as $svcName => $fns) {
            $urls = [];
            for ($r = 0; $r < $replicas; $r++) {
                $p = $nextPort++;
                $urls[] = "http://{$host}:{$p}/_lyn/rpc";
                echo "  worker: LYN_SERVICE={$svcName} lyn serve --service={$svcName} --port={$p}\n";
            }
            $map[$svcName] = $urls;
            echo "  functions ({$svcName}): " . implode(', ', $fns) . "\n";
        }
        echo "\nPrimary gateway env:\n";
        echo "  LYN_SERVICE=gateway\n";
        echo "  LYN_SPLIT_SERVICES='" . json_encode($map, JSON_UNESCAPED_SLASHES) . "'\n";
        return 0;
    }

    /**
     * The php binary that runs the dev server: the one running lyn, unless that is phpdbg (`phpdbg bin/lyn serve`),
     * whose -S sets the SAPI name instead of starting a server; then the php CLI installed next to it.
     */
    private static function php(): string
    {
        $cli = PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
        return PHP_SAPI === 'phpdbg' && is_file($cli) ? $cli : PHP_BINARY;
    }

    /** The dev server's router for a project with pages: every URL goes to \Lyn\Http\App. */
    private function pagesRouter(string $frameworkRoot, string $projectCode, ?string $docRoot, bool $hot): string
    {
        return sprintf(
            <<<'PHP'
<?php
require_once %s;
\Lyn\Autoloader::register();
// Behind the lyn-hmr binary: the client's own address, not the binary's 127.0.0.1
\Lyn\Dev\HmrBinary::trustProxiedClient();

// Files in public/ (images, CSS) are served as they are, but never dotfiles (.env, .git, .htaccess) other than
// .well-known, and never through a link that leads outside public/
if (%s && ($_SERVER['REQUEST_URI'] ?? '/') !== '/') {
    $path = \Lyn\Http\Request::pathOf($_SERVER['REQUEST_URI']);
    $file = realpath($_SERVER['DOCUMENT_ROOT'] . $path);
    if ($file !== false && is_file($file) && str_starts_with($file, realpath($_SERVER['DOCUMENT_ROOT']) . DIRECTORY_SEPARATOR)
        && preg_match('#/\.(?!well-known/)#', str_replace('\\', '/', $path)) !== 1) {
        return false;
    }
}

// Development, for a browser on this computer only: exception messages, and components' code readable, with source
// maps to the .lyn files
\Lyn\Dev\ErrorPage::startRequest();
// PHP's notices and deprecations go to this terminal, never into a response (a server function's JSON, a page)
\Lyn\Dev\ErrorPage::logNotices(\Lyn\Lyn::sourceOfCompiled(...));
try {
    $app = new \Lyn\Http\App(%s);
    if (%s) {
        $app->hot(%s); // saving a .lyn file updates open pages, keeping their state
    }
    $app->run();
} catch (\Throwable $e) {
    \Lyn\Dev\ErrorPage::unanswered($e)->send();
}
return true;
PHP,
            var_export($frameworkRoot . '/src/Autoloader.php', true),
            $docRoot !== null ? 'true' : 'false',
            $projectCode,
            $hot ? 'true' : 'false',
            var_export($docRoot, true),
        );
    }

    /** The dev server's router for one root component at /. */
    private function componentRouter(string $frameworkRoot, string $sourceCode, string $rootComponent, string $title, bool $hot): string
    {
        return sprintf(
            <<<'PHP'
<?php
require_once %s;
\Lyn\Autoloader::register();
// Behind the lyn-hmr binary: the client's own address, not the binary's 127.0.0.1
\Lyn\Dev\HmrBinary::trustProxiedClient();

$uri = \Lyn\Http\Request::pathOf($_SERVER['REQUEST_URI'] ?? '/');
// Development, for a browser on this computer only: exception messages, and components' code readable, each its own
// script with a source map to its .lyn file
\Lyn\Dev\ErrorPage::startRequest();
$source = %s;
// PHP's notices and deprecations go to this terminal, never into a response (a server function's JSON, a page)
\Lyn\Dev\ErrorPage::logNotices(\Lyn\Lyn::sourceOfCompiled(...));
if ($source instanceof \Lyn\Project) {
    $source->runBootstrap();
}

if ($uri === '/lyn.js') {
    $part = isset($_GET['part']) && is_string($_GET['part']) ? $_GET['part'] : null;
    if (!\Lyn\Runtime\BrowserRuntime::isPart($part)) {
        http_response_code(404);
        return true;
    }
    header('Content-Type: application/javascript; charset=utf-8');
    echo \Lyn\Runtime\BrowserRuntime::source($part);
    return true;
}

if ($uri === '/_lyn/rpc') {
    \Lyn\Lyn::serveRpc($source);
    return true;
}

$hot = %s;
if ($hot && $uri === \Lyn\Dev\Hmr::PATH) {
    (new \Lyn\Dev\Hmr($source))->response()->send();
    return true;
}

if ($uri === '/' || $uri === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    try {
        echo \Lyn\Lyn::renderPage(
            sourcePath: $source,
            rootComponent: %s,
            title: %s,
            runtimePath: '/lyn.js',
            headExtra: $hot ? '<meta name="lyn-hmr" content="' . \Lyn\Dev\Hmr::PATH . '">' : '',
            runtimeParts: \Lyn\Runtime\BrowserRuntime::parts(false, $hot),
        );
    } catch (\Throwable $e) {
        \Lyn\Dev\ErrorPage::unanswered($e)->send();
    }
    return true;
}

http_response_code(404);
echo 'Not Found';
return true;
PHP,
            var_export($frameworkRoot . '/src/Autoloader.php', true),
            $sourceCode,
            $hot ? 'true' : 'false',
            var_export($rootComponent, true),
            var_export($title, true),
        );
    }

    /**
     * Opens what a command was pointed at: a lyn.json, a directory (with or without lyn.json), or a
     * .lyn file (which belongs to a project if a lyn.json above it lists its folder).
     *
     * @return array{0: Project|null, 1: string|null, 2: string} the project, the single file, and PHP code that
     *         recreates the project (for the dev server's router)
     */
    private function open(?string $target, bool $preferProject = false, bool $requireProject = false): array
    {
        if ($target === null) {
            $config = Project::findConfig((string) getcwd());
            if ($config === null) {
                throw self::noApp((string) getcwd());
            }
            return $this->openConfig($config);
        }
        if (str_ends_with($target, '.json') && is_file($target)) {
            return $this->openConfig((string) \Lyn\Runtime\Path::real($target));
        }
        if (is_dir($target)) {
            $dir = (string) \Lyn\Runtime\Path::real($target);
            if (is_file($dir . '/lyn.json')) {
                return $this->openConfig($dir . '/lyn.json');
            }
            if (Project::findConfig($dir) === null && !self::holdsSource($dir)) {
                throw self::noApp($dir);
            }
            $cache = \Lyn\Runtime\PrivateDir::temp('cache') . '/' . substr(sha1($dir), 0, 12);
            $project = new Project([$dir], $cache, (string) getcwd());
            $code = 'new \Lyn\Project([' . var_export($dir, true) . '], ' . var_export($cache, true) . ', ' . var_export((string) getcwd(), true) . ')';
            return [$project, null, $code];
        }
        if (!is_file($target)) {
            throw new RuntimeException("Not found: {$target}");
        }
        $config = Project::findConfig($target);
        if ($config !== null) {
            [$project, , $code] = $this->openConfig($config);
            if ($project->contains($target)) {
                return [$project, $target, $code];
            }
        }
        if ($requireProject) {
            throw new RuntimeException("{$target} is a single file; this command works on a project (a directory or lyn.json)");
        }
        return [null, $target, ''];
    }

    private static function noApp(string $dir): RuntimeException
    {
        return new RuntimeException("There is no lyn.json in {$dir} or above: lyn new my-app makes an app");
    }

    /** Whether a folder has a .lyn or .lphp file somewhere: such a folder can be checked and served without a lyn.json. */
    private static function holdsSource(string $dir): bool
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $f): bool => !in_array($f->getFilename(), ['vendor', 'node_modules', '.git'], true),
            ),
            flags: \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($files as $file) {
            if ($file->isFile() && SourceFile::is($file->getFilename())) {
                return true;
            }
        }
        return false;
    }

    /**
     * For a command about an app (its database, its generators): the lyn.json at or above the target, which must be there.
     *
     * @return array{0: Project, 1: null, 2: string}
     */
    private function openApp(?string $target): array
    {
        if ($target !== null && !file_exists($target)) {
            throw new RuntimeException("Not found: {$target}");
        }
        $from = $target ?? (string) getcwd();
        $config = $target !== null && is_file($target) && str_ends_with($target, '.json')
            ? (string) \Lyn\Runtime\Path::real($target) : Project::findConfig($from);
        return $this->openConfig($config ?? throw self::noApp((string) realpath(is_dir($from) ? $from : dirname($from))));
    }

    /** The app's bootstrap for a command. Its migrations wait: they are for `lyn migrate`, and for the app when it is served. */
    private static function boot(Project $project): void
    {
        \Lyn\Db\Migrator::whileHeld($project->runBootstrap(...));
    }

    /** @return array{0: Project, 1: null, 2: string} */
    private function openConfig(string $config): array
    {
        return [Project::fromConfigFile($config), null, '\Lyn\Project::fromConfigFile(' . var_export($config, true) . ')'];
    }

    private function handleHmr(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $action = $positional[0] ?? 'status';
        if ($action === 'install') {
            $release = $flags['release'] ?? null;
            $name = HmrBinary::fileName($flags['os'] ?? null, $flags['arch'] ?? null);
            echo 'Downloading ' . $name . ' from ' . HmrBinary::RELEASES . ($release !== null ? " ({$release})" : ' (latest)') . "...\n";
            $path = HmrBinary::install($release, $flags['to'] ?? null, $flags['os'] ?? null, $flags['arch'] ?? null);
            $version = HmrBinary::version($path);
            echo "Installed {$path}" . ($version !== null ? " ({$version})" : '') . "\n";
            if ($version !== null && !HmrBinary::isCurrent($path)) {
                echo 'That build is older than this Lyn: it doesn\'t watch .lphp files, or can\'t tell the visitors of a tunnel from you. So `lyn serve` doesn\'t use it:'
                    . " pages poll for changes. Install the build of this Lyn's own release (it may still be on its way there).\n";
                return 1;
            }
            $named = getenv('LYN_HMR_BIN');
            if (is_string($named) && $named !== '' && realpath($named) !== realpath($path)) {
                echo "But LYN_HMR_BIN names {$named}, and `lyn serve` uses that one: unset LYN_HMR_BIN to use this build.\n";
                return 0;
            }
            echo "`lyn serve` now pushes changes to the browser.\n";
            return 0;
        }
        if ($action !== 'status') {
            fwrite(STDERR, "Usage: lyn hmr [status] | lyn hmr install [--release=v1.0.0] [--to=dir]\n");
            return 1;
        }
        $binary = HmrBinary::find();
        if ($binary === null) {
            echo 'No lyn-hmr binary for this machine (' . HmrBinary::fileName() . "): pages poll for changes.\n";
            echo "Install it with `lyn hmr install`, or set LYN_HMR_BIN to its path.\n";
            return 1;
        }
        $version = HmrBinary::version($binary);
        if ($version === null) {
            echo "{$binary} doesn't run on this machine. Run `lyn hmr install` for this machine's build.\n";
            return 1;
        }
        echo "{$binary}\n{$version}\n";
        $problem = HmrBinary::problem($binary);
        if ($problem !== null) {
            echo $problem . "\n";
            return 1;
        }
        return 0;
    }

    private function handleNew(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $dir = $positional[0] ?? null;
        if ($dir === null) {
            fwrite(STDERR, "Usage: lyn new <directory> [--minimal|--api|--saas|--preset=default|minimal|api|saas] [--ext=lyn|lphp]\n");
            return 1;
        }
        $preset = 'default';
        if (isset($flags['minimal'])) {
            $preset = 'minimal';
        } elseif (isset($flags['api'])) {
            $preset = 'api';
        } elseif (isset($flags['saas'])) {
            $preset = 'saas';
        } elseif (isset($flags['preset']) && is_string($flags['preset'])) {
            $preset = $flags['preset'];
        }

        $created = AppScaffold::createApp($dir, $preset, $flags['ext'] ?? SourceFile::EXTENSIONS[0]);
        echo "Created Lyn app ({$preset} preset) in {$dir}/:\n";
        foreach ($created as $rel) {
            echo "  + {$rel}\n";
        }
        if ($preset !== 'minimal' && !extension_loaded('pdo_sqlite')) {
            echo "\nThe app keeps its data in SQLite, and this PHP has no pdo_sqlite. Ubuntu and Debian: sudo apt install php-sqlite3\n";
        }
        $cd = in_array(rtrim($dir, '/\\'), ['.', ''], true) ? '' : '  cd ' . self::quote($dir) . "\n";
        echo "\nNext steps:\n{$cd}  composer install\n  vendor/bin/lyn serve\n  Open http://127.0.0.1:8080" . ($preset === 'api' ? '/api/items' : '') . " and http://127.0.0.1:8080/_lyn/studio\n"
            . ($preset === 'default' || $preset === 'saas' ? "  Make your account at http://127.0.0.1:8080/register\n" : '');
        return 0;
    }

    private function handleMakeModel(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $name = $positional[0] ?? null;
        if ($name === null) {
            fwrite(STDERR, "Usage: lyn make:model <Name> [target] [--migration] [--dir=app/Models]\n");
            return 1;
        }
        [$project] = $this->openApp($positional[1] ?? null);
        $root = $project->basePath();
        $modelsDir = $flags['dir'] ?? ($root . '/app/Models');
        $path = AppScaffold::createModel($name, $modelsDir);
        echo "Created model: {$path}\n";

        if (isset($flags['migration']) || isset($flags['m'])) {
            $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
            $mig = AppScaffold::createMigration("create_{$snake}s_table", $project->migrationsDir());
            echo "Created migration: {$mig}\n";
        }
        return 0;
    }

    private function handleMakeCrud(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $model = $positional[0] ?? null;
        if ($model === null) {
            fwrite(STDERR, "Usage: lyn make:crud <Model> [target] [--fields=name:string,price:float] [--virtual] [--public] [--force]\n");
            return 1;
        }
        if (isset($flags['auth'], $flags['public'])) {
            throw new RuntimeException('--public opens the page for everybody, --auth asks for a sign-in: give one of them');
        }
        [$project] = $this->openApp($positional[1] ?? null);
        self::boot($project);
        [$pagesDir, $namespace] = $project->pagesTarget();

        $fields = isset($flags['fields']) ? UiScaffold::parseFields($flags['fields']) : null;
        $res = UiScaffold::generateCrud(
            modelOrName: $model,
            pagesDir: $pagesDir,
            namespace: $namespace,
            fields: $fields,
            virtual: isset($flags['virtual']),
            auth: !isset($flags['public']),
            public: isset($flags['public']),
            overwrite: isset($flags['force']),
            project: $project,
        );

        echo "Generated CRUD page: {$res['path']}\n";
        echo "  Component: {$res['component']}\n";
        echo "  Table:     {$res['table']}\n";
        echo "  Mode:      " . (isset($flags['virtual']) ? 'VirtualList' : 'Paginated DataTable') . "\n";
        if ($res['migration'] !== null) {
            echo '  Migration: ' . $project->display($res['migration']) . " (makes the table)\n";
        }
        $lyn = $this->command($project);
        $at = 'http://127.0.0.1:' . ($project->port() ?? 8080);
        $path = $project->routes()->forComponent($res['component'])?->path;
        echo "\nNext steps:\n" . ($res['migrate'] ? "  {$lyn} migrate\n" : '') . "  {$lyn} serve\n"
            . ($path !== null ? "  Open {$at}{$path}\n" : '') . "\n" . $this->whoMayOpen($project, $res['access'], $at);
        return 0;
    }

    /** Who may open a page of make:crud, and the way in. */
    private function whoMayOpen(Project $project, string $access, string $at): string
    {
        if ($access === 'public') {
            return "Everybody may open the page and change its rows, also signed out (--public).\n";
        }
        $who = $access === 'admin' ? 'Only an account with the role admin may open the page' : 'Whoever is signed in may open the page and change its rows';
        $login = \Lyn\Auth::loginRedirect();
        if ($project->routes()->match($login) === null) {
            return "{$who}, and this app has no sign-in page yet ({$login}): make one, as in an app of `lyn new`, or make the page again with --public --force, open to everybody.\n";
        }
        $signUp = $project->routes()->match('/register') !== null ? ": sign up at {$at}/register" : ": sign in at {$at}{$login}";
        if ($access !== 'admin') {
            return $who . $signUp . ".\n";
        }
        $table = \Lyn\Auth::tableName();
        return "{$who}{$signUp}, then give your account the role:\n"
            . "  php -r 'require \"vendor/autoload.php\"; Lyn\\Project::fromConfigFile(\"lyn.json\")->runBootstrap(); echo Lyn\\Db\\Db::table(\"{$table}\")->where(\"email\", \$argv[1])->update([\"role\" => \"admin\"]), \" account changed\\n\";' you@example.com\n";
    }

    private function handleUiList(): int
    {
        echo "Shareable Lyn UI Components:\n\n";
        foreach (\Lyn\Ui\UiKit::catalog() as $item) {
            echo sprintf("  %-14s v%-6s %s\n", $item['name'], $item['version'], $item['description']);
            echo "  " . str_repeat(' ', 22) . 'Tags: ' . implode(', ', $item['tags']) . "\n\n";
        }
        echo "Install into your project: lyn ui:add <Component> [target]\n";
        echo "Export your own to share:  lyn ui:export <file.lyn> [--out=dist/ui/Name.lyn-ui.json]\n";
        echo "Install a shared bundle:   lyn ui:install <bundle.lyn-ui.json> [target]\n";
        return 0;
    }

    private function handleUiAdd(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $all = isset($flags['all']);
        $name = $all ? null : $positional[0] ?? null;
        if ($name === null && !$all) {
            fwrite(STDERR, "Usage: lyn ui:add <Component>|--all [target] [--force]\n");
            return 1;
        }
        [$destDir, $namespace, $project] = $this->componentsTarget($positional[$all ? 0 : 1] ?? null);
        if ($name === null) {
            foreach (array_keys(\Lyn\Ui\UiKit::catalog()) as $component) {
                $there = !isset($flags['force']) && array_filter(SourceFile::EXTENSIONS, static fn (string $e): bool => is_file("{$destDir}/{$component}.{$e}")) !== [];
                echo $there ? "Kept {$component}, which is there already (--force overwrites it)\n"
                    : 'Added UI component: ' . \Lyn\Ui\UiKit::add($component, $destDir, $namespace, isset($flags['force']), $project?->extension() ?? SourceFile::EXTENSIONS[0]) . "\n";
            }
            return 0;
        }
        $path = \Lyn\Ui\UiKit::add($name, $destDir, $namespace, overwrite: isset($flags['force']), extension: $project?->extension() ?? SourceFile::EXTENSIONS[0]);
        echo "Added UI component: {$path} (namespace {$namespace})\n";
        return 0;
    }

    private function handleUiExport(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $file = $positional[0] ?? null;
        if ($file === null) {
            fwrite(STDERR, "Usage: lyn ui:export <file.lyn> [--out=path.lyn-ui.json] [--version=1.0.0] [--author=...] [--description=...]\n");
            return 1;
        }
        $name = $flags['name'] ?? SourceFile::name($file);
        $out = $flags['out'] ?? (\Lyn\Runtime\Path::slashes(getcwd() ?: '.') . '/dist/ui/' . $name . '.lyn-ui.json');
        $meta = array_filter([
            'name' => $name,
            'version' => $flags['version'] ?? null,
            'author' => $flags['author'] ?? null,
            'description' => $flags['description'] ?? null,
            'tags' => isset($flags['tags']) ? array_map('trim', explode(',', $flags['tags'])) : null,
        ], static fn (mixed $v): bool => $v !== null);

        // The project the file is in, if any: the component may use others of it
        $bundle = \Lyn\Ui\UiKit::export($file, $out, $meta, Project::locate($file));
        echo "Exported shareable UI bundle: {$out}\n";
        echo '  Components: ' . implode(', ', $bundle['components']) . "\n";
        return 0;
    }

    private function handleUiInstall(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $bundle = $positional[0] ?? null;
        if ($bundle === null) {
            fwrite(STDERR, "Usage: lyn ui:install <bundle.lyn-ui.json> [target] [--force]\n");
            return 1;
        }
        [$destDir, $namespace, $project] = $this->componentsTarget($positional[1] ?? null);
        $path = \Lyn\Ui\UiKit::install($bundle, $destDir, $namespace, overwrite: isset($flags['force']), project: $project);
        echo "Installed UI component: {$path} (namespace {$namespace})\n";
        return 0;
    }

    /** @return array{0: string, 1: string, 2: Project|null} the folder, its namespace and the project */
    private function componentsTarget(?string $target): array
    {
        [$project] = $this->open($target, preferProject: true);
        if ($project !== null) {
            // "components" in lyn.json, else ui/components (or an older project's ui/Components)
            return [...$project->componentsTarget(), $project];
        }
        return [\Lyn\Runtime\Path::slashes(getcwd() ?: '.') . '/ui/components', 'App\\Ui\\Components', null];
    }

    private function handleMakeMigration(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $name = $positional[0] ?? null;
        if ($name === null) {
            fwrite(STDERR, "Usage: lyn make:migration <name> [target] [--dir=database/migrations]\n");
            return 1;
        }
        $dir = $flags['dir'] ?? $this->migrationsDir($positional[1] ?? null);
        $path = AppScaffold::createMigration($name, $dir);
        echo "Created migration: {$path}\n";
        return 0;
    }

    private function handleMigrate(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $migrator = $this->openMigrator($positional[0] ?? null, $flags['dir'] ?? null);
        $applied = $migrator->migrate();
        if ($applied === []) {
            echo "Nothing to migrate.\n";
            return 0;
        }
        foreach ($applied as $m) {
            echo "  Migrated: {$m}\n";
        }
        return 0;
    }

    private function handleMigrateRollback(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $migrator = $this->openMigrator($positional[0] ?? null, $flags['dir'] ?? null);
        $steps = max(1, (int) ($flags['steps'] ?? 1));
        $rolled = $migrator->rollback($steps);
        if ($rolled === []) {
            echo "Nothing to roll back.\n";
            return 0;
        }
        foreach ($rolled as $m) {
            echo "  Rolled back: {$m}\n";
        }
        return 0;
    }

    private function handleMigrateStatus(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $migrator = $this->openMigrator($positional[0] ?? null, $flags['dir'] ?? null);
        $rows = $migrator->status();
        if ($rows === []) {
            echo "No migrations found.\n";
            return 0;
        }
        foreach ($rows as $r) {
            $batch = $r['batch'] !== null ? "batch {$r['batch']}" : 'pending';
            echo sprintf("  [%-7s] %s (%s)\n", $r['status'], $r['migration'], $batch);
        }
        return 0;
    }

    private function openMigrator(?string $target, ?string $dir): \Lyn\Db\Migrator
    {
        [$project] = $this->openApp($target);
        self::boot($project);
        return new \Lyn\Db\Migrator($dir ?? $project->migrationsDir());
    }

    private function migrationsDir(?string $target): string
    {
        [$project] = $this->openApp($target);
        return $project->migrationsDir();
    }

    private function handleQueueWork(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $this->bootQueueProject($positional[0] ?? null);
        $queues = (string) ($flags['queue'] ?? 'default');
        $sleepMs = max(10, (int) ($flags['sleep'] ?? 250));
        $lease = max(1, (int) ($flags['lease'] ?? 60));
        $once = isset($flags['once']);
        $stopWhenEmpty = isset($flags['stop-when-empty']) || $once;
        $maxJobs = $once ? 1 : max(0, (int) ($flags['max-jobs'] ?? 0));

        $ran = \Lyn\Queue\Queue::work($queues, $sleepMs, $maxJobs, $stopWhenEmpty, $lease);
        echo "Processed {$ran} job(s) on queue(s): {$queues}.\n";
        return 0;
    }

    private function handleQueueStatus(array $args): int
    {
        [$positional] = $this->parseArgs($args);
        $this->bootQueueProject($positional[0] ?? null);
        $s = \Lyn\Queue\Queue::stats();
        echo "Lyn Queue Status:\n";
        echo "  Pending:  {$s['pending']}\n";
        echo "  Delayed:  {$s['delayed']}\n";
        echo "  Reserved: {$s['reserved']}\n";
        echo "  Failed:   {$s['failed']}\n";
        if ($s['queues'] !== []) {
            echo "  Queues:\n";
            foreach ($s['queues'] as $q => $cnt) {
                echo "    - {$q}: {$cnt}\n";
            }
        }
        return 0;
    }

    private function handleQueueFailed(array $args): int
    {
        [$positional] = $this->parseArgs($args);
        $this->bootQueueProject($positional[0] ?? null);
        $rows = \Lyn\Queue\Queue::failed(50);
        if ($rows === []) {
            echo "No failed jobs.\n";
            return 0;
        }
        foreach ($rows as $r) {
            echo sprintf("  #%-4d [%-10s] %-24s %s: %s\n", (int) $r['id'], (string) $r['queue'], (string) $r['name'], (string) $r['exception_class'], (string) $r['error_message']);
        }
        return 0;
    }

    private function handleQueueRetry(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        if (isset($flags['all'])) {
            array_unshift($positional, 'all');
        }
        $what = $positional[0] ?? null;
        if ($what === null) {
            fwrite(STDERR, "Usage: lyn queue:retry <id|all> [target]\n");
            return 1;
        }
        $this->bootQueueProject($positional[1] ?? null);
        if (strtolower($what) === 'all') {
            $count = \Lyn\Queue\Queue::retryAll();
            echo "Re-queued {$count} failed job(s).\n";
            return 0;
        }
        $newId = \Lyn\Queue\Queue::retry((int) $what);
        echo "Re-queued failed job #{$what} as job #{$newId}.\n";
        return 0;
    }

    private function bootQueueProject(?string $target): void
    {
        if (\Lyn\Db\Db::hasConnection()) {
            return;
        }
        [$project] = $this->openApp($target);
        self::boot($project);
        \Lyn\Dev\ActivityStore::keepIn($project->cacheDir()); // in development: mails and runs, for Studio's pages
    }

    private function handleHelp(): int
    {
        echo <<<TEXT
Lyn - PHP components with JSX, rendered on the server and updated in the browser

A project is a directory of .lyn or .lphp files (or a lyn.json listing them). Commands that take [target]
use the lyn.json in the current directory when no target is given.

Usage:
  lyn check [target] [--format=text|github|json]
      Compile every file and report every problem with file:line:column. Exit code 1 if any (for CI).

  lyn list [target] [--json]
      List pages and their URLs, components, and the server functions the browser can call with the
      handlers that call them.

  lyn serve [target] [--host=127.0.0.1] [--port=8080] [--split] [--replicas=1] [--worker-ports=4610-4619] [--service=name] [--root=App] [--no-hot] [--poll]
      Development server; recompiles changed files on each request. A project with pages is served
      whole (static files from its public/ folder); otherwise the --root component is rendered at /.
      The port is --port, else "port" in lyn.json, else 8080.
      Use --split to auto-spawn isolated microservice workers for every #[Service('...')] function
      and offload their RPCs from the primary gateway (--replicas=N for round-robin load balancing;
      --worker-ports=4610-4619 to choose their ports).
      Saving a file updates open pages in place and keeps their state (--no-hot to turn that off).
      Components' code comes readable, with source maps to the .lyn files, for DevTools.
      With the lyn-hmr binary installed, changes are pushed the moment you save (--poll: don't).

  lyn split:plan [target] [--port=8080] [--replicas=1]
      Show discovered #[Service('...')] workers and production LYN_SPLIT_SERVICES configuration.

  lyn service:keygen [name]
      Make an Ed25519 keypair for the mesh caller [name] (default: gateway): its LYN_SERVICE_SIGNING_KEY,
      and the LYN_SERVICE_PUBLIC_KEYS entry for the services it calls.

  lyn hmr [install] [--release=v1.0.0] [--to=dir]
      Show the lyn-hmr binary in use, or download this machine's build (macOS, Linux, Windows).

  lyn build [target] [--out=dist] [--root=App] [--title="My App"]
      One component as static HTML + JS (index.html, app.js, lyn.js). An app with pages needs PHP: deploy it with
      composer install --no-dev, lyn cache and lyn migrate.

  lyn cache [target]
      Compile everything for production and freeze the cache (sources are no longer checked).

  lyn clear [target]
      Delete the compiled cache.

  lyn new <directory> [--minimal|--api|--saas] [--ext=lyn|lphp]
      Scaffold a full-stack Lyn app (.env, SQLite DB, migrations, sign-up and sign-in, and Lyn Studio);
      --minimal: a static/interactive site without a database, --api: a JSON API (health check,
      rate limits, CRUD endpoints, open to everybody), --saas: the default app with projects (everybody sees
      their own) and a settings page.

  lyn version (or --version)
      Show the version of Lyn.

  lyn migrate [target] [--dir=database/migrations]
      Run pending database migrations.

  lyn migrate:rollback [target] [--steps=1]
      Roll back the last migration batch(es).

  lyn migrate:status [target]
      Show the status of every migration.

  lyn make:model <Name> [target] [--migration]
      Create a Lyn ORM Model in app/Models/ (and optionally its migration).

  lyn make:crud <Model> [target] [--fields=name:string,price:float] [--virtual] [--public] [--force]
      Generate a full-stack database CRUD page (Paginated DataTable or VirtualList) from a Model, a table or --fields,
      and the migration when there is no table. It asks for a sign-in (--auth says the same); --public opens it to
      everybody. A page for the users table is for admins.

  lyn ui:list | ui:add <Component>|--all | ui:export <file.lyn> | ui:install <bundle.lyn-ui.json>
      Browse, add, export, and install shareable `.lyn` UI library components (DataTable, Pagination, VirtualList, CrudPanel).

  lyn make:migration <name> [target]
      Create a timestamped migration file in database/migrations/.

  lyn make:page <Folder/Name> [target]
      Create a page in the pages folder: make:page Reports/Monthly is /reports/monthly.

  lyn make:component <Folder/Name> [target] [--island]
      Create a component file in the components folder, with the namespace its folder maps to. lyn make does it in
      the first source directory.

  lyn queue:work [target] [--queue=default] [--once] [--stop-when-empty]
      Run background jobs. queue:status shows how many wait, queue:failed the failed ones, and
      queue:retry <id|--all> puts them back.

  lyn schedule:list [target]
      List all scheduled cron tasks registered via Lyn\Schedule\Schedule.

  lyn schedule:run [target]
      Run all scheduled tasks due right now (invoke every minute from cron).

  lyn schedule:work [target] [--once]
      Run the built-in scheduler loop in the foreground (checks every minute).

  lyn lsp [--no-lint]
      Start the Lyn Language Server (LSP 3.17 over stdio) for VS Code, Cursor, Neovim, Zed, or Helix.

  lyn compile <file.lyn> [--out-php=file] [--out-js=file]
      Show the PHP and JavaScript one file compiles to.

TEXT;
        return 0;
    }

    private function bootScheduleProject(?string $target): ?Project
    {
        if ($target === null && Project::findConfig((string) getcwd()) === null) {
            return null; // tasks can be registered without an app's folder
        }
        [$project] = $this->openApp($target);
        self::boot($project);
        \Lyn\Dev\ActivityStore::keepIn($project->cacheDir()); // in development: mails and runs, for Studio's pages
        return $project;
    }

    private function handleScheduleList(array $args): int
    {
        [$positional] = $this->parseArgs($args);
        $this->bootScheduleProject($positional[0] ?? null);
        $tasks = \Lyn\Schedule\Schedule::all();
        if ($tasks === []) {
            echo "No scheduled tasks registered.\n";
            return 0;
        }
        foreach ($tasks as $t) {
            try {
                $next = $t->nextRunDate()->format('Y-m-d H:i:s T');
            } catch (\Exception $e) { // one task that can't be read doesn't hide the others
                $next = 'never (' . $e->getMessage() . ')';
            }
            $lock = $t->preventOverlap ? ' [no-overlap]' : '';
            $desc = $t->description !== '' ? " — {$t->description}" : '';
            echo sprintf("  %-15s %-22s next: %s%s%s\n", $t->expression, $t->name, $next, $lock, $desc);
        }
        return 0;
    }

    private function handleScheduleRun(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $id = isset($flags['studio']) ? \Lyn\Dev\TaskRuns::take($flags['studio']) : null; // Studio's Run now: one task, and its result in this file
        $project = $this->bootScheduleProject($positional[0] ?? null);
        if ($id !== null && $project !== null) {
            \Lyn\Dev\TaskRuns::child($project, $flags['studio'], $id);
            return 0;
        }
        $results = \Lyn\Schedule\Schedule::runDue();
        if ($results === []) {
            echo "No scheduled tasks are due.\n";
            return 0;
        }
        $failed = 0;
        foreach ($results as $r) {
            if ($r['status'] === 'failed') {
                $failed++;
                fwrite(STDERR, "[FAIL] {$r['name']} ({$r['durationMs']}ms): {$r['error']}\n");
            } elseif ($r['status'] === 'skipped_lock') {
                echo "[SKIP] {$r['name']} (already running)\n";
            } elseif ($r['status'] === 'skipped_server') {
                echo "[SKIP] {$r['name']} (another server runs it)\n";
            } else {
                echo "[OK]   {$r['name']} ({$r['durationMs']}ms)\n";
            }
        }
        return $failed > 0 ? 1 : 0;
    }

    private function handleScheduleWork(array $args): int
    {
        [$positional, $flags] = $this->parseArgs($args);
        $this->bootScheduleProject($positional[0] ?? null);
        $once = isset($flags['once']);
        $lastMinute = '';
        while (true) {
            $now = new \DateTimeImmutable('now');
            $minuteKey = $now->format('Y-m-d H:i');
            if ($minuteKey !== $lastMinute) {
                $lastMinute = $minuteKey;
                foreach (\Lyn\Schedule\Schedule::runDue($now) as $r) {
                    $tag = strtoupper($r['status']);
                    echo "[{$minuteKey}] [{$tag}] {$r['name']} ({$r['durationMs']}ms)" . ($r['error'] ? ": {$r['error']}" : '') . "\n";
                }
            }
            if ($once) {
                return 0;
            }
            sleep(1);
        }
    }

    private function handleLsp(array $args): int
    {
        [, $flags] = $this->parseArgs($args);
        $server = new \Lyn\Lsp\Server(
            new \Lyn\Lsp\Analyzer(enablePhpLint: !isset($flags['no-lint'])),
        );
        return $server->serve();
    }

    private function handleVersion(): int
    {
        echo 'Lyn PHP ' . \Lyn\Lyn::version() . "\n";
        return 0;
    }

    private function handleUnknown(string $command): int
    {
        fwrite(STDERR, "Unknown command: {$command}. There are: " . implode(', ', array_keys(self::COMMANDS)) . ". See `lyn help`.\n");
        return 1;
    }

    /**
     * @return array{0: string[], 1: array<string, string>}
     */
    /** Flags that accept a following space-separated value (`--port 8989` as well as `--port=8989`). */
    private const VALUE_FLAGS = [
        'arch' => true, 'author' => true, 'description' => true, 'dir' => true, 'ext' => true,
        'fields' => true, 'format' => true, 'host' => true, 'lease' => true,
        'max-jobs' => true, 'name' => true, 'os' => true, 'out' => true,
        'out-js' => true, 'out-php' => true, 'port' => true, 'preset' => true,
        'queue' => true, 'release' => true, 'replicas' => true, 'root' => true,
        'service' => true, 'sleep' => true,
        'steps' => true, 'tags' => true, 'title' => true, 'to' => true,
        'version' => true, 'worker-ports' => true,
    ];

    /** Whether another program listens there: said before anything starts, not after "running at" */
    private static function portIsTaken(string $host, string $port): bool
    {
        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            return false; // the server says what is wrong with it
        }
        if (PHP_OS_FAMILY === 'Windows') {
            // It gives PHP a port that another program listens on as well, and one of the two gets the requests
            return self::answers($host, $port);
        }
        // Without listening: a browser that waits for the server to come back would be let in here, and get no answer
        $socket = @stream_socket_server("tcp://{$host}:{$port}", $code, $message, STREAM_SERVER_BIND);
        if ($socket !== false) {
            fclose($socket);
            return false;
        }
        return in_array($code, [48, 98, 10048], true) || stripos($message, 'in use') !== false;
    }

    /** Whether something takes connections at that address; for one that means every address, on this computer. */
    private static function answers(string $host, string $port): bool
    {
        $at = ['0.0.0.0' => '127.0.0.1', '::' => '[::1]', '[::]' => '[::1]'][$host] ?? $host;
        $socket = @stream_socket_client("tcp://{$at}:{$port}", $code, $message, 0.3);
        if ($socket === false) {
            return false;
        }
        fclose($socket);
        return true;
    }

    /** @return list<int> the ports of "4610-4619" (or of "4610": that one and those after it), at least $needed */
    private static function portRange(string $range, int $needed): array
    {
        if (preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/', $range, $m) !== 1) {
            throw new RuntimeException("--worker-ports takes ports such as 4610-4619, not '{$range}'");
        }
        $first = (int) $m[1];
        $last = isset($m[2]) ? (int) $m[2] : $first + $needed - 1;
        if ($first < 1 || $last > 65535 || $last - $first + 1 < $needed) {
            throw new RuntimeException("--worker-ports {$range}: the services need {$needed} port" . ($needed === 1 ? '' : 's'));
        }
        return range($first, $last);
    }

    private function parseArgs(array $args): array
    {
        $positional = [];
        $flags = [];
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if (str_starts_with($arg, '--')) {
                $eq = strpos($arg, '=');
                if ($eq !== false) {
                    $flags[substr($arg, 2, $eq - 2)] = substr($arg, $eq + 1);
                } else {
                    $name = substr($arg, 2);
                    if (isset(self::VALUE_FLAGS[$name]) && $i + 1 < $count && !str_starts_with((string) $args[$i + 1], '--')) {
                        $flags[$name] = $args[++$i];
                    } else {
                        $flags[$name] = '1';
                    }
                }
            } elseif (preg_match('/^-[A-Za-z]/', $arg) === 1) {
                $flags[substr($arg, 1)] = '1';
            } else {
                $positional[] = $arg;
            }
        }
        return [$positional, $flags];
    }
}

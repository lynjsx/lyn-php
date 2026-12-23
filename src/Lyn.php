<?php

declare(strict_types=1);

namespace Lyn;

use Lyn\Compiler\CompiledFile;
use Lyn\Compiler\CompileError;
use Lyn\Compiler\FileCompiler;
use Lyn\Compiler\SourceFile;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\PageRenderer;
use Lyn\Runtime\RawHtml;
use Lyn\Runtime\RpcRequest;
use Lyn\Runtime\ServerRegistry;
use RuntimeException;

final class Lyn
{
    public const DEFAULT_RPC_PATH = '/_lyn/rpc';

    /** @var array<string, string> */
    private static array $loadedFiles = [];

    /**
     * This copy of Lyn's version (`lyn --version`): Composer's, when it installed the package, else the one
     * llms.txt names (a checkout), else "unknown".
     */
    public static function version(): string
    {
        if (class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled('lynjsx/lyn-php')) {
            $version = \Composer\InstalledVersions::getPrettyVersion('lynjsx/lyn-php');
            if (is_string($version) && $version !== '') {
                return $version;
            }
        }
        $llms = @file_get_contents(dirname(__DIR__) . '/llms.txt', false, null, 0, 200);
        return is_string($llms) && preg_match('/\bv(\d+\.\d+\.\d+[\w.-]*)/', $llms, $m) === 1 ? 'v' . $m[1] : 'unknown';
    }

    /**
     * @throws CompileError
     */
    public static function compileSource(string $source, ?string $path = null): CompiledFile
    {
        return (new FileCompiler())->compile($source, $path);
    }

    /**
     * Compiles a .lyn file to PHP (cached by source path, modification time and compiler version, in $cacheDir or a
     * folder of this user's in the system's temp folder).
     *
     * @return string path of the compiled PHP file
     * @throws CompileError with the file name, line and column
     */
    public static function compileFile(string $sourcePath, ?string $cacheDir = null): string
    {
        if (!is_file($sourcePath)) {
            throw new RuntimeException("Lyn source file not found: {$sourcePath}");
        }

        // (the compiled files are run: a folder in /tmp that another account could write to would run their code)
        $cacheDir ??= Runtime\PrivateDir::temp('compiled');
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
            throw new RuntimeException("Cannot create the Lyn cache directory {$cacheDir}");
        }

        $real = realpath($sourcePath) ?: $sourcePath;
        clearstatcache(true, $real);
        $hash = sha1($real . ':' . filemtime($real) . ':' . filesize($real) . ':' . self::compilerSignature());
        $compiledPath = $cacheDir . '/' . SourceFile::name($sourcePath) . '.' . $hash . '.php';

        if (!is_file($compiledPath)) {
            $source = file_get_contents($real);
            if ($source === false) {
                throw new RuntimeException("Unable to read {$sourcePath}");
            }
            try {
                $compiled = self::compileSource($source, $real); // (for the source maps of its browser code)
            } catch (CompileError $e) {
                throw $e->withPath($sourcePath);
            }
            // Write then rename, so a concurrent request never includes a half-written file
            $tmp = $compiledPath . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (file_put_contents($tmp, $compiled->phpCode) === false || !rename($tmp, $compiledPath)) {
                @unlink($tmp);
                throw new RuntimeException("Cannot write the compiled file {$compiledPath}");
            }
        }

        return $compiledPath;
    }

    /** Changes whenever any compiler source file changes, so stale cache entries are never used. */
    public static function compilerSignature(): string
    {
        static $sig = null;
        if ($sig === null) {
            $parts = [];
            // Runtime/Html.php too: the compiler renders static attributes and elements with it, so its output
            // is in compiled files
            $files = array_merge(glob(__DIR__ . '/Compiler/*.php') ?: [], glob(__DIR__ . '/Compiler/*/*.php') ?: [], [__DIR__ . '/Runtime/Html.php']);
            sort($files);
            foreach ($files as $file) {
                $parts[] = basename($file) . '@' . filemtime($file) . ':' . filesize($file);
            }
            $sig = sha1(implode('|', $parts));
        }
        return $sig;
    }

    /**
     * Compiles and loads a .lyn file (registering its components and server functions).
     */
    public static function loadFile(string $sourcePath): void
    {
        $real = realpath($sourcePath) ?: $sourcePath;
        $compiledPhp = self::compileFile($sourcePath);

        if ((self::$loadedFiles[$real] ?? null) !== $compiledPhp) {
            self::$loadedFiles[$real] = $compiledPhp;
            require_once $compiledPhp;
        }
    }

    /**
     * The .lyn file a compiled file came from, of the project in use or a file loaded on its own, for error messages.
     *
     * @internal
     */
    public static function sourceOfCompiled(string $file): ?string
    {
        $project = Runtime\Loader::source();
        $source = $project instanceof Project ? $project->sourceOfCompiled($file) : null;
        if ($source !== null) {
            return $source;
        }
        foreach (self::$loadedFiles as $path => $compiled) {
            if ($file === $compiled || $file === realpath($compiled)) { // (PHP names a file by its real path)
                return (string) $path;
            }
        }
        return null;
    }

    /**
     * Front controller for server-function calls. Route POST requests for the RPC path (by default
     * /_lyn/rpc) to this method; it reads the request from PHP's globals and sends the response.
     *
     *     if ($_SERVER['REQUEST_URI'] === '/_lyn/rpc') { Lyn::serveRpc(__DIR__ . '/app.lyn'); exit; }
     *
     * Configure debug output, a permission guard and logging with ServerRegistry::configure().
     * Pass a Project for multi-file apps: server functions load on demand from any of its files.
     */
    public static function serveRpc(string|Project $source): void
    {
        if ($source instanceof Project) {
            $source->boot();
        } else {
            self::loadFile($source);
        }
        $response = ServerRegistry::handle(RpcRequest::fromGlobals(ServerRegistry::maxBodyBytes()));

        http_response_code($response['status']);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        foreach ($response['headers'] as $name => $value) {
            header("{$name}: {$value}");
        }
        echo ServerRegistry::encodeBody($response);
    }

    /**
     * Compiles and executes a .lyn file, then renders the specified root component into a full HTML document.
     */
    public static function renderPage(
        string|Project $sourcePath,
        string $rootComponent = 'App',
        array $props = [],
        string $title = 'Lyn App',
        string $runtimePath = '/lyn.js',
        ?string $compiledBundlePath = null,
        bool $inlineRuntime = false,
        string $headExtra = '',
        string $rpcPath = self::DEFAULT_RPC_PATH,
        array $runtimeParts = [],
    ): string {
        if ($sourcePath instanceof Project) {
            $sourcePath->boot();
            $rootComponent = $sourcePath->resolveComponentName($rootComponent);
        } else {
            self::loadFile($sourcePath);
        }
        ComponentRegistry::resetRenderSession();

        $body = ComponentRegistry::render($rootComponent, $props);
        return PageRenderer::renderDocument(
            body: $body,
            title: $title,
            runtimePath: $runtimePath,
            compiledBundlePath: $compiledBundlePath,
            inlineRuntime: $inlineRuntime,
            headExtra: $headExtra,
            rpcPath: $rpcPath,
            runtimeParts: $runtimeParts,
        );
    }

    /**
     * Builds a .lyn file into static HTML + JS files in $outDir.
     *
     * Server functions need PHP at runtime: if the file has any, serve the page through PHP and route
     * the RPC path to Lyn::serveRpc(); the returned 'serverFunctions' lists them.
     *
     * @return array{html: string, js: string, runtime: string, serverFunctions: list<string>}
     */
    public static function build(
        string|Project $sourcePath,
        string $outDir,
        string $rootComponent = 'App',
        array $props = [],
        string $title = 'Lyn App',
        string $rpcPath = self::DEFAULT_RPC_PATH,
    ): array {
        if (!is_dir($outDir) && !@mkdir($outDir, 0775, true) && !is_dir($outDir)) {
            throw new RuntimeException("Cannot create the output directory {$outDir}");
        }

        if ($sourcePath instanceof Project) {
            $problems = $sourcePath->check();
            if ($problems !== []) {
                throw $problems[0];
            }
            $sourcePath->boot();
            $rootComponent = $sourcePath->resolveComponentName($rootComponent);
            $serverFunctions = array_keys($sourcePath->serverFunctions());
        } else {
            $source = file_get_contents($sourcePath);
            if ($source === false) {
                throw new RuntimeException("Unable to read {$sourcePath}");
            }
            try {
                $serverFunctions = self::compileSource($source)->serverFunctions;
            } catch (CompileError $e) {
                throw $e->withPath($sourcePath);
            }
            self::loadFile($sourcePath);
        }
        ComponentRegistry::resetRenderSession();

        $body = ComponentRegistry::render($rootComponent, $props);

        $runtimeSrc = \Lyn\Runtime\BrowserRuntime::path();
        $runtimeDest = rtrim($outDir, '/') . '/lyn.js';
        if (!copy($runtimeSrc, $runtimeDest)) {
            throw new RuntimeException("Cannot copy the Lyn runtime to {$runtimeDest}");
        }

        $componentJs = $sourcePath instanceof Project ? ComponentRegistry::collectScripts() : ComponentRegistry::collectScripts(all: true);
        $appJsDest = rtrim($outDir, '/') . '/app.js';
        file_put_contents($appJsDest, $componentJs . "\n");

        $html = PageRenderer::renderDocument(
            body: $body instanceof RawHtml ? $body : new RawHtml((string) $body),
            title: $title,
            runtimePath: './lyn.js',
            compiledBundlePath: './app.js',
            inlineRuntime: false,
            rpcPath: $rpcPath,
        );

        $htmlDest = rtrim($outDir, '/') . '/index.html';
        file_put_contents($htmlDest, $html);

        return [
            'html' => $htmlDest,
            'js' => $appJsDest,
            'runtime' => $runtimeDest,
            'serverFunctions' => $serverFunctions,
        ];
    }
}

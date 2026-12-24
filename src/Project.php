<?php

declare(strict_types=1);

namespace Lyn;

use FilesystemIterator;
use Closure;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Ast\JsxExprNode;
use Lyn\Compiler\CompileError;
use Lyn\Compiler\FileCompiler;
use Lyn\Compiler\Project\CompileSession;
use Lyn\Compiler\Project\LookupLog;
use Lyn\Compiler\Project\SourceUnit;
use Lyn\Compiler\Project\Symbol;
use Lyn\Compiler\Project\SymbolTable;
use Lyn\Compiler\SourceFile;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Routing\RouteTable;
use Lyn\Runtime\Loader;
use Lyn\Runtime\Path;
use Lyn\Runtime\RawHtml;
use Lyn\Runtime\ServerRegistry;
use Lyn\Runtime\SymbolSource;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * A set of .lyn files that see each other: components and functions are shared across files through
 * PHP namespaces and `use function` imports.
 *
 * Compiled files are cached in $cacheDir with a manifest. In development (watch mode) every refresh checks
 * the sources and recompiles a file when it changed or when something it uses in another file changed.
 * freeze() compiles everything up front and writes a frozen manifest; a frozen project never looks at the
 * sources again (run it on deploy, like `php artisan view:cache`).
 *
 * Files load lazily: rendering a component loads its file, and files load the files whose functions they call.
 */
final class Project implements SymbolSource
{
    private const MANIFEST_VERSION = 3;
    private const SKIP_DIRS = ['vendor', 'node_modules', '.git'];

    /** @var array<string, string|null> absolute source directory (or file) => namespace prefix it maps to */
    private array $sources = [];

    private string $basePath;

    /** @var array<string, mixed>|null */
    private ?array $manifest = null;

    private ?SymbolTable $table = null;

    /** @var array<string, string> path => why the file can't be used (scan errors, duplicates) */
    private array $fileProblems = [];

    /** @var array<string, SourceUnit> */
    private array $units = [];

    /** @var array<string, true> */
    private array $loaded = [];

    /** @var list<string> files compiled by the last refresh/check/freeze */
    private array $recompiled = [];

    private ?RouteTable $routes = null;

    private ?SymbolTable $routesTable = null;

    /** 'spa' or 'ssr' ('mpa' in lyn.json is stored as 'ssr') */
    private readonly string $navigation;

    private readonly string $cacheDir;

    private readonly string|false|null $pages;

    private readonly ?string $bootstrap;

    /** @var array{name?: string, components?: string, public?: string, database?: string, migrations?: string, port?: int, extension?: string, problems?: array<string, list<string>>} */
    private readonly array $settings;

    /**
     * @param string|array<int|string, string|null> $sources directories (or single files) of .lyn sources.
     *        A map `dir => 'App\\Ui'` also enforces namespaces: files in dir/Forms must declare `namespace App\Ui\Forms;`
     * @param string $cacheDir where compiled files and the manifest go
     * @param string|null $basePath paths in messages are shown relative to it (default: the current directory)
     * @param bool|null $watch check sources for changes on every refresh; null = unless the cache is frozen
     * @param string|false|null $pages the pages folder (component-based routing); null: a Pages folder in the
     *        first source directory, if there is one; false: no pages folder (#[Route] still works)
     * @param string $navigation 'spa': after the first page, links load the next page in the background and
     *        swap it in, keeping shared layouts alive; 'ssr': every link loads a whole page
     * @param string|null $bootstrap a PHP file every entry point runs before handling requests (lyn serve,
     *        public/index.php through App, Laravel): Context::define(), ServerRegistry::configure(), sessions
     * @param array{name?: string, components?: string, public?: string, database?: string, migrations?: string, port?: int, cache?: string, problems?: array<string, list<string>>} $settings
     *        the other keys of the standard project format (docs/project-structure.md), paths absolute; cache: as it is
     *        written there; problems: what is wrong in it, by file name
     */
    public function __construct(
        string|array $sources,
        string $cacheDir,
        ?string $basePath = null,
        private readonly ?bool $watch = null,
        string|false|null $pages = null,
        string $navigation = 'spa',
        ?string $bootstrap = null,
        array $settings = [],
    ) {
        if ($bootstrap !== null && !is_file($bootstrap)) {
            throw new RuntimeException("The bootstrap file {$bootstrap} does not exist");
        }
        if (!in_array($navigation, ['spa', 'ssr', 'mpa'], true)) {
            throw new RuntimeException("navigation must be 'spa' or 'mpa' ('ssr' is the same as 'mpa'), not '{$navigation}'");
        }
        // One way to write a path, whoever gave it (see Path)
        $this->cacheDir = Path::slashes($cacheDir);
        $this->pages = is_string($pages) ? Path::slashes($pages) : $pages;
        $this->bootstrap = $bootstrap === null ? null : Path::slashes($bootstrap);
        foreach (['components', 'public', 'database', 'migrations'] as $key) {
            if (isset($settings[$key])) {
                $settings[$key] = Path::slashes($settings[$key]);
            }
        }
        $this->settings = $settings;
        // 'mpa' is the name every Lyn port uses; 'ssr' is lyn-php's own name for it, and what the browser runtime reads
        $this->navigation = $navigation === 'mpa' ? 'ssr' : $navigation;
        foreach ((array) $sources as $key => $value) {
            [$dir, $prefix] = is_int($key) ? [$value, null] : [$key, $value];
            if ($dir === null) {
                continue;
            }
            $real = Path::real($dir);
            if ($real === false) {
                throw new RuntimeException("Lyn source directory not found: {$dir}");
            }
            $this->sources[$real] = $prefix === null || $prefix === '' ? null : trim($prefix, '\\');
        }
        $this->basePath = rtrim(Path::slashes($basePath ?? (getcwd() ?: '')), '/');
    }

    /**
     * Reads a lyn.json file (the standard project format, docs/project-structure.md):
     *
     *     {"name": "My app", "sources": {"ui": "App\\Ui"}, "pages": "ui/pages", "components": "ui/components",
     *      "public": "public", "cache": ".lyn-cache", "navigation": "spa", "bootstrap": "app/boot.php",
     *      "database": "database/app.sqlite", "migrations": "database/migrations", "port": 8080}
     *
     * Every key may be left out, and one that is wrong is reported (`lyn check` fails) and its default used, except
     * "sources" and "bootstrap", which are errors. Without "sources", a ui/ folder next to lyn.json is the source
     * folder, with the namespace App\Ui. "sources" may also be a list of folders without namespace rules: ["src"].
     */
    public static function fromConfigFile(string $configPath, ?bool $watch = null): self
    {
        $json = (string) file_get_contents($configPath);
        $config = json_decode(str_starts_with($json, "\xEF\xBB\xBF") ? substr($json, 3) : $json, true); // a BOM: some Windows editors
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException("{$configPath} is not valid JSON: " . json_last_error_msg());
        }
        $root = dirname((string) Path::real($configPath));
        if (is_array($config) && $config !== [] && array_is_list($config)) {
            $config = null;
        }
        if (is_array($config) && !isset($config['sources']) && is_dir($root . '/ui')) {
            $config['sources'] = ['ui' => 'App\\Ui'];
        }
        if (!is_array($config) || !isset($config['sources'])) {
            throw new RuntimeException("{$configPath} must be a JSON object with a \"sources\" key (or a ui/ folder next to it)");
        }
        // Without the source folders there is no app, and without the bootstrap it would run without its sign-in and
        // access rules: those two are errors. Any other key that is wrong is reported, and its default used
        $sources = [];
        foreach ((array) $config['sources'] as $key => $value) {
            if (!is_string($value) && !($value === null && is_string($key))) {
                throw new RuntimeException("{$configPath}: \"sources\" maps folders to namespaces, or is a list of folders");
            }
            if (is_int($key)) {
                $sources[] = self::absolute($root, $value);
            } else {
                $sources[self::absolute($root, $key)] = $value;
            }
        }
        $bootstrap = $config['bootstrap'] ?? null;
        if ($bootstrap !== null && !is_string($bootstrap)) {
            throw new RuntimeException("{$configPath}: \"bootstrap\" is the path of a PHP file");
        }

        $problems = [];
        $read = static function (string $key, string $what, Closure $valid) use ($config, &$problems): mixed {
            $value = $config[$key] ?? null;
            if ($value === null || $valid($value)) {
                return $value;
            }
            $problems[] = "\"{$key}\" is {$what}";
            return null;
        };
        $isPath = static fn (mixed $v): bool => is_string($v) && $v !== '' && !str_contains($v, "\0");
        $cache = $read('cache', 'the path of a folder', $isPath) ?? '.lyn-cache';
        $pages = $read('pages', 'a folder path, or false for none', static fn (mixed $v): bool => $v === false || $isPath($v));
        $navigation = $read('navigation', '"spa" or "mpa"', static fn (mixed $v): bool => in_array($v, ['spa', 'mpa', 'ssr'], true)) ?? 'spa';
        $settings = [
            'name' => $read('name', 'the app\'s name, a string', static fn (mixed $v): bool => is_string($v) && trim($v) !== ''),
            'extension' => $read('extension', '"' . implode('" or "', SourceFile::EXTENSIONS) . '"', static fn (mixed $v): bool => in_array($v, SourceFile::EXTENSIONS, true)),
            'port' => $read('port', 'a port number (1-65535)', static fn (mixed $v): bool => (is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v >= 1 && (int) $v <= 65535),
        ];
        foreach (['components' => 'folder', 'public' => 'folder', 'database' => 'SQLite file', 'migrations' => 'folder'] as $key => $what) {
            $path = $read($key, "the path of a {$what}", $isPath);
            $settings[$key] = $path === null ? null : self::absolute($root, $path);
        }
        if ($settings['port'] !== null) {
            $settings['port'] = (int) $settings['port'];
        }
        $settings = array_filter($settings, static fn (mixed $v): bool => $v !== null);
        $settings['cache'] = $cache;
        $cache = self::absolute($root, $cache);
        if ($problems !== []) {
            $settings['problems'] = [basename($configPath) => $problems];
            self::report((string) Path::real($configPath), $problems, $cache);
        }
        return new self($sources, $cache, $root, $watch, is_string($pages) ? self::absolute($root, $pages) : $pages, $navigation,
            $bootstrap === null ? null : self::absolute($root, $bootstrap), $settings);
    }

    /**
     * Says once what is wrong in lyn.json: once per process on the command line (`lyn serve` when it starts), and
     * once per version of the file for a web server, whose log would get it with every request.
     *
     * @param list<string> $problems
     */
    private static function report(string $configPath, array $problems, string $cacheDir): void
    {
        static $told = [];
        $text = $configPath . ': ' . implode('; ', $problems) . ' (the default is used)';
        $version = sha1($text . @file_get_contents($configPath));
        if (isset($told[$version])) {
            return;
        }
        $told[$version] = true;
        if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            fwrite(STDERR, $text . "\n");
            return;
        }
        $mark = $cacheDir . '/lyn-json-reported';
        if (@file_get_contents($mark) !== $version) {
            error_log($text);
            if (is_dir($cacheDir) || @mkdir($cacheDir, 0775, true)) {
                @file_put_contents($mark, $version);
            }
        }
    }

    /** The same project (folders, pages, navigation) compiled into another cache folder. */
    public function withCache(string $cacheDir, ?bool $watch = null): self
    {
        return new self($this->sources, $cacheDir, $this->basePath, $watch, $this->pages, $this->navigation, $this->bootstrap, $this->settings);
    }

    /** Runs the "bootstrap" file of lyn.json, once per process. App and the Laravel provider call it. */
    public function runBootstrap(): void
    {
        // Where Cache keeps values unless the bootstrap chooses a store: pages, queue workers and the scheduler of
        // one project share them
        \Lyn\Cache\Cache::useDefault(fn (): \Lyn\Cache\Store => new \Lyn\Cache\FileStore($this->cacheDir . '/data'));
        static $ran = [];
        if ($this->bootstrap !== null && !isset($ran[$this->bootstrap])) {
            $ran[$this->bootstrap] = true;
            (static function (string $file): void {
                require $file;
            })($this->bootstrap);
        }
        // "database" in lyn.json: the SQLite file the app uses when the bootstrap connects no database. Lazy: a
        // request that runs no query never opens it
        $database = $this->databasePath();
        if ($database !== null && !\Lyn\Db\Db::hasConnection()) {
            \Lyn\Db\Db::register('sqlite:' . $database);
        }
    }

    /** Makes this project the one compiled files load their dependencies from, and refreshes it. */
    public function boot(): self
    {
        Loader::use($this);
        $this->refresh();
        return $this;
    }

    /** Renders a component (loading its file) with the given props. */
    public function render(string $component, array $props = [], mixed $children = null): RawHtml
    {
        if (Loader::source() !== $this) {
            $this->boot();
        }
        return ComponentRegistry::render($component, $props, $children);
    }

    /**
     * Brings the cache up to date (watch mode) or reads the frozen manifest.
     *
     * @throws RuntimeException when frozen and the manifest is missing
     */
    public function refresh(): void
    {
        $this->units = [];
        $manifest = $this->readManifest();
        $frozen = $manifest !== null && ($manifest['frozen'] ?? false);
        if ($this->watch === false || ($this->watch === null && $frozen)) {
            if ($manifest === null) {
                throw new RuntimeException("The Lyn cache in {$this->cacheDir} is empty. Compile the project first (lyn build, or php artisan lyn:cache)");
            }
            if ($manifest !== $this->manifest) { // (the first time, or `lyn cache` ran while a worker goes on)
                $this->manifest = $manifest;
                $this->table = null; // built lazily in tableOrRefresh() only when full symbol graph is needed
                $this->routes = null;
            }
            if ($frozen) {
                \Lyn\Runtime\BrowserRuntime::useFrozenCache($this->cacheDir);
            }
            return;
        }

        // Fast-path in watch/dev mode: if no source directory mtime changed (no added/deleted/renamed files)
        // and every tracked file's settled mtime & size match, skip flock, recursive scan, and LookupLog checks.
        if ($manifest !== null && $this->isManifestFresh($manifest)) {
            $this->recompiled = [];
            if ($this->manifest === null || $this->table === null) {
                $this->manifest = $manifest;
                $this->table = $this->tableFromManifest($manifest);
            }
            return;
        }

        $this->ensureDir($this->cacheDir . '/compiled');
        $lock = fopen($this->cacheDir . '/.lock', 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            $this->update($this->readManifest() ?? $this->emptyManifest(), false);
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Compiles one file against the rest of the project, without touching the cache. With $content, compiles
     * that text as if it were the file's contents (for editors checking unsaved changes).
     *
     * @throws CompileError with path, line and column
     */
    public function compileFile(string $path, ?string $content = null): \Lyn\Compiler\CompiledFile
    {
        $real = Path::of($path);
        $source = $content ?? @file_get_contents($real);
        if (!is_string($source)) {
            throw new RuntimeException("Cannot read {$path}");
        }
        $this->tableOrRefresh();

        try {
            $unit = SourceUnit::parse($source, $real);
            $this->checkNamespace($unit);
            $table = new SymbolTable();
            foreach ($this->table->all() as $symbol) {
                if ($symbol->path !== $real) {
                    $table->add($symbol);
                }
            }
            foreach ($this->table->brokenFiles() as $brokenPath => $reason) {
                if ($brokenPath !== $real) {
                    $table->markBroken($brokenPath, $reason);
                }
            }
            foreach ($unit->symbols() as $symbol) {
                $existing = $table->add($symbol);
                if ($existing !== null) {
                    $what = $symbol->isComponent() ? "Component <{$symbol->shortName()}>" : "Function {$symbol->shortName()}()";
                    throw new CompileError("{$what} ({$symbol->fqn}) is already declared in " . $this->display($existing->path) . ':' . $this->lineOf($existing), $symbol->offset);
                }
            }
            $previous = $this->units[$real] ?? null;
            $this->units[$real] = $unit;
            try {
                $session = new CompileSession($table, fn (string $p): SourceUnit => $this->unit($p), $this->display(...));
                return (new FileCompiler())->compileUnit($unit, $session);
            } finally {
                if ($previous === null) {
                    unset($this->units[$real]);
                } else {
                    $this->units[$real] = $previous;
                }
            }
        } catch (CompileError $e) {
            throw $e->withLocation($source, $this->display($real));
        }
    }

    /**
     * What a file compiled with compileFile() takes from the project's other files: components and functions.
     *
     * @return list<string> their full names
     */
    public function dependenciesOf(\Lyn\Compiler\CompiledFile $compiled, string $path): array
    {
        $uses = [];
        foreach (array_keys($compiled->lookups) as $name) {
            $symbol = $this->tableOrRefresh()->get((string) $name);
            if ($symbol !== null && $symbol->path !== Path::of($path)) {
                $uses[] = $symbol->fqn;
            }
        }
        sort($uses);
        return $uses;
    }

    /** Whether $path is inside one of the project's source directories. */
    public function contains(string $path): bool
    {
        $real = Path::of($path);
        foreach (array_keys($this->sources) as $root) {
            if ($real === $root || str_starts_with($real, $root . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Finds the project a file or directory belongs to: a lyn.json above it, or else a Laravel app
     * (an `artisan` file above it) with the default layout: resources/lyn => App\Ui.
     *
     * @param string|null $cacheDir use this cache instead of the project's (tools that shouldn't touch it)
     */
    public static function locate(string $path, ?bool $watch = null, ?string $cacheDir = null): ?self
    {
        $config = self::findConfig($path);
        if ($config !== null) {
            $project = self::fromConfigFile($config, $watch);
            if ($cacheDir !== null) {
                $project = $project->withCache($cacheDir, $watch);
            }
            return $project->contains($path) ? $project : null;
        }
        $dir = is_dir($path) ? Path::real($path) : dirname((string) Path::real($path));
        while (is_string($dir) && $dir !== '' && $dir !== dirname($dir)) {
            if (is_file($dir . '/artisan') && is_dir($dir . '/resources/lyn')) {
                $project = new self([$dir . '/resources/lyn' => 'App\\Ui'], $cacheDir ?? $dir . '/storage/framework/lyn', $dir, $watch);
                return $project->contains($path) ? $project : null;
            }
            $dir = dirname($dir);
        }
        return null;
    }

    /**
     * Resolves a name as written in a file (with that file's namespace and imports), for editors: go to
     * definition, hover. $content is the file's current text, which may not be saved.
     *
     * @return array{fqn: string, kind: string, path: string, line: int, params: list<array<string, mixed>>}|null
     */
    public function lookup(string $path, string $content, string $written): ?array
    {
        $table = $this->tableOrRefresh();
        $symbol = null;
        try {
            $unit = SourceUnit::parse($content, Path::of($path));
            foreach ($unit->symbols() as $own) {
                if (strcasecmp($own->shortName(), ltrim($written, '\\')) === 0 || strcasecmp($own->fqn, ltrim($written, '\\')) === 0) {
                    $symbol = $own;
                    break;
                }
            }
            $symbol ??= (new \Lyn\Compiler\Project\Resolver($unit, $table, new LookupLog(), $this->display(...)))->resolve($written);
        } catch (CompileError) {
            $matches = $table->withShortName(ltrim($written, '\\'));
            $symbol = count($matches) === 1 ? $matches[0] : null;
        }
        if ($symbol === null) {
            return null;
        }
        $source = $symbol->path === Path::of($path) ? $content : (string) @file_get_contents($symbol->path);
        return [
            'fqn' => $symbol->fqn,
            'kind' => $symbol->kind,
            'path' => $symbol->path,
            'line' => CompileError::lineColumn($source, $symbol->offset)[0],
            'params' => $symbol->params,
        ];
    }

    /**
     * Finds the lyn.json that governs $path (a file or directory), searching upward.
     */
    public static function findConfig(string $path): ?string
    {
        $dir = is_dir($path) ? Path::real($path) : dirname((string) Path::real($path));
        while (is_string($dir) && $dir !== '') {
            if (is_file($dir . '/lyn.json')) {
                return $dir . '/lyn.json';
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        return null;
    }

    /**
     * Resolves a component name given on a command line or in config: a fully qualified name, or a short
     * name that only one component has.
     */
    public function resolveComponentName(string $name): string
    {
        $manifest = $this->manifestOrRefresh();
        if ($this->table === null && ($found = self::declared($manifest, $name)) !== null && $found['kind'] === Symbol::COMPONENT) {
            return $found['fqn'];
        }
        $table = $this->tableOrRefresh();
        $symbol = $table->get($name);
        if ($symbol !== null && $symbol->isComponent()) {
            return $symbol->fqn;
        }
        $matches = array_values(array_filter($table->withShortName($name), static fn (Symbol $s): bool => $s->isComponent()));
        if (count($matches) === 1) {
            return $matches[0]->fqn;
        }
        if ($matches === []) {
            throw new RuntimeException("No component named {$name} in the project");
        }
        throw new RuntimeException("Several components are named {$name}: " . implode(', ', array_map(static fn (Symbol $s): string => $s->fqn, $matches)) . '. Use the full name');
    }

    /**
     * Compiles every file (whatever the cache says) and returns every problem found, for CI.
     *
     * @return list<CompileError> with paths, lines and columns
     */
    public function check(): array
    {
        $this->ensureDir($this->cacheDir . '/compiled');
        $this->update($this->emptyManifest(), false);
        return $this->problems();
    }

    /**
     * Compiles every file and freezes the cache, so the sources are never checked again until clear().
     *
     * @return list<CompileError> problems; the cache is frozen only if there are none
     */
    public function freeze(): array
    {
        CacheFolder::empty($this->cacheDir);
        $this->forget();
        $this->ensureDir($this->cacheDir . '/compiled');
        $this->update($this->emptyManifest(), false);
        $problems = $this->problems();
        if ($problems === []) {
            $this->manifest['frozen'] = true;
            $this->writeManifest($this->manifest);
            \Lyn\Runtime\BrowserRuntime::writeFrozenBundle($this->cacheDir);
        }
        return $problems;
    }

    /**
     * Deletes the compiled files.
     *
     * @throws RuntimeException when the cache folder holds something of the app (nothing is deleted then), or when a
     *         file can't be deleted
     */
    public function clear(): void
    {
        $written = 'lyn.json\'s "cache" is ' . strtr($this->settings['cache'] ?? $this->cacheDir, "\r\n", '  ');
        $held = CacheFolder::holds($this->cacheDir, $this->basePath, [
            ...array_keys($this->sources), $this->pages === false ? null : $this->pages, $this->settings['components'] ?? null,
            $this->settings['public'] ?? $this->basePath . '/public', $this->migrationsDir(), $this->databasePath(),
            ...array_map(fn (string $name): string => $this->basePath . '/' . $name, ['app', 'storage', 'lyn.json', '.git']),
        ]);
        if ($held !== null) {
            $base = $this->basePath . '/';
            $held = $held === '' ? 'the app itself' : 'the app\'s ' . strtr(str_starts_with($held, $base) ? substr($held, strlen($base)) : $held, "\r\n", '  ');
            throw new RuntimeException("{$written}, which holds {$held}: nothing was deleted");
        }
        if (file_exists($this->cacheDir) && !is_dir($this->cacheDir)) {
            throw new RuntimeException("{$written}, which isn't a folder: nothing was deleted");
        }
        $stuck = CacheFolder::empty($this->cacheDir);
        $this->forget();
        if ($stuck !== []) {
            throw new RuntimeException('Couldn\'t delete ' . strtr(implode(', ', $stuck), "\r\n", '  '));
        }
    }

    /** What was read from the cache. */
    private function forget(): void
    {
        \Lyn\Runtime\BrowserRuntime::useFrozenCache(null);
        $this->manifest = null;
        $this->table = null;
        $this->routes = null;
        $this->routesTable = null;
    }

    public function isFrozen(): bool
    {
        return (bool) ($this->manifestOrRefresh()['frozen'] ?? false);
    }

    /** @return list<CompileError> compile errors and server-function problems across the project */
    public function problems(): array
    {
        $manifest = $this->manifestOrRefresh();
        $out = [];
        foreach ($this->settings['problems'] ?? [] as $file => $wrong) {
            foreach ($wrong as $problem) {
                $out[] = (new CompileError($problem, 0))->withPath($file);
            }
        }
        foreach ($manifest['files'] as $path => $entry) {
            if ($entry['error'] !== null) {
                $out[] = self::errorFromArray($entry['error']);
            }
        }
        foreach ($this->routes()->problems() as $problem) {
            $out[] = $problem;
        }
        foreach ($this->serverFunctions() as $fqn => $info) {
            $symbol = $this->tableOrRefresh()->get($fqn); // serverFunctions() lists only declared functions
            foreach ($symbol->params as $param) {
                $problem = self::browserParamProblem($param);
                if ($problem === null) {
                    continue;
                }
                $callers = implode(', ', array_slice($info['callers'], 0, 3));
                $error = new CompileError(
                    "{$symbol->fqn}() is called from an event handler ({$callers}), so the browser sends its arguments, but parameter \${$param['name']} {$problem}",
                    $symbol->offset,
                );
                $source = @file_get_contents($symbol->path);
                $out[] = $source === false ? $error->withPath($this->display($symbol->path)) : $error->withLocation($source, $this->display($symbol->path));
            }
        }
        foreach ($this->checkUnusedGuards() as $problem) {
            $out[] = $problem;
        }
        foreach ($this->checkContextPolicies() as $problem) {
            $out[] = $problem;
        }
        return $out;
    }

    /**
     * Guards run when something outside the app calls a function: the browser, an HTTP client, the Admin Console or
     * another service. On a function only the app's own PHP calls, a guard never runs, whatever it looks like. (One
     * that nothing calls at all is only unused.)
     *
     * @return list<CompileError>
     */
    private function checkUnusedGuards(): array
    {
        $out = [];
        $called = $this->serverFunctions();
        $named = array_merge(...array_values(array_map(static fn (array $entry): array => $entry['lookups'], $this->manifestOrRefresh()['files'])));
        foreach ($this->tableOrRefresh()->all() as $symbol) {
            if (!isset($named[$symbol->key()]) || $symbol->isComponent() || $symbol->guards === [] || $symbol->route !== null || isset($called[$symbol->fqn]) || ServerRegistry::has($symbol->fqn)) {
                continue;
            }
            $guard = null;
            foreach ($symbol->guards as $written) {
                $name = (string) strtok($written, '(');
                if ($name === 'Admin' || $name === 'Service') {
                    continue 2;
                }
                $guard ??= $name;
            }
            $error = new CompileError("{$symbol->fqn}() has #[{$guard}], but nothing outside the app can call it (no event handler, #[Route], #[Admin] or #[Service]), "
                . 'so the guard never runs: PHP code that calls a function isn\'t checked. Remove it, or check inside the function, e.g. with Auth::authorize()', $symbol->offset);
            $source = @file_get_contents($symbol->path);
            $out[] = $source === false ? $error->withPath($this->display($symbol->path)) : $error->withLocation($source, $this->display($symbol->path));
        }
        return $out;
    }

    /**
     * Verifies context('key', ...) bindings across all components against Context policies
     * (serverOnly, allow-lists, readonly mutations, and strict-mode typo detection).
     *
     * @return list<CompileError>
     */
    private function checkContextPolicies(): array
    {
        if (Context::policies() === [] && !Context::isStrict()) {
            return [];
        }
        $out = [];
        $fileCache = [];

        foreach ($this->tableOrRefresh()->all() as $symbol) {
            if (!$symbol->isComponent()) {
                continue;
            }
            $source = $fileCache[$symbol->path] ??= (string) (@file_get_contents($symbol->path) ?: '');
            if ($source === '' || !str_contains($source, 'context(')) {
                continue;
            }

            $bodyStart = $symbol->offset;
            $brace = strpos($source, '{', $bodyStart);
            if ($brace === false) {
                continue;
            }
            $bodyEnd = self::findMatchingBrace($source, $brace);
            $body = substr($source, $brace, $bodyEnd - $brace + 1);

            if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)\s*=\s*context\(\s*([\'"])([^\'"]+)\2/', $body, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $i => $fullMatch) {
                    $var = $matches[1][$i][0];
                    $key = $matches[3][$i][0];
                    $offset = $brace + (int) $fullMatch[1];
                    $afterDeclOffset = (int) $fullMatch[1] + strlen($fullMatch[0]);

                    if (Context::isStrict() && !Context::has($key)) {
                        $out[] = (new CompileError(
                            "Unknown context key '{$key}'" . Context::suggest($key),
                            $offset,
                        ))->withLocation($source, $this->display($symbol->path));
                        continue;
                    }

                    $policy = Context::policy($key);
                    if ($policy === null) {
                        continue;
                    }

                    if ($policy['serverOnly']) {
                        $out[] = (new CompileError(
                            "Context '{$key}' is server-only and cannot be bound with context() in <{$symbol->fqn}>",
                            $offset,
                        ))->withLocation($source, $this->display($symbol->path));
                        continue;
                    }

                    if ($policy['allow'] !== [] && !Context::matchesAllow($symbol->fqn, $policy['allow'])) {
                        $out[] = (new CompileError(
                            "<{$symbol->fqn}> is not allowed to access context '{$key}' (allowed: " . implode(', ', $policy['allow']) . ')',
                            $offset,
                        ))->withLocation($source, $this->display($symbol->path));
                    }

                    if ($policy['readonly']) {
                        $rest = substr($body, $afterDeclOffset);
                        $qVar = preg_quote($var, '/');
                        if (preg_match('/\$' . $qVar . '(?:\s*(?:\+=|-=|\.=|\+\+|--|=(?!=))|\s*\[[^\]]*\]\s*=)/', $rest, $mut, PREG_OFFSET_CAPTURE)) {
                            $mutOffset = $brace + $afterDeclOffset + (int) $mut[0][1];
                            $out[] = (new CompileError(
                                "Context '{$key}' is read-only and cannot be modified in <{$symbol->fqn}>",
                                $mutOffset,
                            ))->withLocation($source, $this->display($symbol->path));
                        }
                    }
                }
            }
        }
        return $out;
    }

    private static function findMatchingBrace(string $source, int $openPos): int
    {
        $depth = 0;
        $len = strlen($source);
        $inSingle = false;
        $inDouble = false;
        for ($i = $openPos; $i < $len; $i++) {
            $ch = $source[$i];
            if ($ch === '\\' && ($inSingle || $inDouble)) {
                $i++;
                continue;
            }
            if ($ch === "'" && !$inDouble) {
                $inSingle = !$inSingle;
            } elseif ($ch === '"' && !$inSingle) {
                $inDouble = !$inDouble;
            } elseif (!$inSingle && !$inDouble) {
                if ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}') {
                    $depth--;
                    if ($depth === 0) {
                        return $i;
                    }
                }
            }
        }
        return $len - 1;
    }

    /**
     * @return array<string, array{path: string, line: int, props: list<array<string, mixed>>, interactive: bool}>
     *         fully qualified name => where it is declared and its props
     */
    public function components(): array
    {
        $manifest = $this->manifestOrRefresh();
        $out = [];
        foreach ($this->tableOrRefresh()->all() as $symbol) {
            if (!$symbol->isComponent()) {
                continue;
            }
            $entry = $manifest['files'][$symbol->path] ?? null;
            $out[$symbol->fqn] = [
                'path' => $this->display($symbol->path),
                'line' => $this->lineOf($symbol),
                'props' => $symbol->params,
                'interactive' => in_array($symbol->fqn, $entry['interactive'] ?? [], true),
            ];
        }
        ksort($out);
        return $out;
    }

    /**
     * The component graph Lyn Studio draws: every component with its props, the components it renders (and the
     * props it passes them), the pages and layouts, and the contexts each component reads or writes: shared
     * browser state (context('key')) and request values on the server (Context::get('key')).
     *
     * @return array{components: list<array<string, mixed>>, contexts: list<array<string, mixed>>, problems: list<array{file: string, line: int, message: string}>}
     */
    public function graph(): array
    {
        $table = $this->tableOrRefresh();
        $session = new CompileSession($table, fn (string $p): SourceUnit => $this->unit($p), $this->display(...));
        $pages = [];
        $layoutsOf = [];
        $layouts = [];
        try {
            foreach ($this->routes()->all() as $route) {
                $pages[$route->component] = $route->path;
                $layoutsOf[$route->component] = $route->layouts;
                foreach ($route->layouts as $layout) {
                    $layouts[$layout] = true;
                }
            }
        } catch (\Throwable) {
            // a broken route table still leaves the components to draw
        }

        $components = [];
        $contexts = [];
        $problems = [];
        $useContext = static function (string $kind, string $key, string $who, string $access, ?string $default = null) use (&$contexts): void {
            $id = $kind . ':' . $key;
            $contexts[$id] ??= ['id' => $id, 'key' => $key, 'kind' => $kind, 'default' => null, 'readers' => [], 'writers' => []];
            if ($default !== null && $contexts[$id]['default'] === null) {
                $contexts[$id]['default'] = $default;
            }
            $list = $access === 'write' ? 'writers' : 'readers';
            if (!in_array($who, $contexts[$id][$list], true)) {
                $contexts[$id][$list][] = $who;
            }
        };

        foreach ($this->files() as $path) {
            $file = $this->display($path);
            try {
                $unit = $this->unit($path);
            } catch (CompileError $e) {
                $problems[] = ['file' => $file, 'line' => $this->located($e, $path)->sourceLine ?? 0, 'message' => $e->getMessage()];
                continue;
            } catch (RuntimeException $e) {
                $problems[] = ['file' => $file, 'line' => 0, 'message' => $e->getMessage()];
                continue;
            }
            $analysed = [];
            try {
                foreach ((new \Lyn\Compiler\ComponentAnalyzer())->analyzeFile($unit->template, $unit->toSource(...))['components'] as $def) {
                    $analysed[strtolower($def->name)] = $def;
                }
            } catch (CompileError $e) {
                $problems[] = ['file' => $file, 'line' => CompileError::lineColumn($unit->source, $e->offset ?? 0)[0], 'message' => $e->getMessage()];
            }
            $resolver = $session->resolverFor($unit);

            foreach ($unit->declarations as $decl) {
                $fqn = $unit->qualify($decl['name']);
                $from = $unit->toSource($decl['startOffset']);
                $to = $unit->toSource($decl['endOffset']);
                $text = substr($unit->source, $from, max(0, $to - $from));
                // Request values on the server: any function can read or set them
                foreach (self::serverContextUses($text) as [$key, $access]) {
                    $useContext('server', $key, $fqn, $access);
                }
                if (!$decl['isComponent']) {
                    continue;
                }

                $renders = [];
                foreach ($unit->nodes as $k => $root) {
                    $at = $unit->placeholders[$k][0] ?? -1;
                    if ($at < $decl['startOffset'] || $at > $decl['endOffset']) {
                        continue;
                    }
                    self::componentTags($root, static function (JsxElementNode $tag) use (&$renders, $resolver, $unit): void {
                        $symbol = $resolver->resolve($tag->tag);
                        $props = [];
                        foreach ($tag->attributes as $attr) {
                            $props[] = $attr->name;
                        }
                        if ($tag->children !== []) {
                            $props[] = 'children';
                        }
                        $renders[] = [
                            'component' => $symbol !== null && $symbol->isComponent() ? $symbol->fqn : null,
                            'tag' => $tag->tag,
                            'props' => array_values(array_unique($props)),
                            'line' => CompileError::lineColumn($unit->source, $tag->offset)[0],
                        ];
                    });
                }

                $uses = [];
                $def = $analysed[strtolower($decl['name'])] ?? null;
                foreach ($def?->contexts ?? [] as $var => $key) {
                    $default = preg_match('/\$' . preg_quote((string) $var, '/') . '\s*=\s*context\(\s*([\'"])' . preg_quote($key, '/') . '\1\s*,\s*(.+?)\);/s', $text, $m) ? trim($m[2]) : null;
                    $access = self::writesVariable($text, (string) $var) ? 'write' : 'read';
                    $useContext('client', $key, $fqn, 'read', $default);
                    if ($access === 'write') {
                        $useContext('client', $key, $fqn, 'write');
                    }
                    $uses[] = ['id' => 'client:' . $key, 'key' => $key, 'kind' => 'client', 'access' => $access, 'variable' => '$' . $var];
                }
                foreach (self::serverContextUses($text) as [$key, $access]) {
                    $uses[] = ['id' => 'server:' . $key, 'key' => $key, 'kind' => 'server', 'access' => $access];
                }

                $symbol = $table->get($fqn);
                $components[] = [
                    'id' => $fqn,
                    'name' => $decl['name'],
                    'file' => $file,
                    'line' => CompileError::lineColumn($unit->source, $unit->toSource($decl['nameOffset']))[0],
                    'kind' => isset($pages[$fqn]) ? 'page' : (isset($layouts[$fqn]) ? 'layout' : 'component'),
                    'route' => $pages[$fqn] ?? null,
                    'layouts' => $layoutsOf[$fqn] ?? [],
                    'props' => self::graphProps($symbol?->params ?? $decl['params'], $decl['signatureParams']),
                    'renders' => $renders,
                    'contexts' => $uses,
                ];
            }
        }

        // What the bootstrap file sets for every request
        if ($this->bootstrap !== null && is_file($this->bootstrap)) {
            foreach (self::serverContextUses((string) file_get_contents($this->bootstrap)) as [$key, $access]) {
                $useContext('server', $key, $this->display($this->bootstrap), $access);
            }
        }

        usort($components, static fn (array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);
        ksort($contexts);
        return ['components' => $components, 'contexts' => array_values($contexts), 'problems' => $problems];
    }

    /** Calls $visit for every component tag in a JSX tree, nested ones (in attributes and {...}) included. */
    private static function componentTags(JsxElementNode|JsxExprNode $node, Closure $visit): void
    {
        if ($node instanceof JsxExprNode) {
            foreach ($node->nestedJsx as $nested) {
                self::componentTags($nested, $visit);
            }
            return;
        }
        if ($node->isComponent) {
            $visit($node);
        }
        foreach ($node->attributes as $attr) {
            if ($attr->expr !== null) {
                self::componentTags($attr->expr, $visit);
            }
        }
        foreach ($node->children as $child) {
            if ($child instanceof JsxElementNode || $child instanceof JsxExprNode) {
                self::componentTags($child, $visit);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $params
     * @return list<array{name: string, type: string, required: bool, default: ?string}>
     */
    private static function graphProps(array $params, string $signature): array
    {
        $defaults = [];
        foreach (self::splitTopLevel($signature) as $part) {
            if (preg_match('/\$([A-Za-z_]\w*)\s*=\s*(.+)$/s', trim($part), $m)) {
                $defaults[$m[1]] = trim($m[2]);
            }
        }
        $out = [];
        foreach ($params as $param) {
            $name = (string) $param['name'];
            $type = (string) ($param['type'] ?? '');
            $out[] = [
                'name' => $name,
                'type' => ($param['nullable'] ?? false) && $type !== '' && !str_starts_with($type, '?') && $type !== 'mixed' ? '?' . $type : $type,
                'required' => !($param['optional'] ?? false) && !($param['variadic'] ?? false),
                'default' => $defaults[$name] ?? null,
            ];
        }
        return $out;
    }

    /** @return list<string> the parts of a parameter list, split at commas outside brackets and strings */
    private static function splitTopLevel(string $list): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $current = '';
        $len = strlen($list);
        for ($i = 0; $i < $len; $i++) {
            $c = $list[$i];
            if ($quote !== null) {
                $current .= $c;
                if ($c === '\\' && $i + 1 < $len) {
                    $current .= $list[++$i];
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $c;
        }
        if (trim($current) !== '') {
            $parts[] = $current;
        }
        return $parts;
    }

    /** Whether code assigns to $name after declaring it (in a handler: $cart[$id] = ..., $n++, $s .= ...). */
    private static function writesVariable(string $code, string $name): bool
    {
        $v = preg_quote($name, '/');
        $assign = '/(?<![\w$])\$' . $v . '\b(?:\s*\[[^\]\n]*\])*\s*(?:\?\?|\*\*|[-+*\/.%|&^])?=(?![=>])/';
        $count = preg_match_all($assign, $code);
        return $count > 1 || preg_match('/(?<![\w$])\$' . $v . '\b(?:\s*\[[^\]\n]*\])*\s*(?:\+\+|--)|(?:\+\+|--)\s*\$' . $v . '\b/', $code) === 1;
    }

    /** @return list<array{0: string, 1: string}> [key, read|write] for each Context::get/set/define/... with a literal key */
    private static function serverContextUses(string $code): array
    {
        $out = [];
        if (preg_match_all('/\bContext::(get|has|set|define|forget)\(\s*([\'"])([^\'"]+)\2/', $code, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $out[$m[3] . '|' . ($m[1] === 'get' || $m[1] === 'has' ? 'read' : 'write')] = [$m[3], $m[1] === 'get' || $m[1] === 'has' ? 'read' : 'write'];
            }
        }
        return array_values($out);
    }

    /**
     * Every plain (non-component) function declared in the project's .lyn files.
     *
     * @return array<string, array{path: string, line: int, params: list<array<string, mixed>>, route: ?string, method: ?string}>
     */
    public function functions(): array
    {
        $out = [];
        foreach ($this->tableOrRefresh()->all() as $symbol) {
            if ($symbol->isComponent()) {
                continue;
            }
            $out[$symbol->fqn] = [
                'path' => $this->display($symbol->path),
                'line' => $this->lineOf($symbol),
                'params' => $symbol->params,
                'route' => $symbol->route,
                'method' => $symbol->method,
            ];
        }
        ksort($out);
        return $out;
    }

    /**
     * Every function reachable from the browser, with where it is declared and which handlers call it.
     *
     * why: for a function markup calls on the server, what the browser can't run in it
     *
     * @return array<string, array{path: string, line: int, callers: list<string>, why?: string}>
     */
    public function serverFunctions(): array
    {
        $manifest = $this->manifestOrRefresh();
        $out = [];
        $table = $this->tableOrRefresh();
        foreach ($manifest['files'] as $entry) {
            foreach ($entry['serverCalls'] as $call) {
                $symbol = $table->get($call['fqn']);
                if ($symbol === null) {
                    continue;
                }
                $out[$symbol->fqn] ??= ['path' => $this->display($symbol->path), 'line' => $this->lineOf($symbol), 'callers' => []];
                foreach ($call['callers'] as $caller) {
                    $out[$symbol->fqn]['callers'][] = $caller;
                }
                if (isset($call['why'])) {
                    $out[$symbol->fqn]['why'] = $call['why'];
                }
            }
        }
        foreach ($out as &$info) {
            $info['callers'] = array_values(array_unique($info['callers']));
            sort($info['callers']);
        }
        unset($info);
        ksort($out);
        return $out;
    }

    /** JavaScript of every interactive component (for static builds). */
    public function allScripts(): string
    {
        $manifest = $this->manifestOrRefresh();
        $chunks = [];
        foreach ($manifest['files'] as $entry) {
            if ($entry['js'] !== '') {
                $chunks[] = $entry['js'];
            }
        }
        return implode("\n\n", $chunks);
    }

    /** @return list<string> absolute paths of the project's .lyn files */
    public function files(): array
    {
        $files = [];
        foreach (array_keys($this->sources) as $root) {
            if (is_file($root)) {
                $files[] = $root;
                continue;
            }
            $iterator = new RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
                    static fn (\SplFileInfo $f): bool => !($f->isDir() && (in_array($f->getFilename(), self::SKIP_DIRS, true) || str_starts_with($f->getFilename(), '.'))),
                ),
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && SourceFile::is($file->getFilename())) {
                    $files[] = $file->getPathname();
                }
            }
        }
        $files = array_values(array_unique($files));
        sort($files);
        return $files;
    }

    /** @return list<string> files (as displayed) the last refresh, check or freeze compiled */
    public function recompiled(): array
    {
        return $this->recompiled;
    }

    /** The folder file paths are shown relative to (where lyn.json is). */
    public function basePath(): string
    {
        return $this->basePath;
    }

    /** @return array<string, string|null> source directory => namespace prefix it maps to (null: no rule) */
    public function sources(): array
    {
        return $this->sources;
    }

    public function cacheDir(): string
    {
        return $this->cacheDir;
    }

    /** @return array<string, string> files that can't be compiled ('ui/Cart.lyn:12:5' when known) => why */
    public function brokenFiles(): array
    {
        $table = $this->tableOrRefresh();
        $out = [];
        foreach ($table->brokenFiles() as $path => $reason) {
            $at = $table->brokenAt($path);
            $out[$this->display($path) . ($at !== null ? ":{$at[0]}:{$at[1]}" : '')] = $reason;
        }
        return $out;
    }

    /** The pages folder, or null if there is none. */
    public function pagesDir(): ?string
    {
        if ($this->pages === false) {
            return null;
        }
        if ($this->pages !== null) {
            $real = Path::real($this->pages);
            if ($real === false || !is_dir($real)) {
                throw new RuntimeException("The pages folder {$this->pages} does not exist");
            }
            return $real;
        }
        foreach (array_keys($this->sources) as $root) {
            return self::childDir($root, 'pages');
        }
        return null;
    }

    /**
     * A folder of $root named $name in any case: ui/pages (the standard) or ui/Pages (older projects), with the
     * name as it is on disk. Null if there is none.
     */
    private static function childDir(string $root, string $name): ?string
    {
        if (!is_dir($root)) {
            return null;
        }
        foreach ([$name, ucfirst($name)] as $candidate) {
            if (is_dir($root . '/' . $candidate) && in_array($candidate, scandir($root) ?: [], true)) {
                return $root . '/' . $candidate;
            }
        }
        return null;
    }

    /** The app's name ("name" in lyn.json), or null. */
    public function name(): ?string
    {
        return $this->settings['name'] ?? null;
    }

    /** What a page without a title of its own is called: "name" in lyn.json, else APP_NAME, else the app's folder. */
    public function title(): string
    {
        $name = $this->name() ?? trim((string) (\Lyn\Config\Env::get('APP_NAME') ?? ''));
        return $name !== '' ? $name : basename($this->basePath);
    }

    /** The extension of the source files the generators write ("extension" in lyn.json): "lyn" or "lphp". Both are read. */
    public function extension(): string
    {
        return $this->settings['extension'] ?? SourceFile::EXTENSIONS[0];
    }

    /**
     * The components folder: "components" in lyn.json, else a components (or Components) folder in the first source
     * folder. Absolute; null when there is none. A configured folder is returned even before it exists, so tools can
     * create it.
     */
    public function componentsDir(): ?string
    {
        if (isset($this->settings['components'])) {
            return Path::of($this->settings['components']);
        }
        foreach (array_keys($this->sources) as $root) {
            return self::childDir($root, 'components');
        }
        return null;
    }

    /**
     * The namespace files in componentsDir() declare: the prefix of the source folder it is in, followed by its
     * folders with a capital first letter (ui/components with {"ui": "App\\Ui"} => App\Ui\Components). Null without a
     * components folder, or when its source folder has no namespace rule.
     */
    public function componentsNamespace(): ?string
    {
        $dir = $this->componentsDir();
        return $dir === null ? null : $this->namespaceOf($dir);
    }

    /**
     * Where a generator puts a new component, and the namespace it declares there: componentsDir(), else
     * components/ in the first source folder.
     *
     * @return array{0: string, 1: string}
     */
    public function componentsTarget(): array
    {
        return $this->target($this->componentsDir(), 'components');
    }

    /**
     * Where a generator puts a new page, and the namespace it declares there: pagesDir(), else pages/ in the first
     * source folder.
     *
     * @return array{0: string, 1: string}
     */
    public function pagesTarget(): array
    {
        return $this->target($this->pagesDir(), 'pages');
    }

    /** @return array{0: string, 1: string} */
    private function target(?string $dir, string $name): array
    {
        $root = array_key_first($this->sources) ?? $this->basePath . '/ui';
        $dir ??= $root . '/' . $name;
        $prefix = $this->sources === [] ? 'App\\Ui' : (string) $this->sources[$root];
        return [$dir, $this->namespaceOf($dir) ?? ltrim($prefix . '\\' . ucfirst($name), '\\')];
    }

    /**
     * The namespace a folder inside a source folder maps to (each folder with a capital first letter: PHP namespaces
     * ignore case, so ui/pages and ui/Pages both hold App\Ui\Pages), or null when no source folder
     * with a namespace contains it.
     */
    public function namespaceOf(string $dir): ?string
    {
        $real = rtrim(Path::of($dir), '/');
        foreach ($this->sources as $root => $prefix) {
            if ($prefix === null || ($real !== $root && !str_starts_with($real, $root . '/'))) {
                continue;
            }
            $relative = trim(substr($real, strlen($root)), '/');
            if ($relative === '') {
                return $prefix;
            }
            return $prefix . '\\' . implode('\\', array_map(ucfirst(...), explode('/', $relative)));
        }
        return null;
    }

    /** The static files folder: "public" in lyn.json, else public/ next to lyn.json if it exists. Absolute or null. */
    public function publicDir(): ?string
    {
        if (isset($this->settings['public'])) {
            return Path::of($this->settings['public']);
        }
        $default = $this->basePath . '/public';
        return is_dir($default) ? $default : null;
    }

    /** The default SQLite database ("database" in lyn.json), absolute; null when lyn.json names none. */
    public function databasePath(): ?string
    {
        return $this->settings['database'] ?? null;
    }

    /** The migrations folder: "migrations" in lyn.json, else database/migrations next to lyn.json. Absolute. */
    public function migrationsDir(): string
    {
        return $this->settings['migrations'] ?? $this->basePath . '/database/migrations';
    }

    /** The port `lyn serve` listens on unless --port says otherwise ("port" in lyn.json), or null. */
    public function port(): ?int
    {
        return $this->settings['port'] ?? null;
    }

    /** 'spa' or 'ssr' (lyn.json's 'mpa' is 'ssr'). */
    public function navigation(): string
    {
        return $this->navigation;
    }

    /** The project's pages and their URLs. */
    public function routes(): RouteTable
    {
        $manifest = $this->manifestOrRefresh();
        if ($this->table === null && ($manifest['frozen'] ?? false) && is_array($manifest['routes']['data'] ?? null)) {
            // Production: the routes as `lyn cache` found them, without the project's symbols or a look at the folders
            $this->routesTable = null;
            return $this->routes ??= RouteTable::fromCacheArray($manifest['routes']['data'], $this->requireSymbol(...));
        }
        $table = $this->tableOrRefresh();
        if ($this->routes === null || $this->routesTable !== $table) {
            $cached = $this->manifest['routes'] ?? null;
            $pagesDir = $this->pagesDir();
            if (is_array($cached) && ($cached['pagesDir'] ?? false) === $pagesDir && is_array($cached['data'] ?? null)) {
                $this->routes = RouteTable::fromCacheArray($cached['data'], $this->requireSymbol(...));
            } else {
                $this->routes = RouteTable::build($table, $pagesDir, $this->display(...), $this->requireSymbol(...));
            }
            $this->routesTable = $table;
        }
        return $this->routes;
    }

    /** The .lyn file a compiled file in the cache came from (as display() shows it), for error messages. */
    public function sourceOfCompiled(string $compiledFile): ?string
    {
        $path = $this->sourcePathOfCompiled($compiledFile);
        return $path !== null ? $this->display($path) : null;
    }

    /** The same file's whole path, to read it. */
    public function sourcePathOfCompiled(string $compiledFile): ?string
    {
        // (PHP names a file by its real path; the cache's may lead through a link, as /var does on macOS)
        $dir = dirname($compiledFile);
        if ($dir !== $this->cacheDir . '/compiled' && (!is_dir($dir) || Path::real($dir) !== Path::real($this->cacheDir . '/compiled'))) {
            return null;
        }
        $name = basename($compiledFile);
        foreach (($this->manifest ?? $this->readManifest())['files'] ?? [] as $path => $entry) {
            if (($entry['compiled'] ?? null) === $name) {
                return (string) $path;
            }
        }
        return null;
    }

    public function display(string $path): string
    {
        $path = Path::slashes($path); // (PHP names a file its own way, in an exception for example)
        if ($this->basePath !== '' && str_starts_with($path, $this->basePath . '/')) {
            return substr($path, strlen($this->basePath) + 1);
        }
        return $path;
    }

    // ---------------------------------------------------------------------------------------------
    // SymbolSource: loading compiled files on demand

    public function requireSymbol(string $fqn): void
    {
        $manifest = $this->manifestOrRefresh();
        $path = $this->table === null ? (self::declared($manifest, $fqn)['path'] ?? null) : $this->table->get($fqn)?->path;
        if ($path === null) {
            throw new RuntimeException("No .lyn file in the project declares {$fqn}()");
        }
        $this->requireFile($path);
    }

    /**
     * A function's symbol, from the manifest itself: a request of a frozen project needs one or two of them, not a
     * table of all.
     *
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>|null
     */
    private static function declared(array $manifest, string $fqn): ?array
    {
        $key = strtolower(ltrim($fqn, '\\'));
        $path = $manifest['componentMap'][$key] ?? $manifest['serverFnMap'][$key]['path'] ?? null;
        foreach ($path !== null ? [$manifest['files'][$path]] : $manifest['files'] as $entry) {
            foreach ($entry['error'] === null ? $entry['symbols'] : [] as $symbol) {
                if (strtolower($symbol['fqn']) === $key) {
                    return $symbol;
                }
            }
        }
        return null;
    }

    public function loadComponent(string $fqn): bool
    {
        $manifest = $this->manifestOrRefresh();
        $key = strtolower(ltrim($fqn, '\\'));
        if (isset($manifest['componentMap'][$key])) {
            $this->requireFile($manifest['componentMap'][$key]);
            return true;
        }
        $symbol = $this->tableOrRefresh()->get($fqn);
        if ($symbol === null || !$symbol->isComponent()) {
            return false;
        }
        $this->requireFile($symbol->path);
        return true;
    }

    public function loadServerFunction(string $fqn): bool
    {
        $manifest = $this->manifestOrRefresh();
        $key = strtolower(ltrim($fqn, '\\'));
        if (isset($manifest['serverFnMap'][$key])) {
            $entry = $manifest['serverFnMap'][$key];
            $this->requireFile($entry['path']);
            if (!ServerRegistry::has($entry['fqn'])) {
                ServerRegistry::register($entry['fqn'], \Closure::fromCallable($entry['fqn']));
            }
            return true;
        }
        $exposed = $this->serverFunctions();
        $symbol = $this->tableOrRefresh()->get($fqn);
        if ($symbol === null || $symbol->isComponent() || !isset($exposed[$symbol->fqn])) {
            return false; // never reachable unless an event handler calls it
        }
        $this->requireFile($symbol->path);
        if (!ServerRegistry::has($symbol->fqn)) {
            ServerRegistry::register($symbol->fqn, \Closure::fromCallable($symbol->fqn));
        }
        return true;
    }

    // ---------------------------------------------------------------------------------------------
    // Internals

    private function requireFile(string $path): void
    {
        // $path is a symbol's file, and symbols come from the manifest's files
        $entry = $this->manifestOrRefresh()['files'][$path];
        if ($entry['error'] !== null) {
            throw self::errorFromArray($entry['error']);
        }
        $compiled = $this->cacheDir . '/compiled/' . $entry['compiled'];
        if (isset($this->loaded[$compiled])) {
            return;
        }
        $this->loaded[$compiled] = true;
        require_once $compiled;
    }

    /**
     * Rescans the sources and recompiles what is stale. With $manifest empty, everything is compiled.
     *
     * @param array<string, mixed> $manifest
     */
    private function update(array $manifest, bool $frozen): void
    {
        $signature = $this->manifestSignature();
        if (($manifest['signature'] ?? null) !== $signature) {
            $manifest = $this->emptyManifest();
        }
        $manifest['signature'] = $signature;
        $manifest['frozen'] = $frozen;
        $changed = false;
        $this->recompiled = [];

        // 1. Scan: what each file declares (and record directory mtimes for fast-path refresh)
        $startedAt = time();
        [$files, $dirMtimes] = $this->scanSources();
        if (($manifest['dirMtimes'] ?? null) !== $dirMtimes) {
            $manifest['dirMtimes'] = $dirMtimes;
            $changed = true;
        }
        if ($dirMtimes !== [] && max($dirMtimes) >= ($manifest['scannedAt'] ?? 0) - 1) {
            $manifest['scannedAt'] = $startedAt;
            $changed = true;
        }
        $present = array_flip($files);
        foreach (array_keys($manifest['files']) as $path) {
            if (!isset($present[$path])) {
                $this->deleteCompiled($manifest['files'][$path]['compiled'] ?? null);
                unset($manifest['files'][$path]);
                $changed = true;
            }
        }
        foreach ($files as $path) {
            clearstatcache(true, $path);
            $mtime = (int) @filemtime($path);
            $size = (int) @filesize($path);
            $entry = $manifest['files'][$path] ?? null;
            // Timestamps have one-second resolution: a file modified in the second it was last read may
            // have changed again without its size or time changing, so it is re-read until it settles
            if ($entry !== null && $entry['mtime'] === $mtime && $entry['size'] === $size && $mtime < ($entry['verifiedAt'] ?? 0) - 1) {
                continue;
            }
            $source = (string) @file_get_contents($path);
            $hash = sha1($source);
            if ($entry !== null && $entry['hash'] === $hash) {
                if ($entry['mtime'] !== $mtime || $entry['size'] !== $size || $mtime >= ($entry['verifiedAt'] ?? 0) - 1) {
                    $manifest['files'][$path]['mtime'] = $mtime;
                    $manifest['files'][$path]['size'] = $size;
                    $manifest['files'][$path]['verifiedAt'] = time();
                    $changed = true;
                }
                continue;
            }
            $manifest['files'][$path] = $this->scan($path, $source, $mtime, $size, $hash, $entry);
            $changed = true;
        }

        // 2. Symbol table; a name declared twice is an error in the second file (in path order)
        $table = new SymbolTable();
        $this->fileProblems = [];
        foreach ($manifest['files'] as $path => $entry) {
            if ($entry['scanError'] !== null) {
                $this->fileProblems[$path] = $entry['scanError']['reason'];
                $table->markBroken($path, $entry['scanError']['reason'], $entry['scanError']['line'] ?? null, $entry['scanError']['column'] ?? null);
                continue;
            }
            foreach ($entry['symbols'] as $data) {
                $symbol = Symbol::fromArray($data);
                $existing = $table->add($symbol);
                if ($existing !== null && !isset($this->fileProblems[$path])) {
                    $what = $symbol->isComponent() ? "Component <{$symbol->shortName()}>" : "Function {$symbol->shortName()}()";
                    $this->fileProblems[$path] = "{$what} ({$symbol->fqn}) is already declared in "
                        . $this->display($existing->path) . ':' . $this->lineOf($existing)
                        . '. Rename one of them or put them in different namespaces';
                    $manifest['files'][$path]['duplicate'] = $this->errorToArray(
                        $this->located(new CompileError($this->fileProblems[$path], $symbol->offset), $path),
                    );
                    $table->markBroken($path, $this->fileProblems[$path]);
                }
            }
            if (!isset($this->fileProblems[$path]) && ($entry['duplicate'] ?? null) !== null) {
                $manifest['files'][$path]['duplicate'] = null;
                $manifest['files'][$path]['compiledHash'] = null; // recompile now that it is usable
            }
        }

        // 3. Compile what is stale
        foreach ($manifest['files'] as $path => $entry) {
            $problem = $entry['scanError'] ?? $entry['duplicate'] ?? null;
            if ($problem !== null) {
                if ($entry['error'] !== $problem) {
                    $this->deleteCompiled($entry['compiled']);
                    $manifest['files'][$path] = ['error' => $problem, 'compiled' => null, 'compiledHash' => null, 'js' => '', 'serverCalls' => [], 'interactive' => []] + $entry;
                    $changed = true;
                }
                continue;
            }
            $fresh = $entry['compiledHash'] === $entry['hash']
                && LookupLog::stillValid($entry['lookups'], $table)
                && ($entry['compiled'] === null || is_file($this->cacheDir . '/compiled/' . $entry['compiled']));
            if ($fresh) {
                continue;
            }
            $manifest['files'][$path] = $this->compile($path, $entry, $table);
            $changed = true;
        }

        $pagesDir = $this->pagesDir();
        $routes = RouteTable::build($table, $pagesDir, $this->display(...), $this->requireSymbol(...));
        $cachedRoutes = $routes->problems() === [] ? ['pagesDir' => $pagesDir, 'data' => $routes->toCacheArray()] : null;
        if (($manifest['routes'] ?? null) !== $cachedRoutes) {
            $manifest['routes'] = $cachedRoutes;
            $changed = true;
        }

        if ($changed || $this->manifest === null) {
            $this->writeManifest($manifest);
        }
        // Set together, once the manifest is written: every symbol's file is in the manifest
        $this->manifest = $manifest;
        $this->table = $table;
        $this->routes = $routes;
        $this->routesTable = $table;
    }

    private function manifestSignature(): string
    {
        return Lyn::compilerSignature() . ':' . sha1(serialize($this->sources));
    }

    /**
     * Checks whether the cached manifest is still completely up-to-date without recursive directory traversal or locking.
     *
     * @param array<string, mixed> $manifest
     */
    private function isManifestFresh(array $manifest): bool
    {
        if (($manifest['signature'] ?? null) !== $this->manifestSignature()) {
            return false;
        }
        $dirMtimes = $manifest['dirMtimes'] ?? null;
        if (!is_array($dirMtimes) || $dirMtimes === []) {
            return false;
        }
        $scannedAt = $manifest['scannedAt'] ?? 0;
        foreach ($dirMtimes as $dir => $mtime) {
            clearstatcache(true, (string) $dir);
            // As for files: one changed in the second it was read may have got another file in that second
            if (!is_dir((string) $dir) || (int) @filemtime((string) $dir) !== $mtime || $mtime >= $scannedAt - 1) {
                return false;
            }
        }
        foreach ($manifest['files'] ?? [] as $path => $entry) {
            if (($entry['error'] ?? null) !== null) {
                return false;
            }
            clearstatcache(true, (string) $path);
            $mtime = (int) @filemtime((string) $path);
            $size = (int) @filesize((string) $path);
            if ($mtime !== ($entry['mtime'] ?? -1) || $size !== ($entry['size'] ?? -1) || $mtime >= ($entry['verifiedAt'] ?? 0) - 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * Walks all configured source roots once, returning both the sorted .lyn file list and every scanned
     * directory's mtime (so subsequent refreshes can detect additions/deletions with O(dirs) stat calls).
     *
     * @return array{0: list<string>, 1: array<string, int>}
     */
    private function scanSources(): array
    {
        $files = [];
        $dirMtimes = [];
        foreach (array_keys($this->sources) as $root) {
            if (is_file($root)) {
                $files[] = $root;
                $parent = dirname($root);
                clearstatcache(true, $parent);
                $dirMtimes[$parent] = (int) @filemtime($parent);
                continue;
            }
            clearstatcache(true, $root);
            $dirMtimes[$root] = (int) @filemtime($root);
            $iterator = new RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
                    static fn (\SplFileInfo $f): bool => !($f->isDir() && (in_array($f->getFilename(), self::SKIP_DIRS, true) || str_starts_with($f->getFilename(), '.'))),
                ),
                RecursiveIteratorIterator::SELF_FIRST,
            );
            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    $d = $item->getPathname();
                    clearstatcache(true, $d);
                    $dirMtimes[$d] = (int) @filemtime($d);
                } elseif ($item->isFile() && SourceFile::is($item->getFilename())) {
                    $files[] = $item->getPathname();
                }
            }
        }
        $files = array_values(array_unique($files));
        sort($files);
        ksort($dirMtimes);
        return [$files, $dirMtimes];
    }

    /**
     * @param array<string, mixed>|null $previous
     * @return array<string, mixed>
     */
    private function scan(string $path, string $source, int $mtime, int $size, string $hash, ?array $previous): array
    {
        $entry = [
            'mtime' => $mtime,
            'size' => $size,
            'hash' => $hash,
            'verifiedAt' => time(),
            'symbols' => [],
            'scanError' => null,
            'duplicate' => null,
            'error' => null,
            'compiled' => $previous['compiled'] ?? null,
            'compiledHash' => null,
            'lookups' => [],
            'serverCalls' => [],
            'interactive' => [],
            'js' => '',
        ];
        try {
            $unit = SourceUnit::parse($source, $path);
            $this->checkNamespace($unit);
            $this->units[$path] = $unit;
            $entry['symbols'] = array_map(static fn (Symbol $s): array => $s->toArray(), $unit->symbols());
        } catch (CompileError $e) {
            $entry['scanError'] = $this->errorToArray($e->withLocation($source, $this->display($path)));
        }
        return $entry;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function compile(string $path, array $entry, SymbolTable $table): array
    {
        $session = new CompileSession($table, fn (string $p): SourceUnit => $this->unit($p), $this->display(...));
        $entry['compiledHash'] = $entry['hash'];
        $this->recompiled[] = $this->display($path);
        try {
            $unit = $this->unit($path);
            $compiled = (new FileCompiler())->compileUnit($unit, $session);
        } catch (CompileError $e) {
            $this->deleteCompiled($entry['compiled']);
            $source = isset($unit) ? $unit->source : (string) @file_get_contents($path);
            return ['error' => $this->errorToArray($e->withLocation($source, $this->display($path))), 'compiled' => null,
                'lookups' => $session->log->entries(), 'serverCalls' => [], 'interactive' => [], 'js' => ''] + $entry;
        }

        $name = $entry['compiled'] ?? self::compiledName($this->display($path), $path);
        $this->writeAtomic($this->cacheDir . '/compiled/' . $name, $compiled->phpCode);
        unset($this->loaded[$this->cacheDir . '/compiled/' . $name]);

        $serverCalls = [];
        foreach ($compiled->serverCalls as $call) {
            $callers = [];
            foreach ($call['callers'] as $caller) {
                [$line] = CompileError::lineColumn($unit->source, $caller['offset']);
                $callers[] = $this->display($caller['path']) . ':' . $line;
            }
            $serverCalls[] = ['fqn' => $call['fqn'], 'callers' => array_values(array_unique($callers))] + (isset($call['why']) ? ['why' => $call['why']] : []);
        }

        return [
            'error' => null,
            'compiled' => $name,
            'lookups' => $compiled->lookups,
            'serverCalls' => $serverCalls,
            'interactive' => array_values(array_filter(
                $compiled->componentNames,
                static fn (string $fqn): bool => str_contains($compiled->jsCode, 'register(' . json_encode($fqn, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ','),
            )),
            'js' => $compiled->jsCode,
        ] + $entry;
    }

    private function unit(string $path): SourceUnit
    {
        if (!isset($this->units[$path])) {
            $source = @file_get_contents($path);
            if ($source === false) {
                throw new RuntimeException("Cannot read {$path}");
            }
            $this->units[$path] = SourceUnit::parse($source, $path);
        }
        return $this->units[$path];
    }

    /** With a namespace prefix configured for a source directory, a file's namespace must follow its folder. */
    private function checkNamespace(SourceUnit $unit): void
    {
        foreach ($this->sources as $root => $prefix) {
            if ($prefix === null || !str_starts_with($unit->path, $root . '/')) {
                continue;
            }
            // PHP namespaces ignore case, so ui/pages may hold namespace App\Ui\Pages (the message suggests StudlyCase)
            $expected = (string) $this->namespaceOf(dirname($unit->path));
            if (strcasecmp($unit->namespace, $expected) !== 0) {
                $found = $unit->namespace === '' ? 'no namespace' : "namespace {$unit->namespace}";
                throw new CompileError("This file declares {$found}, but files in this folder belong to `namespace {$expected};`", 0);
            }
            return;
        }
    }

    private function lineOf(Symbol $symbol): int
    {
        $source = $this->units[$symbol->path]->source ?? @file_get_contents($symbol->path);
        return is_string($source) ? CompileError::lineColumn($source, $symbol->offset)[0] : 0;
    }

    private function located(CompileError $e, string $path): CompileError
    {
        $source = $this->units[$path]->source ?? @file_get_contents($path);
        return is_string($source) ? $e->withLocation($source, $this->display($path)) : $e->withPath($this->display($path));
    }

    /** @param array{name: string, type: string, byRef: bool} $param */
    private static function browserParamProblem(array $param): ?string
    {
        if ($param['byRef']) {
            return 'is passed by reference, which the browser can\'t do';
        }
        $type = strtolower(ltrim($param['type'], '?'));
        if ($type === '') {
            return null;
        }
        $allowed = ['int', 'float', 'string', 'bool', 'array', 'mixed', 'null', 'true', 'false', 'iterable'];
        foreach (explode('|', str_replace(['(', ')'], '', $type)) as $part) {
            if (!in_array(trim($part), $allowed, true)) {
                return "has type {$param['type']}, which the browser can't send. Use int, float, string, bool, array or mixed";
            }
        }
        return null;
    }

    /** @return array<string, mixed> */
    private function manifestOrRefresh(): array
    {
        if ($this->manifest === null) {
            $this->refresh();
        }
        return $this->manifest;
    }

    private function tableOrRefresh(): SymbolTable
    {
        if ($this->table === null) {
            if ($this->manifest === null) {
                $this->refresh();
            }
            if ($this->table === null && $this->manifest !== null) {
                $this->table = $this->tableFromManifest($this->manifest);
            }
        }
        return $this->table;
    }

    /** @param array<string, mixed> $manifest */
    private function tableFromManifest(array $manifest): SymbolTable
    {
        $table = new SymbolTable();
        foreach ($manifest['files'] as $entry) {
            if ($entry['error'] !== null) {
                continue;
            }
            foreach ($entry['symbols'] as $data) {
                $table->add(Symbol::fromArray($data));
            }
        }
        return $table;
    }

    /** @return array<string, mixed> */
    private function emptyManifest(): array
    {
        return ['version' => self::MANIFEST_VERSION, 'signature' => null, 'frozen' => false, 'files' => []];
    }

    /** @return array<string, mixed>|null */
    private function readManifest(): ?array
    {
        $data = @include $this->cacheDir . '/manifest.php';
        return is_array($data) && ($data['version'] ?? null) === self::MANIFEST_VERSION ? $data : null;
    }

    /** @param array<string, mixed> $manifest */
    private function writeManifest(array $manifest): void
    {
        // Precompute O(1) lookup maps so frozen production requests skip SymbolTable allocation completely
        $componentMap = [];
        $fnPaths = [];
        foreach ($manifest['files'] ?? [] as $entry) {
            if (($entry['error'] ?? null) !== null) {
                continue;
            }
            foreach ($entry['symbols'] ?? [] as $sym) {
                $k = strtolower(ltrim((string) $sym['fqn'], '\\'));
                if (($sym['kind'] ?? null) === Symbol::COMPONENT) {
                    $componentMap[$k] = (string) $sym['path'];
                } elseif (($sym['kind'] ?? null) === Symbol::FUNCTION) {
                    $fnPaths[$k] = ['fqn' => (string) $sym['fqn'], 'path' => (string) $sym['path']];
                }
            }
        }
        $serverFnMap = [];
        foreach ($manifest['files'] ?? [] as $entry) {
            if (($entry['error'] ?? null) !== null) {
                continue;
            }
            foreach ($entry['serverCalls'] ?? [] as $call) {
                $fqn = is_array($call) ? (string) ($call['fqn'] ?? '') : (string) $call;
                $k = strtolower(ltrim($fqn, '\\'));
                if (isset($fnPaths[$k])) {
                    $serverFnMap[$k] = $fnPaths[$k];
                }
            }
        }
        $manifest['componentMap'] = $componentMap;
        $manifest['serverFnMap'] = $serverFnMap;

        $this->ensureDir($this->cacheDir);
        CacheFolder::claim($this->cacheDir . '/manifest.php');
        $this->writeAtomic($this->cacheDir . '/manifest.php', "<?php\n\n// Generated by Lyn. Do not edit.\nreturn " . var_export($manifest, true) . ";\n");
        $this->manifest = $manifest;
    }

    private function writeAtomic(string $path, string $contents): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        // A failure is reported by the exception below, not by PHP's warning
        if (@file_put_contents($tmp, $contents) === false || !Path::move($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("Cannot write {$path}");
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    private function deleteCompiled(?string $name): void
    {
        if ($name !== null) {
            @unlink($this->cacheDir . '/compiled/' . $name);
        }
    }

    private function ensureDir(string $dir): void
    {
        $new = !is_dir($this->cacheDir);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create the Lyn cache directory {$dir}");
        }
        // Only in a folder that Lyn made: "cache" in lyn.json can name one of the app's
        if ($new && basename($this->cacheDir) !== '' && is_dir($this->cacheDir)) {
            @file_put_contents($this->cacheDir . '/.gitignore', "*\n");
        }
    }

    /** Whether `lyn cache` froze the cache on the disk, read without bringing anything up to date. */
    public function wasFrozen(): bool
    {
        return (bool) (($this->manifest ?? $this->readManifest())['frozen'] ?? false);
    }

    private static function compiledName(string $displayPath, string $path): string
    {
        $slug = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', dirname($displayPath) . '/' . SourceFile::name($displayPath)), '_');
        return substr($slug, -80) . '.' . substr(sha1($path), 0, 10) . '.php';
    }

    /** @return array<string, mixed> */
    private function errorToArray(CompileError $e): array
    {
        return ['reason' => $e->reason, 'offset' => $e->offset, 'line' => $e->sourceLine, 'column' => $e->sourceColumn, 'path' => $e->sourcePath];
    }

    /** @param array<string, mixed> $data */
    private static function errorFromArray(array $data): CompileError
    {
        return new CompileError($data['reason'], $data['offset'], $data['line'], $data['column'], $data['path']);
    }

    private static function absolute(string $root, string $path): string
    {
        return Path::slashes(Path::isAbsolute($path) ? $path : $root . '/' . $path);
    }
}

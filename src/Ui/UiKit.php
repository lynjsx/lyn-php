<?php

declare(strict_types=1);

namespace Lyn\Ui;

use JsonException;
use Lyn\Compiler\CompileError;
use Lyn\Compiler\SourceFile;
use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\Path;
use RuntimeException;

/**
 * Shareable UI Component Library manager (`lyn ui:list`, `lyn ui:add`, `lyn ui:export`, `lyn ui:install`).
 *
 * Developers can install built-in components directly into their project's components folder (`ui/components/`, "components" in lyn.json)
 * (with namespaces rewritten automatically), or package any `.lyn` component into a portable
 * `.lyn-ui.json` bundle to share on GitHub or online UI libraries.
 */
final class UiKit
{
    public const SCHEMA = 'lyn-ui/v1';

    /** The most bytes a component to install may have (compiling this many tokens stays within 128 MB); the bundled ones have a few thousand */
    private const MAX_SOURCE = 200_000;

    /**
     * Built-in shareable UI components.
     *
     * @return array<string, array{name: string, version: string, category: string, description: string, tags: list<string>, file: string}>
     */
    public static function catalog(): array
    {
        $dir = __DIR__ . DIRECTORY_SEPARATOR . 'components';
        return [
            'DataTable' => [
                'name' => 'DataTable',
                'version' => '1.0.0',
                'category' => 'Data',
                'description' => 'Advanced data table with live search, column sorting, row selection, per-page selector, and pagination.',
                'tags' => ['table', 'list', 'sort', 'search', 'pagination'],
                'file' => $dir . DIRECTORY_SEPARATOR . 'DataTable.lyn',
            ],
            'Pagination' => [
                'name' => 'Pagination',
                'version' => '1.0.0',
                'category' => 'Navigation',
                'description' => 'Windowed page navigation bar with ellipsis, Prev/Next, and item range summary.',
                'tags' => ['pagination', 'navigation', 'ssr', 'spa'],
                'file' => $dir . DIRECTORY_SEPARATOR . 'Pagination.lyn',
            ],
            'VirtualList' => [
                'name' => 'VirtualList',
                'version' => '1.0.0',
                'category' => 'Data',
                'description' => 'High-performance virtualized list rendering only visible rows (+ overscan) for 10,000+ items.',
                'tags' => ['virtual', 'list', 'performance', 'scroll'],
                'file' => $dir . DIRECTORY_SEPARATOR . 'VirtualList.lyn',
            ],
            'CrudPanel' => [
                'name' => 'CrudPanel',
                'version' => '1.0.0',
                'category' => 'CRUD',
                'description' => 'Interactive CRUD panel with search, pagination, inline Create/Edit form with validation, and Delete.',
                'tags' => ['crud', 'table', 'form', 'admin'],
                'file' => $dir . DIRECTORY_SEPARATOR . 'CrudPanel.lyn',
            ],
        ];
    }

    /**
     * Copies a built-in UI component into $destDir, rewriting its PHP namespace to $namespace.
     */
    public static function add(string $component, string $destDir, string $namespace = 'App\\Ui\\Components', bool $overwrite = false, string $extension = SourceFile::EXTENSIONS[0]): string
    {
        $catalog = self::catalog();
        $found = null;
        foreach ($catalog as $key => $entry) {
            if (strcasecmp($key, $component) === 0) {
                $found = $entry;
                break;
            }
        }
        if ($found === null) {
            throw new RuntimeException("Unknown UI component '{$component}'. Available: " . implode(', ', array_keys($catalog)));
        }
        $source = (string) file_get_contents($found['file']);
        return self::writeComponent($found['name'], $source, $destDir, $namespace, $overwrite, $extension);
    }

    /**
     * Packages any `.lyn` file into a shareable `.lyn-ui.json` bundle (validating compilation first). A file of
     * $project may use the project's other components: the bundle names them under `requires`, and installs where
     * they are too.
     *
     * @param array{name?: string, version?: string, description?: string, author?: string, license?: string, tags?: list<string>} $meta
     * @return array<string, mixed> the bundle payload
     */
    public static function export(string $lynFile, ?string $outFile = null, array $meta = [], ?Project $project = null): array
    {
        if (!is_file($lynFile)) {
            throw new RuntimeException("Component file not found: {$lynFile}");
        }
        $source = (string) file_get_contents($lynFile);
        $inProject = $project !== null && $project->contains($lynFile);
        if ($inProject) {
            $project->refresh();
            // As the disk has it: ui/Components/Card.lyn also opens ui/components/Card.lyn where the case doesn't count
            foreach ($project->files() as $file) {
                if (strcasecmp($file, Path::of($lynFile)) === 0 && fileinode($file) === fileinode($lynFile)) {
                    $lynFile = $file;
                }
            }
        }
        $compiled = $inProject ? $project->compileFile($lynFile, $source) : Lyn::compileSource($source, $lynFile);
        $uses = $inProject ? $project->dependenciesOf($compiled, $lynFile) : [];
        if ($compiled->componentNames === []) {
            throw new RuntimeException("No Lyn components found in {$lynFile}");
        }

        $name = self::sanitizeName($meta['name'] ?? SourceFile::name($lynFile));
        $bundle = [
            'schema' => self::SCHEMA,
            'name' => $name,
            'version' => (string) ($meta['version'] ?? '1.0.0'),
            'description' => (string) ($meta['description'] ?? "Shareable Lyn UI component ({$name})"),
            'author' => (string) ($meta['author'] ?? ''),
            'license' => (string) ($meta['license'] ?? 'MIT'),
            'tags' => array_values($meta['tags'] ?? ['lyn-ui']),
            'components' => $compiled->componentNames,
            'source' => $source,
        ] + ($uses !== [] ? ['requires' => $uses] : []);

        if ($outFile !== null) {
            $dir = dirname($outFile);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            file_put_contents(
                $outFile,
                json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            );
        }

        return $bundle;
    }

    /**
     * Installs a shareable `.lyn-ui.json` bundle (file path or raw JSON string) into $destDir,
     * rewriting its namespace to $namespace and validating compilation before writing.
     */
    public static function install(string $pathOrJson, string $destDir, string $namespace = 'App\\Ui\\Components', bool $overwrite = false, ?Project $project = null): string
    {
        $raw = is_file($pathOrJson) ? (string) file_get_contents($pathOrJson) : $pathOrJson;
        try {
            $bundle = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("Invalid .lyn-ui.json bundle: {$e->getMessage()}");
        }

        if (!is_array($bundle) || ($bundle['schema'] ?? null) !== self::SCHEMA) {
            throw new RuntimeException('Unsupported UI bundle schema (expected ' . self::SCHEMA . ')');
        }
        foreach (['name', 'source'] as $key) {
            if (!is_string($bundle[$key] ?? '')) {
                throw new RuntimeException("The UI bundle's \"{$key}\" must be text");
            }
        }
        $name = self::sanitizeName($bundle['name'] ?? '');
        $source = $bundle['source'] ?? '';
        if ($source === '') {
            throw new RuntimeException('UI bundle is missing component source');
        }

        $rewritten = self::rewriteNamespace($source, $namespace);
        // Validate that the component compiles cleanly before installing
        self::check($rewritten, $name, $destDir, $project, array_filter((array) ($bundle['requires'] ?? []), is_string(...)));

        return self::writeComponent($name, $rewritten, $destDir, $namespace, $overwrite, $project?->extension() ?? SourceFile::EXTENSIONS[0], alreadyRewritten: true);
    }

    /**
     * Compiles a component that is about to be installed into $destDir: in $project it may use the project's others.
     *
     * @internal
     * @param array<array-key, string> $requires what its bundle says it needs
     */
    public static function check(string $source, string $name, string $destDir, ?Project $project, array $requires = []): void
    {
        if (strlen($source) > self::MAX_SOURCE) {
            // Compiling takes a few hundred times the memory
            throw new RuntimeException("{$name} is larger than " . number_format(self::MAX_SOURCE) . ' bytes, the most a component to install may have');
        }
        try {
            if ($project === null) {
                Lyn::compileSource($source, "{$name}.lyn");
                return;
            }
            $project->refresh();
            $dir = rtrim(Path::of($destDir), '/\\');
            $project->compileFile(SourceFile::target($dir, $name, $project->extension()), $source);
        } catch (CompileError $e) {
            $have = array_map(strtolower(...), array_keys(($project?->components() ?? []) + ($project?->functions() ?? [])));
            $missing = array_filter($requires, static fn (string $fqn): bool => !in_array(strtolower(ltrim($fqn, '\\')), $have, true));
            if ($missing !== []) {
                throw new RuntimeException("{$name} needs " . implode(', ', $missing) . ", which this project doesn't have: install that first ({$e->getMessage()})");
            }
            throw $e;
        }
    }

    private static function writeComponent(
        string $name,
        string $source,
        string $destDir,
        string $namespace,
        bool $overwrite,
        string $extension,
        bool $alreadyRewritten = false,
    ): string {
        $safe = self::sanitizeName($name);
        $path = SourceFile::target($destDir, $safe, $extension);
        $final = $alreadyRewritten ? $source : self::rewriteNamespace($source, $namespace);
        self::writeNew($path, $final, $overwrite, 'pass --force to overwrite');
        return $path;
    }

    /**
     * Writes an installed component, never through a symbolic link: that would change a file outside the folder the
     * component goes to, even a link to a file that doesn't exist yet. A $private file is its owner's only (0600).
     *
     * @internal
     */
    public static function writeNew(string $path, string $contents, bool $overwrite, string $hint, string $what = 'Component', bool $private = false): void
    {
        if (is_link($path)) {
            throw new RuntimeException("{$path} is a symbolic link; not writing through it");
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}");
        }
        // 'x' creates the file or fails: of two installs at once, one writes it and the other says it exists
        $mask = $private ? umask(0077) : null;
        $file = @fopen($path, $overwrite ? 'w' : 'x');
        if ($mask !== null) {
            umask($mask);
        }
        if ($file === false && !$overwrite && file_exists($path)) {
            throw new RuntimeException("{$what} already exists: {$path} ({$hint})");
        }
        if ($file === false || fwrite($file, $contents) !== strlen($contents)) {
            throw new RuntimeException("Cannot write {$path}");
        }
        fclose($file);
    }

    /**
     * The namespace to write into a component's source, without the outer backslashes.
     *
     * @internal
     */
    public static function checkNamespace(string $namespace): string
    {
        $ns = trim($namespace, '\\');
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $ns) !== 1) {
            throw new RuntimeException("Invalid namespace: '{$namespace}'");
        }
        return $ns;
    }

    private static function rewriteNamespace(string $source, string $namespace): string
    {
        $ns = self::checkNamespace($namespace);
        if (preg_match('/^\s*namespace\s+[^;]+;/m', $source) === 1) {
            return (string) preg_replace('/^\s*namespace\s+[^;]+;/m', "namespace {$ns};", $source, 1);
        }
        return (string) preg_replace('/^<\?php\s*/', "<?php\n\nnamespace {$ns};\n\n", $source, 1);
    }

    private static function sanitizeName(string $name): string
    {
        if (str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) {
            throw new RuntimeException("Invalid component name: '{$name}'");
        }
        $clean = preg_replace('/[^A-Za-z0-9_]/', '', $name) ?? '';
        if ($clean === '' || !ctype_alpha($clean[0])) {
            throw new RuntimeException("Invalid component name: '{$name}'");
        }
        return ucfirst($clean);
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Cli;

use Lyn\Compiler\SourceFile;
use Lyn\Ui\UiKit;
use RuntimeException;

/**
 * Creates component files that follow the project's folder and namespace layout.
 */
final class Scaffold
{
    /**
     * A folder that is there already is used whatever case it is typed in ("Components/Card" goes to ui/components),
     * so a case-sensitive disk never gets a second one beside it. A new pages or components folder is lowercase, as
     * in the standard layout (docs/project-structure.md); any other new folder keeps the name it was given.
     *
     * @param string $name component name, optionally in folders: "Cart/LineItem" or "Cart\LineItem"
     * @param string $dir the source directory to create it in
     * @param string|null $namespace the namespace that directory maps to (null: none)
     * @return string the created file's path
     */
    public static function component(string $name, string $dir, ?string $namespace, bool $interactive, string $extension = SourceFile::EXTENSIONS[0], bool $page = false): string
    {
        $parts = array_values(array_filter(preg_split('~[/\\\\]+~', trim($name)) ?: [], static fn (string $p): bool => $p !== ''));
        if ($parts === []) {
            throw new RuntimeException('Give the component a name, for example Cart/LineItem');
        }
        foreach ($parts as $part) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $part)) {
                throw new RuntimeException("'{$part}' is not a valid name: use letters, digits and underscores");
            }
        }
        $component = array_pop($parts);
        if (!ctype_upper($component[0])) {
            throw new RuntimeException("Component names start with a capital letter: {$component}");
        }

        $folder = rtrim($dir, '/\\');
        foreach ($parts as $depth => $part) {
            $parts[$depth] = self::folderName($folder, $part, $depth === 0);
            $folder .= '/' . $parts[$depth];
        }
        $path = SourceFile::target($folder, $component, $extension);
        if (file_exists($path)) {
            throw new RuntimeException("{$path} already exists");
        }

        // Each folder with a capital first letter, as Project::namespaceOf() gives it: ui/components is App\Ui\Components
        $ns = trim(implode('\\', array_filter([$namespace === null ? '' : trim($namespace, '\\'), ...array_map(ucfirst(...), $parts)])), '\\');
        $class = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $component));
        $header = "<?php\n\n" . ($ns !== '' ? "namespace {$ns};\n\n" : '');

        $title = trim((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $component));
        $body = $page ? <<<PHP
                use Lyn\Page;

                function {$component}(): mixed
                {
                    Page::title('{$title}');

                    return (
                        <main>
                            <h1>{$title}</h1>
                        </main>
                    );
                }

                PHP
            : ($interactive
            ? <<<PHP
                function {$component}(int \$initial = 0): mixed
                {
                    \$count = state(\$initial);

                    return (
                        <div class="{$class}">
                            <p>Count: {\$count}</p>
                            <button type="button" onClick={() => \$count++}>Add one</button>
                        </div>
                    );
                }

                PHP
            : <<<PHP
                function {$component}(mixed \$children = null): mixed
                {
                    return <div class="{$class}">{\$children}</div>;
                }

                PHP);

        UiKit::writeNew($path, $header . $body, false, 'nothing was changed');
        return $path;
    }

    /** The name of the folder in $parent that $typed means: one that is there, whatever its case, or the one to create. */
    private static function folderName(string $parent, string $typed, bool $top): string
    {
        $there = is_dir($parent) ? array_filter(scandir($parent) ?: [], static fn (string $n): bool => is_dir("{$parent}/{$n}")) : [];
        if (in_array($typed, $there, true)) {
            return $typed;
        }
        foreach ($there as $name) {
            if (strcasecmp($name, $typed) === 0) {
                return $name;
            }
        }
        $lower = strtolower($typed);
        return $top && in_array($lower, ['pages', 'components'], true) ? $lower : $typed;
    }
}

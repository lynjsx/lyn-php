<?php

declare(strict_types=1);

namespace Lyn\Compiler;

/**
 * The names of Lyn's source files. Card.lyn and Card.lphp are the same kind of file: a project may use either
 * extension, or both side by side. "extension" in lyn.json says which one the generators write.
 */
final class SourceFile
{
    /** The extensions a source file may have, the default first. */
    public const EXTENSIONS = ['lyn', 'lphp'];

    public static function is(string $path): bool
    {
        return self::name($path) !== basename($path);
    }

    /** The file's name without its folder and extension: ui/pages/Index.lphp => Index. */
    public static function name(string $path): string
    {
        $base = basename($path);
        foreach (self::EXTENSIONS as $extension) {
            if (strlen($base) > strlen($extension) + 1 && str_ends_with($base, '.' . $extension)) {
                return substr($base, 0, -strlen($extension) - 1);
            }
        }
        return $base;
    }

    /**
     * Where a generator writes $name in $dir: the file that is there with either extension (so a component never gets
     * a second file beside its first), else a new one with $extension.
     */
    public static function target(string $dir, string $name, string $extension = self::EXTENSIONS[0]): string
    {
        $path = rtrim(\Lyn\Runtime\Path::slashes($dir), '/\\') . '/' . $name . '.';
        foreach (self::EXTENSIONS as $existing) {
            if (is_file($path . $existing) || is_link($path . $existing)) {
                return $path . $existing;
            }
        }
        return $path . $extension;
    }
}

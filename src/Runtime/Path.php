<?php

declare(strict_types=1);

namespace Lyn\Runtime;

/**
 * Paths with forward slashes on every system.
 *
 * On Windows realpath() and folder listings answer with backslashes and lyn.json has forward slashes, so what was made
 * from both was mixed (ui\Pages/Index.lyn) and two names of one file weren't equal. Windows opens files by either, so
 * Lyn's own paths have forward slashes from where they are made: messages, the cache's manifest and source maps then
 * read the same everywhere. On other systems a backslash is a character of a name, and nothing is changed.
 *
 * @internal
 */
final class Path
{
    /** $separator is the system's, for tests. */
    public static function slashes(string $path, string $separator = DIRECTORY_SEPARATOR): string
    {
        if ($separator !== '\\') {
            return $path;
        }
        $path = str_replace('\\', '/', $path);
        // Editors name the drive in either case (file:///c%3A/app), and paths are compared as text
        return preg_match('~^[a-z]:(?:/|$)~', $path) === 1 ? ucfirst($path) : $path;
    }

    /** realpath() with forward slashes: false when there is no such file. */
    public static function real(string $path): string|false
    {
        $real = realpath($path);
        return $real === false ? false : self::slashes($real);
    }

    /** The real path of $path, or $path itself when there is no such file. */
    public static function of(string $path): string
    {
        $real = self::real($path);
        return $real === false || $real === '' ? self::slashes($path) : $real;
    }

    /**
     * rename(), also over a file that is there. Windows refuses that while another program (an editor, a virus scanner,
     * another request) has either file open, mostly for some milliseconds: there it is tried for a while.
     */
    public static function move(string $from, string $to, int $tries = PHP_OS_FAMILY === 'Windows' ? 20 : 1): bool
    {
        while (!@rename($from, $to)) {
            if (--$tries < 1 || !is_file($from) || is_dir($to)) {
                return false;
            }
            usleep(10_000);
        }
        return true;
    }

    /**
     * Whether $path starts at the root of the file system: /app, C:\app and C:/app (a drive's name counts on every
     * system, as lyn.json is shared by them), and on Windows \\server\share.
     */
    public static function isAbsolute(string $path, string $separator = DIRECTORY_SEPARATOR): bool
    {
        return preg_match('~^(?:/|[A-Za-z]:[\\\\/])~', $path) === 1 || ($separator === '\\' && str_starts_with($path, '\\\\'));
    }
}

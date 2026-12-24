<?php

declare(strict_types=1);

namespace Lyn\Runtime;

/**
 * Where a program is, without a shell: `command -v` and `which` don't exist on Windows.
 *
 * @internal
 */
final class Program
{
    /**
     * The path of the program $name (node, go) in the PATH, or null.
     *
     * @param string|null $path the folders to look in, instead of the PATH
     */
    public static function find(string $name, ?string $path = null, string $os = PHP_OS_FAMILY): ?string
    {
        $windows = $os === 'Windows';
        foreach (explode($windows ? ';' : ':', $path ?? (string) getenv('PATH')) as $folder) {
            $folder = $windows ? trim($folder, '" ') : $folder; // (Windows allows quotes around a folder there)
            $file = rtrim($folder, $windows ? '/\\' : '/') . DIRECTORY_SEPARATOR . $name . ($windows ? '.exe' : '');
            // (on Windows the name says that it is a program)
            if ($folder !== '' && is_file($file) && ($windows || is_executable($file))) {
                return $file;
            }
        }
        return null;
    }

    /**
     * The php command line program: the one that runs this, unless that is PHP-FPM, Apache or phpdbg.
     *
     * @param array{sapi?: string, binary?: string, bindir?: string, extensions?: string, os?: string} $of this PHP's own, for tests
     */
    public static function php(array $of = []): string
    {
        $of += ['sapi' => PHP_SAPI, 'binary' => PHP_BINARY, 'bindir' => PHP_BINDIR, 'extensions' => (string) ini_get('extension_dir'), 'os' => PHP_OS_FAMILY];
        if (in_array($of['sapi'], ['cli', 'cli-server'], true)) {
            return $of['binary'];
        }
        if ($of['os'] !== 'Windows') {
            return $of['bindir'] . '/php';
        }
        // PHP_BINDIR is C:\php there, wherever PHP is: it is next to php-cgi.exe, and above its ext folder (XAMPP, Laragon)
        foreach ([dirname($of['binary']), dirname($of['extensions']), $of['bindir']] as $folder) {
            if (is_file($folder . '/php.exe')) {
                return $folder . '/php.exe';
            }
        }
        return self::find('php', os: $of['os']) ?? $of['bindir'] . '/php.exe';
    }
}

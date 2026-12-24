<?php

declare(strict_types=1);

namespace Lyn\Storage;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Local filesystem storage disk with path-traversal protection, atomic writes, and HMAC signed URLs.
 */
final class LocalDisk implements DiskInterface
{
    private readonly string $root;
    private readonly string $baseUrl;

    public function __construct(
        string $root,
        string $baseUrl = '/storage',
        private readonly ?string $signingKey = null,
    ) {
        $this->root = rtrim($root, '/\\');
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function root(): string
    {
        return $this->root;
    }

    public function put(string $path, string $contents, array $metadata = []): bool
    {
        $full = $this->resolve($path);
        $dir = dirname($full);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create storage directory '{$dir}'");
        }
        $tmp = $full . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $contents, LOCK_EX) === false) {
            @unlink($tmp);
            return false;
        }
        if (!\Lyn\Runtime\Path::move($tmp, $full)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    public function get(string $path): ?string
    {
        $full = $this->resolve($path);
        if (!is_file($full)) {
            return null;
        }
        $data = @file_get_contents($full);
        return is_string($data) ? $data : null;
    }

    public function exists(string $path): bool
    {
        return is_file($this->resolve($path));
    }

    public function size(string $path): ?int
    {
        $full = $this->resolve($path);
        if (!is_file($full)) {
            return null;
        }
        $size = @filesize($full);
        return is_int($size) ? $size : null;
    }

    public function delete(string $path): bool
    {
        $full = $this->resolve($path);
        return !is_file($full) || @unlink($full);
    }

    public function list(string $prefix = ''): array
    {
        $cleanPrefix = self::sanitize($prefix, allowEmpty: true);
        $baseDir = $cleanPrefix === '' ? $this->root : $this->root . '/' . $cleanPrefix;
        if (!is_dir($baseDir)) {
            return [];
        }
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseDir, RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::UNIX_PATHS));
        $rootPrefix = $this->root . '/';
        foreach ($it as $file) {
            if ($file->isFile()) {
                $abs = $file->getPathname();
                $rel = str_starts_with($abs, $rootPrefix) ? substr($abs, strlen($rootPrefix)) : $abs;
                $out[] = str_replace('\\', '/', $rel);
            }
        }
        sort($out);
        return $out;
    }

    public function url(string $path): string
    {
        $clean = self::sanitize($path);
        $encoded = implode('/', array_map('rawurlencode', explode('/', $clean)));
        return $this->baseUrl . '/' . $encoded;
    }

    public function temporaryUrl(string $path, int $ttlSeconds = 900, string $method = 'GET'): string
    {
        $clean = self::sanitize($path);
        $key = $this->signingKey();
        if ($key === '') {
            throw new RuntimeException('LocalDisk::temporaryUrl() requires a signingKey or APP_KEY');
        }
        $exp = time() + max(1, $ttlSeconds);
        $verb = strtoupper($method);
        $sig = hash_hmac('sha256', "{$verb}:{$clean}:{$exp}", $key);
        return $this->url($clean) . '?expires=' . $exp . '&method=' . rawurlencode($verb) . '&signature=' . $sig;
    }

    /** Verifies a signature produced by `temporaryUrl()`. */
    public function verifyTemporaryUrl(string $path, int $expires, string $signature, string $method = 'GET', ?int $now = null): bool
    {
        if ($expires < ($now ?? time())) {
            return false;
        }
        $key = $this->signingKey();
        if ($key === '') {
            return false;
        }
        $clean = self::sanitize($path);
        $expected = hash_hmac('sha256', strtoupper($method) . ":{$clean}:{$expires}", $key);
        return hash_equals($expected, $signature);
    }

    /** The key temporary URLs are signed with: the one given, else APP_KEY (from .env too), checked in production. */
    private function signingKey(): string
    {
        $key = $this->signingKey ?? (string) \Lyn\Config\Env::get('APP_KEY', '');
        return $key === '' ? '' : \Lyn\Config\Env::checkSecret($key, 'The storage signing key (APP_KEY)');
    }

    /**
     * The file's place under the root. A symbolic link inside the root that leads outside it is refused, as `..`
     * is: the nearest part of the path that exists must resolve to a place under the root.
     */
    private function resolve(string $path): string
    {
        $full = $this->root . '/' . self::sanitize($path);
        $root = realpath($this->root);
        if ($root === false) {
            return $full; // nothing stored yet, so no link to follow
        }
        $probe = $full;
        while (!file_exists($probe) && !is_link($probe) && $probe !== $this->root && $probe !== dirname($probe)) {
            $probe = dirname($probe);
        }
        $real = realpath($probe);
        if ($real === false || ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR))) {
            throw new InvalidArgumentException("Storage path leads outside the disk's root: '{$path}'");
        }
        return $full;
    }

    private static function sanitize(string $path, bool $allowEmpty = false): string
    {
        $norm = str_replace('\\', '/', trim($path));
        if (str_contains($norm, "\0")) {
            throw new InvalidArgumentException('Storage path contains null byte');
        }
        $parts = array_values(array_filter(explode('/', $norm), static fn (string $s): bool => $s !== '' && $s !== '.'));
        foreach ($parts as $seg) {
            if ($seg === '..') {
                throw new InvalidArgumentException("Invalid storage path traversal: '{$path}'");
            }
        }
        if ($parts === [] && !$allowEmpty) {
            throw new InvalidArgumentException('Storage path cannot be empty');
        }
        return implode('/', $parts);
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Auth;

use RuntimeException;

/**
 * The default TokenRevocations: one small file per entry in a folder every PHP worker of this host shares,
 * dated (mtime) with when it can be forgotten. Expired entries are ignored when read, and now and then removed. An
 * entry that is there and can't be read counts: the token, or all of that user, is refused until the file can be read
 * again, is written anew or is deleted.
 */
final class FileTokenRevocations implements TokenRevocations
{
    private readonly string $dir;

    /** @param string|null $dir default: a folder of this user's in the system temp directory */
    public function __construct(?string $dir = null)
    {
        $this->dir = rtrim($dir ?? \Lyn\Runtime\PrivateDir::temp('token-revocations'), '/\\');
    }

    public function put(string $key, int $value, int $until): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
        if (random_int(1, 100) === 1) {
            $this->prune();
        }
        $path = $this->path($key);
        // Written whole and then renamed, so a reader never sees half a value
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, (string) $value) === false) {
            throw new RuntimeException("Auth: can't write token revocations to {$this->dir}");
        }
        @touch($tmp, $until);
        if (!\Lyn\Runtime\Path::move($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("Auth: can't write token revocations to {$this->dir}");
        }
    }

    public function get(string $key): ?int
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        $until = @filemtime($path);
        if ($until === false) {
            // (nor can anyone say what is in a folder that this user may not enter. On Windows no folder is_executable())
            return PHP_OS_FAMILY !== 'Windows' && is_dir($this->dir) && !is_executable($this->dir) ? $this->unreadable($this->dir) : null;
        }
        if ($until < time()) {
            @unlink($path);
            return null;
        }
        $raw = @file_get_contents($path);
        return $raw === false || !is_numeric($raw) ? $this->unreadable($path) : (int) $raw;
    }

    /** Later than any token was made. */
    private function unreadable(string $path): int
    {
        error_log("[lyn] Tokens are refused, because {$path} says which were revoked and can't be read");
        return PHP_INT_MAX;
    }

    /** Removes expired entries, and returns how many. */
    public function prune(): int
    {
        $removed = 0;
        $now = time();
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            clearstatcache(true, $file);
            $until = @filemtime($file);
            if ($until !== false && $until < $now && @unlink($file)) {
                $removed++;
            }
        }
        return $removed;
    }

    private function path(string $key): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . hash('sha256', $key);
    }
}

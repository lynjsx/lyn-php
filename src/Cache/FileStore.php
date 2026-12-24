<?php

declare(strict_types=1);

namespace Lyn\Cache;

use Closure;
use Lyn\Runtime\PrivateDir;
use RuntimeException;

/**
 * Keeps values as files in one folder: the default. The processes of one machine share them.
 *
 * The folder is readable only by the account PHP runs as, and a folder another account could write to is refused.
 * Files are named after a hash of the key, so a key can't name a place outside the folder, and are replaced by
 * renaming: a reader sees the old value or the new one, never half of one. Nothing in them is ever run or unserialized.
 */
final class FileStore implements Store, Listing
{
    private readonly string $dir;
    private bool $ready = false;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @param ?Closure(): int $clock the time now, in seconds (for tests) */
    public function __construct(string $dir, ?Closure $clock = null)
    {
        $this->dir = rtrim($dir, '/\\');
        $this->clock = $clock ?? time(...);
    }

    public function get(string $key): ?string
    {
        $item = $this->read($this->path($key));
        return $item !== null && $item['key'] === $key && !$this->isOver($item) ? $item['value'] : null;
    }

    public function put(string $key, string $value, ?int $seconds): void
    {
        $this->locked($key, function () use ($key, $value, $seconds): void {
            $this->write($key, $value, $seconds === null ? null : ($this->clock)() + $seconds);
        });
        if (random_int(1, 100) === 1) {
            $this->prune(dirname($this->path($key)));
        }
    }

    public function forget(string $key): void
    {
        $this->locked($key, function () use ($key): void {
            $file = $this->path($key);
            if (!@unlink($file) && is_file($file)) {
                throw new RuntimeException("Can't delete the cache file {$file}");
            }
        });
    }

    public function flush(): void
    {
        foreach ($this->files($this->dir) as $file) {
            @unlink($file);
        }
    }

    public function increment(string $key, int $by, ?int $seconds): int
    {
        return $this->locked($key, function () use ($key, $by, $seconds): int {
            $item = $this->read($this->path($key));
            if ($item === null || $item['key'] !== $key || $this->isOver($item)) {
                $this->write($key, (string) $by, $seconds === null ? null : ($this->clock)() + $seconds);
                return $by;
            }
            $new = Number::add($item['value'], $by, $key);
            $this->write($key, (string) $new, $item['expiresAt']);
            return $new;
        });
    }

    public function entries(int $limit): array
    {
        $out = [];
        foreach ($this->files($this->dir) as $file) {
            $item = $this->read($file);
            if ($item !== null && !$this->isOver($item)) {
                $out[] = ['key' => $item['key'], 'bytes' => strlen($item['value']), 'expiresAt' => $item['expiresAt']];
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Deletes the files whose time is over, and gives how many. One put in a hundred does it for a part of the
     * folder; a nightly task can do all of it.
     */
    public function prune(?string $dir = null): int
    {
        $n = 0;
        foreach ($this->files($dir ?? $this->dir) as $file) {
            $item = $this->read($file);
            if ($item === null || !$this->isOver($item)) {
                continue;
            }
            $this->locked($item['key'], function () use ($file, &$n): void {
                $now = $this->read($file); // it may have been put again since
                if ($now !== null && $this->isOver($now) && @unlink($file)) {
                    $n++;
                }
            });
        }
        return $n;
    }

    /** @param array{key: string, value: string, expiresAt: ?int} $item */
    private function isOver(array $item): bool
    {
        return $item['expiresAt'] !== null && $item['expiresAt'] <= ($this->clock)();
    }

    private function path(string $key): string
    {
        $hash = hash('sha256', $key);
        return $this->dir . '/' . substr($hash, 0, 2) . '/' . $hash;
    }

    /** @return array{key: string, value: string, expiresAt: ?int}|null */
    private function read(string $file): ?array
    {
        $this->ensureDir();
        // Until it is replaced, an open file keeps its content: a rename meanwhile doesn't mix two values
        $text = @file_get_contents($file);
        if ($text === false) {
            return null;
        }
        // "<time it ends, or -> <length of the key>\n<key><value>"
        $parts = explode("\n", $text, 2);
        if (count($parts) !== 2 || preg_match('/^(\d{1,18}|-) (\d{1,9})$/', $parts[0], $m) !== 1 || strlen($parts[1]) < (int) $m[2]) {
            return null;
        }
        return [
            'key' => substr($parts[1], 0, (int) $m[2]),
            'value' => substr($parts[1], (int) $m[2]),
            'expiresAt' => $m[1] === '-' ? null : (int) $m[1],
        ];
    }

    private function write(string $key, string $value, ?int $expiresAt): void
    {
        $file = $this->path($key);
        $sub = dirname($file);
        if (!is_dir($sub) && !@mkdir($sub, 0700) && !is_dir($sub)) {
            throw new RuntimeException("Can't make the cache folder {$sub}");
        }
        $text = ($expiresAt ?? '-') . ' ' . strlen($key) . "\n" . $key . $value;
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $old = umask(0077);
        try {
            $written = @file_put_contents($tmp, $text);
        } finally {
            umask($old);
        }
        if ($written !== strlen($text) || !\Lyn\Runtime\Path::move($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException("Can't write the cache file {$file}");
        }
    }

    /**
     * Runs $fn while no other process changes the same part of the folder.
     *
     * @template T
     * @param Closure(): T $fn
     * @return T
     */
    private function locked(string $key, Closure $fn): mixed
    {
        $this->ensureDir();
        $lock = @fopen($this->dir . '/' . substr(hash('sha256', $key), 0, 2) . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException("Can't lock the cache folder {$this->dir}");
        }
        try {
            return $fn();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function ensureDir(): void
    {
        if ($this->ready && is_dir($this->dir)) {
            return;
        }
        $parent = dirname($this->dir);
        if (!is_dir($parent)) {
            @mkdir($parent, 0775, true);
        }
        PrivateDir::ensure($this->dir);
        $this->ready = true;
    }

    /**
     * The files this class made in $dir, so that flush() and prune() leave any other file alone.
     *
     * @return iterable<string>
     */
    private function files(string $dir): iterable
    {
        $this->ensureDir();
        $subs = $dir === $this->dir ? array_map(static fn (int $n): string => sprintf('%s/%02x', $dir, $n), range(0, 255)) : [$dir];
        foreach ($subs as $sub) {
            foreach (is_dir($sub) ? (@scandir($sub) ?: []) : [] as $name) {
                if (preg_match('/^[0-9a-f]{64}$/D', $name) === 1) {
                    yield $sub . '/' . $name;
                } elseif (preg_match('/^[0-9a-f]{64}\.[0-9a-f]{12}\.tmp$/D', $name) === 1 && (int) @filemtime("{$sub}/{$name}") < time() - 3600) {
                    @unlink("{$sub}/{$name}"); // left by a process that died while it wrote
                }
            }
        }
    }
}

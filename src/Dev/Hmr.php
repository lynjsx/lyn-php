<?php

declare(strict_types=1);

namespace Lyn\Dev;

use FilesystemIterator;
use Lyn\Compiler\SourceFile;
use Lyn\Http\Response;
use Lyn\Project;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Hot reloading for development. The browser asks GET /_lyn/hmr for a fingerprint of the sources about twice
 * a second; when the .lyn fingerprint changes it fetches the page again and swaps it in, keeping each
 * island's state, the page's context values and the scroll position. When only stylesheets change, it reloads
 * them alone. Polling (rather than a socket) works with PHP's single-threaded built-in server.
 *
 * The lyn-hmr binary (see HmrBinary) pushes instead: in front of the server, it answers the same URL with an
 * event stream, from the files watchList() names.
 *
 * Never enable it in production: the fingerprint costs a directory scan per request.
 */
final class Hmr
{
    public const PATH = '/_lyn/hmr';

    /** Directories with many files that never hold sources or the stylesheets worth watching. */
    private const SKIP_DIRS = ['node_modules', 'vendor', '.git', 'storage'];

    private const MAX_FILES = 5000;

    /**
     * @param Project|string $source the project, or a single .lyn file
     * @param string|null $publicDir where the stylesheets the pages link to live
     * @param list<string> $templateDirs other templates whose changes reload the page (Blade views)
     */
    public function __construct(
        private readonly Project|string $source,
        private readonly ?string $publicDir = null,
        private readonly array $templateDirs = [],
    ) {
    }

    /**
     * Content hashes of the files seen, by path: [mtime, size, hash]. File times have whole seconds here,
     * so two saves within a second that keep a file's size would look the same; a file saved in the last
     * RECENT seconds is hashed again, and the hashes are kept between requests in a file in the temp folder.
     *
     * @var array<string, array{0: int, 1: int, 2: string}>
     */
    private array $hashes = [];

    private bool $hashesChanged = false;

    private const RECENT = 2;

    /** @return array{code: string, css: string} */
    public function fingerprint(): array
    {
        $cacheFile = $this->hashCacheFile();
        $cached = $cacheFile !== null && is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
        $this->hashes = is_array($cached) ? $cached : [];
        $this->hashesChanged = false;
        $code = [];
        if ($this->source instanceof Project) {
            foreach (array_keys($this->source->sources()) as $root) {
                is_dir($root) ? $this->scan($root, SourceFile::EXTENSIONS, $code) : $this->stat($root, $code);
            }
        } else {
            $this->stat($this->source, $code);
        }
        foreach ($this->templateDirs as $dir) {
            if (is_dir($dir)) {
                $this->scan($dir, ['php'], $code);
            }
        }
        foreach (\Lyn\Runtime\BrowserRuntime::files() as $file) {
            $this->stat($file, $code);
        }

        $css = [];
        if ($this->publicDir !== null && is_dir($this->publicDir)) {
            $this->scan($this->publicDir, ['css'], $css);
        }

        if ($this->hashesChanged && $cacheFile !== null) {
            $this->saveHashes($cacheFile);
        }

        return ['code' => self::hash($code), 'css' => self::hash($css)];
    }

    /**
     * What the fingerprint covers, for the lyn-hmr binary to watch: source directories (or the single file)
     * and the runtime, template directories, and the stylesheet directory.
     *
     * @return array{code: list<string>, views: list<string>, css: list<string>}
     */
    public function watchList(): array
    {
        $code = $this->source instanceof Project ? array_keys($this->source->sources()) : [$this->source];
        foreach (\Lyn\Runtime\BrowserRuntime::files() as $file) {
            $code[] = $file;
        }
        return [
            'code' => array_values(array_map('strval', $code)),
            'views' => array_values(array_filter($this->templateDirs, 'is_dir')),
            'css' => $this->publicDir !== null && is_dir($this->publicDir) ? [$this->publicDir] : [],
        ];
    }

    /**
     * The fingerprint as JSON, for pages that poll. An EventSource reaching PHP (Accept: text/event-stream) means
     * no lyn-hmr binary is in front of this server: it gets a stream with one "poll" event, which tells the page to
     * poll instead (with JSON, the browser would log an error about the response's MIME type on every page).
     *
     * @param ?string $accept the request's Accept header (null: PHP's own request)
     */
    public function response(?string $accept = null): Response
    {
        $accept ??= is_string($_SERVER['HTTP_ACCEPT'] ?? null) ? $_SERVER['HTTP_ACCEPT'] : '';
        if (str_contains(strtolower($accept), 'text/event-stream')) {
            return new Response(200, [
                'Content-Type' => 'text/event-stream; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ], "retry: 3600000\nevent: poll\ndata: " . json_encode($this->fingerprint()) . "\n\n");
        }
        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], (string) json_encode($this->fingerprint()));
    }

    /**
     * @param list<string> $extensions
     * @param list<string> $out
     */
    private function scan(string $dir, array $extensions, array &$out): void
    {
        $iterator = new RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
                static fn (\SplFileInfo $f): bool => !$f->isDir() || !in_array($f->getFilename(), self::SKIP_DIRS, true),
            ),
        );
        foreach ($iterator as $file) {
            if (count($out) >= self::MAX_FILES) {
                return;
            }
            /** @var \SplFileInfo $file */
            if ($file->isFile() && in_array(strtolower($file->getExtension()), $extensions, true)) {
                $out[] = $this->entry($file->getPathname(), (int) $file->getMTime(), (int) $file->getSize());
            }
        }
    }

    /** @param list<string> $out */
    private function stat(string $path, array &$out): void
    {
        clearstatcache(true, $path);
        $out[] = is_file($path) ? $this->entry($path, (int) filemtime($path), (int) filesize($path)) : $path . ':missing';
    }

    /** A file's entry: path, time and size, and its content hash (computed again only when it may differ). */
    private function entry(string $path, int $mtime, int $size): string
    {
        $cached = $this->hashes[$path] ?? null;
        if ($cached === null || $cached[0] !== $mtime || $cached[1] !== $size || time() - $mtime <= self::RECENT) {
            $hash = (string) @hash_file('xxh3', $path);
            if ($cached === null || $cached !== [$mtime, $size, $hash]) {
                $this->hashes[$path] = [$mtime, $size, $hash];
                $this->hashesChanged = true;
            }
        } else {
            $hash = $cached[2];
        }
        return "{$path}:{$mtime}:{$size}:{$hash}";
    }

    private function hashCacheFile(): ?string
    {
        $roots = $this->source instanceof Project ? array_keys($this->source->sources()) : [$this->source];
        $key = hash('xxh3', implode("\n", [...$roots, ...$this->templateDirs, (string) $this->publicDir]));
        try {
            return \Lyn\Runtime\PrivateDir::temp('hmr') . DIRECTORY_SEPARATOR . "{$key}.json";
        } catch (\RuntimeException) {
            return null; // without the cache every file is hashed again, which is only slower
        }
    }

    private function saveHashes(string $file): void
    {
        // Files no longer there: drop them, so the cache doesn't grow without end
        $this->hashes = array_filter($this->hashes, static fn (string $path): bool => is_file($path), ARRAY_FILTER_USE_KEY);
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($this->hashes)) !== false && !\Lyn\Runtime\Path::move($tmp, $file)) {
            @unlink($tmp);
        }
    }

    /** @param list<string> $entries */
    private static function hash(array $entries): string
    {
        sort($entries);
        return substr(hash('xxh128', implode("\n", $entries)), 0, 16);
    }
}

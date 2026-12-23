<?php

declare(strict_types=1);

namespace Lyn\Ui;

use Closure;
use Lyn\Compiler\SourceFile;
use Lyn\Project;
use RuntimeException;

/**
 * Online Component Explorer for GitHub-hosted Lyn UI libraries (default: `lynjsx/php-components`).
 *
 * Standard per-component folder convention:
 *
 *     components/<Name>/
 *       component/<Name>.lyn    # installable component source
 *       demo/Demo.lyn           # interactive usage example
 *       docs/README.md          # props, usage & guidelines
 *       faq/FAQ.md              # frequently asked questions
 *
 * Discovery order:
 *  1. `registry.json` at the repo root (supports `file`, `demo`, `docs`, `faq` paths)
 *  2. Automatic fallback to GitHub git-tree API grouping `components/<Name>/{component,demo,docs,faq}/`
 *
 * Security: strictly validates owner/repo, branch, and relative file paths (no traversal, HTTPS GitHub only),
 * rewrites the PHP namespace to match the target project, and compiles before writing.
 *
 * Pinning: a branch moves, so what was listed or reviewed may not be what gets installed. Every call resolves
 * the branch to a commit SHA first (GitHub's commits API; a SHA passed as the branch is used as it is) and
 * fetches files by that SHA, so all the files of one listing, preview or install come from the same commit.
 * Installs are recorded in lyn-ui.lock.json at the project root: repo, branch, commit and the sha256 of the
 * fetched source and of the installed file. Installing again at a recorded commit must give the same bytes.
 */
final class RemoteRegistry
{
    public const DEFAULT_REPO = 'lynjsx/php-components';
    public const DEFAULT_BRANCH = 'main';
    private const OLD_REPO = 'lyn-framework/components';
    /** The most bytes read of one file or listing: a component is a few KB */
    private const MAX_BYTES = 5_242_880;
    private const CACHE_TTL = 300; // 5 minutes
    public const LOCK_FILE = 'lyn-ui.lock.json';
    /** How long a branch's resolved commit is reused: one Studio action (a demo fetches two files) sees one commit */
    private const COMMIT_TTL = 60;

    /** @var array<string, array{0: string, 1: int}> "repo@branch" => [commit SHA, resolved at] */
    private static array $commits = [];

    /**
     * Optional injectable HTTP GET fetcher for tests:
     * fn(string $url): array{status: int, body: string}
     */
    private static ?Closure $fetcher = null;

    /**
     * Lists components available in a GitHub repository, including linked demo, docs, and faq files.
     *
     * `commit` is the SHA the branch pointed at: every file listed (and imageUrl) is read at that commit, and
     * passing it as $branch to preview() or install() gets exactly those files.
     *
     * @return array{
     *     repo: string,
     *     branch: string,
     *     commit: ?string,
     *     source: string,
     *     empty: bool,
     *     cached: bool,
     *     items: list<array{
     *         name: string,
     *         version: string,
     *         description: string,
     *         category: string,
     *         author: string,
     *         tags: list<string>,
     *         file: string,
     *         demo: ?string,
     *         docs: ?string,
     *         faq: ?string,
     *         kind: string
     *     }>
     * }
     */
    public static function list(
        string $repo = self::DEFAULT_REPO,
        string $branch = self::DEFAULT_BRANCH,
        ?string $cacheDir = null,
        bool $refresh = false,
    ): array {
        $repo = self::validateRepo($repo);
        $branch = self::validateBranch($branch);

        $cacheFile = $cacheDir !== null
            ? rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . 'remote-ui-' . hash('sha256', "{$repo}@{$branch}") . '.json'
            : null;

        if (!$refresh && $cacheFile !== null && is_file($cacheFile)) {
            $age = time() - (int) @filemtime($cacheFile);
            if ($age >= 0 && $age < self::CACHE_TTL) {
                $decoded = json_decode((string) @file_get_contents($cacheFile), true);
                if (is_array($decoded) && isset($decoded['items'])) {
                    $decoded['cached'] = true;
                    return $decoded;
                }
            }
        }

        $commit = self::resolveCommit($repo, $branch);
        if ($commit === null) {
            // No such branch, or a repository without commits yet
            $result = self::finalizeResult($repo, $branch, 'github', [], null);
            self::writeCache($cacheFile, $result);
            return $result;
        }

        // 1. Try registry.json at repo root
        $regUrl = "https://raw.githubusercontent.com/{$repo}/{$commit}/registry.json";
        $regResp = self::fetch($regUrl);
        if ($regResp['status'] === 200) {
            $data = json_decode($regResp['body'], true);
            if (is_array($data)) {
                $rawItems = isset($data['components']) && is_array($data['components']) ? $data['components'] : (array_is_list($data) ? $data : []);
                $items = [];
                foreach ($rawItems as $entry) {
                    if (!is_array($entry) || empty($entry['file']) || !is_string($entry['file'])) {
                        continue;
                    }
                    $file = ltrim($entry['file'], '/');
                    if (!self::isAllowedComponentFile($file)) {
                        continue;
                    }
                    $demo = isset($entry['demo']) && is_string($entry['demo']) && self::isAllowedAssetFile(ltrim($entry['demo'], '/'))
                        ? ltrim($entry['demo'], '/') : null;
                    $docs = isset($entry['docs']) && is_string($entry['docs']) && self::isAllowedAssetFile(ltrim($entry['docs'], '/'))
                        ? ltrim($entry['docs'], '/') : null;
                    $faq = isset($entry['faq']) && is_string($entry['faq']) && self::isAllowedAssetFile(ltrim($entry['faq'], '/'))
                        ? ltrim($entry['faq'], '/') : null;
                    $image = isset($entry['image']) && is_string($entry['image']) && self::isAllowedImageFile(ltrim($entry['image'], '/'))
                        ? ltrim($entry['image'], '/') : null;
                    $contrib = is_array($entry['contributor'] ?? null) ? $entry['contributor'] : [];
                    $author = self::text($contrib['name'] ?? $entry['author'] ?? null, explode('/', $repo)[0]);
                    $website = self::sanitizeHttpUrl(self::text($contrib['website'] ?? $entry['website'] ?? null));
                    $contributedAt = self::text($contrib['date'] ?? $entry['contributedAt'] ?? $entry['date'] ?? null);

                    $items[] = [
                        'name' => self::text($entry['name'] ?? null, str_ends_with($file, '.lyn-ui.json') ? basename($file, '.lyn-ui.json') : SourceFile::name($file)),
                        'version' => self::text($entry['version'] ?? null, '1.0.0'),
                        'description' => self::text($entry['description'] ?? null),
                        'category' => self::text($entry['category'] ?? null, 'General'),
                        'author' => $author,
                        'website' => $website,
                        'contributedAt' => $contributedAt,
                        'tags' => array_values(array_filter(array_map(self::text(...), is_array($entry['tags'] ?? null) ? $entry['tags'] : []), static fn (string $tag): bool => $tag !== '')),
                        'file' => $file,
                        'demo' => $demo,
                        'docs' => $docs,
                        'faq' => $faq,
                        'image' => $image,
                        'imageUrl' => $image !== null ? self::rawUrl($repo, $commit, $image) : null,
                        'kind' => str_ends_with($file, '.lyn-ui.json') ? 'bundle' : 'lyn',
                    ];
                }
                $result = self::finalizeResult($repo, $branch, 'registry.json', $items, $commit);
                self::writeCache($cacheFile, $result);
                return $result;
            }
        }

        // 2. Fallback: GitHub Git Tree API — groups `components/<Name>/{component,demo,docs,faq}/...`
        $treeUrl = "https://api.github.com/repos/{$repo}/git/trees/{$commit}?recursive=1";
        $treeResp = self::fetch($treeUrl);
        if ($treeResp['status'] === 404 || $treeResp['status'] === 409) {
            $result = self::finalizeResult($repo, $branch, 'github', [], $commit);
            self::writeCache($cacheFile, $result);
            return $result;
        }
        if ($treeResp['status'] !== 200) {
            throw new RuntimeException("Could not query GitHub repository {$repo} (HTTP {$treeResp['status']})");
        }

        $treeData = json_decode($treeResp['body'], true);
        $blobs = [];
        foreach (is_array($treeData) && is_array($treeData['tree'] ?? null) ? $treeData['tree'] : [] as $node) {
            if (is_array($node) && ($node['type'] ?? '') === 'blob' && is_string($node['path'] ?? null)) {
                $blobs[] = $node['path'];
            }
        }

        // Group structured component directories:
        //   components/<Category>/<Name>/{component,demo,docs,faq}/...
        //   components/<Name>/{component,demo,docs,faq}/...
        $grouped = [];
        $standalone = [];
        foreach ($blobs as $path) {
            if (preg_match('#^components/([A-Za-z0-9_-]+)/([A-Za-z0-9_-]+)/(component|demo|docs|faq|preview)/(.+)$#', $path, $m) === 1) {
                $category = ucwords(str_replace(['-', '_'], ' ', $m[1]));
                $compName = $m[2];
                $section = $m[3];
                $key = "{$category}/{$compName}";
                $grouped[$key] ??= ['name' => $compName, 'category' => $category, 'file' => null, 'demo' => null, 'docs' => null, 'faq' => null, 'image' => null];
                if ($section === 'component' && self::isAllowedComponentFile($path) && $grouped[$key]['file'] === null) {
                    $grouped[$key]['file'] = $path;
                } elseif ($section === 'demo' && self::isAllowedAssetFile($path) && $grouped[$key]['demo'] === null) {
                    $grouped[$key]['demo'] = $path;
                } elseif ($section === 'docs' && self::isAllowedAssetFile($path) && $grouped[$key]['docs'] === null) {
                    $grouped[$key]['docs'] = $path;
                } elseif ($section === 'faq' && self::isAllowedAssetFile($path) && $grouped[$key]['faq'] === null) {
                    $grouped[$key]['faq'] = $path;
                } elseif ($section === 'preview' && self::isAllowedImageFile($path) && $grouped[$key]['image'] === null) {
                    $grouped[$key]['image'] = $path;
                }
                continue;
            }
            if (preg_match('#^(?:components/)?([A-Za-z0-9_-]+)/(component|demo|docs|faq|preview)/(.+)$#', $path, $m) === 1) {
                $compName = $m[1];
                $section = $m[2];
                $grouped[$compName] ??= ['name' => $compName, 'category' => 'Components', 'file' => null, 'demo' => null, 'docs' => null, 'faq' => null, 'image' => null];
                if ($section === 'component' && self::isAllowedComponentFile($path) && $grouped[$compName]['file'] === null) {
                    $grouped[$compName]['file'] = $path;
                } elseif ($section === 'demo' && self::isAllowedAssetFile($path) && $grouped[$compName]['demo'] === null) {
                    $grouped[$compName]['demo'] = $path;
                } elseif ($section === 'docs' && self::isAllowedAssetFile($path) && $grouped[$compName]['docs'] === null) {
                    $grouped[$compName]['docs'] = $path;
                } elseif ($section === 'faq' && self::isAllowedAssetFile($path) && $grouped[$compName]['faq'] === null) {
                    $grouped[$compName]['faq'] = $path;
                } elseif ($section === 'preview' && self::isAllowedImageFile($path) && $grouped[$compName]['image'] === null) {
                    $grouped[$compName]['image'] = $path;
                }
                continue;
            }
            if (self::isAllowedComponentFile($path)) {
                $standalone[] = $path;
            }
        }

        $items = [];
        foreach ($grouped as $g) {
            if ($g['file'] === null) {
                continue;
            }
            $isBundle = str_ends_with($g['file'], '.lyn-ui.json');
            $tags = [strtolower($g['category']), $isBundle ? 'bundle' : 'lyn'];
            if ($g['demo'] !== null) {
                $tags[] = 'demo';
            }
            if ($g['docs'] !== null) {
                $tags[] = 'docs';
            }
            if ($g['faq'] !== null) {
                $tags[] = 'faq';
            }
            $owner = explode('/', $repo)[0];
            $items[] = [
                'name' => $g['name'],
                'version' => '1.0.0',
                'description' => "Component package from {$repo}",
                'category' => $g['category'],
                'author' => $owner,
                'website' => "https://github.com/{$owner}",
                'contributedAt' => '',
                'tags' => array_values(array_unique($tags)),
                'file' => $g['file'],
                'demo' => $g['demo'],
                'docs' => $g['docs'],
                'faq' => $g['faq'],
                'image' => $g['image'],
                'imageUrl' => $g['image'] !== null ? self::rawUrl($repo, $commit, $g['image']) : null,
                'kind' => $isBundle ? 'bundle' : 'lyn',
            ];
        }

        foreach ($standalone as $file) {
            $isBundle = str_ends_with($file, '.lyn-ui.json');
            $baseName = $isBundle ? basename($file, '.lyn-ui.json') : SourceFile::name($file);
            $dir = dirname($file);
            $category = ($dir === '.' || $dir === '') ? 'General' : ucfirst(basename($dir));
            $items[] = [
                'name' => $baseName,
                'version' => '1.0.0',
                'description' => "Component from {$repo} ({$file})",
                'category' => $category,
                'author' => explode('/', $repo)[0],
                'website' => 'https://github.com/' . explode('/', $repo)[0],
                'contributedAt' => '',
                'tags' => [strtolower($category), $isBundle ? 'bundle' : 'lyn'],
                'file' => $file,
                'demo' => null,
                'docs' => null,
                'faq' => null,
                'image' => null,
                'imageUrl' => null,
                'kind' => $isBundle ? 'bundle' : 'lyn',
            ];
        }

        $result = self::finalizeResult($repo, $branch, 'github-tree', $items, $commit);
        self::writeCache($cacheFile, $result);
        return $result;
    }

    /** What a registry says as text; anything that isn't text or a number is as if it weren't there. */
    private static function text(mixed $value, string $default = ''): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : $default;
    }

    /**
     * Computes sorted unique categories and tags across all discovered items.
     *
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function finalizeResult(string $repo, string $branch, string $source, array $items, ?string $commit): array
    {
        $categories = [];
        $tags = [];
        foreach ($items as $it) {
            $cat = (string) ($it['category'] ?? 'General');
            if ($cat !== '') {
                $categories[$cat] = true;
            }
            foreach (($it['tags'] ?? []) as $t) {
                $t = strtolower(trim((string) $t));
                if ($t !== '') {
                    $tags[$t] = true;
                }
            }
        }
        $catList = array_map(strval(...), array_keys($categories)); // (PHP makes a number of the key "2026")
        sort($catList);
        $tagList = array_map(strval(...), array_keys($tags));
        sort($tagList);

        return [
            'repo' => $repo,
            'branch' => $branch,
            'commit' => $commit,
            'source' => $source,
            'empty' => $items === [],
            'cached' => false,
            'categories' => $catList,
            'tags' => $tagList,
            'items' => $items,
        ];
    }

    /**
     * Fetches the raw source of a remote component, demo, docs, or faq file for previewing. $branch may be a
     * branch or a commit SHA; `commit` says which commit the file was read at, `sha256` is the file's hash.
     *
     * @return array{file: string, kind: string, source: string, bundle: ?array<string, mixed>, repo: string, branch: string, commit: string, url: string, sha256: string}
     */
    public static function preview(string $file, string $repo = self::DEFAULT_REPO, string $branch = self::DEFAULT_BRANCH): array
    {
        $repo = self::validateRepo($repo);
        $branch = self::validateBranch($branch);
        $file = ltrim($file, '/');
        if (!self::isAllowedAssetFile($file)) {
            throw new RuntimeException("Invalid remote component file path: '{$file}'");
        }
        $commit = self::resolveCommit($repo, $branch);
        if ($commit === null) {
            throw new RuntimeException("{$repo} has no branch or commit '{$branch}'");
        }

        $url = self::rawUrl($repo, $commit, $file);
        $resp = self::fetch($url);
        if ($resp['status'] >= 500) {
            // Fallback to GitHub Contents API when raw.githubusercontent.com CDN returns a transient 5xx
            $apiUrl = "https://api.github.com/repos/{$repo}/contents/" . implode('/', array_map('rawurlencode', explode('/', $file))) . '?ref=' . rawurlencode($commit);
            $apiResp = self::fetch($apiUrl);
            if ($apiResp['status'] === 200) {
                $decoded = json_decode($apiResp['body'], true);
                if (is_array($decoded) && isset($decoded['content']) && is_string($decoded['content'])) {
                    $raw = base64_decode($decoded['content'], true);
                    if ($raw !== false) {
                        $resp = ['status' => 200, 'body' => $raw];
                    }
                }
            }
        }
        if ($resp['status'] !== 200) {
            throw new RuntimeException("Could not fetch {$file} from {$repo} (HTTP {$resp['status']})");
        }

        $pinned = ['repo' => $repo, 'branch' => $branch, 'commit' => $commit, 'url' => $url, 'sha256' => hash('sha256', $resp['body'])];
        if (str_ends_with($file, '.lyn-ui.json')) {
            $bundle = json_decode($resp['body'], true);
            $src = is_array($bundle) && is_string($bundle['source'] ?? null) ? $bundle['source'] : $resp['body'];
            return ['file' => $file, 'kind' => 'bundle', 'source' => $src, 'bundle' => is_array($bundle) ? $bundle : null] + $pinned;
        }

        $kind = str_ends_with($file, '.md') ? 'markdown' : 'lyn';
        return ['file' => $file, 'kind' => $kind, 'source' => $resp['body'], 'bundle' => null] + $pinned;
    }

    /**
     * The commit SHA $branch points at in $repo (a SHA is returned as it is, without a request), or null when
     * there is no such branch or the repository has no commits yet.
     */
    public static function resolveCommit(string $repo, string $branch): ?string
    {
        $repo = self::validateRepo($repo);
        $branch = self::validateBranch($branch);
        if (self::isCommitSha($branch)) {
            return strtolower($branch);
        }
        $key = "{$repo}@{$branch}";
        if (isset(self::$commits[$key]) && time() - self::$commits[$key][1] < self::COMMIT_TTL) {
            return self::$commits[$key][0];
        }
        $resp = self::fetch("https://api.github.com/repos/{$repo}/commits/{$branch}");
        // 404: no such repository or branch; 409: an empty repository; 422: no commit for that name
        if (in_array($resp['status'], [404, 409, 422], true)) {
            return null;
        }
        if (in_array($resp['status'], [301, 302, 307, 308], true)) {
            throw new RuntimeException("{$repo} has moved on GitHub: use its current owner/name");
        }
        $sha = $resp['status'] === 200 ? (json_decode($resp['body'], true)['sha'] ?? null) : null;
        if (!is_string($sha) || !self::isCommitSha($sha)) {
            // Not falling back to the branch name: then nothing would say which code was installed
            throw new RuntimeException("Could not resolve {$repo}@{$branch} to a commit (HTTP {$resp['status']})");
        }
        $sha = strtolower($sha);
        self::$commits[$key] = [$sha, time()];
        return $sha;
    }

    /**
     * Downloads, compiles/verifies, rewrites namespace, and installs a remote component into $destDir.
     * Returns the installed file's path; installPinned() also says which commit it came from.
     */
    public static function install(
        string $file,
        string $destDir,
        string $namespace = 'App\\Ui\\Components',
        string $repo = self::DEFAULT_REPO,
        string $branch = self::DEFAULT_BRANCH,
        bool $overwrite = false,
        ?string $lockFile = null,
    ): string {
        return self::installPinned($file, $destDir, $namespace, $repo, $branch, $overwrite, $lockFile)['path'];
    }

    /**
     * install(), returning what was installed: the file, the commit its source was read at, the sha256 of the
     * fetched source and of the installed file, and the lock file that now records them.
     *
     * $lockFile defaults to lyn-ui.lock.json in the project $destDir is in (the folder above it with lyn.json,
     * composer.json or artisan). If the lock file already has this file from the same repo at the same commit,
     * the source fetched now must hash the same: a commit's content never changes, so a difference means the
     * download was tampered with, and nothing is written.
     *
     * $commit installs that commit of $branch (say, the one a listing was read at) without looking up where the
     * branch points now; the lock still records $branch. In $project, the component may use the project's others.
     *
     * @return array{path: string, repo: string, branch: string, commit: string, file: string, sourceSha256: string, sha256: string, lockFile: string}
     */
    public static function installPinned(
        string $file,
        string $destDir,
        string $namespace = 'App\\Ui\\Components',
        string $repo = self::DEFAULT_REPO,
        string $branch = self::DEFAULT_BRANCH,
        bool $overwrite = false,
        ?string $lockFile = null,
        ?string $commit = null,
        ?Project $project = null,
    ): array {
        $file = ltrim($file, '/');
        if (!self::isAllowedComponentFile($file)) {
            throw new RuntimeException("Only .lyn, .lphp or .lyn-ui.json component files can be installed: '{$file}'");
        }
        if ($commit !== null && !self::isCommitSha($commit)) {
            throw new RuntimeException("Not a commit SHA: '{$commit}'");
        }
        $preview = self::preview($file, $repo, $commit ?? $branch);
        if ($commit !== null) {
            $preview['branch'] = self::validateBranch($branch);
        }
        $lockFile ??= self::projectRoot($destDir) . DIRECTORY_SEPARATOR . self::LOCK_FILE;
        $lock = self::readLock($lockFile);
        foreach ($lock['components'] as $entry) {
            if (($entry['repo'] ?? null) === $preview['repo'] && ($entry['file'] ?? null) === $file
                && ($entry['commit'] ?? null) === $preview['commit'] && ($entry['sourceSha256'] ?? null) !== $preview['sha256']) {
                throw new RuntimeException("{$file} from {$preview['repo']}@{$preview['commit']} doesn't match the sha256 in {$lockFile}: the download was changed on the way, nothing was installed");
            }
        }

        if ($preview['kind'] === 'bundle') {
            $rawJson = $preview['bundle'] !== null ? json_encode($preview['bundle'], JSON_THROW_ON_ERROR) : $preview['source'];
            $path = UiKit::install($rawJson, $destDir, $namespace, $overwrite, $project);
        } else {
            $path = self::installLyn($file, $preview['source'], $destDir, $namespace, $overwrite, $project);
        }

        $installed = [
            'repo' => $preview['repo'],
            'branch' => $preview['branch'],
            'commit' => $preview['commit'],
            'file' => $file,
            'url' => $preview['url'],
            'sourceSha256' => $preview['sha256'],
            'sha256' => (string) hash_file('sha256', $path),
            'installedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        self::record($lockFile, self::lockKey($lockFile, $path), $installed, "Installed {$path}, but could not write {$lockFile}");
        return ['path' => $path] + $installed + ['lockFile' => $lockFile];
    }

    /**
     * Adds one entry to the lock file as it is now: another install may have added its own since this one read it.
     *
     * @param array<string, mixed> $entry
     */
    private static function record(string $lockFile, string $key, array $entry, string $problem): void
    {
        $file = @fopen($lockFile, 'c+');
        if ($file === false || !flock($file, LOCK_EX)) {
            throw new RuntimeException($problem);
        }
        try {
            $lock = self::parseLock((string) stream_get_contents($file), $lockFile);
            $lock['components'][$key] = $entry;
            ksort($lock['components']);
            $json = json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            if (!rewind($file) || fwrite($file, $json) !== strlen($json) || !ftruncate($file, strlen($json))) {
                throw new RuntimeException($problem);
            }
        } finally {
            fclose($file); // (and lets go of the lock)
        }
    }

    /**
     * Checks the installed files a lock file records: each still there and with the sha256 recorded when it was
     * installed. Returns the problems, by path (relative to the lock file): 'missing' or 'modified'.
     *
     * @return array<string, string>
     */
    public static function verifyLock(string $lockFile): array
    {
        $base = dirname($lockFile);
        $problems = [];
        foreach (self::readLock($lockFile)['components'] as $rel => $entry) {
            $path = $base . DIRECTORY_SEPARATOR . $rel;
            if (!is_file($path)) {
                $problems[$rel] = 'missing';
            } elseif (hash_file('sha256', $path) !== ($entry['sha256'] ?? null)) {
                $problems[$rel] = 'modified';
            }
        }
        return $problems;
    }

    private static function installLyn(string $file, string $source, string $destDir, string $namespace, bool $overwrite, ?Project $project): string
    {
        $name = ucfirst(preg_replace('/[^A-Za-z0-9_]/', '', SourceFile::name($file)) ?? '');
        if ($name === '' || !ctype_alpha($name[0])) {
            throw new RuntimeException("Invalid component filename: '{$file}'");
        }

        $ns = UiKit::checkNamespace($namespace);
        if (preg_match('/^\s*namespace\s+[^;]+;/m', $source) === 1) {
            $rewritten = (string) preg_replace('/^\s*namespace\s+[^;]+;/m', "namespace {$ns};", $source, 1);
        } else {
            $rewritten = (string) preg_replace('/^<\?php\s*/', "<?php\n\nnamespace {$ns};\n\n", $source, 1);
        }

        // Verify the remote component compiles cleanly before writing to disk
        UiKit::check($rewritten, $name, $destDir, $project);

        $path = SourceFile::target($destDir, $name, $project?->extension() ?? SourceFile::EXTENSIONS[0]);
        UiKit::writeNew($path, $rewritten, $overwrite, 'pass force to overwrite');
        return $path;
    }

    /** @return array{lockfileVersion: int, components: array<string, array<string, mixed>>} */
    private static function readLock(string $lockFile): array
    {
        $file = is_file($lockFile) ? @fopen($lockFile, 'r') : null;
        if ($file === null) {
            return self::parseLock('', $lockFile);
        }
        if ($file === false) {
            throw new RuntimeException("Cannot read {$lockFile}");
        }
        flock($file, LOCK_SH); // not while an install writes it
        $json = (string) stream_get_contents($file);
        fclose($file);
        return self::parseLock($json, $lockFile);
    }

    /** @return array{lockfileVersion: int, components: array<string, array<string, mixed>>} */
    private static function parseLock(string $json, string $lockFile): array
    {
        $lock = trim($json) === '' ? ['components' => []] : json_decode($json, true);
        if (!is_array($lock) || !is_array($lock['components'] ?? null)) {
            // Never overwrite a lock file we can't read: it is the record of what was installed
            throw new RuntimeException("{$lockFile} is not a Lyn UI lock file");
        }
        return ['lockfileVersion' => 1, 'components' => $lock['components']];
    }

    /** The installed file's path relative to the lock file's folder, with / (the lock file is shared across OSes) */
    private static function lockKey(string $lockFile, string $path): string
    {
        $base = rtrim(str_replace('\\', '/', (string) (realpath(dirname($lockFile)) ?: dirname($lockFile))), '/') . '/';
        $full = str_replace('\\', '/', (string) (realpath($path) ?: $path));
        return str_starts_with($full, $base) ? substr($full, strlen($base)) : $full;
    }

    /** The project $dir is in: the nearest folder at or above it with lyn.json, composer.json or artisan, else $dir. */
    private static function projectRoot(string $dir): string
    {
        $start = $dir;
        while (!is_dir($start) && dirname($start) !== $start) {
            $start = dirname($start);
        }
        for ($cur = rtrim($start, '/\\') ?: $start; ; $cur = dirname($cur)) {
            foreach (['lyn.json', 'composer.json', 'artisan'] as $marker) {
                if (is_file($cur . DIRECTORY_SEPARATOR . $marker)) {
                    return $cur;
                }
            }
            if (dirname($cur) === $cur) {
                return rtrim($dir, '/\\');
            }
        }
    }

    private static function isCommitSha(string $ref): bool
    {
        // SHA-1 repositories (40 hex digits) and SHA-256 ones (64)
        return preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/i', $ref) === 1;
    }

    /** @param (callable(string $url): array{status: int, body: string})|null $fetcher */
    public static function setFetcher(?callable $fetcher): void
    {
        self::$fetcher = $fetcher !== null ? Closure::fromCallable($fetcher) : null;
        self::$commits = [];
    }

    public static function reset(): void
    {
        self::$fetcher = null;
        self::$commits = [];
    }

    private static function validateRepo(string $repo): string
    {
        $repo = trim($repo);
        if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) !== 1) {
            throw new RuntimeException("Invalid GitHub repository format '{$repo}' (expected owner/repo)");
        }
        // The library's old address. GitHub redirects it only until someone registers the old organisation name,
        // and whoever does decides what these files say: settings and lock files that still have it get the new one
        return strcasecmp($repo, self::OLD_REPO) === 0 ? self::DEFAULT_REPO : $repo;
    }

    private static function validateBranch(string $branch): string
    {
        $branch = trim($branch);
        if ($branch === '' || str_contains($branch, '..') || preg_match('#^[A-Za-z0-9_./-]+$#', $branch) !== 1) {
            throw new RuntimeException("Invalid branch name: '{$branch}'");
        }
        return $branch;
    }

    private static function isAllowedComponentFile(string $file): bool
    {
        if ($file === '' || str_starts_with($file, '/') || str_contains($file, '..') || str_contains($file, '\\')) {
            return false;
        }
        return SourceFile::is($file) || str_ends_with($file, '.lyn-ui.json');
    }

    private static function isAllowedAssetFile(string $file): bool
    {
        if ($file === '' || str_starts_with($file, '/') || str_contains($file, '..') || str_contains($file, '\\')) {
            return false;
        }
        return SourceFile::is($file) || str_ends_with($file, '.lyn-ui.json') || str_ends_with($file, '.md');
    }

    private static function isAllowedImageFile(string $file): bool
    {
        if ($file === '' || str_starts_with($file, '/') || str_contains($file, '..') || str_contains($file, '\\')) {
            return false;
        }
        return (bool) preg_match('/\.(svg|png|jpe?g|webp)$/i', $file);
    }

    private static function sanitizeHttpUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }
        return $url;
    }

    /**
     * The raw.githubusercontent.com URL of a file. Its name is encoded: a `?` or `#` in one a registry.json lists
     * would otherwise end the path, and another file would be read than the one shown and recorded.
     */
    private static function rawUrl(string $repo, string $ref, string $file): string
    {
        return "https://raw.githubusercontent.com/{$repo}/{$ref}/" . implode('/', array_map('rawurlencode', explode('/', $file)));
    }

    /** @return array{status: int, body: string} */
    private static function fetch(string $url): array
    {
        if (self::$fetcher !== null) {
            return (self::$fetcher)($url);
        }
        $last = ['status' => 503, 'body' => ''];
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            // No redirects: a file and its commit are read from GitHub itself or not at all
            $ctx = \Lyn\Http\Outbound::context('GET', ['User-Agent' => 'lyn-studio', 'Accept' => 'application/vnd.github+json'], '', 8.0);
            $fp = @fopen($url, 'rb', false, $ctx);
            if ($fp === false) {
                if ($attempt < 3) {
                    usleep(150000 * $attempt);
                    continue;
                }
                throw new RuntimeException("Failed to fetch {$url}");
            }
            try {
                $body = (string) stream_get_contents($fp, self::MAX_BYTES + 1);
                $meta = stream_get_meta_data($fp);
            } finally {
                fclose($fp);
            }
            if (strlen($body) > self::MAX_BYTES) {
                throw new RuntimeException("{$url} is larger than " . self::MAX_BYTES . ' bytes');
            }
            $status = 200;
            foreach (($meta['wrapper_data'] ?? []) as $line) {
                if (is_string($line) && preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
            $last = ['status' => $status, 'body' => $body];
            if (!in_array($status, [502, 503, 504], true)) {
                return $last;
            }
            if ($attempt < 3) {
                usleep(150000 * $attempt);
            }
        }
        return $last;
    }

    /** @param array<string, mixed> $result */
    private static function writeCache(?string $cacheFile, array $result): void
    {
        if ($cacheFile === null) {
            return;
        }
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($cacheFile, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}

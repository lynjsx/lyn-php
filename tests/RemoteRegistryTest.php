<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\AppScaffold;
use Lyn\Dev\Profiler;
use Lyn\Dev\Studio;
use Lyn\Http\Request;
use Lyn\Project;
use Lyn\Ui\RemoteRegistry;
use RuntimeException;

final class RemoteRegistryTest
{
    public function run(): void
    {
        RemoteRegistry::reset();

        $badgeSrc = <<<'PHP'
<?php
namespace Remote\Ui;

function StatusBadge(string $label, string $tone = 'ok'): mixed
{
    return <span class={'badge ' . $tone}>{$label}</span>;
}
PHP;

        // 1. Discovery via registry.json, at the commit the branch points at
        $sha = str_repeat('a1', 20);
        $fetchedUrls = [];
        $fetcher = static function (string $url) use ($badgeSrc, $sha, &$fetchedUrls): array {
            $fetchedUrls[] = $url;
            if ($url === 'https://api.github.com/repos/lynjsx/php-components/commits/main') {
                return ['status' => 200, 'body' => json_encode(['sha' => $sha, 'commit' => ['message' => 'Add StatusBadge']])];
            }
            if (str_ends_with($url, '/registry.json')) {
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'components' => [
                            [
                                'name' => 'StatusBadge',
                                'version' => '1.1.0',
                                'category' => 'Feedback',
                                'author' => 'Jane Dev',
                                'website' => 'https://janedev.example',
                                'contributedAt' => '2026-12-10',
                                'description' => 'Compact status pill',
                                'tags' => ['badge', 'status'],
                                'file' => 'components/StatusBadge.lyn',
                                'image' => 'components/StatusBadge.png',
                            ],
                            [
                                'name' => 'UnsafeLink',
                                'author' => 'Mallory',
                                'website' => 'javascript:alert(1)',
                                'contributedAt' => '2026-12-09',
                                'file' => 'components/StatusBadge.lyn',
                            ],
                            [
                                'name' => 'Evil',
                                'file' => '../etc/passwd', // must be filtered out!
                            ],
                        ],
                    ]),
                ];
            }
            if (str_ends_with($url, '/components/StatusBadge.lyn')) {
                return ['status' => 200, 'body' => $badgeSrc];
            }
            if (str_ends_with($url, '/components/StatusBadgeDemo.lyn')) {
                return ['status' => 200, 'body' => "<?php\nnamespace Remote\\Demo;\nfunction Demo(): mixed { return <StatusBadge label=\"Online\" />; }\n"];
            }
            return ['status' => 404, 'body' => 'Not Found'];
        };
        RemoteRegistry::setFetcher($fetcher);

        $list = RemoteRegistry::list('lynjsx/php-components', 'main');
        Assert::same('registry.json', $list['source'], 'discovered via registry.json');
        Assert::same(false, $list['empty'], 'not empty');
        Assert::same(2, count($list['items']), 'filtered out path-traversal entry');
        Assert::same('StatusBadge', $list['items'][0]['name'], 'parsed component name');
        Assert::same('Jane Dev', $list['items'][0]['author'], 'parsed contributor name');
        Assert::same('https://janedev.example', $list['items'][0]['website'], 'parsed contributor website');
        Assert::same('2026-12-10', $list['items'][0]['contributedAt'], 'parsed contribution date');
        Assert::same(null, $list['items'][1]['website'], 'rejected javascript: website URL');
        Assert::same($sha, $list['commit'], 'the listing says which commit it was read at');
        Assert::same('main', $list['branch']);
        Assert::same("https://raw.githubusercontent.com/lynjsx/php-components/{$sha}/registry.json", $fetchedUrls[1], 'registry.json is fetched by commit, not branch');
        Assert::same("https://raw.githubusercontent.com/lynjsx/php-components/{$sha}/components/StatusBadge.png", $list['items'][0]['imageUrl'], 'images by commit too');

        $preview = RemoteRegistry::preview('components/StatusBadge.lyn');
        Assert::same($sha, $preview['commit'], 'a preview says its commit');
        Assert::same(hash('sha256', $badgeSrc), $preview['sha256'], 'and the hash of what it fetched');
        Assert::same("https://raw.githubusercontent.com/lynjsx/php-components/{$sha}/components/StatusBadge.lyn", $preview['url']);
        Assert::same(1, count(array_filter($fetchedUrls, static fn (string $u): bool => str_contains($u, '/commits/'))), 'the branch is resolved once for a listing and the previews right after it');

        // 2. Preview & Install via Studio endpoints
        $dir = sys_get_temp_dir() . '/lyn_rem_reg_' . bin2hex(random_bytes(4));
        try {
            AppScaffold::createApp($dir);
            $project = Project::fromConfigFile($dir . '/lyn.json');
            $studio = new Studio($project, new Profiler($project->cacheDir()));

            // What Studio's own page sends: its api() helper adds the header; the demo iframe gets same-origin
            $studioCall = ['x-lyn-studio' => '1', 'sec-fetch-site' => 'same-origin'];
            $studioFrame = ['sec-fetch-site' => 'same-origin', 'sec-fetch-dest' => 'iframe'];
            $demoQuery = [
                'file' => 'components/StatusBadge.lyn',
                'demo' => 'components/StatusBadgeDemo.lyn',
                'repo' => 'lynjsx/php-components',
            ];

            // Another site can't make Studio fetch remote code, or run it: an <img> or <script> on any page
            // can send a GET to 127.0.0.1, but not with Studio's header or a same-origin Sec-Fetch-Site
            $fetched = [];
            RemoteRegistry::setFetcher(static function (string $url) use (&$fetched): array {
                $fetched[] = $url;
                return ['status' => 404, 'body' => ''];
            });
            $attackerDemo = [
                'file' => 'Evil.lyn',
                'demo' => 'EvilDemo.lyn',
                'repo' => 'attacker/evil',
            ];
            $refused = [
                'demo from an <img> on another site' => new Request('GET', Studio::PREFIX . '/api/ui/remote/demo', $attackerDemo, [
                    'sec-fetch-site' => 'cross-site',
                    'sec-fetch-dest' => 'image',
                ], '', [], '127.0.0.1'),
                'demo from a browser without Sec-Fetch-Site' => new Request('GET', Studio::PREFIX . '/api/ui/remote/demo', $attackerDemo, [], '', [], '127.0.0.1'),
                'demo from another site, even with the header' => new Request('GET', Studio::PREFIX . '/api/ui/remote/demo', $attackerDemo, [
                    'x-lyn-studio' => '1',
                    'sec-fetch-site' => 'same-site',
                ], '', [], '127.0.0.1'),
                'demo with a foreign Origin' => new Request('GET', Studio::PREFIX . '/api/ui/remote/demo', $attackerDemo, [
                    'sec-fetch-site' => 'same-origin',
                    'origin' => 'https://evil.example',
                    'host' => '127.0.0.1:8080',
                ], '', [], '127.0.0.1'),
                'preview without the header' => new Request('GET', Studio::PREFIX . '/api/ui/remote/preview', ['file' => 'Evil.lyn', 'repo' => 'attacker/evil'], [], '', [], '127.0.0.1'),
                'preview from another site' => new Request('GET', Studio::PREFIX . '/api/ui/remote/preview', ['file' => 'Evil.lyn', 'repo' => 'attacker/evil'], [
                    'x-lyn-studio' => '1',
                    'sec-fetch-site' => 'cross-site',
                ], '', [], '127.0.0.1'),
                'listing without the header' => new Request('GET', Studio::PREFIX . '/api/ui/remote', ['repo' => 'attacker/evil'], [], '', [], '127.0.0.1'),
            ];
            // (one of another project, or of a run that was killed, may be there already)
            $demos = static fn (): array => glob(\Lyn\Runtime\PrivateDir::temp('demos') . '/*-*') ?: [];
            $before = $demos();
            foreach ($refused as $what => $req) {
                Assert::same(403, $studio->handle($req)->status, "Studio refuses the remote {$what}");
            }
            Assert::same([], $fetched, 'refused remote requests fetch nothing');
            Assert::same([], array_diff($demos(), $before), 'refused demo requests write and run nothing');
            RemoteRegistry::setFetcher($fetcher);

            $remResp = $studio->handle(new Request('GET', Studio::PREFIX . '/api/ui/remote', ['repo' => 'lynjsx/php-components'], $studioCall, '', [], '127.0.0.1'));
            Assert::same(200, $remResp->status, 'Studio ui/remote 200');
            $remData = json_decode($remResp->body, true);
            Assert::same(2, count($remData['items']), 'Studio lists 2 remote components');
            Assert::same(false, $remData['items'][0]['installed'], 'not installed yet');

            $prevResp = $studio->handle(new Request('GET', Studio::PREFIX . '/api/ui/remote/preview', ['file' => 'components/StatusBadge.lyn'], $studioCall, '', [], '127.0.0.1'));
            Assert::same(200, $prevResp->status, 'Studio ui/remote/preview 200');
            Assert::contains('function StatusBadge', $prevResp->body, 'preview returns source');

            // Live interactive Demo rendering endpoint
            $demoResp = $studio->handle(new Request('GET', Studio::PREFIX . '/api/ui/remote/demo', $demoQuery, $studioFrame, '', [], '127.0.0.1'));
            Assert::same(200, $demoResp->status, 'Studio ui/remote/demo renders 200 inside Studio');
            Assert::same('SAMEORIGIN', $demoResp->headers['X-Frame-Options'] ?? null, 'demo iframe restricted to SAMEORIGIN');
            Assert::contains('Online', $demoResp->body, 'rendered live Demo component HTML');

            $instResp = $studio->handle(new Request('POST', Studio::PREFIX . '/api/ui/remote/install', [], [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['file' => 'components/StatusBadge.lyn', 'repo' => 'lynjsx/php-components']), [], '127.0.0.1'));
            Assert::same(200, $instResp->status, 'Studio ui/remote/install 200');
            $installedPath = $dir . '/ui/components/StatusBadge.lyn';
            Assert::true(is_file($installedPath), 'StatusBadge.lyn installed');
            Assert::contains('namespace App\\Ui\\Components;', (string) file_get_contents($installedPath), 'namespace rewritten');
            Assert::same([], $project->check(), 'installed remote component passes lyn check');
            Assert::same($sha, json_decode($instResp->body, true)['commit'] ?? null, 'Studio install says its commit');

            // Given the listing's commit, Studio installs that commit without asking where the branch is now
            $asked = [];
            RemoteRegistry::setFetcher(static function (string $url) use ($fetcher, &$asked): array {
                $asked[] = $url;
                return $fetcher($url);
            });
            $pinResp = $studio->handle(new Request('POST', Studio::PREFIX . '/api/ui/remote/install', [], [
                'x-lyn-studio' => '1',
                'content-type' => 'application/json',
            ], json_encode(['file' => 'components/StatusBadge.lyn', 'repo' => 'lynjsx/php-components', 'branch' => 'main', 'commit' => $sha, 'force' => true]), [], '127.0.0.1'));
            Assert::same(200, $pinResp->status, 'pinned Studio install 200');
            Assert::same($sha, json_decode($pinResp->body, true)['commit'] ?? null);
            Assert::same([], array_values(array_filter($asked, static fn (string $u): bool => str_contains($u, '/commits/'))), 'no branch lookup for a pinned install');
            Assert::true($asked !== [] && array_filter($asked, static fn (string $u): bool => str_contains($u, $sha)) !== [], 'fetched at the commit');
            $lockNow = json_decode((string) file_get_contents($dir . '/' . RemoteRegistry::LOCK_FILE), true);
            Assert::same('main', $lockNow['components']['ui/components/StatusBadge.lyn']['branch'] ?? null, 'the lock keeps the branch name');
            RemoteRegistry::setFetcher($fetcher);

            $this->lockFile($dir, $sha, $badgeSrc, $fetcher);

            // 3. Fallback to GitHub git-tree grouping `components/<Name>/{component,demo,docs,faq}/`
            RemoteRegistry::setFetcher(static function (string $url) use ($sha): array {
                if (str_ends_with($url, '/commits/main')) {
                    return ['status' => 200, 'body' => json_encode(['sha' => $sha])];
                }
                if (str_ends_with($url, '/registry.json')) {
                    return ['status' => 404, 'body' => ''];
                }
                if (str_contains($url, "/git/trees/{$sha}?")) {
                    return [
                        'status' => 200,
                        'body' => json_encode([
                            'tree' => [
                                ['type' => 'blob', 'path' => 'components/Overlay/Modal/component/Modal.lyn'],
                                ['type' => 'blob', 'path' => 'components/Overlay/Modal/demo/Demo.lyn'],
                                ['type' => 'blob', 'path' => 'components/Overlay/Modal/docs/README.md'],
                                ['type' => 'blob', 'path' => 'components/Overlay/Modal/faq/FAQ.md'],
                                ['type' => 'blob', 'path' => 'README.md'],
                            ],
                        ]),
                    ];
                }
                if (str_ends_with($url, '/components/Overlay/Modal/faq/FAQ.md')) {
                    return ['status' => 200, 'body' => '# Modal FAQ'];
                }
                return ['status' => 404, 'body' => ''];
            });
            $treeList = RemoteRegistry::list('lynjsx/php-components', 'main', null, true);
            Assert::same('github-tree', $treeList['source'], 'fell back to github-tree');
            Assert::same(1, count($treeList['items']), 'grouped Modal component package into 1 entry');
            Assert::same('Modal', $treeList['items'][0]['name'], 'extracted Modal name');
            Assert::same('Overlay', $treeList['items'][0]['category'], 'extracted Overlay category');
            Assert::same(['Overlay'], $treeList['categories'], 'categories list returned');
            Assert::true(in_array('overlay', $treeList['tags'], true), 'tags include category tag');
            Assert::same($sha, $treeList['commit'], 'the tree is read at the commit');
            Assert::same('components/Overlay/Modal/component/Modal.lyn', $treeList['items'][0]['file'], 'component file linked');
            Assert::same('components/Overlay/Modal/demo/Demo.lyn', $treeList['items'][0]['demo'], 'demo file linked');
            Assert::same('components/Overlay/Modal/docs/README.md', $treeList['items'][0]['docs'], 'docs file linked');
            Assert::same('components/Overlay/Modal/faq/FAQ.md', $treeList['items'][0]['faq'], 'faq file linked');
            $faqPrev = RemoteRegistry::preview('components/Overlay/Modal/faq/FAQ.md');
            Assert::same('markdown', $faqPrev['kind'], 'FAQ preview identified as markdown');
            Assert::same('# Modal FAQ', $faqPrev['source'], 'FAQ markdown fetched');

            // 4. Graceful empty repository (404/409)
            RemoteRegistry::setFetcher(static fn (): array => ['status' => 404, 'body' => '{"message":"This repository is empty."}']);
            $emptyList = RemoteRegistry::list('lynjsx/php-components', 'main', null, true);
            Assert::true($emptyList['empty'], 'empty repo handled gracefully');
            Assert::same([], $emptyList['items'], 'empty items list');
            Assert::same(null, $emptyList['commit'], 'no commit to show');

            // The branch can't be resolved (rate limit, outage): an error, never the unpinned branch
            RemoteRegistry::setFetcher(static fn (string $url): array => ['status' => 403, 'body' => '{"message":"API rate limit exceeded"}']);
            Assert::throws(static fn () => RemoteRegistry::list('lynjsx/php-components', 'main', null, true), 'Could not resolve lynjsx/php-components@main to a commit (HTTP 403)');
            Assert::throws(static fn () => RemoteRegistry::preview('components/StatusBadge.lyn'), 'HTTP 403');
            RemoteRegistry::setFetcher(static fn (string $url): array => ['status' => 200, 'body' => '{"sha":"main"}']);
            Assert::throws(static fn () => RemoteRegistry::resolveCommit('lynjsx/php-components', 'main'), 'Could not resolve', 'a reply that is not a SHA');
            RemoteRegistry::setFetcher(static fn (string $url): array => ['status' => 404, 'body' => '']);
            Assert::same(null, RemoteRegistry::resolveCommit('lynjsx/php-components', 'gone'), 'a missing branch is null');
            Assert::throws(static fn () => RemoteRegistry::preview('components/StatusBadge.lyn', 'lynjsx/php-components', 'gone'), "no branch or commit 'gone'");

            // 5. Security: rejects invalid repo format
            $badRepo = false;
            try {
                RemoteRegistry::list('https://evil.com/x', 'main');
            } catch (RuntimeException) {
                $badRepo = true;
            }
            Assert::true($badRepo, 'rejects non-owner/repo format');
        } finally {
            self::rmDir($dir);
            RemoteRegistry::reset();
        }
    }

    /**
     * Installs are recorded in lyn-ui.lock.json with their commit and hashes; a commit already recorded must
     * give the same bytes again, and verifyLock() finds installed files changed since.
     */
    private function lockFile(string $dir, string $sha, string $badgeSrc, \Closure $fetcher): void
    {
        // The Studio install above wrote the lock file at the project root
        $lockFile = $dir . '/lyn-ui.lock.json';
        Assert::true(is_file($lockFile), 'Studio install wrote lyn-ui.lock.json at the project root');
        $lock = json_decode((string) file_get_contents($lockFile), true);
        $entry = $lock['components']['ui/components/StatusBadge.lyn'] ?? null;
        Assert::true(is_array($entry), 'keyed by the installed path, relative to the project');
        Assert::same(1, $lock['lockfileVersion']);
        Assert::same('lynjsx/php-components', $entry['repo']);
        Assert::same('main', $entry['branch']);
        Assert::same($sha, $entry['commit'], 'the commit it came from');
        Assert::same('components/StatusBadge.lyn', $entry['file']);
        Assert::same(hash('sha256', $badgeSrc), $entry['sourceSha256'], 'the hash of the fetched source');
        Assert::same(hash_file('sha256', $dir . '/ui/components/StatusBadge.lyn'), $entry['sha256'], 'the hash of the installed file');
        Assert::same([], RemoteRegistry::verifyLock($lockFile), 'installed files match the lock');

        // A commit SHA as the branch: no lookup, the files of exactly that commit
        $calls = [];
        RemoteRegistry::setFetcher(static function (string $url) use ($fetcher, &$calls): array {
            $calls[] = $url;
            return $fetcher($url);
        });
        $pinned = RemoteRegistry::installPinned('components/StatusBadge.lyn', $dir . '/ui/components', 'App\\Ui\\Components', branch: strtoupper($sha), overwrite: true);
        Assert::same(["https://raw.githubusercontent.com/lynjsx/php-components/{$sha}/components/StatusBadge.lyn"], $calls, 'a SHA is fetched by, not resolved');
        Assert::same($sha, $pinned['commit']);
        Assert::same($lockFile, $pinned['lockFile']);
        Assert::same($dir . '/ui/components/StatusBadge.lyn', $pinned['path']);

        // The same commit serving other bytes: refused, nothing written
        $before = (string) file_get_contents($pinned['path']);
        RemoteRegistry::setFetcher(static fn (string $url): array => ['status' => 200, 'body' => str_replace("'ok'", "'pwned'", $badgeSrc)]);
        Assert::throws(static fn () => RemoteRegistry::install('components/StatusBadge.lyn', $dir . '/ui/components', branch: $sha, overwrite: true), "doesn't match the sha256");
        Assert::same($before, (string) file_get_contents($pinned['path']), 'the installed file is untouched');

        // The branch moved to a new commit with new code: installs, and the lock records the new commit
        $next = str_repeat('b2', 20);
        $newSrc = str_replace("'ok'", "'info'", $badgeSrc);
        RemoteRegistry::setFetcher(static fn (string $url): array => str_ends_with($url, '/commits/main')
            ? ['status' => 200, 'body' => json_encode(['sha' => $next])]
            : ['status' => 200, 'body' => $newSrc]);
        RemoteRegistry::install('components/StatusBadge.lyn', $dir . '/ui/components', overwrite: true);
        $entry = json_decode((string) file_get_contents($lockFile), true)['components']['ui/components/StatusBadge.lyn'];
        Assert::same($next, $entry['commit'], 'the lock follows the newly installed commit');
        Assert::same(hash('sha256', $newSrc), $entry['sourceSha256']);

        // A bundle (.lyn-ui.json) is recorded the same way; an explicit lock file path is used as given
        $bundle = json_encode(['schema' => 'lyn-ui/v1', 'name' => 'Chip', 'source' => "<?php\nnamespace X;\nfunction Chip(string \$t): mixed { return <b>{\$t}</b>; }\n"]);
        RemoteRegistry::setFetcher(static fn (string $url): array => ['status' => 200, 'body' => $bundle]);
        $other = $dir . '/storage/ui.lock.json';
        @mkdir(dirname($other), 0775, true);
        $chip = RemoteRegistry::installPinned('bundles/Chip.lyn-ui.json', $dir . '/ui/components', branch: $sha, lockFile: $other);
        Assert::same($dir . '/ui/components/Chip.lyn', $chip['path']);
        $otherLock = json_decode((string) file_get_contents($other), true);
        $chipEntry = array_values($otherLock['components'])[0] ?? [];
        Assert::same(['bundles/Chip.lyn-ui.json', hash('sha256', $bundle)], [$chipEntry['file'] ?? null, $chipEntry['sourceSha256'] ?? null], 'bundle recorded');
        Assert::same(hash_file('sha256', $chip['path']), $chipEntry['sha256'] ?? null);

        // verifyLock: an edited file, a deleted one
        file_put_contents($pinned['path'], "<?php\n// edited\n", FILE_APPEND);
        Assert::same(['ui/components/StatusBadge.lyn' => 'modified'], RemoteRegistry::verifyLock($lockFile));
        unlink($pinned['path']);
        Assert::same(['ui/components/StatusBadge.lyn' => 'missing'], RemoteRegistry::verifyLock($lockFile));

        // A lock file that isn't one is never overwritten
        file_put_contents($other, 'not json');
        Assert::throws(static fn () => RemoteRegistry::install('bundles/Chip.lyn-ui.json', $dir . '/ui/components', branch: $sha, overwrite: true, lockFile: $other), 'is not a Lyn UI lock file');
        Assert::same('not json', (string) file_get_contents($other));
    }

    private static function rmDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}

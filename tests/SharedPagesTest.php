<?php

declare(strict_types=1);

namespace Lyn\Tests;

require_once __DIR__ . '/SharedUiFixture.php';

/**
 * Studio's and the Admin Console's pages (src/Dev/ui), used like a person would: the cases are in js/pages.js and
 * js/activity.js, which run the pages with what this port really answers. All of them run in the small DOM of
 * js/dom.js; those of js/activity.js once more in jsdom (`npm ci --ignore-scripts`), which reads and writes HTML the
 * way browsers do.
 */
final class SharedPagesTest
{
    public function run(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            Assert::true(getenv('CI') === false, 'CI has Node to run the pages with');
            return;
        }
        $fixture = new SharedUiFixture();
        try {
            $file = $fixture->dir . '/answers.json';
            file_put_contents($file, json_encode($fixture->answers(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $activity = self::cases('activity.js');
            $this->pages($node, $file, '', self::cases('pages.js') + self::cases('access.js') + $activity);
            if (is_dir(dirname(__DIR__) . '/node_modules/jsdom')) {
                $this->pages($node, $file, 'activity', $activity);
            } else {
                Assert::true(getenv('CI') === false, 'CI has jsdom (npm ci --ignore-scripts)');
                echo "       The Activity pages ran without jsdom: npm ci --ignore-scripts\n";
            }
        } finally {
            $fixture->remove();
        }
    }

    /** @return array<string, true> the names of the cases in a file */
    private static function cases(string $file): array
    {
        preg_match_all('/^ {2,4}async (\w+)\(\) \{$/m', (string) file_get_contents(__DIR__ . '/js/' . $file), $m);
        Assert::true(count($m[1]) > 10, "{$file} has its cases");
        return array_fill_keys($m[1], true);
    }

    /**
     * @param string $only '' for every case in the small DOM, 'activity' for those of activity.js in jsdom
     * @param array<string, true> $cases those that must have run
     */
    private function pages(string $node, string $answers, string $only, array $cases): void
    {
        $command = implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/js/pages.js', dirname(__DIR__) . '/src/Dev/ui', $answers, ...($only === '' ? [] : [$only])]));
        exec(($only === '' ? '' : 'LYN_TEST_DOM=./jsdom.js ') . $command . ' 2>&1', $lines);
        $in = $only === '' ? 'the pages' : 'the pages in jsdom';
        $seen = [];
        foreach ($lines as $line) {
            $case = json_decode($line, true);
            Assert::true(is_array($case), 'js/pages.js: ' . implode("\n", $lines));
            Assert::true($case['ok'], "{$in}: {$case['name']}: {$case['message']}");
            $seen[$case['name']] = true;
        }
        Assert::same([], array_keys(array_diff_key($cases, $seen) + array_diff_key($seen, $cases)), $in . ': every case ran');
    }
}

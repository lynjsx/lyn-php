<?php

declare(strict_types=1);

namespace Lyn\Tests;

require_once __DIR__ . '/SharedUiFixture.php';

/**
 * Studio's and the Admin Console's pages (src/Dev/ui), used like a person would: the cases are in js/pages.js, which
 * runs the pages with what this port really answers, in the small DOM of js/dom.js.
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
            $command = implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/js/pages.js', dirname(__DIR__) . '/src/Dev/ui', $file]));
            exec($command . ' 2>&1', $lines);
            $seen = 0;
            foreach ($lines as $line) {
                $case = json_decode($line, true);
                Assert::true(is_array($case), 'js/pages.js: ' . implode("\n", $lines));
                Assert::true($case['ok'], "the pages: {$case['name']}: {$case['message']}");
                $seen++;
            }
            preg_match_all('/^  async \w+\(\) \{$/m', (string) file_get_contents(__DIR__ . '/js/pages.js'), $cases);
            Assert::same(count($cases[0]), $seen, 'every case ran');
        } finally {
            $fixture->remove();
        }
    }
}

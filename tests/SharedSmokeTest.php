<?php

declare(strict_types=1);

namespace Lyn\Tests;

require_once __DIR__ . '/SharedUiFixture.php';

/**
 * js/smoke.js, which every port runs with its own answers, run with lyn-php's: those of an app with everything, and those
 * of one with nothing. js/smoke-cases.js has the cases. Getting the answers shows that no read makes a table.
 */
final class SharedSmokeTest
{
    private string $dir = '';

    public function run(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/lyn_smoke_' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        try {
            $this->readsOfAnEmptyDatabase();
            $node = trim((string) shell_exec('command -v node 2>/dev/null'));
            if ($node === '') {
                Assert::true(getenv('CI') === false, 'CI has Node to run the pages with');
                return;
            }
            $this->write('nothing', SharedUiFixture::answersOfNothing());
            $fixture = new SharedUiFixture();
            try {
                $this->write('answers', $fixture->answers());
            } finally {
                $fixture->remove();
            }
            $this->cases($node, '');
            $this->commandLine($node);
            if (is_dir(dirname(__DIR__) . '/node_modules/jsdom')) {
                $this->cases($node, 'LYN_TEST_DOM=./jsdom.js ', ['everything', 'nothing']);
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /** Every read of Studio and Admin, and their pages: not a byte of the database's file changes, and no file is added. */
    private function readsOfAnEmptyDatabase(): void
    {
        $file = $this->dir . '/empty.sqlite';
        touch($file);
        $this->write('empty', SharedUiFixture::answersOfNothing('sqlite:' . $file));
        clearstatcache();
        Assert::same([0, ['empty.json', 'empty.sqlite']], [filesize($file), array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']))]);
    }

    /** @param array<string, mixed> $answers */
    private function write(string $name, array $answers): void
    {
        file_put_contents("{$this->dir}/{$name}.json", json_encode($answers, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @param list<string> $only */
    private function cases(string $node, string $environment, array $only = []): void
    {
        preg_match_all('/^  async (\w+)\(\) \{/m', (string) file_get_contents(__DIR__ . '/js/smoke-cases.js'), $m);
        Assert::true(count($m[1]) > 5);
        $command = array_map('escapeshellarg', [$node, __DIR__ . '/js/smoke-cases.js', $this->dir . '/answers.json', $this->dir . '/nothing.json', $this->dir . '/empty.json', ...$only]);
        exec($environment . implode(' ', $command) . ' 2>&1', $lines);
        $seen = [];
        foreach ($lines as $line) {
            $case = json_decode($line, true);
            Assert::true(is_array($case), 'js/smoke-cases.js: ' . implode("\n", $lines));
            Assert::true($case['ok'], "{$environment}{$case['name']}: {$case['message']}");
            $seen[] = $case['name'];
        }
        Assert::same($only ?: $m[1], $seen, 'every case ran');
    }

    /** As docs/studio-api.md says a port runs it. */
    private function commandLine(string $node): void
    {
        $run = function (string ...$arguments) use ($node): array {
            exec(implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/js/smoke.js', ...$arguments])) . ' 2>&1', $lines, $code);
            return [$code, implode("\n", $lines)];
        };
        [$code, $said] = $run($this->dir . '/answers.json', dirname(__DIR__) . '/src/Dev/ui');
        Assert::same(0, $code, $said);
        Assert::contains(' views, nothing wrong', $said);
        $answers = json_decode((string) file_get_contents($this->dir . '/answers.json'), true);
        unset($answers['studio']['mail']);
        $this->write('broken', $answers);
        [$code, $said] = $run($this->dir . '/broken.json');
        Assert::same(1, $code, $said);
        Assert::contains('studio activity/mail: there is no answer for mail', $said);
        Assert::same(2, $run()[0]);
        Assert::same(2, $run($this->dir . '/none.json')[0]);
    }
}

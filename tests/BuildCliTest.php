<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\Application;

final class BuildCliTest
{
    public function run(): void
    {
        $rootDir = dirname(__DIR__);
        $example = $rootDir . '/examples/app.lyn';
        $distDir = sys_get_temp_dir() . '/lyn_dist_test_' . getmypid();

        $app = new Application();
        ob_start();
        $code = $app->run(['lyn', 'build', $example, '--out=' . $distDir, '--root=App', '--title=Test Build']);
        $output = (string) ob_get_clean();

        try {
            Assert::same(0, $code, "CLI build failed: {$output}");
            Assert::true(is_file($distDir . '/index.html'), 'index.html should exist');
            Assert::true(is_file($distDir . '/app.js'), 'app.js should exist');
            Assert::true(is_file($distDir . '/lyn.js'), 'lyn.js should exist');

            $html = (string) file_get_contents($distDir . '/index.html');
            $appJs = (string) file_get_contents($distDir . '/app.js');

            Assert::contains('<title>Test Build</title>', $html);
            Assert::contains('Lyn Showcase', $html);
            Assert::contains('data-pe-comp="Counter"', $html);
            Assert::contains('data-pe-comp="TodoList"', $html);
            Assert::contains('<script data-lyn-runtime src="./lyn.js"></script>', $html);
            Assert::contains('<script src="./app.js"></script>', $html);

            Assert::contains('window.__lyn.register("Counter"', $appJs);
            Assert::contains('window.__lyn.register("TodoList"', $appJs);

            // If node is installed, syntax-check generated JS files
            $nodeBin = Os::node();
            if ($nodeBin !== '') {
                exec(escapeshellarg($nodeBin) . ' --check ' . escapeshellarg($distDir . '/lyn.js') . ' 2>&1', $out1, $rc1);
                Assert::same(0, $rc1, 'lyn.js JS syntax error: ' . implode("\n", $out1));

                exec(escapeshellarg($nodeBin) . ' --check ' . escapeshellarg($distDir . '/app.js') . ' 2>&1', $out2, $rc2);
                Assert::same(0, $rc2, 'compiled app.js JS syntax error: ' . implode("\n", $out2));
            }
        } finally {
            @unlink($distDir . '/index.html');
            @unlink($distDir . '/app.js');
            @unlink($distDir . '/lyn.js');
            @rmdir($distDir);
        }
    }
}

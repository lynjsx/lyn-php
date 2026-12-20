<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Lyn;
use Lyn\Project;
use Lyn\Testing\AppTester;

/**
 * A state() variable the component body assigns is computed: it compiles to what a plain variable compiles to, and
 * event handlers can't change it.
 */
final class ComputedStateTest
{
    private const MARKUP = 'return <section><p>{$level}</p><button onClick={() => $count++}>{$count}</button></section>;';

    public function run(): void
    {
        $this->testSameAsPlain();
        $this->testWithoutDependency();
        $this->testErrors();
        $this->testInTheBrowser();
    }

    private static function compile(string $body, string $markup = self::MARKUP): \Lyn\Compiler\CompiledFile
    {
        return Lyn::compileSource("<?php\nfunction C(bool \$admin): mixed {\n{$body}\n{$markup}\n}\n");
    }

    private function testSameAsPlain(): void
    {
        $cases = [
            'if/else' => ['$level = state("low");', '$level =       "low" ;', 'if ($count > 2) { $level = "high"; } else { $level = "low"; }'],
            'keeps its first value' => ['$level = state("low");', '$level =       "low" ;', 'if ($count > 2) $level = "high";'],
            'no first value' => ['$level = state();', '$level = null   ;', 'if ($count > 2) $level = "high";'],
            'trailing comma' => ['$level = state([1, 2],);', '$level =       [1, 2]  ;', '$level = [$count];'],
            'one value' => ['$level = state(1);', '$level =       1 ;', '$level = $count * 2;'],
            'chain' => [
                '$big = state(false); $level = state("low");', '$big =       false ; $level =       "low" ;',
                '$big = $count > 2; if ($big) { $level = "high"; }',
            ],
            'what only an admin gets' => [
                '$level = state("low"); $secret = "TOPSECRET";', '$level =       "low" ; $secret = "TOPSECRET";',
                'if ($admin) { $level = $secret; } if ($count > 2) { $level = "high"; }',
            ],
        ];
        foreach ($cases as $name => [$state, $plain, $code]) {
            $a = self::compile("\$count = state(0); {$state} {$code}");
            $b = self::compile("\$count = state(0); {$plain} {$code}");
            Assert::same($b->jsCode, $a->jsCode, "{$name}: the browser code");
            // (the source map of the debug code holds the source as it is written)
            $server = static fn (string $php): string => (string) preg_replace('~base64,\S+~', '', $php);
            Assert::same($server($b->phpCode), $server($a->phpCode), "{$name}: the server code");
            Assert::contains('1: (s, p) =>', $a->jsCode, "{$name}: the browser recomputes it");
        }
    }

    /** Without a dependency on state it stays a value of the server */
    private function testWithoutDependency(): void
    {
        $compiled = self::compile('$count = state(0); $level = state("user"); if ($admin) { $level = "administrator"; }');
        Assert::notContains('level', $compiled->jsCode);
        Assert::notContains('administrator', $compiled->jsCode);
        Assert::notContains('1: (s, p) =>', $compiled->jsCode);
    }

    private function testErrors(): void
    {
        $both = 'is computed in the component body and also changed in an event handler. Change it in one place: compute it in the body, or let handlers change it and compute a second variable from it';
        $state = '$count = state(0); $level = state(1); $level = $count;';
        $cases = [
            'inline handler' => [$state, '<button onClick={() => $level++}>{$level}</button>', 4],
            'local handler' => ["{$state} \$reset = () => { \$level = 0; };", '<button onClick={$reset}>{$level}</button>', 3],
            'form input' => [$state, '<input value={$level} onInput={(e) => $level = e.target.value} />', 4],
            'part of it' => [$state, '<button onClick={() => $level["a"] = 1}>{$count}</button>', 4],
            'loop variable' => [$state, '<button onClick={() => { foreach ([1] as $level) { $count++; } }}>{$count}</button>', 4],
            'not computed from state' => ['$level = state(1); $level++;', '<button onClick={() => $level++}>{$level}</button>', 4],
        ];
        foreach ($cases as $name => [$body, $markup, $line]) {
            Assert::throws(static fn () => self::compile($body, "return {$markup};"), "state variable \"\$level\" {$both}", $name);
            Assert::throws(static fn () => self::compile($body, "return {$markup};"), "Line {$line}, column", $name);
        }
        // A parameter of the handler with the same name is another variable
        self::compile($state, 'return <button onClick={() => $count = array_sum(array_map(fn ($level) => $level + 1, [1]))}>{$level}</button>;');

        $onlyHandlers = 'can only be changed in event handlers';
        foreach (['context("c", 0)', 'live("c", 0)'] as $shared) {
            Assert::throws(static fn () => self::compile("\$level = {$shared}; \$level = 2;", 'return <p>{$level}</p>;'), "State \$level {$onlyHandlers}");
        }
        Assert::throws(static fn () => self::compile('[$level] = call("/x"); $level = 2;', 'return <p>{$level}</p>;'), "State \$level {$onlyHandlers}");
    }

    private function testInTheBrowser(): void
    {
        $tmp = sys_get_temp_dir() . '/lyn_computed_' . bin2hex(random_bytes(4));
        mkdir("{$tmp}/ui/Pages", 0777, true);
        try {
            file_put_contents("{$tmp}/ui/Pages/Index.lyn", <<<'PHP'
                <?php
                namespace ComputedState\Ui\Pages;

                function Index(): mixed
                {
                    $count = state(0);
                    $big = state(false);
                    $level = state("low");
                    $plain = "low";
                    $role = state("user");
                    $big = $count > 1;
                    if ($big) { $level = "high"; } else { $level = "low"; }
                    if ($big) { $plain = "high"; } else { $plain = "low"; }
                    if (PHP_VERSION_ID > 80000) { $role = "server"; }
                    return (
                        <main>
                            <p data-x="level">{$level}</p>
                            <p data-x="plain">{$plain}</p>
                            <p data-x="role">{$role}</p>
                            <button onClick={() => $count++}>{$count}</button>
                        </main>
                    );
                }
                PHP);
            $project = new Project(["{$tmp}/ui" => 'ComputedState\\Ui'], "{$tmp}/cache", $tmp);
            $tester = new AppTester(new \Lyn\Http\App($project));
            $html = $tester->get('/')->body();
            foreach (['level' => 'low', 'plain' => 'low', 'role' => 'server'] as $id => $text) {
                Assert::matches("~<p data-x=\"{$id}\">(<!--.*?-->)*{$text}~", $html, "what the server renders for {$id}");
            }
            if (trim((string) shell_exec('command -v node 2>/dev/null')) === '') {
                return;
            }
            $tester->browser('/')
                ->click('button')->assertText('[data-x="level"]', 'low')
                ->click('button')->assertText('[data-x="level"]', 'high')->assertText('[data-x="plain"]', 'high')->assertText('[data-x="role"]', 'server')
                ->run();
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Http\App;
use Lyn\Project;
use Lyn\Runtime\Loader;

/**
 * What a visitor typed or chose in a served page before its scripts ran, in inputs inside a block: it stays when the
 * server wrote the input for the state's value. The page is served by an App and run by js/typed-before.js, in the
 * small DOM of the package (src/Testing/js/fake-dom.js) and in jsdom, which has a browser's own rules for inputs.
 */
final class TypedBeforeTest
{
    /** Each input in a block that keeps the server's elements ({in}: keep) and in one that builds them again (copy). */
    private const FIELDS = <<<'LYN'
        <input id="{in}-text" value={$text} onInput={fn($ev) => $text = $ev->target->value}/>
        <input id="{in}-search" type="search" value={$text}/>
        <input id="{in}-email" type="email" value={$mail}/>
        <input id="{in}-number" type="number" value={$num} onInput={fn($ev) => $num = (int) $ev->target->value}/>
        <input id="{in}-range" type="range" value={$num}/>
        <input id="{in}-date" type="date" value={$day}/>
        <input id="{in}-null" value={$none}/>
        <input id="{in}-false" value={$no}/>
        <input id="{in}-zero" value={$zero}/>
        <input id="{in}-true" value={$yes}/>
        <input id="{in}-free" type="range"/>
        <input id="{in}-hidden" type="hidden" value={$text}/>
        <input id="{in}-file" type="file"/>
        <input id="{in}-on" type="checkbox" value={$text} checked={$yes} onChange={fn($ev) => $yes = $ev->target->checked}/>
        <input id="{in}-off" type="checkbox" value={$none} checked={$no}/>
        <input id="{in}-left" type="checkbox" checked={$yes}/>
        <input id="{in}-alone" type="radio" value={$none} checked={$yes}/>
        <input id="{in}-a" type="radio" name="{in}" value="a" checked={$pick === 'a'}/>
        <input id="{in}-b" type="radio" name="{in}" value="b" checked={$pick === 'b'}/>
        <input id="{in}-c" type="radio" name="{in}" value="c" checked={$pick === 'c'}/>
        LYN;

    private const PAGE = <<<'LYN'
        <?php
        namespace TypedBefore\Ui\Pages;

        function Index(): mixed
        {
            $n = state(0);
            $open = state(true);
            $text = state('saved');
            $mail = state('saved@example.com');
            $num = state(5);
            $day = state('2026-01-02');
            $none = state(null);
            $no = state(false);
            $zero = state(0);
            $yes = state(true);
            $pick = state('a');
            $rows = state([1, 2, 3]);
            return <form>
                <p id="n">{$n}</p>
                <div>{$open ? <section>{$n}{KEEP}<input id="both-keep" type="radio" name="both" checked={$pick === 'b'}/></section> : null}</div>
                <div>{$open ? <section><b>x</b><i>{$n}</i>{$n >= 0 ? <u>{COPY}<input id="both-copy" type="radio" name="both" checked={$pick === 'a'}/></u> : null}</section> : null}</div>
                <ul>{array_map(fn($r) => <li key={$r}><b>{$n}</b>{$r > 0 ? <u><input id={'row-' . $r} type="radio" name="row" checked={$r === $zero + 1}/></u> : null}</li>, $rows)}</ul>
            </form>;
        }
        LYN;

    private const CASES = ['inputs', 'untouched', 'typed', 'reported', 'chosen', 'anotherState', 'anotherChoice', 'chosenFile'];

    public function run(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            Assert::true(getenv('CI') === false, 'CI has Node to run the page with');
            return;
        }
        $dir = sys_get_temp_dir() . '/lyn_typed_' . bin2hex(random_bytes(4));
        mkdir($dir . '/ui/Pages', 0777, true);
        try {
            file_put_contents($dir . '/ui/Pages/Index.lyn', strtr(self::PAGE, [
                '{KEEP}' => str_replace('{in}', 'keep', self::FIELDS),
                '{COPY}' => str_replace('{in}', 'copy', self::FIELDS),
            ]));
            file_put_contents($dir . '/page.html', $this->page($dir));
            foreach (self::CASES as $case) {
                $this->runCase($node, $dir, $case, 'fake');
            }
            if (is_dir(dirname(__DIR__) . '/node_modules/jsdom')) {
                foreach (self::CASES as $case) {
                    $this->runCase($node, $dir, $case, 'jsdom');
                }
            } else {
                Assert::true(getenv('CI') === false, 'CI has jsdom (npm ci --ignore-scripts)');
                echo "       The page typed into ran without jsdom: npm ci --ignore-scripts\n";
            }
        } finally {
            Loader::use(null);
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /** The served page, with the runtime's scripts in it instead of their addresses. */
    private function page(string $dir): string
    {
        $app = new App(new Project([$dir . '/ui' => 'TypedBefore\\Ui'], $dir . '/cache', $dir, null, null, 'mpa'));
        Assert::same([], $app->project()->check(), 'the page has no problems');
        $response = $app->handle('GET', '/');
        Assert::same(200, $response->status);
        $page = (string) preg_replace_callback(
            '~<script data-lyn-runtime src="([^"]*)"></script>~',
            static function (array $m) use ($app): string {
                $script = $app->handle('GET', html_entity_decode($m[1], ENT_QUOTES));
                Assert::same(200, $script->status, $m[1]);
                return '<script>' . str_replace('</script', '<\/script', $script->body) . '</script>';
            },
            $response->body,
        );
        Assert::contains('<input id="keep-text" value="saved"', $page, 'the server fills the inputs in');
        Assert::same(0, preg_match('~<script[^>]*\ssrc=~', $page), 'all of its scripts are in it');
        return $page;
    }

    private function runCase(string $node, string $dir, string $case, string $dom): void
    {
        $command = implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/js/typed-before.js', $dir . '/page.html', $case, $dom]));
        exec($command . ' 2>&1', $out, $code);
        Assert::same("{$case}: ok", implode("\n", $out), "typed before the start, {$case} in {$dom}");
        Assert::same(0, $code);
    }
}

<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\Application;
use Lyn\Dev\HmrBinary;
use Lyn\Dev\RemoteDemo;
use Lyn\Runtime\Path;
use Lyn\Runtime\Program;

/** What is different on Windows, checked on every system: how paths are written, and where programs are. */
final class PathsTest
{
    private string $dir = '';

    public function run(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/lyn_paths_' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        try {
            $this->forwardSlashes();
            $this->absolute();
            $this->realPaths();
            $this->moving();
            $this->programs();
            $this->phpItself();
            $this->whoAnswersAtAPort();
            $this->aDemosSettings();
        } finally {
            Os::remove($this->dir);
        }
    }

    private function forwardSlashes(): void
    {
        foreach ([
            'C:\app\ui\Card.lyn' => 'C:/app/ui/Card.lyn', 'c:\app/ui\pages' => 'C:/app/ui/pages', 'c:' => 'C:', 'C:/app' => 'C:/app', '\\\\server\share\app' => '//server/share/app',
            'ui\pages' => 'ui/pages', 'ab:\x' => 'ab:/x', 'c:relative' => 'c:relative', '' => '', 'phar://c:\x' => 'phar://c:/x', 'C:\Zoë ☕\東京' => 'C:/Zoë ☕/東京',
        ] as $path => $slashed) {
            Assert::same($slashed, Path::slashes($path, '\\'), $path);
            Assert::same($slashed, Path::slashes($slashed, '\\'), 'a second time changes nothing');
            Assert::same($path, Path::slashes($path, '/'), 'elsewhere \\ is a character of a name');
        }
    }

    private function absolute(): void
    {
        foreach (['/app' => true, 'C:\app' => true, 'c:/app' => true, 'app' => false, '' => false, 'C:' => false, 'C:app' => false, './app' => false, '..\app' => false] as $path => $is) {
            Assert::same([$is, $is], [Path::isAbsolute($path, '/'), Path::isAbsolute($path, '\\')], $path);
        }
        Assert::same([false, true], [Path::isAbsolute('\\\\server\share', '/'), Path::isAbsolute('\\\\server\share', '\\')]);
    }

    private function realPaths(): void
    {
        mkdir($this->dir . '/a');
        Assert::same($this->dir, Path::real($this->dir . '/a/..'));
        Assert::same(false, Path::real($this->dir . '/missing'));
        Assert::same($this->dir . '/a', Path::of($this->dir . '/a/../a'));
        Assert::same($this->dir . '/missing', Path::of($this->dir . '/missing'), 'as it was given when it isn\'t there');
    }

    private function moving(): void
    {
        [$from, $to] = [$this->dir . '/from', $this->dir . '/to'];
        file_put_contents($from, 'new');
        file_put_contents($to, 'old');
        Assert::same([true, 'new', false], [Path::move($from, $to), file_get_contents($to), is_file($from)]);
        // What can't become possible isn't waited for, and no warning is left
        error_clear_last();
        $start = microtime(true);
        Assert::same(false, Path::move($from, $to, 500), 'nothing to move');
        file_put_contents($from, 'new');
        mkdir($this->dir . '/folder');
        Assert::same(false, Path::move($from, $this->dir . '/folder', 500), 'a folder is there');
        Assert::true(microtime(true) - $start < 2, 'at once');
        // What can, is tried as often as was said
        $start = microtime(true);
        Assert::same([false, 'new'], [Path::move($from, $this->dir . '/none/to', 4), file_get_contents($from)]);
        Assert::true(microtime(true) - $start >= 0.029, 'three waits between four tries');
        unlink($from);
    }

    private function programs(): void
    {
        foreach (['one', 'two (x86)'] as $folder) {
            mkdir("{$this->dir}/{$folder}");
        }
        foreach (['one/tool', 'two (x86)/tool.exe', 'two (x86)/tool'] as $file) {
            file_put_contents("{$this->dir}/{$file}", '');
            chmod("{$this->dir}/{$file}", 0755);
        }
        mkdir($this->dir . '/one/folder.exe');
        $in = static fn (?string $file): ?string => $file === null ? null : str_replace('\\', '/', $file);
        [$one, $two] = [$this->dir . '/one', $this->dir . '/two (x86)'];
        Assert::same("{$two}/tool.exe", $in(Program::find('tool', "{$one};;\"{$two}\"; {$this->dir}/none", 'Windows')), 'an .exe, in a folder that has quotes around it');
        Assert::same("{$two}/tool.exe", $in(Program::find('tool', "{$two}/;", 'Windows')));
        Assert::same(null, Program::find('folder', $one, 'Windows'), 'a folder is no program');
        Assert::same(null, Program::find('tool', '', 'Windows'));
        if (!Os::WINDOWS) { // (a : is in every path there, and what is executable is known by its name)
            Assert::same("{$one}/tool", Program::find('tool', "/nowhere::{$one}/:{$two}", 'Linux'));
            chmod("{$one}/tool", 0644);
            Assert::same("{$two}/tool", Program::find('tool', "{$one}:{$two}", 'Linux'), 'the first that may be run');
            Assert::same(null, Program::find('tool', $one, 'Linux'));
        }
        Assert::same(null, Program::find('no-such-program-' . bin2hex(random_bytes(4))), 'in the PATH');
    }

    private function phpItself(): void
    {
        Assert::same('/x/php', Program::php(['sapi' => 'cli', 'binary' => '/x/php']));
        Assert::same('/x/php', Program::php(['sapi' => 'cli-server', 'binary' => '/x/php', 'os' => 'Windows']));
        Assert::same('/usr/bin/php', Program::php(['sapi' => 'fpm-fcgi', 'binary' => '/usr/sbin/php-fpm', 'bindir' => '/usr/bin', 'os' => 'Linux']));
        // Windows: PHP_BINDIR is C:\php wherever PHP is
        mkdir($this->dir . '/php/ext', 0777, true);
        file_put_contents($this->dir . '/php/php.exe', '');
        chmod($this->dir . '/php/php.exe', 0755);
        $of = ['os' => 'Windows', 'bindir' => $this->dir . '/none', 'binary' => $this->dir . '/apache/httpd.exe', 'extensions' => 'ext'];
        Assert::same($this->dir . '/php/php.exe', Program::php(['sapi' => 'cgi-fcgi', 'binary' => $this->dir . '/php/php-cgi.exe'] + $of), 'next to php-cgi.exe');
        Assert::same($this->dir . '/php/php.exe', Program::php(['sapi' => 'apache2handler', 'extensions' => $this->dir . '/php/ext'] + $of), 'Apache: above the folder of the extensions');
        Assert::same($this->dir . '/php/php.exe', Program::php(['sapi' => 'apache2handler', 'bindir' => $this->dir . '/php'] + $of));
        $path = getenv('PATH');
        try {
            putenv('PATH=' . $this->dir . '/php');
            Assert::same($this->dir . '/php/php.exe', str_replace('\\', '/', Program::php(['sapi' => 'apache2handler'] + $of)), 'in the PATH');
            putenv('PATH=' . $this->dir);
            Assert::same($this->dir . '/none/php.exe', Program::php(['sapi' => 'apache2handler'] + $of), 'nowhere: an error can say where it was to be');
        } finally {
            putenv("PATH={$path}");
        }
    }

    /** Windows lets two programs listen at one port, so `lyn serve` asks there too whether somebody answers. */
    private function whoAnswersAtAPort(): void
    {
        $answers = new \ReflectionMethod(Application::class, 'answers');
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        Assert::same([true, true], [$answers->invoke(null, '127.0.0.1', $port), $answers->invoke(null, '0.0.0.0', $port)]);
        fclose($server);
        foreach ([$port, (string) HmrBinary::freePort(), '99999', 'http', ''] as $none) {
            Assert::same(false, $answers->invoke(null, '127.0.0.1', $none), "'{$none}'");
        }
    }

    private function aDemosSettings(): void
    {
        $value = new \ReflectionMethod(RemoteDemo::class, 'iniValue');
        foreach ([
            '/tmp/a (1)' => '/tmp/a (1)', 'C:\php\ext\php_intl.dll' => 'C:\php\ext\php_intl.dll', 'C:\Program Files (x86)\ext' => '"C:\\\\Program Files (x86)\\\\ext"', 'C:/Users/RUNNER~1/x' => '"C:/Users/RUNNER~1/x"',
            "C:\\Users\\O'Neil\\x" => "\"C:\\\\Users\\\\O'Neil\\\\x\"",
        ] as $path => $written) {
            Assert::same($written, $value->invoke(null, $path));
            $read = parse_ini_string('it=' . (str_starts_with($path, '/') ? "\"{$path}\"" : $written)); // (PHP puts these quotes there)
            Assert::same($path, $read['it'] ?? null, 'php reads the same path');
        }
        // PHP 8.4 crashed at its start, wherever dom and xmlreader are part of it (Windows, Docker): without XMLReader, and
        // when a class was taken away before one that extends it
        [, $classes] = RemoteDemo::taken();
        Assert::same(false, in_array('XMLReader', $classes, true));
        $at = array_flip($classes);
        foreach ($classes as $class) {
            $parent = get_parent_class($class);
            Assert::true($parent === false || !isset($at[$parent]) || $at[$class] < $at[$parent], "{$class} is taken before {$parent}");
        }
    }
}

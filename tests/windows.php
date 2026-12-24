<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Runtime\Path;

/*
 * Loaded by run.php on Windows only. The tests name files as "{$dir}/ui/Card.lyn" and compare that with what Lyn says,
 * and put paths into PHP and JavaScript source, where a backslash is something else. So their folders are named as
 * Lyn names them, with forward slashes: PHP looks for a function in the namespace of the caller first.
 */

function sys_get_temp_dir(): string
{
    // (the real path: C:\Users\RUNNER~1\... is the short name of a folder, which Lyn's messages don't have)
    return Path::of(\sys_get_temp_dir());
}

function realpath(string $path): string|false
{
    return Path::real($path);
}

function getcwd(): string|false
{
    $cwd = \getcwd();
    return $cwd === false ? false : Path::slashes($cwd);
}

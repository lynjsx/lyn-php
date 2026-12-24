<?php

declare(strict_types=1);

namespace Lyn\Laravel\Console;

use Illuminate\Console\Command;
use Lyn\Cli\Scaffold;
use Lyn\Laravel\LynServiceProvider;
use Lyn\Project;

final class MakeComponentCommand extends Command
{
    protected $signature = 'make:lyn {name : The component, optionally in folders (Cart/LineItem)} {--island : With state and an event handler}';

    protected $description = 'Create a Lyn component';

    public function handle(): int
    {
        $sources = (array) config('lyn.sources', []);
        $dir = array_key_first($sources);
        if ($dir === null) {
            $this->components->error('No source directory is configured in config/lyn.php');
            return self::FAILURE;
        }
        $namespace = is_string($dir) ? $sources[$dir] : null;
        $dir = is_string($dir) ? $dir : (string) $sources[$dir];

        $path = Scaffold::component((string) $this->argument('name'), $dir, $namespace, (bool) $this->option('island'), LynServiceProvider::container(Project::class)->extension());
        $this->components->info(sprintf('Component [%s] created successfully.', str_replace(\Lyn\Runtime\Path::slashes(base_path()) . '/', '', $path)));
        return self::SUCCESS;
    }
}

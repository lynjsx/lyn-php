<?php

declare(strict_types=1);

namespace Lyn\Laravel\Console;

use Illuminate\Console\Command;
use Lyn\Project;
use RuntimeException;

final class ClearCommand extends Command
{
    protected $signature = 'lyn:clear';

    protected $description = 'Remove the compiled Lyn components';

    public function handle(Project $project): int
    {
        try {
            $project->clear();
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());
            return self::FAILURE;
        }
        $this->components->info('Compiled Lyn components cleared successfully.');
        return self::SUCCESS;
    }
}

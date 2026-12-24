<?php

namespace VitisStudio\OfflineSync\Console;

use Illuminate\Console\Command;
use Throwable;
use VitisStudio\OfflineSync\Groups\SyncGroupResolver;
use VitisStudio\OfflineSync\Pull\SyncModels;

class CheckCommand extends Command
{
    protected $signature = 'sync:check';

    protected $description = 'Check that every synced model and the group resolver follow the fail-closed rules';

    public function handle(): int
    {
        $problems = [];

        try {
            $this->laravel->make(SyncGroupResolver::class);
        } catch (Throwable $e) {
            $problems[] = 'The group resolver does not resolve: '.$e->getMessage();
        }

        foreach (SyncModels::configured() as $model) {
            $modelProblems = $model->problems();
            $problems = [...$problems, ...$modelProblems];

            if ($modelProblems === []) {
                $this->components->twoColumnDetail($model->class, '<fg=green>OK</>');
            }
        }

        foreach ($problems as $problem) {
            $this->components->error($problem);
        }

        if ($problems !== []) {
            $this->components->error('The pull refuses to serve until these are fixed.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

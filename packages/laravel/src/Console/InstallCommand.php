<?php

namespace VitisStudio\OfflineSync\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'sync:install {--force : Run the migrations in production without asking}';

    protected $description = 'Publish the offline sync config and create the sync tables';

    public function handle(): int
    {
        $this->call('vendor:publish', ['--tag' => 'offline-sync-config']);

        return $this->call('migrate', ['--force' => $this->option('force')]);
    }
}

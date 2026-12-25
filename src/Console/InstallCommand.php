<?php

namespace VitisStudio\OfflineSync\Console;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use LogicException;
use VitisStudio\OfflineSync\Devices\KeyBlock;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Pull\SyncModels;

/**
 * Publishes the config, creates the sync tables, and caps the keys of every integer-keyed synced
 * model below the device id blocks. It changes nothing on a second run, so it runs again after
 * a model is added.
 */
class InstallCommand extends Command
{
    protected $signature = 'sync:install {--force : Run the migrations in production without asking}';

    protected $description = 'Publish the offline sync config, create the sync tables, and cap integer keys below the device id blocks';

    public function handle(): int
    {
        OfflineSync::driver();

        $this->call('vendor:publish', ['--tag' => 'offline-sync-config']);

        if ($this->call('migrate', ['--force' => $this->option('force')]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        foreach (SyncModels::configured() as $model) {
            if (! $model->integerKey()) {
                continue;
            }

            $instance = new $model->class;

            try {
                OfflineSync::driver($instance->getConnectionName())->capKeys(SyncedTable::of($instance));
                $this->components->info("The keys of {$model->table()} stop at ".KeyBlock::OFFICE_LAST.', below the device id blocks.');
            } catch (LogicException|QueryException $e) {
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}

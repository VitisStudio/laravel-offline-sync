<?php

namespace VitisStudio\OfflineSync\Console;

use Illuminate\Console\Command;
use LogicException;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Pull\SyncModels;

/** Prints the synced models and commands as protocol/schemas/sync-schema.json shapes them. */
class SchemaCommand extends Command
{
    protected $signature = 'sync:schema';

    protected $description = 'Export the synced models, their field policies and load strategies, and the commands as JSON for clients';

    public function handle(): int
    {
        $tables = [];

        foreach (SyncModels::configured() as $model) {
            try {
                $table = SyncedTable::of(new $model->class);
            } catch (LogicException $e) {
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }

            $load = $model->load();
            $tables[$table->table] = [
                'key' => $table->key,
                'fields' => array_map(fn (FieldPolicy $policy) => $policy->value, (new $model->class)->syncFields()),
                'load' => ['strategy' => $load->strategy->value, 'keys' => $load->keys],
            ];
        }

        ksort($tables);
        $commands = array_keys(config('offline-sync.commands', []));
        sort($commands);

        $this->line(json_encode([
            'schema' => (int) config('offline-sync.schema'),
            'tables' => (object) $tables,
            'commands' => $commands,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}

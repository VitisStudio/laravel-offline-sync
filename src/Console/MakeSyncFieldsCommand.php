<?php

namespace VitisStudio\OfflineSync\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use LogicException;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Drivers\TriggerState;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/**
 * protocol.md asks up to three things of a synced table: a string or bigint id primary key, which
 * a migration cannot safely retrofit, a nullable deleted_at when the model soft deletes, and the
 * trigger that logs every write to it. This command writes a migration that adds whichever of
 * the last two is missing or stale.
 */
class MakeSyncFieldsCommand extends Command
{
    protected $signature = 'make:sync-fields {model : The model class, such as App\Models\Pile or Pile}';

    protected $description = 'Create a migration that adds the column and the trigger a synced model table needs';

    /** Postgres types whose values reach PHP and the wire as strings. */
    private const array STRING_KEY_TYPES = ['varchar', 'bpchar', 'text', 'uuid'];

    /** 64-bit integer types, on Postgres and MySQL, wide enough for the ids devices mint from their blocks. */
    private const array INTEGER_KEY_TYPES = ['int8', 'bigint'];

    public function handle(): int
    {
        $class = $this->modelClass($this->argument('model'));

        if ($class === null) {
            $this->components->error("No Eloquent model named [{$this->argument('model')}].");

            return self::FAILURE;
        }

        $model = new $class;
        $table = $model->getTable();
        $keyType = Schema::getColumnType($table, $model->getKeyName());

        if (! in_array($keyType, [...self::STRING_KEY_TYPES, ...self::INTEGER_KEY_TYPES])) {
            $this->components->error("{$table}.{$model->getKeyName()} is {$keyType}. The protocol needs a string id, such as a ULID, or a bigint.");

            return self::FAILURE;
        }

        if (in_array($keyType, self::INTEGER_KEY_TYPES) && $model->getKeyType() !== 'int') {
            $this->components->error("{$table}.{$model->getKeyName()} is {$keyType}, but ".$model::class." has the key type {$model->getKeyType()}.");

            return self::FAILURE;
        }

        try {
            $synced = SyncedTable::of($model);
        } catch (LogicException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $columns = [...$synced->fields, ...array_filter($synced->groups, fn ($value, $name) => is_string($name) && SyncedTable::isColumn($value), ARRAY_FILTER_USE_BOTH), ...array_keys($synced->parents())];
        $missing = array_values(array_unique(array_filter($columns, fn (string $column) => ! Schema::hasColumn($table, $column))));

        if ($missing !== []) {
            $this->components->error("{$table} has no column ".implode(', ', $missing).', which the model syncs.');

            return self::FAILURE;
        }

        foreach ($synced->parents() as $parent) {
            $missing = array_values(array_filter(['id', ...$parent['columns']], fn (string $column) => ! Schema::hasColumn($parent['table'], $column)));

            if ($missing !== []) {
                $this->components->error("{$parent['table']} has no column ".implode(', ', $missing).", which a group of {$table} follows.");

                return self::FAILURE;
            }
        }

        $driver = OfflineSync::driver($model->getConnectionName());
        $addDeletedAt = $synced->deletedAt !== null && ! Schema::hasColumn($table, $synced->deletedAt);

        if (! $addDeletedAt && $driver->triggerState($synced) === TriggerState::Current) {
            $this->components->info("{$table} already has every column the protocol needs and a current sync trigger.");

            return self::SUCCESS;
        }

        $path = database_path('migrations/'.date('Y_m_d_His')."_add_sync_fields_to_{$table}_table.php");
        file_put_contents($path, $this->migration($table, $synced->deletedAt, $addDeletedAt, $driver->triggerSql($synced), $driver->installedTriggerSql($synced) ?? $driver->dropTriggerSql($synced)));

        $this->components->info("Migration [{$path}] created.");

        return self::SUCCESS;
    }

    /** @return class-string<Model>|null */
    private function modelClass(string $name): ?string
    {
        foreach ([$name, 'App\\Models\\'.$name] as $class) {
            if (class_exists($class) && is_subclass_of($class, Model::class)) {
                return $class;
            }
        }

        return null;
    }

    /** The down() restores the trigger the table had before, or drops the new one. */
    private function migration(string $table, ?string $deletedAt, bool $addDeletedAt, string $up, string $down): string
    {
        $addColumn = $addDeletedAt ? "\n        Schema::table('{$table}', fn (Blueprint \$table) => \$table->softDeletes('{$deletedAt}'));\n" : '';
        $dropColumn = $addDeletedAt ? "\n        Schema::table('{$table}', fn (Blueprint \$table) => \$table->dropSoftDeletes('{$deletedAt}'));" : '';

        return strtr(<<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;{BLUEPRINT}
            use Illuminate\Support\Facades\DB;{SCHEMA}

            return new class extends Migration
            {
                public function up(): void
                {{ADD}
                    DB::unprepared(<<<'SQL'
            {UP}
            SQL);
                }

                public function down(): void
                {
                    DB::unprepared(<<<'SQL'
            {DOWN}
            SQL);{DROP}
                }
            };

            PHP, ['{BLUEPRINT}' => $addDeletedAt ? "\nuse Illuminate\\Database\\Schema\\Blueprint;" : '', '{SCHEMA}' => $addDeletedAt ? "\nuse Illuminate\\Support\\Facades\\Schema;" : '', '{ADD}' => $addColumn, '{UP}' => $up, '{DOWN}' => $down, '{DROP}' => $dropColumn]);
    }
}

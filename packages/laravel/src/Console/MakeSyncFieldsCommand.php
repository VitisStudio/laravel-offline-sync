<?php

namespace VitisStudio\OfflineSync\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * protocol.md asks two things of a synced table: a string id primary key, which a migration
 * cannot safely retrofit, and a nullable deleted_at, which this command adds.
 */
class MakeSyncFieldsCommand extends Command
{
    protected $signature = 'make:sync-fields {model : The model class, such as App\Models\Pile or Pile}';

    protected $description = 'Create a migration that adds the columns a synced model table needs';

    /** Postgres types whose values reach PHP and the wire as strings. */
    private const array STRING_KEY_TYPES = ['varchar', 'bpchar', 'text', 'uuid'];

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

        if (! in_array($keyType, self::STRING_KEY_TYPES)) {
            $this->components->error("{$table}.{$model->getKeyName()} is {$keyType}. The protocol needs a string id, such as a ULID.");

            return self::FAILURE;
        }

        $deletedAt = method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : 'deleted_at';

        if (Schema::hasColumn($table, $deletedAt)) {
            $this->components->info("{$table} already has every column the protocol needs.");

            return self::SUCCESS;
        }

        $path = database_path('migrations/'.date('Y_m_d_His')."_add_sync_fields_to_{$table}_table.php");
        file_put_contents($path, $this->migration($table, $deletedAt));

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

    private function migration(string $table, string $deletedAt): string
    {
        return <<<PHP
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::table('{$table}', function (Blueprint \$table) {
                        \$table->softDeletes('{$deletedAt}');
                    });
                }

                public function down(): void
                {
                    Schema::table('{$table}', function (Blueprint \$table) {
                        \$table->dropSoftDeletes('{$deletedAt}');
                    });
                }
            };

            PHP;
    }
}

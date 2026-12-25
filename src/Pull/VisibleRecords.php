<?php

namespace VitisStudio\OfflineSync\Pull;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Pipes\Pull\PullPipes;

/**
 * Loads records the way a user may see them: through the user's groups and the pull pipes. A
 * record's groups come from its newest sync_changes row, never from the model's PHP code.
 */
final class VisibleRecords
{
    /** Ids per query, well under Postgres's limit of 65,535 bound parameters. */
    private const int CHUNK = 1000;

    public function __construct(
        private readonly PullPipes $pipes,
        private readonly PullStore $store,
    ) {}

    /**
     * The rows of the listed records, split into the ones the user can see and the ids of the
     * rest: deleted, filtered out by a pull pipe, or moved out of the user's groups.
     *
     * @param  array<string, list<string>>  $listed  Each listed record's groups from its newest log row, by id.
     * @param  list<string>  $groups  The user's current groups.
     * @return array{upserted: list<array<string, mixed>>, deleted: list<string>}
     */
    public function rows(Authenticatable $user, array $groups, SyncModel $model, array $listed): array
    {
        $table = $model->table();
        $recordGroups = array_filter(
            $listed,
            fn (array $recordGroups) => array_intersect($recordGroups, $groups) !== [],
        );
        $visible = [];

        // PHP turns a numeric string key such as "42" into the integer 42, so every id read back
        // from a key is cast to a string again before it reaches a query or the wire.
        foreach (array_chunk(array_map('strval', array_keys($recordGroups)), self::CHUNK) as $chunk) {
            foreach ($this->pipes->scope($user, $model, self::query($model->class)->whereKey($chunk))->get() as $row) {
                $visible[(string) $row->getKey()] = $row;
            }
        }

        $versions = $this->store->fieldVersions($table, array_map('strval', array_keys($visible)));
        $fields = $model->fields();
        $upserted = $deleted = [];

        foreach (array_keys($listed) as $id) {
            if (isset($visible[$id])) {
                $upserted[] = self::row($visible[$id], $fields, $versions[$id] ?? [], $recordGroups[$id]);
            } else {
                $deleted[] = (string) $id;
            }
        }

        return ['upserted' => $upserted, 'deleted' => $deleted];
    }

    /**
     * The model's rows that devices hold: all of them, but for the soft-deleted rows of a model
     * whose soft delete is the protocol's delete.
     *
     * @param  class-string<Model>  $class
     */
    public static function query(string $class): Builder
    {
        $query = $class::query();

        return SyncedTable::of(new $class)->deletedAt === null ? $query->withoutGlobalScope(SoftDeletingScope::class) : $query;
    }

    /**
     * A row as protocol.md's Rows section shapes it, for a pull, a bootstrap or a load.
     *
     * @param  list<string>  $fields
     * @param  array<string, int>  $versions
     * @param  list<string>  $groups
     * @return array<string, mixed>
     */
    public static function row(Model $row, array $fields, array $versions, array $groups): array
    {
        $attributes = $row->attributesToArray();
        $values = [];

        foreach ($fields as $field) {
            $values[$field] = $attributes[$field] ?? null;
        }

        return [
            'id' => (string) $row->getKey(),
            ...$values,
            '_field_versions' => (object) array_intersect_key($versions, array_flip($fields)),
            '_groups' => array_values($groups),
        ];
    }
}

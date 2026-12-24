<?php

namespace VitisStudio\OfflineSync\Bootstrap;

use Closure;
use Generator;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\StreamedResponse;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Pipes\Pull\PullPipes;
use VitisStudio\OfflineSync\Pull\StreamHead;
use VitisStudio\OfflineSync\Pull\SyncModel;
use VitisStudio\OfflineSync\Pull\VisibleRecords;

/**
 * The line stream of a bootstrap and of a load: one row line per record the user may see, then
 * the end line. Rows load in chunks by key, so memory stays flat however many rows match.
 */
final class RowStream
{
    private const int CHUNK = 1000;

    public function __construct(private readonly PullPipes $pipes) {}

    /**
     * Each part is a model and an optional narrowing of its query, such as one index key.
     *
     * @param  list<array{SyncModel, (Closure(Builder): Builder)|null}>  $parts
     * @param  list<string>  $groups  Only rows in these groups stream.
     */
    public function respond(Authenticatable $user, array $parts, array $groups, StreamHead $head): StreamedResponse
    {
        return response()->stream(function () use ($user, $parts, $groups, $head) {
            foreach ($parts as [$model, $narrow]) {
                foreach ($this->rows($user, $model, $groups, $narrow) as $line) {
                    echo json_encode($line, JSON_THROW_ON_ERROR)."\n";
                }

                flush();
            }

            // The end line comes last, so a stream cut short has none and the client discards it.
            echo json_encode(['cursor' => $head->cursor, 'groups' => $head->groups], JSON_THROW_ON_ERROR)."\n";
        }, 200, ['Content-Type' => 'application/x-ndjson']);
    }

    /**
     * Each row's field versions and groups come from the same statement as its values, so a
     * row never pairs a value with a version from another moment.
     *
     * @param  list<string>  $groups
     * @param  (Closure(Builder): Builder)|null  $narrow
     * @return Generator<array{table: string, row: array<string, mixed>}>
     */
    private function rows(Authenticatable $user, SyncModel $model, array $groups, ?Closure $narrow): Generator
    {
        if ($groups === []) {
            return;
        }

        $table = SyncedTable::of(new $model->class);
        $driver = OfflineSync::driver();
        [$overlap, $bindings] = $driver->rowGroupsOverlap($table, $groups);
        $query = $model->class::query()->whereRaw($overlap, $bindings);
        $query = $this->pipes->scope($user, $model, $narrow === null ? $query : $narrow($query));

        if ($query->getQuery()->columns === null) {
            $query->select("{$table->table}.*");
        }

        [$columns, $columnBindings] = $driver->rowSyncColumns($table);
        $query->selectRaw($columns, $columnBindings);
        $fields = $model->fields();
        $members = $driver->groupMembers($table, $groups, self::CHUNK);
        $rows = $members === null
            ? $query->lazyById(self::CHUNK, "{$table->table}.{$table->key}", $table->key)
            : self::byMembers($query, $members, "{$table->table}.{$table->key}");

        foreach ($rows as $row) {
            $sync = $row->getAttributes();
            $rowGroups = array_values(array_unique(array_filter(json_decode($sync['_sync_groups']), fn ($group) => $group !== null)));

            yield ['table' => $table->table, 'row' => VisibleRecords::row($row, $fields, json_decode($sync['_sync_field_versions'], true), $rowGroups)];
        }
    }

    /**
     * The query's rows among each chunk of member keys, one statement per chunk.
     *
     * @param  iterable<list<string>>  $members
     * @return Generator<Model>
     */
    private static function byMembers(Builder $query, iterable $members, string $key): Generator
    {
        foreach ($members as $keys) {
            yield from (clone $query)->whereIn($key, $keys)->orderBy($key)->get();
        }
    }
}

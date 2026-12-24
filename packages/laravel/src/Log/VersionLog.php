<?php

namespace VitisStudio\OfflineSync\Log;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Enums\ChangeOperation;
use VitisStudio\OfflineSync\Protocol;

/**
 * Appends every write of synced data to sync_changes and sync_field_versions, under the
 * advisory lock that makes version order equal commit order.
 */
final class VersionLog
{
    /**
     * The transaction level at which each connection took the lock in its open transaction.
     *
     * @var array<string, int>
     */
    private array $lockedAt = [];

    /**
     * Runs the callback in a transaction that holds the lock. Outside a transaction, the lock is
     * the transaction's first statement. Inside one, the lock is taken now, once per transaction,
     * and the callback runs in a savepoint, so a failure between a row and its log entry undoes
     * both. An app transaction that writes other rows before its first synced write should itself
     * start here, so that the lock comes before its row locks.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function transaction(Closure $callback, ?string $connection = null): mixed
    {
        $db = DB::connection($connection);

        if ($db->transactionLevel() > 0) {
            $this->lock($db);

            return $db->transaction($callback);
        }

        return $db->transaction(function () use ($db, $callback) {
            $this->lock($db);

            return $callback();
        });
    }

    /**
     * Updates every row the query matches, as one write per row, without model events.
     *
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $values
     */
    public function bulkUpdate(Builder $query, array $values): int
    {
        $model = $query->getModel();

        if (! in_array(Syncable::class, class_uses_recursive($model))) {
            throw new LogicException($model::class.' does not use '.Syncable::class.'.');
        }

        return $this->transaction(function () use ($query, $model, $values) {
            $before = $query->get()->keyBy(fn (Model $row) => $row->getKey());

            if ($before->isEmpty()) {
                return 0;
            }

            $updated = $model->newQueryWithoutScopes()->whereKey($before->keys()->all())->update($values);
            $written = array_map(fn (string $column) => Str::afterLast($column, '.'), array_keys($values));
            $fields = array_values(array_intersect(array_keys($model->syncFields()), $written));

            foreach ($model->newQueryWithoutScopes()->whereKey($before->keys()->all())->get() as $row) {
                $groups = [...$row->syncGroups(), ...$before[$row->getKey()]->syncGroups()];

                $this->record($row, ChangeOperation::Update, $fields, $groups);
            }

            return $updated;
        }, $model->getConnectionName());
    }

    /**
     * Appends one change of the model's row and gives each written field the change's version.
     *
     * @param  list<string>  $fields
     * @param  list<string>  $groups
     */
    public function record(Model $model, ChangeOperation $op, array $fields, array $groups): int
    {
        $groups = array_values(array_unique($groups));

        if ($groups === []) {
            throw new LogicException($model::class.'::syncGroups() returned no groups for record '.$model->getKey().'.');
        }

        $db = $model->getConnection();

        // A write that skipped save(), such as increment(), may reach here outside a transaction.
        if ($db->transactionLevel() === 0) {
            return $this->transaction(fn () => $this->record($model, $op, $fields, $groups), $db->getName());
        }

        $this->lock($db);

        $table = $model->getTable();
        $id = (string) $model->getKey();
        $groupList = implode(', ', array_fill(0, count($groups), '?::text'));
        $fieldList = implode(', ', array_fill(0, count($fields), '?::text'));

        return (int) $db->selectOne(<<<SQL
            WITH change AS (
                INSERT INTO sync_changes (table_name, record_id, op, groups)
                VALUES (?, ?, ?, ARRAY[{$groupList}]::text[])
                RETURNING version
            ), fields AS (
                INSERT INTO sync_field_versions (table_name, record_id, field, version)
                SELECT ?, ?, field, change.version FROM change, unnest(ARRAY[{$fieldList}]::text[]) AS field
                ON CONFLICT (table_name, record_id, field) DO UPDATE SET version = excluded.version
            )
            SELECT version FROM change
            SQL, [$table, $id, $op->value, ...$groups, $table, $id, ...$fields])->version;
    }

    /**
     * Forgets a connection's lock when Postgres has released it: a new outermost transaction
     * never holds it, and rolling back below the level that took it releases it.
     */
    public function forgetReleasedLock(TransactionBeginning|TransactionRolledBack $event): void
    {
        $level = $event->connection->transactionLevel();
        $lockedAt = $this->lockedAt[$event->connectionName] ?? null;

        $released = $event instanceof TransactionBeginning ? $level === 1 : $level < $lockedAt;

        if ($lockedAt !== null && $released) {
            unset($this->lockedAt[$event->connectionName]);
        }
    }

    private function lock(Connection $db): void
    {
        if (isset($this->lockedAt[$db->getName()])) {
            return;
        }

        $db->statement('SELECT pg_advisory_xact_lock(?)', [Protocol::LOCK_KEY]);

        $this->lockedAt[$db->getName()] = $db->transactionLevel();
    }
}

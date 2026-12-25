<?php

namespace VitisStudio\OfflineSync\Push;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Commands\CommandRunner;
use VitisStudio\OfflineSync\Devices\Device;
use VitisStudio\OfflineSync\Devices\KeyBlock;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Enums\ChangeOperation;
use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Enums\Outcome;
use VitisStudio\OfflineSync\Enums\RejectionReason;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Merge\FieldDecision;
use VitisStudio\OfflineSync\Merge\FieldMerge;
use VitisStudio\OfflineSync\Pipes\Pull\PullPipes;
use VitisStudio\OfflineSync\Pipes\Push\PushPipes;
use VitisStudio\OfflineSync\Pipes\Push\PushRecord;
use VitisStudio\OfflineSync\Pipes\Push\PushRefusal;
use VitisStudio\OfflineSync\Pull\PullStore;
use VitisStudio\OfflineSync\Pull\SyncModel;
use VitisStudio\OfflineSync\Pull\SyncModels;

/**
 * The core of a push: load, pipes, field merge, persist, log and outcome, in one transaction,
 * in that order for every change. A pipe cannot skip a step. Only an infrastructure error
 * escapes, and it fails the whole push, so a push commits all of its outcomes or none.
 */
final class Pusher
{
    /** Ids per query, well under Postgres's limit of 65,535 bound parameters. */
    private const int CHUNK = 1000;

    public function __construct(
        private readonly PullPipes $pullPipes,
        private readonly PushPipes $pushPipes,
        private readonly PullStore $pullStore,
        private readonly PushStore $store,
        private readonly CommandRunner $commands,
    ) {}

    /**
     * @param  list<string>  $groups  The user's current groups.
     * @param  ?Device  $device  The registered device that pushes, whose block a new integer id must lie in.
     * @return array{changes: list<array<string, mixed>>, commands: list<array<string, mixed>>} One result for each change and each command, in request order.
     */
    public function push(Authenticatable $user, array $groups, SyncModels $models, PushRequest $push, ?Device $device): array
    {
        return $this->store->transaction(function () use ($user, $groups, $models, $push, $device) {
            $userId = (string) $user->getAuthIdentifier();
            $stored = $this->store->stored($this->keys($push->changes), $userId);
            [$rows, $existing, $gone, $versions] = $this->lock($user, $groups, $models, $push->changes);
            $drafts = [];

            foreach ($push->changes as $change) {
                $draft = new ChangeDraft($change);
                $drafts[] = $this->resolve($draft, $user, $groups, $models, $device, $stored, $rows[$change->table][$change->id] ?? null, isset($existing[$change->table][$change->id]), isset($gone[$change->table][$change->id]), $versions[$change->table][$change->id] ?? []);
            }

            $commands = $this->commands->run($user, $push->device, $push->commands);

            // Every write to a synced table is done. From here the transaction holds the sync lock.
            $this->store->logNow();
            $this->version($drafts);

            $this->store->store(array_merge(...array_map(fn (ChangeDraft $draft) => $draft->newOutcomes(), $drafts)), $userId, $push->device);

            return ['changes' => array_map(fn (ChangeDraft $draft) => $draft->response(), $drafts), 'commands' => $commands];
        });
    }

    /**
     * @param  list<PushedChange>  $changes
     * @return list<OutcomeKey>
     */
    private function keys(array $changes): array
    {
        $keys = [];

        foreach ($changes as $change) {
            $keys[] = $change->recordKey();

            foreach (array_keys($change->fields) as $field) {
                $keys[] = $change->fieldKey($field);
            }
        }

        return $keys;
    }

    /**
     * Locks every pushed row that the user can see, in key order, so two pushes lock shared rows
     * in the same order. A field's version changes only in a transaction that writes its row,
     * and every write that committed before the lock has its versions once rowsLocked() returns,
     * so the versions read after it hold until the commit.
     *
     * Of the ids the user cannot see, it also finds the ones that exist outside the user's scope,
     * and the ones deleted for good whose last stored groups share one with the user's.
     *
     * @param  list<string>  $groups
     * @param  list<PushedChange>  $changes
     * @return array{array<string, array<string, Model>>, array<string, array<string, true>>, array<string, array<string, true>>, array<string, array<string, array<string, int>>>}
     */
    private function lock(Authenticatable $user, array $groups, SyncModels $models, array $changes): array
    {
        $ids = $edits = [];

        foreach ($changes as $change) {
            // An id that the table's key cannot hold is refused before any query reads it.
            if (($model = $models->find($change->table)) !== null && $model->integerKey() && ! self::isIntegerId($change->id)) {
                continue;
            }

            $ids[$change->table][] = $change->id;

            if ($change->op !== ChangeOperation::Create) {
                $edits[$change->table][] = $change->id;
            }
        }

        $rows = $existing = $gone = $versions = [];

        foreach (array_intersect_key($ids, array_flip($models->tables())) as $table => $tableIds) {
            $model = $models->forTable($table);

            foreach (array_chunk($tableIds, self::CHUNK) as $chunk) {
                $query = $this->visible($user, $groups, $model);
                $locked = $query->whereKey($chunk)->orderBy($query->getModel()->getQualifiedKeyName())->lockForUpdate()->get();

                foreach ($locked as $row) {
                    $rows[$table][(string) $row->getKey()] = $row;
                }
            }

            // A change to an id that exists outside the user's scope must not learn that it exists.
            $hidden = array_values(array_diff(array_unique($tableIds), array_keys($rows[$table] ?? [])));

            foreach (array_chunk($hidden, self::CHUNK) as $chunk) {
                foreach ($model->class::query()->withoutGlobalScope(SoftDeletingScope::class)->whereKey($chunk)->pluck((new $model->class)->getKeyName()) as $id) {
                    $existing[$table][(string) $id] = true;
                }
            }

            // sync_record_groups keeps a deleted record's last groups, so an edit of a row deleted
            // for good is told apart from an id the user never had.
            [$overlap, $bindings] = OfflineSync::driver()->groupsOverlap('groups', $groups);

            $missing = array_values(array_diff(array_intersect($hidden, $edits[$table] ?? []), array_keys($existing[$table] ?? [])));

            foreach (array_chunk($missing, self::CHUNK) as $chunk) {
                foreach (DB::table('sync_record_groups')->where('table_name', $table)->whereIn('record_id', $chunk)->whereRaw($overlap, $bindings)->pluck('record_id') as $id) {
                    $gone[$table][(string) $id] = true;
                }
            }
        }

        $this->store->rowsLocked();

        foreach (array_intersect_key($ids, array_flip($models->tables())) as $table => $tableIds) {
            $versions[$table] = $this->pullStore->fieldVersions($table, array_map('strval', array_keys($rows[$table] ?? [])));
        }

        return [$rows, $existing, $gone, $versions];
    }

    /**
     * The model's rows that the user can see: in the user's groups, as the row's trigger computes
     * them, and through the pull pipes. Soft-deleted rows count, so a delete is told apart from
     * an id the user may not touch.
     *
     * @param  list<string>  $groups
     */
    private function visible(Authenticatable $user, array $groups, SyncModel $model): Builder
    {
        [$condition, $bindings] = OfflineSync::driver()->rowGroupsOverlap(SyncedTable::of(new $model->class), $groups);

        return $this->pullPipes->scope($user, $model, $model->class::query()->withoutGlobalScope(SoftDeletingScope::class)->whereRaw($condition, $bindings));
    }

    /**
     * @param  list<string>  $groups
     * @param  array<string, array<string, mixed>>  $stored
     * @param  bool  $gone  Whether the row was deleted for good while it was in the user's groups.
     * @param  array<string, int>  $versions  The row's field versions.
     */
    private function resolve(ChangeDraft $draft, Authenticatable $user, array $groups, SyncModels $models, ?Device $device, array $stored, ?Model $row, bool $existsElsewhere, bool $gone, array $versions): ChangeDraft
    {
        $change = $draft->change;

        if (isset($stored[$change->recordKey()->id()])) {
            $draft->record = $stored[$change->recordKey()->id()];
            $draft->recordStored = true;

            return $draft;
        }

        if (! in_array($change->table, $models->tables(), true)) {
            return $draft->refuse(RejectionReason::Validation, "{$change->table} is not a synced table.");
        }

        foreach (array_keys($change->fields) as $field) {
            if (isset($stored[$change->fieldKey($field)->id()])) {
                $draft->fields[$field] = $stored[$change->fieldKey($field)->id()];
                $draft->storedFields[$field] = true;
            }
        }

        // A resend of field results gets them back and changes nothing, whatever happened since,
        // even after the device registered again and its old block no longer passes the key check.
        if ($change->fields !== [] && count($draft->storedFields) === count($change->fields)) {
            return $draft;
        }

        $model = $models->forTable($change->table);

        if ($message = self::keyRefusal($change, $model, $device)) {
            return $draft->refuse(RejectionReason::Validation, $message);
        }

        return match ($change->op) {
            ChangeOperation::Delete => $this->delete($draft, $user, $model, $row, $gone),
            ChangeOperation::Update => $this->update($draft, $user, $groups, $model, $row, $gone, $versions),
            ChangeOperation::Create => $this->create($draft, $user, $groups, $model, $row, $existsElsewhere),
        };
    }

    private function delete(ChangeDraft $draft, Authenticatable $user, SyncModel $model, ?Model $row, bool $gone): ChangeDraft
    {
        if ($gone || ($row !== null && self::trashed($row))) {
            return $draft->applied();
        }

        if ($row === null) {
            return $draft->refuse(RejectionReason::OutOfScope);
        }

        $record = $this->pushPipes->run($model, new PushRecord($user, $model->class, ChangeOperation::Delete, $draft->change->id, $row, []));

        if ($record instanceof PushRefusal) {
            return $draft->refuse($record->reason, $record->message);
        }

        $row->delete();

        return $draft->applied();
    }

    /**
     * @param  list<string>  $groups
     * @param  array<string, int>  $versions
     */
    private function update(ChangeDraft $draft, Authenticatable $user, array $groups, SyncModel $model, ?Model $row, bool $gone, array $versions): ChangeDraft
    {
        if ($gone || ($row !== null && self::deletedOnServer($row))) {
            return $draft->refuse(RejectionReason::DeletedOnServer);
        }

        if ($row === null) {
            return $draft->refuse(RejectionReason::OutOfScope);
        }

        $change = $draft->change;
        $policies = $row->syncFields();
        $server = $row->attributesToArray();
        $pending = array_diff_key($change->fields, $draft->storedFields);
        $record = $this->pushPipes->run($model, new PushRecord($user, $model->class, ChangeOperation::Update, $change->id, $row, $this->values($pending, $policies)));

        if ($record instanceof PushRefusal) {
            $serverFields = [];

            foreach (array_keys(array_intersect_key($change->fields, $policies)) as $field) {
                $serverFields[$field] = ['value' => $server[$field] ?? null, 'version' => $versions[$field] ?? 0];
            }

            return $draft->refuse($record->reason, $record->message, $serverFields);
        }

        $writes = [];

        foreach ($pending as $field => $pushed) {
            if (! isset($policies[$field])) {
                $draft->fields[$field] = self::notSynced($field, $model);

                continue;
            }

            $current = $versions[$field] ?? 0;
            $decision = FieldMerge::update($policies[$field], $pushed->base, $current);

            $draft->fields[$field] = match ($decision->reason) {
                RejectionReason::FieldConflict => ['outcome' => Outcome::Rejected->value, 'reason' => $decision->reason->value, 'server_value' => $server[$field] ?? null, 'server_version' => $current],
                RejectionReason::Validation => ['outcome' => Outcome::Rejected->value, 'reason' => $decision->reason->value, 'server_value' => $server[$field] ?? null, 'server_version' => $current, 'message' => "The base version {$pushed->base} is newer than the field's version {$current}."],
                default => $this->written($draft, $decision, $field, $pushed->value, $record->values[$field], $writes),
            };
        }

        if ($writes !== [] && $refusal = $this->write($user, $groups, $model, $row->forceFill($writes))) {
            return $draft->refuse(...$refusal);
        }

        $draft->row = $row;

        return $draft;
    }

    /** @param  list<string>  $groups */
    private function create(ChangeDraft $draft, Authenticatable $user, array $groups, SyncModel $model, ?Model $row, bool $existsElsewhere): ChangeDraft
    {
        if ($row !== null) {
            return $draft->refuse(RejectionReason::Validation, 'A record with this id already exists.');
        }

        if ($existsElsewhere) {
            return $draft->refuse(RejectionReason::OutOfScope);
        }

        $change = $draft->change;
        $new = new $model->class;
        $policies = $new->syncFields();
        $record = $this->pushPipes->run($model, new PushRecord($user, $model->class, ChangeOperation::Create, $change->id, null, $this->values($change->fields, $policies)));

        if ($record instanceof PushRefusal) {
            return $draft->refuse($record->reason, $record->message);
        }

        $writes = [];

        foreach (array_diff_key($change->fields, $draft->storedFields) as $field => $pushed) {
            $draft->fields[$field] = isset($policies[$field])
                ? $this->written($draft, FieldMerge::create($policies[$field]), $field, $pushed->value, $record->values[$field], $writes)
                : self::notSynced($field, $model);
        }

        // A change in which every field is rejected writes nothing.
        if (count(array_filter($draft->fields, fn (array $result) => $result['outcome'] !== Outcome::Rejected->value)) === 0) {
            return $draft;
        }

        if ($refusal = $this->write($user, $groups, $model, $new->forceFill([$new->getKeyName() => $change->id, ...$writes]))) {
            return $draft->refuse(...$refusal);
        }

        // An overridden field keeps the server's value, which for a new row is its column default.
        $draft->row = $draft->stamp === [] ? $new : $new->refresh();

        return $draft;
    }

    /**
     * The result of a field that the merge did not refuse. An applied or merged value is
     * written, as the pipes left it. A value that a pipe changed, and a field whose policy keeps
     * the server's value, is overridden, and it takes the record's new version all the same.
     *
     * @param  array<string, mixed>  $writes
     * @return array<string, mixed>
     */
    private function written(ChangeDraft $draft, FieldDecision $decision, string $field, mixed $pushed, mixed $piped, array &$writes): array
    {
        $outcome = $decision->outcome;

        if ($decision->writes()) {
            $writes[$field] = $piped;
            $outcome = $piped === $pushed ? $outcome : Outcome::Overridden;
        }

        if ($outcome === Outcome::Overridden) {
            $draft->stamp[] = $field;

            return ['outcome' => $outcome->value, 'version' => null, 'server_value' => null];
        }

        return ['outcome' => $outcome->value, 'version' => null];
    }

    /**
     * Saves the row in a savepoint, then checks that the user can still see it. A write that the
     * database refuses for its data, or that moves the row out of the user's scope, rolls back
     * alone and refuses only its record. Any other database error fails the push.
     *
     * @param  list<string>  $groups
     * @return array{RejectionReason, string}|null The record's refusal, null when the write stands.
     */
    private function write(Authenticatable $user, array $groups, SyncModel $model, Model $row): ?array
    {
        try {
            DB::transaction(function () use ($user, $groups, $model, $row) {
                $row->save();

                if (! $this->visible($user, $groups, $model)->whereKey($row->getKey())->exists()) {
                    throw new WriteLeavesScope;
                }
            });
        } catch (WriteLeavesScope) {
            return [RejectionReason::OutOfScope, 'The change would move the record out of your sync groups.'];
        } catch (QueryException $e) {
            $state = (string) $e->getCode();

            if (! str_starts_with($state, '22') && ! str_starts_with($state, '23')) {
                throw $e;
            }

            return [RejectionReason::Validation, "The database refused the record (SQLSTATE {$state})."];
        }

        return null;
    }

    /**
     * Gives each overridden field its record's version from this transaction, or logs a new
     * change for a record that wrote no column, then fills every version from the field
     * versions as they stand under the sync lock.
     *
     * @param  list<ChangeDraft>  $drafts
     */
    private function version(array $drafts): void
    {
        $own = $this->store->ownVersions();
        $written = [];

        foreach ($drafts as $draft) {
            if ($draft->row === null) {
                continue;
            }

            $table = $draft->change->table;
            $id = $draft->change->id;
            $written[$table][] = $id;

            if ($draft->stamp === []) {
                continue;
            }

            if (isset($own[$table][$id])) {
                $this->store->stampFields($table, $id, $draft->stamp, $own[$table][$id]);
            } else {
                $this->store->logFields($table, $id, OfflineSync::driver()->rowGroups(SyncedTable::of($draft->row), $id), $draft->stamp);
            }
        }

        $versions = [];

        foreach ($written as $table => $ids) {
            $versions[$table] = $this->pullStore->fieldVersions($table, $ids);
        }

        foreach ($drafts as $draft) {
            if ($draft->row === null) {
                continue;
            }

            $server = $draft->row->attributesToArray();

            foreach ($draft->fields as $field => $result) {
                if (isset($draft->storedFields[$field]) || ! array_key_exists('version', $result)) {
                    continue;
                }

                $draft->fields[$field]['version'] = $versions[$draft->change->table][$draft->change->id][$field] ?? 0;

                if ($result['outcome'] === Outcome::Overridden->value) {
                    $draft->fields[$field]['server_value'] = $server[$field] ?? null;
                }
            }
        }
    }

    /**
     * The pushed value of each synced field, for the pipes.
     *
     * @param  array<string, PushedField>  $fields
     * @param  array<string, FieldPolicy>  $policies
     * @return array<string, mixed>
     */
    private function values(array $fields, array $policies): array
    {
        return array_map(fn (PushedField $field) => $field->value, array_intersect_key($fields, $policies));
    }

    /**
     * Why the change's id or operation is refused before its record is read: a command-only
     * table takes no pushed create or delete, an integer key is a decimal integer, and a new
     * integer id lies in the pushing device's block.
     */
    private static function keyRefusal(PushedChange $change, SyncModel $model, ?Device $device): ?string
    {
        if ($change->op !== ChangeOperation::Update && $model->commandOnly()) {
            return "{$change->table} records are created and deleted only through commands.";
        }

        if (! $model->integerKey()) {
            return null;
        }

        if (! self::isIntegerId($change->id)) {
            return "A {$change->table} id is a decimal integer.";
        }

        if ($change->op === ChangeOperation::Create && ($device === null || ! KeyBlock::owns($device, $change->id))) {
            return 'A new id must come from the id block of the device that pushes it.';
        }

        return null;
    }

    /** A positive decimal integer with no leading zero that fits in a bigint. */
    private static function isIntegerId(string $id): bool
    {
        return preg_match('/^[1-9][0-9]{0,18}$/', $id) === 1 && (strlen($id) < 19 || strcmp($id, (string) PHP_INT_MAX) <= 0);
    }

    private static function trashed(Model $row): bool
    {
        return method_exists($row, 'trashed') && $row->trashed();
    }

    /** Whether an edit of the row gets deleted_on_server. A model that keeps its soft-deleted rows as rows takes edits of them. */
    private static function deletedOnServer(Model $row): bool
    {
        return SyncedTable::of($row)->deletedAt !== null && self::trashed($row);
    }

    /** @return array<string, mixed> */
    private static function notSynced(string $field, SyncModel $model): array
    {
        return ['outcome' => Outcome::Rejected->value, 'reason' => RejectionReason::Validation->value, 'message' => "{$field} is not a synced field of {$model->table()}."];
    }
}

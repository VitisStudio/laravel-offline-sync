<?php

namespace VitisStudio\OfflineSync\Drivers;

use Closure;
use VitisStudio\OfflineSync\Commands\CommandStore;
use VitisStudio\OfflineSync\Nudge\ChangeFeed;
use VitisStudio\OfflineSync\Nudge\NudgeStore;
use VitisStudio\OfflineSync\Pull\PullStore;
use VitisStudio\OfflineSync\Push\PushStore;

/**
 * Everything about the version log that depends on the database. The app's writes never call
 * the driver: a driver logs them in the database itself, so no write path can skip the log,
 * and the driver alone decides when a change gets its version.
 */
interface SyncDriver
{
    /** The sync tables and the shared functions that every synced table's trigger calls. */
    public function installSql(): string;

    public function uninstallSql(): string;

    /** Creates the table's trigger, or brings an existing one up to date with the model. */
    public function triggerSql(SyncedTable $table): string;

    public function dropTriggerSql(SyncedTable $table): string;

    /** SQL that recreates the trigger as the database holds it now, or null when it has none. */
    public function installedTriggerSql(SyncedTable $table): ?string;

    public function triggerState(SyncedTable $table): TriggerState;

    /**
     * The groups of one stored row, computed as its trigger computes them.
     *
     * @return list<string>
     */
    public function rowGroups(SyncedTable $table, int|string $id): array;

    /** The column type that stores a change's groups. */
    public function groupsColumnType(): string;

    /**
     * A condition, with its bindings, that holds when the groups in $column share one with $groups.
     *
     * @param  list<string>  $groups
     * @return array{string, list<string>}
     */
    public function groupsOverlap(string $column, array $groups): array;

    /**
     * A condition, with its bindings, that holds when a row of the table, as stored now, shares
     * a group with $groups. Its groups come from the same SQL as its trigger's.
     *
     * @param  list<string>  $groups
     * @return array{string, list<string>}
     */
    public function rowGroupsOverlap(SyncedTable $table, array $groups): array;

    /**
     * Select expressions, with their bindings, that read each row of the table with its sync
     * state in the same statement: `_sync_field_versions`, a JSON object of field to version,
     * and `_sync_groups`, a JSON array of its groups as its trigger computes them.
     *
     * @return array{string, list<string>}
     */
    public function rowSyncColumns(SyncedTable $table): array;

    /**
     * The keys of the table's records whose groups share one with $groups, in chunks of at most
     * $size in byte order, read from an index of each record's current groups, so the cost follows
     * the records found and not the size of the table. The caller still checks each row's own
     * groups.
     *
     * @param  list<string>  $groups
     * @return iterable<list<string>>
     */
    public function groupMembers(SyncedTable $table, array $groups, int $size): iterable;

    /**
     * Runs the callback in a transaction that writes versions in order with the log, for a
     * write that takes a version without a synced table's trigger, such as a group change.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function transaction(Closure $callback): mixed;

    /**
     * Runs after an Eloquent write to a synced model, once the write's transaction commits. A
     * driver that versions every write by itself does nothing here.
     */
    public function written(): void;

    /** Opens a feed that wakes on each commit that logs a change or changes a user's groups. */
    public function changeFeed(): ChangeFeed;

    public function pullStore(): PullStore;

    public function pushStore(): PushStore;

    public function nudgeStore(): NudgeStore;

    public function commandStore(): CommandStore;

    /**
     * Stops the table's own integer keys below the first device block, KeyBlock::OFFICE_LAST, so
     * an insert that takes its id from the database fails there instead of taking a device's id.
     * Running it again changes nothing.
     */
    public function capKeys(SyncedTable $table): void;

    /** Whether capKeys() has capped the table's keys. */
    public function keysCapped(SyncedTable $table): bool;
}

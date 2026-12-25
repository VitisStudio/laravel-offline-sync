<?php

namespace VitisStudio\OfflineSync\Push;

use Closure;

/** The database statements of the push. The sync driver picks the implementation. */
interface PushStore
{
    /**
     * Runs the whole push in one transaction.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function transaction(Closure $callback): mixed;

    /**
     * The stored result of each key that sync_mutations holds for this user, by OutcomeKey::id().
     * Another user's outcome under the same key is never returned.
     *
     * @param  list<OutcomeKey>  $keys
     * @return array<string, array<string, mixed>>
     */
    public function stored(array $keys, string $userId): array;

    /**
     * Stores each new outcome under its key and the user. A duplicate fails the push.
     *
     * @param  list<array{OutcomeKey, array<string, mixed>}>  $outcomes
     */
    public function store(array $outcomes, string $userId, string $deviceId): void;

    /**
     * Runs after the push has locked its rows and before it reads their field versions, so every
     * write to those rows that has committed has its field versions by then.
     */
    public function rowsLocked(): void;

    /**
     * Versions the transaction's own writes now and holds the sync lock to the end of the
     * transaction. Call it only after the transaction's last write to a synced table.
     */
    public function logNow(): void;

    /**
     * The version of each record that this transaction logged, by table and id. A version that
     * another writer drew never appears here.
     *
     * @return array<string, array<string, int>>
     */
    public function ownVersions(): array;

    /**
     * Gives the fields the version of their record's change in this transaction.
     *
     * @param  list<string>  $fields
     */
    public function stampFields(string $table, string $id, array $fields, int $version): void;

    /**
     * Logs an update that wrote no column, for fields that keep the server's value but take a
     * new version. The caller holds the sync lock, and the fields have their version on return.
     *
     * @param  list<string>  $groups
     * @param  list<string>  $fields
     */
    public function logFields(string $table, string $id, array $groups, array $fields): void;
}

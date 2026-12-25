<?php

namespace VitisStudio\OfflineSync\Push;

use Closure;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Protocol;
use VitisStudio\OfflineSync\Pull\PostgresPullStore;

/**
 * Every Postgres-specific statement of the push, in one place, so that another database driver
 * can replace this class without touching the push itself.
 */
final class PostgresPushStore implements PushStore
{
    /** Rows per insert, well under Postgres's limit of 65,535 bound parameters. */
    private const int CHUNK = 1000;

    public function transaction(Closure $callback): mixed
    {
        return DB::transaction($callback);
    }

    /**
     * The stored result of each key that sync_mutations holds for this user, by OutcomeKey::id().
     *
     * @param  list<OutcomeKey>  $keys
     * @return array<string, array<string, mixed>>
     */
    public function stored(array $keys, string $userId): array
    {
        $wanted = $ids = [];

        foreach ($keys as $key) {
            $wanted[$key->id()] = true;
            $ids[$key->table][$key->id] = true;
        }

        $stored = [];

        foreach ($ids as $table => $records) {
            foreach (array_chunk(array_keys($records), self::CHUNK) as $chunk) {
                $rows = DB::select(
                    'SELECT record_id, op, field, base, value_hash, result FROM sync_mutations WHERE table_name = ? AND record_id = ANY(?::text[]) AND user_id = ?',
                    [$table, PostgresPullStore::textArray(array_map('strval', $chunk)), $userId],
                );

                foreach ($rows as $row) {
                    $id = json_encode([$table, $row->record_id, $row->op, $row->field, $row->base === null ? null : (int) $row->base, $row->value_hash]);

                    if (isset($wanted[$id])) {
                        $stored[$id] = self::wireOrder(json_decode($row->result, true));
                    }
                }
            }
        }

        return $stored;
    }

    /**
     * jsonb keeps an object's keys in its own order, so a stored result goes back to the order
     * the push first sent, and a resend answers byte for byte as the lost response did.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private static function wireOrder(array $result): array
    {
        return array_replace(array_intersect_key(array_flip(['outcome', 'reason', 'version', 'server_value', 'server_version', 'message', 'server_fields']), $result), $result);
    }

    /**
     * Stores each new outcome under its key and the user. The unique index on both makes a
     * duplicate fail the push, so two overlapping sends of one change can never store two outcomes.
     *
     * @param  list<array{OutcomeKey, array<string, mixed>}>  $outcomes
     */
    public function store(array $outcomes, string $userId, string $deviceId): void
    {
        foreach (array_chunk($outcomes, self::CHUNK) as $chunk) {
            DB::table('sync_mutations')->insert(array_map(fn (array $outcome) => [
                'table_name' => $outcome[0]->table,
                'record_id' => $outcome[0]->id,
                'op' => $outcome[0]->op->value,
                'field' => $outcome[0]->field,
                'base' => $outcome[0]->base,
                'value_hash' => $outcome[0]->valueHash,
                'outcome' => $outcome[1]['outcome'],
                'reason' => $outcome[1]['reason'] ?? null,
                'result' => json_encode($outcome[1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
                'user_id' => $userId,
                'device_id' => $deviceId,
            ], $chunk));
        }
    }

    /** Postgres versions a write at its commit, so a locked row's field versions are already current. */
    public function rowsLocked(): void {}

    /**
     * Runs the log triggers that the transaction's writes queued, now instead of at commit, and
     * holds the sync lock to the end of the transaction. Call it only after the transaction's
     * last write to a synced table: from here no committing writer can draw a version or write
     * a field version, so the versions read before the commit are this transaction's own.
     */
    public function logNow(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SELECT pg_advisory_xact_lock(?)', [Protocol::LOCK_KEY]);
    }

    /**
     * The version of each record that this transaction logged, by table and id, read by the
     * transaction's own id, so a version that another writer drew can never appear here.
     *
     * @return array<string, array<string, int>>
     */
    public function ownVersions(): array
    {
        $versions = [];

        $rows = DB::select('SELECT table_name, record_id, max(version) AS version FROM sync_changes WHERE xact_id = pg_current_xact_id() GROUP BY table_name, record_id');

        foreach ($rows as $row) {
            $versions[$row->table_name][$row->record_id] = (int) $row->version;
        }

        return $versions;
    }

    /**
     * Gives the fields the version of their record's change in this transaction.
     *
     * @param  list<string>  $fields
     */
    public function stampFields(string $table, string $id, array $fields, int $version): void
    {
        DB::insert(
            'INSERT INTO sync_field_versions (table_name, record_id, field, version) SELECT ?, ?, unnest(?::text[]), ?
            ON CONFLICT (table_name, record_id, field) DO UPDATE SET version = excluded.version',
            [$table, $id, PostgresPullStore::textArray($fields), $version],
        );
    }

    /**
     * Logs an update that wrote no column, for fields that keep the server's value but take a
     * new version, so the next pull corrects the device. The caller holds the sync lock.
     *
     * @param  list<string>  $groups
     * @param  list<string>  $fields
     */
    public function logFields(string $table, string $id, array $groups, array $fields): void
    {
        DB::statement(
            "SELECT sync_log_change(?, ?, 'update', ?::text[], ?::text[])",
            [$table, $id, PostgresPullStore::textArray($groups), PostgresPullStore::textArray($fields)],
        );
    }
}

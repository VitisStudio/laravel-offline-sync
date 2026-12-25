<?php

namespace VitisStudio\OfflineSync\Push;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use VitisStudio\OfflineSync\Drivers\MySqlStamper;

/**
 * Every MySQL-specific statement of the push. The push runs READ COMMITTED, as on Postgres, and
 * tags its changes with an id of its own in @offline_sync_push, which the triggers copy into
 * sync_changes.push_id. That session variable is how the push reads its own versions back: no
 * other session can see it, and the id is new for each push.
 */
final class MySqlPushStore implements PushStore
{
    /** Rows per insert. */
    private const int CHUNK = 1000;

    private ?string $pushId = null;

    public function __construct(private readonly MySqlStamper $stamper) {}

    public function transaction(Closure $callback): mixed
    {
        $this->pushId = (string) Str::uuid();
        DB::statement('SET @offline_sync_push = ?', [$this->pushId]);

        try {
            $this->stamper->readCommitted();

            return DB::transaction($callback);
        } finally {
            DB::statement('SET @offline_sync_push = NULL');
        }
    }

    public function stored(array $keys, string $userId): array
    {
        $wanted = $ids = [];

        foreach ($keys as $key) {
            $wanted[$key->id()] = true;
            $ids[$key->table][$key->id] = true;
        }

        $stored = [];

        foreach ($ids as $table => $records) {
            foreach (array_chunk(array_map('strval', array_keys($records)), self::CHUNK) as $chunk) {
                $rows = DB::table('sync_mutations')->where('table_name', $table)->whereIn('record_id', $chunk)->where('user_id', $userId)
                    ->get(['record_id', 'op', 'field', 'base', 'value_hash', 'result']);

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
     * A JSON column keeps an object's keys in its own order, so a stored result goes back to the
     * order the push first sent, and a resend answers byte for byte as the lost response did.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private static function wireOrder(array $result): array
    {
        return array_replace(array_intersect_key(array_flip(['outcome', 'reason', 'version', 'server_value', 'server_version', 'message', 'server_fields']), $result), $result);
    }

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

    /**
     * Stamps on a second connection, which commits at once. A write to a locked row that
     * committed before the lock, but that no stamp had numbered yet, then has its field
     * versions, and the merge sees it as the newer write it is.
     */
    public function rowsLocked(): void
    {
        // A push inside an outer transaction, as in a RefreshDatabase test, may hold the sync
        // lock already, so it stamps on its own connection and keeps the lock to the end.
        if (DB::transactionLevel() > 1) {
            $this->logNow();

            return;
        }

        $this->stamper->aside()->stamp();
    }

    /**
     * Takes the sync lock until the push commits, then numbers every committed change and the
     * push's own, so the push reads its own versions before it commits.
     */
    public function logNow(): void
    {
        $this->stamper->lock();
        $this->stamper->stampLocked();
    }

    public function ownVersions(): array
    {
        $versions = [];

        $rows = DB::select('SELECT table_name, record_id, max(version) AS version FROM sync_changes WHERE push_id = ? GROUP BY table_name, record_id', [$this->pushId]);

        foreach ($rows as $row) {
            $versions[$row->table_name][$row->record_id] = (int) $row->version;
        }

        return $versions;
    }

    public function stampFields(string $table, string $id, array $fields, int $version): void
    {
        $this->stamper->writeFieldVersions(array_map(fn (string $field) => [$table, $id, $field, $version], $fields));
    }

    public function logFields(string $table, string $id, array $groups, array $fields): void
    {
        DB::statement("CALL sync_log_change(?, ?, 'update', CAST(? AS JSON), CAST(? AS JSON))", [$table, $id, json_encode(array_values($groups)), json_encode(array_values($fields))]);
        $this->stamper->stampLocked();
    }
}

<?php

namespace VitisStudio\OfflineSync\Pull;

use Illuminate\Support\Facades\DB;

/**
 * Every Postgres-specific statement of the pull and of the user's groups, in one place, so that
 * another database driver can replace this class without touching the pull itself.
 */
final class PostgresPullStore implements PullStore
{
    /** Ids per query, well under Postgres's limit of 65,535 bound parameters. */
    private const int CHUNK = 1000;

    /**
     * One statement, so one snapshot at any isolation level. Writers commit in version order
     * under the sync lock, so while a version is uncommitted no higher version is visible, and
     * the cursor, the highest version this snapshot sees, never passes a change it did not list.
     * The cursor must come from committed rows, never from sync_version_seq, which hands out
     * versions before their transactions commit. A cursor below the newest prune's watermark may
     * have missed a deleted change, so it resets, and no other cursor does.
     *
     * The user's groups come from the same snapshot, so $groups goes unused here.
     *
     * @param  list<string>  $groups
     * @param  list<string>  $tables  Only changes to these tables are listed.
     */
    public function read(int $cursor, string $userId, array $groups, array $tables): ChangeWindow
    {
        $rows = DB::select(<<<'SQL'
            WITH bounds AS (
                SELECT
                    (SELECT max(version) FROM sync_changes) AS newest,
                    (SELECT coalesce(max(pruned_through), 0) FROM sync_prunes) AS pruned
            ), user_groups AS (
                SELECT
                    coalesce(max(greatest(joined_version, left_version)), 0) AS newest,
                    coalesce(array_agg(group_key) FILTER (WHERE left_version IS NULL), '{}') AS current_groups,
                    coalesce(array_agg(group_key ORDER BY group_key COLLATE "C") FILTER (WHERE left_version IS NULL AND joined_version > ?::bigint), '{}') AS joined,
                    coalesce(array_agg(group_key ORDER BY group_key COLLATE "C") FILTER (WHERE left_version > ?::bigint), '{}') AS left_groups
                FROM sync_user_groups
                WHERE user_id = ?
            ), head AS (
                SELECT greatest(coalesce(b.newest, 0), g.newest, b.pruned) AS cursor, b.pruned, g.*
                FROM bounds b CROSS JOIN user_groups g
            ), listed AS (
                SELECT c.table_name, c.record_id, max(c.version) AS version
                FROM sync_changes c, user_groups g
                WHERE c.version > ?::bigint AND c.groups && g.current_groups AND c.table_name = ANY(?::text[])
                GROUP BY c.table_name, c.record_id
            )
            SELECT
                h.cursor,
                ?::bigint > h.cursor OR ?::bigint < h.pruned AS reset,
                array_to_json(h.joined) AS joined,
                array_to_json(h.left_groups) AS left_groups,
                l.table_name, l.record_id,
                -- A listed record's newest row is above the cursor, so its groups, the only groups
                -- the pull trusts, come from the same snapshot. One index probe per record.
                (
                    SELECT array_to_json(c.groups) FROM sync_changes c
                    WHERE c.table_name = l.table_name AND c.record_id = l.record_id
                    ORDER BY c.version DESC LIMIT 1
                ) AS record_groups
            FROM head h
            LEFT JOIN listed l ON true
            ORDER BY l.version
            SQL, [$cursor, $cursor, $userId, $cursor, self::textArray($tables), $cursor, $cursor]);

        $listed = [];

        foreach ($rows as $row) {
            if ($row->table_name !== null) {
                $listed[$row->table_name][$row->record_id] = json_decode($row->record_groups);
            }
        }

        return new ChangeWindow((int) $rows[0]->cursor, (bool) $rows[0]->reset, json_decode($rows[0]->joined), json_decode($rows[0]->left_groups), $listed);
    }

    /**
     * The cursor of a stream's end line and the user's current groups, in one statement, with
     * the pull's cursor rule. A stream reads it before its first row, so every change at or
     * below the cursor has committed before any row is read, and the next pull from the
     * cursor lists every change that the rows may have missed.
     */
    public function head(string $userId): StreamHead
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT
                greatest(
                    coalesce((SELECT max(version) FROM sync_changes), 0),
                    coalesce((SELECT max(greatest(joined_version, left_version)) FROM sync_user_groups WHERE user_id = ?), 0),
                    (SELECT coalesce(max(pruned_through), 0) FROM sync_prunes)
                ) AS cursor,
                coalesce((
                    SELECT array_to_json(array_agg(group_key ORDER BY group_key COLLATE "C"))
                    FROM sync_user_groups WHERE user_id = ? AND left_version IS NULL
                ), '[]') AS groups
            SQL, [$userId, $userId]);

        return new StreamHead((int) $row->cursor, json_decode($row->groups));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, int>>
     */
    public function fieldVersions(string $table, array $ids): array
    {
        $versions = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = DB::select(
                'SELECT record_id, field, version FROM sync_field_versions WHERE table_name = ? AND record_id = ANY(?::text[])',
                [$table, self::textArray($chunk)],
            );

            foreach ($rows as $row) {
                $versions[$row->record_id][$row->field] = (int) $row->version;
            }
        }

        return $versions;
    }

    /**
     * In byte order, as PHP's sort() orders the resolver's answer, so an unchanged answer
     * compares equal whatever the database's collation.
     *
     * @return list<string>
     */
    public function currentGroups(string $userId): array
    {
        return array_column(DB::select(
            'SELECT group_key FROM sync_user_groups WHERE user_id = ? AND left_version IS NULL ORDER BY group_key COLLATE "C"',
            [$userId],
        ), 'group_key');
    }

    /**
     * Records the groups the user joined and left under one new version. The caller holds the sync lock.
     *
     * @param  list<string>  $joined
     * @param  list<string>  $left
     */
    public function writeGroups(string $userId, array $joined, array $left): void
    {
        $version = (int) DB::scalar("SELECT nextval('sync_version_seq')");

        if ($joined !== []) {
            DB::insert(
                'INSERT INTO sync_user_groups (user_id, group_key, joined_version) SELECT ?, unnest(?::text[]), ?
                ON CONFLICT (user_id, group_key) DO UPDATE SET joined_version = excluded.joined_version, left_version = NULL',
                [$userId, self::textArray($joined), $version],
            );
        }

        if ($left !== []) {
            DB::update(
                'UPDATE sync_user_groups SET left_version = ? WHERE user_id = ? AND left_version IS NULL AND group_key = ANY(?::text[])',
                [$version, $userId, self::textArray($left)],
            );
        }
    }

    /**
     * A text[] literal with every element quoted and escaped, so a value holding a quote, a
     * brace or a backslash stays one element.
     *
     * @param  list<string>  $values
     */
    public static function textArray(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $value) => '"'.addcslashes($value, '"\\').'"', $values)).'}';
    }
}

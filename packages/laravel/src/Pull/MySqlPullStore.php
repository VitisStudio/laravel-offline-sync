<?php

namespace VitisStudio\OfflineSync\Pull;

use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Drivers\MySqlStamper;

/**
 * Every MySQL-specific statement of the pull and of the user's groups. A read first stamps, so it
 * lists every change that committed before it began.
 */
final readonly class MySqlPullStore implements PullStore
{
    /** Ids per query. */
    private const int CHUNK = 1000;

    public function __construct(private MySqlStamper $stamper) {}

    /**
     * One statement, so one snapshot. Stamps commit in version order under the sync lock, so the
     * cursor, the highest version this snapshot sees, never passes a change it did not list. The
     * change list matches the groups as a bound array, because MySQL uses the multi-valued index
     * only for a constant, so it lists by the groups the caller just recorded.
     */
    public function read(int $cursor, string $userId, array $groups, array $tables): ChangeWindow
    {
        $this->stamper->stamp();

        $rows = DB::select(<<<'SQL'
            WITH bounds AS (
                SELECT
                    (SELECT max(version) FROM sync_changes) AS newest,
                    (SELECT coalesce(max(pruned_through), 0) FROM sync_prunes) AS pruned
            ), user_groups AS (
                SELECT
                    coalesce(max(greatest(joined_version, coalesce(left_version, 0))), 0) AS newest,
                    JSON_ARRAYAGG(CASE WHEN left_version IS NULL AND joined_version > ? THEN group_key END) AS joined,
                    JSON_ARRAYAGG(CASE WHEN left_version > ? THEN group_key END) AS left_groups
                FROM sync_user_groups
                WHERE user_id = ?
            ), head AS (
                SELECT greatest(coalesce(b.newest, 0), g.newest, b.pruned) AS cursor_version, b.pruned, g.joined, g.left_groups
                FROM bounds b CROSS JOIN user_groups g
            ), listed AS (
                SELECT c.table_name, c.record_id, max(c.version) AS version
                FROM sync_changes c
                WHERE c.version > ? AND JSON_OVERLAPS(c.`groups`->'$', CAST(? AS JSON)) AND JSON_CONTAINS(CAST(? AS JSON), JSON_QUOTE(c.table_name))
                GROUP BY c.table_name, c.record_id
            )
            SELECT
                h.cursor_version,
                ? > h.cursor_version OR ? < h.pruned AS reset,
                h.joined, h.left_groups,
                l.table_name, l.record_id,
                -- A listed record's newest row is above the cursor, so its groups, the only groups
                -- the pull trusts, come from the same snapshot. One index probe per record.
                (
                    SELECT c.`groups` FROM sync_changes c
                    WHERE c.table_name = l.table_name AND c.record_id = l.record_id AND c.version IS NOT NULL
                    ORDER BY c.version DESC LIMIT 1
                ) AS record_groups
            FROM head h
            LEFT JOIN listed l ON true
            ORDER BY l.version
            SQL, [$cursor, $cursor, $userId, $cursor, self::json($groups), self::json($tables), $cursor, $cursor]);

        $listed = [];

        foreach ($rows as $row) {
            if ($row->table_name !== null) {
                $listed[$row->table_name][$row->record_id] = json_decode($row->record_groups);
            }
        }

        return new ChangeWindow((int) $rows[0]->cursor_version, (bool) $rows[0]->reset, self::sorted($rows[0]->joined), self::sorted($rows[0]->left_groups), $listed);
    }

    /**
     * The cursor of a stream's end line and the user's current groups, in one statement, with
     * the pull's cursor rule, after a stamp.
     */
    public function head(string $userId): StreamHead
    {
        $this->stamper->stamp();

        $row = DB::selectOne(<<<'SQL'
            SELECT
                greatest(
                    coalesce((SELECT max(version) FROM sync_changes), 0),
                    coalesce((SELECT max(greatest(joined_version, coalesce(left_version, 0))) FROM sync_user_groups WHERE user_id = ?), 0),
                    (SELECT coalesce(max(pruned_through), 0) FROM sync_prunes)
                ) AS cursor_version,
                (SELECT JSON_ARRAYAGG(group_key) FROM sync_user_groups WHERE user_id = ? AND left_version IS NULL) AS current_groups
            SQL, [$userId, $userId]);

        return new StreamHead((int) $row->cursor_version, self::sorted($row->current_groups));
    }

    public function fieldVersions(string $table, array $ids): array
    {
        $versions = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = DB::table('sync_field_versions')->where('table_name', $table)->whereIn('record_id', $chunk)->get(['record_id', 'field', 'version']);

            foreach ($rows as $row) {
                $versions[$row->record_id][$row->field] = (int) $row->version;
            }
        }

        return $versions;
    }

    /** The key columns use utf8mb4_bin, so ORDER BY is byte order. */
    public function currentGroups(string $userId): array
    {
        return DB::table('sync_user_groups')->where('user_id', $userId)->whereNull('left_version')->orderBy('group_key')->pluck('group_key')->all();
    }

    public function writeGroups(string $userId, array $joined, array $left): void
    {
        $version = $this->stamper->draw(1);

        if ($joined !== []) {
            DB::table('sync_user_groups')->upsert(
                array_map(fn (string $group) => ['user_id' => $userId, 'group_key' => $group, 'joined_version' => $version, 'left_version' => null], $joined),
                ['user_id', 'group_key'],
                ['joined_version', 'left_version'],
            );
        }

        if ($left !== []) {
            DB::table('sync_user_groups')->where('user_id', $userId)->whereNull('left_version')->whereIn('group_key', $left)->update(['left_version' => $version]);
        }
    }

    /** @param  list<string>  $values */
    private static function json(array $values): string
    {
        return json_encode(array_values($values), JSON_THROW_ON_ERROR);
    }

    /**
     * A JSON array from JSON_ARRAYAGG, without its nulls, in byte order.
     *
     * @return list<string>
     */
    private static function sorted(?string $json): array
    {
        $values = array_values(array_filter(json_decode($json ?? '[]'), fn ($value) => $value !== null));
        sort($values, SORT_STRING);

        return $values;
    }
}

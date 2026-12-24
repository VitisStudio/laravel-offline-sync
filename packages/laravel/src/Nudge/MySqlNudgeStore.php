<?php

namespace VitisStudio\OfflineSync\Nudge;

use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Events\SyncChanged;

/** Every MySQL-specific statement of the nudges. */
final class MySqlNudgeStore implements NudgeStore
{
    public function head(): int
    {
        return (int) DB::scalar(<<<'SQL'
            SELECT greatest(
                coalesce((SELECT max(version) FROM sync_changes), 0),
                coalesce((SELECT max(joined_version) FROM sync_user_groups), 0),
                coalesce((SELECT max(left_version) FROM sync_user_groups), 0)
            )
            SQL);
    }

    /**
     * One statement, so one snapshot. Stamps commit in version order under the sync lock, so the
     * head, the highest version this snapshot sees, never passes a change it did not read. Each
     * user gets the changed groups they hold now, and the groups they joined or left; users with
     * the same cursor and groups share one nudge, which PHP groups.
     */
    public function since(int $version): NudgeBatch
    {
        $rows = DB::select(<<<'SQL'
            WITH changed AS (
                SELECT g.group_key, max(c.version) AS version
                FROM sync_changes c
                CROSS JOIN JSON_TABLE(c.`groups`, '$[*]' COLUMNS (group_key varchar(255) COLLATE utf8mb4_bin PATH '$')) AS g
                WHERE c.version > ?
                GROUP BY g.group_key
            ), moved AS (
                SELECT user_id, group_key, CASE WHEN left_version > ? THEN left_version ELSE joined_version END AS version
                FROM sync_user_groups
                WHERE joined_version > ? OR left_version > ?
            ), seen AS (
                SELECT m.user_id, c.group_key, c.version
                FROM changed c JOIN sync_user_groups m ON m.group_key = c.group_key AND m.left_version IS NULL
                UNION ALL
                SELECT user_id, group_key, version FROM moved
            ), users AS (
                SELECT user_id, max(version) AS cursor_version, JSON_ARRAYAGG(group_key) AS group_keys
                FROM seen
                GROUP BY user_id
            )
            SELECT greatest(?, coalesce((SELECT max(version) FROM changed), 0), coalesce((SELECT max(version) FROM moved), 0)) AS head, u.*
            FROM (SELECT 1) AS one
            LEFT JOIN users u ON true
            SQL, [$version, $version, $version, $version, $version]);

        $nudges = [];

        foreach ($rows as $row) {
            if ($row->user_id === null) {
                continue;
            }

            $groups = array_values(array_unique(json_decode($row->group_keys)));
            sort($groups, SORT_STRING);
            $key = $row->cursor_version.' '.json_encode($groups);
            $nudges[$key] ??= ['cursor' => (int) $row->cursor_version, 'groups' => $groups, 'users' => []];
            $nudges[$key]['users'][] = $row->user_id;
        }

        usort($nudges, fn (array $a, array $b) => $a['cursor'] <=> $b['cursor']);

        return new NudgeBatch((int) $rows[0]->head, array_map(function (array $nudge) {
            sort($nudge['users'], SORT_STRING);

            return new SyncChanged($nudge['users'], $nudge['cursor'], $nudge['groups']);
        }, $nudges));
    }
}

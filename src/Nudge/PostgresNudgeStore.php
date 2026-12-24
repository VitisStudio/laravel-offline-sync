<?php

namespace VitisStudio\OfflineSync\Nudge;

use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Events\SyncChanged;

/**
 * Every Postgres-specific statement of the nudges, in one place, so that another database driver
 * can replace this class without touching the listener.
 */
final class PostgresNudgeStore implements NudgeStore
{
    /** The newest version of the log and of every user's groups. */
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
     * One statement, so one snapshot. Versions commit in order under the sync lock, so the head,
     * the highest version this snapshot sees, never passes a change it did not read. Each user
     * gets the changed groups they hold now, and the groups they joined or left; users with the
     * same cursor and groups share one nudge.
     */
    public function since(int $version): NudgeBatch
    {
        $rows = DB::select(<<<'SQL'
            WITH changed AS (
                SELECT g.group_key, max(c.version) AS version
                FROM sync_changes c CROSS JOIN LATERAL unnest(c.groups) AS g (group_key)
                WHERE c.version > ?::bigint
                GROUP BY g.group_key
            ), moved AS (
                SELECT user_id, group_key, CASE WHEN left_version > ?::bigint THEN left_version ELSE joined_version END AS version
                FROM sync_user_groups
                WHERE joined_version > ?::bigint OR left_version > ?::bigint
            ), seen AS (
                SELECT m.user_id, c.group_key, c.version
                FROM changed c JOIN sync_user_groups m ON m.group_key = c.group_key AND m.left_version IS NULL
                UNION ALL
                SELECT user_id, group_key, version FROM moved
            ), users AS (
                SELECT user_id, max(version) AS cursor, array_agg(DISTINCT group_key COLLATE "C" ORDER BY group_key COLLATE "C") AS groups
                FROM seen
                GROUP BY user_id
            ), nudges AS (
                SELECT cursor, array_to_json(groups) AS groups, array_to_json(array_agg(user_id ORDER BY user_id COLLATE "C")) AS users
                FROM users
                GROUP BY cursor, groups
            )
            SELECT greatest(?::bigint, (SELECT max(version) FROM changed), (SELECT max(version) FROM moved)) AS head, n.*
            FROM (SELECT) AS one
            LEFT JOIN nudges n ON true
            ORDER BY n.cursor
            SQL, [$version, $version, $version, $version, $version]);

        $nudges = [];

        foreach ($rows as $row) {
            if ($row->cursor !== null) {
                $nudges[] = new SyncChanged(json_decode($row->users), (int) $row->cursor, json_decode($row->groups));
            }
        }

        return new NudgeBatch((int) $rows[0]->head, $nudges);
    }
}

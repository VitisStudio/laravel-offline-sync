//! Every Postgres statement of the nudges, as the PHP package's `PostgresNudgeStore` holds them.

use laravel::db;

use crate::events::SyncChanged;

/// The nudges for the changes after a version, and the version they run through.
pub(super) struct NudgeBatch {
    pub(super) head: i64,
    pub(super) nudges: Vec<SyncChanged>,
}

/// The newest version of the log and of every user's groups.
pub(super) async fn head() -> laravel::Result<i64> {
    Ok(db::query!(
        "SELECT greatest(
    coalesce((SELECT max(version) FROM sync_changes), 0),
    coalesce((SELECT max(joined_version) FROM sync_user_groups), 0),
    coalesce((SELECT max(left_version) FROM sync_user_groups), 0)
)"
    )
    .scalar::<i64>()
    .await?
    .unwrap_or(0))
}

/// One statement, so one snapshot. Versions commit in order under the sync lock, so the head,
/// the highest version this snapshot sees, never passes a change it did not read. Each user gets
/// the changed groups they hold now, and the groups they joined or left; users with the same
/// cursor and groups share one nudge.
pub(super) async fn since(version: i64) -> laravel::Result<NudgeBatch> {
    let rows = db::query!(
        r#"WITH changed AS (
    SELECT g.group_key, max(c.version) AS version
    FROM sync_changes c CROSS JOIN LATERAL unnest(c.groups) AS g (group_key)
    WHERE c.version > {version}::bigint
    GROUP BY g.group_key
), moved AS (
    SELECT user_id, group_key, CASE WHEN left_version > {version}::bigint THEN left_version ELSE joined_version END AS version
    FROM sync_user_groups
    WHERE joined_version > {version}::bigint OR left_version > {version}::bigint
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
    SELECT cursor, array_to_json(groups)::text AS groups, array_to_json(array_agg(user_id ORDER BY user_id COLLATE "C"))::text AS users
    FROM users
    GROUP BY cursor, groups
)
SELECT greatest({version}::bigint, (SELECT max(version) FROM changed), (SELECT max(version) FROM moved)) AS head, n.*
FROM (SELECT) AS one
LEFT JOIN nudges n ON true
ORDER BY n.cursor"#
    )
    .select()
    .await?;

    let mut head = version;
    let mut nudges = Vec::new();
    for row in rows {
        head = row.try_get("head")?;
        let Some(cursor) = row.try_get::<Option<i64>>("cursor")? else {
            continue;
        };
        let groups: String = row.try_get("groups")?;
        let users: String = row.try_get("users")?;
        nudges.push(SyncChanged {
            user_ids: serde_json::from_str(&users)?,
            cursor,
            groups: serde_json::from_str(&groups)?,
        });
    }

    Ok(NudgeBatch { head, nudges })
}

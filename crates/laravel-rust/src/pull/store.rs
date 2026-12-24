//! Every Postgres statement of the pull and of the users' groups, as the PHP package's
//! `PostgresPullStore` holds them.

use std::collections::HashMap;

use laravel::db;

/// Ids per query, well under Postgres's limit of 65,535 bound parameters.
const CHUNK: usize = 1000;

/// A listed record: its id and the groups of its newest change.
pub(crate) type Listed = (String, Vec<String>);

/// What one read of the version log tells a pull.
pub(crate) struct ChangeWindow {
    pub(crate) cursor: i64,
    pub(crate) reset: bool,
    pub(crate) joined: Vec<String>,
    pub(crate) left: Vec<String>,
    /// Each listed record's groups, by table and id, oldest change first. Tables keep the order
    /// of their first listed change.
    pub(crate) listed: Vec<(String, Vec<Listed>)>,
}

/// One statement, so one snapshot at any isolation level. Writers commit in version order under
/// the sync lock, so while a version is uncommitted no higher version is visible, and the cursor,
/// the highest version this snapshot sees, never passes a change it did not list. The cursor must
/// come from committed rows, never from `sync_version_seq`, which hands out versions before their
/// transactions commit. A cursor below the newest prune's watermark may have missed a deleted
/// change, so it resets, and no other cursor does.
///
/// The statement is the PHP package's, with each JSON column cast to text for the row reader.
pub(crate) async fn read(
    cursor: i64,
    user_id: &str,
    tables: &[&str],
) -> laravel::Result<ChangeWindow> {
    let tables = text_array(tables);
    let rows = db::query!(
        r#"WITH bounds AS (
    SELECT
        (SELECT max(version) FROM sync_changes) AS newest,
        (SELECT coalesce(max(pruned_through), 0) FROM sync_prunes) AS pruned
), user_groups AS (
    SELECT
        coalesce(max(greatest(joined_version, left_version)), 0) AS newest,
        coalesce(array_agg(group_key) FILTER (WHERE left_version IS NULL), '{{}}') AS current_groups,
        coalesce(array_agg(group_key ORDER BY group_key COLLATE "C") FILTER (WHERE left_version IS NULL AND joined_version > {cursor}::bigint), '{{}}') AS joined,
        coalesce(array_agg(group_key ORDER BY group_key COLLATE "C") FILTER (WHERE left_version > {cursor}::bigint), '{{}}') AS left_groups
    FROM sync_user_groups
    WHERE user_id = {user_id}
), head AS (
    SELECT greatest(coalesce(b.newest, 0), g.newest, b.pruned) AS cursor, b.pruned, g.*
    FROM bounds b CROSS JOIN user_groups g
), listed AS (
    SELECT c.table_name, c.record_id, max(c.version) AS version
    FROM sync_changes c, user_groups g
    WHERE c.version > {cursor}::bigint AND c.groups && g.current_groups AND c.table_name = ANY({tables}::text[])
    GROUP BY c.table_name, c.record_id
)
SELECT
    h.cursor,
    {cursor}::bigint > h.cursor OR {cursor}::bigint < h.pruned AS reset,
    array_to_json(h.joined)::text AS joined,
    array_to_json(h.left_groups)::text AS left_groups,
    l.table_name, l.record_id,
    -- A listed record's newest row is above the cursor, so its groups, the only groups the pull
    -- trusts, come from the same snapshot. One index probe per record.
    (
        SELECT array_to_json(c.groups)::text FROM sync_changes c
        WHERE c.table_name = l.table_name AND c.record_id = l.record_id
        ORDER BY c.version DESC LIMIT 1
    ) AS record_groups
FROM head h
LEFT JOIN listed l ON true
ORDER BY l.version"#
    )
    .select()
    .await?;

    let head = rows.first().expect("the head row is always there");
    let mut window = ChangeWindow {
        cursor: head.try_get("cursor")?,
        reset: head.try_get("reset")?,
        joined: json_list(head.try_get("joined")?)?,
        left: json_list(head.try_get("left_groups")?)?,
        listed: Vec::new(),
    };

    for row in &rows {
        let Some(table) = row.try_get::<Option<String>>("table_name")? else {
            continue;
        };
        let record = (
            row.try_get("record_id")?,
            json_list(row.try_get("record_groups")?)?,
        );

        match window.listed.iter_mut().find(|(name, _)| *name == table) {
            Some((_, records)) => records.push(record),
            None => window.listed.push((table, vec![record])),
        }
    }

    Ok(window)
}

/// The cursor that ends a bootstrap or a load, and the user's current groups in byte order.
pub(crate) struct StreamHead {
    pub(crate) cursor: i64,
    pub(crate) groups: Vec<String>,
}

/// The cursor of a stream's end line and the user's current groups, in one statement, with the
/// pull's cursor rule. A stream reads it before its first row, so every change at or below the
/// cursor has committed before any row is read, and the next pull from the cursor lists every
/// change that the rows may have missed.
pub(crate) async fn head(user_id: &str) -> laravel::Result<StreamHead> {
    let row = db::query!(
        r#"SELECT
    greatest(
        coalesce((SELECT max(version) FROM sync_changes), 0),
        coalesce((SELECT max(greatest(joined_version, left_version)) FROM sync_user_groups WHERE user_id = {user_id}), 0),
        (SELECT coalesce(max(pruned_through), 0) FROM sync_prunes)
    ) AS cursor,
    coalesce((
        SELECT array_to_json(array_agg(group_key ORDER BY group_key COLLATE "C"))
        FROM sync_user_groups WHERE user_id = {user_id} AND left_version IS NULL
    ), '[]')::text AS groups"#
    )
    .select_one()
    .await?
    .expect("a SELECT without FROM returns one row");

    Ok(StreamHead {
        cursor: row.try_get("cursor")?,
        groups: json_list(row.try_get("groups")?)?,
    })
}

/// The ids of the table's records in any of these groups, in byte order. One read of the GIN
/// index on `sync_record_groups` finds every member. It holds the ids as one JSON array, not the
/// rows: paging the index by id instead reads every member again for each page, because a GIN
/// index keeps no order.
pub(crate) async fn group_members(table: &str, groups: &[String]) -> laravel::Result<Vec<String>> {
    let groups: Vec<&str> = groups.iter().map(String::as_str).collect();
    let groups = text_array(&groups);
    let ids = db::query!(
        r#"SELECT coalesce(json_agg(record_id ORDER BY record_id COLLATE "C"), '[]')::text FROM sync_record_groups WHERE groups && {groups}::text[] AND table_name = {table}"#
    )
    .scalar::<String>()
    .await?;

    json_list(ids)
}

/// The version that last wrote each field of each record, by id and field.
pub(crate) async fn field_versions(
    table: &str,
    ids: &[&str],
) -> laravel::Result<HashMap<String, HashMap<String, i64>>> {
    let mut versions: HashMap<String, HashMap<String, i64>> = HashMap::new();

    for chunk in ids.chunks(CHUNK) {
        let ids = text_array(chunk);
        let rows = db::query!(
            "SELECT record_id, field, version FROM sync_field_versions WHERE table_name = {table} AND record_id = ANY({ids}::text[])"
        )
        .select()
        .await?;

        for row in rows {
            versions
                .entry(row.try_get("record_id")?)
                .or_default()
                .insert(row.try_get("field")?, row.try_get("version")?);
        }
    }

    Ok(versions)
}

/// The user's current groups in byte order, as the resolver's answer is sorted, so an unchanged
/// answer compares equal whatever the database's collation.
pub(crate) async fn current_groups(user_id: &str) -> laravel::Result<Vec<String>> {
    db::query!(
        r#"SELECT group_key FROM sync_user_groups WHERE user_id = {user_id} AND left_version IS NULL ORDER BY group_key COLLATE "C""#
    )
    .select_as::<String>()
    .await
}

/// Records the groups the user joined and left under one new version. The caller holds the sync
/// lock.
pub(crate) async fn write_groups(
    user_id: &str,
    joined: &[&str],
    left: &[&str],
) -> laravel::Result<()> {
    let version = db::query!("SELECT nextval('sync_version_seq')")
        .scalar::<i64>()
        .await?
        .expect("nextval returns a row");

    if !joined.is_empty() {
        let joined = text_array(joined);
        db::query!(
            "INSERT INTO sync_user_groups (user_id, group_key, joined_version) SELECT {user_id}, unnest({joined}::text[]), {version}
            ON CONFLICT (user_id, group_key) DO UPDATE SET joined_version = excluded.joined_version, left_version = NULL"
        )
        .insert()
        .await?;
    }

    if !left.is_empty() {
        let left = text_array(left);
        db::query!(
            "UPDATE sync_user_groups SET left_version = {version} WHERE user_id = {user_id} AND left_version IS NULL AND group_key = ANY({left}::text[])"
        )
        .update()
        .await?;
    }

    Ok(())
}

/// A `text[]` literal with every element quoted and escaped, so a value holding a quote, a brace
/// or a backslash stays one element.
pub(crate) fn text_array(values: &[&str]) -> String {
    let quoted: Vec<String> = values
        .iter()
        .map(|value| format!("\"{}\"", value.replace('\\', "\\\\").replace('"', "\\\"")))
        .collect();

    format!("{{{}}}", quoted.join(","))
}

fn json_list(json: Option<String>) -> laravel::Result<Vec<String>> {
    Ok(match json {
        Some(json) => serde_json::from_str(&json)?,
        None => Vec::new(),
    })
}

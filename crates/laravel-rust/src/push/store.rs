//! Every Postgres statement of the push, as the PHP package's `PostgresPushStore` holds them, and
//! the writes that the PHP package makes through Eloquent. A write sets each column from a JSON
//! object through `json_populate_record`, so Postgres converts the pushed value to the column's
//! type, and a value it cannot convert fails with its own SQLSTATE.

use std::collections::{HashMap, HashSet};

use laravel::db::{self, AssertSqlSafe};
use laravel::time::Timestamp;
use serde_json::{Map, Value, json};

use super::request::OutcomeKey;
use crate::LOCK_KEY;
use crate::log::{identifier, literal};
use crate::pull::store::text_array;

/// Ids per query, well under Postgres's limit of 65,535 bound parameters.
const CHUNK: usize = 1000;

/// The wire order of a result's keys. jsonb keeps an object's keys in its own order, so a stored
/// result goes back to this order, and a resend answers byte for byte as the lost response did.
const WIRE_ORDER: [&str; 7] = [
    "outcome",
    "reason",
    "version",
    "server_value",
    "server_version",
    "message",
    "server_fields",
];

/// The table and its key and timestamp columns, for the writes.
pub(crate) struct Table<'a> {
    pub(crate) name: &'a str,
    pub(crate) key: &'a str,
    pub(crate) created_at: Option<&'a str>,
    pub(crate) updated_at: Option<&'a str>,
}

/// One string per key, for lookups.
pub(crate) fn key_id(key: &OutcomeKey) -> String {
    json!([
        key.table,
        key.id,
        key.op,
        key.field,
        key.base,
        key.value_hash
    ])
    .to_string()
}

/// The stored result of each key that `sync_mutations` holds for this user, by [`key_id`].
/// Another user's outcome under the same key is never returned.
pub(crate) async fn stored(
    keys: &[OutcomeKey],
    user_id: &str,
) -> laravel::Result<HashMap<String, Map<String, Value>>> {
    let wanted: HashSet<String> = keys.iter().map(key_id).collect();
    let mut ids: Vec<(&str, Vec<&str>)> = Vec::new();

    for key in keys {
        match ids.iter_mut().find(|(table, _)| *table == key.table) {
            Some((_, records)) => records.push(&key.id),
            None => ids.push((&key.table, vec![&key.id])),
        }
    }

    let mut stored = HashMap::new();

    for (table, mut records) in ids {
        records.dedup();

        for chunk in records.chunks(CHUNK) {
            let chunk = text_array(chunk);
            let rows = db::query!(
                "SELECT record_id, op, field, base, value_hash, result::text AS result FROM sync_mutations WHERE table_name = {table} AND record_id = ANY({chunk}::text[]) AND user_id = {user_id}"
            )
            .select()
            .await?;

            for row in rows {
                let id = json!([
                    table,
                    row.try_get::<String>("record_id")?,
                    row.try_get::<String>("op")?,
                    row.try_get::<Option<String>>("field")?,
                    row.try_get::<Option<i64>>("base")?,
                    row.try_get::<Option<String>>("value_hash")?,
                ])
                .to_string();

                if wanted.contains(&id) {
                    let result: Map<String, Value> =
                        serde_json::from_str(&row.try_get::<String>("result")?)?;
                    stored.insert(id, wire_order(result));
                }
            }
        }
    }

    Ok(stored)
}

pub(crate) fn wire_order(mut result: Map<String, Value>) -> Map<String, Value> {
    let mut ordered = Map::new();

    for key in WIRE_ORDER {
        if let Some(value) = result.remove(key) {
            ordered.insert(key.to_owned(), value);
        }
    }

    ordered.extend(result);
    ordered
}

/// The ids among `ids` that the table's key column can hold. An id it cannot, such as one longer
/// than its `varchar(26)`, names no row, and a query that converts it to the column's type fails.
pub(crate) async fn holdable<'a>(
    table: &Table<'_>,
    ids: &[&'a str],
) -> laravel::Result<Vec<&'a str>> {
    let mut holdable: HashSet<String> = HashSet::new();
    let name = identifier(table.name);
    let key = table.key;

    for chunk in ids.chunks(CHUNK) {
        let chunk = text_array(chunk);
        let rows = db::query!(
            "SELECT p.id FROM unnest({chunk}::text[]) AS p (id), pg_attribute AS a
            WHERE a.attrelid = {name}::regclass AND a.attname = {key} AND pg_input_is_valid(p.id, format_type(a.atttypid, a.atttypmod))"
        )
        .select_as::<String>()
        .await?;
        holdable.extend(rows);
    }

    Ok(ids
        .iter()
        .copied()
        .filter(|id| holdable.contains(*id))
        .collect())
}

/// The ids among `ids`, each spelled as the key writes it, that name a row of the table, deleted
/// or not. Each id takes the key's own type, so the key's index finds it.
pub(crate) async fn existing(table: &Table<'_>, ids: &[&str]) -> laravel::Result<HashSet<String>> {
    let mut existing = HashSet::new();

    for chunk in ids.chunks(CHUNK) {
        let keys: Vec<Value> = chunk.iter().map(|id| json!({ table.key: id })).collect();
        let sql = format!(
            "SELECT {key}::text FROM {table} WHERE {key} IN (SELECT r.{key} FROM json_populate_recordset(NULL::{table}, $1::json) AS r)",
            key = identifier(table.key),
            table = identifier(table.name),
        );
        let rows = db::default_connection()?
            .query(AssertSqlSafe(sql))
            .bind(Value::Array(keys).to_string())
            .select_as::<String>()
            .await?;
        existing.extend(rows);
    }

    Ok(existing)
}

/// The ids among `ids` whose record's last groups in `sync_record_groups` share one with
/// `groups`. The row of such a record is gone, so the record was deleted while the user held it.
pub(crate) async fn gone(
    table: &str,
    ids: &[&str],
    groups: &[String],
) -> laravel::Result<HashSet<String>> {
    let mut gone = HashSet::new();
    let groups: Vec<&str> = groups.iter().map(String::as_str).collect();
    let groups = text_array(&groups);

    for chunk in ids.chunks(CHUNK) {
        let chunk = text_array(chunk);
        let rows = db::query!(
            "SELECT record_id FROM sync_record_groups WHERE table_name = {table} AND record_id = ANY({chunk}::text[]) AND groups && {groups}::text[]"
        )
        .select_as::<String>()
        .await?;
        gone.extend(rows);
    }

    Ok(gone)
}

/// The condition that holds when a row of the table, as stored now, shares a group with `groups`.
/// Its groups come from the same SQL function as its trigger's.
pub(crate) fn groups_overlap(table: &str, groups: &[String]) -> String {
    let groups: Vec<&str> = groups.iter().map(String::as_str).collect();

    format!(
        "{}({}) && {}::text[]",
        identifier(&format!("{table}_sync_groups")),
        identifier(table),
        literal(&text_array(&groups))
    )
}

/// Inserts a row with the key `id` and the `values` of its columns. Every other column takes its
/// default.
pub(crate) async fn insert(
    table: &Table<'_>,
    id: &str,
    values: &Map<String, Value>,
) -> laravel::Result<()> {
    let mut row = values.clone();
    row.insert(table.key.to_owned(), Value::String(id.to_owned()));
    let mut columns: Vec<String> = row.keys().map(|column| identifier(column)).collect();
    let mut selected: Vec<String> = row
        .keys()
        .map(|column| format!("r.{}", identifier(column)))
        .collect();

    let mut stamped = false;

    for stamp in [table.created_at, table.updated_at].into_iter().flatten() {
        if !row.contains_key(stamp) {
            columns.push(identifier(stamp));
            selected.push("$2".to_owned());
            stamped = true;
        }
    }

    let sql = format!(
        "INSERT INTO {name} ({columns}) SELECT {selected} FROM json_populate_record(NULL::{name}, $1::json) AS r",
        name = identifier(table.name),
        columns = columns.join(", "),
        selected = selected.join(", "),
    );

    let mut query = db::default_connection()?
        .query(AssertSqlSafe(sql))
        .bind(Value::Object(row).to_string());
    if stamped {
        query = query.bind(now());
    }
    query.insert().await?;

    Ok(())
}

/// Sets the `values` of the row with the key `id`, and its `updated_at`. A write that changes no
/// value leaves the row as it is, as Eloquent's save of a clean model does.
pub(crate) async fn update(
    table: &Table<'_>,
    id: &str,
    values: &Map<String, Value>,
) -> laravel::Result<()> {
    let mut row = values.clone();
    row.insert(table.key.to_owned(), Value::String(id.to_owned()));
    let columns: Vec<String> = values.keys().map(|column| identifier(column)).collect();
    let mut sets: Vec<String> = columns
        .iter()
        .map(|column| format!("{column} = r.{column}"))
        .collect();

    if let Some(stamp) = table
        .updated_at
        .filter(|stamp| !values.contains_key(*stamp))
    {
        sets.push(format!("{} = $2", identifier(stamp)));
    }

    let changed = format!(
        "(t.{}) IS DISTINCT FROM (r.{})",
        columns.join(", t."),
        columns.join(", r.")
    );

    write(table, &sets, Some(&changed), row).await
}

/// Sets the row's `deleted_at` and `updated_at`.
pub(crate) async fn soft_delete(
    table: &Table<'_>,
    deleted_at: &str,
    id: &str,
) -> laravel::Result<()> {
    let row = Map::from_iter([(table.key.to_owned(), Value::String(id.to_owned()))]);
    let mut sets = vec![format!("{} = $2", identifier(deleted_at))];

    if let Some(stamp) = table.updated_at {
        sets.push(format!("{} = $2", identifier(stamp)));
    }

    write(table, &sets, None, row).await
}

/// Deletes the row with the key `id` for good, which is the protocol's delete for a table
/// without `deleted_at`. Its trigger logs the delete under the row's groups.
pub(crate) async fn delete(table: &Table<'_>, id: &str) -> laravel::Result<()> {
    let row = Map::from_iter([(table.key.to_owned(), Value::String(id.to_owned()))]);
    let sql = format!(
        "DELETE FROM {name} AS t USING json_populate_record(NULL::{name}, $1::json) AS r WHERE t.{key} = r.{key}",
        name = identifier(table.name),
        key = identifier(table.key),
    );

    db::default_connection()?
        .query(AssertSqlSafe(sql))
        .bind(Value::Object(row).to_string())
        .delete()
        .await?;

    Ok(())
}

async fn write(
    table: &Table<'_>,
    sets: &[String],
    condition: Option<&str>,
    row: Map<String, Value>,
) -> laravel::Result<()> {
    let condition = condition
        .map(|condition| format!(" AND {condition}"))
        .unwrap_or_default();
    let sql = format!(
        "UPDATE {name} AS t SET {sets} FROM json_populate_record(NULL::{name}, $1::json) AS r WHERE t.{key} = r.{key}{condition}",
        name = identifier(table.name),
        key = identifier(table.key),
        sets = sets.join(", "),
    );

    let mut query = db::default_connection()?
        .query(AssertSqlSafe(sql))
        .bind(Value::Object(row).to_string());
    if sets.iter().any(|set| set.ends_with("$2")) {
        query = query.bind(now());
    }
    query.update().await?;

    Ok(())
}

/// The time a write stamps, to the second, as Laravel's timestamp columns store it.
fn now() -> Timestamp {
    laravel::now().timestamp()
}

/// Runs the log triggers that the transaction's writes queued, now instead of at commit, and holds
/// the sync lock to the end of the transaction. Call it only after the transaction's last write to
/// a synced table: from here no committing writer can draw a version or write a field version, so
/// the versions read before the commit are this transaction's own.
pub(crate) async fn log_now() -> laravel::Result<()> {
    db::query!("SET CONSTRAINTS ALL IMMEDIATE")
        .statement()
        .await?;
    db::query!("SELECT pg_advisory_xact_lock({LOCK_KEY})")
        .statement()
        .await?;

    Ok(())
}

/// The version of each record that this transaction logged, by table and id, read by the
/// transaction's own id, so a version that another writer drew can never appear here.
pub(crate) async fn own_versions() -> laravel::Result<HashMap<(String, String), i64>> {
    let rows = db::query!(
        "SELECT table_name, record_id, max(version) AS version FROM sync_changes WHERE xact_id = pg_current_xact_id() GROUP BY table_name, record_id"
    )
    .select()
    .await?;

    rows.iter()
        .map(|row| {
            Ok((
                (row.try_get("table_name")?, row.try_get("record_id")?),
                row.try_get("version")?,
            ))
        })
        .collect()
}

/// Gives the fields the version of their record's change in this transaction.
pub(crate) async fn stamp_fields(
    table: &str,
    id: &str,
    fields: &[&str],
    version: i64,
) -> laravel::Result<()> {
    let fields = text_array(fields);
    db::query!(
        "INSERT INTO sync_field_versions (table_name, record_id, field, version) SELECT {table}, {id}, unnest({fields}::text[]), {version}
        ON CONFLICT (table_name, record_id, field) DO UPDATE SET version = excluded.version"
    )
    .insert()
    .await?;

    Ok(())
}

/// Logs an update that wrote no column, for fields that keep the server's value but take a new
/// version, so the next pull corrects the device. The caller holds the sync lock. The row's
/// groups come from the same SQL function as its trigger's, and `sync_log_change` drops a null or
/// repeated group as it does for the trigger.
pub(crate) async fn log_fields(
    table: &Table<'_>,
    id: &str,
    fields: &[&str],
) -> laravel::Result<()> {
    let sql = format!(
        "SELECT sync_log_change($1, $2, 'update', {groups}(t), $3::text[]) FROM {name} AS t WHERE t.{key}::text = $2",
        groups = identifier(&format!("{}_sync_groups", table.name)),
        name = identifier(table.name),
        key = identifier(table.key),
    );

    db::default_connection()?
        .query(AssertSqlSafe(sql))
        .bind(table.name)
        .bind(id)
        .bind(text_array(fields))
        .statement()
        .await?;

    Ok(())
}

/// One new outcome, under its key.
pub(crate) struct NewOutcome<'a> {
    pub(crate) key: OutcomeKey,
    pub(crate) result: &'a Map<String, Value>,
}

/// Stores each new outcome under its key, in one statement. The unique index on the key makes a
/// duplicate fail the push, so two overlapping sends of one change can never store two outcomes.
pub(crate) async fn store(
    outcomes: &[NewOutcome<'_>],
    user_id: &str,
    device_id: &str,
) -> laravel::Result<()> {
    if outcomes.is_empty() {
        return Ok(());
    }

    let rows: Vec<Value> = outcomes
        .iter()
        .map(|outcome| {
            json!({
                "table_name": outcome.key.table,
                "record_id": outcome.key.id,
                "op": outcome.key.op,
                "field": outcome.key.field,
                "base": outcome.key.base,
                "value_hash": outcome.key.value_hash,
                "outcome": outcome.result["outcome"],
                "reason": outcome.result.get("reason"),
                "result": outcome.result,
            })
        })
        .collect();
    let rows = Value::Array(rows).to_string();

    db::query!(
        "INSERT INTO sync_mutations (table_name, record_id, op, field, base, value_hash, outcome, reason, result, user_id, device_id)
        SELECT r.table_name, r.record_id, r.op, r.field, r.base, r.value_hash, r.outcome, r.reason, r.result, {user_id}, {device_id}
        FROM json_to_recordset({rows}::json) AS r (table_name text, record_id text, op text, field text, base bigint, value_hash text, outcome text, reason text, result jsonb)"
    )
    .insert()
    .await?;

    Ok(())
}

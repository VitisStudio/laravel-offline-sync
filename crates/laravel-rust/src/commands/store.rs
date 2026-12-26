//! Every Postgres statement of the commands lane, as the PHP package's `PostgresCommandStore`
//! holds them.

use std::collections::HashMap;

use laravel::db;
use serde_json::{Map, Value, json};

use crate::enums::{CommandStatus, RejectionReason};
use crate::pull::store::text_array;
use crate::push::request::PushedCommand;

/// Ids per query, well under Postgres's limit of 65,535 bound parameters.
const CHUNK: usize = 1000;

/// A `sync_commands` row, its JSON columns parsed.
pub(crate) struct StoredCommand {
    pub(crate) id: String,
    pub(crate) user_id: String,
    pub(crate) seq: i64,
    pub(crate) name: String,
    pub(crate) payload: Map<String, Value>,
    pub(crate) status: CommandStatus,
    pub(crate) reason: Option<RejectionReason>,
    pub(crate) message: Option<String>,
    pub(crate) result: Option<Value>,
}

const NUL_PAYLOAD: &str = "The payload holds a NUL character, which the server cannot store.";

/// Stores each command as pending, or as refused when its payload holds a NUL character, which
/// `jsonb` cannot hold: failing the push would leave the device sending the same payload for good.
/// A command id that the table already holds, or a seq that the device already used, writes
/// nothing, so a resend changes nothing.
pub(crate) async fn insert(
    user_id: &str,
    device: &str,
    commands: &[PushedCommand],
) -> laravel::Result<()> {
    for chunk in commands.chunks(CHUNK) {
        let rows = Value::Array(
            chunk
                .iter()
                .map(|command| {
                    let payload = replace_nul(&command.payload);
                    let mut row = json!({
                        "id": command.id,
                        "seq": command.seq,
                        "name": command.name,
                        "status": CommandStatus::Pending,
                    });
                    if payload != command.payload {
                        row["status"] = json!(CommandStatus::Refused);
                        row["reason"] = json!(RejectionReason::Validation);
                        row["message"] = json!(NUL_PAYLOAD);
                    }
                    row["payload"] = Value::Object(payload);

                    row
                })
                .collect(),
        )
        .to_string();

        db::query!(
            "INSERT INTO sync_commands (id, user_id, device_id, seq, name, payload, status, reason, message)
            SELECT c->>'id', {user_id}, {device}, (c->>'seq')::bigint, c->>'name', c->'payload', c->>'status', c->>'reason', c->>'message'
            FROM jsonb_array_elements({rows}::jsonb) WITH ORDINALITY AS pushed(c, n)
            ORDER BY n
            ON CONFLICT DO NOTHING"
        )
        .insert()
        .await?;
    }

    Ok(())
}

/// The payload with each NUL character replaced by U+FFFD, the Unicode replacement character.
fn replace_nul(payload: &Map<String, Value>) -> Map<String, Value> {
    fn text(text: &str) -> String {
        text.replace('\0', "\u{fffd}")
    }

    fn value(json: &Value) -> Value {
        match json {
            Value::String(string) => Value::String(text(string)),
            Value::Array(items) => items.iter().map(value).collect(),
            Value::Object(members) => Value::Object(replace_nul(members)),
            scalar => scalar.clone(),
        }
    }

    payload
        .iter()
        .map(|(key, json)| (text(key), value(json)))
        .collect()
}

/// The device's pending commands that may run now, locked, in seq order: each one whose lower
/// seqs are all stored. Everything after the first missing seq waits.
pub(crate) async fn runnable(device: &str) -> laravel::Result<Vec<StoredCommand>> {
    // Seqs start at 1 and are unique per device, so a seq equals its place in seq order exactly
    // when no lower seq is missing.
    select(db::query!(
        "SELECT id, user_id, seq, name, payload::text AS payload, status, reason, message, result::text AS result
        FROM sync_commands WHERE device_id = {device} AND status = 'pending' AND seq <= (
            SELECT max(seq) FROM (
                SELECT seq, row_number() OVER (ORDER BY seq) AS place FROM sync_commands WHERE device_id = {device}
            ) AS stored WHERE seq = place
        ) ORDER BY seq FOR UPDATE"
    ))
    .await
}

pub(crate) async fn settle(
    id: &str,
    status: CommandStatus,
    reason: Option<RejectionReason>,
    message: Option<&str>,
    result: Option<&Value>,
) -> laravel::Result<()> {
    let status = enum_value(&status)?;
    let reason = reason.as_ref().map(enum_value).transpose()?;
    let result = result.map(Value::to_string);

    db::query!(
        "UPDATE sync_commands SET status = {status}, reason = {reason}, message = {message}, result = {result}::jsonb, updated_at = now() WHERE id = {id}"
    )
    .update()
    .await?;

    Ok(())
}

/// The stored commands with these ids, by id.
pub(crate) async fn find(ids: &[&str]) -> laravel::Result<HashMap<String, StoredCommand>> {
    let mut ids = ids.to_vec();
    ids.sort_unstable();
    ids.dedup();
    let mut found = HashMap::new();

    for chunk in ids.chunks(CHUNK) {
        let chunk = text_array(chunk);
        let rows = select(db::query!(
            "SELECT id, user_id, seq, name, payload::text AS payload, status, reason, message, result::text AS result
            FROM sync_commands WHERE id = ANY({chunk}::text[])"
        ))
        .await?;

        found.extend(rows.into_iter().map(|row| (row.id.clone(), row)));
    }

    Ok(found)
}

async fn select(query: db::Query<'_>) -> laravel::Result<Vec<StoredCommand>> {
    query
        .select()
        .await?
        .iter()
        .map(|row| {
            let result: Option<String> = row.try_get("result")?;
            let reason: Option<String> = row.try_get("reason")?;

            Ok(StoredCommand {
                id: row.try_get("id")?,
                user_id: row.try_get("user_id")?,
                seq: row.try_get("seq")?,
                name: row.try_get("name")?,
                payload: serde_json::from_str(&row.try_get::<String>("payload")?)?,
                status: serde_json::from_value(Value::String(row.try_get("status")?))?,
                reason: reason
                    .map(|reason| serde_json::from_value(Value::String(reason)))
                    .transpose()?,
                message: row.try_get("message")?,
                result: result
                    .map(|result| serde_json::from_str(&result))
                    .transpose()?,
            })
        })
        .collect()
}

fn enum_value<T: serde::Serialize>(value: &T) -> laravel::Result<String> {
    match serde_json::to_value(value)? {
        Value::String(value) => Ok(value),
        value => Err(laravel::Error::msg(format!("{value} is not a wire value"))),
    }
}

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

/// Stores each command as pending. A command id that the table already holds, or a seq that the
/// device already used, writes nothing, so a resend changes nothing.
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
                    json!({
                        "id": command.id,
                        "seq": command.seq,
                        "name": command.name,
                        "payload": command.payload,
                    })
                })
                .collect(),
        )
        .to_string();

        db::query!(
            "INSERT INTO sync_commands (id, user_id, device_id, seq, name, payload, status)
            SELECT c->>'id', {user_id}, {device}, (c->>'seq')::bigint, c->>'name', c->'payload', 'pending'
            FROM jsonb_array_elements({rows}::jsonb) WITH ORDINALITY AS pushed(c, n)
            ORDER BY n
            ON CONFLICT DO NOTHING"
        )
        .insert()
        .await?;
    }

    Ok(())
}

/// The device's pending commands that may run now, locked, in seq order: each one whose lower
/// seqs are all stored and settled. Everything after the first missing seq waits.
pub(crate) async fn runnable(device: &str) -> laravel::Result<Vec<StoredCommand>> {
    let pending = select(db::query!(
        "SELECT id, user_id, seq, name, payload::text AS payload, status, reason, message, result::text AS result
        FROM sync_commands WHERE device_id = {device} AND status = 'pending' ORDER BY seq FOR UPDATE"
    ))
    .await?;

    let Some(first) = pending.first() else {
        return Ok(Vec::new());
    };
    let first_seq = first.seq;

    // Seqs start at 1 and are unique per device, so every lower seq is settled exactly when the
    // settled rows below the first pending one number one less than its seq.
    let settled = db::query!(
        "SELECT count(*) FROM sync_commands WHERE device_id = {device} AND seq < {first_seq} AND status <> 'pending'"
    )
    .scalar::<i64>()
    .await?
    .unwrap_or(0);

    Ok(pending
        .into_iter()
        .zip(settled + 1..)
        .take_while(|(row, next)| row.seq == *next)
        .map(|(row, _)| row)
        .collect())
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

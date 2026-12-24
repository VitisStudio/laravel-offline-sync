//! The pull rows of a user's own commands, which the log lists in the user's reserved group, as
//! the PHP package's `CommandRows` builds them.

use serde_json::{Map, Value, json};

use super::store;
use crate::pull::store::{Listed, field_versions};

pub(crate) const TABLE: &str = "sync_commands";

/// The fields of a command row, as its trigger logs them.
const FIELDS: [&str; 7] = [
    "seq", "name", "payload", "status", "reason", "message", "result",
];

pub(crate) async fn rows(user_id: &str, listed: &[Listed]) -> laravel::Result<Value> {
    let ids: Vec<&str> = listed.iter().map(|(id, _)| id.as_str()).collect();
    let mut stored = store::find(&ids).await?;
    stored.retain(|_, row| row.user_id == user_id);
    let own: Vec<&str> = stored.keys().map(String::as_str).collect();
    let versions = field_versions(TABLE, &own).await?;
    let (mut upserted, mut deleted) = (Vec::new(), Vec::new());

    for (id, groups) in listed {
        let Some(row) = stored.get(id) else {
            deleted.push(Value::String(id.clone()));
            continue;
        };
        let field_versions: Map<String, Value> = FIELDS
            .iter()
            .filter_map(|field| {
                let version = versions.get(id)?.get(*field)?;
                Some(((*field).to_owned(), json!(version)))
            })
            .collect();

        upserted.push(json!({
            "id": row.id,
            "seq": row.seq,
            "name": row.name,
            "payload": row.payload,
            "status": row.status,
            "reason": row.reason,
            "message": row.message,
            "result": row.result,
            "_field_versions": field_versions,
            "_groups": groups,
        }));
    }

    Ok(json!({ "upserted": upserted, "deleted": deleted }))
}

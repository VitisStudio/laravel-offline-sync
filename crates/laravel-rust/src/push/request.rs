//! A push body, parsed at the boundary against protocol/schemas/push-request.json, as the PHP
//! package's `PushRequest` does. Anything that does not match is an [`InvalidPush`], a 422, so the
//! core only ever sees a well-formed push.

use std::collections::HashSet;

use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};

use crate::enums::ChangeOperation;

/// The largest version a JSON integer holds exactly, 2^53 - 1.
const MAX_VERSION: u64 = 9_007_199_254_740_991;

/// The push body does not match the push schema: a client bug.
#[derive(Debug, PartialEq, Eq)]
pub(crate) struct InvalidPush(pub(crate) String);

pub(crate) struct PushRequest {
    pub(crate) device: String,
    pub(crate) changes: Vec<PushedChange>,
    pub(crate) commands: Vec<PushedCommand>,
}

/// One entry of a push's `changes`.
pub(crate) struct PushedChange {
    pub(crate) table: String,
    pub(crate) id: String,
    pub(crate) op: ChangeOperation,
    /// In the order the push sent them. Empty for a delete.
    pub(crate) fields: Vec<(String, PushedField)>,
    /// The hash of the whole `fields` object, `None` for a delete.
    pub(crate) hash: Option<String>,
}

/// One pushed field: its value, the version its edit began from, and the hash of the value.
pub(crate) struct PushedField {
    pub(crate) value: Value,
    /// `None` for a create, which has no base versions.
    pub(crate) base: Option<i64>,
    pub(crate) hash: String,
}

/// One entry of a push's `commands`.
pub(crate) struct PushedCommand {
    pub(crate) id: String,
    pub(crate) seq: i64,
    pub(crate) name: String,
    pub(crate) payload: Map<String, Value>,
}

/// The key that `sync_mutations` stores an outcome under, so that a resend finds it.
#[derive(Clone, Debug, PartialEq, Eq, Hash)]
pub(crate) struct OutcomeKey {
    pub(crate) table: String,
    pub(crate) id: String,
    pub(crate) op: ChangeOperation,
    pub(crate) field: Option<String>,
    pub(crate) base: Option<i64>,
    pub(crate) value_hash: Option<String>,
}

impl PushedChange {
    /// Whether the id holds a NUL character. Postgres has no text with one, so a query that
    /// carries such an id fails.
    pub(crate) fn has_nul_id(&self) -> bool {
        self.id.contains('\0')
    }

    /// The key of this change's record result.
    pub(crate) fn record_key(&self) -> OutcomeKey {
        self.key(None, None, self.hash.clone())
    }

    pub(crate) fn field_key(&self, field: &str, pushed: &PushedField) -> OutcomeKey {
        self.key(
            Some(field.to_owned()),
            pushed.base,
            Some(pushed.hash.clone()),
        )
    }

    fn key(&self, field: Option<String>, base: Option<i64>, hash: Option<String>) -> OutcomeKey {
        OutcomeKey {
            table: self.table.clone(),
            id: self.id.clone(),
            op: self.op,
            field,
            base,
            value_hash: hash,
        }
    }
}

impl PushRequest {
    pub(crate) fn parse(body: &[u8]) -> Result<Self, InvalidPush> {
        let Ok(Value::Object(push)) = serde_json::from_slice::<Value>(body) else {
            return invalid("The push body must be a JSON object.");
        };
        let all = ["cursor", "device", "changes", "commands"];
        keys(&push, &all, &all, "The push")?;

        if !is_version(&push["cursor"]) {
            return invalid("cursor must be a version.");
        }

        let device = match &push["device"] {
            Value::String(device) if is_record_id(device) => device.clone(),
            _ => return invalid("device must be a string of 1 to 255 characters."),
        };

        let (Value::Array(changes), Value::Array(commands)) = (&push["changes"], &push["commands"])
        else {
            return invalid("changes and commands must be arrays.");
        };

        let mut seen = HashSet::new();
        let mut parsed = Vec::with_capacity(changes.len());

        for (i, change) in changes.iter().enumerate() {
            let change = parse_change(change, &format!("changes[{i}]"))?;

            if !seen.insert((change.table.clone(), change.id.clone())) {
                return invalid(&format!(
                    "changes[{i}]: a push holds at most one change for each table and id."
                ));
            }

            parsed.push(change);
        }

        Ok(Self {
            device,
            changes: parsed,
            commands: commands
                .iter()
                .enumerate()
                .map(|(i, command)| parse_command(command, i))
                .collect::<Result<_, _>>()?,
        })
    }
}

fn parse_change(change: &Value, at: &str) -> Result<PushedChange, InvalidPush> {
    let Value::Object(change) = change else {
        return invalid(&format!("{at} must be an object."));
    };

    let op = match change.get("op") {
        Some(Value::String(op)) => match op.as_str() {
            "create" => ChangeOperation::Create,
            "update" => ChangeOperation::Update,
            "delete" => ChangeOperation::Delete,
            _ => return invalid(&format!("{at}.op must be create, update or delete.")),
        },
        _ => return invalid(&format!("{at}.op must be create, update or delete.")),
    };

    let required: &[&str] = if op == ChangeOperation::Delete {
        &["table", "id", "op"]
    } else {
        &["table", "id", "op", "fields"]
    };
    keys(change, required, required, at)?;

    let table = match &change["table"] {
        Value::String(table) if is_name(table) => table.clone(),
        _ => return invalid(&format!("{at}.table must be a table name.")),
    };

    let id = match &change["id"] {
        Value::String(id) if is_record_id(id) => id.clone(),
        _ => return invalid(&format!("{at}.id must be a string of 1 to 255 characters.")),
    };

    if op == ChangeOperation::Delete {
        return Ok(PushedChange {
            table,
            id,
            op,
            fields: Vec::new(),
            hash: None,
        });
    }

    let fields_value = &change["fields"];
    let fields = match fields_value {
        Value::Object(fields) if !fields.is_empty() => fields,
        _ => {
            return invalid(&format!(
                "{at}.fields must be an object with at least one field."
            ));
        }
    };

    let mut parsed = Vec::with_capacity(fields.len());

    for (name, field) in fields {
        let field_at = format!("{at}.fields.{name}");

        if !is_name(name) {
            return invalid(&format!("{field_at}: a field name is lowercase ASCII."));
        }

        let Value::Object(field) = field else {
            return invalid(&format!("{field_at} must be an object."));
        };

        let allowed: &[&str] = if op == ChangeOperation::Update {
            &["value", "base"]
        } else {
            &["value"]
        };
        keys(field, allowed, allowed, &field_at)?;

        let base = if op == ChangeOperation::Update {
            if !is_version(&field["base"]) {
                return invalid(&format!("{field_at}.base must be a version."));
            }
            field["base"].as_i64()
        } else {
            None
        };

        parsed.push((
            name.clone(),
            PushedField {
                value: field["value"].clone(),
                base,
                hash: hash(&field["value"]),
            },
        ));
    }

    Ok(PushedChange {
        table,
        id,
        op,
        fields: parsed,
        hash: Some(hash(fields_value)),
    })
}

fn parse_command(command: &Value, i: usize) -> Result<PushedCommand, InvalidPush> {
    let at = format!("commands[{i}]");
    let Value::Object(command) = command else {
        return invalid(&format!("{at} must be an object."));
    };
    let all = ["id", "seq", "name", "payload"];
    keys(command, &all, &all, &at)?;

    match (
        &command["id"],
        command["seq"].as_i64(),
        &command["name"],
        &command["payload"],
    ) {
        (Value::String(id), Some(seq), Value::String(name), Value::Object(payload))
            if is_record_id(id) && seq >= 1 && is_command_name(name) =>
        {
            Ok(PushedCommand {
                id: id.clone(),
                seq,
                name: name.clone(),
                payload: payload.clone(),
            })
        }
        _ => invalid(&format!(
            "{at} must have a string id, a positive integer seq, a dotted lowercase name and an object payload."
        )),
    }
}

fn keys(
    object: &Map<String, Value>,
    required: &[&str],
    allowed: &[&str],
    at: &str,
) -> Result<(), InvalidPush> {
    let missing: Vec<&str> = required
        .iter()
        .copied()
        .filter(|key| !object.contains_key(*key))
        .collect();

    if !missing.is_empty() {
        return invalid(&format!("{at} is missing {}.", missing.join(", ")));
    }

    let unknown: Vec<&str> = object
        .keys()
        .map(String::as_str)
        .filter(|key| !allowed.contains(key))
        .collect();

    if !unknown.is_empty() {
        return invalid(&format!("{at} has unknown keys: {}.", unknown.join(", ")));
    }

    Ok(())
}

fn invalid<T>(message: &str) -> Result<T, InvalidPush> {
    Err(InvalidPush(message.to_owned()))
}

fn is_version(value: &Value) -> bool {
    value.as_u64().is_some_and(|version| version <= MAX_VERSION)
}

fn is_record_id(value: &str) -> bool {
    !value.is_empty() && value.chars().count() <= 255
}

/// `^[a-z][a-z0-9_]*$`
fn is_name(name: &str) -> bool {
    let mut bytes = name.bytes();

    bytes.next().is_some_and(|byte| byte.is_ascii_lowercase())
        && bytes.all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit() || byte == b'_')
}

/// `^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$`
pub(crate) fn is_command_name(name: &str) -> bool {
    name.split('.').all(is_name)
}

/// The lowercase hex SHA-256 of the value as JSON, with object keys sorted and no whitespace.
pub(crate) fn hash(value: &Value) -> String {
    let mut canonical = String::new();
    write_canonical(value, &mut canonical);

    Sha256::digest(canonical.as_bytes())
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect()
}

fn write_canonical(value: &Value, out: &mut String) {
    match value {
        Value::Object(members) => {
            let mut keys: Vec<&String> = members.keys().collect();
            keys.sort_unstable();
            out.push('{');
            for (i, key) in keys.into_iter().enumerate() {
                if i > 0 {
                    out.push(',');
                }
                out.push_str(&json!(key).to_string());
                out.push(':');
                write_canonical(&members[key], out);
            }
            out.push('}');
        }
        Value::Array(items) => {
            out.push('[');
            for (i, item) in items.iter().enumerate() {
                if i > 0 {
                    out.push(',');
                }
                write_canonical(item, out);
            }
            out.push(']');
        }
        scalar => out.push_str(&scalar.to_string()),
    }
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::{InvalidPush, PushRequest, hash};

    fn parse(body: serde_json::Value) -> Result<PushRequest, InvalidPush> {
        PushRequest::parse(body.to_string().as_bytes())
    }

    #[test]
    fn hashes_a_value_with_its_keys_sorted_and_no_whitespace() {
        // `printf '%s' '{"a":[1,"x"],"b":null}' | shasum -a 256`
        assert_eq!(
            hash(&json!({ "b": null, "a": [1, "x"] })),
            "854ef06dc57f5dfed10206344ab2d02e0b6c84b0e19436703a5afd0f1f9f2687"
        );
    }

    #[test]
    fn refuses_each_body_that_breaks_the_push_schema() {
        let bodies = [
            json!({ "cursor": 0, "changes": [], "commands": [] }),
            json!({ "cursor": 0, "device": "d", "changes": [{ "table": "piles", "id": "a", "op": "update", "fields": { "notes": { "value": "x" } } }], "commands": [] }),
            json!({ "cursor": 0, "device": "d", "changes": [{ "table": "piles", "id": "a", "op": "upsert" }], "commands": [] }),
            json!({ "cursor": 0, "device": "d", "changes": [{ "table": "piles", "id": "a", "op": "delete", "fields": { "notes": { "value": 1 } } }], "commands": [] }),
            json!({ "cursor": 0, "device": "d", "changes": [{ "table": "piles", "id": "a", "op": "update", "fields": { "notes": { "value": "x", "base": -1 } } }], "commands": [] }),
            json!({ "cursor": 0, "device": "d", "changes": [
                { "table": "piles", "id": "a", "op": "update", "fields": { "notes": { "value": "x", "base": 1 } } },
                { "table": "piles", "id": "a", "op": "delete" },
            ], "commands": [] }),
            json!({ "cursor": 9_007_199_254_740_992_u64, "device": "d", "changes": [], "commands": [] }),
            json!({ "cursor": 0, "device": "d", "changes": [], "commands": [{ "id": "c", "seq": 0, "name": "pile.note", "payload": {} }] }),
            json!([]),
        ];

        for body in bodies {
            assert!(parse(body.clone()).is_err(), "{body}");
        }
    }

    #[test]
    fn keeps_the_pushed_fields_in_order() {
        let push = parse(json!({ "cursor": 3, "device": "d", "changes": [
            { "table": "piles", "id": "a", "op": "update", "fields": { "notes": { "value": "x", "base": 1 }, "hours": { "value": 7, "base": 2 } } },
        ], "commands": [] }))
        .unwrap();

        let fields: Vec<(&str, Option<i64>)> = push.changes[0]
            .fields
            .iter()
            .map(|(name, field)| (name.as_str(), field.base))
            .collect();
        assert_eq!(fields, [("notes", Some(1)), ("hours", Some(2))]);
    }
}

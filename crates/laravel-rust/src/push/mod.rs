//! `POST /sync/push`: each pushed change merged field by field, and each command run once, each
//! with its outcome, as the PHP package's `Push\Pusher` does.
//!
//! The push runs in one transaction: look up the stored outcomes, lock the pushed rows, then for
//! each change, in a savepoint, the pipes, the field merge and the write, then the commands, then
//! the log, the versions and the new outcomes. A pipe cannot skip a step. Only an infrastructure
//! error escapes, and it fails the whole push, so a push commits all of its outcomes or none.

pub(crate) mod model;
pub(crate) mod request;
pub(crate) mod store;

use std::any::Any;
use std::collections::HashMap;

use laravel::auth::Authenticated;
use laravel::config::Section;
use laravel::container::Inject;
use laravel::db;
use laravel::http::{IntoResponse, Json, Query, Request, Response, StatusCode};
use serde_json::{Map, Value, json};

use self::model::{Locked, Outcomes};
use self::request::{InvalidPush, PushRequest, PushedChange};
use self::store::{NewOutcome, key_id};
use crate::commands::SyncCommands;
use crate::config::SyncConfig;
use crate::devices::{self, Device, KeyBlock, WrongDevice};
use crate::enums::{ChangeOperation, Outcome, RejectionReason};
use crate::groups::{self, SyncGroupResolver};
use crate::log::SyncModels;

/// The largest schema version the query parameter may hold, as the PHP package's pattern allows.
const SCHEMA_DIGITS: usize = 16;

const NUL_ID: &str = "The id holds a NUL character, which the server cannot store.";

#[laravel::query]
pub struct PushQuery {
    schema: Option<String>,
}

/// The user, the groups and the registered device of one push, for the steps that know the
/// model's type.
pub(crate) struct Ctx<'a> {
    pub(crate) user: &'a (dyn Any + Send + Sync),
    pub(crate) groups: &'a [String],
    pub(crate) device: Option<&'a Device>,
}

/// One change while its push runs.
pub(crate) struct Draft {
    pub(crate) change: PushedChange,
    pub(crate) out: Outcomes,
}

/// `POST /sync/push?schema=<version>`, for the users of resolver `R`.
pub async fn push<R: SyncGroupResolver>(
    Authenticated(user): Authenticated<R::User>,
    resolver: Inject<R>,
    models: Inject<SyncModels>,
    commands: Inject<SyncCommands>,
    config: Section<SyncConfig>,
    Query(query): Query<PushQuery>,
    request: Request,
) -> laravel::Result<Response> {
    let Some(schema) = query.schema.as_deref().and_then(schema_version) else {
        return Ok(message(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The schema query parameter must be a non-negative integer.",
        ));
    };

    if schema != config.schema {
        return Ok(message(
            StatusCode::CONFLICT,
            &format!("This server does not serve schema version {schema}."),
        ));
    }

    let body = request
        .content()
        .map(|bytes| &bytes[..])
        .unwrap_or_default();
    let push = match PushRequest::parse(body) {
        Ok(push) => push,
        Err(InvalidPush(problem)) => {
            return Ok(message(StatusCode::UNPROCESSABLE_ENTITY, &problem));
        }
    };

    let user_id = groups::user_id(&user)?;
    let token = resolver.token_id(&user);
    let device = match devices::resolve(&user_id, &push.device, token.as_deref()).await? {
        Ok(device) => device,
        Err(WrongDevice(problem)) => return Ok(message(StatusCode::FORBIDDEN, problem)),
    };
    let groups = groups::refresh(&*resolver, &user, &user_id).await?;
    let ctx = Ctx {
        user: &user,
        groups: &groups,
        device: device.as_ref(),
    };

    Ok(Json(run(&ctx, &models, &commands, &user_id, push).await?).into_response())
}

/// `^(0|[1-9][0-9]{0,15})$`
fn schema_version(value: &str) -> Option<i64> {
    let digits = !value.is_empty()
        && value.len() <= SCHEMA_DIGITS
        && value.bytes().all(|byte| byte.is_ascii_digit())
        && !(value.len() > 1 && value.starts_with('0'));

    digits.then(|| value.parse().ok()).flatten()
}

async fn run(
    ctx: &Ctx<'_>,
    models: &SyncModels,
    commands: &SyncCommands,
    user_id: &str,
    push: PushRequest,
) -> laravel::Result<Value> {
    let PushRequest {
        device,
        changes,
        commands: pushed,
    } = push;

    db::transaction(async |_| {
        let readable: Vec<&PushedChange> = changes
            .iter()
            .filter(|change| !change.has_nul_id())
            .collect();
        let stored = store::stored(&keys(&readable), user_id).await?;
        let mut locked = lock(ctx, models, &readable).await?;
        let mut drafts = Vec::with_capacity(changes.len());

        for change in changes {
            let mut draft = Draft {
                change,
                out: Outcomes::default(),
            };
            resolve(ctx, models, &stored, &mut locked, &mut draft).await?;
            drafts.push(draft);
        }

        let commands =
            crate::commands::run::run(commands, ctx.user, user_id, &device, &pushed).await?;

        // Every write to a synced table is done. From here the transaction holds the sync lock.
        store::log_now().await?;
        version(models, &mut drafts).await?;

        let outcomes: Vec<NewOutcome<'_>> = drafts.iter().flat_map(new_outcomes).collect();
        store::store(&outcomes, user_id, &device).await?;

        Ok(json!({
            "changes": drafts.iter().map(response).collect::<Vec<_>>(),
            "commands": commands,
        }))
    })
    .await
}

/// The outcome key of every record result and field result the push may already hold.
fn keys(changes: &[&PushedChange]) -> Vec<request::OutcomeKey> {
    changes
        .iter()
        .flat_map(|change| {
            std::iter::once(change.record_key()).chain(
                change
                    .fields
                    .iter()
                    .map(|(field, pushed)| change.field_key(field, pushed)),
            )
        })
        .collect()
}

/// Locks each synced table's pushed rows, the tables in the order the push first names them.
async fn lock(
    ctx: &Ctx<'_>,
    models: &SyncModels,
    changes: &[&PushedChange],
) -> laravel::Result<HashMap<String, Locked>> {
    let mut tables: Vec<(&str, Vec<&str>, Vec<&str>)> = Vec::new();

    for change in changes {
        let index = match tables.iter().position(|(table, ..)| *table == change.table) {
            Some(index) => index,
            None => {
                tables.push((&change.table, Vec::new(), Vec::new()));
                tables.len() - 1
            }
        };
        tables[index].1.push(&change.id);
        if change.op != ChangeOperation::Create {
            tables[index].2.push(&change.id);
        }
    }

    let mut locked = HashMap::new();

    for (table, ids, edits) in tables {
        if let Some(model) = models
            .models()
            .iter()
            .find(|model| model.table.table == table)
        {
            let rows = model.push.lock(ctx, model, ids, edits).await?;
            locked.insert(table.to_owned(), rows);
        }
    }

    Ok(locked)
}

async fn resolve(
    ctx: &Ctx<'_>,
    models: &SyncModels,
    stored: &HashMap<String, Map<String, Value>>,
    locked: &mut HashMap<String, Locked>,
    draft: &mut Draft,
) -> laravel::Result<()> {
    let change = &draft.change;
    let out = &mut draft.out;

    if change.has_nul_id() {
        out.refuse(RejectionReason::Validation, Some(NUL_ID.to_owned()), None);
        return Ok(());
    }

    if let Some(record) = stored.get(&key_id(&change.record_key())) {
        out.record = Some(record.clone());
        out.record_stored = true;
        return Ok(());
    }

    let Some(model) = models
        .models()
        .iter()
        .find(|model| model.table.table == change.table)
    else {
        out.refuse(
            RejectionReason::Validation,
            Some(format!("{} is not a synced table.", change.table)),
            None,
        );
        return Ok(());
    };

    for (field, pushed) in &change.fields {
        if let Some(result) = stored.get(&key_id(&change.field_key(field, pushed))) {
            out.fields
                .insert(field.clone(), Value::Object(result.clone()));
            out.stored_fields.insert(field.clone());
        }
    }

    // A resend of field results gets them back and changes nothing, whatever happened since,
    // even after the device registered again and its old block no longer passes the key check.
    if !change.fields.is_empty() && out.stored_fields.len() == change.fields.len() {
        return Ok(());
    }

    if let Some(problem) = key_refusal(change, &model.table, ctx.device) {
        out.refuse(RejectionReason::Validation, Some(problem), None);
        return Ok(());
    }

    let rows = locked
        .get_mut(&change.table)
        .expect("the push locks every synced table it names");

    model.push.resolve(ctx, model, rows, draft).await
}

/// Why the change's id or operation is refused before its record is read: a command-only table
/// takes no pushed create or delete, an integer key is a decimal integer, and a new integer id
/// lies in the pushing device's block.
fn key_refusal(
    change: &PushedChange,
    table: &crate::log::SyncedTable,
    device: Option<&Device>,
) -> Option<String> {
    if change.op != ChangeOperation::Update && table.command_only {
        return Some(format!(
            "{} records are created and deleted only through commands.",
            change.table
        ));
    }

    if !table.integer_key {
        return None;
    }

    if !integer_id(&change.id) {
        return Some(format!("A {} id is a decimal integer.", change.table));
    }

    if change.op == ChangeOperation::Create
        && !device.is_some_and(|device| KeyBlock::owns(device, &change.id))
    {
        return Some(
            "A new id must come from the id block of the device that pushes it.".to_owned(),
        );
    }

    None
}

/// A positive decimal integer with no leading zero that fits in a bigint.
fn integer_id(id: &str) -> bool {
    !id.starts_with('0')
        && id.bytes().all(|byte| byte.is_ascii_digit())
        && id.parse::<i64>().is_ok_and(|id| id > 0)
}

/// Gives each overridden field its record's version from this transaction, or logs a new change
/// for a record that wrote no column, then fills every version from the field versions as they
/// stand under the sync lock.
async fn version(models: &SyncModels, drafts: &mut [Draft]) -> laravel::Result<()> {
    let own = store::own_versions().await?;
    let mut written: Vec<(&str, Vec<&str>)> = Vec::new();

    for draft in drafts.iter() {
        if draft.out.row.is_none() {
            continue;
        }

        let (table, id) = (draft.change.table.as_str(), draft.change.id.as_str());
        match written.iter_mut().find(|(name, _)| *name == table) {
            Some((_, ids)) => ids.push(id),
            None => written.push((table, vec![id])),
        }

        if draft.out.stamp.is_empty() {
            continue;
        }

        let stamp: Vec<&str> = draft.out.stamp.iter().map(String::as_str).collect();
        match own.get(&(table.to_owned(), id.to_owned())) {
            Some(version) => store::stamp_fields(table, id, &stamp, *version).await?,
            None => {
                let model = models
                    .models()
                    .iter()
                    .find(|model| model.table.table == table)
                    .expect("a written record is of a synced model");
                store::log_fields(&model.push.table(), id, &stamp).await?;
            }
        }
    }

    let mut versions = HashMap::new();

    for (table, ids) in &written {
        versions.insert(
            (*table).to_owned(),
            crate::pull::store::field_versions(table, ids).await?,
        );
    }

    let overridden = serde_json::to_value(Outcome::Overridden)?;

    for draft in drafts.iter_mut() {
        let Some(row) = &draft.out.row else {
            continue;
        };
        let record_versions = versions
            .get(&draft.change.table)
            .and_then(|versions| versions.get(&draft.change.id));

        for (field, result) in &mut draft.out.fields {
            let Value::Object(result) = result else {
                continue;
            };
            if draft.out.stored_fields.contains(field) || !result.contains_key("version") {
                continue;
            }

            let version = record_versions
                .and_then(|versions| versions.get(field))
                .copied()
                .unwrap_or(0);
            result.insert("version".into(), Value::from(version));

            if result["outcome"] == overridden {
                result.insert(
                    "server_value".into(),
                    row.get(field).cloned().unwrap_or(Value::Null),
                );
            }
        }
    }

    Ok(())
}

/// The outcomes this push decided, each under its key, for `sync_mutations`. A change whose id
/// holds a NUL character stores none, and a resend of it is refused again.
fn new_outcomes(draft: &Draft) -> Vec<NewOutcome<'_>> {
    let (change, out) = (&draft.change, &draft.out);

    if change.has_nul_id() {
        return Vec::new();
    }

    if let Some(record) = &out.record {
        return if out.record_stored {
            Vec::new()
        } else {
            vec![NewOutcome {
                key: change.record_key(),
                result: record,
            }]
        };
    }

    change
        .fields
        .iter()
        .filter(|(field, _)| !out.stored_fields.contains(field))
        .filter_map(|(field, pushed)| {
            let Some(Value::Object(result)) = out.fields.get(field) else {
                return None;
            };
            Some(NewOutcome {
                key: change.field_key(field, pushed),
                result,
            })
        })
        .collect()
}

/// The change's entry in the push response: a record result, or each pushed field's result in
/// the order the push sent the fields.
fn response(draft: &Draft) -> Value {
    let mut entry = Map::new();
    entry.insert("table".into(), Value::String(draft.change.table.clone()));
    entry.insert("id".into(), Value::String(draft.change.id.clone()));

    match &draft.out.record {
        Some(record) => entry.extend(record.clone()),
        None => {
            let fields: Map<String, Value> = draft
                .change
                .fields
                .iter()
                .filter_map(|(field, _)| {
                    Some((field.clone(), draft.out.fields.get(field)?.clone()))
                })
                .collect();
            entry.insert("fields".into(), Value::Object(fields));
        }
    }

    Value::Object(entry)
}

fn message(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({ "message": message }))).into_response()
}

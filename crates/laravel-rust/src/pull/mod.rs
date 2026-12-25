//! `GET /sync/pull`: every change after the cursor in the user's sync groups, the user's own
//! commands among them.

pub(crate) mod store;

use std::any::Any;
use std::collections::HashMap;

use laravel::auth::Authenticated;
use laravel::config::Section;
use laravel::container::Inject;
use laravel::http::{IntoResponse, Json, Query, Response, StatusCode};
use serde_json::{Map, Value, json};

use crate::commands::rows as commands;
use crate::config::SyncConfig;
use crate::groups::{self, SyncGroupResolver};
use crate::log::{SyncModel, SyncModels, Synced, SyncedTable, TriggerState, trigger_state};
use crate::pipes::pull::{BoxFuture, ErasedPullPipe};

/// The largest version a JSON integer holds exactly, 2^53 - 1.
const MAX_VERSION: i64 = 9_007_199_254_740_991;

/// Ids per query, well under Postgres's limit of 65,535 bound parameters.
const CHUNK: usize = 1000;

#[laravel::query]
pub struct PullQuery {
    cursor: Option<String>,
    schema: Option<String>,
}

/// `GET /sync/pull?cursor=<version>&schema=<version>`, for the users of resolver `R`.
pub async fn pull<R: SyncGroupResolver>(
    Authenticated(user): Authenticated<R::User>,
    resolver: Inject<R>,
    models: Inject<SyncModels>,
    config: Section<SyncConfig>,
    Query(query): Query<PullQuery>,
) -> laravel::Result<Response> {
    let (Some(cursor), Some(schema)) = (
        query_integer(query.cursor.as_deref()),
        query_integer(query.schema.as_deref()),
    ) else {
        return Ok(message(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The cursor and schema query parameters must be non-negative integers.",
        ));
    };

    if schema != config.schema {
        return Ok(message(
            StatusCode::CONFLICT,
            &format!("This server does not serve schema version {schema}."),
        ));
    }

    if let Some(problems) = problems(&models).await? {
        // A 5xx tells the client to retry later with the same cursor, so it misses nothing once
        // the model is fixed.
        laravel::report(laravel::Error::msg(format!("{problems} Run sync:check.")));

        return Ok(message(
            StatusCode::INTERNAL_SERVER_ERROR,
            "Sync is misconfigured on the server.",
        ));
    }

    let user_id = groups::user_id(&user)?;
    let groups = groups::refresh(&*resolver, &user, &user_id).await?;
    let tables: Vec<&str> = models
        .iter()
        .map(|table| table.table)
        .chain([commands::TABLE])
        .collect();
    let window = store::read(cursor, &user_id, &tables).await?;

    if window.reset {
        return Ok(respond(window.cursor, true, &[], &[], Map::new()));
    }

    let mut changes = Map::new();

    for (table, listed) in &window.listed {
        if table == commands::TABLE {
            changes.insert(table.clone(), commands::rows(&user_id, listed).await?);
            continue;
        }

        let model = models
            .models()
            .iter()
            .find(|model| model.table.table == *table)
            .expect("the read lists only the models' tables");
        changes.insert(table.clone(), rows(model, &user, &groups, listed).await?);
    }

    Ok(respond(
        window.cursor,
        false,
        &window.joined,
        &window.left,
        changes,
    ))
}

/// A query parameter that holds a version or a schema version, or `None` when it holds anything
/// else.
pub(crate) fn query_integer(value: Option<&str>) -> Option<i64> {
    let value = value?;
    let digits = value.len() <= 16 && value.bytes().all(|byte| byte.is_ascii_digit());

    if !digits || value.is_empty() || (value.len() > 1 && value.starts_with('0')) {
        return None;
    }

    value.parse().ok().filter(|value| *value <= MAX_VERSION)
}

/// Fails closed: one model whose writes do not reach `sync_changes` with their groups refuses
/// the whole pull, rather than skip past that model's changes. A stale trigger logs the wrong
/// fields or groups.
async fn problems(models: &SyncModels) -> laravel::Result<Option<String>> {
    for table in models.iter() {
        if trigger_state(table).await? != TriggerState::Current {
            return Ok(Some(format!(
                "{} has no current sync trigger, so its writes do not reach sync_changes with their groups. Run make:sync-fields for it and migrate.",
                table.model
            )));
        }
    }

    Ok(None)
}

/// The rows of the listed records, split into the ones the user can see and the ids of the rest:
/// deleted, filtered out by a pull pipe, or moved out of the user's groups. A record's groups come
/// from its newest `sync_changes` row, never from the model's code.
async fn rows<U: Send + Sync + 'static>(
    model: &SyncModel,
    user: &U,
    groups: &[String],
    listed: &[store::Listed],
) -> laravel::Result<Value> {
    let in_groups: Vec<&str> = listed
        .iter()
        .filter(|(_, record_groups)| record_groups.iter().any(|group| groups.contains(group)))
        .map(|(id, _)| id.as_str())
        .collect();
    let mut visible = HashMap::new();

    for chunk in in_groups.chunks(CHUNK) {
        let ids = chunk.iter().map(|id| (*id).to_owned()).collect();
        visible.extend((model.load)(&*model.pull_pipes, user, ids).await?);
    }

    let ids: Vec<&str> = visible.keys().map(String::as_str).collect();
    let versions = store::field_versions(model.table.table, &ids).await?;
    let (mut upserted, mut deleted) = (Vec::new(), Vec::new());

    for (id, record_groups) in listed {
        let Some(values) = visible.get(id) else {
            deleted.push(Value::String(id.clone()));
            continue;
        };
        let record_versions = versions.get(id);
        upserted.push(row(&model.table, id, values, record_groups, |field| {
            record_versions.and_then(|versions| versions.get(field).copied())
        }));
    }

    Ok(json!({ "upserted": upserted, "deleted": deleted }))
}

/// A record as the wire sends it: its id, each synced field, the version that last wrote each
/// field, and its groups.
pub(crate) fn row(
    table: &SyncedTable,
    id: &str,
    values: &Map<String, Value>,
    groups: &[String],
    version: impl Fn(&str) -> Option<i64>,
) -> Value {
    let mut row = Map::new();
    row.insert("id".into(), Value::String(id.to_owned()));
    let mut field_versions = Map::new();

    for (field, _) in &table.fields {
        row.insert(
            (*field).to_owned(),
            values.get(*field).cloned().unwrap_or(Value::Null),
        );
        if let Some(version) = version(field) {
            field_versions.insert((*field).to_owned(), json!(version));
        }
    }

    row.insert("_field_versions".into(), Value::Object(field_versions));
    row.insert("_groups".into(), json!(groups));

    Value::Object(row)
}

/// How a pull loads one model's rows: the pipes and the user go in without their types.
pub(crate) type Loader = for<'a> fn(
    &'a (dyn Any + Send + Sync),
    &'a (dyn Any + Send + Sync),
    Vec<String>,
) -> BoxFuture<'a, HashMap<String, Map<String, Value>>>;

/// Loads the rows of `M` with these ids that are not deleted, through the model's pull pipes, as
/// JSON objects by id.
pub(crate) fn load<'a, M: Synced>(
    pipes: &'a (dyn Any + Send + Sync),
    user: &'a (dyn Any + Send + Sync),
    ids: Vec<String>,
) -> BoxFuture<'a, HashMap<String, Map<String, Value>>> {
    Box::pin(async move {
        let pipes = pipes
            .downcast_ref::<Vec<ErasedPullPipe<M>>>()
            .expect("SyncModels keeps each model's pull pipes beside its loader");
        // An id that is not a key of the model names no row, so the pull lists it as deleted.
        let keys: Vec<M::Key> = ids
            .into_iter()
            .filter_map(|id| serde_json::from_value(Value::String(id)).ok())
            .collect();

        if keys.is_empty() {
            return Ok(HashMap::new());
        }

        let mut query = laravel::model::__query::<M>().filter(M::META.key.is_in(keys));

        if let Some(deleted_at) = M::DELETED_AT {
            query = query.filter(deleted_at.is_null());
        }

        for pipe in pipes {
            query = pipe(user, query).await?;
        }

        let mut rows = HashMap::new();

        for row in query.get().await? {
            let Value::Object(values) = serde_json::to_value(&row)? else {
                return Err(laravel::Error::msg(format!(
                    "{} does not serialize to a JSON object",
                    M::META.name
                )));
            };
            rows.insert(M::META.key.get(&row).to_string(), values);
        }

        Ok(rows)
    })
}

fn respond(
    cursor: i64,
    reset: bool,
    joined: &[String],
    left: &[String],
    changes: Map<String, Value>,
) -> Response {
    Json(json!({
        "cursor": cursor,
        "reset": reset,
        "groups": { "joined": joined, "left": left },
        "changes": changes,
    }))
    .into_response()
}

pub(crate) fn message(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({ "message": message }))).into_response()
}

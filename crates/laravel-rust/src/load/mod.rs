//! `POST /sync/load`: the rows of `Lazy`, `Partial` and `OnRequest` models by index key, as a line
//! stream.

use laravel::auth::Authenticated;
use laravel::config::Section;
use laravel::container::Inject;
use laravel::http::{Query, Request, Response, StatusCode};
use serde_json::{Map, Value};

use crate::bootstrap::stream::{self, Part};
use crate::config::SyncConfig;
use crate::enums::LoadStrategy;
use crate::groups::{self, SyncGroupResolver};
use crate::log::SyncModels;
use crate::pull::{message, query_integer, store};

#[laravel::query]
pub struct LoadQuery {
    schema: Option<String>,
}

/// `POST /sync/load?schema=<version>`, for the users of resolver `R`.
pub async fn load<R: SyncGroupResolver>(
    Authenticated(user): Authenticated<R::User>,
    resolver: Inject<R>,
    models: Inject<SyncModels>,
    config: Section<SyncConfig>,
    Query(query): Query<LoadQuery>,
    request: Request,
) -> laravel::Result<Response> {
    let Some(schema) = query_integer(query.schema.as_deref()) else {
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
    let parts = match parse(body, &models) {
        Ok(parts) => parts,
        Err(refusal) => return Ok(message(StatusCode::UNPROCESSABLE_ENTITY, &refusal)),
    };

    let user_id = groups::user_id(&user)?;
    groups::refresh(&*resolver, &user, &user_id).await?;
    let head = store::head(&user_id).await?;
    let groups = head.groups.clone();

    Ok(stream::respond(user, models, parts, groups, head))
}

/// Checks the whole body before any row streams, so a refusal is a 422 and never a cut stream.
fn parse(body: &[u8], models: &SyncModels) -> Result<Vec<Part>, String> {
    let requests = match serde_json::from_slice::<Value>(body) {
        Ok(Value::Object(body)) if body.len() == 1 => match body.get("requests") {
            Some(Value::Array(requests)) if !requests.is_empty() => Some(requests.clone()),
            _ => None,
        },
        _ => None,
    };
    let Some(requests) = requests else {
        return Err(
            r#"The body must be {"requests": [...]} with at least one request."#.to_owned(),
        );
    };

    requests
        .iter()
        .map(|request| one(request, models))
        .collect()
}

fn one(request: &Value, models: &SyncModels) -> Result<Part, String> {
    let shape = || {
        r#"Each request is {"table"} or {"table", "key", "value"}, with a string or integer value."#
            .to_owned()
    };
    let Value::Object(request) = request else {
        return Err(shape());
    };
    let (table, key) = match fields(request) {
        Some(fields) => fields,
        None => return Err(shape()),
    };

    let Some((index, model)) = models
        .models()
        .iter()
        .enumerate()
        .find(|(_, model)| model.table.table == table)
    else {
        return Err(format!("{table} is not a synced table."));
    };
    let model = &model.table;

    if model.load == LoadStrategy::Instant {
        return Err(format!(
            "{table} loads in the bootstrap, not through a load."
        ));
    }

    let Some((key, value)) = key else {
        if model.load != LoadStrategy::Lazy {
            return Err(format!(
                "{table} loads only by an index key: {}.",
                model.load_keys.join(", ")
            ));
        }

        return Ok((index, None));
    };

    let Some(key) = model.load_keys.iter().find(|declared| **declared == key) else {
        return Err(format!("{table} declares no index key {key}."));
    };

    Ok((index, Some((*key, value.clone()))))
}

/// The table, and the key and value when the request has them, or `None` for any other shape.
fn fields(request: &Map<String, Value>) -> Option<(&str, Option<(&str, &Value)>)> {
    let table = request.get("table")?.as_str()?;

    match request.len() {
        1 => Some((table, None)),
        3 => {
            let key = request.get("key")?.as_str()?;
            let value = request.get("value")?;
            let is_key = key.starts_with(|c: char| c.is_ascii_lowercase())
                && key
                    .chars()
                    .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '_');
            let is_value = value.is_string() || value.is_i64();

            (is_key && is_value).then_some((table, Some((key, value))))
        }
        _ => None,
    }
}

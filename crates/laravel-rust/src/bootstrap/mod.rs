//! `GET /sync/bootstrap`: the rows of every `Instant` model in the requested groups, as a line
//! stream.

pub(crate) mod stream;

use laravel::auth::Authenticated;
use laravel::config::Section;
use laravel::container::Inject;
use laravel::http::{Query, Request, Response, StatusCode};

use crate::config::SyncConfig;
use crate::enums::LoadStrategy;
use crate::groups::{self, SyncGroupResolver};
use crate::log::SyncModels;
use crate::pull::{message, query_integer, store};

#[laravel::query]
pub struct BootstrapQuery {
    groups: Option<String>,
    schema: Option<String>,
}

/// `GET /sync/bootstrap?groups=<keys>&schema=<version>`, for the users of resolver `R`.
pub async fn bootstrap<R: SyncGroupResolver>(
    Authenticated(user): Authenticated<R::User>,
    resolver: Inject<R>,
    models: Inject<SyncModels>,
    config: Section<SyncConfig>,
    Query(query): Query<BootstrapQuery>,
    request: Request,
) -> laravel::Result<Response> {
    let schema = query_integer(query.schema.as_deref());
    // An empty groups parameter is a bad request, not an absent one, even though the query
    // reads it as absent.
    let present = request.uri().query().is_some_and(|query| {
        query
            .split('&')
            .any(|pair| pair.split('=').next() == Some("groups"))
    });
    let requested = match query.groups.as_deref() {
        None if present => Err(()),
        None => Ok(None),
        Some(groups) if is_group_list(groups) => Ok(Some(groups)),
        Some(_) => Err(()),
    };

    let (Some(schema), Ok(requested)) = (schema, requested) else {
        return Ok(message(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The schema query parameter must be a non-negative integer, and groups a comma-separated list of group keys.",
        ));
    };

    if schema != config.schema {
        return Ok(message(
            StatusCode::CONFLICT,
            &format!("This server does not serve schema version {schema}."),
        ));
    }

    let user_id = groups::user_id(&user)?;
    groups::refresh(&*resolver, &user, &user_id).await?;
    let head = store::head(&user_id).await?;

    // The rows' groups come from the same read as the end line's, so a group that the user joins
    // or leaves during the stream reaches the client through the next pull.
    let groups = match requested {
        None => head.groups.clone(),
        Some(requested) => {
            let requested: Vec<&str> = requested.split(',').collect();
            head.groups
                .iter()
                .filter(|group| requested.contains(&group.as_str()))
                .cloned()
                .collect()
        }
    };
    let parts = models
        .models()
        .iter()
        .enumerate()
        .filter(|(_, model)| model.table.load == LoadStrategy::Instant)
        .map(|(index, _)| (index, None))
        .collect();

    Ok(stream::respond(user, models, parts, groups, head))
}

/// The PHP package's `^[^,\s]+(,[^,\s]+)*$`, where `\s` is ASCII whitespace.
fn is_group_list(groups: &str) -> bool {
    let unsafe_char = |c: char| matches!(c, ' ' | '\t' | '\n' | '\x0b' | '\x0c' | '\r');

    groups
        .split(',')
        .all(|group| !group.is_empty() && !group.chars().any(unsafe_char))
}

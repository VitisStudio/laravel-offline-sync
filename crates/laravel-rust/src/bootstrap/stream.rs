//! The line stream of a bootstrap and of a load, as the PHP package's `RowStream` writes it: one
//! row line per record the user may see, then the end line. Rows load in chunks of member ids, so
//! memory stays near flat however many rows match.

use std::any::Any;

use laravel::container::Inject;
use laravel::db::{self, AssertSqlSafe};
use laravel::http::{IntoResponse as _, Response, Streamed};
use serde_json::{Map, Value, json};

use crate::log::{SyncModels, Synced, SyncedTable, identifier, literal, tombstone};
use crate::pipes::pull::{BoxFuture, ErasedPullPipe};
use crate::pull::store::{self, StreamHead, text_array};

/// Ids per row query, as the PHP package's `RowStream::CHUNK`.
const CHUNK: usize = 1000;

/// One model of a stream, by its place in [`SyncModels`], and the index key and value that narrow
/// its rows, or none for all of them.
pub(crate) type Part = (usize, Option<(&'static str, Value)>);

/// Streams the parts' rows in the groups, then the end line from `head`, as `application/x-ndjson`.
/// `groups` comes from the same read as `head`, so a group that the user joins or leaves during the
/// stream reaches the client through the next pull.
pub(crate) fn respond<U: Send + Sync + 'static>(
    user: U,
    models: Inject<SyncModels>,
    parts: Vec<Part>,
    groups: Vec<String>,
    head: StreamHead,
) -> Response {
    Streamed::channel(move |sender| async move {
        for (index, narrow) in &parts {
            if groups.is_empty() {
                break;
            }

            let model = &models.models()[*index];
            let members = store::group_members(model.table.table, &groups).await?;

            for ids in members.chunks(CHUNK) {
                let narrow = narrow.as_ref().map(|(key, value)| (*key, value));
                let rows = (model.chunk)(
                    &*model.pull_pipes,
                    &user,
                    &model.table,
                    ids.to_vec(),
                    &groups,
                    narrow,
                )
                .await?;
                let mut lines = String::new();

                for row in rows {
                    lines.push_str(&serde_json::to_string(
                        &json!({ "table": model.table.table, "row": row }),
                    )?);
                    lines.push('\n');
                }

                if !lines.is_empty() {
                    sender.send(lines).await?;
                }
            }
        }

        // The end line comes last, so a stream cut short has none and the client discards it.
        let end = serde_json::to_string(&json!({ "cursor": head.cursor, "groups": head.groups }))?;
        sender.send(end + "\n").await?;

        Ok(())
    })
    .content_type("application/x-ndjson")
    .into_response()
}

/// How a stream reads one chunk of a model's rows: the pipes and the user go in without their
/// types.
pub(crate) type ChunkReader = for<'a> fn(
    &'a (dyn Any + Send + Sync),
    &'a (dyn Any + Send + Sync),
    &'a SyncedTable,
    Vec<String>,
    &'a [String],
    Option<(&'static str, &'a Value)>,
) -> BoxFuture<'a, Vec<Value>>;

/// The rows of `M` with these ids, in these groups, not deleted, and narrowed to the index key's
/// value, through the model's pull pipes, as wire rows. Each row's field versions and groups come
/// from the same statement as its values, so a row never pairs a value with a version from another
/// moment.
pub(crate) fn chunk<'a, M: Synced>(
    pipes: &'a (dyn Any + Send + Sync),
    user: &'a (dyn Any + Send + Sync),
    table: &'a SyncedTable,
    ids: Vec<String>,
    groups: &'a [String],
    narrow: Option<(&'static str, &'a Value)>,
) -> BoxFuture<'a, Vec<Value>> {
    Box::pin(async move {
        let pipes = pipes
            .downcast_ref::<Vec<ErasedPullPipe<M>>>()
            .expect("SyncModels keeps each model's pull pipes beside its reader");
        let keys: Vec<M::Key> = ids
            .into_iter()
            .filter_map(|id| <M::Key as crate::log::SyncKey>::parse(&id))
            .collect();

        if keys.is_empty() {
            return Ok(Vec::new());
        }

        let mut query = laravel::model::__query::<M>().filter(M::META.key.is_in(keys));

        if let Some(deleted_at) = tombstone::<M>() {
            query = query.filter(deleted_at.is_null());
        }

        if let Some((name, value)) = narrow {
            let key = M::LOAD_KEYS
                .iter()
                .find(|key| key.name == name)
                .expect("a load names only the model's own keys");
            let Some(condition) = (key.matches)(name, value) else {
                return Ok(Vec::new());
            };
            query = query.filter(condition);
        }

        for pipe in pipes {
            query = pipe(user, query).await?;
        }

        let inner = query.to_sql()?;
        let name = literal(table.table);
        let key = identifier(table.key);
        let groups: Vec<&str> = groups.iter().map(String::as_str).collect();
        let groups = literal(&text_array(&groups));
        let sql = format!(
            "SELECT t.*, array_to_json(g.groups)::text AS _sync_groups,
    (SELECT coalesce(json_object_agg(v.field, v.version ORDER BY v.field), '{{}}')::text FROM sync_field_versions v WHERE v.table_name = {name} AND v.record_id = g.record_id) AS _sync_field_versions
FROM ({}) t
JOIN sync_record_groups g ON g.table_name = {name} AND g.record_id = t.{key}::text
WHERE g.groups && {groups}::text[]
ORDER BY t.{key}",
            inner.text()
        );
        let connection = match M::META.connection {
            Some(name) => db::connection(name)?,
            None => db::default_connection()?,
        };
        let mut statement = connection.query(AssertSqlSafe(sql));

        for binding in inner.bindings() {
            statement = statement.bind(binding.clone());
        }

        let mut rows = Vec::new();

        for found in statement.select().await? {
            let model = M::from_row(&found)?;
            let Value::Object(values) = serde_json::to_value(&model)? else {
                return Err(laravel::Error::msg(format!(
                    "{} does not serialize to a JSON object",
                    M::META.name
                )));
            };
            let groups: Vec<String> =
                serde_json::from_str(&found.try_get::<String>("_sync_groups")?)?;
            let versions: Map<String, Value> =
                serde_json::from_str(&found.try_get::<String>("_sync_field_versions")?)?;
            let id = M::META.key.get(&model).to_string();

            rows.push(crate::pull::row(table, &id, &values, &groups, |field| {
                versions.get(field).and_then(Value::as_i64)
            }));
        }

        Ok(rows)
    })
}

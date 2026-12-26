//! The steps of a push that know the model's type: the locked load through the user's groups and
//! the pull pipes, the push pipes, the merge of each field, and the write.

use std::any::Any;
use std::collections::{HashMap, HashSet};
use std::marker::PhantomData;

use laravel::db::{self, AssertSqlSafe, Builder};
use serde_json::{Map, Value};

use super::request::PushedChange;
use super::store::{self, Table};
use super::{Ctx, Draft};
use crate::enums::{ChangeOperation, FieldPolicy, Outcome, RejectionReason};
use crate::log::{SyncModel, Synced, tombstone};
use crate::merge::{self, FieldDecision};
use crate::pipes::pull::{BoxFuture, ErasedPullPipe};
use crate::pipes::push::{ErasedPushPipe, PushRecord, PushValues, PushVerdict};

/// Ids per query, well under Postgres's limit of 65,535 bound parameters.
const CHUNK: usize = 1000;

const LEAVES_SCOPE: &str = "The change would move the record out of your sync groups.";

/// The rows of one table that a push locked, and what it knows of the rest of its ids.
pub(crate) struct Locked {
    /// A `HashMap<String, M>` of the rows the user can see, deleted or not, by id.
    rows: Box<dyn Any + Send + Sync>,
    /// The pushed ids that exist outside the user's scope.
    existing: HashSet<String>,
    /// The ids of pushed updates and deletes whose rows were deleted for good while the user's
    /// groups held them.
    gone: HashSet<String>,
    /// The field versions of the locked rows, by id and field.
    versions: HashMap<String, HashMap<String, i64>>,
}

/// One model's push steps, without its type, for the model registry.
pub(crate) trait PushModel: Send + Sync {
    fn table(&self) -> Table<'static>;

    /// Locks every pushed row that the user can see, in key order, so two pushes lock shared rows
    /// in the same order. A field's version changes only in a transaction that writes its row, so
    /// the versions read after the lock hold until the commit.
    fn lock<'a>(
        &'a self,
        ctx: &'a Ctx<'a>,
        model: &'a SyncModel,
        ids: Vec<&'a str>,
        edits: Vec<&'a str>,
    ) -> BoxFuture<'a, Locked>;

    fn resolve<'a>(
        &'a self,
        ctx: &'a Ctx<'a>,
        model: &'a SyncModel,
        locked: &'a mut Locked,
        draft: &'a mut Draft,
    ) -> BoxFuture<'a, ()>;
}

pub(crate) struct Typed<M>(PhantomData<fn() -> M>);

pub(crate) fn erase<M: Synced>() -> Box<dyn PushModel> {
    Box::new(Typed::<M>(PhantomData))
}

impl<M: Synced> PushModel for Typed<M> {
    fn table(&self) -> Table<'static> {
        Table {
            name: M::META.table,
            key: M::META.key.name(),
            created_at: M::META.created_at.map(|stamp| stamp.name),
            updated_at: M::META.updated_at.map(|stamp| stamp.name),
        }
    }

    fn lock<'a>(
        &'a self,
        ctx: &'a Ctx<'a>,
        model: &'a SyncModel,
        ids: Vec<&'a str>,
        edits: Vec<&'a str>,
    ) -> BoxFuture<'a, Locked> {
        Box::pin(async move {
            let keys: Vec<M::Key> = ids.iter().filter_map(|id| key::<M>(id)).collect();
            let mut rows: HashMap<String, M> = HashMap::new();

            for chunk in keys.chunks(CHUNK) {
                let query = visible::<M>(ctx, model, chunk.to_vec()).await?;

                for row in query
                    .order_by(M::META.key.asc())
                    .lock_for_update()
                    .get()
                    .await?
                {
                    rows.insert(M::META.key.get(&row).to_string(), row);
                }
            }

            // A change to an id that exists outside the user's scope must not learn that it exists.
            let mut hidden: Vec<&str> = ids
                .iter()
                .copied()
                .filter(|id| key::<M>(id).is_some() && !rows.contains_key(*id))
                .collect();
            hidden.sort_unstable();
            hidden.dedup();
            let existing = store::existing(&self.table(), &hidden).await?;

            // sync_record_groups keeps a deleted record's last groups, so an edit of a row deleted
            // for good is told apart from an id the user never had.
            let missing: Vec<&str> = edits
                .into_iter()
                .filter(|id| hidden.binary_search(id).is_ok() && !existing.contains(*id))
                .collect();
            let gone = store::gone(M::META.table, &missing, ctx.groups).await?;
            let locked_ids: Vec<&str> = rows.keys().map(String::as_str).collect();
            let versions = crate::pull::store::field_versions(M::META.table, &locked_ids).await?;

            Ok(Locked {
                rows: Box::new(rows),
                existing,
                gone,
                versions,
            })
        })
    }

    fn resolve<'a>(
        &'a self,
        ctx: &'a Ctx<'a>,
        model: &'a SyncModel,
        locked: &'a mut Locked,
        draft: &'a mut Draft,
    ) -> BoxFuture<'a, ()> {
        Box::pin(async move {
            let change = &draft.change;
            let out = &mut draft.out;

            // An id the key type writes another way, such as a ULID in uppercase, would reach the
            // log and the client under a second spelling, so it names no record.
            if key::<M>(&change.id).is_none() {
                out.refuse(
                    RejectionReason::Validation,
                    Some(format!(
                        "The id is not a {} key as the server writes it.",
                        M::META.name
                    )),
                    None,
                );
                return Ok(());
            }

            let rows = locked
                .rows
                .downcast_mut::<HashMap<String, M>>()
                .expect("the lock keeps the rows of the model it resolves");
            let row = rows.remove(&change.id);
            let push = Push::<M> {
                ctx,
                model,
                change,
                _model: PhantomData,
            };

            let gone = locked.gone.contains(&change.id);

            match change.op {
                ChangeOperation::Delete => push.delete(out, row, gone).await,
                ChangeOperation::Update => {
                    let versions = locked.versions.remove(&change.id).unwrap_or_default();
                    push.update(out, row, gone, &versions).await
                }
                ChangeOperation::Create => {
                    let elsewhere = locked.existing.contains(&change.id);
                    push.create(out, row, elsewhere).await
                }
            }
        })
    }
}

/// The key that `id` spells, when the key type writes it the same way.
fn key<M: Synced>(id: &str) -> Option<M::Key> {
    <M::Key as crate::log::SyncKey>::parse(id).filter(|key| key.to_string() == id)
}

/// The rows of `M` with these keys that the user can see: in the user's groups, as the row's
/// trigger computes them, and through the pull pipes. Soft-deleted rows count, so a delete is told
/// apart from an id the user may not touch.
async fn visible<M: Synced>(
    ctx: &Ctx<'_>,
    model: &SyncModel,
    keys: Vec<M::Key>,
) -> laravel::Result<Builder<M>> {
    let pipes = model
        .pull_pipes
        .downcast_ref::<Vec<ErasedPullPipe<M>>>()
        .expect("SyncModels keeps each model's pull pipes beside its push steps");
    let overlap = store::groups_overlap(M::META.table, ctx.groups);
    let mut query = laravel::model::__query::<M>()
        .filter(M::META.key.is_in(keys))
        .filter(db::raw!(AssertSqlSafe(overlap)));

    for pipe in pipes {
        query = pipe(ctx.user, query).await?;
    }

    Ok(query)
}

/// One change of model `M`, as the push resolves it.
struct Push<'a, M> {
    ctx: &'a Ctx<'a>,
    model: &'a SyncModel,
    change: &'a PushedChange,
    _model: PhantomData<fn() -> M>,
}

/// The outcome of one change while its push runs: either a record result or field results.
#[derive(Default)]
pub(crate) struct Outcomes {
    pub(crate) record: Option<Map<String, Value>>,
    pub(crate) record_stored: bool,
    pub(crate) fields: Map<String, Value>,
    pub(crate) stored_fields: HashSet<String>,
    /// Overridden fields, which take the record's new version.
    pub(crate) stamp: Vec<String>,
    /// The row as written, for the versions and the server values of overridden fields.
    pub(crate) row: Option<Map<String, Value>>,
}

impl Outcomes {
    pub(crate) fn refuse(
        &mut self,
        reason: RejectionReason,
        message: Option<String>,
        server_fields: Option<Map<String, Value>>,
    ) {
        self.fields.clear();
        self.stored_fields.clear();
        self.stamp.clear();
        self.row = None;

        let mut record = Map::new();
        record.insert("outcome".into(), wire(Outcome::Rejected));
        record.insert("reason".into(), wire(reason));
        if let Some(message) = message {
            record.insert("message".into(), Value::String(message));
        }
        if let Some(fields) = server_fields.filter(|fields| !fields.is_empty()) {
            record.insert("server_fields".into(), Value::Object(fields));
        }
        self.record = Some(record);
    }

    fn applied(&mut self) {
        self.record = Some(Map::from_iter([(
            "outcome".to_owned(),
            wire(Outcome::Applied),
        )]));
    }

    /// The result of a field that the merge did not refuse. An applied or merged value is
    /// written, as the pipes left it. A value that a pipe changed, and a field whose policy keeps
    /// the server's value, is overridden, and it takes the record's new version all the same.
    fn written(
        &mut self,
        decision: FieldDecision,
        field: &str,
        pushed: &Value,
        piped: Value,
        writes: &mut Map<String, Value>,
    ) {
        let mut outcome = decision.outcome();

        if decision.writes() {
            if piped != *pushed {
                outcome = Outcome::Overridden;
            }
            writes.insert(field.to_owned(), piped);
        }

        let mut result = Map::new();
        result.insert("outcome".into(), wire(outcome));
        result.insert("version".into(), Value::Null);

        if outcome == Outcome::Overridden {
            self.stamp.push(field.to_owned());
            result.insert("server_value".into(), Value::Null);
        }

        self.fields.insert(field.to_owned(), Value::Object(result));
    }
}

impl<'a, M: Synced> Push<'a, M> {
    fn policy(&self, field: &str) -> Option<FieldPolicy> {
        self.model
            .table
            .fields
            .iter()
            .find(|(name, _)| *name == field)
            .map(|(_, policy)| *policy)
    }

    fn not_synced(&self, field: &str) -> Value {
        serde_json::json!({
            "outcome": Outcome::Rejected,
            "reason": RejectionReason::Validation,
            "message": format!("{field} is not a synced field of {}.", M::META.table),
        })
    }

    /// The pushed value of each synced field among `fields`, for the pipes.
    fn values<'f>(&self, fields: impl Iterator<Item = (&'f String, &'f Value)>) -> PushValues {
        PushValues::new(
            fields
                .filter(|(field, _)| self.policy(field).is_some())
                .map(|(field, value)| (field.clone(), value.clone()))
                .collect(),
        )
    }

    /// Runs the model's push pipes in order. Fails closed: a model that no push pipe covers
    /// refuses every write.
    async fn pipes(
        &self,
        row: Option<M>,
        values: PushValues,
    ) -> laravel::Result<Result<(Option<M>, Map<String, Value>), (RejectionReason, String)>> {
        let pipes = self
            .model
            .push_pipes
            .downcast_ref::<Vec<ErasedPushPipe<M>>>()
            .expect("SyncModels keeps each model's push pipes beside its push steps");

        if pipes.is_empty() {
            return Ok(Err((
                RejectionReason::BusinessRule,
                format!("No push pipe authorizes writes to {}.", M::META.table),
            )));
        }

        let mut record = PushRecord {
            op: self.change.op,
            id: self.change.id.clone(),
            row,
            values,
        };

        for pipe in pipes {
            if let PushVerdict::Refuse(refusal) = pipe(self.ctx.user, &mut record).await? {
                return Ok(Err((refusal.reason.into(), refusal.message)));
            }
        }

        Ok(Ok((record.row, record.values.into_inner())))
    }

    async fn delete(&self, out: &mut Outcomes, row: Option<M>, gone: bool) -> laravel::Result<()> {
        if gone || row.as_ref().is_some_and(trashed) {
            out.applied();
            return Ok(());
        }

        let Some(row) = row else {
            out.refuse(RejectionReason::OutOfScope, None, None);
            return Ok(());
        };

        if let Err((reason, message)) = self.pipes(Some(row), PushValues::new(Map::new())).await? {
            out.refuse(reason, Some(message), None);
            return Ok(());
        }

        let table = Typed::<M>(PhantomData).table();
        match M::DELETED_AT {
            Some(deleted_at) => {
                store::soft_delete(&table, deleted_at.name(), &self.change.id).await?
            }
            None => store::delete(&table, &self.change.id).await?,
        }
        out.applied();

        Ok(())
    }

    async fn update(
        &self,
        out: &mut Outcomes,
        row: Option<M>,
        gone: bool,
        versions: &HashMap<String, i64>,
    ) -> laravel::Result<()> {
        // A model that keeps its soft-deleted rows as rows takes edits of them.
        if gone || tombstone::<M>().is_some() && row.as_ref().is_some_and(trashed) {
            out.refuse(RejectionReason::DeletedOnServer, None, None);
            return Ok(());
        }

        let Some(row) = row else {
            out.refuse(RejectionReason::OutOfScope, None, None);
            return Ok(());
        };

        let server = object(&row)?;
        let pending: Vec<&(String, super::request::PushedField)> = self
            .change
            .fields
            .iter()
            .filter(|(field, _)| !out.stored_fields.contains(field))
            .collect();
        let values = self.values(pending.iter().map(|(field, pushed)| (field, &pushed.value)));

        let mut piped = match self.pipes(Some(row), values).await? {
            Ok((_, piped)) => piped,
            Err((reason, message)) => {
                let server_fields = self
                    .change
                    .fields
                    .iter()
                    .filter(|(field, _)| self.policy(field).is_some())
                    .map(|(field, _)| {
                        (
                            field.clone(),
                            serde_json::json!({
                                "value": server.get(field).cloned().unwrap_or(Value::Null),
                                "version": versions.get(field).copied().unwrap_or(0),
                            }),
                        )
                    })
                    .collect();
                out.refuse(reason, Some(message), Some(server_fields));
                return Ok(());
            }
        };

        let mut writes = Map::new();

        for (field, pushed) in pending {
            let Some(policy) = self.policy(field) else {
                out.fields.insert(field.clone(), self.not_synced(field));
                continue;
            };

            let current = versions.get(field).copied().unwrap_or(0);
            let base = pushed.base.expect("an update's field has a base");
            let decision = merge::update(policy, base, current);
            let server_value = server.get(field).cloned().unwrap_or(Value::Null);

            match decision {
                FieldDecision::Rejected(reason) => {
                    let mut result = Map::new();
                    result.insert("outcome".into(), wire(Outcome::Rejected));
                    result.insert("reason".into(), wire(reason));
                    result.insert("server_value".into(), server_value);
                    result.insert("server_version".into(), Value::from(current));
                    if reason == RejectionReason::Validation {
                        result.insert(
                            "message".into(),
                            Value::String(format!(
                                "The base version {base} is newer than the field's version {current}."
                            )),
                        );
                    }
                    out.fields.insert(field.clone(), Value::Object(result));
                }
                decision => {
                    let value = piped.remove(field).unwrap_or(Value::Null);
                    out.written(decision, field, &pushed.value, value, &mut writes);
                }
            }
        }

        if writes.is_empty() {
            out.row = Some(server);
            return Ok(());
        }

        let table = Typed::<M>(PhantomData).table();
        match self
            .write(async || store::update(&table, &self.change.id, &writes).await)
            .await?
        {
            Ok(row) => out.row = Some(row),
            Err((reason, message)) => out.refuse(reason, Some(message), None),
        }

        Ok(())
    }

    async fn create(
        &self,
        out: &mut Outcomes,
        row: Option<M>,
        elsewhere: bool,
    ) -> laravel::Result<()> {
        if row.is_some() {
            out.refuse(
                RejectionReason::Validation,
                Some("A record with this id already exists.".to_owned()),
                None,
            );
            return Ok(());
        }

        if elsewhere {
            out.refuse(RejectionReason::OutOfScope, None, None);
            return Ok(());
        }

        let values = self.values(
            self.change
                .fields
                .iter()
                .map(|(field, pushed)| (field, &pushed.value)),
        );

        let mut piped = match self.pipes(None, values).await? {
            Ok((_, piped)) => piped,
            Err((reason, message)) => {
                out.refuse(reason, Some(message), None);
                return Ok(());
            }
        };

        let mut writes = Map::new();

        for (field, pushed) in &self.change.fields {
            if out.stored_fields.contains(field) {
                continue;
            }

            match self.policy(field) {
                Some(policy) => {
                    let value = piped.remove(field).unwrap_or(Value::Null);
                    out.written(
                        merge::create(policy),
                        field,
                        &pushed.value,
                        value,
                        &mut writes,
                    );
                }
                None => {
                    out.fields.insert(field.clone(), self.not_synced(field));
                }
            }
        }

        // A change in which every field is rejected writes nothing.
        let rejected = wire(Outcome::Rejected);
        if out
            .fields
            .values()
            .all(|result| result["outcome"] == rejected)
        {
            return Ok(());
        }

        let table = Typed::<M>(PhantomData).table();
        match self
            .write(async || store::insert(&table, &self.change.id, &writes).await)
            .await?
        {
            // An overridden field keeps the server's value, which for a new row is its column
            // default.
            Ok(row) => out.row = Some(row),
            Err((reason, message)) => out.refuse(reason, Some(message), None),
        }

        Ok(())
    }

    /// Writes the row in a savepoint, then reads it back through the user's scope. A write that
    /// the database refuses for its data, or that moves the row out of the user's scope, rolls
    /// back alone and refuses only its record. Any other database error fails the push.
    async fn write(
        &self,
        statement: impl AsyncFnOnce() -> laravel::Result<()>,
    ) -> laravel::Result<Result<Map<String, Value>, (RejectionReason, String)>> {
        let key = key::<M>(&self.change.id).expect("resolve checked the id");
        let written = db::transaction(async |_| {
            statement().await?;

            match visible::<M>(self.ctx, self.model, vec![key])
                .await?
                .first()
                .await?
            {
                Some(row) => object(&row),
                None => Err(laravel::Error::from(LeavesScope)),
            }
        })
        .await;

        match written {
            Ok(row) => Ok(Ok(row)),
            Err(error) if error.is::<LeavesScope>() => {
                Ok(Err((RejectionReason::OutOfScope, LEAVES_SCOPE.to_owned())))
            }
            Err(error) => match data_error(&error) {
                Some(state) => Ok(Err((
                    RejectionReason::Validation,
                    format!("The database refused the record (SQLSTATE {state})."),
                ))),
                None => Err(error),
            },
        }
    }
}

/// The SQLSTATE of a database error in class 22, data exception, or 23, integrity constraint
/// violation, which refuse one record. Any other error fails the push.
fn data_error(error: &laravel::Error) -> Option<String> {
    let state = error
        .downcast_ref::<db::DatabaseError>()?
        .as_server_error()?
        .code
        .clone()?;

    (state.starts_with("22") || state.starts_with("23")).then_some(state)
}

#[derive(Debug)]
struct LeavesScope;

impl std::fmt::Display for LeavesScope {
    fn fmt(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        formatter.write_str(LEAVES_SCOPE)
    }
}

impl std::error::Error for LeavesScope {}

fn trashed<M: Synced>(row: &M) -> bool {
    M::DELETED_AT.is_some_and(|deleted_at| deleted_at.get(row).is_some())
}

/// A row as JSON, as a pull serves it.
fn object<M: Synced>(row: &M) -> laravel::Result<Map<String, Value>> {
    match serde_json::to_value(row)? {
        Value::Object(values) => Ok(values),
        _ => Err(laravel::Error::msg(format!(
            "{} does not serialize to a JSON object",
            M::META.name
        ))),
    }
}

/// An enum's wire value.
fn wire(value: impl serde::Serialize) -> Value {
    serde_json::to_value(value).expect("an enum serializes to its wire value")
}

//! The version log. The database writes it: each synced table gets a deferred trigger, compiled
//! from the model's [`Synced`] declaration, that calls the protocol's shared functions at
//! commit. The crate has no write path of its own, so no write to a synced table skips the log.

mod commands;
mod trigger;

use std::any::Any;
use std::marker::PhantomData;

use laravel::container::Registrar;
use laravel::db::{Condition, IntoExpr, col};
use laravel::model::{Column, Model};
use laravel::str::{Ulid, Uuid};
use laravel::time::Timestamp;
use serde::de::DeserializeOwned;
use serde_json::Value;

pub(crate) use self::commands::problem;
pub use self::trigger::{TriggerState, trigger_sql, trigger_state};
pub(crate) use self::trigger::{identifier, literal};
use crate::bootstrap::stream::ChunkReader;
use crate::enums::{FieldPolicy, LoadStrategy};
use crate::groups::{GroupKind, SyncGroup};
use crate::pipes::pull::{self, ErasedPullPipe, PullPipe};
use crate::pipes::push::{self as push_pipes, ErasedPushPipe, PushPipe};
use crate::pull::Loader;
use crate::push::model::PushModel;

/// Makes a model synced, as the PHP package's `Syncable` trait, `$sync`, `$syncGroups` and
/// `#[SyncLoad]` do. `make:sync-fields` compiles the declaration into the table's trigger.
/// A model that is not `Instant` loads through `POST /sync/load`, in full or by one of its
/// [`LOAD_KEYS`](Synced::LOAD_KEYS), as `#[SyncLoad(LoadStrategy::Partial, keys: ['pile_id'])]`
/// declares it in PHP.
///
/// ```ignore
/// impl Synced for Pile {
///     const FIELDS: &[SyncField<Self>] = &[
///         SyncField::new(Pile::status, FieldPolicy::LastWriterWins),
///         SyncField::new(Pile::hours, FieldPolicy::Reject),
///     ];
///     const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::column("company", Pile::company_id)];
///     const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(Pile::deleted_at);
/// }
/// ```
pub trait Synced: Model<Key: SyncKey> + serde::Serialize {
    /// The synced fields, in the order the trigger lists them.
    const FIELDS: &'static [SyncField<Self>];
    /// At least one group, or every write fails at commit.
    const GROUPS: &'static [SyncGroup<Self>];
    /// The soft delete column, as the PHP package's `SoftDeletes` declares it: setting it is the
    /// protocol's delete. A model without one deletes its rows for good, and its trigger logs the
    /// `DELETE`. A model that also lists the column in [`FIELDS`](Synced::FIELDS) syncs it as a
    /// field instead, so its soft-deleted rows stay rows on every device: a push edits them, and
    /// the model's push pipes refuse the edits that a trashed row must not take.
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = None;
    /// Devices create and delete the model's rows only through commands, as the PHP package's
    /// `#[CommandOnly]` declares. A pushed create or delete is refused with `validation`.
    const COMMAND_ONLY: bool = false;
    const LOAD: LoadStrategy = LoadStrategy::Instant;
    /// The index keys a load may ask for the model's rows by. A `Partial` or `OnRequest` model
    /// needs at least one, and an `Instant` model takes none.
    const LOAD_KEYS: &'static [LoadKey<Self>] = &[];
}

/// An index key of a model `M` that a load matches rows by, such as `LoadKey::new(PilePhoto::pile_id)`.
pub struct LoadKey<M> {
    pub(crate) name: &'static str,
    /// The condition that the column equals a load's value, or `None` when the value is not one
    /// of the column's values, which matches no row.
    pub(crate) matches: fn(&'static str, &Value) -> Option<Condition>,
    model: PhantomData<fn() -> M>,
}

impl<M: Model> LoadKey<M> {
    #[must_use]
    pub const fn new<T: DeserializeOwned + IntoExpr + 'static>(column: Column<M, T>) -> Self {
        Self {
            name: column.name(),
            matches: key_matches::<M, T>,
            model: PhantomData,
        }
    }
}

/// A load sends a string or an integer, so a string column also matches an integer, and a
/// numeric column the digits of a string.
fn key_matches<M: Model, T: DeserializeOwned + IntoExpr + 'static>(
    name: &'static str,
    value: &Value,
) -> Option<Condition> {
    let other = match value {
        Value::String(text) => text.parse::<i64>().ok().map(Value::from),
        Value::Number(number) => Some(Value::String(number.to_string())),
        _ => None,
    };
    let value = serde_json::from_value::<T>(value.clone())
        .ok()
        .or_else(|| other.and_then(|other| serde_json::from_value::<T>(other).ok()))?;

    Some(col(format!("{}.{name}", M::META.table)).eq(value))
}

/// A key the protocol can send as a string id: a ULID, a UUID, a string, or an `i64`, which the
/// wire carries as its decimal digits. A `Ulid` or `Uuid` key writes its ids in lowercase, so a
/// push refuses an id in another spelling, such as an uppercase ULID, with `validation`: it would
/// otherwise reach the log as the client spelled it and the client's next pull as the key writes
/// it, as two records. Devices mint the new ids of an `i64` key from their blocks. An id that the
/// key's column cannot hold, such as one longer than a `varchar(26)`, names no record: a push
/// refuses a create of it with `validation`, and an update or a delete of it with `out_of_scope`.
pub trait SyncKey: sealed::Sealed + Sized {
    /// Whether the key is an integer, whose new ids come from the pushing device's block.
    const INTEGER: bool = false;

    /// The key that a wire id names, or `None` when it names none.
    fn parse(id: &str) -> Option<Self>;
}

impl SyncKey for String {
    fn parse(id: &str) -> Option<Self> {
        Some(id.to_owned())
    }
}

impl SyncKey for Ulid {
    fn parse(id: &str) -> Option<Self> {
        serde_json::from_value(Value::String(id.to_owned())).ok()
    }
}

impl SyncKey for Uuid {
    fn parse(id: &str) -> Option<Self> {
        serde_json::from_value(Value::String(id.to_owned())).ok()
    }
}

/// A positive integer. Its ids on the wire are strings of decimal digits.
impl SyncKey for i64 {
    const INTEGER: bool = true;

    fn parse(id: &str) -> Option<Self> {
        id.parse().ok().filter(|id| *id > 0)
    }
}

mod sealed {
    pub trait Sealed {}

    impl Sealed for String {}
    impl Sealed for laravel::str::Ulid {}
    impl Sealed for laravel::str::Uuid {}
    impl Sealed for i64 {}
}

/// One synced field of a model `M` and how a push merges it.
pub struct SyncField<M> {
    name: &'static str,
    policy: FieldPolicy,
    model: PhantomData<fn() -> M>,
}

impl<M> SyncField<M> {
    #[must_use]
    pub const fn new<T>(column: Column<M, T>, policy: FieldPolicy) -> Self {
        Self {
            name: column.name(),
            policy,
            model: PhantomData,
        }
    }
}

/// What the trigger generator needs to know about one synced model, read from its [`Synced`]
/// declaration.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct SyncedTable {
    /// The model's struct name, such as `Pile`.
    pub model: &'static str,
    pub connection: Option<&'static str>,
    pub table: &'static str,
    pub key: &'static str,
    /// The soft delete column, or `None` for a model that deletes its rows for good or syncs the
    /// column as a field.
    pub deleted_at: Option<&'static str>,
    pub fields: Vec<(&'static str, FieldPolicy)>,
    pub load: LoadStrategy,
    pub load_keys: Vec<&'static str>,
    /// Whether the key is an integer, whose new ids devices mint from their blocks.
    pub integer_key: bool,
    pub command_only: bool,
    pub(crate) groups: Vec<GroupKind>,
}

impl SyncedTable {
    #[must_use]
    pub fn of<M: Synced>() -> Self {
        const {
            assert!(
                !M::GROUPS.is_empty(),
                "a synced model needs at least one sync group"
            );
            assert!(
                matches!(M::LOAD, LoadStrategy::Instant | LoadStrategy::Lazy)
                    || !M::LOAD_KEYS.is_empty(),
                "a Partial or OnRequest model loads only by an index key, so it needs LOAD_KEYS"
            );
            assert!(
                !matches!(M::LOAD, LoadStrategy::Instant) || M::LOAD_KEYS.is_empty(),
                "an Instant model loads in the bootstrap, so it takes no LOAD_KEYS"
            );
        };

        Self {
            model: M::META.name,
            connection: M::META.connection,
            table: M::META.table,
            key: M::META.key.name(),
            deleted_at: tombstone::<M>().map(|column| column.name()),
            fields: M::FIELDS
                .iter()
                .map(|field| (field.name, field.policy))
                .collect(),
            load: M::LOAD,
            load_keys: M::LOAD_KEYS.iter().map(|key| key.name).collect(),
            integer_key: M::Key::INTEGER,
            command_only: M::COMMAND_ONLY,
            groups: M::GROUPS.iter().map(|group| group.kind).collect(),
        }
    }

    /// The columns the trigger reads: the synced fields, the column groups, and the foreign keys
    /// of the parents that groups follow.
    pub(crate) fn columns(&self) -> impl Iterator<Item = &'static str> {
        let groups = self.groups.iter().filter_map(|group| match group {
            GroupKind::Column { column, .. } => Some(*column),
            _ => None,
        });
        let parents = self.parents().into_iter().map(|parent| parent.foreign_key);

        self.fields
            .iter()
            .map(|(name, _)| *name)
            .chain(groups)
            .chain(parents)
    }

    /// The parent rows that groups follow, one per foreign key in the order the groups first
    /// name it, each with the parent columns its groups read. A change to one of those columns
    /// logs the children again.
    pub(crate) fn parents(&self) -> Vec<Parent> {
        let mut parents: Vec<Parent> = Vec::new();

        for group in &self.groups {
            let GroupKind::Parent {
                parent,
                foreign_key,
                column,
                ..
            } = *group
            else {
                continue;
            };

            match parents
                .iter_mut()
                .find(|known| known.foreign_key == foreign_key)
            {
                Some(known) if known.columns.contains(&column) => {}
                Some(known) => known.columns.push(column),
                None => parents.push(Parent {
                    table: parent,
                    foreign_key,
                    columns: vec![column],
                }),
            }
        }

        parents
    }
}

/// The column whose setting is the protocol's delete of a row of `M`. A model that lists its
/// [`DELETED_AT`](Synced::DELETED_AT) in its fields has none: the column syncs as a field, so its
/// soft-deleted rows stay rows.
pub(crate) fn tombstone<M: Synced>() -> Option<Column<M, Option<Timestamp>>> {
    M::DELETED_AT.filter(|column| M::FIELDS.iter().all(|field| field.name != column.name()))
}

/// A parent table that a synced table's groups follow, through one foreign key.
pub(crate) struct Parent {
    pub(crate) table: &'static str,
    pub(crate) foreign_key: &'static str,
    pub(crate) columns: Vec<&'static str>,
}

/// The app's synced models, which the pull, the push and the commands work on. Add each one in a provider or
/// `with_services`: `app.sync_models().add::<Pile>()`.
#[derive(Default)]
pub struct SyncModels {
    models: Vec<SyncModel>,
}

/// One synced model: what its trigger compiles from, how a pull loads its rows, and how a push
/// writes them.
pub(crate) struct SyncModel {
    pub(crate) table: SyncedTable,
    pub(crate) load: Loader,
    /// How a bootstrap or a load reads one chunk of the model's rows.
    pub(crate) chunk: ChunkReader,
    /// The model's pull pipes, a `Vec<ErasedPullPipe<M>>` for the `M` that `load` reads.
    pub(crate) pull_pipes: Box<dyn Any + Send + Sync>,
    pub(crate) push: Box<dyn PushModel>,
    /// The model's push pipes, a `Vec<ErasedPushPipe<M>>` for the `M` that `push` writes.
    pub(crate) push_pipes: Box<dyn Any + Send + Sync>,
    pub(crate) has_push_pipe: bool,
}

impl SyncModels {
    pub fn add<M: Synced>(&mut self) -> &mut Self {
        self.models.push(SyncModel {
            table: SyncedTable::of::<M>(),
            load: crate::pull::load::<M>,
            chunk: crate::bootstrap::stream::chunk::<M>,
            pull_pipes: Box::new(Vec::<ErasedPullPipe<M>>::new()),
            push: crate::push::model::erase::<M>(),
            push_pipes: Box::new(Vec::<ErasedPushPipe<M>>::new()),
            has_push_pipe: false,
        });

        self
    }

    /// Runs pipe `P` over the query that loads `M`'s rows in each pull, after the pipes added
    /// before it.
    ///
    /// # Panics
    ///
    /// Panics when `M` was not added first.
    pub fn pull_pipe<M: Synced, P: PullPipe<M>>(&mut self) -> &mut Self {
        let pipes = self
            .models
            .iter_mut()
            .find_map(|model| model.pull_pipes.downcast_mut::<Vec<ErasedPullPipe<M>>>())
            .unwrap_or_else(|| {
                panic!(
                    "add {} with sync_models().add() before its pull pipes",
                    M::META.name
                )
            });
        pipes.push(pull::erase::<M, P>());

        self
    }

    /// Runs pipe `P` over each pushed record of `M`, after the pipes added before it. A model with
    /// no push pipe refuses every write.
    ///
    /// # Panics
    ///
    /// Panics when `M` was not added first.
    pub fn push_pipe<M: Synced, P: PushPipe<M>>(&mut self) -> &mut Self {
        let (pipes, has_push_pipe) = self
            .models
            .iter_mut()
            .find_map(|model| {
                let pipes = model.push_pipes.downcast_mut::<Vec<ErasedPushPipe<M>>>()?;
                Some((pipes, &mut model.has_push_pipe))
            })
            .unwrap_or_else(|| {
                panic!(
                    "add {} with sync_models().add() before its push pipes",
                    M::META.name
                )
            });
        pipes.push(push_pipes::erase::<M, P>());
        *has_push_pipe = true;

        self
    }

    /// The model with this struct name or table name.
    #[must_use]
    pub fn find(&self, name: &str) -> Option<&SyncedTable> {
        self.iter()
            .find(|table| table.model == name || table.table == name)
    }

    pub fn iter(&self) -> impl Iterator<Item = &SyncedTable> {
        self.models.iter().map(|model| &model.table)
    }

    pub(crate) fn models(&self) -> &[SyncModel] {
        &self.models
    }
}

pub trait RegistersSyncModels {
    fn sync_models(&mut self) -> &mut SyncModels;
}

impl RegistersSyncModels for Registrar {
    fn sync_models(&mut self) -> &mut SyncModels {
        self.builder()
    }
}

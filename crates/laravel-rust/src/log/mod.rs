//! The version log. The database writes it: each synced table gets a deferred trigger, compiled
//! from the model's [`Synced`] declaration, that calls the protocol's shared functions at
//! commit. The crate has no write path of its own, so no write to a synced table skips the log.

mod commands;
mod trigger;

use std::any::Any;
use std::marker::PhantomData;

use laravel::container::Registrar;
use laravel::model::{Column, Model};
use laravel::str::{Ulid, Uuid};
use laravel::time::Timestamp;

pub use self::trigger::{TriggerState, trigger_sql, trigger_state};
use crate::enums::{FieldPolicy, LoadStrategy};
use crate::groups::{GroupKind, SyncGroup};
use crate::pipes::pull::{self, ErasedPullPipe, PullPipe};
use crate::pull::Loader;

/// Makes a model synced, as the PHP package's `Syncable` trait, `$sync`, `$syncGroups` and
/// `#[SyncLoad]` do. `make:sync-fields` compiles the declaration into the table's trigger.
///
/// ```ignore
/// impl Synced for Pile {
///     const FIELDS: &[SyncField<Self>] = &[
///         SyncField::new(Pile::status, FieldPolicy::LastWriterWins),
///         SyncField::new(Pile::hours, FieldPolicy::Reject),
///     ];
///     const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::column("company", Pile::company_id)];
///     const DELETED_AT: Column<Self, Option<Timestamp>> = Pile::deleted_at;
/// }
/// ```
pub trait Synced: Model<Key: TextKey> + serde::Serialize {
    /// The synced fields, in the order the trigger lists them.
    const FIELDS: &'static [SyncField<Self>];
    /// At least one group, or every write fails at commit.
    const GROUPS: &'static [SyncGroup<Self>];
    /// Setting this column is the protocol's delete.
    const DELETED_AT: Column<Self, Option<Timestamp>>;
    const LOAD: LoadStrategy = LoadStrategy::Instant;
}

/// A key the protocol can send as a string id. A ULID is the usual choice.
pub trait TextKey: sealed::Sealed {}

impl TextKey for String {}
impl TextKey for Ulid {}
impl TextKey for Uuid {}

mod sealed {
    pub trait Sealed {}

    impl Sealed for String {}
    impl Sealed for laravel::str::Ulid {}
    impl Sealed for laravel::str::Uuid {}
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
    pub deleted_at: &'static str,
    pub fields: Vec<(&'static str, FieldPolicy)>,
    pub load: LoadStrategy,
    pub(crate) groups: Vec<GroupKind>,
}

impl SyncedTable {
    #[must_use]
    pub fn of<M: Synced>() -> Self {
        const {
            assert!(
                !M::GROUPS.is_empty(),
                "a synced model needs at least one sync group"
            )
        };

        Self {
            model: M::META.name,
            connection: M::META.connection,
            table: M::META.table,
            key: M::META.key.name(),
            deleted_at: M::DELETED_AT.name(),
            fields: M::FIELDS
                .iter()
                .map(|field| (field.name, field.policy))
                .collect(),
            load: M::LOAD,
            groups: M::GROUPS.iter().map(|group| group.kind).collect(),
        }
    }

    /// The columns the trigger reads: the synced fields and the column groups.
    pub(crate) fn columns(&self) -> impl Iterator<Item = &'static str> {
        let groups = self.groups.iter().filter_map(|group| match group {
            GroupKind::Column { column, .. } => Some(*column),
            _ => None,
        });

        self.fields.iter().map(|(name, _)| *name).chain(groups)
    }
}

/// The app's synced models, which the pull and the commands work on. Add each one in a provider or
/// `with_services`: `app.sync_models().add::<Pile>()`.
#[derive(Default)]
pub struct SyncModels {
    models: Vec<SyncModel>,
}

/// One synced model: what its trigger compiles from, and how a pull loads its rows.
pub(crate) struct SyncModel {
    pub(crate) table: SyncedTable,
    pub(crate) load: Loader,
    /// The model's pull pipes, a `Vec<ErasedPullPipe<M>>` for the `M` that `load` reads.
    pub(crate) pull_pipes: Box<dyn Any + Send + Sync>,
}

impl SyncModels {
    pub fn add<M: Synced>(&mut self) -> &mut Self {
        self.models.push(SyncModel {
            table: SyncedTable::of::<M>(),
            load: crate::pull::load::<M>,
            pull_pipes: Box::new(Vec::<ErasedPullPipe<M>>::new()),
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

//! Offline sync for Laravel Rust apps, the server side of the protocol in `protocol/protocol.md`.
//!
//! Register [`OfflineSyncServiceProvider`] with `with_providers`, then run `migrate` to create the
//! sync tables. Postgres only.
//!
//! A synced model implements [`Synced`] and is added with `app.sync_models().add::<Pile>()`.
//! `make:sync-fields Pile` then writes the migration that installs the table's trigger, which
//! logs every write to the table in `sync_changes`.

pub mod enums;
pub mod groups;
pub mod log;
mod provider;
pub mod soft_delete;

pub use enums::{
    ChangeOperation, CommandStatus, FieldPolicy, LoadStrategy, Outcome, RejectionReason,
};
pub use groups::SyncGroup;
pub use log::{
    RegistersSyncModels, SyncField, SyncModels, Synced, SyncedTable, TriggerState, trigger_sql,
    trigger_state,
};
pub use provider::OfflineSyncServiceProvider;
pub use soft_delete::SoftDeletes;

/// The sync tables and the shared trigger functions, as `protocol/sql/sync_tables.sql` holds them.
pub const SYNC_TABLES_SQL: &str = include_str!("../sql/sync_tables.sql");

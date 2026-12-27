//! Offline sync for Laravel Rust apps, the server side of the protocol in `protocol/protocol.md`.
//!
//! Register [`OfflineSyncServiceProvider`] with `with_providers`, then run `migrate` to create the
//! sync tables. Postgres only.
//!
//! A synced model implements [`Synced`] and is added with `app.sync_models().add::<Pile>()`.
//! `make:sync-fields Pile` then writes the migration that installs the table's trigger, which
//! logs every write to the table in `sync_changes`.
//!
//! `sync:nudge` listens for those commits and broadcasts [`SyncChanged`] to each user they
//! concern, on a private channel that [`channels`] authorizes, so devices pull.
//!
//! [`testing`] holds the assertions an app's own tests make about its sync: that every model has a
//! push rule, and that no user sees or writes another group's rows.

mod bootstrap;
pub mod commands;
mod config;
pub mod console;
pub mod devices;
pub mod enums;
pub mod events;
pub mod groups;
mod load;
pub mod log;
pub mod merge;
pub mod nudge;
pub mod pipes;
mod provider;
mod pull;
mod push;
mod routes;
pub mod soft_delete;
pub mod testing;

pub use bootstrap::{BootstrapQuery, bootstrap};
pub use commands::{Command, CommandRefused, RegistersSyncCommands, SyncCommand, SyncCommands};
pub use config::SyncConfig;
pub use console::prune::prune;
pub use devices::{Device, DeviceLimitReached, KeyBlock, register_device};
pub use enums::{
    ChangeOperation, CommandStatus, FieldPolicy, LoadStrategy, Outcome, RejectionReason,
};
pub use events::{SyncChanged, channels};
pub use groups::{SyncGroup, SyncGroupResolver, groups_changed};
pub use load::{LoadQuery, load};
pub use log::{
    LoadKey, RegistersSyncModels, SyncField, SyncKey, SyncModels, Synced, SyncedTable,
    TriggerState, trigger_sql, trigger_state,
};
pub use nudge::Nudger;
pub use pipes::pull::PullPipe;
pub use pipes::push::{PushPipe, PushRecord, PushRefusal, PushValues, PushVerdict};
pub use provider::OfflineSyncServiceProvider;
pub use pull::{PullQuery, pull};
pub use push::{PushQuery, push};
pub use routes::routes;
pub use soft_delete::SoftDeletes;

/// The sync tables and the shared trigger functions, as `protocol/sql/sync_tables.sql` holds them.
pub const SYNC_TABLES_SQL: &str = include_str!("../sql/sync_tables.sql");

/// The `pg_advisory_xact_lock` key: the ASCII bytes of "offsync!" as a signed 64-bit integer.
pub const LOCK_KEY: i64 = 8_027_216_031_979_037_473;

/// Runs `callback` in a transaction that holds the sync lock from its first statement, as the
/// writes to `sync_user_groups` need.
///
/// # Errors
///
/// Fails when the transaction or the lock fails, or with the callback's error.
pub async fn transaction<T>(
    callback: impl AsyncFnOnce() -> laravel::Result<T>,
) -> laravel::Result<T> {
    laravel::db::transaction(async |_| {
        laravel::db::query!("SELECT pg_advisory_xact_lock({LOCK_KEY})")
            .statement()
            .await?;

        callback().await
    })
    .await
}

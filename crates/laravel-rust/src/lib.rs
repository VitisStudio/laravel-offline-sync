//! Offline sync for Laravel Rust apps, the server side of the protocol in `protocol/protocol.md`.
//!
//! Register [`OfflineSyncServiceProvider`] with `with_providers`, then run `migrate` to create the
//! sync tables. Postgres only.

pub mod enums;
mod provider;

pub use enums::{
    ChangeOperation, CommandStatus, FieldPolicy, LoadStrategy, Outcome, RejectionReason,
};
pub use provider::OfflineSyncServiceProvider;

/// The sync tables and the shared trigger functions, as `protocol/sql/sync_tables.sql` holds them.
pub const SYNC_TABLES_SQL: &str = include_str!("../sql/sync_tables.sql");

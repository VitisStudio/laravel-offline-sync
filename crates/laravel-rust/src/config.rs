use laravel::config::Section;

/// The package's settings.
#[derive(Clone, Debug, Section)]
pub struct SyncConfig {
    /// The schema version of the app's synced models. A request for any other version gets 409.
    #[env("OFFLINE_SYNC_SCHEMA", default = 1)]
    pub schema: i64,
    /// Days to keep `sync_changes` rows. `sync:prune`, which runs daily, deletes older rows, and a
    /// client whose cursor is below the newest pruned version resets.
    #[env("OFFLINE_SYNC_RETENTION_DAYS", default = 30)]
    pub retention_days: i64,
}

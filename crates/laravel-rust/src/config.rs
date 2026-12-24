use laravel::config::Section;

/// The package's settings.
#[derive(Clone, Debug, Section)]
pub struct SyncConfig {
    /// The schema version of the app's synced models. A request for any other version gets 409.
    #[env("OFFLINE_SYNC_SCHEMA", default = 1)]
    pub schema: i64,
}

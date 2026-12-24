use laravel::config::{Config, Env};
use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;

use crate::commands::RegistersSyncCommands as _;
use crate::log::RegistersSyncModels as _;

laravel::db::migrations!(fn migrations = "database/migrations");

/// Registers the sync migrations, the package's settings, the model and command registries,
/// `make:sync-fields` and `sync:check`.
/// The app mounts the sync [`routes`](crate::routes) behind its own auth middleware.
pub struct OfflineSyncServiceProvider;

impl ServiceProvider for OfflineSyncServiceProvider {
    fn config(&self, config: &mut Config, env: &Env) {
        config.discover(env!("CARGO_CRATE_NAME"), env);
    }

    fn register(&self, app: &mut Registrar) {
        app.migrations().add(migrations());
        app.sync_models();
        app.sync_commands();
        app.discover(env!("CARGO_CRATE_NAME"));
    }
}

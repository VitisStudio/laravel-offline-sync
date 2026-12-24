use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;

use crate::log::RegistersSyncModels as _;

laravel::db::migrations!(fn migrations = "database/migrations");

/// Registers the sync migrations, `make:sync-fields` and `sync:check`.
pub struct OfflineSyncServiceProvider;

impl ServiceProvider for OfflineSyncServiceProvider {
    fn register(&self, app: &mut Registrar) {
        app.migrations().add(migrations());
        app.sync_models();
        app.discover(env!("CARGO_CRATE_NAME"));
    }
}

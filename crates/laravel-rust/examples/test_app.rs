//! An app that registers only the offline sync provider, to run the crate's commands and, from R3
//! on, serve its routes. `cargo run --example test_app -- migrate --force` creates the sync tables
//! in the database that `DATABASE_URL` names.

use std::process::ExitCode;

use laravel_offline_sync::OfflineSyncServiceProvider;

fn main() -> ExitCode {
    laravel::Application::configure()
        .with_providers(|providers| {
            providers.add(OfflineSyncServiceProvider);
        })
        .run()
}

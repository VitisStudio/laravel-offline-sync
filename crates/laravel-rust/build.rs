// `laravel::db::migrations!` lists database/migrations when the crate compiles, so a migration
// that is added or removed needs a rebuild. sql/sync_tables.sql is a link to the protocol's DDL,
// which the migration embeds.
fn main() {
    println!("cargo::rerun-if-changed=database/migrations");
    println!("cargo::rerun-if-changed=sql/sync_tables.sql");
    println!("cargo::rerun-if-changed=examples/app/database/migrations");
}

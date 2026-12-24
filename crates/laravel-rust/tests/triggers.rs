//! The Rust trigger generator against the PHP package's, for the same declarations.

mod support;

use laravel::testing::MakesConsoleRequests as _;
use laravel_offline_sync::{SyncedTable, trigger_sql};
use support::{Pile, PilePhoto};

/// tests/golden/triggers.php writes the golden file from the PHP package's PostgresDriver, for
/// the same two fixtures. CI checks that the file still matches it.
#[test]
fn the_trigger_sql_matches_the_php_generator_for_the_same_declaration() {
    let rust: String = [SyncedTable::of::<Pile>(), SyncedTable::of::<PilePhoto>()]
        .iter()
        .map(|table| format!("-- {}\n{}\n", table.table, trigger_sql(table)))
        .collect();

    assert_eq!(rust, include_str!("golden/triggers.sql"));
}

#[tokio::test(flavor = "multi_thread")]
async fn make_sync_fields_writes_a_migration_that_adds_deleted_at_and_installs_the_trigger() {
    let (app, dir) = support::app("make_sync_fields").await;

    app.scope(async || -> laravel::Result<()> {
        support::run(
            "CREATE TABLE pile_photos (id text PRIMARY KEY, pile_id text NOT NULL, caption text)"
                .to_owned(),
        )
        .await
    })
    .await
    .unwrap();

    app.command("make:sync-fields PilePhoto")
        .await
        .assert_successful();

    let migrations = std::path::Path::new(dir.path()).join("database/migrations");
    let files: Vec<_> = std::fs::read_dir(&migrations)
        .unwrap()
        .map(|entry| entry.unwrap().path())
        .collect();
    assert_eq!(files.len(), 1, "{files:?}");
    assert!(
        files[0]
            .to_str()
            .unwrap()
            .ends_with("_add_sync_fields_to_pile_photos_table.rs")
    );

    let migration = std::fs::read_to_string(&files[0]).unwrap();
    assert!(migration.contains(
        ".alter(\"pile_photos\", |table| {\n            table.timestamp(\"removed_at\").nullable();"
    ));
    assert!(migration.contains(&format!(
        "tx.query(r#\"{}\"#)",
        trigger_sql(&SyncedTable::of::<PilePhoto>())
    )));
}

#[tokio::test(flavor = "multi_thread")]
async fn make_sync_fields_refuses_a_table_without_a_synced_column() {
    let (app, _dir) = support::app("make_sync_fields_missing").await;

    app.scope(async || -> laravel::Result<()> {
        support::run("CREATE TABLE pile_photos (id text PRIMARY KEY, caption text)".to_owned())
            .await
    })
    .await
    .unwrap();

    app.command("make:sync-fields pile_photos")
        .await
        .assert_failed()
        .assert_error_output_contains("pile_photos has no column pile_id, which the model syncs.");
}

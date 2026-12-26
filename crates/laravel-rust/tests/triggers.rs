//! The Rust trigger generator against the PHP package's, for the same declarations.

mod support;

use laravel::testing::MakesConsoleRequests as _;
use laravel_offline_sync::{SyncedTable, trigger_sql};
use support::{KeptPile, Pile, PileCheck, PilePhoto};

/// tests/golden/triggers.php writes the golden file from the PHP package's PostgresDriver, for
/// the same fixtures. CI checks that the file still matches it.
#[test]
fn the_trigger_sql_matches_the_php_generator_for_the_same_declaration() {
    let rust: String = [
        SyncedTable::of::<Pile>(),
        SyncedTable::of::<PilePhoto>(),
        SyncedTable::of::<PileCheck>(),
        SyncedTable::of::<KeptPile>(),
    ]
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
async fn make_sync_fields_adds_no_deleted_at_for_a_model_that_deletes_rows_for_good_and_checks_its_parent()
 {
    let (app, dir) = support::app_with("make_sync_fields_hard", |models| {
        models.add::<PileCheck>();
    })
    .await;

    app.scope(async || -> laravel::Result<()> {
        support::run(
            "CREATE TABLE pile_checks (id text PRIMARY KEY, pile_id text NOT NULL, result text)"
                .to_owned(),
        )
        .await
    })
    .await
    .unwrap();

    app.command("make:sync-fields PileCheck")
        .await
        .assert_failed()
        .assert_error_output_contains(
            "piles has no column id, company_id, project_id, which a group of pile_checks follows.",
        );

    app.scope(async || -> laravel::Result<()> {
        support::run(
            "CREATE TABLE piles (id text PRIMARY KEY, company_id bigint, project_id bigint)"
                .to_owned(),
        )
        .await
    })
    .await
    .unwrap();

    app.command("make:sync-fields PileCheck")
        .await
        .assert_successful();

    let migrations = std::path::Path::new(dir.path()).join("database/migrations");
    let file = std::fs::read_dir(&migrations)
        .unwrap()
        .next()
        .unwrap()
        .unwrap()
        .path();
    let migration = std::fs::read_to_string(file).unwrap();
    assert!(!migration.contains(".alter("), "{migration}");
    assert!(migration.contains(&format!(
        "tx.query(r#\"{}\"#)",
        trigger_sql(&SyncedTable::of::<PileCheck>())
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

#[tokio::test(flavor = "multi_thread")]
async fn installing_the_trigger_fills_sync_record_groups_for_the_rows_already_in_the_table() {
    let (app, _dir) = support::app("trigger_backfill").await;

    app.scope(async || -> laravel::Result<()> {
        support::create_tables().await?;
        support::run(
            "INSERT INTO piles (id, company_id, project_id, created_at, updated_at) VALUES
                ('a', 7, 1, now(), now()), ('b', 8, 2, now(), now());
            INSERT INTO sync_record_groups (table_name, record_id, groups) VALUES
                ('piles', 'gone', '{company:1}'), ('pile_photos', 'kept', '{public}');"
                .to_owned(),
        )
        .await?;

        support::run(trigger_sql(&SyncedTable::of::<Pile>())).await?;

        let rows: Vec<(String, String, String)> = laravel::db::query!(
            "SELECT table_name, record_id, array_to_string(groups, ',') FROM sync_record_groups ORDER BY table_name, record_id"
        )
        .select()
        .await?
        .iter()
        .map(|row| Ok((row.try_get(0)?, row.try_get(1)?, row.try_get(2)?)))
        .collect::<laravel::Result<_>>()?;

        assert_eq!(
            rows,
            [
                ("pile_photos".into(), "kept".into(), "public".into()),
                ("piles".into(), "a".into(), "company:7,project:1".into()),
                ("piles".into(), "b".into(), "company:8,project:2".into()),
            ]
        );

        Ok(())
    })
    .await
    .unwrap();
}

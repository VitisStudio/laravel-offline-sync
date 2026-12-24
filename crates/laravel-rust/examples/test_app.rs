//! An app that registers the offline sync provider and one synced model, to run the crate's
//! commands and, from R3 on, serve its routes. `cargo run --example test_app -- migrate --force`
//! creates the sync tables and the piles table, with its trigger, in the database that
//! `DATABASE_URL` names. `make:sync-fields Pile` wrote the trigger's migration, with
//! `APP_BASE_PATH=examples/app`.

use std::process::ExitCode;
use std::time::Instant;

use laravel::console::{Console, command};
use laravel::db;
use laravel::model::{Column, create, model};
use laravel::str::Ulid;
use laravel::task;
use laravel::time::Timestamp;
use laravel_offline_sync::{
    FieldPolicy, OfflineSyncServiceProvider, RegistersSyncModels as _, SyncField, SyncGroup, Synced,
};

laravel::db::migrations!(fn migrations = "examples/app/database/migrations");

#[model]
pub struct Pile {
    pub id: Ulid,
    pub company_id: i64,
    pub project_id: i64,
    pub status: Option<String>,
    pub deleted_at: Option<Timestamp>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

impl Synced for Pile {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(Pile::project_id, FieldPolicy::LastWriterWins),
        SyncField::new(Pile::status, FieldPolicy::LastWriterWins),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[
        SyncGroup::column("company", Pile::company_id),
        SyncGroup::column("project", Pile::project_id),
    ];
    const DELETED_AT: Column<Self, Option<Timestamp>> = Pile::deleted_at;
}

/// Save piles from many tasks at once, each save its own transaction, then check that
/// sync_changes holds one version per save with no gaps and no repeats.
#[command("sync:write-piles")]
async fn write_piles(
    /// The number of tasks that save at once.
    #[arg(long, default_value_t = 10)]
    writers: i64,
    /// The piles each task saves, one by one.
    #[arg(long, default_value_t = 100)]
    saves: i64,
    console: &mut Console,
) -> laravel::Result<u8> {
    let after = db::query!("SELECT coalesce(max(version), 0) FROM sync_changes")
        .scalar::<i64>()
        .await?
        .unwrap_or(0);
    let started = Instant::now();

    let tasks: Vec<_> = (1..=writers)
        .map(|company_id| {
            task::spawn(async move {
                let mut failed = 0;
                for project_id in 0..saves {
                    if let Err(error) = create!(Pile {
                        company_id,
                        project_id: project_id % 5
                    })
                    .await
                    {
                        eprintln!("{error}");
                        failed += 1;
                    }
                }
                failed
            })
        })
        .collect();
    let mut failed = 0;
    for task in tasks {
        failed += task.await?;
    }
    let seconds = started.elapsed().as_secs_f64();

    // One version per save, none skipped and none repeated: changes = versions = last - first + 1.
    let sql = format!(
        "SELECT count(*) AS changes, count(DISTINCT version) AS versions,
    coalesce(min(version), 0) AS first, coalesce(max(version), 0) AS last
FROM sync_changes WHERE version > {after}"
    );
    let row = db::default_connection()?
        .query(db::AssertSqlSafe(sql.clone()))
        .select_one()
        .await?
        .expect("an aggregate returns one row");
    let [changes, versions, first, last]: [i64; 4] = [
        row.try_get("changes")?,
        row.try_get("versions")?,
        row.try_get("first")?,
        row.try_get("last")?,
    ];

    console.line(format!(
        "{writers} writers x {saves} saves: {seconds:.3} s, {failed} failed"
    ));
    console.line(&sql);
    console.line(format!(
        "changes {changes}, versions {versions}, first {first}, last {last}"
    ));

    let expected = writers * saves;
    let ok = failed == 0
        && changes == expected
        && versions == expected
        && first == after + 1
        && last == after + expected;

    Ok(if ok { 0 } else { 1 })
}

fn main() -> ExitCode {
    laravel::Application::configure()
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(OfflineSyncServiceProvider);
        })
        .with_services(|app| {
            app.sync_models().add::<Pile>();
            app.discover(env!("CARGO_CRATE_NAME"));
        })
        .run()
}

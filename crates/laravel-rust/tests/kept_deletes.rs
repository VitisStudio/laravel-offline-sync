//! A model that lists its deleted-at column among its synced fields keeps its soft-deleted rows as
//! rows on devices, as the PHP package's tests/Feature/KeptDeletesTest.php checks. [`Pile`], the
//! same table without the field, is the control: its soft delete is the protocol's delete.

mod support;

use laravel::db;
use laravel::model::{Column, create, model};
use laravel::str::Ulid;
use laravel::testing::{MakesConsoleRequests as _, MakesHttpRequests as _};
use laravel::time::Timestamp;
use laravel_offline_sync::{
    FieldPolicy, LoadStrategy, SoftDeletes as _, SyncField, SyncGroup, SyncModels, Synced,
    SyncedTable, trigger_sql,
};
use serde_json::{Value, json};
use support::{
    AllowPush, KeptPile, Pile, changes, create_tables, pull_json, run, set_groups, stream_lines,
    streamed_ids,
};

/// The kept piles as a model that a client loads in full the first time a screen needs it.
#[model(table = "piles")]
pub struct LazyKeptPile {
    pub id: Ulid,
    pub company_id: i64,
    pub notes: Option<String>,
    pub deleted_at: Option<Timestamp>,
}

impl Synced for LazyKeptPile {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(LazyKeptPile::notes, FieldPolicy::LastWriterWins),
        SyncField::new(LazyKeptPile::deleted_at, FieldPolicy::LastWriterWins),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::column("company", LazyKeptPile::company_id)];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(LazyKeptPile::deleted_at);
    const LOAD: LoadStrategy = LoadStrategy::Lazy;
}

/// An app whose one synced model is `M`, on a database of its own, with user 1 in company 1.
async fn serve<M: Synced>(name: &str) -> (laravel::Application, support::tempfile_dir::Dir) {
    let (app, dir) = support::app_with(&format!("kept_{name}"), |models: &mut SyncModels| {
        models.add::<M>().push_pipe::<M, AllowPush>();
    })
    .await;
    app.scope(async || -> laravel::Result<()> {
        create_tables().await?;
        run(trigger_sql(&SyncedTable::of::<M>())).await?;
        set_groups(1, &["company:1"]).await
    })
    .await
    .unwrap();

    (app, dir)
}

async fn kept() -> laravel::Result<KeptPile> {
    create!(KeptPile {
        company_id: 1,
        project_id: 1,
        notes: "Refusal at 30 ft"
    })
    .await
}

/// A soft-deleted pile, as the database holds it.
async fn trashed_kept() -> laravel::Result<KeptPile> {
    let mut pile = kept().await?;
    pile.soft_delete().await?;

    stored(&pile.id).await
}

async fn trashed_control() -> laravel::Result<Pile> {
    let mut pile = create!(Pile {
        company_id: 1,
        project_id: 1,
        notes: "Refusal at 30 ft"
    })
    .await?;
    pile.soft_delete().await?;

    Pile::find_or_fail(&pile.id).await
}

async fn stored(id: &Ulid) -> laravel::Result<KeptPile> {
    KeptPile::find_or_fail(id).await
}

/// The result of one change that user 1 pushes.
async fn push(app: &laravel::Application, device: &str, change: Value) -> Value {
    let response = app
        .post("/sync/push?schema=1")
        .token("1")
        .json(json!({ "cursor": 0, "device": device, "changes": [change], "commands": [] }))
        .await;
    response.assert_status(200);

    response.json()["changes"][0].clone()
}

fn update(id: &Ulid, field: &str, value: Value, base: i64) -> Value {
    json!({ "table": "piles", "id": id, "op": "update", "fields": { field: { "value": value, "base": base } } })
}

async fn version(id: &Ulid, field: &str) -> laravel::Result<Option<i64>> {
    let id = id.to_string();
    db::query!("SELECT version FROM sync_field_versions WHERE table_name = 'piles' AND record_id = {id} AND field = {field}")
        .scalar::<i64>()
        .await
}

/// The op of each logged change, in version order.
async fn ops() -> laravel::Result<Vec<Value>> {
    Ok(changes()
        .await?
        .into_iter()
        .map(|change| change[3].clone())
        .collect())
}

#[tokio::test(flavor = "multi_thread")]
async fn a_soft_delete_logs_an_update_of_deleted_at_where_the_control_logs_a_delete() {
    let (app, _dir) = serve::<KeptPile>("log").await;
    app.scope(async || -> laravel::Result<()> {
        let pile = trashed_kept().await?;

        assert_eq!(ops().await?, ["create", "update"]);
        assert_eq!(version(&pile.id, "deleted_at").await?, Some(2));

        Ok(())
    })
    .await
    .unwrap();

    let (app, _dir) = serve::<Pile>("log_control").await;
    app.scope(async || -> laravel::Result<()> {
        let pile = trashed_control().await?;

        assert_eq!(ops().await?, ["create", "delete"]);
        assert_eq!(version(&pile.id, "deleted_at").await?, None);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pull_sends_a_trashed_row_with_its_deleted_at_where_the_control_lists_it_as_deleted() {
    let (app, _dir) = serve::<KeptPile>("pull").await;
    app.scope(async || -> laravel::Result<()> {
        let pile = trashed_kept().await?;
        let pull = pull_json(&app, 1, 0).await;
        let row = &pull["changes"]["piles"]["upserted"][0];

        assert_eq!(row["id"], json!(pile.id));
        assert_eq!(row["notes"], "Refusal at 30 ft");
        assert!(row["deleted_at"].is_string(), "{row}");
        assert_eq!(row["deleted_at"], json!(pile.deleted_at));
        assert_eq!(pull["changes"]["piles"]["deleted"], json!([]));

        Ok(())
    })
    .await
    .unwrap();

    let (app, _dir) = serve::<Pile>("pull_control").await;
    app.scope(async || -> laravel::Result<()> {
        let pile = trashed_control().await?;
        let pull = pull_json(&app, 1, 0).await;

        assert_eq!(pull["changes"]["piles"]["upserted"], json!([]));
        assert_eq!(pull["changes"]["piles"]["deleted"], json!([pile.id]));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_bootstrap_streams_a_trashed_row_with_its_deleted_at_where_the_control_leaves_it_out() {
    let (app, _dir) = serve::<KeptPile>("bootstrap").await;
    app.scope(async || -> laravel::Result<()> {
        let pile = trashed_kept().await?;
        let response = app.get("/sync/bootstrap?schema=1").token("1").await;
        let (rows, _) = stream_lines(&response.text());

        assert_eq!(streamed_ids(&rows, "piles"), [pile.id.to_string()]);
        assert!(rows[0]["row"]["deleted_at"].is_string(), "{rows:?}");
        assert_eq!(rows[0]["row"]["deleted_at"], json!(pile.deleted_at));

        Ok(())
    })
    .await
    .unwrap();

    let (app, _dir) = serve::<Pile>("bootstrap_control").await;
    app.scope(async || -> laravel::Result<()> {
        trashed_control().await?;
        let response = app.get("/sync/bootstrap?schema=1").token("1").await;
        let (rows, _) = stream_lines(&response.text());

        assert_eq!(rows, Vec::<Value>::new());

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_load_streams_a_trashed_row_with_its_deleted_at() {
    let (app, _dir) = serve::<LazyKeptPile>("load").await;

    app.scope(async || -> laravel::Result<()> {
        let pile = trashed_kept().await?;
        let response = app
            .post("/sync/load?schema=1")
            .token("1")
            .json(json!({ "requests": [{ "table": "piles" }] }))
            .await;
        let (rows, _) = stream_lines(&response.text());

        assert_eq!(streamed_ids(&rows, "piles"), [pile.id.to_string()]);
        assert!(rows[0]["row"]["deleted_at"].is_string(), "{rows:?}");
        assert_eq!(rows[0]["row"]["deleted_at"], json!(pile.deleted_at));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn an_edit_of_a_trashed_row_applies_where_the_control_refuses_it_deleted_on_server() {
    let (app, _dir) = serve::<KeptPile>("edit").await;
    app.scope(async || -> laravel::Result<()> {
        let pile = trashed_kept().await?;
        let base = version(&pile.id, "notes").await?.unwrap();
        let result = push(
            &app,
            "device-1",
            update(&pile.id, "notes", json!("Redriven"), base),
        )
        .await;
        let after = stored(&pile.id).await?;

        assert_eq!(result["fields"]["notes"]["outcome"], "applied");
        assert_eq!(after.notes.as_deref(), Some("Redriven"));
        assert_eq!(after.deleted_at, pile.deleted_at);

        Ok(())
    })
    .await
    .unwrap();

    let (app, _dir) = serve::<Pile>("edit_control").await;
    app.scope(async || -> laravel::Result<()> {
        let pile = trashed_control().await?;
        let base = version(&pile.id, "notes").await?.unwrap();

        assert_eq!(
            push(&app, "device-1", update(&pile.id, "notes", json!("Redriven"), base)).await,
            json!({ "table": "piles", "id": pile.id, "outcome": "rejected", "reason": "deleted_on_server" })
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pushed_deleted_at_trashes_the_row_and_a_pushed_null_restores_it() {
    let (app, _dir) = serve::<KeptPile>("push_field").await;

    app.scope(async || -> laravel::Result<()> {
        let pile = kept().await?;
        let base = version(&pile.id, "deleted_at").await?.unwrap();
        let trash = push(
            &app,
            "device-1",
            update(
                &pile.id,
                "deleted_at",
                json!("2026-12-25T10:00:00.000000Z"),
                base,
            ),
        )
        .await;

        assert_eq!(trash["fields"]["deleted_at"]["outcome"], "applied");
        assert_eq!(
            json!(stored(&pile.id).await?.deleted_at),
            "2026-12-25T10:00:00Z"
        );

        let base = trash["fields"]["deleted_at"]["version"].as_i64().unwrap();
        let restore = push(
            &app,
            "device-1",
            update(&pile.id, "deleted_at", Value::Null, base),
        )
        .await;

        assert_eq!(restore["fields"]["deleted_at"]["outcome"], "applied");
        assert_eq!(stored(&pile.id).await?.deleted_at, None);
        assert_eq!(ops().await?, ["create", "update", "update"]);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pushed_delete_sets_deleted_at_and_logs_an_update_and_a_second_delete_writes_nothing() {
    let (app, _dir) = serve::<KeptPile>("push_delete").await;

    app.scope(async || -> laravel::Result<()> {
        let pile = kept().await?;
        let delete = json!({ "table": "piles", "id": pile.id, "op": "delete" });
        let first = push(&app, "device-1", delete.clone()).await;
        let deleted_at = stored(&pile.id).await?.deleted_at;

        assert_eq!(first["outcome"], "applied");
        assert!(deleted_at.is_some());
        assert_eq!(ops().await?, ["create", "update"]);

        // Another user's delete has no stored outcome to answer with, so it reaches the row.
        run(format!(
            "UPDATE piles SET deleted_at = '2026-12-25 10:00:00' WHERE id = '{}'",
            pile.id
        ))
        .await?;
        set_groups(2, &["company:1"]).await?;
        let second = app
            .post("/sync/push?schema=1")
            .token("2")
            .json(json!({ "cursor": 0, "device": "device-2", "changes": [delete], "commands": [] }))
            .await;

        assert_eq!(second.json()["changes"][0]["outcome"], "applied");
        assert_eq!(
            json!(stored(&pile.id).await?.deleted_at),
            "2026-12-25T10:00:00Z"
        );
        assert_eq!(ops().await?, ["create", "update", "update"]);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn make_sync_fields_compiles_deleted_at_into_the_trigger_as_a_field_and_sync_check_passes() {
    let (app, dir) = serve::<KeptPile>("make").await;

    app.scope(async || run(trigger_sql(&SyncedTable::of::<Pile>())).await)
        .await
        .unwrap();
    app.command("sync:check").await.assert_failed();
    app.command("make:sync-fields KeptPile")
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
    let sql = trigger_sql(&SyncedTable::of::<KeptPile>());
    assert!(!migration.contains(".alter("), "{migration}");
    assert!(migration.contains(&format!("tx.query(r#\"{sql}\"#)")));

    app.scope(async || run(sql).await).await.unwrap();
    app.command("sync:check")
        .await
        .assert_successful()
        .assert_error_output_contains("KeptPile OK");

    app.scope(async || -> laravel::Result<()> {
        let pile = trashed_kept().await?;

        assert_eq!(ops().await?, ["create", "update"]);
        assert_eq!(version(&pile.id, "deleted_at").await?, Some(2));

        Ok(())
    })
    .await
    .unwrap();
}

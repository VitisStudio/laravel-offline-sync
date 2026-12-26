//! A synced model without `DELETED_AT` deletes its rows for good, as the PHP package's
//! tests/Feature/PushTest.php checks for a model without `SoftDeletes`. Its trigger logs the
//! `DELETE`, and a push tells an edit of a deleted record apart from an id the user never had by
//! the record's last groups in `sync_record_groups`.

mod support;

use laravel::db;
use laravel::model::model;
use laravel::testing::MakesHttpRequests as _;
use laravel_offline_sync::{
    FieldPolicy, PushPipe, PushRecord, PushVerdict, SYNC_TABLES_SQL, SyncField, SyncGroup,
    SyncModels, Synced, SyncedTable, trigger_sql,
};
use serde_json::{Value, json};
use support::{User, run, set_groups};

#[model(table = "pile_checks")]
pub struct Check {
    pub id: String,
    pub company_id: i64,
    pub result: Option<String>,
}

impl Synced for Check {
    const FIELDS: &[SyncField<Self>] =
        &[SyncField::new(Check::result, FieldPolicy::LastWriterWins)];
    const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::column("company", Check::company_id)];
}

#[laravel::container::singleton]
pub struct AllowPush;

impl PushPipe<Check> for AllowPush {
    type User = User;

    async fn push(&self, _: &User, _: &mut PushRecord<Check>) -> laravel::Result<PushVerdict> {
        Ok(PushVerdict::Pass)
    }
}

const CHECK: &str = "01JFZ8T3M6Q2W9D4H7K1N5R8VB";

fn models(models: &mut SyncModels) {
    models.add::<Check>().push_pipe::<Check, AllowPush>();
}

async fn install() -> laravel::Result<()> {
    db::default_connection()?
        .query(SYNC_TABLES_SQL)
        .unprepared()
        .await?;
    run(
        "CREATE TABLE pile_checks (id text PRIMARY KEY, company_id bigint NOT NULL, result text);
        CREATE TABLE test_users (id bigint PRIMARY KEY, groups text NOT NULL);"
            .to_owned(),
    )
    .await?;
    run(trigger_sql(&SyncedTable::of::<Check>())).await?;
    set_groups(1, &["company:1"]).await?;
    set_groups(2, &["company:1"]).await?;
    set_groups(3, &["company:2"]).await
}

async fn result_of(app: &laravel::Application, user: i64, change: Value) -> Value {
    let response = app
        .post("/sync/push?schema=1")
        .token(user.to_string())
        .json(json!({ "cursor": 0, "device": "device-1", "changes": [change], "commands": [] }))
        .await;
    response.assert_status(200);

    response.json()["changes"][0].clone()
}

fn edit(id: &str) -> Value {
    json!({ "table": "pile_checks", "id": id, "op": "update", "fields": { "result": { "value": "fail", "base": 1 } } })
}

fn delete(id: &str) -> Value {
    json!({ "table": "pile_checks", "id": id, "op": "delete" })
}

/// The op of each change of the check, in version order.
async fn logged() -> laravel::Result<Vec<String>> {
    db::query!("SELECT op FROM sync_changes WHERE record_id = {CHECK} ORDER BY version")
        .select_as::<String>()
        .await
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pushed_delete_removes_the_row_and_an_edit_after_it_is_deleted_on_server() {
    let (app, _dir) = support::app_with("hard_delete", models).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        run(format!(
            "INSERT INTO pile_checks (id, company_id, result) VALUES ('{CHECK}', 1, 'pass')"
        ))
        .await?;

        let deleted = result_of(&app, 2, delete(CHECK)).await;
        let rows = db::query!("SELECT count(*) FROM pile_checks")
            .scalar::<i64>()
            .await?;

        assert_eq!(deleted["outcome"], "applied");
        assert_eq!(rows, Some(0));
        assert_eq!(logged().await?, ["create", "delete"]);

        // The record's last groups hold company:1, which user 1 has and user 3 does not.
        let mine = result_of(&app, 1, edit(CHECK)).await;
        let theirs = result_of(&app, 3, edit(CHECK)).await;
        let never = result_of(&app, 1, edit("01JFZ8T3M6Q2W9D4H7K1N5R8VC")).await;

        assert_eq!(
            (&mine["reason"], &theirs["reason"], &never["reason"]),
            (
                &json!("deleted_on_server"),
                &json!("out_of_scope"),
                &json!("out_of_scope")
            )
        );

        // A delete of a record that is already deleted is applied and writes nothing.
        let again = result_of(&app, 1, delete(CHECK)).await;
        let elsewhere = result_of(&app, 3, delete(CHECK)).await;

        assert_eq!(again["outcome"], "applied");
        assert_eq!(elsewhere["reason"], "out_of_scope");
        assert_eq!(logged().await?, ["create", "delete"]);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn an_update_of_a_table_without_deleted_at_logs_its_fields() {
    let (app, _dir) = support::app_with("hard_delete_update", models).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        run(format!(
            "INSERT INTO pile_checks (id, company_id, result) VALUES ('{CHECK}', 1, 'pass');
            UPDATE pile_checks SET result = 'retest' WHERE id = '{CHECK}';"
        ))
        .await?;

        assert_eq!(logged().await?, ["create", "update"]);

        Ok(())
    })
    .await
    .unwrap();
}

/// Cascades a pushed delete to the check's notes. It leaves the check's photos, so they hold the
/// row, and it fails on the check's audits, whose column takes no null.
#[laravel::container::singleton]
pub struct CascadeToNotes;

impl PushPipe<Check> for CascadeToNotes {
    type User = User;

    async fn push(&self, _: &User, record: &mut PushRecord<Check>) -> laravel::Result<PushVerdict> {
        let id = record.id.clone();
        db::query!("DELETE FROM check_items WHERE check_id = {id} AND kind = 'note'")
            .delete()
            .await?;
        db::query!(
            "UPDATE check_items SET check_id = NULL WHERE check_id = {id} AND kind = 'audit'"
        )
        .update()
        .await?;

        Ok(PushVerdict::Pass)
    }
}

#[tokio::test(flavor = "multi_thread")]
async fn a_delete_that_fails_in_a_pipe_or_in_the_database_rolls_back_and_is_refused_alone() {
    let (app, _dir) = support::app_with("hard_delete_refused", |models| {
        models.add::<Check>().push_pipe::<Check, CascadeToNotes>();
    })
    .await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        run("CREATE TABLE check_items (check_id text NOT NULL REFERENCES pile_checks (id), kind text NOT NULL);
            INSERT INTO pile_checks (id, company_id) VALUES ('photo', 1), ('audit', 1), ('free', 1);
            INSERT INTO check_items (check_id, kind) VALUES
                ('photo', 'note'), ('photo', 'photo'), ('audit', 'note'), ('audit', 'audit'), ('free', 'note');"
            .to_owned())
        .await?;
        let changes = json!([delete("photo"), delete("audit"), delete("free")]);
        let push = async || {
            app.post("/sync/push?schema=1")
                .token("1")
                .json(json!({ "cursor": 0, "device": "device-1", "changes": changes, "commands": [] }))
                .await
        };

        let sent = push().await;
        sent.assert_status(200);

        assert_eq!(
            sent.json()["changes"],
            json!([
                { "table": "pile_checks", "id": "photo", "outcome": "rejected", "reason": "validation", "message": "The database refused the record (SQLSTATE 23503)." },
                { "table": "pile_checks", "id": "audit", "outcome": "rejected", "reason": "validation", "message": "The database refused the record (SQLSTATE 23502)." },
                { "table": "pile_checks", "id": "free", "outcome": "applied" },
            ])
        );

        // Each refused delete keeps its row and the note that its pipe deleted.
        let checks = db::query!("SELECT id FROM pile_checks ORDER BY id")
            .select_as::<String>()
            .await?;
        let notes = db::query!("SELECT check_id FROM check_items WHERE kind = 'note' ORDER BY check_id")
            .select_as::<String>()
            .await?;
        assert_eq!(checks, ["audit", "photo"]);
        assert_eq!(notes, ["audit", "photo"]);

        // The refusals are stored, so a resend is answered even once the delete would work.
        run("DELETE FROM check_items".to_owned()).await?;
        assert_eq!(push().await.text(), sent.text());

        Ok(())
    })
    .await
    .unwrap();
}

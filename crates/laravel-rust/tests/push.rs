//! `POST /sync/push` on committed data, as the PHP package's tests/Feature/PushTest.php runs it:
//! one test for each `FieldPolicy` and each `RejectionReason`, then the resends, the scope, the
//! pipes and the versions. The sync triggers fire at commit, and `#[laravel::test]` never commits,
//! so these run in plain tokio tests and send their pushes through the app's HTTP stack.

mod support;

use std::sync::Mutex;
use std::time::{Duration, Instant};

use laravel::auth::{Authorizable as _, policy};
use laravel::config::database::ConnectionConfig;
use laravel::container::singleton;
use laravel::db::{self, DatabaseManager};
use laravel::model::{Column, model};
use laravel::str::Ulid;
use laravel::testing::{MakesHttpRequests as _, TestResponse};
use laravel::time::Timestamp;
use laravel_offline_sync::{
    FieldPolicy, PushPipe, PushRecord, PushVerdict, SYNC_TABLES_SQL, SyncField, SyncGroup,
    SyncModels, Synced, SyncedTable, trigger_sql,
};
use serde_json::{Value, json};
use support::{PileCheck, User, run, set_groups};

/// The conformance suite's `piles`, as the test build declares it.
#[model(table = "piles")]
pub struct PushPile {
    pub id: String,
    pub company_id: i64,
    pub project_id: i64,
    pub status: Option<String>,
    pub notes: Option<String>,
    pub hours: Option<i64>,
    #[default]
    pub approved: bool,
    pub deleted_at: Option<Timestamp>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

impl Synced for PushPile {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(PushPile::company_id, FieldPolicy::LastWriterWins),
        SyncField::new(PushPile::project_id, FieldPolicy::LastWriterWins),
        SyncField::new(PushPile::status, FieldPolicy::LastWriterWins),
        SyncField::new(PushPile::notes, FieldPolicy::LastWriterWins),
        SyncField::new(PushPile::hours, FieldPolicy::Reject),
        SyncField::new(PushPile::approved, FieldPolicy::ServerOwned),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[
        SyncGroup::column("company", PushPile::company_id),
        SyncGroup::column("project", PushPile::project_id),
    ];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(PushPile::deleted_at);
}

/// The same table, with `hours` a counter, as the PHP package's tests/Fixtures/CountedPile.php.
#[model(table = "piles")]
pub struct CountedPile {
    pub id: String,
    pub company_id: i64,
    pub project_id: i64,
    pub hours: Option<i64>,
    pub deleted_at: Option<Timestamp>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

impl Synced for CountedPile {
    const FIELDS: &[SyncField<Self>] = &[SyncField::new(CountedPile::hours, FieldPolicy::Counter)];
    const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::column("company", CountedPile::company_id)];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(CountedPile::deleted_at);
}

/// A model whose key is a `Ulid`, which writes its ids in lowercase.
#[model(table = "ulid_piles")]
pub struct UlidPile {
    pub id: Ulid,
    pub company_id: i64,
    pub notes: Option<String>,
    pub deleted_at: Option<Timestamp>,
}

impl Synced for UlidPile {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(UlidPile::company_id, FieldPolicy::LastWriterWins),
        SyncField::new(UlidPile::notes, FieldPolicy::LastWriterWins),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::column("company", UlidPile::company_id)];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(UlidPile::deleted_at);
}

const TABLES_SQL: &str = "
CREATE TABLE piles (
    id text PRIMARY KEY,
    company_id bigint NOT NULL,
    project_id bigint NOT NULL,
    status text,
    notes text,
    hours bigint,
    approved boolean NOT NULL DEFAULT false,
    deleted_at timestamp(0),
    created_at timestamp(0),
    updated_at timestamp(0)
);
CREATE TABLE ulid_piles (id text PRIMARY KEY, company_id bigint NOT NULL, notes text, deleted_at timestamp(0));
CREATE TABLE test_users (id bigint PRIMARY KEY, groups text NOT NULL);
";

/// Passes every write that the user's groups and the pull pipes allow.
#[singleton]
pub struct AllowPush;

impl<M: Synced> PushPipe<M> for AllowPush {
    type User = User;

    async fn push(&self, _: &User, _: &mut PushRecord<M>) -> laravel::Result<PushVerdict> {
        Ok(PushVerdict::Pass)
    }
}

pub struct PilePolicy;

#[policy]
impl PilePolicy {
    pub fn update(_user: &User, pile: &PushPile) -> bool {
        !pile.approved
    }
}

/// Refuses any write to an approved pile through `PilePolicy`, and trims pushed notes, as the PHP
/// package's tests/Fixtures/RefuseApproved.php.
#[singleton]
pub struct RefuseApproved;

impl PushPipe<PushPile> for RefuseApproved {
    type User = User;

    async fn push(
        &self,
        user: &User,
        record: &mut PushRecord<PushPile>,
    ) -> laravel::Result<PushVerdict> {
        if let Some(row) = &record.row
            && !user.can(PilePolicy::update, row).await?
        {
            return Ok(PushVerdict::refuse("This pile is signed off."));
        }

        if let Some(Value::String(notes)) = record.values.get_mut("notes") {
            *notes = notes.trim().to_owned();
        }

        Ok(PushVerdict::Pass)
    }
}

type Callback = Box<dyn FnOnce() -> std::pin::Pin<Box<dyn Future<Output = ()> + Send>> + Send>;

/// Runs the callback that the test sets while the push holds its rows.
static DURING_PUSH: Mutex<Option<Callback>> = Mutex::new(None);

#[singleton]
pub struct RunDuringPush;

impl PushPipe<PushPile> for RunDuringPush {
    type User = User;

    async fn push(&self, _: &User, _: &mut PushRecord<PushPile>) -> laravel::Result<PushVerdict> {
        let callback = DURING_PUSH.lock().unwrap().take();
        if let Some(callback) = callback {
            callback().await;
        }

        Ok(PushVerdict::Pass)
    }
}

fn allowed(models: &mut SyncModels) {
    models
        .add::<PushPile>()
        .add::<UlidPile>()
        .push_pipe::<PushPile, AllowPush>()
        .push_pipe::<UlidPile, AllowPush>();
}

async fn install<M: Synced>() -> laravel::Result<()> {
    db::default_connection()?
        .query(SYNC_TABLES_SQL)
        .unprepared()
        .await?;
    db::default_connection()?
        .query(TABLES_SQL)
        .unprepared()
        .await?;
    run(trigger_sql(&SyncedTable::of::<M>())).await?;
    run(trigger_sql(&SyncedTable::of::<UlidPile>())).await?;
    set_groups(1, &["company:1"]).await?;
    set_groups(2, &["company:1"]).await?;
    set_groups(3, &["company:2"]).await
}

/// An app on a database of its own with these models, its tables installed.
async fn app(
    name: &str,
    models: fn(&mut SyncModels),
) -> (laravel::Application, support::tempfile_dir::Dir) {
    let (app, dir) = support::app_with(&format!("push_{name}"), models).await;
    app.scope(install::<PushPile>).await.unwrap();

    (app, dir)
}

async fn push(app: &laravel::Application, user: i64, changes: Value) -> TestResponse {
    app.post("/sync/push?schema=1")
        .header("accept", "application/json")
        .token(user.to_string())
        .json(json!({ "cursor": 0, "device": "device-1", "changes": changes, "commands": [] }))
        .await
}

/// The one change result of a push.
async fn result_of(app: &laravel::Application, user: i64, change: Value) -> Value {
    let response = push(app, user, json!([change])).await;
    response.assert_status(200);

    response.json()["changes"][0].clone()
}

fn update_of(id: &str, fields: &[(&str, Value, i64)]) -> Value {
    let fields: serde_json::Map<String, Value> = fields
        .iter()
        .map(|(name, value, base)| ((*name).to_owned(), json!({ "value": value, "base": base })))
        .collect();

    json!({ "table": "piles", "id": id, "op": "update", "fields": fields })
}

fn create_of(id: &str, fields: Value) -> Value {
    let fields: serde_json::Map<String, Value> = fields
        .as_object()
        .unwrap()
        .iter()
        .map(|(name, value)| (name.clone(), json!({ "value": value })))
        .collect();

    json!({ "table": "piles", "id": id, "op": "create", "fields": fields })
}

fn delete_of(id: &str) -> Value {
    json!({ "table": "piles", "id": id, "op": "delete" })
}

/// Writes a pile through SQL, so its trigger logs it, in company 1 and project 1 unless `values`
/// say otherwise.
async fn seed(id: &str, values: Value) -> laravel::Result<()> {
    let mut row = json!({ "id": id, "company_id": 1, "project_id": 1 });
    row.as_object_mut()
        .unwrap()
        .extend(values.as_object().unwrap().clone());
    let columns: Vec<&str> = row
        .as_object()
        .unwrap()
        .keys()
        .map(String::as_str)
        .collect();
    let columns = columns.join(", ");
    run(format!(
        "INSERT INTO piles ({columns}) SELECT {columns} FROM json_populate_record(NULL::piles, '{row}')"
    ))
    .await
}

async fn sql(statement: &str) -> laravel::Result<()> {
    run(statement.to_owned()).await
}

/// The version that last wrote each field of the pile.
async fn versions(id: &str) -> laravel::Result<Value> {
    let json = db::query!(
        "SELECT coalesce(json_object_agg(field, version), '{{}}')::text FROM sync_field_versions WHERE table_name = 'piles' AND record_id = {id}"
    )
    .scalar::<String>()
    .await?
    .unwrap_or_default();

    Ok(serde_json::from_str(&json)?)
}

async fn version(id: &str, field: &str) -> laravel::Result<i64> {
    Ok(versions(id).await?[field].as_i64().unwrap_or(0))
}

/// The pile's columns as JSON, deleted or not, or null.
async fn pile(id: &str) -> laravel::Result<Value> {
    let json = db::query!("SELECT row_to_json(p)::text FROM piles p WHERE id = {id}")
        .scalar::<String>()
        .await?;

    Ok(json.map_or(Value::Null, |json| serde_json::from_str(&json).unwrap()))
}

async fn count(sql: &str) -> laravel::Result<i64> {
    Ok(db::default_connection()?
        .query(db::AssertSqlSafe(sql.to_owned()))
        .scalar::<i64>()
        .await?
        .unwrap_or(0))
}

async fn changes() -> laravel::Result<Vec<Value>> {
    support::changes().await
}

const PILE: &str = "01JFZ8T3M6Q2W9D4H7K1N5R8VB";

#[tokio::test(flavor = "multi_thread")]
async fn last_writer_wins_applies_from_its_current_version_and_merges_over_a_newer_write() {
    let (app, _dir) = app("last_writer_wins", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "notes": "planned" })).await?;
        let v1 = version(PILE, "notes").await?;

        let applied = result_of(&app, 1, update_of(PILE, &[("notes", json!("first"), v1)])).await;
        let v2 = version(PILE, "notes").await?;
        let merged = result_of(&app, 2, update_of(PILE, &[("notes", json!("second"), v1)])).await;
        let v3 = version(PILE, "notes").await?;

        assert_eq!(
            applied["fields"],
            json!({ "notes": { "outcome": "applied", "version": v2 } })
        );
        assert_eq!(
            merged["fields"],
            json!({ "notes": { "outcome": "merged", "version": v3 } })
        );
        assert!(v3 > v2);
        assert_eq!(pile(PILE).await?["notes"], "second");
        assert_eq!(
            count("SELECT count(*) FROM sync_mutations WHERE outcome = 'merged'").await?,
            1
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn reject_refuses_only_its_field_in_a_same_field_conflict_and_applies_the_rest() {
    let (app, _dir) = app("reject", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "hours": 6, "notes": "planned" })).await?;
        let v1 = version(PILE, "hours").await?;
        sql(&format!("UPDATE piles SET hours = 8 WHERE id = '{PILE}'")).await?;
        let v2 = version(PILE, "hours").await?;

        let result = result_of(
            &app,
            1,
            update_of(PILE, &[("hours", json!(7), v1), ("notes", json!("Refusal at 28 ft"), v1)]),
        )
        .await;

        assert_eq!(
            result["fields"],
            json!({
                "hours": { "outcome": "rejected", "reason": "field_conflict", "server_value": 8, "server_version": v2 },
                "notes": { "outcome": "applied", "version": version(PILE, "notes").await? },
            })
        );
        let now = pile(PILE).await?;
        assert_eq!((&now["hours"], &now["notes"]), (&json!(8), &json!("Refusal at 28 ft")));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn counter_keeps_the_server_value_and_gives_it_a_new_version_so_a_pull_corrects_the_device() {
    let (app, _dir) = support::app_with("push_counter", |models| {
        models
            .add::<CountedPile>()
            .push_pipe::<CountedPile, AllowPush>();
    })
    .await;

    app.scope(async || -> laravel::Result<()> {
        install::<CountedPile>().await?;
        seed(PILE, json!({ "hours": 6 })).await?;
        let v1 = version(PILE, "hours").await?;
        let logged = changes().await?.len();

        let result = result_of(&app, 1, update_of(PILE, &[("hours", json!(40), v1)])).await;
        let v2 = version(PILE, "hours").await?;
        let log = changes().await?;

        assert_eq!(
            result["fields"],
            json!({ "hours": { "outcome": "overridden", "version": v2, "server_value": 6 } })
        );
        assert!(v2 > v1);
        assert_eq!(log.len(), logged + 1);
        assert_eq!(log.last().unwrap()[0], json!(v2));
        assert_eq!(pile(PILE).await?["hours"], 6);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn server_owned_is_overridden_with_the_same_new_version_as_the_fields_written_beside_it() {
    let (app, _dir) = app("server_owned", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({})).await?;
        let v1 = version(PILE, "approved").await?;

        let result = result_of(
            &app,
            1,
            update_of(
                PILE,
                &[
                    ("approved", json!(true), v1),
                    ("notes", json!("Driven"), v1),
                ],
            ),
        )
        .await;
        let version = result["fields"]["notes"]["version"].clone();

        assert_eq!(
            result["fields"],
            json!({
                "approved": { "outcome": "overridden", "version": version, "server_value": false },
                "notes": { "outcome": "applied", "version": version },
            })
        );
        assert_eq!(versions(PILE).await?["approved"], version);
        assert_eq!(versions(PILE).await?["notes"], version);
        assert_eq!(changes().await?.last().unwrap()[0], version);
        assert_eq!(pile(PILE).await?["approved"], false);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_creates_server_owned_field_is_overridden_with_the_column_default() {
    let (app, _dir) = app("create_server_owned", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        let result = result_of(
            &app,
            1,
            create_of(
                PILE,
                json!({ "company_id": 1, "project_id": 3, "approved": true }),
            ),
        )
        .await;
        let log = changes().await?;
        let version = log[0][0].clone();

        assert_eq!(
            result["fields"],
            json!({
                "company_id": { "outcome": "applied", "version": version },
                "project_id": { "outcome": "applied", "version": version },
                "approved": { "outcome": "overridden", "version": version, "server_value": false },
            })
        );
        assert_eq!(log.len(), 1);
        let created = pile(PILE).await?;
        assert_eq!(
            (&created["project_id"], &created["approved"]),
            (&json!(3), &json!(false))
        );
        assert!(created["created_at"].is_string() && created["updated_at"].is_string());

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn business_rule_refuses_a_record_that_a_policy_denies_with_each_pushed_fields_server_value()
{
    let (app, _dir) = app("business_rule", |models| {
        models
            .add::<PushPile>()
            .push_pipe::<PushPile, RefuseApproved>();
    })
    .await;

    app.scope(async || -> laravel::Result<()> {
        seed(
            PILE,
            json!({ "notes": "Refusal at 30 ft", "approved": true }),
        )
        .await?;
        let notes = version(PILE, "notes").await?;
        let logged = changes().await?;

        let result = result_of(
            &app,
            1,
            update_of(
                PILE,
                &[("notes", json!("changed"), notes), ("nope", json!(1), 0)],
            ),
        )
        .await;

        assert_eq!(
            result,
            json!({
                "table": "piles", "id": PILE, "outcome": "rejected", "reason": "business_rule",
                "message": "This pile is signed off.",
                "server_fields": { "notes": { "value": "Refusal at 30 ft", "version": notes } },
            })
        );
        assert_eq!(changes().await?, logged);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn validation_refuses_a_base_the_server_never_gave_out_and_a_field_that_does_not_sync() {
    let (app, _dir) = app("validation_fields", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "notes": "planned" })).await?;
        let v = version(PILE, "notes").await?;

        let result = result_of(
            &app,
            1,
            update_of(PILE, &[("notes", json!("x"), v + 5), ("deleted_at", Value::Null, v)]),
        )
        .await;

        assert_eq!(
            result["fields"],
            json!({
                "notes": {
                    "outcome": "rejected", "reason": "validation", "server_value": "planned", "server_version": v,
                    "message": format!("The base version {} is newer than the field's version {v}.", v + 5),
                },
                "deleted_at": { "outcome": "rejected", "reason": "validation", "message": "deleted_at is not a synced field of piles." },
            })
        );
        assert_eq!(changes().await?.len(), 1);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn validation_refuses_an_existing_id_and_a_record_the_database_refuses_without_failing_the_push()
 {
    let (app, _dir) = app("validation_records", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({})).await?;
        seed("other", json!({})).await?;
        let hours = version("other", "hours").await?;

        let response = push(
            &app,
            1,
            json!([
                create_of(PILE, json!({ "company_id": 1, "project_id": 1 })),
                create_of("no-company", json!({ "project_id": 1 })),
                update_of("other", &[("hours", json!("many"), hours)]),
                create_of("new-pile", json!({ "company_id": 1, "project_id": 2 })),
            ]),
        )
        .await;
        response.assert_status(200);
        let changes = response.json()["changes"].clone();

        assert_eq!(
            changes[0],
            json!({ "table": "piles", "id": PILE, "outcome": "rejected", "reason": "validation", "message": "A record with this id already exists." })
        );
        assert_eq!(
            changes[1],
            json!({ "table": "piles", "id": "no-company", "outcome": "rejected", "reason": "validation", "message": "The database refused the record (SQLSTATE 23502)." })
        );
        assert_eq!(
            changes[2],
            json!({ "table": "piles", "id": "other", "outcome": "rejected", "reason": "validation", "message": "The database refused the record (SQLSTATE 22P02)." })
        );
        assert_eq!(changes[3]["fields"]["project_id"]["outcome"], "applied");
        assert_eq!(pile("no-company").await?, Value::Null);
        assert_eq!(pile("new-pile").await?["project_id"], 2);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn validation_refuses_a_text_field_with_a_nul_character_without_failing_the_push() {
    let (app, _dir) = app("nul", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "notes": "Refusal at 30 ft" })).await?;
        let base = version(PILE, "notes").await?;
        let changes = json!([
            update_of(PILE, &[("notes", json!("pasted\0note"), base)]),
            create_of(
                "nul",
                json!({ "company_id": 1, "project_id": 1, "notes": "\0" })
            ),
            create_of(
                "clean",
                json!({ "company_id": 1, "project_id": 1, "notes": "ok" })
            ),
        ]);
        let sent = push(&app, 1, changes.clone()).await;
        sent.assert_status(200);
        let results = sent.json()["changes"].clone();

        assert_eq!(results[0]["reason"], "validation");
        assert_eq!(results[1]["reason"], "validation");
        assert_eq!(results[2]["fields"]["notes"]["outcome"], "applied");
        assert_eq!(pile(PILE).await?["notes"], "Refusal at 30 ft");
        assert_eq!(pile("nul").await?, Value::Null);
        assert_eq!(push(&app, 1, changes).await.text(), sent.text());

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn field_conflict_refuses_a_reject_field_that_someone_else_wrote_after_the_edit_began() {
    let (app, _dir) = app("field_conflict", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "hours": 6 })).await?;
        let base = version(PILE, "hours").await?;
        sql(&format!("UPDATE piles SET hours = 9 WHERE id = '{PILE}'")).await?;

        let result = result_of(&app, 1, update_of(PILE, &[("hours", json!(7), base)])).await;

        assert_eq!(
            result["fields"]["hours"],
            json!({ "outcome": "rejected", "reason": "field_conflict", "server_value": 9, "server_version": version(PILE, "hours").await? })
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn deleted_on_server_refuses_an_update_and_a_delete_of_it_is_applied_without_a_write() {
    let (app, _dir) = app("deleted_on_server", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "notes": "planned" })).await?;
        let base = version(PILE, "notes").await?;
        sql(&format!("UPDATE piles SET deleted_at = now() WHERE id = '{PILE}'")).await?;
        let logged = changes().await?;

        let update = result_of(&app, 1, update_of(PILE, &[("notes", json!("x"), base)])).await;
        let delete = result_of(&app, 2, delete_of(PILE)).await;

        assert_eq!(
            update,
            json!({ "table": "piles", "id": PILE, "outcome": "rejected", "reason": "deleted_on_server" })
        );
        assert_eq!(delete, json!({ "table": "piles", "id": PILE, "outcome": "applied" }));
        assert_eq!(changes().await?, logged);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn out_of_scope_refuses_an_id_that_does_not_exist_and_a_create_outside_the_users_groups() {
    let (app, _dir) = app("out_of_scope", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        let response = push(
            &app,
            1,
            json!([
                update_of("missing", &[("notes", json!("x"), 0)]),
                delete_of("missing-too"),
                create_of("elsewhere", json!({ "company_id": 2, "project_id": 1 })),
            ]),
        )
        .await;
        response.assert_status(200);
        let changes = response.json()["changes"].clone();

        let reasons: Vec<(&str, &str)> = changes
            .as_array()
            .unwrap()
            .iter()
            .map(|change| {
                (
                    change["id"].as_str().unwrap(),
                    change["reason"].as_str().unwrap(),
                )
            })
            .collect();
        assert_eq!(
            reasons,
            [
                ("missing", "out_of_scope"),
                ("missing-too", "out_of_scope"),
                ("elsewhere", "out_of_scope")
            ]
        );
        assert_eq!(
            changes[2]["message"],
            "The change would move the record out of your sync groups."
        );
        assert_eq!(count("SELECT count(*) FROM piles").await?, 0);
        assert_eq!(self::changes().await?, Vec::<Value>::new());

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_resend_after_a_lost_response_gets_the_stored_outcomes_and_changes_nothing() {
    let (app, _dir) = app("resend", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "notes": "planned", "hours": 6 })).await?;
        let base = version(PILE, "notes").await?;
        let changes = json!([
            update_of(
                PILE,
                &[
                    ("notes", json!("Refusal at 28 ft"), base),
                    ("hours", json!(7), base)
                ]
            ),
            create_of(
                "01JFZ8T3M6Q2W9D4H7K1N5R8VD",
                json!({ "company_id": 1, "project_id": 1 })
            ),
            delete_of("missing"),
        ]);

        let first = push(&app, 1, changes.clone()).await;
        first.assert_status(200);
        // The response is lost, and the office changes the notes before the device sends again.
        sql(&format!(
            "UPDATE piles SET notes = 'Office edit' WHERE id = '{PILE}'"
        ))
        .await?;
        let before = (
            self::changes().await?,
            count("SELECT count(*) FROM sync_mutations").await?,
            pile(PILE).await?,
        );

        let resend = push(&app, 1, changes).await;
        resend.assert_status(200);

        assert_eq!(resend.text(), first.text());
        assert_eq!(
            (
                self::changes().await?,
                count("SELECT count(*) FROM sync_mutations").await?,
                pile(PILE).await?,
            ),
            before
        );
        assert_eq!(pile(PILE).await?["notes"], "Office edit");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_guessed_id_of_another_companys_record_is_never_written_and_shows_nothing_of_it() {
    let (app, _dir) = app("guessed_id", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "company_id": 2, "notes": "Their notes" })).await?;
        let base = version(PILE, "notes").await?;
        let before = (changes().await?, pile(PILE).await?);

        let update = push(
            &app,
            1,
            json!([update_of(PILE, &[("notes", json!("Overwritten"), base), ("company_id", json!(1), base)])]),
        )
        .await;
        let delete = push(&app, 2, json!([delete_of(PILE)])).await;
        let create = push(
            &app,
            1,
            json!([create_of(PILE, json!({ "company_id": 1, "project_id": 1 }))]),
        )
        .await;

        let refused = json!({ "table": "piles", "id": PILE, "outcome": "rejected", "reason": "out_of_scope" });
        for response in [&update, &delete, &create] {
            response.assert_status(200);
            assert_eq!(response.json()["changes"][0], refused);
            assert!(!response.text().contains("Their notes"));
        }
        assert_eq!((changes().await?, pile(PILE).await?), before);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn an_update_that_would_move_a_record_into_another_company_is_refused() {
    let (app, _dir) = app("move_company", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "notes": "planned" })).await?;
        let base = version(PILE, "notes").await?;

        let result = result_of(
            &app,
            1,
            update_of(PILE, &[("company_id", json!(2), base), ("notes", json!("moved"), base)]),
        )
        .await;

        assert_eq!(
            result,
            json!({ "table": "piles", "id": PILE, "outcome": "rejected", "reason": "out_of_scope", "message": "The change would move the record out of your sync groups." })
        );
        let now = pile(PILE).await?;
        assert_eq!((&now["company_id"], &now["notes"]), (&json!(1), &json!("planned")));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_model_that_no_push_pipe_authorizes_refuses_every_write() {
    let (app, _dir) = app("no_push_pipe", |models| {
        models.add::<PushPile>();
    })
    .await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "notes": "planned" })).await?;
        let base = version(PILE, "notes").await?;
        let before = (changes().await?, pile(PILE).await?);

        let response = push(
            &app,
            1,
            json!([
                update_of(PILE, &[("notes", json!("x"), base)]),
                create_of("new-pile", json!({ "company_id": 1, "project_id": 1 })),
            ]),
        )
        .await;
        let delete = push(&app, 2, json!([delete_of(PILE)])).await;

        let results: Vec<Value> = [response.json(), delete.json()]
            .iter()
            .flat_map(|push| push["changes"].as_array().unwrap().clone())
            .collect();
        let reasons: Vec<&str> = results
            .iter()
            .map(|result| result["reason"].as_str().unwrap())
            .collect();
        assert_eq!(reasons, ["business_rule"; 3]);
        assert_eq!(
            results[1]["message"],
            "No push pipe authorizes writes to piles."
        );
        assert_eq!((changes().await?, pile(PILE).await?), before);
        assert_eq!(pile("new-pile").await?, Value::Null);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_value_that_a_push_pipe_changed_is_written_and_reported_as_overridden() {
    let (app, _dir) = app("pipe_changed", |models| {
        models
            .add::<PushPile>()
            .push_pipe::<PushPile, RefuseApproved>();
    })
    .await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "notes": "planned" })).await?;
        let base = version(PILE, "notes").await?;

        let result = result_of(&app, 1, update_of(PILE, &[("notes", json!("  Driven  "), base)])).await;

        assert_eq!(
            result["fields"]["notes"],
            json!({ "outcome": "overridden", "version": version(PILE, "notes").await?, "server_value": "Driven" })
        );
        assert_eq!(pile(PILE).await?["notes"], "Driven");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_delete_soft_deletes_the_record_and_logs_the_delete() {
    let (app, _dir) = app("delete", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({})).await?;

        let result = result_of(&app, 1, delete_of(PILE)).await;

        assert_eq!(
            result,
            json!({ "table": "piles", "id": PILE, "outcome": "applied" })
        );
        assert!(pile(PILE).await?["deleted_at"].is_string());
        assert_eq!(changes().await?.last().unwrap()[3], "delete");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_table_that_does_not_sync_is_refused_with_validation() {
    let (app, _dir) = app("not_synced", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        let result = result_of(&app, 1, json!({ "table": "installs", "id": "x", "op": "delete" })).await;

        assert_eq!(
            result,
            json!({ "table": "installs", "id": "x", "outcome": "rejected", "reason": "validation", "message": "installs is not a synced table." })
        );

        Ok(())
    })
    .await
    .unwrap();
}

/// A `Ulid` key reads either case and writes lowercase, so an uppercase id would reach the log as
/// the client wrote it and the client's next pull under the lowercase spelling, as two records.
/// The push refuses the id instead, before it looks for the record.
#[tokio::test(flavor = "multi_thread")]
async fn an_id_that_the_key_type_spells_another_way_is_refused_with_validation() {
    let (app, _dir) = app("ulid_case", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        let upper = "01JFZ8T3M6Q2W9D4H7K1N5R8VB";
        let lower = upper.to_lowercase();
        let create = |id: &str| {
            json!({ "table": "ulid_piles", "id": id, "op": "create", "fields": { "company_id": { "value": 1 } } })
        };

        let refused = result_of(&app, 1, create(upper)).await;
        let created = result_of(&app, 1, create(&lower)).await;
        let update = result_of(
            &app,
            1,
            json!({ "table": "ulid_piles", "id": upper, "op": "update", "fields": { "notes": { "value": "x", "base": 0 } } }),
        )
        .await;

        let message = "The id is not a UlidPile key as the server writes it.";
        assert_eq!(
            refused,
            json!({ "table": "ulid_piles", "id": upper, "outcome": "rejected", "reason": "validation", "message": message })
        );
        assert_eq!(update["message"], message);
        assert_eq!(created["fields"]["company_id"]["outcome"], "applied");
        assert_eq!(
            count("SELECT count(*) FROM ulid_piles").await?,
            1,
            "only the lowercase id is written"
        );

        Ok(())
    })
    .await
    .unwrap();
}

/// Each key column type with an id it holds and one it cannot. An id the column cannot hold names
/// no record, so an update or a delete of it is out of scope, and a create of it is refused by the
/// database, as the PHP package answers a push of an id too long for its column.
#[tokio::test(flavor = "multi_thread")]
async fn an_id_that_the_key_column_cannot_hold_refuses_only_its_change() {
    let long = "a".repeat(200);
    let uuid = "0193f5a0-0000-7000-8000-000000000001";
    let columns = [
        ("varchar", "varchar(26)", PILE, long.as_str(), "22001"),
        ("char", "char(26)", PILE, long.as_str(), "22001"),
        ("uuid", "uuid", uuid, "not-a-uuid", "22P02"),
    ];

    for (name, column, good, bad, state) in columns {
        let (app, _dir) = app(&format!("unheld_{name}"), allowed).await;

        app.scope(async || -> laravel::Result<()> {
            sql(&format!(
                "ALTER TABLE piles ALTER COLUMN id TYPE {column} USING NULL"
            ))
            .await?;
            let refusals = [
                (
                    create_of(bad, json!({ "company_id": 1, "project_id": 1 })),
                    json!({ "table": "piles", "id": bad, "outcome": "rejected", "reason": "validation", "message": format!("The database refused the record (SQLSTATE {state}).") }),
                ),
                (
                    update_of(bad, &[("notes", json!("x"), 0)]),
                    json!({ "table": "piles", "id": bad, "outcome": "rejected", "reason": "out_of_scope" }),
                ),
                (
                    delete_of(bad),
                    json!({ "table": "piles", "id": bad, "outcome": "rejected", "reason": "out_of_scope" }),
                ),
            ];

            for (change, refusal) in refusals {
                sql("DELETE FROM piles; DELETE FROM sync_mutations").await?;
                seed(good, json!({})).await?;
                let changes = json!([change, delete_of(good)]);
                let sent = push(&app, 1, changes.clone()).await;

                assert_eq!(sent.status().as_u16(), 200, "{column}: {change}");
                assert_eq!(sent.json()["changes"][0], refusal, "{column}: {change}");
                assert_eq!(sent.json()["changes"][1]["outcome"], "applied", "{column}: {change}");
                assert_eq!(push(&app, 1, changes).await.text(), sent.text());
            }

            Ok(())
        })
        .await
        .unwrap();
    }
}

/// Postgres holds no NUL character in text, so no query may carry such an id and no outcome is
/// stored under it. A resend is refused again the same way.
#[tokio::test(flavor = "multi_thread")]
async fn an_id_with_a_nul_character_refuses_only_its_change() {
    let (app, _dir) = app("nul_id", allowed).await;

    app.scope(async || -> laravel::Result<()> {
        let changes = json!([
            create_of("a\0", json!({ "company_id": 1, "project_id": 1 })),
            update_of("b\0", &[("notes", json!("x"), 0)]),
            delete_of("c\0"),
            { "table": "ulid_piles", "id": "d\0", "op": "delete" },
            create_of("clean", json!({ "company_id": 1, "project_id": 1 })),
        ]);
        let sent = push(&app, 1, changes.clone()).await;
        sent.assert_status(200);
        let results = sent.json()["changes"].clone();

        for (i, id) in ["a\0", "b\0", "c\0", "d\0"].into_iter().enumerate() {
            assert_eq!(
                results[i],
                json!({ "table": changes[i]["table"], "id": id, "outcome": "rejected", "reason": "validation", "message": "The id holds a NUL character, which the server cannot store." })
            );
        }
        assert_eq!(results[4]["fields"]["company_id"]["outcome"], "applied");
        assert_eq!(push(&app, 1, changes).await.text(), sent.text());

        Ok(())
    })
    .await
    .unwrap();
}

/// A parent's id in a field, which the write converts to the foreign key's own type.
#[tokio::test(flavor = "multi_thread")]
async fn a_parent_id_that_the_foreign_key_cannot_hold_refuses_only_its_change() {
    let (app, _dir) = app("unheld_parent", |models| {
        allowed(models);
        models
            .add::<PileCheck>()
            .push_pipe::<PileCheck, AllowPush>();
    })
    .await;

    app.scope(async || -> laravel::Result<()> {
        sql("ALTER TABLE piles ALTER COLUMN id TYPE varchar(26);
            CREATE TABLE pile_checks (id varchar(26) PRIMARY KEY, pile_id varchar(26) NOT NULL REFERENCES piles, result text)")
        .await?;
        run(trigger_sql(&SyncedTable::of::<PileCheck>())).await?;
        seed(PILE, json!({})).await?;
        let check = |id: &str, pile: &str| {
            json!({ "table": "pile_checks", "id": id, "op": "create", "fields": { "pile_id": { "value": pile } } })
        };
        let kept = result_of(&app, 1, check("kept", PILE)).await;
        let base = &kept["fields"]["pile_id"]["version"];
        let long = "a".repeat(200);

        let sent = push(
            &app,
            1,
            json!([
                check("created", &long),
                { "table": "pile_checks", "id": "kept", "op": "update", "fields": { "pile_id": { "value": long, "base": base } } },
                check("orphan", "no-such-pile"),
                check("good", PILE),
            ]),
        )
        .await;
        sent.assert_status(200);
        let results = sent.json()["changes"].clone();
        let refused = |state: &str| json!(format!("The database refused the record (SQLSTATE {state})."));

        assert_eq!(results[0]["message"], refused("22001"));
        assert_eq!(results[1]["message"], refused("22001"));
        assert_eq!(results[2]["reason"], "validation");
        assert_eq!(results[3]["fields"]["pile_id"]["outcome"], "applied");
        assert_eq!(
            count("SELECT count(*) FROM pile_checks WHERE pile_id = '01JFZ8T3M6Q2W9D4H7K1N5R8VB'").await?,
            2
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_body_that_breaks_the_push_schema_gets_422_and_another_schema_version_409() {
    let (app, _dir) = app("schema", allowed).await;

    let bodies = [
        json!({ "cursor": 0, "changes": [], "commands": [] }),
        json!({ "cursor": 0, "device": "d", "changes": [{ "table": "piles", "id": "a", "op": "update", "fields": { "notes": { "value": "x" } } }], "commands": [] }),
        json!({ "cursor": 0, "device": "d", "changes": [{ "table": "piles", "id": "a", "op": "upsert" }], "commands": [] }),
        json!({ "cursor": 0, "device": "d", "changes": [{ "table": "piles", "id": "a", "op": "delete", "fields": { "notes": { "value": 1 } } }], "commands": [] }),
        json!({ "cursor": 0, "device": "d", "changes": [update_of("a", &[("notes", json!("x"), -1)])], "commands": [] }),
        json!({ "cursor": 0, "device": "d", "changes": [update_of("a", &[("notes", json!("x"), 1)]), delete_of("a")], "commands": [] }),
    ];

    for body in bodies {
        let response = app.post("/sync/push?schema=1").token("1").json(&body).await;
        response.assert_status(422);
        assert!(response.json()["message"].is_string(), "{body}");
    }

    let other = app
        .post("/sync/push?schema=2")
        .token("1")
        .json(json!({ "cursor": 0, "device": "d", "changes": [], "commands": [] }))
        .await;
    other.assert_status(409);
    assert_eq!(
        other.json(),
        json!({ "message": "This server does not serve schema version 2." })
    );

    let unauthenticated = app
        .post("/sync/push?schema=1")
        .header("accept", "application/json")
        .json(json!({ "cursor": 0, "device": "d", "changes": [], "commands": [] }))
        .await;
    unauthenticated.assert_status(401);
}

/// A writer that waits on the pushed row's lock commits the moment the push commits, with the
/// very next version. The push reports the version it wrote, read in its own transaction under
/// the sync lock, never the writer's.
#[tokio::test(flavor = "multi_thread")]
async fn a_push_reports_its_own_version_when_a_writer_waiting_on_the_same_row_commits_right_after()
{
    let (app, _dir) = app("own_version", |models| {
        models
            .add::<PushPile>()
            .push_pipe::<PushPile, RunDuringPush>();
    })
    .await;

    app.scope(async || -> laravel::Result<()> {
        seed(PILE, json!({ "notes": "planned" })).await?;
        let base = version(PILE, "notes").await?;
        let manager = laravel::resolve::<DatabaseManager>().await?;
        let config: ConnectionConfig = db::default_connection()?.configuration().clone();
        let writer = manager.connect(config.clone())?;
        let observer = manager.connect(config)?;

        let handle = std::sync::Arc::new(Mutex::new(None));
        let task = handle.clone();
        *DURING_PUSH.lock().unwrap() = Some(Box::new(move || {
            Box::pin(async move {
                let id = PILE;
                *task.lock().unwrap() = Some(tokio::spawn(async move {
                    db::query!(writer, "UPDATE piles SET notes = 'Writer' WHERE id = {id}")
                        .update()
                        .await
                }));

                // The push holds the row, so the writer's update waits on its lock.
                let deadline = Instant::now() + Duration::from_secs(10);
                loop {
                    let waiting = db::query!(
                        observer,
                        "SELECT count(*) FROM pg_stat_activity WHERE wait_event_type = 'Lock' AND query LIKE 'UPDATE piles%'"
                    )
                    .scalar::<i64>()
                    .await
                    .unwrap()
                    .unwrap_or(0);
                    if waiting > 0 {
                        break;
                    }
                    assert!(Instant::now() < deadline, "the writer never waited on the row");
                    tokio::time::sleep(Duration::from_millis(1)).await;
                }
            })
        }));

        let result = result_of(&app, 1, update_of(PILE, &[("notes", json!("Pushed"), base)])).await;
        let writer = handle.lock().unwrap().take().expect("the pipe ran");
        writer.await.unwrap()?;
        let log = changes().await?;
        let stored: Value = serde_json::from_str(
            &db::query!("SELECT result::text FROM sync_mutations")
                .scalar::<String>()
                .await?
                .unwrap(),
        )?;

        assert_eq!(log.len(), 3);
        assert_eq!(result["fields"]["notes"], json!({ "outcome": "applied", "version": log[1][0] }));
        assert_eq!(log[2][0].as_i64(), log[1][0].as_i64().map(|version| version + 1));
        assert_eq!(json!(version(PILE, "notes").await?), log[2][0]);
        assert_eq!(stored, result["fields"]["notes"]);
        assert_eq!(pile(PILE).await?["notes"], "Writer");

        Ok(())
    })
    .await
    .unwrap();
}

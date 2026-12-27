//! Integer keys and device id blocks, as the PHP package's tests/Feature/IntegerKeysTest.php runs
//! them: block ownership, the registration bound, the sequence cap, the token-device binding, and
//! command-only tables.

mod support;

use laravel::db;
use laravel::model::{Column, model};
use laravel::testing::{MakesConsoleRequests as _, MakesHttpRequests as _};
use laravel::time::Timestamp;
use laravel_offline_sync::{
    Device, FieldPolicy, KeyBlock, PushPipe, PushRecord, PushVerdict, SYNC_TABLES_SQL, SyncField,
    SyncGroup, SyncModels, Synced, SyncedTable, register_device, trigger_sql,
};
use serde_json::{Value, json};
use support::{User, run, set_groups};

#[model(table = "crew_jobs")]
pub struct Job {
    pub id: i64,
    pub company_id: i64,
    pub name: Option<String>,
    pub deleted_at: Option<Timestamp>,
}

impl Synced for Job {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(Job::company_id, FieldPolicy::LastWriterWins),
        SyncField::new(Job::name, FieldPolicy::LastWriterWins),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::column("company", Job::company_id)];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(Job::deleted_at);
}

/// A job that devices create and delete only through commands.
#[model(table = "command_jobs")]
pub struct CommandJob {
    pub id: i64,
    pub company_id: i64,
    pub name: Option<String>,
}

impl Synced for CommandJob {
    const FIELDS: &[SyncField<Self>] = &[SyncField::new(
        CommandJob::name,
        FieldPolicy::LastWriterWins,
    )];
    const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::column("company", CommandJob::company_id)];
    const COMMAND_ONLY: bool = true;
}

#[laravel::container::singleton]
pub struct AllowPush;

impl<M: Synced> PushPipe<M> for AllowPush {
    type User = User;

    async fn push(&self, _: &User, _: &mut PushRecord<M>) -> laravel::Result<PushVerdict> {
        Ok(PushVerdict::Pass)
    }
}

fn models(models: &mut SyncModels) {
    models
        .add::<Job>()
        .add::<CommandJob>()
        .push_pipe::<Job, AllowPush>()
        .push_pipe::<CommandJob, AllowPush>();
}

async fn app(name: &str) -> (laravel::Application, support::tempfile_dir::Dir) {
    let (app, dir) = support::app_with(&format!("integer_{name}"), models).await;
    app.scope(async || -> laravel::Result<()> {
        db::default_connection()?
            .query(SYNC_TABLES_SQL)
            .unprepared()
            .await?;
        run("CREATE TABLE crew_jobs (id bigserial PRIMARY KEY, company_id bigint NOT NULL, name text, deleted_at timestamp(0));
            CREATE TABLE command_jobs (id bigserial PRIMARY KEY, company_id bigint NOT NULL, name text);
            CREATE TABLE test_users (id bigint PRIMARY KEY, groups text NOT NULL);"
            .to_owned())
        .await?;
        run(trigger_sql(&SyncedTable::of::<Job>())).await?;
        run(trigger_sql(&SyncedTable::of::<CommandJob>())).await?;
        set_groups(1, &["company:1"]).await?;
        set_groups(2, &["company:1"]).await
    })
    .await
    .unwrap();
    app.command("sync:install").await.assert_successful();

    (app, dir)
}

fn user(id: i64) -> User {
    User { id, token: None }
}

async fn push(
    app: &laravel::Application,
    token: &str,
    device: &str,
    changes: Value,
) -> (u16, Value) {
    let response = app
        .post("/sync/push?schema=1")
        .token(token)
        .json(json!({ "cursor": 0, "device": device, "changes": changes, "commands": [] }))
        .await;

    (response.status().as_u16(), response.json())
}

fn create(table: &str, id: impl ToString) -> Value {
    json!({ "table": table, "id": id.to_string(), "op": "create", "fields": { "company_id": { "value": 1 }, "name": { "value": "Dig" } } })
}

#[test]
fn a_block_holds_2_24_ids_above_the_server_ids_and_the_last_device_stays_below_2_53() {
    let first = KeyBlock::of(0);
    let last = KeyBlock::of(KeyBlock::LAST_DEVICE);
    let device = Device {
        number: 3,
        user_id: "1".into(),
        id: "phone".into(),
        token: None,
        earlier: vec![1],
    };
    let block = device.block();

    assert_eq!(first.first, 1 << 50);
    assert_eq!(first.last - first.first + 1, 1 << 24);
    assert!(last.last < 1 << 53);
    assert!(KeyBlock::of(KeyBlock::LAST_DEVICE + 1).last >= 1 << 53);
    assert!(KeyBlock::owns(&device, &block.first.to_string()));
    assert!(KeyBlock::owns(&device, &block.last.to_string()));
    assert!(KeyBlock::owns(
        &device,
        &(KeyBlock::of(1).first + 9).to_string()
    ));
    assert!(!KeyBlock::owns(&device, &KeyBlock::of(2).first.to_string()));
    assert!(!KeyBlock::owns(&device, &KeyBlock::OFFICE_LAST.to_string()));
    for id in [
        (block.first - 1).to_string(),
        (block.last + 1).to_string(),
        format!("0{}", block.first),
        format!("+{}", block.first),
        format!("{} ", block.first),
        String::new(),
    ] {
        assert!(!KeyBlock::owns(&device, &id), "{id:?}");
    }
}

#[tokio::test(flavor = "multi_thread")]
async fn a_device_that_registers_again_gets_a_new_block_and_no_number_past_the_last() {
    let (app, _dir) = app("register").await;

    app.scope(async || -> laravel::Result<()> {
        let first = register_device(&user(1), "phone", None).await?;
        let again = register_device(&user(1), "phone", None).await?;
        let other = register_device(&user(2), "phone", None).await?;

        assert_ne!(first.number, again.number);
        assert_ne!(again.number, other.number);
        assert_eq!(again.earlier, [first.number]);
        assert!(register_device(&user(1), "", None).await.is_err());

        run(format!(
            "ALTER TABLE sync_devices ALTER COLUMN device_no RESTART WITH {}",
            KeyBlock::LAST_DEVICE
        ))
        .await?;
        let last = register_device(&user(1), "tablet", None).await?;
        let past = register_device(&user(1), "laptop", None).await.unwrap_err();
        let rows = db::query!("SELECT count(*) FROM sync_devices WHERE device_id = 'laptop'")
            .scalar::<i64>()
            .await?;

        assert_eq!(last.number, KeyBlock::LAST_DEVICE);
        assert!(
            past.to_string().contains("No device number is left"),
            "{past}"
        );
        assert_eq!(rows, Some(0));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_create_takes_its_id_only_from_the_pushing_devices_block_and_ids_stay_strings() {
    let (app, _dir) = app("blocks").await;

    app.scope(async || -> laravel::Result<()> {
        let mine = register_device(&user(1), "phone-a", None).await?;
        let theirs = register_device(&user(2), "phone-b", None).await?;
        run("INSERT INTO crew_jobs (company_id, name) VALUES (1, 'Office')".to_owned()).await?;

        let (status, pushed) = push(
            &app,
            "1",
            "phone-a",
            json!([
                create("crew_jobs", mine.block().first + 3),
                create("crew_jobs", theirs.block().first),
                create("crew_jobs", 43),
                { "table": "crew_jobs", "id": "01", "op": "update", "fields": { "name": { "value": "x", "base": 0 } } },
            ]),
        )
        .await;
        let reasons: Vec<&Value> = pushed["changes"].as_array().unwrap().iter().map(|change| &change["reason"]).collect();

        assert_eq!(status, 200);
        assert_eq!(pushed["changes"][0]["fields"]["name"]["outcome"], "applied");
        assert_eq!(pushed["changes"][0]["id"], (mine.block().first + 3).to_string());
        assert_eq!(reasons[1..], [&json!("validation"), &json!("validation"), &json!("validation")]);
        assert_eq!(pushed["changes"][3]["message"], "A crew_jobs id is a decimal integer.");

        // A device that never registered owns no block.
        let (_, unregistered) = push(&app, "1", "phone-z", json!([create("crew_jobs", mine.block().first + 4)])).await;
        assert_eq!(unregistered["changes"][0]["reason"], "validation");

        let pull = app.get("/sync/pull?cursor=0&schema=1").token("2").await.json();
        let ids: Vec<&Value> = pull["changes"]["crew_jobs"]["upserted"].as_array().unwrap().iter().map(|row| &row["id"]).collect();

        assert_eq!(ids, [&json!("1"), &json!((mine.block().first + 3).to_string())]);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_device_bound_to_a_token_pushes_only_with_it_and_the_token_only_as_it() {
    let (app, _dir) = app("tokens").await;

    app.scope(async || -> laravel::Result<()> {
        let bound = register_device(&user(1), "phone-a", Some("tok-a")).await?;
        register_device(&user(1), "phone-b", None).await?;
        let change = json!([create("crew_jobs", bound.block().first)]);

        let (status, applied) = push(&app, "1.tok-a", "phone-a", change.clone()).await;
        let (no_token, _) = push(&app, "1", "phone-a", change.clone()).await;
        let (other_token, _) = push(&app, "1.tok-b", "phone-a", change.clone()).await;
        let (other_device, message) = push(&app, "1.tok-a", "phone-b", change).await;

        assert_eq!(
            (status, &applied["changes"][0]["fields"]["name"]["outcome"]),
            (200, &json!("applied"))
        );
        assert_eq!((no_token, other_token, other_device), (403, 403, 403));
        assert_eq!(message["message"], "This token is bound to another device.");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_resend_of_an_applied_create_is_answered_after_the_device_registers_again() {
    let (app, _dir) = app("resend").await;

    app.scope(async || -> laravel::Result<()> {
        let first = register_device(&user(1), "phone-a", None).await?;
        let change = json!([create("crew_jobs", first.block().first)]);
        let (_, sent) = push(&app, "1", "phone-a", change.clone()).await;

        register_device(&user(1), "phone-a", None).await?;
        let (_, resent) = push(&app, "1", "phone-a", change).await;

        assert_eq!(sent["changes"][0]["fields"]["name"]["outcome"], "applied");
        assert_eq!(resent, sent);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_create_from_an_earlier_block_applies_after_the_device_registers_again_for_that_device_only()
 {
    let (app, _dir) = app("kept_blocks").await;

    app.scope(async || -> laravel::Result<()> {
        let first = register_device(&user(1), "phone-1", Some("tok-1"))
            .await?
            .block()
            .first;
        register_device(&user(1), "phone-1", Some("tok-2")).await?;
        register_device(&user(1), "phone-2", None).await?;
        register_device(&user(2), "phone-1", None).await?;
        let tokens = db::query!("SELECT count(token_id) FROM sync_devices")
            .scalar::<i64>()
            .await?;

        let (moved, _) = push(
            &app,
            "1.tok-1",
            "phone-1",
            json!([create("crew_jobs", first + 7)]),
        )
        .await;
        let (_, other_device) = push(
            &app,
            "1",
            "phone-2",
            json!([create("crew_jobs", first + 8)]),
        )
        .await;
        let (_, other_user) = push(
            &app,
            "2",
            "phone-1",
            json!([create("crew_jobs", first + 9)]),
        )
        .await;
        let (_, applied) = push(
            &app,
            "1.tok-2",
            "phone-1",
            json!([create("crew_jobs", first + 7)]),
        )
        .await;

        assert_eq!(tokens, Some(1));
        assert_eq!(moved, 403);
        assert_eq!(other_device["changes"][0]["reason"], "validation");
        assert_eq!(other_user["changes"][0]["reason"], "validation");
        assert_eq!(applied["changes"][0].get("message"), None);
        assert_eq!(
            applied["changes"][0]["fields"]["name"]["outcome"],
            "applied"
        );

        Ok(())
    })
    .await
    .unwrap();
}

/// The server mints the ids of an `integer` key itself, and a pushed update or delete may still
/// name one past the column's range. It names no record.
#[tokio::test(flavor = "multi_thread")]
async fn an_id_past_the_range_of_an_integer_column_refuses_only_its_change() {
    let (app, _dir) = app("narrow").await;

    app.scope(async || -> laravel::Result<()> {
        run("ALTER TABLE crew_jobs ALTER COLUMN id TYPE integer;
            INSERT INTO crew_jobs (id, company_id, name) VALUES (7, 1, 'Dig')"
            .to_owned())
        .await?;
        let update = |id: &str, name: &str| {
            json!({ "table": "crew_jobs", "id": id, "op": "update", "fields": { "name": { "value": name, "base": 0 } } })
        };

        for op in [update("3000000000", "x"), json!({ "table": "crew_jobs", "id": "3000000000", "op": "delete" })] {
            let (status, body) = push(&app, "1", "tablet", json!([op, update("7", "Fill")])).await;

            assert_eq!(status, 200, "{op}");
            assert_eq!(
                body["changes"][0],
                json!({ "table": "crew_jobs", "id": "3000000000", "outcome": "rejected", "reason": "out_of_scope" })
            );
            assert_eq!(body["changes"][1]["fields"]["name"]["outcome"], "merged");
        }

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_command_only_table_refuses_pushed_creates_and_deletes_and_takes_updates() {
    let (app, _dir) = app("command_only").await;

    app.scope(async || -> laravel::Result<()> {
        let device = register_device(&user(1), "phone-a", None).await?;
        run("INSERT INTO command_jobs (company_id, name) VALUES (1, 'Office'), (1, 'Yard')".to_owned()).await?;

        let (_, pushed) = push(
            &app,
            "1",
            "phone-a",
            json!([
                { "table": "command_jobs", "id": device.block().first.to_string(), "op": "create", "fields": { "company_id": { "value": 1 } } },
                { "table": "command_jobs", "id": "2", "op": "delete" },
                { "table": "command_jobs", "id": "1", "op": "update", "fields": { "name": { "value": "Renamed", "base": 1 } } },
            ]),
        )
        .await;

        assert_eq!(pushed["changes"][0]["message"], "command_jobs records are created and deleted only through commands.");
        assert_eq!(pushed["changes"][1]["reason"], "validation");
        assert_eq!(pushed["changes"][2]["fields"]["name"]["outcome"], "applied");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn an_uncapped_integer_key_fails_the_check_and_the_cap_stops_the_sequence_below_the_blocks() {
    let (app, _dir) = app("cap").await;

    app.scope(async || -> laravel::Result<()> {
        run("ALTER SEQUENCE crew_jobs_id_seq NO MAXVALUE".to_owned()).await
    })
    .await
    .unwrap();

    app.command("sync:check")
        .await
        .assert_failed()
        .assert_error_output_contains(
            "Job has integer keys that are not capped below the device id blocks",
        );
    app.get("/sync/pull?cursor=0&schema=1")
        .token("1")
        .await
        .assert_status(500);

    app.command("sync:install").await.assert_successful();
    app.command("sync:install").await.assert_successful();
    app.command("sync:check").await.assert_successful();

    app.scope(async || -> laravel::Result<()> {
        run(format!(
            "ALTER SEQUENCE crew_jobs_id_seq RESTART WITH {}",
            KeyBlock::OFFICE_LAST
        ))
        .await?;
        run("INSERT INTO crew_jobs (company_id) VALUES (1)".to_owned()).await?;
        let past = run("INSERT INTO crew_jobs (company_id) VALUES (1)".to_owned()).await;

        assert!(past.is_err());

        Ok(())
    })
    .await
    .unwrap();
}

//! The commands lane of `POST /sync/push` on committed data, as the PHP package's
//! tests/Feature/CommandsTest.php runs it, through the fixture command `pile.append_note`. The sync
//! triggers fire at commit, and `#[laravel::test]` never commits, so these run in plain tokio
//! tests and send their pushes through the app's HTTP stack.

mod support;

use laravel::container::singleton;
use laravel::db;
use laravel::model::update;
use laravel::testing::{MakesHttpRequests as _, TestResponse};
use laravel::validation::{Rule, Rules};
use laravel_offline_sync::{Command, CommandRefused, SyncCommand, SyncCommands};
use serde_json::{Value, json};
use support::{NotedPile, User, install_noted_piles, noted_pile, pull_json, set_groups};

/// The fixture command of conformance/README.md, as the test build registers it, and the text
/// `fail`, whose error is not a refusal.
#[singleton]
pub struct AppendNote;

impl SyncCommand for AppendNote {
    type User = User;

    async fn authorize(&self, command: &Command<'_, User>) -> laravel::Result<bool> {
        Ok(command.payload.get("text") != Some(&json!("forbidden")))
    }

    async fn handle(&self, command: &Command<'_, User>) -> laravel::Result<Value> {
        Rules::new()
            .field("pile_id", [Rule::required(), Rule::string()])
            .field("text", [Rule::required(), Rule::string()])
            .validate(command.payload)
            .await?;
        let id = command.payload["pile_id"].as_str().unwrap();
        let text = command.payload["text"].as_str().unwrap();

        let Some(mut pile) = NotedPile::find(id).await? else {
            return Err(CommandRefused::out_of_scope("No such pile.").into());
        };
        let notes = format!("{}{text}", pile.notes.as_deref().unwrap_or_default());
        update!(pile {
            notes: Some(notes.clone())
        })
        .await?;

        match text {
            "refused" => Err(CommandRefused::business_rule("This pile takes no refusals.").into()),
            "fail" => Err(laravel::Error::msg("The notes service is down.")),
            _ => Ok(json!({ "notes": notes, "seq": command.seq })),
        }
    }
}

fn commands(commands: &mut SyncCommands) {
    commands.add::<AppendNote>("pile.append_note");
}

/// An app on a database of its own, with one empty pile in company 1 and users 1 and 2 in it.
async fn app(name: &str) -> (laravel::Application, support::tempfile_dir::Dir, String) {
    let (app, dir) =
        support::app_with_commands(&format!("commands_{name}"), support::noted_piles, commands)
            .await;
    let pile = app
        .scope(async || -> laravel::Result<String> {
            install_noted_piles().await?;
            set_groups(1, &["company:1"]).await?;
            set_groups(2, &["company:1"]).await?;

            Ok(noted_pile(1, "").await?.id)
        })
        .await
        .unwrap();

    (app, dir, pile)
}

async fn send_as(
    app: &laravel::Application,
    user: i64,
    device: &str,
    commands: Value,
) -> TestResponse {
    app.post("/sync/push?schema=1")
        .header("accept", "application/json")
        .token(user.to_string())
        .json(json!({ "cursor": 0, "device": device, "changes": [], "commands": commands }))
        .await
}

async fn send(app: &laravel::Application, commands: Value) -> TestResponse {
    let response = send_as(app, 1, "device-1", commands).await;
    response.assert_status(200);

    response
}

fn append(pile: &str, id: &str, seq: i64, text: &str) -> Value {
    json!({ "id": id, "seq": seq, "name": "pile.append_note", "payload": { "pile_id": pile, "text": text } })
}

async fn notes(pile: &str) -> laravel::Result<String> {
    Ok(NotedPile::find_or_fail(pile)
        .await?
        .notes
        .unwrap_or_default())
}

async fn count(sql: &'static str) -> laravel::Result<i64> {
    Ok(db::default_connection()?
        .query(sql)
        .scalar::<i64>()
        .await?
        .unwrap_or(0))
}

#[tokio::test(flavor = "multi_thread")]
async fn runs_the_commands_of_one_device_in_seq_order_whatever_order_they_arrive_in() {
    let (app, _dir, pile) = app("seq_order").await;

    app.scope(async || -> laravel::Result<()> {
        let push = send(
            &app,
            json!([
                append(&pile, "c3", 3, "c"),
                append(&pile, "c1", 1, "a"),
                append(&pile, "c2", 2, "b"),
            ]),
        )
        .await;

        assert_eq!(notes(&pile).await?, "abc");
        assert_eq!(
            push.json()["commands"],
            json!([
                { "id": "c3", "status": "done", "result": { "seq": 3, "notes": "abc" } },
                { "id": "c1", "status": "done", "result": { "seq": 1, "notes": "a" } },
                { "id": "c2", "status": "done", "result": { "seq": 2, "notes": "ab" } },
            ])
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn keeps_a_command_pending_behind_a_missing_seq_and_runs_it_once_the_gap_fills() {
    let (app, _dir, pile) = app("gap").await;

    app.scope(async || -> laravel::Result<()> {
        let early = send(
            &app,
            json!([append(&pile, "c2", 2, "b"), append(&pile, "c3", 3, "c")]),
        )
        .await;
        assert_eq!(
            early.json()["commands"],
            json!([{ "id": "c2", "status": "pending" }, { "id": "c3", "status": "pending" }])
        );
        assert_eq!(notes(&pile).await?, "");

        // A gap waits however often the device sends what it has.
        let again = send(&app, json!([append(&pile, "c3", 3, "c")])).await;
        assert_eq!(
            again.json()["commands"],
            json!([{ "id": "c3", "status": "pending" }])
        );
        assert_eq!(notes(&pile).await?, "");

        // The client sends its pending commands again with the one it had not sent.
        let filled = send(
            &app,
            json!([
                append(&pile, "c2", 2, "b"),
                append(&pile, "c3", 3, "c"),
                append(&pile, "c1", 1, "a"),
            ]),
        )
        .await;
        let statuses: Vec<Value> = filled.json()["commands"]
            .as_array()
            .unwrap()
            .iter()
            .map(|command| command["status"].clone())
            .collect();
        assert_eq!(statuses, [json!("done"), json!("done"), json!("done")]);
        assert_eq!(notes(&pile).await?, "abc");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn runs_a_resent_command_id_once_and_answers_with_its_stored_row_byte_for_byte() {
    let (app, _dir, pile) = app("resend").await;

    app.scope(async || -> laravel::Result<()> {
        let first = send(&app, json!([append(&pile, "c1", 1, "a")])).await;
        let logged = count("SELECT count(*) FROM sync_changes").await?;
        let resent = send(&app, json!([append(&pile, "c1", 1, "a")])).await;
        let changed_payload = send(&app, json!([append(&pile, "c1", 1, "zzz")])).await;

        assert_eq!(notes(&pile).await?, "a");
        assert_eq!(resent.text(), first.text());
        assert_eq!(changed_payload.text(), first.text());
        assert_eq!(count("SELECT count(*) FROM sync_commands").await?, 1);
        assert_eq!(count("SELECT count(*) FROM sync_changes").await?, logged);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_refusal_in_authorize_or_handle_rolls_back_its_writes_and_the_next_seq_runs() {
    let (app, _dir, pile) = app("refusals").await;

    app.scope(async || -> laravel::Result<()> {
        let push = send(
            &app,
            json!([
                append(&pile, "c1", 1, "forbidden"),
                append(&pile, "c2", 2, "refused"),
                append(&pile, "c3", 3, "c"),
            ]),
        )
        .await;

        assert_eq!(
            push.json()["commands"],
            json!([
                { "id": "c1", "status": "refused", "reason": "business_rule", "message": "You may not run pile.append_note." },
                { "id": "c2", "status": "refused", "reason": "business_rule", "message": "This pile takes no refusals." },
                { "id": "c3", "status": "done", "result": { "seq": 3, "notes": "c" } },
            ])
        );
        assert_eq!(notes(&pile).await?, "c");

        // The refused write logged nothing: the pile's changes are its create and c3's write.
        let pile_changes = db::query!(
            "SELECT count(*) FROM sync_changes WHERE table_name = 'piles' AND record_id = {pile}"
        )
        .scalar::<i64>()
        .await?;
        assert_eq!(pile_changes, Some(2));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn refuses_an_unknown_name_and_a_payload_that_fails_validation_as_validation() {
    let (app, _dir, pile) = app("validation").await;

    app.scope(async || -> laravel::Result<()> {
        let push = send(
            &app,
            json!([
                { "id": "c1", "seq": 1, "name": "pile.unknown", "payload": {} },
                { "id": "c2", "seq": 2, "name": "pile.append_note", "payload": { "pile_id": 7, "text": "b" } },
                append("01JFZ8T3M6Q2W9D4H7K1N5R8VB", "c3", 3, "c"),
            ]),
        )
        .await;

        assert_eq!(
            push.json()["commands"],
            json!([
                { "id": "c1", "status": "refused", "reason": "validation", "message": "No command is named pile.unknown." },
                { "id": "c2", "status": "refused", "reason": "validation", "message": "The pile id field must be a string." },
                { "id": "c3", "status": "refused", "reason": "out_of_scope", "message": "No such pile." },
            ])
        );
        assert_eq!(notes(&pile).await?, "");

        Ok(())
    })
    .await
    .unwrap();
}

/// Postgres holds no NUL character in text or jsonb.
#[tokio::test(flavor = "multi_thread")]
async fn a_payload_with_a_nul_character_is_refused_alone_and_the_refusal_is_stored() {
    let (app, _dir, pile) = app("nul").await;

    app.scope(async || -> laravel::Result<()> {
        let commands = json!([
            append(&pile, "c1", 1, "pasted\0note"),
            { "id": "c2", "seq": 2, "name": "pile.append_note", "payload": { "pile_id": pile, "text": "b", "tags": [{ "a\0": 1 }] } },
            append(&pile, "c3", 3, "c"),
        ]);
        let sent = send(&app, commands.clone()).await;
        let message = "The payload holds a NUL character, which the server cannot store.";

        assert_eq!(
            sent.json()["commands"],
            json!([
                { "id": "c1", "status": "refused", "reason": "validation", "message": message },
                { "id": "c2", "status": "refused", "reason": "validation", "message": message },
                { "id": "c3", "status": "done", "result": { "notes": "c", "seq": 3 } },
            ])
        );
        assert_eq!(send(&app, commands).await.text(), sent.text());

        // The pull sends the refused command back with a replacement character for each NUL.
        let pull = pull_json(&app, 1, 0).await;
        let rows = pull["changes"]["sync_commands"]["upserted"].as_array().unwrap();
        let c1 = rows.iter().find(|row| row["id"] == "c1").unwrap();
        assert_eq!(c1["status"], "refused");
        assert_eq!(c1["payload"], json!({ "pile_id": pile, "text": "pasted\u{fffd}note" }));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_command_refused_on_arrival_behind_a_missing_seq_holds_back_no_later_command() {
    let (app, _dir, pile) = app("nul_gap").await;

    app.scope(async || -> laravel::Result<()> {
        let waiting = send(
            &app,
            json!([
                append(&pile, "c2", 2, "b"),
                append(&pile, "c3", 3, "\0"),
                append(&pile, "c4", 4, "d")
            ]),
        )
        .await;
        let statuses: Vec<Value> = waiting.json()["commands"]
            .as_array()
            .unwrap()
            .iter()
            .map(|command| command["status"].clone())
            .collect();
        assert_eq!(statuses, ["pending", "refused", "pending"]);

        send(&app, json!([append(&pile, "c1", 1, "a")])).await;
        assert_eq!(notes(&pile).await?, "abd");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn refuses_another_users_command_id_and_a_reused_seq_without_storing_either() {
    let (app, _dir, pile) = app("foreign").await;

    app.scope(async || -> laravel::Result<()> {
        send(&app, json!([append(&pile, "c1", 1, "a")])).await;

        let foreign = send_as(&app, 2, "device-2", json!([append(&pile, "c1", 1, "b")])).await;
        let reused = send(&app, json!([append(&pile, "other", 1, "b")])).await;

        assert_eq!(
            foreign.json()["commands"],
            json!([{ "id": "c1", "status": "refused", "reason": "out_of_scope" }])
        );
        assert_eq!(
            reused.json()["commands"],
            json!([{ "id": "other", "status": "refused", "reason": "validation", "message": "This device already sent another command with seq 1." }])
        );
        let ids = db::query!("SELECT id FROM sync_commands")
            .select_as::<String>()
            .await?;
        assert_eq!(ids, ["c1"]);
        assert_eq!(notes(&pile).await?, "a");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn any_other_error_of_a_step_fails_the_whole_push_and_stores_nothing() {
    let (app, _dir, pile) = app("failure").await;

    app.scope(async || -> laravel::Result<()> {
        let response = app
            .post("/sync/push?schema=1")
            .header("accept", "application/json")
            .token("1")
            .json(json!({
                "cursor": 0,
                "device": "device-1",
                "changes": [{ "table": "piles", "id": "01JFZ8T3M6Q2W9D4H7K1N5R8VC", "op": "create", "fields": { "company_id": { "value": 1 }, "project_id": { "value": 1 } } }],
                "commands": [append(&pile, "c1", 1, "a"), append(&pile, "c2", 2, "fail")],
            }))
            .await;

        response.assert_status(500);
        assert_eq!(count("SELECT count(*) FROM sync_commands").await?, 0);
        assert_eq!(count("SELECT count(*) FROM sync_mutations").await?, 0);
        assert_eq!(count("SELECT count(*) FROM piles").await?, 1);
        assert_eq!(notes(&pile).await?, "");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pull_syncs_the_stored_status_and_result_back_to_the_users_devices_and_to_no_one_else() {
    let (app, _dir, pile) = app("pull").await;

    app.scope(async || -> laravel::Result<()> {
        let cursor = pull_json(&app, 1, 0).await["cursor"].as_i64().unwrap();
        let other_cursor = pull_json(&app, 2, 0).await["cursor"].as_i64().unwrap();
        send(
            &app,
            json!([append(&pile, "c1", 1, "a"), append(&pile, "c3", 3, "c")]),
        )
        .await;

        let pull = pull_json(&app, 1, cursor).await;
        let rows = pull["changes"]["sync_commands"]["upserted"]
            .as_array()
            .unwrap();
        let row = |id: &str| {
            rows.iter()
                .find(|row| row["id"] == id)
                .unwrap_or_else(|| panic!("{id} is listed"))
                .clone()
        };
        let mut c1 = row("c1");
        let versions = c1
            .as_object_mut()
            .unwrap()
            .remove("_field_versions")
            .unwrap();

        assert_eq!(rows.len(), 2);
        assert_eq!(
            c1,
            json!({
                "id": "c1", "seq": 1, "name": "pile.append_note", "payload": { "text": "a", "pile_id": pile },
                "status": "done", "reason": null, "message": null, "result": { "seq": 1, "notes": "a" },
                "_groups": ["_user:1"],
            })
        );
        let mut fields: Vec<&String> = versions.as_object().unwrap().keys().collect();
        fields.sort();
        assert_eq!(
            fields,
            ["message", "name", "payload", "reason", "result", "seq", "status"]
        );
        assert_eq!(row("c3")["status"], "pending");
        assert_eq!(pull["changes"]["piles"]["upserted"][0]["notes"], "a");
        assert_eq!(
            pull_json(&app, 2, other_cursor).await["changes"].get("sync_commands"),
            None
        );

        Ok(())
    })
    .await
    .unwrap();
}

//! `GET /sync/bootstrap` on committed data, through the app's HTTP stack, as the PHP package's
//! tests/Feature/BootstrapTest.php runs it.

mod support;

use std::collections::BTreeMap;
use std::sync::atomic::{AtomicUsize, Ordering};

use laravel::container::singleton;
use laravel::db;
use laravel::db::Builder;
use laravel::model::create;
use laravel::testing::MakesHttpRequests as _;
use laravel_offline_sync::{PullPipe, SyncModels};
use serde_json::{Value, json};
use support::{
    PartialPhoto, Pile, User, install_stream_models, pull_json, set_groups, stream_lines,
    stream_models, streamed_ids,
};

async fn bootstrap(app: &laravel::Application, user: i64, query: &str) -> (Vec<Value>, Value) {
    let response = app
        .get(format!("/sync/bootstrap?schema=1{query}"))
        .token(user.to_string())
        .await;
    response.assert_status(200);
    response.assert_header("content-type", "application/x-ndjson");

    stream_lines(&response.text())
}

async fn pile(
    id: &str,
    company_id: i64,
    project_id: i64,
    notes: Option<&str>,
) -> laravel::Result<()> {
    db::query!(
        "INSERT INTO piles (id, company_id, project_id, status, notes, created_at, updated_at) VALUES ({id}, {company_id}, {project_id}, 'planned', {notes}, now(), now())"
    )
    .insert()
    .await?;

    Ok(())
}

fn id(n: u32) -> String {
    format!("1{n:025}")
}

#[tokio::test(flavor = "multi_thread")]
async fn a_bootstrap_streams_the_instant_rows_of_the_users_groups_and_holds_no_partial_rows() {
    let (app, _dir) = support::app_with("bootstrap_instant", stream_models).await;

    app.scope(async || -> laravel::Result<()> {
        install_stream_models().await?;
        set_groups(1, &["company:7"]).await?;
        pile(&id(1), 7, 1, None).await?;
        pile(&id(2), 7, 2, None).await?;
        pile(&id(3), 8, 1, None).await?;
        pile(&id(4), 7, 1, None).await?;
        let deleted = id(4);
        db::query!("UPDATE piles SET deleted_at = now() WHERE id = {deleted}")
            .update()
            .await?;
        create!(PartialPhoto {
            id: "photo-1",
            pile_id: id(1)
        })
        .await?;

        let (rows, end) = bootstrap(&app, 1, "").await;
        let pull = pull_json(&app, 1, 0).await;

        assert_eq!(streamed_ids(&rows, "piles"), [id(1), id(2)]);
        assert!(rows.iter().all(|line| line["table"] == "piles"), "{rows:?}");
        assert_eq!(
            pull["changes"]["pile_photos"]["upserted"][0]["id"], "photo-1",
            "the pull still sends the Partial row"
        );
        let pulled = pull["changes"]["piles"]["upserted"]
            .as_array()
            .unwrap()
            .iter()
            .find(|row| row["id"] == id(1).as_str())
            .unwrap();
        assert_eq!(&rows[0]["row"], pulled);
        assert_eq!(end["cursor"], pull["cursor"]);
        assert_eq!(end["groups"], json!(["_user:1", "company:7", "public"]));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_bootstrap_streams_only_the_requested_groups_that_the_user_holds_through_the_pipes() {
    let (app, _dir) = support::app_with("bootstrap_requested", stream_models).await;

    app.scope(async || -> laravel::Result<()> {
        install_stream_models().await?;
        set_groups(2, &["project:1", "project:2"]).await?;
        pile(&id(1), 7, 1, None).await?;
        pile(&id(2), 7, 2, None).await?;
        pile(&id(3), 7, 1, Some("Hidden")).await?;
        pile(&id(4), 7, 9, None).await?;

        let (all, all_end) = bootstrap(&app, 2, "").await;
        let (some, some_end) = bootstrap(&app, 2, "&groups=project:2,project:9").await;

        assert_eq!(streamed_ids(&all, "piles"), [id(1), id(2)]);
        assert_eq!(streamed_ids(&some, "piles"), [id(2)]);
        assert_eq!(some_end, all_end);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_bootstrap_streams_every_row_of_a_set_larger_than_one_chunk_each_once() {
    let (app, _dir) = support::app_with("bootstrap_chunks", stream_models).await;

    app.scope(async || -> laravel::Result<()> {
        install_stream_models().await?;
        set_groups(1, &["company:7"]).await?;
        db::query!(
            "INSERT INTO piles (id, company_id, project_id, created_at, updated_at)
            SELECT '1' || lpad(n::text, 25, '0'), 7, 1, now(), now() FROM generate_series(1, 2500) AS n"
        )
        .insert()
        .await?;

        let (rows, _) = bootstrap(&app, 1, "").await;
        let mut ids = streamed_ids(&rows, "piles");
        ids.sort();
        ids.dedup();

        assert_eq!(rows.len(), 2500);
        assert_eq!(ids.len(), 2500);

        Ok(())
    })
    .await
    .unwrap();
}

/// Once the first chunk is read, and before the second, other writers commit: a row already
/// streamed changes and another is deleted, a row that sorts before the read position is created,
/// and rows not yet read are deleted or moved out of the user's groups. The pull pipe runs before
/// each chunk's query, so its second run writes them.
#[singleton]
pub struct WriteDuringStream;

static CHUNKS: AtomicUsize = AtomicUsize::new(0);

impl PullPipe<Pile> for WriteDuringStream {
    type User = User;

    async fn pull(&self, _: &User, query: Builder<Pile>) -> laravel::Result<Builder<Pile>> {
        if CHUNKS.fetch_add(1, Ordering::SeqCst) == 1 {
            let (streamed, deleted_early, created) = (id(10), id(20), format!("0{:025}", 1));
            let (deleted_late, moved_late) = (id(1400), id(1450));
            db::query!("UPDATE piles SET status = 'driven' WHERE id = {streamed}")
                .update()
                .await?;
            db::query!(
                "UPDATE piles SET deleted_at = now() WHERE id IN ({deleted_early}, {deleted_late})"
            )
            .update()
            .await?;
            pile(&created, 7, 1, None).await?;
            db::query!("UPDATE piles SET company_id = 8 WHERE id = {moved_late}")
                .update()
                .await?;
        }

        Ok(query)
    }
}

fn writing_models(models: &mut SyncModels) {
    models
        .add::<Pile>()
        .add::<PartialPhoto>()
        .pull_pipe::<Pile, WriteDuringStream>();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_client_that_applies_the_stream_then_pulls_from_its_cursor_holds_the_servers_rows() {
    let (app, _dir) = support::app_with("bootstrap_during", writing_models).await;

    app.scope(async || -> laravel::Result<()> {
        install_stream_models().await?;
        set_groups(1, &["company:7"]).await?;
        db::query!(
            "INSERT INTO piles (id, company_id, project_id, status, created_at, updated_at)
            SELECT '1' || lpad(n::text, 25, '0'), 7, 1, 'planned', now(), now() FROM generate_series(1, 1500) AS n"
        )
        .insert()
        .await?;

        let (rows, end) = bootstrap(&app, 1, "").await;
        let mut client: BTreeMap<String, Value> = rows
            .iter()
            .map(|line| (line["row"]["id"].as_str().unwrap().to_owned(), line["row"]["status"].clone()))
            .collect();
        let pull = pull_json(&app, 1, end["cursor"].as_i64().unwrap()).await;

        for row in pull["changes"]["piles"]["upserted"].as_array().unwrap() {
            client.insert(row["id"].as_str().unwrap().to_owned(), row["status"].clone());
        }
        for deleted in pull["changes"]["piles"]["deleted"].as_array().unwrap() {
            client.remove(deleted.as_str().unwrap());
        }

        let server: BTreeMap<String, Value> = db::query!(
            "SELECT id, status FROM piles WHERE company_id = 7 AND deleted_at IS NULL ORDER BY id"
        )
        .select()
        .await?
        .iter()
        .map(|row| {
            Ok((
                row.try_get::<String>("id")?,
                Value::String(row.try_get::<String>("status")?),
            ))
        })
        .collect::<laravel::Result<_>>()?;

        assert!(CHUNKS.load(Ordering::SeqCst) >= 2, "the writes ran during the stream");
        assert!(!streamed_ids(&rows, "piles").contains(&format!("0{:025}", 1)));
        assert!(server.contains_key(&format!("0{:025}", 1)));
        assert_eq!(client[&id(10)], "driven");
        assert_eq!(client, server);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_bootstrap_answers_a_bad_schema_or_groups_parameter_with_422_and_another_schema_with_409()
{
    let (app, _dir) = support::app_with("bootstrap_refused", stream_models).await;

    app.scope(async || -> laravel::Result<()> {
        install_stream_models().await?;
        set_groups(1, &["company:7"]).await?;

        for query in [
            "",
            "?schema=x",
            "?schema=1&groups=",
            "?schema=1&groups=a,,b",
            "?schema=1&groups=a%20b",
        ] {
            app.get(format!("/sync/bootstrap{query}"))
                .header("accept", "application/json")
                .token("1")
                .await
                .assert_status(422);
        }
        app.get("/sync/bootstrap?schema=2")
            .header("accept", "application/json")
            .token("1")
            .await
            .assert_status(409);

        Ok(())
    })
    .await
    .unwrap();
}

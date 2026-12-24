//! `POST /sync/load` on committed data, through the app's HTTP stack, as the PHP package's
//! tests/Feature/LoadTest.php runs it.

mod support;

use laravel::db;
use laravel::testing::MakesHttpRequests as _;
use serde_json::{Value, json};
use support::{
    install_stream_models, pull_json, set_groups, stream_lines, stream_models, streamed_ids,
};

async fn load(
    app: &laravel::Application,
    user: i64,
    body: &Value,
) -> laravel::testing::TestResponse {
    app.post("/sync/load?schema=1")
        .header("accept", "application/json")
        .token(user.to_string())
        .json(body)
        .await
}

async fn seed() -> laravel::Result<()> {
    db::query!(
        "INSERT INTO piles (id, company_id, project_id, created_at, updated_at) VALUES
            ('10000000000000000000000001', 7, 1, now(), now()),
            ('10000000000000000000000002', 7, 2, now(), now());
        "
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO pile_photos (id, pile_id, caption, removed_at) VALUES
            ('photo-3', '10000000000000000000000001', 'Before driving', NULL),
            ('photo-4', '10000000000000000000000001', 'After driving', NULL),
            ('photo-5', '10000000000000000000000002', 'Another project', NULL),
            ('photo-6', '10000000000000000000000001', 'Deleted', now());
        "
    )
    .insert()
    .await?;

    Ok(())
}

#[tokio::test(flavor = "multi_thread")]
async fn a_load_by_pile_id_returns_that_piles_rows_and_nothing_outside_the_users_groups() {
    let (app, _dir) = support::app_with("load_partial", stream_models).await;

    app.scope(async || -> laravel::Result<()> {
        install_stream_models().await?;
        set_groups(1, &["project:1"]).await?;
        seed().await?;

        let request = |pile: &str| json!({ "requests": [{ "table": "pile_photos", "key": "pile_id", "value": pile }] });
        let mine = load(&app, 1, &request("10000000000000000000000001")).await;
        mine.assert_status(200);
        mine.assert_header("content-type", "application/x-ndjson");
        let (mine, end) = stream_lines(&mine.text());
        let theirs = load(&app, 1, &request("10000000000000000000000002")).await;
        theirs.assert_status(200);
        let (theirs, _) = stream_lines(&theirs.text());
        let numeric = load(&app, 1, &json!({ "requests": [{ "table": "pile_photos", "key": "pile_id", "value": 5 }] })).await;
        numeric.assert_status(200);
        let pull = pull_json(&app, 1, 0).await;

        let mut photos = streamed_ids(&mine, "pile_photos");
        photos.sort();
        assert_eq!(photos, ["photo-3", "photo-4"]);
        let pulled = pull["changes"]["pile_photos"]["upserted"]
            .as_array()
            .unwrap()
            .iter()
            .find(|row| row["id"] == "photo-3")
            .unwrap();
        let streamed = &mine.iter().find(|line| line["row"]["id"] == "photo-3").unwrap()["row"];
        assert_eq!(streamed, pulled);
        assert_eq!(streamed["_groups"], json!(["company:7", "project:1"]));
        assert_eq!(theirs, Vec::<Value>::new());
        assert_eq!(stream_lines(&numeric.text()).0, Vec::<Value>::new());
        assert_eq!(end["cursor"], pull["cursor"]);
        assert_eq!(end["groups"], json!(["_user:1", "project:1", "public"]));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_load_refuses_an_instant_model_an_unknown_table_an_undeclared_key_or_a_partial_model_in_full()
 {
    let (app, _dir) = support::app_with("load_refused", stream_models).await;

    app.scope(async || -> laravel::Result<()> {
        install_stream_models().await?;
        set_groups(1, &["project:1"]).await?;

        let refused = [
            (json!({ "table": "piles" }), "piles loads in the bootstrap, not through a load."),
            (json!({ "table": "crews" }), "crews is not a synced table."),
            (
                json!({ "table": "pile_photos", "key": "caption", "value": "x" }),
                "pile_photos declares no index key caption.",
            ),
            (json!({ "table": "pile_photos" }), "pile_photos loads only by an index key: pile_id."),
        ];

        for (request, message) in refused {
            // A valid request before the refused one still refuses the whole body.
            let body = json!({ "requests": [{ "table": "pile_photos", "key": "pile_id", "value": "p" }, request] });
            let response = load(&app, 1, &body).await;
            response.assert_status(422);
            assert_eq!(response.json()["message"], message);
        }

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_load_refuses_a_malformed_body_with_422_and_another_schema_with_409() {
    let (app, _dir) = support::app_with("load_malformed", stream_models).await;

    app.scope(async || -> laravel::Result<()> {
        install_stream_models().await?;
        set_groups(1, &["project:1"]).await?;

        let malformed = [
            json!({}),
            json!([]),
            json!({ "requests": [] }),
            json!({ "requests": {} }),
            json!({ "requests": [{ "table": "pile_photos", "key": "pile_id", "value": "p" }], "extra": 1 }),
            json!({ "requests": [{ "table": "pile_photos", "key": "pile_id" }] }),
            json!({ "requests": [{ "table": "pile_photos", "key": "pile_id", "value": 1.5 }] }),
            json!({ "requests": [{ "table": "pile_photos", "key": "Pile_id", "value": "p" }] }),
            json!({ "requests": [{ "table": "pile_photos", "key": "pile_id", "value": "p", "more": 1 }] }),
            json!({ "requests": [{ "table": 7 }] }),
        ];

        for body in malformed {
            load(&app, 1, &body).await.assert_status(422);
        }
        app.post("/sync/load?schema=1")
            .header("accept", "application/json")
            .token("1")
            .body("not json")
            .await
            .assert_status(422);
        app.post("/sync/load")
            .header("accept", "application/json")
            .token("1")
            .json(json!({ "requests": [{ "table": "pile_photos", "key": "pile_id", "value": "p" }] }))
            .await
            .assert_status(422);
        app.post("/sync/load?schema=2")
            .header("accept", "application/json")
            .token("1")
            .json(json!({ "requests": [{ "table": "pile_photos", "key": "pile_id", "value": "p" }] }))
            .await
            .assert_status(409);

        Ok(())
    })
    .await
    .unwrap();
}

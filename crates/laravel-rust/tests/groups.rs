//! A user's group membership changes on committed data, as the PHP package's
//! tests/Feature/GroupMembershipTest.php runs them: `groups_changed`, the pull's `groups.left`,
//! the push's scope after a leave, the byte-order compare and the reserved prefix.

mod support;

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use laravel::db;
use laravel::model::update;
use laravel::testing::MakesHttpRequests as _;
use laravel_offline_sync::groups_changed;
use serde_json::{Value, json};
use support::{Groups, User, install_noted_piles, noted_pile, pull_json, set_groups};

async fn app(name: &str) -> (laravel::Application, support::tempfile_dir::Dir) {
    let (app, dir) = support::app_with(&format!("groups_{name}"), support::noted_piles).await;
    app.scope(install_noted_piles).await.unwrap();

    (app, dir)
}

/// The user's group rows, each `current` or `left`.
async fn member_groups(user: i64) -> laravel::Result<Value> {
    let id = user.to_string();
    let json = db::query!(
        "SELECT coalesce(json_object_agg(group_key, CASE WHEN left_version IS NULL THEN 'current' ELSE 'left' END), '{{}}')::text
        FROM sync_user_groups WHERE user_id = {id}"
    )
    .scalar::<String>()
    .await?
    .unwrap_or_default();

    Ok(serde_json::from_str(&json)?)
}

fn ids(pull: &Value, list: &str) -> Vec<Value> {
    pull["changes"]["piles"][list]
        .as_array()
        .map(|items| {
            items
                .iter()
                .map(|item| item.get("id").unwrap_or(item).clone())
                .collect()
        })
        .unwrap_or_default()
}

#[tokio::test(flavor = "multi_thread")]
async fn groups_changed_records_a_leave_and_the_next_pull_lists_it_as_left_with_none_of_its_changes()
 {
    let (app, _dir) = app("leave").await;

    app.scope(async || -> laravel::Result<()> {
        set_groups(1, &["project:1", "project:2"]).await?;
        let mut kept = noted_pile(1, "").await?;
        let mut moved = noted_pile(2, "").await?;
        let cursor = pull_json(&app, 1, 0).await["cursor"].as_i64().unwrap();

        set_groups(1, &["project:1"]).await?;
        groups_changed::<Groups>(&User { id: 1, token: None }).await?;

        let groups = member_groups(1).await?;
        assert_eq!(groups["project:1"], "current");
        assert_eq!(groups["project:2"], "left");

        update!(moved {
            notes: Some("after the leave".to_owned())
        })
        .await?;
        update!(kept {
            notes: Some("still mine".to_owned())
        })
        .await?;
        let pull = pull_json(&app, 1, cursor).await;

        assert_eq!(
            pull["groups"],
            json!({ "joined": [], "left": ["project:2"] })
        );
        assert_eq!(ids(&pull, "upserted"), [json!(kept.id)]);
        assert_eq!(ids(&pull, "deleted"), Vec::<Value>::new());

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_push_to_a_row_only_in_a_left_group_is_refused_out_of_scope_and_never_written() {
    let (app, _dir) = app("left_push").await;

    app.scope(async || -> laravel::Result<()> {
        set_groups(1, &["project:2"]).await?;
        let pile = noted_pile(2, "theirs now").await?;
        let base = pull_json(&app, 1, 0).await["changes"]["piles"]["upserted"][0]
            ["_field_versions"]["notes"]
            .clone();

        set_groups(1, &["project:1"]).await?;
        groups_changed::<Groups>(&User { id: 1, token: None }).await?;

        let response = app
            .post("/sync/push?schema=1")
            .header("accept", "application/json")
            .token("1")
            .json(json!({ "cursor": 0, "device": "d", "commands": [], "changes": [
                { "table": "piles", "id": pile.id, "op": "update", "fields": { "notes": { "value": "mine", "base": base } } },
            ] }))
            .await;
        response.assert_status(200);

        assert_eq!(
            response.json()["changes"][0],
            json!({ "table": "piles", "id": pile.id, "outcome": "rejected", "reason": "out_of_scope" })
        );
        let id = &pile.id;
        let notes = db::query!("SELECT notes FROM piles WHERE id = {id}")
            .scalar::<String>()
            .await?;
        assert_eq!(notes.as_deref(), Some("theirs now"));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn groups_changed_waits_for_the_apps_commit_before_it_records_the_change() {
    let (app, _dir) = app("after_commit").await;

    app.scope(async || -> laravel::Result<()> {
        set_groups(1, &["project:1"]).await?;
        groups_changed::<Groups>(&User { id: 1, token: None }).await?;

        db::transaction(async |_| {
            set_groups(1, &["project:2"]).await?;
            groups_changed::<Groups>(&User { id: 1, token: None }).await?;

            assert_eq!(member_groups(1).await?["project:1"], "current");
            assert_eq!(member_groups(1).await?.get("project:2"), None);

            Ok(())
        })
        .await?;

        let groups = member_groups(1).await?;
        assert_eq!(groups["project:1"], "left");
        assert_eq!(groups["project:2"], "current");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pull_whose_groups_did_not_change_takes_no_lock_whatever_the_collation() {
    let (app, _dir) = app("collation").await;
    let locks = Arc::new(AtomicUsize::new(0));

    app.scope(async || -> laravel::Result<()> {
        support::run(
            "CREATE COLLATION IF NOT EXISTS sync_test_icu (provider = icu, locale = 'en-US');
            ALTER TABLE sync_user_groups ALTER COLUMN group_key TYPE text COLLATE sync_test_icu;"
                .to_owned(),
        )
        .await?;
        set_groups(1, &["Project:1", "company:1"]).await?;
        pull_json(&app, 1, 0).await;

        let counter = Arc::clone(&locks);
        db::listen(move |query| {
            if query.sql.contains("pg_advisory_xact_lock") {
                counter.fetch_add(1, Ordering::SeqCst);
            }
        });
        pull_json(&app, 1, 0).await;

        Ok(())
    })
    .await
    .unwrap();

    assert_eq!(locks.load(Ordering::SeqCst), 0);
}

#[tokio::test(flavor = "multi_thread")]
async fn a_resolver_group_key_that_starts_with_the_servers_prefix_fails_the_pull() {
    let (app, _dir) = app("reserved").await;

    app.scope(async || -> laravel::Result<()> {
        set_groups(1, &["_user:99"]).await?;
        let response = app
            .get("/sync/pull?cursor=0&schema=1")
            .header("accept", "application/json")
            .token("1")
            .await;

        response.assert_status(500);
        let error = groups_changed::<Groups>(&User { id: 1, token: None })
            .await
            .unwrap_err();
        assert!(error.to_string().contains("is the server's"), "{error}");
        assert_eq!(member_groups(1).await?, json!({}));

        Ok(())
    })
    .await
    .unwrap();
}

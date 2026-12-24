//! `GET /sync/pull` on committed data. The sync triggers fire at commit, and `#[laravel::test]`
//! never commits, so these run in plain tokio tests and send their pulls through the app's HTTP
//! stack: routing, the auth middleware, and the handler, with no socket.

mod support;

use laravel::db;
use laravel::model::{create, update};
use laravel::testing::MakesHttpRequests as _;
use laravel_offline_sync::{SyncedTable, trigger_sql};
use serde_json::Value;
use support::{Pile, PilePhoto, create_tables, run, set_groups};

async fn install() -> laravel::Result<()> {
    create_tables().await?;
    run(trigger_sql(&SyncedTable::of::<Pile>())).await?;
    run(trigger_sql(&SyncedTable::of::<PilePhoto>())).await
}

async fn pull(app: &laravel::Application, user: i64, cursor: i64) -> Value {
    let response = app
        .get(format!("/sync/pull?cursor={cursor}&schema=1"))
        .header("accept", "application/json")
        .token(user.to_string())
        .await;
    response.assert_status(200);

    response.json()
}

fn ids(pull: &Value, list: &str) -> Vec<String> {
    pull["changes"]["piles"][list]
        .as_array()
        .map(|items| {
            items
                .iter()
                .map(|item| item.get("id").unwrap_or(item).as_str().unwrap().to_owned())
                .collect()
        })
        .unwrap_or_default()
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pull_never_skips_a_held_write_that_commits_after_a_later_one() {
    let (app, _dir) = support::app("pull_two_writers").await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        set_groups(1, &["company:7"]).await?;

        // The first writer writes its row and holds its transaction open. Its trigger runs at
        // commit, so it takes its version only then.
        let held_id = laravel::str::ulid().to_string();
        let mut held = db::begin().await?;
        db::query!(
            held,
            "INSERT INTO piles (id, company_id, project_id, created_at, updated_at) VALUES ({held_id}, 7, 12, now(), now())"
        )
        .insert()
        .await?;
        let later = create!(Pile {
            company_id: 7,
            project_id: 12
        })
        .await?;

        let between = pull(&app, 1, 0).await;
        held.commit().await?;
        let after = pull(&app, 1, between["cursor"].as_i64().unwrap()).await;

        assert_eq!(ids(&between, "upserted"), [later.id.to_string()]);
        assert_eq!(ids(&after, "upserted"), [held_id]);
        assert!(after["cursor"].as_i64() > between["cursor"].as_i64());

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pull_lists_nothing_outside_the_users_groups_and_deletes_what_leaves_them() {
    let (app, _dir) = support::app("pull_out_of_group").await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        set_groups(1, &["company:7"]).await?;

        let theirs = create!(Pile {
            company_id: 8,
            project_id: 20,
            notes: "Theirs"
        })
        .await?;
        let mut mine = create!(Pile {
            company_id: 7,
            project_id: 12,
            notes: "Mine"
        })
        .await?;

        let first = pull(&app, 1, 0).await;
        let row = &first["changes"]["piles"]["upserted"][0];
        assert_eq!(ids(&first, "upserted"), [mine.id.to_string()]);
        assert_eq!(ids(&first, "deleted"), Vec::<String>::new());
        assert_eq!(row["notes"], "Mine");
        assert_eq!(
            row["_groups"],
            serde_json::json!(["company:7", "project:12"])
        );
        assert!(!first.to_string().contains(&theirs.id.to_string()));

        // A move to another company logs the old groups then the new ones. The user saw the
        // old ones, so the pull lists the record, and deletes it because its newest groups are
        // not the user's.
        let cursor = first["cursor"].as_i64().unwrap();
        update!(mine { company_id: 8 }).await?;
        let moved = pull(&app, 1, cursor).await;

        assert_eq!(ids(&moved, "upserted"), Vec::<String>::new());
        assert_eq!(ids(&moved, "deleted"), [mine.id.to_string()]);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pull_fails_closed_while_a_synced_table_has_no_current_trigger() {
    let (app, _dir) = support::app("pull_fail_closed").await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        set_groups(1, &["company:7"]).await?;
        run("DROP TRIGGER pile_photos_sync ON pile_photos".to_owned()).await?;

        let response = app
            .get("/sync/pull?cursor=0&schema=1")
            .header("accept", "application/json")
            .token("1")
            .await;

        response.assert_status(500);
        assert_eq!(
            response.json(),
            serde_json::json!({ "message": "Sync is misconfigured on the server." })
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pull_pipe_from_the_container_hides_a_row_as_deleted() {
    let (app, _dir) = support::app("pull_pipe").await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        set_groups(1, &["company:7"]).await?;
        set_groups(2, &["company:7"]).await?;

        let hidden = create!(Pile {
            company_id: 7,
            project_id: 12,
            notes: "Hidden"
        })
        .await?;
        let shown = create!(Pile {
            company_id: 7,
            project_id: 12
        })
        .await?;

        let one = pull(&app, 1, 0).await;
        let two = pull(&app, 2, 0).await;

        assert_eq!(
            ids(&one, "upserted"),
            [hidden.id.to_string(), shown.id.to_string()]
        );
        assert_eq!(ids(&two, "upserted"), [shown.id.to_string()]);
        assert_eq!(ids(&two, "deleted"), [hidden.id.to_string()]);

        Ok(())
    })
    .await
    .unwrap();
}

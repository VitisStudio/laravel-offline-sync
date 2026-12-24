//! `sync:prune` and the reset it causes, on committed data, as the PHP package's
//! tests/Feature/PruneCommandTest.php runs them.

mod support;

use laravel::db;
use laravel::model::create;
use laravel::testing::MakesConsoleRequests as _;
use support::{Pile, create_tables, pull_json, run, set_groups};

async fn install() -> laravel::Result<()> {
    create_tables().await?;
    run(laravel_offline_sync::trigger_sql(
        &laravel_offline_sync::SyncedTable::of::<Pile>(),
    ))
    .await
}

fn piles(models: &mut laravel_offline_sync::SyncModels) {
    models.add::<Pile>();
}

/// Writes a pile in company 7 whose log row is `days` old, and returns that row's version.
async fn change_aged(days: f64) -> laravel::Result<i64> {
    let pile = create!(Pile {
        company_id: 7,
        project_id: 1
    })
    .await?;
    let id = pile.id.to_string();
    let version = db::query!("SELECT version FROM sync_changes WHERE record_id = {id}")
        .scalar::<i64>()
        .await?
        .expect("the trigger logged the pile");
    db::query!(
        "UPDATE sync_changes SET created_at = now() - make_interval(secs => {days}::float8 * 86400) WHERE version = {version}"
    )
    .update()
    .await?;

    Ok(version)
}

async fn versions(table: &str, column: &str) -> laravel::Result<Vec<i64>> {
    db::default_connection()?
        .query(db::AssertSqlSafe(format!(
            "SELECT {column} FROM {table} ORDER BY {column}"
        )))
        .select_as::<i64>()
        .await
}

#[tokio::test(flavor = "multi_thread")]
async fn a_30_day_prune_resets_a_31_day_old_cursor_and_serves_a_29_day_old_one() {
    let (app, _dir) = support::app_with("prune_reset", piles).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        set_groups(1, &["company:7"]).await?;
        pull_json(&app, 1, 0).await;
        change_aged(32.0).await?;
        let cursor31 = change_aged(31.0).await?;
        let pruned = change_aged(30.5).await?;
        let cursor29 = change_aged(29.0).await?;
        let recent = change_aged(0.0).await?;

        app.command("sync:prune")
            .await
            .assert_successful()
            .assert_error_output_contains(&format!("through version {pruned}"));

        assert_eq!(
            versions("sync_changes", "version").await?,
            [cursor29, recent]
        );
        assert_eq!(versions("sync_prunes", "pruned_through").await?, [pruned]);
        let reset = pull_json(&app, 1, cursor31).await;
        assert_eq!(reset["reset"], true);
        assert_eq!(reset["changes"], serde_json::json!({}));
        let kept = pull_json(&app, 1, cursor29).await;
        assert_eq!(kept["reset"], false);
        assert_eq!(
            kept["changes"]["piles"]["upserted"]
                .as_array()
                .unwrap()
                .len(),
            1
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pull_from_cursor_0_on_a_fresh_server_whose_first_version_went_to_a_group_join_is_no_reset()
 {
    let (app, _dir) = support::app_with("prune_fresh", piles).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        set_groups(1, &["company:7"]).await?;
        pull_json(&app, 1, 0).await;
        let pile = create!(Pile {
            company_id: 7,
            project_id: 1
        })
        .await?;

        let pull = pull_json(&app, 1, 0).await;

        assert_eq!(pull["reset"], false);
        assert_eq!(
            pull["changes"]["piles"]["upserted"][0]["id"],
            pile.id.to_string()
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_prune_deletes_a_younger_row_below_the_newest_old_version() {
    let (app, _dir) = support::app_with("prune_younger", piles).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        let younger = change_aged(1.0).await?;
        let old = change_aged(40.0).await?;

        app.command("sync:prune").await.assert_successful();

        assert!(younger < old);
        assert_eq!(
            versions("sync_changes", "version").await?,
            Vec::<i64>::new()
        );
        assert_eq!(versions("sync_prunes", "pruned_through").await?, [old]);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_prune_changes_nothing_when_no_row_is_older_than_the_retention_and_again_when_run_twice()
{
    let (app, _dir) = support::app_with("prune_nothing", piles).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        change_aged(10.0).await?;

        app.command("sync:prune")
            .await
            .assert_successful()
            .assert_error_output_contains("No sync_changes row is older than 30 days.");
        assert_eq!(versions("sync_changes", "version").await?.len(), 1);
        assert_eq!(versions("sync_prunes", "pruned_through").await?.len(), 0);

        change_aged(31.0).await?;
        app.command("sync:prune").await.assert_successful();
        app.command("sync:prune").await.assert_successful();

        assert_eq!(versions("sync_prunes", "pruned_through").await?.len(), 1);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_prune_deletes_the_groups_a_user_left_at_or_below_the_watermark() {
    let (app, _dir) = support::app_with("prune_groups", piles).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        run(
            "INSERT INTO sync_user_groups (user_id, group_key, joined_version, left_version) VALUES
                ('1', 'project:1', 1, 2), ('1', 'project:2', 1, 99), ('1', 'company:7', 1, NULL);
            SELECT setval('sync_version_seq', 2);"
                .to_owned(),
        )
        .await?;
        change_aged(31.0).await?;

        app.command("sync:prune").await.assert_successful();

        let groups = db::query!("SELECT group_key FROM sync_user_groups ORDER BY group_key")
            .select_as::<String>()
            .await?;
        assert_eq!(groups, ["company:7", "project:2"]);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_prune_refuses_a_retention_below_one_day() {
    let (app, _dir) = support::app_with_envs(
        "prune_zero",
        piles,
        |_| {},
        &[("OFFLINE_SYNC_RETENTION_DAYS", "0")],
    )
    .await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        change_aged(31.0).await?;

        app.command("sync:prune").await.assert_failed();

        assert_eq!(versions("sync_changes", "version").await?.len(), 1);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn sync_prune_runs_every_day() {
    let (app, _dir) = support::app_with("prune_schedule", piles).await;

    app.command("schedule:list")
        .await
        .assert_successful()
        .assert_output_contains("sync:prune  0 0 * * *");
}

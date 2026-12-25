//! Groups that follow a parent row, as the PHP package's tests/Feature/ParentGroupsTest.php runs
//! them: a check's groups are read from its pile, and a moved pile takes its checks with it.

mod support;

use std::time::Instant;

use laravel::db;
use laravel_offline_sync::{SyncModels, SyncedTable, TriggerState, trigger_sql, trigger_state};
use serde_json::{Value, json};
use support::{Pile, PileCheck, run};

const PILE: &str = "01jfz8t3m6q2w9d4h7k1n5r8va";
const OTHER_PILE: &str = "01jfz8t3m6q2w9d4h7k1n5r8vb";

fn models(models: &mut SyncModels) {
    models.add::<Pile>().add::<PileCheck>();
}

async fn install() -> laravel::Result<()> {
    support::create_tables().await?;
    run(
        "CREATE TABLE pile_checks (id text PRIMARY KEY, pile_id text NOT NULL, result text)"
            .to_owned(),
    )
    .await?;
    run(trigger_sql(&SyncedTable::of::<Pile>())).await?;
    run(trigger_sql(&SyncedTable::of::<PileCheck>())).await?;
    run(format!(
        "INSERT INTO piles (id, company_id, project_id, created_at, updated_at) VALUES
            ('{PILE}', 7, 12, now(), now()), ('{OTHER_PILE}', 7, 12, now(), now())"
    ))
    .await
}

/// Each logged change of a check as `[op, id, groups]`, in version order.
async fn check_changes() -> laravel::Result<Vec<Value>> {
    Ok(support::changes()
        .await?
        .into_iter()
        .filter(|change| change[1] == "pile_checks")
        .map(|change| json!([change[3], change[2], change[4]]))
        .collect())
}

async fn stored_groups(id: &str) -> laravel::Result<Value> {
    let groups = db::query!(
        "SELECT array_to_json(groups)::text FROM sync_record_groups WHERE table_name = 'pile_checks' AND record_id = {id}"
    )
    .scalar::<String>()
    .await?
    .unwrap_or_default();

    Ok(serde_json::from_str(&groups)?)
}

#[tokio::test(flavor = "multi_thread")]
async fn the_child_gets_a_current_trigger_and_its_parent_a_follow_trigger() {
    let (app, _dir) = support::app_with("parent_installs", models).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;

        let follows = db::query!(
            "SELECT count(*) FROM pg_trigger WHERE tgrelid = 'piles'::regclass AND tgname = 'pile_checks_sync_follow_pile_id'"
        )
        .scalar::<i64>()
        .await?;

        assert_eq!(
            trigger_state(&SyncedTable::of::<PileCheck>()).await?,
            TriggerState::Current
        );
        assert_eq!(follows, Some(1));

        // A follow trigger that is gone leaves the child's trigger stale.
        run("DROP TRIGGER pile_checks_sync_follow_pile_id ON piles".to_owned()).await?;
        assert_eq!(
            trigger_state(&SyncedTable::of::<PileCheck>()).await?,
            TriggerState::Stale
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_cascaded_delete_logs_the_children_under_their_stored_groups_and_the_parent_delete_commits()
 {
    let (app, _dir) = support::app_with("parent_cascade", models).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        run("ALTER TABLE pile_checks ADD FOREIGN KEY (pile_id) REFERENCES piles (id) ON DELETE CASCADE".to_owned()).await?;
        run(format!("INSERT INTO pile_checks (id, pile_id, result) VALUES ('c1', '{PILE}', 'pass')")).await?;

        run(format!("DELETE FROM piles WHERE id = '{PILE}'")).await?;

        let rows = db::query!("SELECT count(*) FROM pile_checks")
            .scalar::<i64>()
            .await?;

        assert_eq!(
            check_changes().await?,
            [
                json!(["create", "c1", ["company:7", "project:12"]]),
                json!(["delete", "c1", ["company:7", "project:12"]]),
            ]
        );
        assert_eq!(rows, Some(0));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_moved_parent_moves_its_children_and_a_parent_write_that_moves_nothing_logs_none() {
    let (app, _dir) = support::app_with("parent_moves", models).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        run(format!(
            "INSERT INTO pile_checks (id, pile_id, result) VALUES ('c1', '{PILE}', 'pass'), ('c2', '{PILE}', NULL), ('c3', '{OTHER_PILE}', NULL)"
        ))
        .await?;

        run(format!("UPDATE piles SET notes = 'Refusal at 28 ft' WHERE id = '{PILE}'")).await?;
        let before = check_changes().await?.len();
        run(format!("UPDATE piles SET project_id = 13 WHERE id = '{PILE}'")).await?;
        let mut moved: Vec<Value> = check_changes().await?.split_off(before);
        moved.sort_by_key(Value::to_string);

        assert_eq!(before, 3);
        assert_eq!(
            moved,
            [
                json!(["update", "c1", ["company:7", "project:12"]]),
                json!(["update", "c1", ["company:7", "project:13"]]),
                json!(["update", "c2", ["company:7", "project:12"]]),
                json!(["update", "c2", ["company:7", "project:13"]]),
            ]
        );
        assert_eq!(stored_groups("c1").await?, json!(["company:7", "project:13"]));
        assert_eq!(stored_groups("c3").await?, json!(["company:7", "project:12"]));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_child_leaves_its_old_groups_once_whichever_row_one_transaction_writes_first() {
    let (app, _dir) = support::app_with("parent_order", models).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        let child = "UPDATE pile_checks SET result = 'fail' WHERE id = 'c1';";
        let parent = format!("UPDATE piles SET project_id = project_id + 1 WHERE id = '{PILE}';");

        for (n, writes) in [format!("{child}{parent}"), format!("{parent}{child}")].iter().enumerate() {
            run(format!(
                "DELETE FROM pile_checks; INSERT INTO pile_checks (id, pile_id, result) VALUES ('c1', '{PILE}', 'pass')"
            ))
            .await?;
            let before = check_changes().await?.len();
            run(format!("BEGIN; {writes} COMMIT;")).await?;
            let changes = check_changes().await?.split_off(before);
            let (old, new) = (12 + n as i64, 13 + n as i64);
            let left: Vec<&Value> = changes
                .iter()
                .filter(|change| change[2] == json!(["company:7", format!("project:{old}")]))
                .collect();
            let result_version = db::query!(
                "SELECT (SELECT version FROM sync_field_versions WHERE table_name = 'pile_checks' AND record_id = 'c1' AND field = 'result') = (SELECT max(version) FROM sync_changes WHERE table_name = 'pile_checks')"
            )
            .scalar::<bool>()
            .await?;

            assert_eq!(left, [&json!(["update", "c1", ["company:7", format!("project:{old}")]])], "{writes}");
            assert_eq!(changes.last(), Some(&json!(["update", "c1", ["company:7", format!("project:{new}")]])));
            assert_eq!(result_version, Some(true));
            assert_eq!(stored_groups("c1").await?, json!(["company:7", format!("project:{new}")]));
        }

        Ok(())
    })
    .await
    .unwrap();
}

/// The plan's target is 200 ms at p95. The gate leaves shared CI runners room, as the PHP
/// package's test does.
#[tokio::test(flavor = "multi_thread")]
async fn a_parent_move_with_500_children_logs_within_500_ms_at_p95() {
    let (app, _dir) = support::app_with("parent_probe", models).await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;
        run(format!(
            "INSERT INTO pile_checks (id, pile_id, result) SELECT 'c' || n, '{PILE}', 'check ' || n FROM generate_series(1, 500) AS n"
        ))
        .await?;
        let mut times = Vec::new();

        for project in 13..63 {
            let started = Instant::now();
            run(format!("UPDATE piles SET project_id = {project} WHERE id = '{PILE}'")).await?;
            times.push(started.elapsed().as_secs_f64() * 1000.0);
        }

        times.sort_by(f64::total_cmp);
        let p95 = times[(0.95 * times.len() as f64).ceil() as usize - 1];
        println!(
            "parent move with 500 children: p50 {:.1} ms, p95 {p95:.1} ms, max {:.1} ms",
            times[24], times[49]
        );
        let updates = db::query!(
            "SELECT count(*) FROM sync_changes WHERE table_name = 'pile_checks' AND op = 'update'"
        )
        .scalar::<i64>()
        .await?;

        assert_eq!(updates, Some(50 * 500 * 2));
        assert!(p95 < 500.0, "p95 {p95:.1} ms");

        Ok(())
    })
    .await
    .unwrap();
}

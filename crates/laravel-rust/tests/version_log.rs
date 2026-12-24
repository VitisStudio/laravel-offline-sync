//! The version log on committed data: the PHP package's tests/Feature/VersionLogTest.php, held
//! to the trigger that the Rust generator compiles.

mod support;

use laravel::db;
use laravel::model::{create, update};
use laravel_offline_sync::{
    SoftDeletes as _, SyncedTable, TriggerState, trigger_sql, trigger_state,
};
use serde_json::json;
use support::{Pile, PilePhoto, changes, create_tables, run};

async fn install() -> laravel::Result<()> {
    create_tables().await?;
    run(trigger_sql(&SyncedTable::of::<Pile>())).await?;
    run(trigger_sql(&SyncedTable::of::<PilePhoto>())).await
}

#[tokio::test(flavor = "multi_thread")]
async fn a_model_write_adds_one_change_with_its_groups_and_a_higher_version() {
    let (app, _dir) = support::app("model_write").await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;

        let mut pile = create!(Pile {
            company_id: 7,
            project_id: 12,
            status: "planned"
        })
        .await?;
        update!(pile {
            notes: "Refusal at 30 ft"
        })
        .await?;

        let id = pile.id.to_string();
        assert_eq!(
            changes().await?,
            [
                json!([1, "piles", id, "create", ["company:7", "project:12"]]),
                json!([2, "piles", id, "update", ["company:7", "project:12"]]),
            ]
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_raw_bulk_update_adds_one_change_per_row() {
    let (app, _dir) = support::app("bulk_update").await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;

        for project_id in [12, 13, 14] {
            create!(Pile {
                company_id: 7,
                project_id
            })
            .await?;
        }
        let updated = db::query!("UPDATE piles SET status = 'driven' WHERE company_id = 7")
            .update()
            .await?;

        let bulk: Vec<_> = changes().await?.split_off(3);
        assert_eq!(updated, 3);
        assert_eq!(bulk.len(), 3, "{bulk:?}");
        assert!(bulk.iter().all(|change| change[3] == "update"), "{bulk:?}");

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_move_to_another_group_logs_the_old_groups_then_the_new_ones() {
    let (app, _dir) = support::app("group_move").await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;

        let mut pile = create!(Pile {
            company_id: 7,
            project_id: 12
        })
        .await?;
        update!(pile { project_id: 13 }).await?;

        let id = pile.id.to_string();
        assert_eq!(
            changes().await?.split_off(1),
            [
                json!([2, "piles", id, "update", ["company:7", "project:12"]]),
                json!([3, "piles", id, "update", ["company:7", "project:13"]]),
            ]
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_soft_delete_logs_the_delete_and_a_restore_an_update() {
    let (app, _dir) = support::app("soft_delete").await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;

        let mut pile = create!(Pile {
            company_id: 7,
            project_id: 12
        })
        .await?;
        pile.soft_delete().await?;
        assert!(pile.trashed());
        pile.restore().await?;
        assert!(!pile.trashed());

        let ops: Vec<_> = changes()
            .await?
            .into_iter()
            .map(|change| change[3].clone())
            .collect();
        assert_eq!(ops, ["create", "delete", "update"]);

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn the_literal_and_sql_groups_reach_the_log() {
    let (app, _dir) = support::app("group_forms").await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;

        let pile = create!(Pile {
            company_id: 7,
            project_id: 12
        })
        .await?;
        let pile_id = pile.id.to_string();
        create!(PilePhoto {
            id: "photo-1",
            pile_id: &pile_id
        })
        .await?;

        assert_eq!(
            changes().await?[1][4],
            json!(["public", "project:12", format!("o'brien:{pile_id}")])
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_rolled_back_write_logs_nothing_and_takes_no_version() {
    let (app, _dir) = support::app("rollback").await;

    app.scope(async || -> laravel::Result<()> {
        install().await?;

        let failed = db::transaction(async |_| -> laravel::Result<()> {
            create!(Pile {
                company_id: 7,
                project_id: 12
            })
            .await?;
            Err(laravel::Error::msg("undo"))
        })
        .await;
        let pile = create!(Pile {
            company_id: 7,
            project_id: 13
        })
        .await?;

        assert!(failed.is_err());
        assert_eq!(
            changes().await?,
            [json!([
                1,
                "piles",
                pile.id.to_string(),
                "create",
                ["company:7", "project:13"]
            ])]
        );

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn the_trigger_state_tells_a_missing_a_stale_and_a_current_trigger_apart() {
    let (app, _dir) = support::app("trigger_state").await;

    app.scope(async || -> laravel::Result<()> {
        create_tables().await?;
        let piles = SyncedTable::of::<Pile>();
        assert_eq!(trigger_state(&piles).await?, TriggerState::Missing);

        let mut fewer = piles.clone();
        fewer.fields.pop();
        run(trigger_sql(&fewer)).await?;
        assert_eq!(trigger_state(&piles).await?, TriggerState::Stale);

        run(trigger_sql(&piles)).await?;
        assert_eq!(trigger_state(&piles).await?, TriggerState::Current);

        Ok(())
    })
    .await
    .unwrap();
}

//! `sync:nudge` on committed data, as the PHP package's tests/Feature/NudgeTest.php runs it: who a
//! commit nudges, the channel authorization, raw SQL, a rollback, a group change, catch-up after a
//! lost session, and the nudge probe of plan L7.

mod support;

use std::time::{Duration, Instant};

use laravel::db;
use laravel::testing::MakesHttpRequests as _;
use laravel::{broadcast, event};
use laravel_offline_sync::nudge::APPLICATION;
use laravel_offline_sync::{Nudger, SyncChanged, groups_changed};
use serde_json::json;
use support::{Groups, User, install_noted_piles, noted_pile, set_groups};

const WAIT: Duration = Duration::from_secs(1);

async fn app(name: &str) -> (laravel::Application, support::tempfile_dir::Dir) {
    let (app, dir) = support::app_with_envs(
        &format!("nudge_{name}"),
        support::noted_piles,
        |_| {},
        &[
            ("BROADCAST_CONNECTION", "reverb"),
            ("REVERB_APP_ID", "app"),
            ("REVERB_APP_KEY", "key"),
            ("REVERB_APP_SECRET", "secret"),
            ("REVERB_HOST", "127.0.0.1"),
            ("REVERB_PORT", "1"),
            ("REVERB_SCHEME", "http"),
        ],
    )
    .await;
    app.scope(install_noted_piles).await.unwrap();

    (app, dir)
}

/// A user with these groups, recorded in `sync_user_groups` as a pull would record them.
async fn member(id: i64, groups: &[&str]) -> laravel::Result<()> {
    set_groups(id, groups).await?;
    groups_changed::<Groups>(&User { id, token: None }).await
}

/// A nudger that has started listening, after the setup's own commits.
async fn listening() -> laravel::Result<Nudger> {
    let mut nudger = Nudger::new();
    assert_eq!(nudger.turn(Duration::ZERO).await?, 0);

    Ok(nudger)
}

async fn newest_version() -> laravel::Result<i64> {
    Ok(db::query!("SELECT max(version) FROM sync_changes")
        .scalar::<i64>()
        .await?
        .unwrap_or(0))
}

async fn raw_update(id: &str, notes: &str) -> laravel::Result<()> {
    db::query!("UPDATE piles SET notes = {notes} WHERE id = {id}")
        .update()
        .await?;

    Ok(())
}

#[tokio::test(flavor = "multi_thread")]
async fn one_commit_fires_one_sync_changed_for_the_two_users_of_its_group_and_no_one_else() {
    let (app, _dir) = app("event").await;

    app.scope(async || -> laravel::Result<()> {
        let events = event::fake();
        member(1, &["project:12"]).await?;
        member(2, &["project:12"]).await?;
        member(3, &["project:9"]).await?;
        let mut nudger = listening().await?;

        noted_pile(12, "").await?;

        assert_eq!(nudger.turn(WAIT).await?, 2);
        let cursor = newest_version().await?;
        events.assert_dispatched_times::<SyncChanged>(1);
        events.assert_dispatched_where::<SyncChanged>(|event| {
            event.user_ids == ["1", "2"] && event.cursor == cursor && event.groups == ["project:12"]
        });

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn the_commit_broadcasts_to_the_private_channels_of_those_two_users_only_with_no_row_data() {
    let (app, _dir) = app("broadcast").await;

    app.scope(async || -> laravel::Result<()> {
        let broadcasts = broadcast::fake();
        member(1, &["project:12"]).await?;
        member(2, &["project:12"]).await?;
        member(3, &["project:9"]).await?;
        let mut nudger = listening().await?;

        noted_pile(12, "the row data that must stay off the wire").await?;
        nudger.turn(WAIT).await?;

        let sent = broadcasts.broadcasted::<SyncChanged>();
        assert_eq!(sent.len(), 1, "{sent:?}");
        assert_eq!(
            sent[0].channels,
            ["private-offline-sync.user.1", "private-offline-sync.user.2"]
        );
        assert_eq!(sent[0].name, "SyncChanged");
        assert!(
            !sent[0].queued,
            "SyncChanged publishes at once, as ShouldBroadcastNow"
        );
        assert_eq!(
            sent[0].payload,
            json!({ "cursor": newest_version().await?, "groups": ["project:12"] })
        );
        assert!(!sent[0].payload.to_string().contains("row data"));

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_user_may_subscribe_to_their_own_channel_and_to_no_other_users() {
    let (app, _dir) = app("channels").await;

    let auth = async |user: &str, channel: &str| {
        app.post("/broadcasting/auth")
            .header("accept", "application/json")
            .token(user)
            .json(json!({ "socket_id": "1234.5678", "channel_name": channel }))
            .await
    };

    auth("1", "private-offline-sync.user.2")
        .await
        .assert_status(403);
    let own = auth("1", "private-offline-sync.user.1").await;
    own.assert_status(200);
    assert!(
        own.json()["auth"]
            .as_str()
            .is_some_and(|auth| auth.starts_with("key:"))
    );

    let guest = app
        .post("/broadcasting/auth")
        .header("accept", "application/json")
        .json(json!({ "socket_id": "1234.5678", "channel_name": "private-offline-sync.user.1" }))
        .await;
    assert!(
        [401, 403].contains(&guest.status().as_u16()),
        "{}",
        guest.status()
    );
}

#[tokio::test(flavor = "multi_thread")]
async fn a_raw_sql_update_nudges() {
    let (app, _dir) = app("raw").await;

    app.scope(async || -> laravel::Result<()> {
        let events = event::fake();
        member(1, &["project:12"]).await?;
        let pile = noted_pile(12, "").await?;
        let mut nudger = listening().await?;

        raw_update(&pile.id, "typed by hand").await?;

        assert_eq!(nudger.turn(WAIT).await?, 1);
        let cursor = newest_version().await?;
        events.assert_dispatched_where::<SyncChanged>(|event| {
            event.user_ids == ["1"] && event.cursor == cursor
        });

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_rolled_back_write_nudges_no_one() {
    let (app, _dir) = app("rollback").await;

    app.scope(async || -> laravel::Result<()> {
        let events = event::fake();
        member(1, &["project:12"]).await?;
        let pile = noted_pile(12, "").await?;
        let mut nudger = listening().await?;

        let rolled_back = db::transaction(async |_| -> laravel::Result<()> {
            raw_update(&pile.id, "never").await?;
            Err(laravel::Error::msg("roll back"))
        })
        .await;
        assert!(rolled_back.is_err());

        assert_eq!(nudger.turn(Duration::from_millis(300)).await?, 0);
        events.assert_not_dispatched::<SyncChanged>();

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn a_user_whose_own_groups_change_is_nudged_with_the_groups_joined_and_left() {
    let (app, _dir) = app("groups").await;

    app.scope(async || -> laravel::Result<()> {
        let events = event::fake();
        member(1, &["project:9"]).await?;
        let mut nudger = listening().await?;

        member(1, &["project:12"]).await?;

        assert_eq!(nudger.turn(WAIT).await?, 1);
        events.assert_dispatched_where::<SyncChanged>(|event| {
            event.user_ids == ["1"] && event.groups == ["project:12", "project:9"]
        });

        Ok(())
    })
    .await
    .unwrap();
}

#[tokio::test(flavor = "multi_thread")]
async fn it_catches_up_on_the_changes_that_committed_while_its_session_was_down() {
    let (app, _dir) = app("catch_up").await;

    app.scope(async || -> laravel::Result<()> {
        let events = event::fake();
        member(1, &["project:12"]).await?;
        let pile = noted_pile(12, "").await?;
        let mut nudger = listening().await?;

        db::query!(
            "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE application_name = {APPLICATION} AND datname = current_database()"
        )
        .select()
        .await?;
        raw_update(&pile.id, "while it was down").await?;
        let missed = newest_version().await?;

        assert!(nudger.turn(WAIT).await.is_err(), "the lost session fails the turn");
        events.assert_not_dispatched::<SyncChanged>();

        assert_eq!(nudger.turn(WAIT).await?, 1);
        events.assert_dispatched_where::<SyncChanged>(|event| {
            event.user_ids == ["1"] && event.cursor == missed
        });

        Ok(())
    })
    .await
    .unwrap();
}

/// The nudge probe of plan L7: 20 commits in project:12, which 200 users hold, each timed from the
/// commit's return to the broadcast leaving the nudger. Fails above 500 ms at p95.
#[tokio::test(flavor = "multi_thread")]
async fn a_change_that_200_users_see_broadcasts_within_500_ms_of_its_commit_at_p95() {
    let (app, _dir) = app("probe").await;

    app.scope(async || -> laravel::Result<()> {
        let broadcasts = broadcast::fake();
        for id in 1..=200 {
            member(id, &["project:12"]).await?;
        }
        let pile = noted_pile(12, "").await?;
        let mut nudger = listening().await?;
        let mut timings = Vec::new();

        for run in 1..=20 {
            raw_update(&pile.id, &format!("run {run}")).await?;
            let committed = Instant::now();
            assert_eq!(nudger.turn(WAIT).await?, 200);
            timings.push(committed.elapsed().as_secs_f64() * 1000.0);
        }

        timings.sort_by(f64::total_cmp);
        let p95 = timings[(timings.len() * 95).div_ceil(100) - 1];
        println!(
            "20 commits seen by 200 users, commit to broadcast: p50 {:.1} ms, p95 {p95:.1} ms, max {:.1} ms",
            timings[9], timings[19]
        );

        let sent = broadcasts.broadcasted::<SyncChanged>();
        assert_eq!(sent.len(), 20);
        assert!(sent.iter().all(|sent| sent.channels.len() == 200));
        assert!(p95 < 500.0, "p95 {p95:.1} ms");

        Ok(())
    })
    .await
    .unwrap();
}

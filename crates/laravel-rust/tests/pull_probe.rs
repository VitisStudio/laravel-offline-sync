//! The pull probe of plan L3, as the PHP package's tests/Feature/PullProbeTest.php runs it:
//! 1,000,000 `sync_changes` rows across 500 groups, pulled from a cursor 100 changes back, and
//! from 100,000 back. The planner needs fresh statistics, so the rows commit and get ANALYZE.

mod support;

use std::sync::{Arc, Mutex};
use std::time::Instant;

use laravel::db;
use laravel::testing::MakesHttpRequests as _;
use laravel_offline_sync::{SyncedTable, trigger_sql};
use serde_json::Value;
use support::{Pile, PilePhoto, create_tables, run, set_groups};

/// 100,000 piles in 500 projects; change i rewrites pile i % 100,000, in that pile's project. The
/// seed writes the log itself, so the piles trigger is off while it inserts the piles. User 1 is
/// an office user in 50 of the 500 projects, and user 3 one in the 100 projects of the 100 newest
/// changes, 401 to 499 and 0. The first pull of each records their groups.
async fn seed(app: &laravel::Application) -> laravel::Result<()> {
    let seeded = Instant::now();
    create_tables().await?;
    run(trigger_sql(&SyncedTable::of::<Pile>())).await?;
    run(trigger_sql(&SyncedTable::of::<PilePhoto>())).await?;

    run("ALTER TABLE piles DISABLE TRIGGER piles_sync;
        INSERT INTO piles (id, company_id, project_id, status, created_at, updated_at)
            SELECT lpad(i::text, 26, '0'), 1, i % 500, 'driven', now(), now() FROM generate_series(0, 99999) AS i;
        ALTER TABLE piles ENABLE TRIGGER piles_sync;
        INSERT INTO sync_changes (table_name, record_id, op, groups)
            SELECT 'piles', lpad((i % 100000)::text, 26, '0'), 'update', ARRAY['project:' || (i % 500)] FROM generate_series(1, 1000000) AS i;
        INSERT INTO sync_field_versions (table_name, record_id, field, version)
            SELECT 'piles', record_id, 'status', max(version) FROM sync_changes GROUP BY record_id;
        ANALYZE sync_changes, sync_field_versions, piles;"
        .to_owned())
    .await?;

    for (user, projects) in [
        (1, (0..50).collect::<Vec<_>>()),
        (3, [0].into_iter().chain(401..500).collect()),
    ] {
        let groups: Vec<String> = projects
            .iter()
            .map(|project| format!("project:{project}"))
            .collect();
        let groups: Vec<&str> = groups.iter().map(String::as_str).collect();
        set_groups(user, &groups).await?;
        pull(app, user, 999_999_999).await;
    }

    println!("seeded in {:.1} s", seeded.elapsed().as_secs_f64());

    Ok(())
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

/// Pulls from `cursor` `runs` times after 10% as many warm-up runs. Returns the p50 and p95 in
/// milliseconds and the rows the last pull listed.
async fn probe(
    app: &laravel::Application,
    user: i64,
    cursor: i64,
    runs: usize,
) -> (f64, f64, usize) {
    let mut timings = Vec::with_capacity(runs);
    let mut listed = 0;

    for run in 0..runs + runs / 10 {
        let started = Instant::now();
        let pulled = pull(app, user, cursor).await;
        let elapsed = started.elapsed().as_secs_f64() * 1000.0;

        if run >= runs / 10 {
            timings.push(elapsed);
        }
        listed = pulled["changes"]["piles"]["upserted"]
            .as_array()
            .map_or(0, Vec::len);
    }

    timings.sort_by(f64::total_cmp);
    let at = |share: f64| timings[((timings.len() as f64 * share).ceil() as usize).max(1) - 1];

    (timings[timings.len() / 2], at(0.95), listed)
}

/// The scan nodes and timing of `EXPLAIN ANALYZE` for the one statement that a pull from
/// `cursor` runs, with the bindings in the order the statement captures them.
async fn explain(
    app: &laravel::Application,
    user: i64,
    cursor: i64,
) -> laravel::Result<Vec<String>> {
    let statement = Arc::new(Mutex::new(None::<String>));
    let seen = Arc::clone(&statement);
    db::listen(move |query| {
        let mut seen = seen.lock().unwrap();
        if seen.is_none() && query.sql.contains("WITH bounds AS") {
            *seen = Some(query.sql.to_string());
        }
    });
    pull(app, user, cursor).await;

    let sql = statement
        .lock()
        .unwrap()
        .take()
        .expect("the pull ran its read");
    let tables = r#"{"piles","pile_photos"}"#;
    // PREPARE lasts as long as its session, so the EXPLAIN runs on the same connection, in one
    // transaction.
    let plan = db::transaction(async |tx| {
        tx.query(db::AssertSqlSafe(format!("PREPARE pull_read AS {sql}")))
            .unprepared()
            .await?;
        let plan = tx.query(db::AssertSqlSafe(format!(
            "EXPLAIN (ANALYZE, COSTS OFF) EXECUTE pull_read({cursor}, {cursor}, '{user}', {cursor}, '{tables}', {cursor}, {cursor})"
        )))
        .select()
        .await?;
        tx.query("DEALLOCATE pull_read").unprepared().await?;

        Ok(plan)
    })
    .await?;

    let mut lines = Vec::new();
    for row in plan {
        let line: String = row.try_get("QUERY PLAN")?;
        if line.contains("Scan") || line.contains("Execution Time") {
            lines.push(line.trim().to_owned());
        }
    }

    Ok(lines)
}

#[tokio::test(flavor = "multi_thread")]
async fn a_pull_listing_100_rows_from_100_changes_back_takes_under_50_ms_at_p95_with_1_000_000_changes()
 {
    let (app, _dir) = support::app("pull_probe").await;

    app.scope(async || -> laravel::Result<()> {
        seed(&app).await?;

        // Change i is in project i % 500, so the 100 newest changes fall in user 3's projects.
        let (p50, p95, listed) = probe(&app, 3, 1_000_000 - 100, 200).await;
        println!(
            "pull listing {listed} rows from 100 changes back, 200 runs: p50 {p50:.2} ms, p95 {p95:.2} ms"
        );
        for (label, cursor) in [("100 changes back", 1_000_000 - 100), ("cursor 0", 0)] {
            println!(
                "plan of the pull statement, {label}:\n    {}",
                explain(&app, 3, cursor).await?.join("\n    ")
            );
        }
        assert_eq!(listed, 100);
        assert!(p95 < 50.0, "p95 {p95:.2} ms is over the 50 ms limit");

        let (p50, p95, listed) = probe(&app, 1, 1_000_000 - 100_000, 20).await;
        let plan = explain(&app, 1, 1_000_000 - 100_000).await?;
        println!(
            "pull listing {listed} rows from 100,000 changes back, 20 runs: p50 {p50:.2} ms, p95 {p95:.2} ms"
        );
        println!(
            "plan of the pull statement, 100,000 changes back:\n    {}",
            plan.join("\n    ")
        );
        assert_eq!(listed, 10_000);
        assert!(
            !plan
                .iter()
                .any(|line| line.contains("Seq Scan on sync_changes"))
        );
        assert!(p95 < 2000.0, "p95 {p95:.2} ms is over the 2 s limit");

        Ok(())
    })
    .await
    .unwrap();
}

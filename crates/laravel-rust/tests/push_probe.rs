//! The push probe of plan L4, as the PHP package's tests/Feature/PushProbeTest.php runs it: 20
//! pushes in a row, each updating two fields of the same 200 piles from the versions the previous
//! push returned, so every field is applied and every push writes.

mod support;

use std::collections::HashMap;
use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::Instant;

use laravel::db;
use laravel::model::{Column, model};
use laravel::testing::MakesHttpRequests as _;
use laravel::time::Timestamp;
use laravel_offline_sync::{
    FieldPolicy, PushPipe, PushRecord, PushVerdict, SYNC_TABLES_SQL, SyncField, SyncGroup, Synced,
    SyncedTable, trigger_sql,
};
use serde_json::{Value, json};
use support::{User, run, set_groups};

#[model(table = "piles")]
pub struct ProbePile {
    pub id: String,
    pub company_id: i64,
    pub project_id: i64,
    pub notes: Option<String>,
    pub hours: Option<i64>,
    pub deleted_at: Option<Timestamp>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

impl Synced for ProbePile {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(ProbePile::project_id, FieldPolicy::LastWriterWins),
        SyncField::new(ProbePile::notes, FieldPolicy::LastWriterWins),
        SyncField::new(ProbePile::hours, FieldPolicy::Reject),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[
        SyncGroup::column("company", ProbePile::company_id),
        SyncGroup::column("project", ProbePile::project_id),
    ];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(ProbePile::deleted_at);
}

#[laravel::container::singleton]
pub struct AllowPush;

impl PushPipe<ProbePile> for AllowPush {
    type User = User;

    async fn push(&self, _: &User, _: &mut PushRecord<ProbePile>) -> laravel::Result<PushVerdict> {
        Ok(PushVerdict::Pass)
    }
}

#[tokio::test(flavor = "multi_thread")]
async fn pushes_200_records_20_times_with_no_failure_under_1_s_at_p95_and_13_s_in_total() {
    let (app, _dir) = support::app_with("push_probe", |models| {
        models
            .add::<ProbePile>()
            .push_pipe::<ProbePile, AllowPush>();
    })
    .await;

    app.scope(async || -> laravel::Result<()> {
        db::default_connection()?
            .query(SYNC_TABLES_SQL)
            .unprepared()
            .await?;
        run("CREATE TABLE piles (id text PRIMARY KEY, company_id bigint NOT NULL, project_id bigint NOT NULL, notes text, hours bigint,
                deleted_at timestamp(0), created_at timestamp(0), updated_at timestamp(0));
            CREATE TABLE test_users (id bigint PRIMARY KEY, groups text NOT NULL);"
            .to_owned())
        .await?;
        run(trigger_sql(&SyncedTable::of::<ProbePile>())).await?;
        run("INSERT INTO piles (id, company_id, project_id, notes, hours, created_at, updated_at)
            SELECT lpad(i::text, 26, '0'), 1, i % 10, 'seeded', 1, now(), now() FROM generate_series(1, 200) AS i"
            .to_owned())
        .await?;
        set_groups(1, &["company:1"]).await?;

        let mut bases: HashMap<String, HashMap<String, i64>> = HashMap::new();
        for row in db::query!(
            "SELECT record_id, field, version FROM sync_field_versions WHERE field IN ('notes', 'hours')"
        )
        .select()
        .await?
        {
            bases
                .entry(row.try_get("record_id")?)
                .or_default()
                .insert(row.try_get("field")?, row.try_get("version")?);
        }
        let mut ids: Vec<String> = bases.keys().cloned().collect();
        ids.sort();

        let queries = Arc::new(AtomicU64::new(0));
        let counted = queries.clone();
        db::listen(move |_| {
            counted.fetch_add(1, Ordering::Relaxed);
        });

        let (mut timings, mut per_push, mut failed) = (Vec::new(), Vec::new(), 0);

        for run in 1..=20 {
            let changes: Vec<Value> = ids
                .iter()
                .map(|id| {
                    json!({ "table": "piles", "id": id, "op": "update", "fields": {
                        "notes": { "value": format!("run {run}"), "base": bases[id]["notes"] },
                        "hours": { "value": run + 1, "base": bases[id]["hours"] },
                    } })
                })
                .collect();
            let body = json!({ "cursor": 0, "device": "probe", "changes": changes, "commands": [] });

            let before = queries.load(Ordering::Relaxed);
            let started = Instant::now();
            let response = app.post("/sync/push?schema=1").token("1").json(&body).await;
            timings.push(started.elapsed().as_secs_f64() * 1000.0);
            per_push.push(queries.load(Ordering::Relaxed) - before);

            let push = response.json();
            let results = push["changes"].as_array().cloned().unwrap_or_default();
            let applied = results
                .iter()
                .filter(|change| {
                    change["fields"]["notes"]["outcome"] == "applied"
                        && change["fields"]["hours"]["outcome"] == "applied"
                })
                .count();
            failed += usize::from(response.status() != 200 || applied != 200);

            for change in &results {
                for field in ["notes", "hours"] {
                    if let Some(version) = change["fields"][field]["version"].as_i64() {
                        bases
                            .get_mut(change["id"].as_str().unwrap())
                            .unwrap()
                            .insert(field.to_owned(), version);
                    }
                }
            }
        }

        let mut sorted = timings.clone();
        sorted.sort_by(f64::total_cmp);
        let p95 = sorted[(0.95 * sorted.len() as f64).ceil() as usize - 1];
        let total: f64 = timings.iter().sum();
        let changes = db::query!("SELECT count(*) FROM sync_changes")
            .scalar::<i64>()
            .await?
            .unwrap_or(0);
        let mutations = db::query!("SELECT count(*) FROM sync_mutations")
            .scalar::<i64>()
            .await?
            .unwrap_or(0);

        println!(
            "20 pushes x 200 records: p50 {:.1} ms, p95 {p95:.1} ms, max {:.1} ms, total {total:.0} ms, {failed} failed, {} queries per push",
            sorted[9], sorted[19], per_push[0]
        );

        assert_eq!(failed, 0);
        assert!(p95 < 1000.0, "p95 {p95:.1} ms");
        // The test build is unoptimized, and each push makes 818 queries one after another, so the
        // total follows the runner's CPU. Over 100 runs on shared CI runners of 7 CPU models it was
        // 4.7 s to 10.5 s, 9.9 s at p95, and the slowest model ran 9.6 s to 10.5 s (issue #61).
        assert!(total < 13_000.0, "total {total:.0} ms");
        assert_eq!(changes, 200 * 21);
        assert_eq!(mutations, 200 * 2 * 20);

        Ok(())
    })
    .await
    .unwrap();
}

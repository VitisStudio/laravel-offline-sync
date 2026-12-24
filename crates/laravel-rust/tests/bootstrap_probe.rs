//! The bootstrap probe of plan L6, as the PHP package's tests/Feature/BootstrapProbeTest.php runs
//! it: one user's 5,000 piles out of 1,000,000, streamed by the test app's server over HTTP, so the
//! memory measured is the serving process's own. The rows commit and get ANALYZE, because the
//! planner needs fresh statistics.
//!
//! `cargo test` builds the examples, so the probe serves `target/<profile>/examples/test_app`.

mod support;

use std::io::{Read as _, Write as _};
use std::net::TcpStream;
use std::path::PathBuf;
use std::process::{Child, Command, Stdio};
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

use serde_json::Value;
use support::run;

/// The serving process's resident memory, sampled every few milliseconds until stopped.
struct Sampler {
    stop: Arc<AtomicBool>,
    thread: JoinHandle<Vec<f64>>,
}

impl Sampler {
    fn start(pid: u32) -> Self {
        let stop = Arc::new(AtomicBool::new(false));
        let stopping = Arc::clone(&stop);
        let thread = std::thread::spawn(move || {
            let mut megabytes = Vec::new();
            while !stopping.load(Ordering::SeqCst) {
                megabytes.push(rss(pid));
                std::thread::sleep(Duration::from_millis(2));
            }
            megabytes
        });

        Self { stop, thread }
    }

    fn stop(self) -> Vec<f64> {
        self.stop.store(true, Ordering::SeqCst);
        self.thread.join().unwrap()
    }
}

/// The resident memory of `pid` in MB.
fn rss(pid: u32) -> f64 {
    let out = Command::new("ps")
        .args(["-o", "rss=", "-p", &pid.to_string()])
        .output()
        .unwrap();
    let kilobytes: f64 = String::from_utf8_lossy(&out.stdout)
        .trim()
        .parse()
        .unwrap_or(0.0);

    kilobytes / 1024.0
}

/// Streams one bootstrap to its end over HTTP/1.0, so the body ends when the server closes it,
/// and returns the milliseconds it took, the row lines and the end line.
fn timed_bootstrap(port: u16, token: &str) -> (f64, usize, Value) {
    let started = Instant::now();
    let mut stream = TcpStream::connect(("127.0.0.1", port)).unwrap();
    write!(
        stream,
        "GET /sync/bootstrap?schema=1 HTTP/1.0\r\nHost: 127.0.0.1\r\nAuthorization: Bearer {token}\r\n\r\n"
    )
    .unwrap();
    let mut response = Vec::new();
    stream.read_to_end(&mut response).unwrap();
    let ms = started.elapsed().as_secs_f64() * 1000.0;

    let split = response
        .windows(4)
        .position(|window| window == b"\r\n\r\n")
        .expect("the response has headers");
    let head = String::from_utf8_lossy(&response[..split]);
    assert!(
        head.starts_with("HTTP/1.1 200") || head.starts_with("HTTP/1.0 200"),
        "{head}"
    );
    let body = std::str::from_utf8(&response[split + 4..]).unwrap();
    let lines: Vec<&str> = body.lines().collect();
    let end = serde_json::from_str(lines.last().unwrap()).unwrap();

    (ms, lines.len() - 1, end)
}

fn test_app() -> PathBuf {
    let target = std::env::var_os("CARGO_TARGET_DIR").map_or_else(
        || PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("target"),
        PathBuf::from,
    );
    let profile = if cfg!(debug_assertions) {
        "debug"
    } else {
        "release"
    };
    let path = target.join(profile).join("examples/test_app");
    assert!(
        path.exists(),
        "{} is missing. cargo test builds it.",
        path.display()
    );

    path
}

fn database_url(database: &str) -> String {
    let url = std::env::var("DATABASE_URL").expect("DATABASE_URL names the Postgres server");
    let (server, _) = url.rsplit_once('/').unwrap();

    format!("{server}/{database}")
}

struct Server(Child);

impl Drop for Server {
    fn drop(&mut self) {
        let _ = self.0.kill();
        let _ = self.0.wait();
    }
}

#[tokio::test(flavor = "multi_thread")]
async fn a_bootstrap_of_5_000_of_1_000_000_rows_takes_under_2_s_at_p95_with_the_server_under_128_mb()
 {
    let port: u16 = std::env::var("SYNC_PROBE_PORT").map_or(8774, |port| port.parse().unwrap());
    assert!(
        TcpStream::connect(("127.0.0.1", port)).is_err(),
        "Port {port} is taken. Set SYNC_PROBE_PORT to a free port."
    );

    // An empty database of the probe's own, which the test app's migrate fills.
    let (app, _dir) = support::app("bootstrap_probe").await;
    let url = database_url("offline_sync_bootstrap_probe");
    let migrated = Command::new(test_app())
        .args(["migrate", "--force"])
        .env("DATABASE_URL", &url)
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .status()
        .unwrap();
    assert!(migrated.success());

    let seeded = Instant::now();
    app.scope(async || -> laravel::Result<()> {
        // Pile i is in company i % 200 and project i % 1,000, so company:7 holds 5,000 piles. The
        // seed writes the log and the groups index itself, so the trigger is off while it inserts
        // the piles.
        run("ALTER TABLE piles DISABLE TRIGGER piles_sync;
            INSERT INTO piles (id, company_id, project_id, status, notes, hours, created_at, updated_at)
                SELECT lpad(i::text, 26, '0'), i % 200, i % 1000, 'driven', 'Refusal at 30 ft', 6, now(), now() FROM generate_series(1, 1000000) AS i;
            ALTER TABLE piles ENABLE TRIGGER piles_sync;
            INSERT INTO sync_changes (table_name, record_id, op, groups)
                SELECT 'piles', id, 'create', ARRAY['company:' || company_id, 'project:' || project_id] FROM piles ORDER BY id;
            INSERT INTO sync_field_versions (table_name, record_id, field, version)
                SELECT 'piles', record_id, f, version FROM sync_changes, unnest(ARRAY['company_id', 'project_id', 'status', 'notes', 'hours', 'approved']) AS f;
            INSERT INTO sync_record_groups (table_name, record_id, groups)
                SELECT 'piles', id, ARRAY['company:' || company_id, 'project:' || project_id] FROM piles;
            INSERT INTO test_users (key, groups, api_token) VALUES ('chief', '[\"company:7\"]', 'chief-token');
            ANALYZE piles, sync_changes, sync_field_versions, sync_record_groups;"
            .to_owned())
        .await
    })
    .await
    .unwrap();
    println!("seeded in {:.1} s", seeded.elapsed().as_secs_f64());

    let server = Server(
        Command::new(test_app())
            .env("DATABASE_URL", &url)
            .env("SERVER_PORT", port.to_string())
            .env("APP_URL", format!("http://127.0.0.1:{port}"))
            .env("APP_DEBUG", "false")
            .stdout(Stdio::null())
            .stderr(Stdio::null())
            .spawn()
            .unwrap(),
    );
    let pid = server.0.id();
    let deadline = Instant::now() + Duration::from_secs(15);
    while TcpStream::connect(("127.0.0.1", port)).is_err() {
        assert!(Instant::now() < deadline, "the test app did not start");
        std::thread::sleep(Duration::from_millis(100));
    }

    let warmup = timed_bootstrap(port, "chief-token");
    let idle = rss(pid);

    let sampler = Sampler::start(pid);
    let runs: Vec<_> = (0..20)
        .map(|_| timed_bootstrap(port, "chief-token"))
        .collect();
    let memory = sampler.stop();
    let peak = memory.iter().copied().fold(0.0, f64::max);

    // Ten times the rows, to show that memory stays flat as the stream grows.
    let groups: Vec<String> = (7..17)
        .map(|company| format!("\"company:{company}\""))
        .collect();
    let groups = format!("[{}]", groups.join(","));
    app.scope(async || -> laravel::Result<()> {
        run(format!(
            "UPDATE test_users SET groups = '{groups}' WHERE key = 'chief'"
        ))
        .await
    })
    .await
    .unwrap();
    let sampler = Sampler::start(pid);
    let large = timed_bootstrap(port, "chief-token");
    let large_peak = sampler.stop().into_iter().fold(0.0, f64::max);

    let mut timings: Vec<f64> = runs.iter().map(|(ms, ..)| *ms).collect();
    timings.sort_by(f64::total_cmp);
    let (p50, p95) = (timings[9], timings[18]);
    println!(
        "bootstrap of {} rows, 20 runs after 1 warm-up: p50 {p50:.0} ms, p95 {p95:.0} ms, max {:.0} ms",
        warmup.1, timings[19]
    );
    println!(
        "serving process RSS: {idle:.1} MB idle after warm-up, peak {peak:.1} MB over {} samples",
        memory.len()
    );
    println!(
        "bootstrap of {} rows: {:.0} ms, serving process RSS peak {large_peak:.1} MB",
        large.1, large.0
    );

    assert!(runs.iter().all(|(_, rows, _)| *rows == 5000));
    let user = runs[0].2["groups"][0].as_str().unwrap().to_owned();
    assert!(user.starts_with("_user:"), "{user}");
    assert_eq!(
        runs[0].2["groups"],
        serde_json::json!([user, "company:7", "public"])
    );
    assert!(memory.len() > 20);
    assert!(p95 < 2000.0, "p95 {p95:.0} ms is over the 2 s limit");
    assert!(peak < 128.0, "peak {peak:.1} MB is over the 128 MB limit");
    assert_eq!(large.1, 50_000);
    assert!(
        large_peak < peak + 16.0,
        "the 50,000-row peak {large_peak:.1} MB grew more than 16 MB over {peak:.1} MB"
    );
}

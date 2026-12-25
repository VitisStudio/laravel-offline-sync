//! The seeding contract of conformance/README.md, as the PHP package's
//! tests/Workbench/TestBuildController.php serves it. Only a test build serves these routes: one
//! compiled with the `test-build` feature, run with `OFFLINE_SYNC_TEST_BUILD=true` outside
//! production.

use std::collections::HashSet;
use std::sync::Mutex;
use std::time::{Duration, Instant};

use laravel::container::{Inject, Registrar};
use laravel::db;
use laravel::http::{IntoResponse, Json, NoContent, Request, Response, StatusCode};
use laravel::model::{create, update};
use laravel::routing::Router;
use laravel_offline_sync::SoftDeletes as _;
use serde::Deserialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use crate::{CrewJob, Pile, PileCheck, PilePhoto, TestUser};

/// How long a held seed waits for its release, and an await for its hold, before each gives up.
const HOLD: Duration = Duration::from_secs(10);

pub fn register(app: &mut Registrar) {
    app.singleton(async |_| Ok(Holds::default()));
}

pub fn routes(route: &mut Router) {
    if !laravel_offline_sync::testing::enabled() {
        return;
    }

    route.post("/_sync-test/reset", reset);
    route.post("/_sync-test/seed", seed);
    route.post("/_sync-test/await", await_hold);
    route.post("/_sync-test/release", release);
    route.post("/_sync-test/device", device);
    route.post("/_sync-test/groups", groups);
    route.post("/_sync-test/age", age);
    route.post("/_sync-test/prune", prune);
}

/// Held seeds and their callers meet here: each state a hold has reached, as `<hold>.<state>`.
#[derive(Default)]
pub struct Holds(Mutex<HashSet<String>>);

impl Holds {
    fn signal(&self, hold: &str, state: &str) {
        self.0
            .lock()
            .expect("no hold panics")
            .insert(format!("{hold}.{state}"));
    }

    async fn wait(&self, hold: &str, state: &str) -> Result<(), String> {
        let key = format!("{hold}.{state}");
        let deadline = Instant::now() + HOLD;

        while !self.0.lock().expect("no hold panics").contains(&key) {
            if Instant::now() > deadline {
                return Err(format!(
                    "The hold {hold} was not {state} within {} seconds.",
                    HOLD.as_secs()
                ));
            }

            tokio::time::sleep(Duration::from_millis(10)).await;
        }

        Ok(())
    }
}

pub async fn reset(holds: Inject<Holds>) -> laravel::Result<NoContent> {
    // RESTART IDENTITY also restarts sync_version_seq, which sync_changes.version owns. The
    // triggers refuse TRUNCATE, which skips the log, so the reset turns triggers off.
    db::query!(
        "SET session_replication_role = replica;
        TRUNCATE test_users, piles, pile_photos, pile_checks, crew_jobs, sync_changes, sync_field_versions, sync_mutations, sync_commands, sync_user_groups, sync_record_groups, sync_prunes, sync_devices RESTART IDENTITY;
        SET session_replication_role = DEFAULT;"
    )
    .unprepared()
    .await?;
    holds.0.lock().expect("no hold panics").clear();

    Ok(NoContent)
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Seed {
    users: Vec<SeedUser>,
    #[serde(default)]
    records: Vec<SeedRecord>,
    hold: Option<String>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct SeedUser {
    key: String,
    groups: Vec<String>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct SeedRecord {
    table: String,
    id: String,
    fields: Map<String, Value>,
    #[serde(default)]
    deleted: bool,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct PileFields {
    company_id: i64,
    project_id: i64,
    status: Option<String>,
    notes: Option<String>,
    hours: Option<i64>,
    approved: Option<bool>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct PhotoFields {
    pile_id: String,
    caption: Option<String>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct JobFields {
    company_id: i64,
    name: Option<String>,
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct CheckFields {
    pile_id: String,
    result: Option<String>,
}

pub async fn seed(holds: Inject<Holds>, request: Request) -> laravel::Result<Response> {
    let seed: Seed = match body(&request) {
        Ok(seed) => seed,
        Err(message) => return Ok(invalid(&message)),
    };

    let written = match &seed.hold {
        // A held seed is a plain app transaction, as a slow app write would be. It takes the sync
        // lock only at commit, through the trigger, so other writers commit meanwhile.
        Some(hold) => {
            db::transaction(async |_| {
                let users = write(&seed).await?;
                holds.signal(hold, "open");
                holds
                    .wait(hold, "released")
                    .await
                    .map_err(laravel::Error::msg)?;

                Ok(users)
            })
            .await
        }
        None => laravel_offline_sync::transaction(async || write(&seed).await).await,
    };

    let users = match written {
        Ok(users) => users,
        Err(error) => return Ok(invalid(&error.to_string())),
    };
    let version = db::query!("SELECT coalesce(max(version), 0) FROM sync_changes")
        .scalar::<i64>()
        .await?
        .unwrap_or(0);

    Ok(Json(json!({ "users": users, "version": version })).into_response())
}

async fn write(seed: &Seed) -> laravel::Result<Map<String, Value>> {
    let mut users = Map::new();

    for user in &seed.users {
        if TestUser::first_where(TestUser::key.eq(&user.key))
            .await?
            .is_some()
        {
            return Err(laravel::Error::msg(format!(
                "The user key {} exists.",
                user.key
            )));
        }

        let groups = serde_json::to_string(&user.groups)?;
        let secret = laravel::str::random(40);
        let mut created = create!(TestUser {
            key: &user.key,
            groups,
            api_token: &secret
        })
        .await?;
        let token = format!("{}|{secret}", created.id);
        update!(created { api_token: &token }).await?;
        users.insert(
            user.key.clone(),
            json!({ "id": created.id.to_string(), "token": token }),
        );
    }

    for record in &seed.records {
        let id = &record.id;

        match record.table.as_str() {
            "piles" => {
                let fields: PileFields = fields(record)?;
                if Pile::find(id).await?.is_some() {
                    return Err(exists(record));
                }
                let mut pile = create!(Pile {
                    id,
                    company_id: fields.company_id,
                    project_id: fields.project_id,
                    status: fields.status,
                    notes: fields.notes,
                    hours: fields.hours,
                    approved: fields.approved.unwrap_or(false)
                })
                .await?;
                if record.deleted {
                    pile.soft_delete().await?;
                }
            }
            "pile_photos" => {
                let fields: PhotoFields = fields(record)?;
                if PilePhoto::find(id).await?.is_some() {
                    return Err(exists(record));
                }
                let mut photo = create!(PilePhoto {
                    id,
                    pile_id: fields.pile_id,
                    caption: fields.caption
                })
                .await?;
                if record.deleted {
                    photo.soft_delete().await?;
                }
            }
            "pile_checks" => {
                let fields: CheckFields = fields(record)?;
                if PileCheck::find(id).await?.is_some() {
                    return Err(exists(record));
                }
                let check = create!(PileCheck {
                    id,
                    pile_id: fields.pile_id,
                    result: fields.result
                })
                .await?;
                if record.deleted {
                    check.delete().await?;
                }
            }
            "crew_jobs" => {
                let fields: JobFields = fields(record)?;
                let id: i64 = id.parse().map_err(|_| {
                    laravel::Error::msg(format!("The crew_jobs id {id} is not an integer."))
                })?;
                if CrewJob::find(id).await?.is_some() {
                    return Err(exists(record));
                }
                let mut job = create!(CrewJob {
                    id,
                    company_id: fields.company_id,
                    name: fields.name
                })
                .await?;
                if record.deleted {
                    job.soft_delete().await?;
                }
            }
            table => {
                return Err(laravel::Error::msg(format!(
                    "{table} is not a fixture table."
                )));
            }
        }
    }

    Ok(users)
}

fn fields<T: DeserializeOwned>(record: &SeedRecord) -> laravel::Result<T> {
    serde_json::from_value(Value::Object(record.fields.clone())).map_err(|error| {
        laravel::Error::msg(format!("The {} record's fields: {error}.", record.table))
    })
}

fn exists(record: &SeedRecord) -> laravel::Error {
    laravel::Error::msg(format!("The {} record {} exists.", record.table, record.id))
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct HoldRequest {
    hold: String,
}

pub async fn await_hold(holds: Inject<Holds>, request: Request) -> Response {
    match hold_key(&request) {
        Ok(hold) => match holds.wait(&hold, "open").await {
            Ok(()) => NoContent.into_response(),
            Err(message) => invalid(&message),
        },
        Err(message) => invalid(&message),
    }
}

pub async fn release(holds: Inject<Holds>, request: Request) -> Response {
    match hold_key(&request) {
        Ok(hold) => {
            holds.signal(&hold, "released");
            NoContent.into_response()
        }
        Err(message) => invalid(&message),
    }
}

fn hold_key(request: &Request) -> Result<String, String> {
    let HoldRequest { hold } = body(request)?;
    let mut chars = hold.chars();
    let valid = chars.next().is_some_and(|c| c.is_ascii_lowercase())
        && chars.all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '_');

    if valid {
        Ok(hold)
    } else {
        Err("The request needs a hold key.".to_owned())
    }
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct DeviceRequest {
    user: String,
    device: String,
}

/// Registers a device for a seeded user, as the app does at sign-in, with no token.
pub async fn device(request: Request) -> laravel::Result<Response> {
    const PROBLEM: &str = "The request needs a seeded user key and a device id.";
    let Ok(DeviceRequest { user, device }) = body(&request) else {
        return Ok(invalid(PROBLEM));
    };
    let Some(user) = TestUser::first_where(TestUser::key.eq(&user)).await? else {
        return Ok(invalid(PROBLEM));
    };
    if device.is_empty() {
        return Ok(invalid(PROBLEM));
    }

    let registered = laravel_offline_sync::register_device(&user, &device, None).await?;
    let block = registered.block();

    Ok(
        Json(json!({ "device_no": registered.number, "first": block.first, "last": block.last }))
            .into_response(),
    )
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct GroupsRequest {
    user: String,
    groups: Vec<String>,
}

pub async fn groups(request: Request) -> laravel::Result<Response> {
    let Ok(GroupsRequest { user, groups }) = body(&request) else {
        return Ok(invalid(
            "The request needs a seeded user key and a list of groups.",
        ));
    };
    let Some(mut user) = TestUser::first_where(TestUser::key.eq(&user)).await? else {
        return Ok(invalid(
            "The request needs a seeded user key and a list of groups.",
        ));
    };

    let groups = serde_json::to_string(&groups)?;
    update!(user { groups }).await?;

    Ok(NoContent.into_response())
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct AgeRequest {
    days: i64,
}

pub async fn age(request: Request) -> laravel::Result<Response> {
    let days = match body(&request) {
        Ok(AgeRequest { days }) if (1..=3650).contains(&days) => days,
        _ => {
            return Ok(invalid(
                "The request needs days, a whole number from 1 to 3650.",
            ));
        }
    };

    db::query!(
        "UPDATE sync_changes SET created_at = created_at - make_interval(days => {days}::int)"
    )
    .update()
    .await?;

    Ok(NoContent.into_response())
}

/// Runs the log prune with a retention of 30 days, and answers once it has committed.
pub async fn prune() -> laravel::Result<NoContent> {
    laravel_offline_sync::prune(30).await?;

    Ok(NoContent)
}

fn body<T: DeserializeOwned>(request: &Request) -> Result<T, String> {
    let content = request
        .content()
        .map(|bytes| &bytes[..])
        .unwrap_or_default();

    serde_json::from_slice(content).map_err(|error| format!("The request body: {error}."))
}

fn invalid(message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "message": message })),
    )
        .into_response()
}

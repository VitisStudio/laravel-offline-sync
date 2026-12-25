//! An app that registers the offline sync provider and the conformance suite's fixture models and
//! fixture command, to run the crate's commands and serve its routes. `cargo run --example test_app
//! -- migrate --force` creates the sync tables and the fixture tables, with their triggers, in the database
//! that `DATABASE_URL` names, and `sync:install` then caps the `crew_jobs` keys below the device id
//! blocks. `make:sync-fields` for each fixture model wrote the triggers' migrations, with
//! `APP_BASE_PATH=examples/app`.
//!
//! `cargo run --example test_app` serves the sync routes and the `SyncChanged` channel
//! authorization behind a bearer token guard, `sync:nudge` broadcasts, and `reverb:start` runs the
//! WebSocket server. Built with `--features test-build` and run with `OFFLINE_SYNC_TEST_BUILD=true`
//! outside production, it also serves the seeding routes of conformance/README.md, which is the
//! test build the conformance suite runs against.

#[cfg(feature = "test-build")]
#[path = "app/test_build.rs"]
mod test_build;

use std::process::ExitCode;
use std::time::Instant;

use laravel::auth::{Authenticatable, Authenticate, RequestGuard};
use laravel::broadcast::Channels;
use laravel::console::{Console, command};
use laravel::container::singleton;
use laravel::db;
use laravel::hash::PasswordHash;
use laravel::http::Request;
use laravel::model::{Column, create, model, update};
use laravel::task;
use laravel::time::Timestamp;
use laravel::validation::{Rule, Rules};
use laravel_offline_sync::{
    Command, CommandRefused, FieldPolicy, LoadKey, LoadStrategy, OfflineSyncServiceProvider,
    PushPipe, PushRecord, PushVerdict, RegistersSyncCommands as _, RegistersSyncModels as _,
    SyncCommand, SyncField, SyncGroup, SyncGroupResolver, Synced,
};
use serde_json::{Value, json};

laravel::db::migrations!(fn migrations = "examples/app/database/migrations");

/// The `piles` fixture table of conformance/README.md. The key is a `String`, not a `Ulid`, so an
/// id reaches the log and the wire as the client wrote it: `Ulid` keeps its ids in lowercase.
#[model]
pub struct Pile {
    pub id: String,
    pub company_id: i64,
    pub project_id: i64,
    pub status: Option<String>,
    pub notes: Option<String>,
    pub hours: Option<i64>,
    #[default]
    pub approved: bool,
    pub deleted_at: Option<Timestamp>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

impl Synced for Pile {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(Pile::company_id, FieldPolicy::LastWriterWins),
        SyncField::new(Pile::project_id, FieldPolicy::LastWriterWins),
        SyncField::new(Pile::status, FieldPolicy::LastWriterWins),
        SyncField::new(Pile::notes, FieldPolicy::LastWriterWins),
        SyncField::new(Pile::hours, FieldPolicy::Reject),
        SyncField::new(Pile::approved, FieldPolicy::ServerOwned),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[
        SyncGroup::column("company", Pile::company_id),
        SyncGroup::column("project", Pile::project_id),
    ];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(Pile::deleted_at);
}

/// The `pile_photos` fixture table, which reaches its groups through its pile and loads by it.
#[model]
pub struct PilePhoto {
    pub id: String,
    pub pile_id: String,
    pub caption: Option<String>,
    pub deleted_at: Option<Timestamp>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

impl Synced for PilePhoto {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(PilePhoto::pile_id, FieldPolicy::LastWriterWins),
        SyncField::new(PilePhoto::caption, FieldPolicy::LastWriterWins),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[
        SyncGroup::sql(
            "company",
            "(SELECT company_id FROM piles WHERE id = NEW.pile_id)",
        ),
        SyncGroup::sql(
            "project",
            "(SELECT project_id FROM piles WHERE id = NEW.pile_id)",
        ),
    ];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(PilePhoto::deleted_at);
    const LOAD: LoadStrategy = LoadStrategy::Partial;
    const LOAD_KEYS: &[LoadKey<Self>] = &[LoadKey::new(PilePhoto::pile_id)];
}

/// The `pile_checks` fixture table, which has no deleted_at, so a delete removes its row for good.
/// Its groups follow its pile, so a moved pile takes its checks with it.
#[model]
pub struct PileCheck {
    pub id: String,
    pub pile_id: String,
    pub result: Option<String>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

impl Synced for PileCheck {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(PileCheck::pile_id, FieldPolicy::LastWriterWins),
        SyncField::new(PileCheck::result, FieldPolicy::LastWriterWins),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[
        SyncGroup::parent("company", PileCheck::pile_id, Pile::company_id),
        SyncGroup::parent("project", PileCheck::pile_id, Pile::project_id),
    ];
}

/// The `crew_jobs` fixture table, with an integer key as an app's own tables have, so devices mint
/// its new ids from their blocks.
#[model]
pub struct CrewJob {
    pub id: i64,
    pub company_id: i64,
    pub name: Option<String>,
    pub deleted_at: Option<Timestamp>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

impl Synced for CrewJob {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(CrewJob::company_id, FieldPolicy::LastWriterWins),
        SyncField::new(CrewJob::name, FieldPolicy::LastWriterWins),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::column("company", CrewJob::company_id)];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(CrewJob::deleted_at);
}

/// A user of the test build, who carries the groups the resolver returns, as JSON.
#[model(table = "test_users")]
pub struct TestUser {
    pub id: i64,
    pub key: String,
    pub groups: String,
    pub api_token: String,
}

impl Authenticatable for TestUser {
    type Id = i64;

    fn auth_id(&self) -> i64 {
        self.id
    }

    fn auth_password(&self) -> Option<&PasswordHash> {
        None
    }

    fn remember_token(&self) -> Option<&str> {
        None
    }
}

/// Authenticates a request by the bearer token that the seed handed out.
#[singleton]
pub struct SyncTestTokens;

impl RequestGuard for SyncTestTokens {
    type User = TestUser;

    async fn user(&self, request: &mut Request) -> laravel::Result<Option<TestUser>> {
        let Some(token) = request.bearer_token() else {
            return Ok(None);
        };

        TestUser::first_where(TestUser::api_token.eq(token)).await
    }
}

/// The groups the seed, or a later `_sync-test/groups`, gave the user.
#[singleton]
pub struct GroupsFromUser;

impl SyncGroupResolver for GroupsFromUser {
    type User = TestUser;

    async fn groups_for(&self, user: &TestUser) -> laravel::Result<Vec<String>> {
        let fresh = TestUser::find_or_fail(user.id).await?;

        Ok(serde_json::from_str(&fresh.groups)?)
    }
}

/// The test build's push authorization: every write that the user's groups and the pull pipes
/// allow. A model with no push pipe at all would refuse every write.
#[singleton]
pub struct AllowPush;

impl<M: Synced> PushPipe<M> for AllowPush {
    type User = TestUser;

    async fn push(&self, _: &TestUser, _: &mut PushRecord<M>) -> laravel::Result<PushVerdict> {
        Ok(PushVerdict::Pass)
    }
}

/// The fixture command `pile.append_note` of conformance/README.md. It appends the payload's text
/// to a pile's notes, so the notes show which commands ran and in what order. The text
/// `forbidden` fails authorize, and `refused` is refused after its write.
#[singleton]
pub struct AppendNote;

impl SyncCommand for AppendNote {
    type User = TestUser;

    async fn authorize(&self, command: &Command<'_, TestUser>) -> laravel::Result<bool> {
        Ok(command.payload.get("text") != Some(&json!("forbidden")))
    }

    async fn handle(&self, command: &Command<'_, TestUser>) -> laravel::Result<Value> {
        Rules::new()
            .field("pile_id", [Rule::required(), Rule::string()])
            .field("text", [Rule::required(), Rule::string()])
            .validate(command.payload)
            .await?;
        let (Some(id), Some(text)) = (
            command.payload["pile_id"].as_str(),
            command.payload["text"].as_str(),
        ) else {
            unreachable!("the rules checked both strings");
        };

        let Some(mut pile) = Pile::find(id)
            .await?
            .filter(|pile| pile.deleted_at.is_none())
        else {
            return Err(CommandRefused::out_of_scope("No such pile.").into());
        };
        let notes = format!("{}{text}", pile.notes.as_deref().unwrap_or_default());
        update!(pile {
            notes: Some(notes.clone())
        })
        .await?;

        if text == "refused" {
            return Err(CommandRefused::business_rule("This pile takes no refusals.").into());
        }

        Ok(json!({ "notes": notes, "seq": command.seq }))
    }
}

/// Save piles from many tasks at once, each save its own transaction, then check that
/// sync_changes holds one version per save with no gaps and no repeats.
#[command("sync:write-piles")]
async fn write_piles(
    /// The number of tasks that save at once.
    #[arg(long, default_value_t = 10)]
    writers: i64,
    /// The piles each task saves, one by one.
    #[arg(long, default_value_t = 100)]
    saves: i64,
    console: &mut Console,
) -> laravel::Result<u8> {
    let after = db::query!("SELECT coalesce(max(version), 0) FROM sync_changes")
        .scalar::<i64>()
        .await?
        .unwrap_or(0);
    let started = Instant::now();

    let tasks: Vec<_> = (1..=writers)
        .map(|company_id| {
            task::spawn(async move {
                let mut failed = 0;
                for project_id in 0..saves {
                    let id = laravel::str::ulid().to_string().to_uppercase();
                    if let Err(error) = create!(Pile {
                        id,
                        company_id,
                        project_id: project_id % 5
                    })
                    .await
                    {
                        eprintln!("{error}");
                        failed += 1;
                    }
                }
                failed
            })
        })
        .collect();
    let mut failed = 0;
    for task in tasks {
        failed += task.await?;
    }
    let seconds = started.elapsed().as_secs_f64();

    // One version per save, none skipped and none repeated: changes = versions = last - first + 1.
    let sql = format!(
        "SELECT count(*) AS changes, count(DISTINCT version) AS versions,
    coalesce(min(version), 0) AS first, coalesce(max(version), 0) AS last
FROM sync_changes WHERE version > {after}"
    );
    let row = db::default_connection()?
        .query(db::AssertSqlSafe(sql.clone()))
        .select_one()
        .await?
        .expect("an aggregate returns one row");
    let [changes, versions, first, last]: [i64; 4] = [
        row.try_get("changes")?,
        row.try_get("versions")?,
        row.try_get("first")?,
        row.try_get("last")?,
    ];

    console.line(format!(
        "{writers} writers x {saves} saves: {seconds:.3} s, {failed} failed"
    ));
    console.line(&sql);
    console.line(format!(
        "changes {changes}, versions {versions}, first {first}, last {last}"
    ));

    let expected = writers * saves;
    let ok = failed == 0
        && changes == expected
        && versions == expected
        && first == after + 1
        && last == after + expected;

    Ok(if ok { 0 } else { 1 })
}

fn main() -> ExitCode {
    laravel::Application::configure()
        .with_migrations(migrations())
        .with_providers(|providers| {
            providers.add(OfflineSyncServiceProvider);
        })
        .with_services(|app| {
            app.sync_models()
                .add::<Pile>()
                .add::<PilePhoto>()
                .add::<PileCheck>()
                .add::<CrewJob>()
                .push_pipe::<Pile, AllowPush>()
                .push_pipe::<PilePhoto, AllowPush>()
                .push_pipe::<PileCheck, AllowPush>()
                .push_pipe::<CrewJob, AllowPush>();
            app.sync_commands().add::<AppendNote>("pile.append_note");
            app.discover(env!("CARGO_CRATE_NAME"));
            #[cfg(feature = "test-build")]
            test_build::register(app);
        })
        .with_routing(|routing, _| {
            routing.routes(|route| {
                route
                    .middleware(Authenticate::via::<SyncTestTokens>())
                    .group(|route| {
                        laravel_offline_sync::routes::<GroupsFromUser>(route);
                        let mut channels = Channels::default();
                        laravel_offline_sync::channels::<TestUser>(&mut channels);
                        route.post("/broadcasting/auth", channels);
                    });
                #[cfg(feature = "test-build")]
                test_build::routes(route);
            });
        })
        .run()
}

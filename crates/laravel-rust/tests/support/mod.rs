//! The fixture models, their tables, and an app on a database of its own whose writes commit.
//! The sync triggers fire at commit, and `#[laravel::test]` never commits, so the version log
//! tests run in plain tokio tests instead.

#![allow(dead_code)]

use laravel::auth::{Authenticatable, Authenticate, RequestGuard};
use laravel::broadcast::Channels;
use laravel::container::singleton;
use laravel::db;
use laravel::db::Builder;
use laravel::hash::PasswordHash;
use laravel::http::Request;
use laravel::model::{Column, model};
use laravel::str::Ulid;
use laravel::time::Timestamp;
use laravel::{Application, db::AssertSqlSafe};
use laravel_offline_sync::{
    FieldPolicy, LoadKey, LoadStrategy, OfflineSyncServiceProvider, PullPipe, PushPipe, PushRecord,
    PushVerdict, RegistersSyncCommands as _, RegistersSyncModels as _, SYNC_TABLES_SQL,
    SyncCommands, SyncField, SyncGroup, SyncGroupResolver, SyncModels, Synced,
};
use serde_json::Value;

/// The PHP package's tests/Fixtures/Pile.php.
#[model]
pub struct Pile {
    pub id: Ulid,
    pub company_id: i64,
    pub project_id: i64,
    pub status: Option<String>,
    pub notes: Option<String>,
    pub hours: Option<i64>,
    pub deleted_at: Option<Timestamp>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}

impl Synced for Pile {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(Pile::project_id, FieldPolicy::LastWriterWins),
        SyncField::new(Pile::status, FieldPolicy::LastWriterWins),
        SyncField::new(Pile::notes, FieldPolicy::LastWriterWins),
        SyncField::new(Pile::hours, FieldPolicy::Reject),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[
        SyncGroup::column("company", Pile::company_id),
        SyncGroup::column("project", Pile::project_id),
    ];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(Pile::deleted_at);
}

/// The piles table with deleted_at among its synced fields, so a trashed pile stays a row on
/// devices, as the PHP package's tests/Fixtures/KeptPile.php.
#[model(table = "piles")]
pub struct KeptPile {
    pub id: Ulid,
    pub company_id: i64,
    pub project_id: i64,
    pub status: Option<String>,
    pub notes: Option<String>,
    pub hours: Option<i64>,
    pub deleted_at: Option<Timestamp>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}

impl Synced for KeptPile {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(KeptPile::project_id, FieldPolicy::LastWriterWins),
        SyncField::new(KeptPile::status, FieldPolicy::LastWriterWins),
        SyncField::new(KeptPile::notes, FieldPolicy::LastWriterWins),
        SyncField::new(KeptPile::hours, FieldPolicy::Reject),
        SyncField::new(KeptPile::deleted_at, FieldPolicy::LastWriterWins),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[
        SyncGroup::column("company", KeptPile::company_id),
        SyncGroup::column("project", KeptPile::project_id),
    ];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(KeptPile::deleted_at);
}

/// The other two group forms, a quote in a group name, and a deleted_at of another name.
#[model]
pub struct PilePhoto {
    pub id: String,
    pub pile_id: String,
    pub caption: Option<String>,
    pub removed_at: Option<Timestamp>,
}

impl Synced for PilePhoto {
    const FIELDS: &[SyncField<Self>] = &[SyncField::new(
        PilePhoto::caption,
        FieldPolicy::LastWriterWins,
    )];
    const GROUPS: &[SyncGroup<Self>] = &[
        SyncGroup::literal("public"),
        SyncGroup::sql(
            "project",
            "(SELECT project_id FROM piles WHERE id = NEW.pile_id)",
        ),
        SyncGroup::column("o'brien", PilePhoto::pile_id),
    ];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(PilePhoto::removed_at);
}

/// A check of a pile, as the PHP package's tests/Fixtures/PileCheck.php: no deleted_at, so a
/// delete removes its row for good, and groups that follow its pile.
#[model]
pub struct PileCheck {
    pub id: String,
    pub pile_id: String,
    pub result: Option<String>,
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

/// A photo that a client loads by its pile, and that reaches its groups through the pile, as the
/// PHP package's tests/Fixtures/PilePhoto.php.
#[model(table = "pile_photos")]
pub struct PartialPhoto {
    pub id: String,
    pub pile_id: String,
    pub caption: Option<String>,
    pub removed_at: Option<Timestamp>,
}

impl Synced for PartialPhoto {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(PartialPhoto::pile_id, FieldPolicy::LastWriterWins),
        SyncField::new(PartialPhoto::caption, FieldPolicy::LastWriterWins),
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
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(PartialPhoto::removed_at);
    const LOAD: LoadStrategy = LoadStrategy::Partial;
    const LOAD_KEYS: &[LoadKey<Self>] = &[LoadKey::new(PartialPhoto::pile_id)];
}

/// The models of the bootstrap and load tests: piles, which bootstrap, behind the pipe that hides
/// some from user 2, and photos, which load by their pile.
pub fn stream_models(models: &mut SyncModels) {
    models
        .add::<Pile>()
        .add::<PartialPhoto>()
        .pull_pipe::<Pile, HiddenFromTwo>();
}

/// The sync tables, the fixture tables, and the triggers of [`stream_models`].
pub async fn install_stream_models() -> laravel::Result<()> {
    create_tables().await?;
    run(laravel_offline_sync::trigger_sql(
        &laravel_offline_sync::SyncedTable::of::<Pile>(),
    ))
    .await?;
    run(laravel_offline_sync::trigger_sql(
        &laravel_offline_sync::SyncedTable::of::<PartialPhoto>(),
    ))
    .await
}

/// The lines of a bootstrap or load stream: its row lines, then its end line.
pub fn stream_lines(body: &str) -> (Vec<Value>, Value) {
    assert!(
        body.ends_with('\n'),
        "a stream ends with a newline: {body:?}"
    );
    let mut lines: Vec<Value> = body
        .lines()
        .map(|line| serde_json::from_str(line).expect("each line is JSON"))
        .collect();
    let end = lines.pop().expect("a stream has an end line");
    assert!(
        end.get("cursor").is_some() && end.get("groups").is_some(),
        "{end}"
    );

    (lines, end)
}

/// The ids of a stream's rows of one table, in stream order.
pub fn streamed_ids(rows: &[Value], table: &str) -> Vec<String> {
    rows.iter()
        .filter(|line| line["table"] == table)
        .map(|line| line["row"]["id"].as_str().unwrap().to_owned())
        .collect()
}

pub const FIXTURE_TABLES_SQL: &str = "
CREATE TABLE piles (
    id text PRIMARY KEY,
    company_id bigint NOT NULL,
    project_id bigint NOT NULL,
    status text,
    notes text,
    hours bigint,
    deleted_at timestamp(0),
    created_at timestamp(0) NOT NULL,
    updated_at timestamp(0) NOT NULL
);
CREATE TABLE pile_photos (id text PRIMARY KEY, pile_id text NOT NULL, caption text, removed_at timestamp(0));
CREATE TABLE test_users (id bigint PRIMARY KEY, groups text NOT NULL);
";

/// A user whose bearer token is their id, and whose groups are the JSON list in `test_users`. A
/// bearer token `<id>.<token>` also names the token the request signed in with.
#[derive(Clone)]
pub struct User {
    pub id: i64,
    pub token: Option<String>,
}

impl Authenticatable for User {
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

#[singleton]
pub struct Tokens;

impl RequestGuard for Tokens {
    type User = User;

    async fn user(&self, request: &mut Request) -> laravel::Result<Option<User>> {
        let Some(bearer) = request.bearer_token() else {
            return Ok(None);
        };
        let (id, token) = match bearer.split_once('.') {
            Some((id, token)) => (id, Some(token.to_owned())),
            None => (bearer, None),
        };

        Ok(id.parse().ok().map(|id| User { id, token }))
    }
}

#[singleton]
pub struct Groups;

impl SyncGroupResolver for Groups {
    type User = User;

    fn token_id(&self, user: &User) -> Option<String> {
        user.token.clone()
    }

    async fn groups_for(&self, user: &User) -> laravel::Result<Vec<String>> {
        let id = user.id;
        let groups = db::query!("SELECT groups FROM test_users WHERE id = {id}")
            .scalar::<String>()
            .await?
            .unwrap_or_else(|| "[]".to_owned());

        Ok(serde_json::from_str(&groups)?)
    }
}

/// A pull pipe that hides the piles whose notes say `Hidden` from user 2.
#[singleton]
pub struct HiddenFromTwo;

impl PullPipe<Pile> for HiddenFromTwo {
    type User = User;

    async fn pull(&self, user: &User, query: Builder<Pile>) -> laravel::Result<Builder<Pile>> {
        Ok(if user.id == 2 {
            query.filter(Pile::notes.is_distinct_from("Hidden"))
        } else {
            query
        })
    }
}

/// Gives the user with this id these groups from their next pull on.
pub async fn set_groups(id: i64, groups: &[&str]) -> laravel::Result<()> {
    let groups = serde_json::to_string(groups)?;
    db::query!(
        "INSERT INTO test_users (id, groups) VALUES ({id}, {groups}) ON CONFLICT (id) DO UPDATE SET groups = excluded.groups"
    )
    .insert()
    .await?;

    Ok(())
}

/// The database of the test `name`. `SYNC_TEST_DATABASE_PREFIX` replaces `offline_sync_`, so two
/// checkouts can run the suite on one server at the same time.
pub fn database_name(name: &str) -> String {
    let prefix =
        std::env::var("SYNC_TEST_DATABASE_PREFIX").unwrap_or_else(|_| "offline_sync_".to_owned());

    format!("{prefix}{name}")
}

pub fn database_url(database: &str) -> String {
    let url =
        std::env::var("DATABASE_URL").expect("DATABASE_URL names the Postgres server to test on");
    let (server, _) = url
        .rsplit_once('/')
        .expect("DATABASE_URL ends in a database name");

    format!("{server}/{database}")
}

/// The synced models of the pull and trigger tests.
fn fixture_models(models: &mut SyncModels) {
    models
        .add::<Pile>()
        .add::<PilePhoto>()
        .pull_pipe::<Pile, HiddenFromTwo>();
}

fn configure(
    database_url: String,
    base_path: &str,
    models: fn(&mut SyncModels),
    commands: fn(&mut SyncCommands),
    envs: &[(&str, &str)],
) -> Application {
    Application::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs(
            [
                ("DATABASE_URL", database_url.as_str()),
                ("APP_BASE_PATH", base_path),
            ]
            .into_iter()
            .chain(envs.iter().copied()),
        )
        .with_providers(|providers| {
            providers.add(OfflineSyncServiceProvider);
        })
        .with_services(move |app| {
            models(app.sync_models());
            commands(app.sync_commands());
            app.discover(env!("CARGO_CRATE_NAME"));
        })
        .with_routing(|routing, _| {
            routing.routes(|route| {
                route
                    .middleware(Authenticate::via::<Tokens>())
                    .group(|route| {
                        laravel_offline_sync::routes::<Groups>(route);
                        let mut channels = Channels::default();
                        laravel_offline_sync::channels::<User>(&mut channels);
                        route.post("/broadcasting/auth", channels);
                    });
            });
        })
        .create()
}

/// An app on a new, empty database named after the test, and a base path of its own, for the
/// migrations `make:sync-fields` writes.
pub async fn app(name: &str) -> (Application, tempfile_dir::Dir) {
    app_with(name, fixture_models).await
}

/// [`app`] with other synced models.
pub async fn app_with(name: &str, models: fn(&mut SyncModels)) -> (Application, tempfile_dir::Dir) {
    app_with_commands(name, models, |_| {}).await
}

/// [`app_with`] with commands.
pub async fn app_with_commands(
    name: &str,
    models: fn(&mut SyncModels),
    commands: fn(&mut SyncCommands),
) -> (Application, tempfile_dir::Dir) {
    app_with_envs(name, models, commands, &[]).await
}

/// [`app_with_commands`] with more environment variables, such as a setting of the package.
pub async fn app_with_envs(
    name: &str,
    models: fn(&mut SyncModels),
    commands: fn(&mut SyncCommands),
    envs: &[(&str, &str)],
) -> (Application, tempfile_dir::Dir) {
    let database = database_name(name);
    let server = configure(database_url("postgres"), ".", models, commands, &[]);
    server
        .scope(async || -> laravel::Result<()> {
            db::default_connection()?
                .query(AssertSqlSafe(format!(
                    "DROP DATABASE IF EXISTS {database} WITH (FORCE)"
                )))
                .statement()
                .await?;
            db::default_connection()?
                .query(AssertSqlSafe(format!("CREATE DATABASE {database}")))
                .statement()
                .await?;
            Ok(())
        })
        .await
        .expect("the test database is created");

    let dir = tempfile_dir::Dir::new(name);

    (
        configure(database_url(&database), dir.path(), models, commands, envs),
        dir,
    )
}

/// The sync tables and the fixture tables, without their triggers.
pub async fn create_tables() -> laravel::Result<()> {
    db::default_connection()?
        .query(SYNC_TABLES_SQL)
        .unprepared()
        .await?;
    db::default_connection()?
        .query(FIXTURE_TABLES_SQL)
        .unprepared()
        .await?;

    Ok(())
}

pub async fn run(sql: String) -> laravel::Result<()> {
    db::default_connection()?
        .query(AssertSqlSafe(sql))
        .unprepared()
        .await?;

    Ok(())
}

/// Each committed change as `[version, table, id, op, groups]`, in version order.
pub async fn changes() -> laravel::Result<Vec<Value>> {
    let json = db::default_connection()?.query(
        "SELECT coalesce(json_agg(json_build_array(version, table_name, record_id, op, groups) ORDER BY version), '[]')::text
        FROM sync_changes",
    )
    .scalar::<String>()
    .await?
    .unwrap_or_default();

    Ok(serde_json::from_str(&json).expect("Postgres returns JSON"))
}

/// A directory under the system temp directory, removed when dropped.
pub mod tempfile_dir {
    pub struct Dir(std::path::PathBuf);

    impl Dir {
        pub fn new(name: &str) -> Self {
            let path =
                std::env::temp_dir().join(format!("offline-sync-{name}-{}", std::process::id()));
            let _ = std::fs::remove_dir_all(&path);
            std::fs::create_dir_all(&path).expect("the temp directory is created");

            Self(path)
        }

        pub fn path(&self) -> &str {
            self.0.to_str().expect("a UTF-8 temp path")
        }
    }

    impl Drop for Dir {
        fn drop(&mut self) {
            let _ = std::fs::remove_dir_all(&self.0);
        }
    }
}

/// The conformance suite's `piles`, with the fields the command and group tests use.
#[model(table = "piles")]
pub struct NotedPile {
    pub id: String,
    pub company_id: i64,
    pub project_id: i64,
    pub notes: Option<String>,
    pub deleted_at: Option<Timestamp>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

impl Synced for NotedPile {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(NotedPile::company_id, FieldPolicy::LastWriterWins),
        SyncField::new(NotedPile::project_id, FieldPolicy::LastWriterWins),
        SyncField::new(NotedPile::notes, FieldPolicy::LastWriterWins),
    ];
    const GROUPS: &[SyncGroup<Self>] = &[
        SyncGroup::column("company", NotedPile::company_id),
        SyncGroup::column("project", NotedPile::project_id),
    ];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(NotedPile::deleted_at);
}

/// Passes every write that the user's groups allow.
#[singleton]
pub struct AllowPush;

impl<M: Synced> PushPipe<M> for AllowPush {
    type User = User;

    async fn push(&self, _: &User, _: &mut PushRecord<M>) -> laravel::Result<PushVerdict> {
        Ok(PushVerdict::Pass)
    }
}

pub fn noted_piles(models: &mut SyncModels) {
    models
        .add::<NotedPile>()
        .push_pipe::<NotedPile, AllowPush>();
}

/// The sync tables, `piles` with its trigger, and `test_users`.
pub async fn install_noted_piles() -> laravel::Result<()> {
    db::default_connection()?
        .query(SYNC_TABLES_SQL)
        .unprepared()
        .await?;
    db::default_connection()?
        .query(
            "CREATE TABLE piles (
                id text PRIMARY KEY,
                company_id bigint NOT NULL,
                project_id bigint NOT NULL,
                notes text,
                deleted_at timestamp(0),
                created_at timestamp(0),
                updated_at timestamp(0)
            );
            CREATE TABLE test_users (id bigint PRIMARY KEY, groups text NOT NULL);",
        )
        .unprepared()
        .await?;

    run(laravel_offline_sync::trigger_sql(
        &laravel_offline_sync::SyncedTable::of::<NotedPile>(),
    ))
    .await
}

/// A pile in company 1 and this project, written through its model so its trigger logs it.
pub async fn noted_pile(project_id: i64, notes: &str) -> laravel::Result<NotedPile> {
    laravel::model::create!(NotedPile {
        id: laravel::str::ulid().to_string().to_uppercase(),
        company_id: 1,
        project_id,
        notes: Some(notes.to_owned())
    })
    .await
}

/// The JSON of a pull from `cursor`.
pub async fn pull_json(app: &Application, user: i64, cursor: i64) -> Value {
    use laravel::testing::MakesHttpRequests as _;

    let response = app
        .get(format!("/sync/pull?cursor={cursor}&schema=1"))
        .header("accept", "application/json")
        .token(user.to_string())
        .await;
    response.assert_status(200);

    response.json()
}

//! Sync assertions for an app's own tests, through the app's own sync routes and middleware, as the
//! PHP package's `InteractsWithSync` makes them.
//!
//! ```ignore
//! use laravel::testing::prelude::*;
//! use laravel_offline_sync::testing::{SyncClient, assert_fails_closed, assert_isolated};
//!
//! #[laravel::test]
//! async fn every_synced_model_has_a_push_rule(app: Application) {
//!     assert_fails_closed::<HouseholdGroups>(&app).await;
//! }
//!
//! #[laravel::test]
//! async fn households_are_kept_apart(app: Application) {
//!     let (ann, bob) = (person_with_a_list(&app).await, person_with_a_list(&app).await);
//!     let ann = SyncClient::<HouseholdGroups>::new(&app, &ann);
//!     let bob = SyncClient::<HouseholdGroups>::new(&app, &bob);
//!
//!     assert_eq!(assert_isolated(&ann, &bob).await, ["shopping_lists"]);
//! }
//! ```
//!
//! Like `laravel::testing`, the module is always compiled and does nothing until a test calls it: it
//! registers no route, command or service. The functions work in a `#[laravel::test]`, whose
//! transaction never commits when the app calls `refresh_database`, and in a test that commits.

use std::any::type_name;
use std::collections::HashSet;

use laravel::Application;
use laravel::routing::RouteHandler;
use laravel::testing::{MakesHttpRequests as _, TestRequest, TestResponse};
use serde_json::{Map, Value, json};

use crate::config::SyncConfig;
use crate::groups::{self, SyncGroupResolver};
use crate::log::{SyncModels, SyncedTable};
use crate::pull::pull;
use crate::push::push;

/// One user's device, which pulls and pushes through the sync routes that the app mounted with
/// [`routes::<R>`](crate::routes), wherever it mounted them.
pub struct SyncClient<R: SyncGroupResolver> {
    app: Application,
    user: R::User,
    token: Option<String>,
    device: String,
}

impl<R: SyncGroupResolver> SyncClient<R> {
    /// A device signed in as `user` with
    /// [`acting_as`](laravel::testing::TestRequest::acting_as), so the app's guard does not run.
    #[must_use]
    pub fn new(app: &Application, user: &R::User) -> Self {
        Self {
            app: app.clone(),
            user: user.clone(),
            token: None,
            device: "test-device".to_owned(),
        }
    }

    /// Sends this bearer token of the user's instead, so the app's guard signs each request in.
    #[must_use]
    pub fn token(mut self, token: impl Into<String>) -> Self {
        self.token = Some(token.into());
        self
    }

    /// The device id that pushes carry, in place of `test-device`.
    #[must_use]
    pub fn device(mut self, device: impl Into<String>) -> Self {
        self.device = device.into();
        self
    }

    /// `GET /sync/pull` from `cursor`.
    ///
    /// # Panics
    ///
    /// Panics when the app does not mount the sync routes for resolver `R`.
    pub async fn pull(&self, cursor: i64) -> TestResponse {
        let url = self.url(pull::<R>).await;

        self.send(self.app.get(format!("{url}&cursor={cursor}")))
            .await
    }

    /// `POST /sync/push`, with changes and commands shaped as protocol/schemas/push-request.json.
    ///
    /// # Panics
    ///
    /// Panics when the app does not mount the sync routes for resolver `R`.
    pub async fn push(&self, changes: &[Value], commands: &[Value]) -> TestResponse {
        let url = self.url(push::<R>).await;

        self.send(self.app.post(url).json(json!({
            "cursor": 0,
            "device": self.device,
            "changes": changes,
            "commands": commands,
        })))
        .await
    }

    async fn send(&self, request: TestRequest) -> TestResponse {
        log_pending_writes(&self.app).await;

        let request = request.header("accept", "application/json");
        match &self.token {
            Some(token) => request.token(token),
            None => request.acting_as(&self.user),
        }
        .await
    }

    /// The URL of the route that `handler` serves, for the app's schema version.
    async fn url<H: RouteHandler<T>, T>(&self, handler: H) -> String {
        let url = self
            .app
            .scope(async || laravel::url::route(handler, ()))
            .await
            .unwrap_or_else(|error| panic!("{}", not_mounted::<R>(&error)));

        format!(
            "{url}?schema={}",
            self.app.config().section::<SyncConfig>().schema
        )
    }

    fn name(&self) -> String {
        let id = groups::user_id(&self.user).expect("the user's id serializes");

        format!("user {id}")
    }

    /// Every row of a synced model that a pull from cursor 0 gives the user.
    async fn rows<'a>(&self, models: &'a SyncModels) -> Vec<PulledRow<'a>> {
        let response = self.pull(0).await;
        assert!(
            response.status() == 200,
            "The pull as {} answered {}: {}",
            self.name(),
            response.status(),
            response.text()
        );
        let body = response.json();

        models
            .iter()
            .flat_map(|model| {
                let rows = body["changes"][model.table]["upserted"].as_array();
                rows.into_iter().flatten().map(|row| PulledRow {
                    model,
                    row: row.as_object().expect("a pulled row is an object").clone(),
                })
            })
            .collect()
    }

    /// The rows whose groups the resolver does not give the user.
    async fn outside_groups(&self, rows: &[PulledRow<'_>]) -> Vec<String> {
        let own = self
            .app
            .scope(async || {
                let resolver = laravel::resolve::<R>().await?;
                let user_id = groups::user_id(&self.user)?;

                groups::refresh(&*resolver, &self.user, &user_id).await
            })
            .await
            .unwrap_or_else(|error| panic!("The groups of {} failed: {error:#}", self.name()));

        rows.iter()
            .filter(|pulled| {
                let groups = pulled.row["_groups"].as_array();
                !groups.into_iter().flatten().any(|group| {
                    group
                        .as_str()
                        .is_some_and(|group| own.iter().any(|own| own == group))
                })
            })
            .map(|pulled| {
                format!(
                    "{} pulled {}, whose groups {} are not among its own {}.",
                    self.name(),
                    pulled.name(),
                    pulled.row["_groups"],
                    json!(own)
                )
            })
            .collect()
    }

    /// Pushes the current value of one field of a row that the user cannot see back to it, and
    /// returns what is wrong when that is not refused.
    async fn push_out_of_scope(&self, pulled: &PulledRow<'_>) -> Option<String> {
        let versions = pulled.row["_field_versions"].as_object();
        let Some((field, base)) = versions.and_then(|versions| versions.iter().next()) else {
            return Some(format!(
                "{} came with no field versions, so no push of it could be tried.",
                pulled.name()
            ));
        };

        let response = self
            .push(
                &[json!({
                    "table": pulled.model.table,
                    "id": pulled.id(),
                    "op": "update",
                    "fields": { field: { "value": pulled.row[field], "base": base } },
                })],
                &[],
            )
            .await;
        let body: Value = serde_json::from_str(&response.text()).unwrap_or_default();
        let result = &body["changes"][0];

        if response.status() == 200
            && result["outcome"] == "rejected"
            && result["reason"] == "out_of_scope"
        {
            return None;
        }

        Some(format!(
            "{} pushed {}, which it cannot pull, and got {} {} instead of rejected out_of_scope.",
            self.name(),
            pulled.name(),
            response.status(),
            if result.is_null() { &body } else { result }
        ))
    }
}

struct PulledRow<'a> {
    model: &'a SyncedTable,
    row: Map<String, Value>,
}

impl PulledRow<'_> {
    fn id(&self) -> &str {
        self.row["id"].as_str().expect("a pulled id is a string")
    }

    fn name(&self) -> String {
        format!("{} {}:{}", self.model.model, self.model.table, self.id())
    }
}

/// Checks that each user pulls only rows in their own groups, that each sees at least one row the
/// other cannot, and that a push to such a row by the other user comes back `out_of_scope`. It
/// tries one row of each table each way. That is enough, because the push checks the groups before
/// any push pipe runs.
///
/// Returns the tables tried both ways, in the order the app added their models. A table that is not
/// among them was not tried: the test seeded no row of it that only one of the users can see, or the
/// model gives its rows to both. Compare the list with the tables that the app keeps apart.
///
/// # Panics
///
/// Panics when the users are not isolated, with each model and row that shows it.
pub async fn assert_isolated<R: SyncGroupResolver>(
    one: &SyncClient<R>,
    other: &SyncClient<R>,
) -> Vec<&'static str> {
    let models = one.app.resolve::<SyncModels>().await;
    let (ones, others) = (one.rows(&models).await, other.rows(&models).await);
    let mut problems = one.outside_groups(&ones).await;
    problems.extend(other.outside_groups(&others).await);
    let mut tried = [HashSet::new(), HashSet::new()];

    for ((owner, own, stranger, visible), tried) in
        [(one, &ones, other, &others), (other, &others, one, &ones)]
            .into_iter()
            .zip(&mut tried)
    {
        let visible: HashSet<_> = visible
            .iter()
            .map(|pulled| (pulled.model.table, pulled.id()))
            .collect();

        for pulled in own {
            let table = pulled.model.table;

            if !visible.contains(&(table, pulled.id())) && tried.insert(table) {
                problems.extend(stranger.push_out_of_scope(pulled).await);
            }
        }

        if tried.is_empty() {
            problems.push(format!(
                "{owner} pulls no row that {stranger} cannot also pull, so the two are not isolated. Seed a row that only the groups of {owner} hold.",
                owner = owner.name(),
                stranger = stranger.name()
            ));
        }
    }

    assert!(
        problems.is_empty(),
        "The users are not isolated:\n- {}",
        problems.join("\n- ")
    );

    models
        .iter()
        .map(|model| model.table)
        .filter(|table| tried.iter().all(|tried| tried.contains(table)))
        .collect()
}

/// Checks that the app mounts the sync routes for resolver `R` and that `R` resolves, that at least
/// one model is synced, and that every synced model has a current sync trigger and a push pipe to
/// authorize its writes. A [`COMMAND_ONLY`](crate::Synced::COMMAND_ONLY) model may have no push pipe:
/// devices then write it only through commands. An integer key must also be capped below the device
/// id blocks, as `sync:check` asks.
///
/// # Panics
///
/// Panics when one of these does not hold, with each model that breaks it.
pub async fn assert_fails_closed<R: SyncGroupResolver>(app: &Application) {
    let problems = app.scope(async || problems::<R>().await).await;

    assert!(
        problems.is_empty(),
        "The sync setup does not fail closed:\n- {}",
        problems.join("\n- ")
    );
}

async fn problems<R: SyncGroupResolver>() -> Vec<String> {
    let mut problems = Vec::new();

    for route in [
        laravel::url::route(pull::<R>, ()),
        laravel::url::route(push::<R>, ()),
    ] {
        problems.extend(route.err().map(|error| not_mounted::<R>(&error)));
    }

    if let Err(error) = laravel::resolve::<R>().await {
        problems.push(format!(
            "The group resolver {} does not resolve: {error:#}",
            type_name::<R>()
        ));
    }

    let models = laravel::resolve::<SyncModels>()
        .await
        .unwrap_or_else(|error| panic!("Add OfflineSyncServiceProvider to the app: {error:#}"));

    if models.models().is_empty() {
        problems.push("No model is synced. Add one with app.sync_models().add().".to_owned());
    }

    for model in models.models() {
        let table = &model.table;

        match crate::log::problem(table).await {
            Ok(problem) => problems.extend(problem),
            Err(error) => problems.push(format!("{} failed its check: {error:#}", table.model)),
        }

        if !table.command_only && !model.has_push_pipe {
            problems.push(format!(
                "{model} has no push pipe, so every write to it is refused. Add one with app.sync_models().push_pipe::<{model}, _>(), or set COMMAND_ONLY if devices write it only through commands.",
                model = table.model
            ));
        }
    }

    problems
}

fn not_mounted<R>(error: &laravel::Error) -> String {
    format!(
        "The app does not mount the sync routes for {}: {error:#}",
        type_name::<R>()
    )
}

/// The sync triggers log a write when its transaction commits. A test under `refresh_database`
/// never commits, so this fires them now. In a test that commits it changes nothing.
async fn log_pending_writes(app: &Application) {
    app.scope(async || {
        laravel::db::query!("SET CONSTRAINTS ALL IMMEDIATE")
            .statement()
            .await
    })
    .await
    .unwrap_or_else(|error| panic!("The pending sync triggers failed: {error:#}"));
}

/// Whether this run serves the seeding routes of conformance/README.md: `OFFLINE_SYNC_TEST_BUILD` is
/// on, and `APP_ENV` is not `production`, which turns it off whatever the flag says. It exists only
/// with the `test-build` feature, so a release build without it cannot serve them, whatever its
/// environment says.
#[cfg(feature = "test-build")]
#[must_use]
pub fn enabled() -> bool {
    let flag = std::env::var("OFFLINE_SYNC_TEST_BUILD").unwrap_or_default();

    std::env::var("APP_ENV").as_deref() != Ok("production")
        && matches!(
            flag.to_ascii_lowercase().as_str(),
            "1" | "true" | "on" | "yes"
        )
}

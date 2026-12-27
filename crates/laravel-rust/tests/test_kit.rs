//! The test kit as an app's own suite uses it, as the PHP package's tests/Feature/TestKitTest.php
//! runs it: inside `refresh_database`'s transaction, which never commits. The app is a household
//! list app whose sync routes sit under `/api`, behind a bearer token guard and a middleware that
//! holds the user's households in a transaction around each push.

mod support;

use laravel::auth::Authenticate;
use laravel::container::singleton;
use laravel::db;
use laravel::http::{Next, Request, Response, middleware};
use laravel::model::{Column, model};
use laravel::routing::Router;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::{Application, context};
use laravel_offline_sync::testing::{SyncClient, assert_fails_closed, assert_isolated};
use laravel_offline_sync::{
    FieldPolicy, OfflineSyncServiceProvider, RegistersSyncModels as _, SyncField, SyncGroup,
    SyncGroupResolver, SyncModels, Synced, SyncedTable, routes, trigger_sql,
};
use serde_json::Value;
use support::{AllowPush, Groups, Tokens, User, run, set_groups};

#[model]
pub struct ShoppingList {
    pub id: String,
    pub household_id: i64,
    pub title: String,
    pub deleted_at: Option<Timestamp>,
}

impl Synced for ShoppingList {
    const FIELDS: &[SyncField<Self>] = &[
        SyncField::new(ShoppingList::household_id, FieldPolicy::ServerOwned),
        SyncField::new(ShoppingList::title, FieldPolicy::LastWriterWins),
    ];
    const GROUPS: &[SyncGroup<Self>] =
        &[SyncGroup::column("household", ShoppingList::household_id)];
    const DELETED_AT: Option<Column<Self, Option<Timestamp>>> = Some(ShoppingList::deleted_at);
}

#[model]
pub struct ListItem {
    pub id: String,
    pub shopping_list_id: String,
    pub name: String,
}

impl Synced for ListItem {
    const FIELDS: &[SyncField<Self>] =
        &[SyncField::new(ListItem::name, FieldPolicy::LastWriterWins)];
    const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::parent(
        "household",
        ListItem::shopping_list_id,
        ShoppingList::household_id,
    )];
}

/// A tip that every household sees.
#[model]
pub struct Tip {
    pub id: String,
    pub text: String,
}

impl Synced for Tip {
    const FIELDS: &[SyncField<Self>] = &[SyncField::new(Tip::text, FieldPolicy::ServerOwned)];
    const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::literal("public")];
    const COMMAND_ONLY: bool = true;
}

/// A model whose table has no sync trigger.
#[model(table = "untracked")]
pub struct Untracked {
    pub id: String,
    pub text: String,
}

impl Synced for Untracked {
    const FIELDS: &[SyncField<Self>] =
        &[SyncField::new(Untracked::text, FieldPolicy::LastWriterWins)];
    const GROUPS: &[SyncGroup<Self>] = &[SyncGroup::literal("public")];
}

/// The user's own households, or every household in a request that `support_desk` marked.
#[singleton]
pub struct Households;

impl SyncGroupResolver for Households {
    type User = User;

    async fn groups_for(&self, user: &User) -> laravel::Result<Vec<String>> {
        if context::has("support_desk") {
            return Ok(vec!["household:1".to_owned(), "household:2".to_owned()]);
        }

        Groups.groups_for(user).await
    }
}

/// A resolver that the app forgot to register.
pub struct Unregistered;

impl SyncGroupResolver for Unregistered {
    type User = User;

    async fn groups_for(&self, _: &User) -> laravel::Result<Vec<String>> {
        Ok(Vec::new())
    }
}

/// Holds the user's households while a push runs, in one transaction with it.
#[middleware]
async fn lock_households(request: Request, next: Next) -> laravel::Result<Response> {
    if !request.path().ends_with("/sync/push") {
        return Ok(next.run(request).await);
    }

    db::transaction(async |_| {
        db::query!("SELECT id FROM households ORDER BY id FOR UPDATE")
            .select()
            .await?;
        db::query!("UPDATE households SET pushes = pushes + 1")
            .update()
            .await?;

        Ok(next.run(request).await)
    })
    .await
}

/// Two bugs that the isolation test looks for: a pull, and a push, that runs with every household's
/// groups.
#[middleware]
async fn support_desk_pulls(request: Request, next: Next) -> Response {
    if request.path().ends_with("/sync/pull") {
        context::add("support_desk", true);
    }

    next.run(request).await
}

#[middleware]
async fn support_desk_pushes(request: Request, next: Next) -> Response {
    if request.path().ends_with("/sync/push") {
        context::add("support_desk", true);
    }

    next.run(request).await
}

fn synced(models: &mut SyncModels) {
    models
        .add::<ShoppingList>()
        .add::<ListItem>()
        .add::<Tip>()
        .push_pipe::<ShoppingList, AllowPush>()
        .push_pipe::<ListItem, AllowPush>();
}

fn create(models: fn(&mut SyncModels), sync_routes: fn(&mut Router)) -> Application {
    Application::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            (
                "DATABASE_URL",
                support::database_url(&support::database_name("test_kit")).as_str(),
            ),
            ("OFFLINE_SYNC_SCHEMA", "7"),
        ])
        .with_providers(|providers| {
            providers.add(OfflineSyncServiceProvider);
        })
        .with_services(move |app| {
            models(app.sync_models());
            app.discover(env!("CARGO_CRATE_NAME"));
        })
        .with_routing(move |routing, _| {
            routing.api(move |route| {
                route
                    .middleware(Authenticate::via::<Tokens>())
                    .middleware(lock_households)
                    .group(sync_routes);
            });
        })
        .refresh_database()
        .create()
}

fn app() -> Application {
    create(synced, routes::<Households>)
}

fn pulling_as_the_support_desk() -> Application {
    create(synced, |route| {
        route
            .middleware(support_desk_pulls)
            .group(routes::<Households>);
    })
}

fn pushing_as_the_support_desk() -> Application {
    create(synced, |route| {
        route
            .middleware(support_desk_pushes)
            .group(routes::<Households>);
    })
}

fn without_a_push_pipe() -> Application {
    create(
        |models| {
            models
                .add::<ShoppingList>()
                .add::<ListItem>()
                .push_pipe::<ShoppingList, AllowPush>();
        },
        routes::<Households>,
    )
}

fn without_a_trigger() -> Application {
    create(
        |models| {
            models
                .add::<Untracked>()
                .push_pipe::<Untracked, AllowPush>();
        },
        routes::<Households>,
    )
}

fn without_a_model() -> Application {
    create(|_| {}, routes::<Households>)
}

fn without_a_registered_resolver() -> Application {
    create(synced, routes::<Unregistered>)
}

const TABLES_SQL: &str = "
CREATE TABLE households (id bigint PRIMARY KEY, pushes bigint NOT NULL DEFAULT 0);
CREATE TABLE shopping_lists (id text PRIMARY KEY, household_id bigint NOT NULL, title text NOT NULL, deleted_at timestamp(0));
CREATE TABLE list_items (id text PRIMARY KEY, shopping_list_id text NOT NULL, name text NOT NULL);
CREATE TABLE tips (id text PRIMARY KEY, text text NOT NULL);
CREATE TABLE untracked (id text PRIMARY KEY, text text NOT NULL);
CREATE TABLE test_users (id bigint PRIMARY KEY, groups text NOT NULL);
INSERT INTO households (id) VALUES (1), (2);
";

async fn install() -> laravel::Result<()> {
    run(TABLES_SQL.to_owned()).await?;

    for table in [
        SyncedTable::of::<ShoppingList>(),
        SyncedTable::of::<ListItem>(),
        SyncedTable::of::<Tip>(),
    ] {
        run(trigger_sql(&table)).await?;
    }

    Ok(())
}

/// User 1 in household 1 and user 2 in household 2, each household with a list of one item, and a
/// tip that both see.
async fn seed() -> laravel::Result<()> {
    for household in [1, 2] {
        set_groups(household, &[&format!("household:{household}")]).await?;
        let list = laravel::model::create!(ShoppingList {
            id: laravel::str::uuid7().to_string(),
            household_id: household,
            title: format!("household {household}"),
        })
        .await?;
        laravel::model::create!(ListItem {
            id: laravel::str::uuid7().to_string(),
            shopping_list_id: list.id,
            name: "Milk",
        })
        .await?;
    }
    laravel::model::create!(Tip {
        id: laravel::str::uuid7().to_string(),
        text: "Shake to undo",
    })
    .await?;

    Ok(())
}

fn client(app: &Application, id: i64) -> SyncClient<Households> {
    SyncClient::new(app, &User { id, token: None })
}

fn upserted<'a>(pull: &'a Value, table: &str) -> &'a [Value] {
    pull["changes"][table]["upserted"]
        .as_array()
        .map(Vec::as_slice)
        .unwrap_or_default()
}

/// A push of `value` over the row's current title.
fn retitle(row: &Value, value: &str) -> Value {
    json!({
        "table": "shopping_lists", "id": row["id"], "op": "update",
        "fields": { "title": { "value": value, "base": row["_field_versions"]["title"] } },
    })
}

#[laravel::test(app = app)]
async fn isolation_passes_for_households_that_share_only_public_rows(
    app: Application,
) -> laravel::Result<()> {
    install().await?;
    seed().await?;

    let tried = assert_isolated(&client(&app, 1), &client(&app, 2)).await;

    // The tips reach both users, so no private tip could be tried.
    assert_eq!(tried, ["shopping_lists", "list_items"]);

    Ok(())
}

#[laravel::test(app = app)]
#[should_panic(
    expected = "user 1 pulls no row that user 2 cannot also pull, so the two are not isolated"
)]
async fn isolation_fails_when_both_users_have_the_same_groups(app: Application) {
    install().await.unwrap();
    seed().await.unwrap();
    set_groups(2, &["household:1", "household:2"])
        .await
        .unwrap();

    assert_isolated(&client(&app, 1), &client(&app, 2)).await;
}

#[laravel::test(app = app)]
#[should_panic(expected = "user 2 pulls no row that user 1 cannot also pull")]
async fn isolation_fails_when_one_user_sees_none_of_their_own_rows(app: Application) {
    install().await.unwrap();
    seed().await.unwrap();
    set_groups(2, &["household:9"]).await.unwrap();

    assert_isolated(&client(&app, 1), &client(&app, 2)).await;
}

#[laravel::test(app = pulling_as_the_support_desk)]
#[should_panic(expected = "user 1 pulled ShoppingList shopping_lists:")]
async fn isolation_fails_when_a_pull_shows_a_row_outside_the_users_groups(app: Application) {
    install().await.unwrap();
    seed().await.unwrap();

    assert_isolated(&client(&app, 1), &client(&app, 2)).await;
}

#[laravel::test(app = pushing_as_the_support_desk)]
#[should_panic(expected = "user 2 pushed ShoppingList shopping_lists:")]
async fn isolation_fails_when_a_push_writes_a_row_of_another_household(app: Application) {
    install().await.unwrap();
    seed().await.unwrap();

    assert_isolated(&client(&app, 1), &client(&app, 2)).await;
}

#[laravel::test(app = app)]
async fn failing_closed_passes_when_every_model_has_a_push_pipe_or_is_command_only(
    app: Application,
) -> laravel::Result<()> {
    install().await?;
    seed().await?;

    assert_fails_closed::<Households>(&app).await;

    // What the assertion relies on for the command-only model without a pipe.
    let phone = client(&app, 1);
    let tip = upserted(&phone.pull(0).await.json(), "tips")[0].clone();
    for mut change in [
        json!({ "op": "update", "fields": { "text": { "value": "Mine", "base": tip["_field_versions"]["text"] } } }),
        json!({ "op": "delete" }),
    ] {
        change["table"] = json!("tips");
        change["id"] = tip["id"].clone();
        let pushed = phone.push(&[change], &[]).await.assert_ok().json();
        assert_eq!(pushed["changes"][0]["outcome"], "rejected");
    }
    assert_eq!(upserted(&phone.pull(0).await.json(), "tips"), [tip]);

    Ok(())
}

#[laravel::test(app = without_a_push_pipe)]
#[should_panic(
    expected = "The sync setup does not fail closed:\n- ListItem has no push pipe, so every write to it is refused"
)]
async fn failing_closed_fails_for_a_model_with_no_push_pipe(app: Application) {
    install().await.unwrap();

    assert_fails_closed::<Households>(&app).await;
}

#[laravel::test(app = without_a_trigger)]
#[should_panic(expected = "Untracked has no current sync trigger")]
async fn failing_closed_fails_for_a_model_with_no_sync_trigger(app: Application) {
    install().await.unwrap();

    assert_fails_closed::<Households>(&app).await;
}

#[laravel::test(app = without_a_model)]
#[should_panic(expected = "No model is synced")]
async fn failing_closed_fails_when_no_model_is_synced(app: Application) {
    assert_fails_closed::<Households>(&app).await;
}

#[laravel::test(app = without_a_registered_resolver)]
#[should_panic(expected = "The group resolver test_kit::Unregistered does not resolve")]
async fn failing_closed_fails_when_the_resolver_is_not_registered(app: Application) {
    install().await.unwrap();

    assert_fails_closed::<Unregistered>(&app).await;
}

#[laravel::test(app = app)]
#[should_panic(expected = "The app does not mount the sync routes for test_kit::support::Groups")]
async fn failing_closed_fails_for_a_resolver_the_app_does_not_mount(app: Application) {
    install().await.unwrap();

    assert_fails_closed::<Groups>(&app).await;
}

#[laravel::test(app = app)]
async fn a_push_runs_the_apps_middleware_and_reaches_only_its_own_household(
    app: Application,
) -> laravel::Result<()> {
    install().await?;
    seed().await?;
    let (ann, bob) = (client(&app, 1), client(&app, 2));
    let first = ann.pull(0).await.assert_ok().json();
    let bobs = bob.pull(0).await.assert_ok().json();

    let pushed = ann
        .push(
            &[retitle(&upserted(&first, "shopping_lists")[0], "Weekly")],
            &[],
        )
        .await
        .assert_ok()
        .json();

    assert_eq!(
        pushed["changes"][0]["fields"]["title"]["outcome"],
        "applied"
    );
    let next = ann.pull(first["cursor"].as_i64().unwrap()).await.json();
    assert_eq!(upserted(&next, "shopping_lists")[0]["title"], "Weekly");
    let bobs_next = bob.pull(bobs["cursor"].as_i64().unwrap()).await.json();
    assert_eq!(bobs_next["changes"], json!({}));
    app.assert_database_has("households", json!({ "id": 1, "pushes": 1 }))
        .await;

    Ok(())
}

#[laravel::test(app = app)]
async fn a_token_signs_in_through_the_apps_own_guard(app: Application) -> laravel::Result<()> {
    install().await?;
    seed().await?;

    client(&app, 1)
        .token("nobody")
        .pull(0)
        .await
        .assert_unauthorized();
    client(&app, 1)
        .token("nobody")
        .push(&[], &[])
        .await
        .assert_unauthorized();

    let tried = assert_isolated(&client(&app, 1).token("1"), &client(&app, 2).token("2")).await;
    assert_eq!(tried, ["shopping_lists", "list_items"]);

    Ok(())
}

/// The kit in a test whose writes commit, on a database of its own.
#[tokio::test(flavor = "multi_thread")]
async fn isolation_passes_in_a_test_that_commits() {
    let (app, _dir) = support::app_with("test_kit_commits", support::noted_piles).await;

    app.scope(async || -> laravel::Result<()> {
        support::install_noted_piles().await?;
        set_groups(1, &["project:1"]).await?;
        set_groups(2, &["project:2"]).await?;
        support::noted_pile(1, "ann's").await?;
        support::noted_pile(2, "bob's").await?;

        let [ann, bob] =
            [1, 2].map(|id| SyncClient::<Groups>::new(&app, &User { id, token: None }));
        assert_fails_closed::<Groups>(&app).await;
        assert_eq!(assert_isolated(&ann, &bob).await, ["piles"]);

        Ok(())
    })
    .await
    .unwrap();
}

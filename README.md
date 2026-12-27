# laravel-offline-sync

The Laravel PHP server for an offline sync protocol. Clients keep a local copy of the data, edit it with no signal, and sync later. The server merges changes field by field, so two people who edit different fields of one record both keep their changes.

Status: in development. This version creates the sync tables, logs every write to a synced table, serves `GET /sync/pull`, `POST /sync/push`, `GET /sync/bootstrap` and `POST /sync/load`, prunes the log, nudges devices when their groups change, from a `sync:nudge` process or from the committing connection, exports its schema for clients, and gives apps a test kit.

Version 1 supports Postgres 16, and MySQL 8.0.17 or later (tested on 8.0.33 and 8.4). MariaDB is not supported, because it has no multi-valued index for the sync groups.

## Install

```sh
composer require vitisstudio/laravel-offline-sync
php artisan sync:install
```

`sync:install` publishes `config/offline-sync.php` and runs the migrations, which create the sync tables that `protocol/sql/sync_tables.sql` defines for Postgres, or `protocol/sql/mysql/sync_tables.sql` for MySQL. It also caps the keys of every integer-keyed synced model below the device id blocks, which [protocol.md](protocol/protocol.md#integer-keys) describes, so run it again after adding one. Running it again changes nothing else. On a connection that is neither, on MariaDB, or on MySQL before 8.0.17, it stops with `UnsupportedDatabase` before it creates anything.

### In a client app

A client app that requires this package only for the model declarations (`$sync`, `FieldPolicy`, `ChangeOperation`, `Syncable`) sets `OFFLINE_SYNC_SERVER=false`, or `'server' => false` in `config/offline-sync.php`. The package then adds no `/sync` routes, no migrations and no commands, so `php artisan migrate` works on any database. On a server the switch stays on, its default, and an unsupported database still stops the migration with `UnsupportedDatabase`.

## Synced models

A synced model uses `Syncable` and declares its synced fields and its sync groups.

```php
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Enums\FieldPolicy;

class Pile extends Model
{
    use HasUlids;
    use SoftDeletes;
    use Syncable;

    protected array $sync = [
        'status' => FieldPolicy::LastWriterWins,
        'hours' => FieldPolicy::Reject,
    ];

    protected array $syncGroups = [
        'company' => 'company_id',
        'project' => 'project_id',
    ];
}
```

Each `$syncGroups` entry maps a group name to a column of the row, giving groups such as `company:7`. A value that is not a plain column name is a SQL expression over `NEW`, for a row that reaches its group only through a parent: `'project' => '(SELECT project_id FROM piles WHERE id = NEW.pile_id)'`. A list entry, such as `'public'`, is a literal group.

Then generate and run the table's migration:

```sh
php artisan make:sync-fields Pile
php artisan migrate
```

`SoftDeletes` is optional. With it, a delete sets `deleted_at`, and the migration adds that column when the table lacks it. Without it, a delete removes the row, and a client's later edit of the row still gets `deleted_on_server`. A model that also lists its deleted-at column in `$sync` keeps its soft-deleted rows as rows. The column syncs as a field: a pull, a bootstrap and a load send a trashed row with its `deleted_at`, a client can edit the row, and a delete reaches devices as an update of that field. A pushed `delete` sets the column. The package never answers `deleted_on_server` for such a row, so the model's push pipes refuse the edits a trashed row must not take. Its table needs the column already, as for any synced field. The migration installs the table's sync trigger, which `protocol/protocol.md` describes under "Triggers write the log at commit". Run `make:sync-fields` again whenever `$sync` or `$syncGroups` changes. It writes a migration only when the trigger is missing or stale, and that migration's `down()` restores the trigger it replaced. The pull and `sync:check` refuse a configured model whose trigger is not current.

## Loading

Each model declares how a client loads it with `#[SyncLoad]`. A model without the attribute loads as `Instant`.

```php
#[SyncLoad(LoadStrategy::Partial, keys: ['pile_id'])]
class PilePhoto extends Model
```

- `GET /sync/bootstrap` streams the rows of every `Instant` model in the user's groups, or in the `groups` the request names, one JSON object per line, and ends with the cursor and the user's groups.
- `POST /sync/load` streams the rows of a `Lazy` model in full, or of a `Lazy`, `Partial` or `OnRequest` model by one of its declared `keys`.

Both run the pull pipes and hold no soft-deleted rows, but for those of a model that lists its deleted-at column in `$sync`. They read the keys of the requested groups' records from `sync_record_groups`, which the triggers keep current, then the rows in chunks of 1,000 keys, so their time follows the rows they send and not the size of the table. Memory holds the keys, about 100 bytes each, and one chunk of rows. Installing a table's trigger fills in the groups of the rows already there.

## Nudges

After a commit that changes a user's groups or a row in them, the server broadcasts `SyncChanged` to that user's private channel, `offline-sync.user.{id}`. The payload is `{"cursor": 15, "groups": ["project:12"]}`: no row data, only the changed groups that the user holds, joined or left. A device that receives it runs a normal pull.

Postgres starts the nudge. The sync triggers call `pg_notify('offline_sync', ...)` at commit, and Postgres delivers the notify only after the transaction commits, never on a rollback. A nudge round then reads the changes after `sync_nudges.nudged_through` from `sync_changes` and `sync_user_groups`, sends one broadcast for each set of users with the same cursor and groups, and moves the position. Rounds hold a row lock on `sync_nudges`, so rounds in different processes take turns: no change is sent twice and none is skipped. A round sends its nudges before it commits the new position, so a round that fails sends them again rather than never.

Set up broadcasting in the app with Laravel Reverb, or any Pusher-compatible broadcaster:

```sh
php artisan install:broadcasting
```

Authorize channels through the app's sync middleware, such as `->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['auth:sanctum']])` in `bootstrap/app.php`. The package registers `offline-sync.user.{id}` itself and lets only the user whose auth identifier is `{id}` subscribe. A device listens with Echo:

```js
Echo.private(`offline-sync.user.${userId}`).listen('.SyncChanged', () => sync());
```

The same `SyncChanged` also fires as a server event, with `userIds`, `cursor` and `groups`, so the app can send push notifications to devices with the app closed. A failed broadcast is reported, and the listeners still run.

```php
Event::listen(SyncChanged::class, fn (SyncChanged $nudge) => ...);
```

### Choosing a nudge mode

`OFFLINE_SYNC_NUDGE` (`offline-sync.nudge.mode`) picks how the server hears commits.

| Mode | What runs | Use it on | Writes that nudge |
| --- | --- | --- | --- |
| `process`, the default | One `sync:nudge` process, which LISTENs all the time | An always-on server, where a supervisor keeps a process running | Every write, raw SQL and `psql` included |
| `connection` | Nothing extra. The app's own connection hears each commit it makes and queues a `SendNudges` job | A host that sleeps the app when idle, such as Laravel Cloud, where an always-on process sleeps too | Writes the app makes, raw SQL and trigger cascades included. A write made outside the app, such as in `psql`, nudges no one |
| `off` | Nothing | An app that does not nudge | None |

```dotenv
OFFLINE_SYNC_NUDGE=connection
OFFLINE_SYNC_NUDGE_QUEUE_CONNECTION=redis   # optional; the app's default queue connection when unset
OFFLINE_SYNC_NUDGE_QUEUE=nudges             # optional; the connection's default queue when unset
```

`sync:nudge` refuses to start, and exits 1, in `connection` and `off` mode. An unknown mode fails the boot with a message that names the setting.

When devices get no nudge, nothing breaks. Devices still sync after a local save, when the connection comes back and when the app returns to the foreground. Only the nudge is lost.

### Running `sync:nudge`

In `process` mode, run one `sync:nudge` process per app under a process supervisor, as you would a queue worker or `reverb:start`:

```ini
[program:sync-nudge]
command=php /var/www/app/artisan sync:nudge
autostart=true
autorestart=true
stopsignal=TERM
stopwaitsecs=10
```

It nudges within tens of milliseconds of a commit, and stops on SIGTERM or SIGINT within a second. When it loses the database it reports the error, reconnects every second, and then nudges for every change since the saved position. A process that starts after a stop nudges first for the changes made while it was stopped. LISTEN needs a session of its own, so point the database connection at Postgres or a session-mode pooler, not a transaction-mode PgBouncer.

MySQL has no LISTEN, so on MySQL `sync:nudge` polls every 100 ms. Each poll stamps first (see [MySQL](#mysql)), so raw SQL writes nudge too, within about 100 ms of their commit.

### Connection mode

In `connection` mode the package hooks the app's default database connection, not model events. When the connection opens it runs `LISTEN offline_sync` on it. After each commit on it, a transaction's or a single statement's outside one, it reads the notifies that Postgres sent with the commit's reply, which takes no round trip, and keeps only those its own session sent. If it heard one it queues `SendNudges`, which runs one nudge round on a queue worker. A queued job also wakes a host that sleeps. A rollback sends no notify, so it queues nothing, and neither does a write to a table that is not synced.

- `SendNudges` is unique until it starts: while one waits in the queue, commits queue no other. A commit during a running round queues the next round. The lock expires after a minute, in case a worker loses the job.
- The job's latency is the queue's: a nudge leaves when a worker picks up the job.
- LISTEN needs a session, so the default connection must reach Postgres directly or through a session-mode pooler. A transaction-mode pooler, such as PgBouncer in transaction mode or a provider's pooled endpoint, hands each transaction to another session, which hears nothing. Use the provider's direct connection string.
- A queue worker reads the other sessions' notifies on each loop, so Postgres does not hold them back while the worker sits idle. Another long-lived process that keeps the connection open but goes quiet for hours, such as an idle Octane worker, holds back Postgres's notify queue until its next query.
- On MySQL, which has no LISTEN, each commit that may have written runs one indexed query instead: whether a committed change waits for its stamp, or the head of the log has passed the saved position, as after a group change. That query also sees changes other sessions committed, which costs at most an extra job.

Measured with `tests/Support/commit-cost.php`, 300 autocommit `UPDATE`s of a synced row per run, three runs, against a local Postgres 16 and MySQL 8.0 on the same machine: connection mode adds about 40 to 80 µs to a write's median on Postgres (340 to 410 µs off), and about 330 µs on MySQL (500 µs off), which is the round trip of its query. Queueing the job costs what the app's queue driver costs.

## Log retention

`sync:prune`, which the package schedules daily, deletes `sync_changes` rows older than `retention_days` (30 by default) and records the highest version it deleted in `sync_prunes`. A pull whose cursor is below that version gets `reset: true`. Run the scheduler, `php artisan schedule:work` or a cron entry for `schedule:run`, for the prune to happen.

## Schema export

`php artisan sync:schema` prints the synced tables and commands as JSON for a client, in the shape of `protocol/schemas/sync-schema.json`: each table's primary key, its synced fields with their `FieldPolicy` wire values, its load strategy and keys, the command names and the schema version.

```sh
php artisan sync:schema > storage/app/sync-schema.json
```

It reads only the model classes and the config, so it runs without a database. It fails for a configured model that does not use `Syncable` or declares no `$syncGroups`.

## Refused commands

A refused command stays in `sync_commands` with its reason and message, and syncs back to its user's devices. `OfflineSync::refusedCommands()` is the query for an office inbox of that work: every refused command, newest refusal first, with its `id`, `user_id`, `device_id`, `seq`, `name`, `payload` as JSON text, `reason`, `message`, `created_at` and `updated_at`, the time it was refused. It is a query builder, so narrow and page it as the inbox needs:

```php
$refused = OfflineSync::refusedCommands()->where('name', 'pile.drive')->paginate(50);
```

## Testing your app

`VitisStudio\OfflineSync\Testing\InteractsWithSync` adds sync assertions to the app's own tests. They call the app's own `/sync` routes as the given user, through the guard of the first `auth:` middleware in `route.middleware`.

```php
use App\Models\Pile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use VitisStudio\OfflineSync\Testing\InteractsWithSync;

uses(RefreshDatabase::class, InteractsWithSync::class);

it('fails closed', function () {
    $this->assertFailsClosed();
});

it('keeps companies apart', function () {
    $alice = User::factory()->forCompany(1)->create();
    $bob = User::factory()->forCompany(2)->create();
    Pile::factory()->for($alice->company)->create();
    Pile::factory()->for($bob->company)->create();

    $this->assertIsolated($alice, $bob);
});
```

- `assertFailsClosed()` fails unless the group resolver resolves, at least one model is synced, and every synced model declares its groups, has a current sync trigger, and has a push pipe, its own or a global one. A `#[CommandOnly]` model may have no push pipe. Devices then change it only through commands, and every pushed write to it is refused.
- `assertIsolated($userA, $userB)` pulls from cursor 0 as each user. It fails if either pulls a row outside their own groups, or if either sees no row the other cannot see. For one such row per table, it pushes an update as the other user and fails unless the push comes back `rejected` with `out_of_scope`. Seed at least one row that only each user's groups hold.
- `syncPull($user, $cursor)` and `syncPush($user, $changes, $commands)` return the `TestResponse` of a pull or a push, for the app's own assertions.

A test inside a transaction, as with `RefreshDatabase`, never commits, so the sync triggers would never log its writes. Before each pull or push the kit runs `SET CONSTRAINTS ALL IMMEDIATE`, which logs them at once. That holds the sync lock until the test's transaction ends, which only matters to a test that writes from a second connection.

## What gets logged

Postgres writes the log, so every write to a synced table reaches `sync_changes` at commit: `save()`, `saveQuietly()`, `delete()`, `deleteQuietly()`, `Model::insert()`, `upsert()`, query builder `update()` and `delete()`, and raw SQL. No wrapper or helper is needed. A rolled-back transaction logs nothing.

- `TRUNCATE` of a synced table fails, because it would skip the log. Delete the rows instead. A test suite that resets its tables with `TRUNCATE`, such as one that uses `DatabaseTruncation`, can run the reset with `SET session_replication_role = replica`, as this package's tests do.
- `SET CONSTRAINTS ALL IMMEDIATE` is not supported in app code. It fires the sync triggers early, which keeps the log correct but lets writers deadlock. The push endpoint uses it only after its last row lock, to read its own versions before it commits.
- On MySQL, `TRUNCATE` skips the log and nothing refuses it, because MySQL has no `TRUNCATE` trigger. Delete the rows instead. A foreign key from a guard table would refuse it, but it would also refuse `DROP TABLE` in the app's own migrations, so the package does not add one.
- `OfflineSync::transaction()` runs a callback in a transaction that takes the sync lock first. Only a write that draws a version without a synced table needs it, such as the package's own group changes. Inside it, take no row lock on a synced table.

## Database drivers

Everything database-specific about the log sits behind `VitisStudio\OfflineSync\Drivers\SyncDriver`, chosen by the connection's driver name through `OfflineSync::driver()`. `PostgresDriver` and `MySqlDriver` implement it, and each builds the stores that hold the pull, push, nudge and command statements for its database. A driver owns the shared install SQL, each table's trigger DDL and its state, a stored row's groups, the groups column type and its overlap condition, the version-ordered transaction, and the change feed that wakes `sync:nudge`. The connection mode's commit probes, `PostgresCommitProbe` and `MySqlCommitProbe`, sit beside the feeds in `src/Nudge`. The app's writes never call the driver, so the driver alone decides when a change gets its version.

## MySQL

MySQL has no deferred trigger and no lock that ends with the commit, so on MySQL the order of versions comes after the commit instead.

- Each synced table gets three `AFTER` triggers, one per event. Each appends a change with no version to `sync_changes`, with the fields it changed. `make:sync-fields` writes them, and swaps them under `LOCK TABLES`, so no write lands unlogged in between.
- A stamper numbers the committed changes in insert order under the sync lock, a row lock on `sync_sequence`, and moves their fields' versions. A change whose transaction is still open holds the row lock of its own insert, so the stamper skips it (`SKIP LOCKED`) until a later stamp. A change gets its version only once it has committed, so a pull cursor never skips one.
- The stamper runs after each Eloquent write to a synced model commits, at the start of every pull, bootstrap and load, inside every push after the row lock and before the merge, on every poll of `sync:nudge` and at the start of every nudge round, and every minute from `sync:stamp`, which the package schedules on MySQL. A write that fires no model event, such as `saveQuietly()`, a builder `update()` or raw SQL, gets its version at the next of these.
- A push reads its own versions back by an id it puts in the session variable `@offline_sync_push`, which the triggers copy into `sync_changes.push_id`. No other session sees that variable.
- The sync groups are a JSON array under a multi-valued index. A group key is at most 255 characters on MySQL.
- `sync_record_groups` holds its groups as JSON under a multi-valued index.
- The push, the stamps and `OfflineSync::transaction()` run `READ COMMITTED`, as Postgres does by default, whatever the connection's isolation level.
- With binary logging on, creating triggers needs the `SUPER` privilege or `log_bin_trust_function_creators = 1`, as managed MySQL services document.

## Tests

The tests need a Postgres 16 database named `sync`. The MySQL tests in `tests/MySql` run only with `DB_CONNECTION=mysql` and skip otherwise: `DB_CONNECTION=mysql DB_PORT=3306 DB_USERNAME=root DB_PASSWORD=root vendor/bin/pest --testsuite=MySql`. `phpunit.xml` and `testbench.yaml` point at `postgres:postgres@127.0.0.1:5432`, and any `DB_*` environment variable overrides them.

```sh
composer update
vendor/bin/pest
vendor/bin/pint --test
```

The schema tests read `protocol/sql/sync_tables.sql`, `protocol/sql/mysql/sync_tables.sql`, `protocol/protocol.md` and `protocol/schemas/` from this repository, so run them from a checkout. The bootstrap probe and the seeding route tests start `testbench serve` on port 8773, or on `SYNC_PROBE_PORT`.

The conformance suite runs against the test build: `testbench serve` with `OFFLINE_SYNC_TEST_BUILD=true`, which adds the fixture models and the seeding routes under `/_sync-test`. The test build lives in `tests/Workbench`, which ships in no install. It stays off when `APP_ENV` is `production`, and every seeding route answers 404.

## Repository layout

This repository holds the Composer package `vitisstudio/laravel-offline-sync` at its root, and three folders that the package's download leaves out:

| Folder | Holds | Published as |
| --- | --- | --- |
| `protocol/` | The protocol document, JSON Schemas, example payloads, and the sync table DDL | Not published |
| `conformance/` | The conformance suite, which tests a server over HTTP | Not published |
| `crates/laravel-rust/` | The Laravel Rust server | The crate `laravel-offline-sync` |

Start with [`protocol/protocol.md`](protocol/protocol.md). A server is correct when it passes the suite in [`conformance/`](conformance/README.md). `.gitattributes` marks these folders, the tests and the dev config `export-ignore`, so `composer require` downloads only `src/`, `config/`, `database/`, `routes/`, `composer.json`, this README and the license. The package reads no file from `protocol/` at runtime: it ships its own install SQL in `database/sql/`, and a test checks that `database/sql/mysql.sql` matches `protocol/sql/mysql/sync_tables.sql`. Its own second migration adds `sync_nudges`, the nudges' saved position, which is not part of the protocol and which the Rust server does not create.

### Protocol checks

The `CI` workflow runs these checks on every pull request. Run them from the repository root.

```sh
composer validate --strict
protocol/scripts/validate-examples
psql -v ON_ERROR_STOP=1 -1 -f protocol/sql/sync_tables.sql
```

`validate-examples` needs [uv](https://docs.astral.sh/uv/). The SQL check needs an empty Postgres 16 database. CI also loads `protocol/sql/mysql/sync_tables.sql` into MySQL 8.4 with `mysql < protocol/sql/mysql/sync_tables.sql`.

### The Rust crate

`crates/laravel-rust/sql/sync_tables.sql` is a symlink to `protocol/sql/sync_tables.sql`. `cargo package` follows it and ships the file, so the published crate embeds the protocol's DDL with no copy to keep in step. Run the crate's checks from its folder against an empty Postgres 16 database:

```sh
cd crates/laravel-rust
cargo fmt --check && cargo clippy --all-targets -- -D warnings
DATABASE_URL=postgres://postgres@127.0.0.1/sync cargo test
DATABASE_URL=postgres://postgres@127.0.0.1/sync cargo run --example test_app -- migrate --force
DATABASE_URL=postgres://postgres@127.0.0.1/sync DB_MAX_CONNECTIONS=20 cargo run --example test_app -- sync:write-piles --writers 10 --saves 100
```

The tests need a user that may create databases: the version log tests each make one, because the triggers fire at commit and `#[laravel::test]` never commits. Their names start with `offline_sync_`. Set `SYNC_TEST_DATABASE_PREFIX` to another prefix to run two checkouts against one server at the same time. `tests/golden/triggers.sql` is the trigger SQL that this package's `src/Drivers/PostgresDriver.php` writes for the test fixtures. Rewrite it with `php tests/golden/triggers.php > tests/golden/triggers.sql` when the PHP generator changes.

#### Testing a Laravel Rust app

`laravel_offline_sync::testing` is the Rust form of [the PHP test kit](#testing-your-app). `SyncClient` is one user's device. It calls the sync routes where the app mounted them, with the app's middleware. The type parameter is the app's `SyncGroupResolver`, the one the app gives to `routes`.

```rust
use laravel::testing::prelude::*;
use laravel_offline_sync::testing::{SyncClient, assert_fails_closed, assert_isolated};

#[laravel::test]
async fn every_synced_model_has_a_push_rule(app: Application) {
    assert_fails_closed::<HouseholdGroups>(&app).await;
}

#[laravel::test]
async fn households_are_kept_apart(app: Application) {
    let (ann, bob) = (person_with_a_list(&app).await, person_with_a_list(&app).await);
    let ann = SyncClient::<HouseholdGroups>::new(&app, &ann);
    let bob = SyncClient::<HouseholdGroups>::new(&app, &bob);

    assert_eq!(assert_isolated(&ann, &bob).await, ["shopping_lists", "list_items"]);
}
```

- `assert_fails_closed::<R>(&app)` fails unless the app mounts the pull and the push for resolver `R`, `R` resolves, at least one model is synced, and every synced model passes `sync:check` and has a push pipe. A `COMMAND_ONLY` model may have no push pipe.
- `assert_isolated(&one, &other)` makes the checks of `assertIsolated`. It returns the tables it tried in both directions. A table that is missing from the list was not checked, because the test seeded no row of it that only one user can see, or because its rows reach both users. Compare the list with the tables that your app keeps apart.
- `client.pull(cursor)` and `client.push(&changes, &commands)` return the `TestResponse`, for the app's own assertions.
- `SyncClient::new` signs in with `acting_as`, which skips the app's guard. `.token(token)` sends a bearer token instead, so the guard runs. `.device(id)` sets the device id of its pushes.

The kit works in a `#[laravel::test]` under `refresh_database`, whose transaction never commits, and in a test that commits. It needs no cargo feature. It adds no route, command or service to the app.

## License

MIT. See [`LICENSE`](LICENSE).

# laravel-offline-sync

The Laravel PHP server for the offline sync protocol. Status: in development. This version creates the sync tables, logs every write to a synced table, serves `GET /sync/pull`, `POST /sync/push`, `GET /sync/bootstrap` and `POST /sync/load`, prunes the log, and nudges devices when their groups change.

Version 1 supports Postgres 16 only.

## Install

```sh
composer require vitisstudio/laravel-offline-sync
php artisan sync:install
```

`sync:install` publishes `config/offline-sync.php` and runs the migrations, which create the six sync tables that `protocol/sql/sync_tables.sql` defines. Running it again changes nothing. On a connection that is not Postgres, it stops with `UnsupportedDatabase` before it creates anything.

### In a client app

A client app that requires this package only for the model declarations (`$sync`, `FieldPolicy`, `ChangeOperation`, `Syncable`) sets `OFFLINE_SYNC_SERVER=false`, or `'server' => false` in `config/offline-sync.php`. The package then adds no `/sync` routes, no migrations and no commands, so `php artisan migrate` works on any database. On a server the switch stays on, its default, and a database other than Postgres still stops the migration with `UnsupportedDatabase`.

## Synced models

A synced model uses `Syncable` and declares its synced fields and its sync groups.

```php
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Enums\FieldPolicy;

class Pile extends Model
{
    use HasUlids;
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

The migration adds `deleted_at` when the table lacks it and installs the table's sync trigger, which `protocol/protocol.md` describes under "Triggers write the log at commit". Run `make:sync-fields` again whenever `$sync` or `$syncGroups` changes. It writes a migration only when the trigger is missing or stale, and that migration's `down()` restores the trigger it replaced. The pull and `sync:check` refuse a configured model whose trigger is not current.

## Loading

Each model declares how a client loads it with `#[SyncLoad]`. A model without the attribute loads as `Instant`.

```php
#[SyncLoad(LoadStrategy::Partial, keys: ['pile_id'])]
class PilePhoto extends Model
```

- `GET /sync/bootstrap` streams the rows of every `Instant` model in the user's groups, or in the `groups` the request names, one JSON object per line, and ends with the cursor and the user's groups.
- `POST /sync/load` streams the rows of a `Lazy` model in full, or of a `Lazy`, `Partial` or `OnRequest` model by one of its declared `keys`.

Both run the pull pipes and hold no soft-deleted rows. They read rows in chunks of 1,000 by key, so memory stays flat however many rows match.

## Nudges

After a commit that changes a user's groups or a row in them, `sync:nudge` broadcasts `SyncChanged` to that user's private channel, `offline-sync.user.{id}`, within tens of milliseconds of the commit. The payload is `{"cursor": 15, "groups": ["project:12"]}`: no row data, only the changed groups that the user holds, joined or left. A device that receives it runs a normal pull.

Postgres starts the nudge, so every write path nudges, raw SQL and `psql` included. The sync triggers call `pg_notify('offline_sync', ...)` at commit, and Postgres delivers the notify only after the transaction commits, never on a rollback. `sync:nudge` LISTENs on a connection of its own, reads the changes after the last version it handled from `sync_changes` and `sync_user_groups`, and sends one broadcast for each set of users with the same cursor and groups.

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

### Running `sync:nudge`

Run one `sync:nudge` process per app under a process supervisor, as you would a queue worker or `reverb:start`:

```ini
[program:sync-nudge]
command=php /var/www/app/artisan sync:nudge
autostart=true
autorestart=true
stopsignal=TERM
stopwaitsecs=10
```

It stops on SIGTERM or SIGINT within a second. When it loses the database it reports the error, reconnects every second, and then nudges for every change since the last version it handled, so the notifies missed while it was down are not lost. LISTEN needs a session of its own, so point the database connection at Postgres or a session-mode pooler, not a transaction-mode PgBouncer.

When `sync:nudge` is not running, nothing breaks. Devices still sync after a local save, when the connection comes back and when the app returns to the foreground. Only the nudge is lost: a process that starts fresh begins from the newest version and does not replay the changes made while it was stopped.

## Log retention

`sync:prune`, which the package schedules daily, deletes `sync_changes` rows older than `retention_days` (30 by default) and records the highest version it deleted in `sync_prunes`. A pull whose cursor is below that version gets `reset: true`. Run the scheduler, `php artisan schedule:work` or a cron entry for `schedule:run`, for the prune to happen.

## What gets logged

Postgres writes the log, so every write to a synced table reaches `sync_changes` at commit: `save()`, `saveQuietly()`, `delete()`, `deleteQuietly()`, `Model::insert()`, `upsert()`, query builder `update()` and `delete()`, and raw SQL. No wrapper or helper is needed. A rolled-back transaction logs nothing.

- `TRUNCATE` of a synced table fails, because it would skip the log. Delete the rows instead. A test suite that resets its tables with `TRUNCATE`, such as one that uses `DatabaseTruncation`, can run the reset with `SET session_replication_role = replica`, as this package's tests do.
- `SET CONSTRAINTS ALL IMMEDIATE` is not supported in app code. It fires the sync triggers early, which keeps the log correct but lets writers deadlock. The push endpoint uses it only after its last row lock, to read its own versions before it commits.
- `OfflineSync::transaction()` runs a callback in a transaction that takes the sync lock first. Only a write that draws a version without a synced table needs it, such as the package's own group changes. Inside it, take no row lock on a synced table.

## Database drivers

Everything database-specific about the log sits behind `VitisStudio\OfflineSync\Drivers\SyncDriver`, chosen by the connection's driver name through `OfflineSync::driver()`. `PostgresDriver` is the only driver. A driver owns the shared install SQL, each table's trigger DDL and its state, a stored row's groups, the groups column type and its overlap condition, the version-ordered transaction, and the change feed that wakes `sync:nudge`. The app's writes never call the driver, so the driver alone decides when a change gets its version.

## Tests

The tests need a Postgres 16 database named `sync`. `phpunit.xml` and `testbench.yaml` point at `postgres:postgres@127.0.0.1:5432`, and any `DB_*` environment variable overrides them.

```sh
composer update
vendor/bin/pest
vendor/bin/pint --test
```

The schema test loads `protocol/sql/sync_tables.sql` from the monorepo, so the tests run there and not in the split repo.

## License

MIT.

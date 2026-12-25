# Conformance suite

The conformance suite tests an offline sync server over HTTP. It knows nothing about the framework behind the server. A server conforms to [`protocol/protocol.md`](../protocol/protocol.md) when it passes every scenario.

The suite checks every request it sends and every response it gets against the JSON Schemas in [`protocol/schemas/`](../protocol/schemas/) and [`schemas/`](schemas/). A response that does not match its schema fails the scenario, whatever the scenario asserts next. Run the suite from a checkout of this repository, because it reads the schemas from `../protocol/schemas/`.

## Run the suite against a server

1. Start the server's test build, which exposes the [seeding routes](#seeding-contract). It must serve at least four requests at once, because some scenarios hold one request open while they send others.
2. Install the suite and run the scenarios:

	```sh
	cd conformance
	composer install
	SYNC_BASE_URL=http://127.0.0.1:8000 vendor/bin/pest --testsuite=scenarios
	```

For `laravel-php`, from the repository root with Postgres running:

```sh
export OFFLINE_SYNC_TEST_BUILD=true
php vendor/bin/testbench migrate:fresh
PHP_CLI_SERVER_WORKERS=4 php vendor/bin/testbench serve --port=8000 --no-reload
```

A server that does not have a feature yet lists it in `SYNC_WITHOUT`, comma separated, and the scenarios that need it are skipped. The Rust test build lacks four for now: `hard-deletes`, a synced table without `deleted_at`, `parent-groups`, children that move with their parent, `integer-keys`, a synced table with integer keys and the devices that mint them, and `kept-blocks`, a device that registers again and still owns the ids of its earlier blocks.

`SYNC_BASE_URL` may hold a path, such as `http://127.0.0.1:8000/api`. The suite then calls `http://127.0.0.1:8000/api/sync/pull`.

## Check the suite itself

```sh
vendor/bin/pest --testsuite=self
scripts/check-stubs
```

- `--testsuite=self` runs the suite's HTTP client against a fake server that returns fixed JSON. Each valid pull example in `protocol/examples/` must pass, and each `invalid-` example must fail the schema check.
- `scripts/check-stubs` starts [`stubs/server.php`](stubs/server.php) with `php -S` and runs the scenarios against it. The smoke scenario must pass when the stub serves `pull-response.no-changes.json`, and fail on the schema check when the stub serves `pull-response.invalid-created-list.json`, which lists created rows separately. Every other scenario that is not skipped must fail, because the stub does none of what it checks. Set `STUB_PORT` when port 8765 is taken.

The `Suite` workflow in [`.github/workflows/suite.yml`](../.github/workflows/suite.yml) runs both checks on every pull request, then runs the whole suite against the `laravel-php` test build on Postgres 16.

## Seeding contract

A server's test build exposes eight routes that set up the data for a scenario. A production build must not expose them, and it answers each with 404.

The routes take no authentication. They take and return UTF-8 JSON with `Content-Type: application/json`, as the protocol's endpoints do. A request that breaks this contract gets 422 with a body that matches [`error-response.json`](../protocol/schemas/error-response.json).

### `POST /_sync-test/reset`

The request has no body. The server returns the test build to its empty state.

- It deletes every user and every token.
- It deletes every row of each [fixture table](#fixture-tables).
- It deletes every row of the eight sync tables, `sync_devices` included.
- It restarts `sync_version_seq`, so that the next version is 1.
- It forgets every hold. See [Held seeds](#held-seeds).

The response is 204 with no body. A reset of an empty server is also 204.

### `POST /_sync-test/seed`

The request body matches [`schemas/seed-request.json`](schemas/seed-request.json).

```json
{
	"users": [
		{ "key": "alice", "groups": ["company:1", "project:1"] }
	],
	"records": [
		{ "table": "piles", "id": "01JFZ8T3M6Q2W9D4H7K1N5R8VB", "fields": { "company_id": 1, "project_id": 1, "status": "driven" } },
		{ "table": "piles", "id": "01JFZ8T3M6Q2W9D4H7K1N5R8VC", "fields": { "company_id": 1, "project_id": 1 }, "deleted": true }
	]
}
```

| Field | Meaning |
| --- | --- |
| `users[].key` | A name for the user within the test, such as `alice`. A key must be new since the last reset. |
| `users[].groups` | The groups that the test build's group resolver returns for the user. The server adds `public`, as it does for every user. |
| `records` | Optional. Records to write, in order. |
| `records[].table` | A fixture table. |
| `records[].id` | The record id. |
| `records[].fields` | Field values. A field that is absent takes its default. |
| `records[].deleted` | Optional. When `true`, the server deletes the record after it creates it: a soft delete, or a hard delete for `pile_checks`. |
| `hold` | Optional. A key that matches `^[a-z][a-z0-9_]*$`. The server holds the seed's transaction open before its commit. See [Held seeds](#held-seeds). |

The server writes each record through its normal app write path, as one app write. Each write's trigger therefore takes the advisory lock at commit, gets a new version, writes a `sync_changes` row, and updates `sync_field_versions`. A record with `deleted: true` takes two writes. The seed writes no `sync_user_groups` rows, because the server writes them when it recomputes a user's groups at the start of a pull or a bootstrap.

The server applies the whole seed in one transaction. An unknown table, an unknown field, an id that exists, or a user key that exists gets 422, and the server writes nothing.

The response is 200 with a body that matches [`schemas/seed-response.json`](schemas/seed-response.json).

```json
{
	"users": {
		"alice": { "id": "1", "token": "1|e4c1a0f9" }
	},
	"version": 2
}
```

| Field | Meaning |
| --- | --- |
| `users.<key>.id` | The user's id on the server, as a string. It names the user's nudge channel, `offline-sync.user.{id}`. |
| `users.<key>.token` | A bearer token for the user. |
| `version` | The newest version in `sync_changes` after the seed, or `0` when the table is empty. |

### Held seeds

A scenario that needs a write to commit after a later write sends a seed with a `hold` key. The server runs that seed as a plain app transaction, which takes the sync lock only at commit, through the trigger. It writes the records, then waits before its commit until the hold is released. Only then does it answer the seed request. A hold that is not released within 10 seconds rolls back, and the seed gets 422.

`POST /_sync-test/await` takes a body that matches [`schemas/hold-request.json`](schemas/hold-request.json), such as `{ "hold": "hold_1a2b" }`. It answers 204 once the held seed has written its records, or 422 when that does not happen within 10 seconds. The suite sends the await again when one goes unanswered for a second, so a server can get several awaits for one hold.

`POST /_sync-test/release` takes the same body. It releases the hold and answers 204 at once. The held seed then commits and answers.

Other requests, seeds included, run while a seed is held. A held seed locks only the rows that it writes.

### `POST /_sync-test/device`

The request body matches [`schemas/device-request.json`](schemas/device-request.json), such as `{ "user": "alice", "device": "phone-a" }`. The server registers the device for the user, as an app does at sign-in, with no token. The response is 200 with a body that matches [`schemas/device-response.json`](schemas/device-response.json): the `device_no`, and the `first` and `last` id of its block. A push as that device creates `crew_jobs` records with ids from the block. An unknown user key gets 422.

### `POST /_sync-test/groups`

The request body matches [`schemas/groups-request.json`](schemas/groups-request.json), such as `{ "user": "alice", "groups": ["project:2"] }`. From then on, the test build's group resolver returns these groups for the user, and the server adds `public` as before. The server records the change in `sync_user_groups` when it next recomputes the user's groups, at the start of a pull or a bootstrap. The response is 204. An unknown user key gets 422.

### `POST /_sync-test/age`

The request body matches [`schemas/age-request.json`](schemas/age-request.json), such as `{ "days": 31 }`. The server moves the `created_at` of every `sync_changes` row back by that many days, so that the next prune treats each change as that much older. The response is 204.

### `POST /_sync-test/prune`

The request has no body. The server runs its log prune with a retention of 30 days, as protocol.md's [Log retention](../protocol/protocol.md#log-retention) describes, and answers 204 once the prune has committed.

### Requests as a seeded user

The suite sends every sync request with `Authorization: Bearer <token>`, where `<token>` comes from a seed response. The test build answers a request with no token, or with a token that it does not hold, with 401. A token stops working at the next reset.

The test build serves schema version `1`. A request with any other `schema` gets 409.

### Fixture tables

The test build has four synced models, `piles`, `pile_photos`, `pile_checks` and `crew_jobs`. A row of the first three has a string `id` primary key, a ULID of 26 characters. A `crew_jobs` row has a bigint key, sent as its decimal digits. `piles` and `pile_photos` have a nullable `deleted_at` timestamp, so a delete is a soft delete. `pile_checks` has none, so a delete removes the row.

The `piles` table holds the piles.

| Field | Type | Default | `FieldPolicy` |
| --- | --- | --- | --- |
| `company_id` | integer | none, required | `last_writer_wins` |
| `project_id` | integer | none, required | `last_writer_wins` |
| `status` | string or null | null | `last_writer_wins` |
| `notes` | string or null | null | `last_writer_wins` |
| `hours` | integer or null | null | `reject` |
| `approved` | boolean | `false` | `server_owned` |

- The groups of a pile are `company:<company_id>` and `project:<project_id>`.
- The load strategy is `instant`.
- The model has one push pipe, which passes every write that the user's groups allow. Without a push pipe, the server would refuse every write to the model.

The `pile_photos` table holds the photos of a pile.

| Field | Type | Default | `FieldPolicy` |
| --- | --- | --- | --- |
| `pile_id` | string | none, required | `last_writer_wins` |
| `caption` | string or null | null | `last_writer_wins` |

- The groups of a photo are the groups of its pile, `company:<company_id>` and `project:<project_id>`. A seed writes the pile before its photos.
- The load strategy is `partial`, with the one index key `pile_id`.
- The model has the same push pipe as `piles`.

The `pile_checks` table holds the checks of a pile. It has no `deleted_at`.

| Field | Type | Default | `FieldPolicy` |
| --- | --- | --- | --- |
| `pile_id` | string | none, required | `last_writer_wins` |
| `result` | string or null | null | `last_writer_wins` |

- The groups of a check are the groups of its pile, as for a photo. A seed writes the pile before its checks. When a pile moves to another project, its checks move with it, so a pull lists them in the new project and drops them from the old one.
- The load strategy is `instant`.
- The model has the same push pipe as `piles`.

The `crew_jobs` table holds a crew's jobs. It has integer keys and a nullable `deleted_at`.

| Field | Type | Default | `FieldPolicy` |
| --- | --- | --- | --- |
| `company_id` | integer | none, required | `last_writer_wins` |
| `name` | string or null | null | `last_writer_wins` |

- The groups of a job are `company:<company_id>`.
- The load strategy is `instant`.
- The model has the same push pipe as `piles`. A pushed `create` takes an id only from the pushing device's block.

### Fixture command

The test build has one command, `pile.append_note`, with the payload `{ "pile_id": "<pile id>", "text": "<text>" }`. It appends `text` to the pile's `notes`, so the notes show which commands ran and in what order, and its result is `{ "notes": "<the notes after the append>", "seq": <the command's seq> }`.

- The text `forbidden` fails the authorize step, so the command gets `refused` with `business_rule`.
- The text `refused` is refused after its write, with `business_rule`, and the write rolls back.
- A `pile_id` that is not a string gets `refused` with `validation`, and an id with no pile gets `refused` with `out_of_scope`.

## Layout

| Path | Holds |
| --- | --- |
| `src/SyncClient.php` | The HTTP client. It checks each request and response against its schema. |
| `src/HeldSeed.php` | A seed that the server holds open until the scenario releases it. |
| `src/Stream.php` | A bootstrap or load stream, split into its row lines and its end line. |
| `src/Schemas.php` | The schema check. It maps each schema `$id` to a file in this checkout. |
| `schemas/` | The schemas of the seeding routes. |
| `tests/Scenarios/` | The scenarios, which run against `SYNC_BASE_URL`. |
| `tests/Pest.php` | Helpers that the scenarios share. |
| `tests/Unit/` | The suite's own tests, which run against a fake server. |
| `stubs/server.php` | A stub server for `php -S` that serves one protocol example to every pull. |
| `scripts/check-stubs` | Runs the scenarios against the stub and checks that only the smoke scenario passes. |

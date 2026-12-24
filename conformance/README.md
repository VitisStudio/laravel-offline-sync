# Conformance suite

The conformance suite tests an offline sync server over HTTP. It knows nothing about the framework behind the server. A server conforms to [`protocol/protocol.md`](../protocol/protocol.md) when it passes every scenario.

The suite checks every request it sends and every response it gets against the JSON Schemas in [`protocol/schemas/`](../protocol/schemas/) and [`schemas/`](schemas/). A response that does not match its schema fails the scenario, whatever the scenario asserts next. Run the suite from a checkout of this repository, because it reads the schemas from `../protocol/schemas/`.

## Run the suite against a server

1. Start the server's test build, which exposes the [seeding routes](#seeding-contract).
2. Install the suite and run the scenarios:

	```sh
	cd conformance
	composer install
	SYNC_BASE_URL=http://127.0.0.1:8000 vendor/bin/pest --testsuite=scenarios
	```

`SYNC_BASE_URL` may hold a path, such as `http://127.0.0.1:8000/api`. The suite then calls `http://127.0.0.1:8000/api/sync/pull`.

## Check the suite itself

```sh
vendor/bin/pest --testsuite=self
scripts/check-stubs
```

- `--testsuite=self` runs the suite's HTTP client against a fake server that returns fixed JSON. Each valid pull example in `protocol/examples/` must pass, and each `invalid-` example must fail the schema check.
- `scripts/check-stubs` starts [`stubs/server.php`](stubs/server.php) with `php -S` and runs the scenarios twice. They must pass when the stub serves `pull-response.no-changes.json`. They must fail on the schema check when the stub serves `pull-response.invalid-created-list.json`, which lists created rows separately.

The `Suite` workflow in [`.github/workflows/suite.yml`](../.github/workflows/suite.yml) runs both checks on every pull request.

## Seeding contract

A server's test build exposes two routes that set up the data for a scenario. A production build must not expose them, and it answers both with 404.

Both routes take no authentication. Both take and return UTF-8 JSON with `Content-Type: application/json`, as the protocol's endpoints do. A request that breaks this contract gets 422 with a body that matches [`error-response.json`](../protocol/schemas/error-response.json).

### `POST /_sync-test/reset`

The request has no body. The server returns the test build to its empty state.

- It deletes every user and every token.
- It deletes every row of each [fixture table](#fixture-tables).
- It deletes every row of the five sync tables.
- It restarts `sync_version_seq`, so that the next version is 1.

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
| `records[].deleted` | Optional. When `true`, the server soft-deletes the record after it creates it. |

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

### Requests as a seeded user

The suite sends every sync request with `Authorization: Bearer <token>`, where `<token>` comes from a seed response. The test build answers a request with no token, or with a token that it does not hold, with 401. A token stops working at the next reset.

The test build serves schema version `1`. A request with any other `schema` gets 409.

### Fixture tables

The test build has one synced model, `piles`. Each row has a string `id` primary key and a nullable `deleted_at` timestamp, as the protocol requires of every synced table.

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
- The model has no push pipes.

## Layout

| Path | Holds |
| --- | --- |
| `src/SyncClient.php` | The HTTP client. It checks each request and response against its schema. |
| `src/Schemas.php` | The schema check. It maps each schema `$id` to a file in this checkout. |
| `schemas/` | The schemas of the seeding routes. |
| `tests/Scenarios/` | The scenarios, which run against `SYNC_BASE_URL`. |
| `tests/Unit/` | The suite's own tests, which run against a fake server. |
| `stubs/server.php` | A stub server for `php -S` that serves one protocol example to every pull. |
| `scripts/check-stubs` | Runs the scenarios against the stub, once to pass and once to fail. |

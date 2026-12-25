# Offline sync protocol

Protocol version 1. This document is the source of truth for every server and client of offline sync. A behaviour that is not in this document is not part of the protocol.

The JSON Schemas in [`schemas/`](schemas/) describe every request and response. The payloads in [`examples/`](examples/) are valid against those schemas, and [`scripts/validate-examples`](scripts/validate-examples) checks them. The DDL for the sync tables is in [`sql/sync_tables.sql`](sql/sync_tables.sql).

The format is modelled on the WatermelonDB sync format, but it is not compatible with it.

## Conventions

| Item | Rule |
| --- | --- |
| Encoding | Request and response bodies are UTF-8 JSON with `Content-Type: application/json`. Streamed responses use `Content-Type: application/x-ndjson`. |
| Record id | A string of 1 to 255 characters. The client chooses the id of a record that it creates. Use a ULID, or for a table with integer keys an id from the device's block. See [Integer keys](#integer-keys). |
| Table name, field name | Lowercase ASCII that matches `^[a-z][a-z0-9_]*$`. A table name is the server's table name. |
| Version | A non-negative JSON integer no greater than 2^53 - 1. All versions come from one global counter: the Postgres sequence `sync_version_seq`, or the one row of `sync_sequence` on MySQL. |
| Cursor | A version. A client with cursor `N` has every change up to and including version `N` in its groups. A client that has never synced has cursor `0`. |
| Group key | A non-empty string with no comma and no whitespace, by convention `<kind>:<id>`, such as `project:12`. |
| Schema version | A positive integer that names the version of the app's synced models. Every request sends it as the `schema` query parameter. |
| Auth | The app chooses the HTTP middleware that authenticates a request. Every request acts as one user. |
| Device id | A string that the client generates once and keeps. A push sends it as `device`. A device that registers is bound to the token it signs in with. |

### Status codes

A request fails as a whole only for the reasons in this table. A refused field, record, or command is not a failure, and the response is 2xx. The body of a failed request matches [`error-response.json`](schemas/error-response.json).

| Status | Cause | Client action |
| --- | --- | --- |
| 401 | The request is not authenticated. | Pause sync until the user signs in. |
| 403 | A push names a device other than the one its token is bound to. | Sign in again, which registers the device. |
| 409 | The server does not support the `schema` version. | Stop sync until the app updates. |
| 422 | The request does not match its schema, or a value is not a wire value of its enum. | Report a client bug. |
| 5xx, timeout | Infrastructure error, such as a database outage. | Retry with backoff. |

## Endpoints

| Method and path | Request | Response |
| --- | --- | --- |
| `GET /sync/pull` | [`pull-request.json`](schemas/pull-request.json), query parameters | [`pull-response.json`](schemas/pull-response.json) |
| `POST /sync/push` | `schema` query parameter, body [`push-request.json`](schemas/push-request.json) | [`push-response.json`](schemas/push-response.json) |
| `GET /sync/bootstrap` | [`bootstrap-request.json`](schemas/bootstrap-request.json), query parameters | Stream of [`stream-line.json`](schemas/stream-line.json) lines |
| `POST /sync/load` | `schema` query parameter, body [`load-request.json`](schemas/load-request.json) | Stream of [`stream-line.json`](schemas/stream-line.json) lines |

A schema for query parameters describes them as an object of strings, because every query value is a string.

### Rows

Pull, bootstrap, and load responses carry rows. A row is a JSON object with the record's fields and two server-owned keys.

| Key | Value |
| --- | --- |
| `id` | The record id. |
| `_field_versions` | An object that maps each field name to the version that last wrote the field. A field that is missing from the object has version `0`. |
| `_groups` | The sync groups of the record, at least one. |
| Any other key | The value of that field. A row carries every synced field of the record. |

### `GET /sync/pull`

A pull returns every change after the cursor in the user's sync groups.

```json
GET /sync/pull?cursor=12&schema=3

{
	"cursor": 14,
	"reset": false,
	"groups": { "joined": ["crew:3"], "left": ["project:9"] },
	"changes": {
		"piles": {
			"upserted": [
				{ "id": "01JFZ8T3M6Q2W9D4H7K1N5R8VB", "status": "driven", "notes": "Refusal at 30 ft", "hours": 6, "_field_versions": { "status": 13, "notes": 12, "hours": 14 }, "_groups": ["company:7", "project:12"] }
			],
			"deleted": ["01JFZ8T3M6Q2W9D4H7K1N5R8VC"]
		}
	}
}
```

| Field | Meaning |
| --- | --- |
| `cursor` | The client's next cursor. |
| `reset` | `true` when the server cannot serve the cursor. See [Reset](#reset). |
| `groups.joined` | Groups that the user joined after the request cursor. |
| `groups.left` | Groups that the user left after the request cursor. |
| `changes` | An object keyed by table name. A table with no changes is absent. |
| `changes.<table>.upserted` | Rows that were created or changed after the cursor, together. There is no separate list of created rows. |
| `changes.<table>.deleted` | Ids of records that were deleted after the cursor, or that the user can no longer see. |

The server follows these rules for a pull.

1. The server recomputes the user's groups before it reads changes. See [Sync groups](#sync-groups).
2. The server reads the change list, the cursor, the reset check, and the joined and left groups in one SQL statement. See [The cursor never skips a change](#the-cursor-never-skips-a-change).
3. The server lists a change only when the change's groups overlap the user's current groups.
4. The server loads each listed record through the user's groups and the pull pipes. A record that the user can see goes in `upserted` with its current values. A record that is deleted, or that the user can no longer see, goes in `deleted`.
5. A record id appears at most once per table, in `upserted` or in `deleted`.
6. When `reset` is `true`, `changes` is `{}`, and `groups.joined` and `groups.left` are empty.

### `POST /sync/push`

A push sends each changed field with its base version, and each command with its device sequence number.

```json
POST /sync/push?schema=3

{
	"cursor": 14,
	"device": "01JFZ8RZ5X3E8M0G2A6C9T4Y1P",
	"changes": [
		{ "table": "piles", "id": "01JFZ8T3M6Q2W9D4H7K1N5R8VB", "op": "update", "fields": { "notes": { "value": "Refusal at 28 ft", "base": 12 }, "hours": { "value": 7, "base": 12 } } }
	],
	"commands": [
		{ "id": "01JFZ8V1B4N7Q0S3U6W9Y2A5C8", "seq": 3, "name": "crew.punch", "payload": { "crew_member_ids": ["41", "42"], "type": "in" } }
	]
}
```

| Field | Meaning |
| --- | --- |
| `cursor` | The client's cursor. The server does not use it to decide an outcome. |
| `device` | The device id. |
| `changes` | One entry for each changed record, in any order. A push holds at most one change for each table and id. |
| `changes[].op` | A `ChangeOperation` wire value. |
| `changes[].fields` | For `create`, each field maps to `{ "value" }`. For `update`, each field maps to `{ "value", "base" }`, where `base` is the field's version when the edit began. A `delete` has no `fields`. |
| `commands` | Commands to run. See [Commands](#commands). |

The response has one result for each change and one for each command, in request order.

```json
{
	"changes": [
		{ "table": "piles", "id": "01JFZ8T3M6Q2W9D4H7K1N5R8VB", "fields": {
			"notes": { "outcome": "applied", "version": 15 },
			"hours": { "outcome": "rejected", "reason": "field_conflict", "server_value": 8, "server_version": 14 }
		} }
	],
	"commands": [
		{ "id": "01JFZ8V1B4N7Q0S3U6W9Y2A5C8", "status": "done", "result": { "punched": 2 } }
	]
}
```

A change result has one of two shapes.

- A field result has `fields`, which maps each pushed field to its outcome. A `create` or an `update` that passed the record checks gets a field result.
- A record result has `outcome` and, for a refusal, `reason`. A `delete` gets a record result. A `create` or an `update` that fails a record check also gets a record result.

[Outcomes and refusals](#outcomes-and-refusals) lists every result.

The server writes every change, its `sync_changes` row, its `sync_field_versions` rows, and its `sync_mutations` rows in one transaction. The commands run in the same transaction. A push therefore commits all of its outcomes, or it fails as a whole with a 5xx status.

The server handles each change in this order.

1. Look up the change's record result key in `sync_mutations`, among the pushing user's outcomes. When the key exists, return the stored record result and write nothing. See [Resends](#resends).
2. Refuse with `validation`, before reading the record, a `create` or `delete` of a command-only table, an id of an integer-keyed table that is not a decimal integer, and a `create` of an integer-keyed table whose id is not in the pushing device's block. See [Integer keys](#integer-keys).
3. Load the record through the user's groups and the pull pipes, with `FOR UPDATE`. Include soft-deleted records. For a `create`, compute the groups of the pushed record. A record that exists but that the user cannot see, an `update` or `delete` of a record that never existed or whose last groups in `sync_record_groups` share none with the user's, and a `create` outside the user's groups get `out_of_scope`. The server never writes such a record.
4. A record is deleted on the server when it is soft-deleted in a table that does not sync `deleted_at` (see [Sync tables](#sync-tables)), or when its row is gone and its last groups in `sync_record_groups` share one with the user's. An `update` of such a record gets `deleted_on_server`. A `delete` of it gets `applied` and writes nothing.
5. A `create` whose id already exists gets `validation`.
6. Run the push pipes. A pipe can refuse the record with `business_rule`, change a pushed value, or pass the record on. A record refused by a pipe gets `server_fields` with the current value and version of each pushed field.
7. Merge each field. See [Field merging](#field-merging).
8. Persist the record, write one `sync_changes` row, update `sync_field_versions`, and store each outcome in `sync_mutations`.

### `GET /sync/bootstrap`

A bootstrap streams the starting rows of the `Instant` models in the requested groups.

```
GET /sync/bootstrap?groups=project:12&schema=3

{"table":"piles","row":{"id":"01JFZ8T3M6Q2W9D4H7K1N5R8VB","status":"driven","_field_versions":{"status":13},"_groups":["company:7","project:12"]}}
{"table":"installs","row":{"id":"01JFZ8W6E2H5K8M1P4R7T0V3X6","name":"Riverside","_field_versions":{"name":4},"_groups":["company:7","project:12"]}}
{"cursor":14,"groups":["company:7","crew:3","project:12"]}
```

| Parameter | Meaning |
| --- | --- |
| `groups` | Optional. A comma-separated list of group keys. When it is absent, the server bootstraps all of the user's groups. The server streams only groups that the user holds and ignores the rest. |
| `schema` | The schema version. |

The server recomputes the user's groups first. It reads the cursor of the end line before it reads the first row, with the same rule as a pull. A row can then hold a write that is newer than the cursor, and the next pull sends that write again, which is harmless. The stream holds no soft-deleted records, but for those of a table that syncs `deleted_at`.

### `POST /sync/load`

A load streams rows of `Lazy`, `Partial`, and `OnRequest` models on demand.

```json
POST /sync/load?schema=3

{ "requests": [ { "table": "pile_photos", "key": "pile_id", "value": "01JFZ8T3M6Q2W9D4H7K1N5R8VB" }, { "table": "equipment" } ] }
```

| Field | Meaning |
| --- | --- |
| `requests[].table` | The table to load. |
| `requests[].key` | An index key that the model declares, such as `pile_id`. Omit `key` and `value` to load a `Lazy` model in full. |
| `requests[].value` | The value of the index key, a string or an integer. |

The response streams in the same line format as a bootstrap. It holds the matching rows in the user's groups, after the pull pipes, with no soft-deleted records but for those of a table that syncs `deleted_at`. A request for a table that is not synced, for an `Instant` model, for a key that the model does not declare, or for a `partial` or `on_request` model without a key, gets 422. The server checks the whole request before the first line, so a refused request never starts a stream.

### Streamed responses

A bootstrap and a load stream one JSON object per line, each followed by `\n`. Each line matches [`stream-line.json`](schemas/stream-line.json).

| Line | Shape | Count |
| --- | --- | --- |
| Row line | `{ "table", "row" }` | Zero or more, in any order |
| End line | `{ "cursor", "groups" }`, where `groups` is the user's current groups | Exactly one, the last line |

A stream without an end line is incomplete, and the client discards it. The client uses the end line as follows.

- After the first bootstrap, or after a bootstrap that follows a reset, the client stores the end line's cursor and groups.
- After a bootstrap for a joined group, or after a load, the client keeps its own cursor.
- After a load, the client records each requested key in `sync_loaded_keys`.

## Field merging

The server keeps the version that last wrote each field in `sync_field_versions`. The `_field_versions` key of a row is built from that table. For each pushed field of an `update`, the server compares the field's base version with its current version.

| Comparison | Result |
| --- | --- |
| Base equals current | Nobody else wrote the field. The server writes it, and the outcome is `applied`. |
| Base is lower than current | Someone else wrote the field after the edit began. The field's policy decides. |
| Base is higher than current | The client sent a version that the server never gave out. The outcome is `rejected` with `validation`. |

| Policy | Write with no conflict | Same-field conflict | Use for |
| --- | --- | --- | --- |
| `last_writer_wins` | `applied` | The push wins. The outcome is `merged`, and the `sync_mutations` row records the overwrite. | Notes, labels, most data |
| `reject` | `applied` | The server keeps its value. The outcome is `rejected` with `field_conflict`, the server's value, and its version. | Money, hours, signed-off data |
| `counter` | `overridden` | `overridden` | Quantities and tallies, which change only through commands |
| `server_owned` | `overridden` | `overridden` | Computed values and approval status |

These rules apply to every field.

- A field whose outcome key is already in `sync_mutations` for the pushing user gets the stored result, and the server does not write it again.
- An `overridden` field keeps the server's value. The server still gives the field a new version and writes a `sync_changes` row, so the next pull corrects the device.
- A push pipe that changes a pushed value makes that field `overridden`, with the pipe's value.
- A field that is not in the model's sync map, or that fails validation, gets `rejected` with `validation`.
- Each field outcome stands alone. A `reject` conflict on one field does not refuse the other fields of the record.
- A `create` has no base versions. Its fields are `applied`, `overridden`, or `rejected` with `validation`.
- One written record gets one new version. Every field that the change writes, including `overridden` fields, gets that version.
- A change in which every field is `rejected` writes nothing.
- No decision uses a device clock.

## Outcomes and refusals

### Field results

| Outcome | Reason | Keys | Example |
| --- | --- | --- | --- |
| `applied` | | `version` | [`push-response.applied.json`](examples/push-response.applied.json) |
| `merged` | | `version` | [`push-response.merged.json`](examples/push-response.merged.json) |
| `overridden` | | `version`, `server_value` | [`push-response.overridden.json`](examples/push-response.overridden.json) |
| `rejected` | `field_conflict` | `server_value`, `server_version`, optional `message` | [`push-response.rejected-field-conflict.json`](examples/push-response.rejected-field-conflict.json) |
| `rejected` | `validation` | optional `server_value`, `server_version`, `message` | [`push-response.rejected-validation.json`](examples/push-response.rejected-validation.json) |

### Record results

| Outcome | Reason | Keys | Example |
| --- | --- | --- | --- |
| `applied` | | | [`push-response.record-applied.json`](examples/push-response.record-applied.json) |
| `rejected` | `business_rule` | optional `server_fields`, `message` | [`push-response.rejected-business-rule.json`](examples/push-response.rejected-business-rule.json) |
| `rejected` | `validation` | optional `server_fields`, `message` | [`push-response.rejected-record-validation.json`](examples/push-response.rejected-record-validation.json) |
| `rejected` | `deleted_on_server` | optional `message` | [`push-response.rejected-deleted-on-server.json`](examples/push-response.rejected-deleted-on-server.json) |
| `rejected` | `out_of_scope` | optional `message` | [`push-response.rejected-out-of-scope.json`](examples/push-response.rejected-out-of-scope.json) |

`server_fields` maps each pushed field to `{ "value", "version" }`. An `out_of_scope` result never carries a value, so a refusal does not show a record that the user cannot see.

### Resends

Every outcome has an outcome key. The server stores each outcome in `sync_mutations` under its key and the user who pushed it, and a unique index on both makes the store idempotent.

| Result | Key |
| --- | --- |
| Field result | Table, record id, `op`, field, base version, and value hash |
| Record result of a `create` or `update` | Table, record id, `op`, and the hash of the change's whole `fields` object. `field` and `base` are null. |
| Record result of a `delete` | Table, record id, and `op`. `field`, `base`, and `value_hash` are null. |

A stored outcome answers only a resend from the user who pushed it. The same change from another user is judged on its own, starting with the scope check, so a user never learns another user's outcome, or that a record outside their groups exists.

The value hash is the lowercase hex SHA-256 of the value encoded as JSON, with object keys sorted and no whitespace. A server compares only hashes that it wrote, so the encoding must be stable within one server.

A resend of a change gets the stored result and changes nothing. That holds after a lost response, and after a refusal. A refused change stays refused until the user resolves it in the app. To keep their value, the user makes a new edit from the server's current version. To discard the change, the client takes the server's value.

The server keeps `sync_mutations` rows for at least the log retention.

## Commands

A command is a business action, such as a crew punch or an approval. The server stores each command in the create-only `sync_commands` table.

| Field | Meaning |
| --- | --- |
| `id` | The command id. The client chooses it. |
| `seq` | The command's sequence number on its device. The first command from a device has `seq` 1, and each later command adds 1. |
| `name` | The command name, such as `crew.punch`. |
| `payload` | A JSON object. The command defines its shape. |

The server follows these rules for commands.

1. The server runs commands after the changes of the same push.
2. The server runs the commands from one device in `seq` order. A command runs only when every lower `seq` from its device is `done` or `refused`. Until then, the command is `pending`.
3. Running a command means its authorize step, then its handle step. A refusal in either step gives `refused` with a reason. A successful handle step gives `done` with the handler's `result`.
4. A command id that the server already holds changes nothing. The server returns the stored status.
5. The client sends every `pending` command again on each push, until the command is `done` or `refused`.
6. An unknown command name gives `refused` with `validation`.
7. A command waits behind a missing lower `seq` until the device sends it. The server never skips a `seq`, because a later command may depend on the effect of an earlier one.
8. A command id that another user holds, and a new id with a `seq` that the device already used, get `refused` and are not stored.
9. The server writes the status, reason, message, and result onto the command's `sync_commands` row. The row's trigger logs it in the group `_user:<user id>` of the user who sent it, so the user's pulls list it under the table `sync_commands`, with the fields `seq`, `name`, `payload`, `status`, `reason`, `message`, and `result`.

| Status | Keys | Example |
| --- | --- | --- |
| `pending` | | [`push-response.commands.json`](examples/push-response.commands.json) |
| `done` | `result` | [`push-response.commands.json`](examples/push-response.commands.json) |
| `refused` | `reason`, optional `message` | [`push-response.commands.json`](examples/push-response.commands.json) |

A refused command has the reason `business_rule`, `validation`, `deleted_on_server`, or `out_of_scope`.

## Integer keys

A table can keep the integer keys of an existing app. Its ids are positive decimal integers, sent as strings like every record id, such as `"42"`. The ids below 2^50 belong to the server. Above them, each registered device owns a block of 2^24 ids, from which it mints the ids of the records it creates offline.

| Rule | Detail |
| --- | --- |
| Registration | The app registers a device when it signs in, through `OfflineSync::registerDevice($user, $device, $token)`, and returns its `device_no`. A device that registers again gets a new `device_no`, never an earlier one, and keeps its earlier ones. |
| Block | Device `d` owns the ids from `2^50 + d * 2^24` to `2^50 + (d + 1) * 2^24 - 1`. Its counter of ids handed out never moves back. |
| Last device | Registration refuses a `device_no` above 469,762,047, so every id stays below 2^53 and a JSON number holds it exactly. |
| Server ids | The server's own ids stop at 2^50 - 1. On Postgres the key's sequence has that `MAXVALUE`. MySQL raises `AUTO_INCREMENT` past every id inserted, so the first minted id would move the table's next ids into device space. On MySQL a `BEFORE INSERT` trigger takes each id that an insert leaves out from a key table of its own, `<table>_sync_keys`, and refuses one past the cap. `sync:install` installs either for every integer-keyed synced model, and a pull or push fails closed while one lacks it. |
| Pushed create | The id must lie in a block that the user's device that pushes it registered under, its current one or an earlier one, or the change gets `validation`. A create minted before the device signed in again still applies. |
| Token | A device that registers with a token is bound to it. A push as that device with another token, or without one, and a push with that token as another device, fail with 403. |

A table can also be command-only. Devices create and delete its records only through [commands](#commands), so a pushed `create` or `delete` of one of its records gets `validation`. A pushed `update` is merged as usual. `laravel-php` marks such a model with `#[CommandOnly]`.

## Sync groups

Every synced record belongs to one or more sync groups. The model computes them from the record's fields, for example a pile's company and project.

- An app supplies a group resolver that returns the groups a user may see.
- The reserved group `public` holds the records of models that are configured as public. Every user holds `public`.
- The reserved group `_user:<user id>` holds the user's own `sync_commands` rows. Every user holds their own. A group key that starts with `_` is the server's, and a group resolver never returns one.
- Every `sync_changes` row stores the groups of the record that it changed. A record that moves to another group logs two rows in this order: one with its old groups, so the clients that held it list it, then one with its new groups. A record's newest row therefore always holds its current groups.
- The server stores each user's groups in `sync_user_groups`, one row for each user and group.

The server recomputes a user's groups at the start of each pull and each bootstrap, and when the app reports a change in the user's access. When the resolver's answer differs from the stored rows, the server writes the difference in a transaction that takes the advisory lock first.

- A new group gets a row with `joined_version` set to the next value of `sync_version_seq`.
- A group that the user left gets `left_version` set to the next value of `sync_version_seq`.
- A group that the user joins again gets a new `joined_version`, and `left_version` returns to null.

A pull reports a group in `groups.joined` when `left_version` is null and `joined_version` is higher than the request cursor. It reports a group in `groups.left` when `left_version` is higher than the request cursor. A lost response therefore loses no group change, because the next pull with the same cursor reports it again.

### Load strategies

Each model declares how it loads, with a `LoadStrategy` case.

| Wire value | Loads | Example |
| --- | --- | --- |
| `instant` | In the bootstrap | Installs, piles, and crews for the user's groups |
| `lazy` | In full, through a load, the first time a screen needs it | The company's equipment list |
| `partial` | The rows that match an index key, through a load, on demand | The photos of one pile |
| `on_request` | Through a load, only when the user asks | The edit history of a pile |

A pull still sends every change in the user's groups. The client applies a change to a `partial` or `on_request` model only when it holds that row or has loaded its index key. It ignores the other changes.

### Nudges

After a change commits, the server finds the users whose current groups overlap the change's groups. It broadcasts the event `SyncChanged` to each user's private channel, `offline-sync.user.{id}`. A change to a user's own groups also nudges that user. The payload matches [`sync-changed.json`](schemas/sync-changed.json) and carries no row data.

```json
{ "cursor": 15, "groups": ["project:12"] }
```

A device that receives the event runs a normal pull.

MySQL has no notify, so a listener on MySQL polls: it stamps, then compares the newest version of `sync_changes` and `sync_user_groups` with the last one it handled.

In the Postgres DDL, `sync_log_change` and a trigger on `sync_user_groups` call `pg_notify('offline_sync', ...)`, so every commit that logs a change or changes a user's groups wakes a server's listener, whatever made the write. The payload is the transaction id, so a transaction notifies once, and a listener reads the versions and groups from the tables. A rolled-back transaction notifies no one.

## The cursor never skips a change

A database sequence gives out numbers before a transaction commits. When a write takes version 101 and commits after a pull has already seen version 102, a cursor at 102 skips version 101. Two rules prevent the skip.

### Triggers write the log at commit

The database writes the log, not the app. Each synced table has a trigger that fires for every row that an `INSERT`, `UPDATE`, or `DELETE` writes, whatever made the write: the app's models, a bulk query, an upsert, a migration, or SQL typed by hand. No write to a synced table can skip `sync_changes`.

The trigger is a deferred constraint trigger, so it runs at commit, after the transaction has taken every row lock it will take. Its function runs this statement first, and only then draws the version from `sync_version_seq`:

```sql
SELECT pg_advisory_xact_lock(8027216031979037473);
```

The key `8027216031979037473` is the ASCII bytes of `offsync!` read as a big-endian signed 64-bit integer. The lock is held from the first synced row's trigger to the end of the commit, so commits that wrote synced rows draw versions one at a time, and version order equals commit order. A transaction that rolls back never reaches its triggers, so it logs nothing and draws no version.

A transaction that takes a version without a synced table, such as a change to a user's groups, runs the lock statement as its first statement and then calls `nextval('sync_version_seq')`. It must take no row lock on a synced table, because a committing writer holds those row locks while it waits for the sync lock.

The shared functions live in [`sql/sync_tables.sql`](sql/sync_tables.sql).

- `sync_log_change(table, record_id, op, groups, fields)` takes the lock, appends one `sync_changes` row, and sets each listed field's `sync_field_versions` row to the new version. It drops a null group and keeps a repeated group once. A row with no groups fails the commit.
- `sync_log_update(table, record_id, was_deleted, is_deleted, old_groups, new_groups, fields)` logs an update. Setting `deleted_at` logs a `delete`. A table without `deleted_at`, or one that syncs it as a field, passes `false` for both flags. A moved row logs its old groups first, as described in Sync groups. An update that changes no synced field, no group, and not `deleted_at`, such as a touch of `updated_at`, logs nothing.
- `sync_refuse_truncate()` refuses `TRUNCATE` on a synced table, because `TRUNCATE` fires no row trigger.

Each synced table gets two functions and two triggers, which a server generates from the model's synced fields and groups. For a `piles` table with groups `company:<company_id>` and `project:<project_id>`:

```sql
CREATE FUNCTION piles_sync_groups(new piles) RETURNS text[] LANGUAGE sql STABLE AS $$
SELECT ARRAY['company:' || new.company_id, 'project:' || new.project_id]::text[]
$$;

CREATE FUNCTION piles_sync_log() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change('piles', NEW.id::text, 'create', piles_sync_groups(NEW), ARRAY['project_id', 'status']::text[]);
	ELSIF TG_OP = 'DELETE' THEN
		PERFORM sync_log_change('piles', OLD.id::text, 'delete', piles_sync_groups(OLD), '{}');
	ELSE
		PERFORM sync_log_update('piles', NEW.id::text, OLD.deleted_at IS NOT NULL, NEW.deleted_at IS NOT NULL,
			piles_sync_groups(OLD), piles_sync_groups(NEW), array_remove(ARRAY[
				CASE WHEN NEW.project_id IS DISTINCT FROM OLD.project_id THEN 'project_id' END,
				CASE WHEN NEW.status IS DISTINCT FROM OLD.status THEN 'status' END
			]::text[], NULL));
	END IF;

	RETURN NULL;
END
$$;

CREATE CONSTRAINT TRIGGER piles_sync AFTER INSERT OR UPDATE OR DELETE ON piles
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION piles_sync_log();

CREATE TRIGGER piles_sync_truncate BEFORE TRUNCATE ON piles FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();
```

A group may also be a SQL expression over `NEW`, for a record that reaches its group only through a parent, such as `'project:' || (SELECT project_id FROM installs WHERE id = NEW.install_id)`.

Each `sync_changes` row stores the `pg_current_xact_id()` of the transaction that wrote it in `xact_id`. A push handler reads its own versions back by that id. It does that inside its own transaction: after its last write to a synced table it runs `SET CONSTRAINTS ALL IMMEDIATE`, which fires the queued triggers and takes the sync lock, then reads its versions and stores its outcomes in `sync_mutations` before it commits. This is safe because the push takes no row lock on a synced table after that point.

Two things defeat the design, and a server does not support them:

- `SET CONSTRAINTS ALL IMMEDIATE`, or the same for a sync trigger, fires the triggers at the end of each statement. Version order still equals commit order, but a transaction that then takes more row locks holds the sync lock while it waits, so writers can deadlock, and Postgres aborts one of them. App code must not do this. The push handler does it only after its last row lock, as described above.
- `session_replication_role = replica`, or `ALTER TABLE ... DISABLE TRIGGER`, turns the triggers off, so writes skip the log. Use them only to restore a database or reset a test one.

### MySQL numbers committed changes

MySQL has no deferred trigger and no lock that ends with the commit. On MySQL, the order comes after the commit instead. [`sql/mysql/sync_tables.sql`](sql/mysql/sync_tables.sql) holds the MySQL 8.0.17 DDL.

- Each synced table has three `AFTER INSERT`, `AFTER UPDATE` and `AFTER DELETE` row triggers. Each makes one `CALL` to `sync_log_change` or `sync_log_update`, which append a `sync_changes` row with a null `version` and the changed fields in `fields`. They keep the Postgres rules for null and repeated groups, moved rows, deletes and updates that change nothing. A row with no groups fails the write with SQLSTATE `23000`.
- A stamper numbers the changes. In a `READ COMMITTED` transaction it locks the one row of `sync_sequence` (`SELECT ... FOR UPDATE`), reads the changes with a null version in `id` order with `FOR UPDATE SKIP LOCKED`, draws that many versions from `sync_sequence`, sets each change's `version`, sets each listed field's `sync_field_versions` row, and commits. An uncommitted change holds the row lock of its insert, so `SKIP LOCKED` leaves it for a later stamp. Stamps commit one at a time, so version order is commit order, and a change gets a version only after it has committed.
- A server stamps before every pull, bootstrap and load, and often enough that writes from every path get their versions. `laravel-php` also stamps after each Eloquent write commits, from its nudge listener's polls, and every minute.
- A push stamps after its row lock and before it reads field versions, so a write that committed before the lock but has no version yet still conflicts. After its last write it takes the `sync_sequence` lock in its own transaction, holds it to the commit, stamps, and reads its own versions by the id it set in `@offline_sync_push`, which the triggers copy into `push_id`.
- A transaction that takes a version without a synced table locks `sync_sequence` first and draws from it.
- MySQL has no `TRUNCATE` trigger, so nothing refuses a `TRUNCATE` of a synced table, and it skips the log.

### A pull reads in one statement

A pull reads its change list, its cursor, the reset check, and the user's joined and left groups in one SQL statement. One statement sees one snapshot at any isolation level, so the cursor never passes a change that the pull did not list. The protocol never relies on a transaction isolation level.

The cursor is the highest of the newest `sync_changes` version, the newest `joined_version` or `left_version` of the user, and the prune watermark (see [Log retention](#log-retention)). A pull that sees no new change in the user's groups still moves the cursor to the newest version.

This statement meets the rule. `$1` is the request cursor and `$2` is the user id.

```sql
WITH bounds AS (
	SELECT
		(SELECT max(version) FROM sync_changes) AS newest,
		(SELECT coalesce(max(pruned_through), 0) FROM sync_prunes) AS pruned
), user_groups AS (
	SELECT
		coalesce(max(greatest(joined_version, left_version)), 0) AS newest,
		coalesce(array_agg(group_key) FILTER (WHERE left_version IS NULL), '{}') AS current_groups,
		coalesce(array_agg(group_key) FILTER (WHERE left_version IS NULL AND joined_version > $1), '{}') AS joined,
		coalesce(array_agg(group_key) FILTER (WHERE left_version > $1), '{}') AS left_groups
	FROM sync_user_groups
	WHERE user_id = $2
), head AS (
	SELECT greatest(coalesce(b.newest, 0), g.newest, b.pruned) AS cursor, b.pruned, g.*
	FROM bounds b CROSS JOIN user_groups g
), listed AS (
	SELECT c.table_name, c.record_id, max(c.version) AS version
	FROM sync_changes c, user_groups g
	WHERE c.version > $1 AND c.groups && g.current_groups
	GROUP BY c.table_name, c.record_id
)
SELECT
	h.cursor,
	$1 > h.cursor OR $1 < h.pruned AS reset,
	h.joined, h.left_groups,
	l.table_name, l.record_id,
	(
		SELECT c.groups FROM sync_changes c
		WHERE c.table_name = l.table_name AND c.record_id = l.record_id
		ORDER BY c.version DESC LIMIT 1
	) AS record_groups
FROM head h
LEFT JOIN listed l ON true
ORDER BY l.version;
```

A record's groups come from its newest `sync_changes` row, which the index on `(table_name, record_id, version)` finds in one probe, so a pull from far back never scans the whole log.

The pull then loads the listed records. A record may already hold a newer write. The next pull sends that write again, which is harmless.

### Reset

A pull gets `reset: true` in either case.

- The cursor is higher than the newest version that the server could have given this user. This happens after a database restore.
- A version above the cursor was pruned. The check is `cursor < watermark`, where the watermark is the highest `pruned_through` in `sync_prunes`, or `0` before the first prune. A gap in the sequence, or a version that went to a group change, never causes a reset.

After a reset, the client bootstraps again, loads its loaded keys again, and keeps its unsent changes. A full reset is needed only after a schema change or when the cursor is older than the retention. A change in the user's groups never needs a reset.

## Log retention

- The server keeps `sync_changes` rows for 30 days by default. A daily prune deletes older rows.
- A prune finds the highest version among the rows older than the retention, deletes every row up to and including that version, and records it as `pruned_through` in `sync_prunes`, in one transaction. The log then holds every change above the watermark.
- A prune that finds no row older than the retention changes nothing.
- The prune may delete `sync_user_groups` rows whose `left_version` is at or below the watermark, because a cursor that may still see that change resets.
- Field versions live in `sync_field_versions`, which the prune does not touch. Pruning loses nothing that a merge needs.

## Client rules

A client that pulls before it pushes, and keeps its own unsent values through a pull, defeats any check that the server makes alone. Every client therefore follows three rules.

1. A pull, a bootstrap, or a load never moves the base version of an unsent field. The base version is the version that the field had when the edit began.
2. A server delete of a record with unsent local edits is held back. The record stays on the device. Its push gets `deleted_on_server` or `out_of_scope`, and the user restores or discards the record.
3. The client stores the reason for each refusal, so the screen can show it.

For a left group, the client deletes the local rows whose `_groups` hold only groups that it left. Rows with unsent changes stay on the device. Their push gets `out_of_scope`, and the user sees the refusal.

## Schema export

A server exports its synced tables and commands as one JSON document that matches [`sync-schema.json`](schemas/sync-schema.json), so a client can build its local tables without reading the server's code. `laravel-php` prints it with `php artisan sync:schema`.

| Field | Meaning |
| --- | --- |
| `schema` | The schema version that each request sends as `schema`. |
| `tables.<table>.key` | The table's primary key column. |
| `tables.<table>.fields` | Each synced field, with its `FieldPolicy` wire value. |
| `tables.<table>.load` | The table's `LoadStrategy` wire value, and the index keys a load may ask for its rows by. |
| `commands` | The name of each command the server accepts. |

## Sync tables

The protocol fixes these tables, so every server creates the same ones. [`sql/sync_tables.sql`](sql/sync_tables.sql) holds the Postgres 16 DDL, and [`sql/mysql/sync_tables.sql`](sql/mysql/sync_tables.sql) the MySQL 8.0.17 DDL. Version 1 supports Postgres and MySQL 8.0.17 or later as the server database. MariaDB has no multi-valued index, so it is not supported.

On MySQL, `sync_changes` has an `id` in insert order as its key, a nullable unique `version`, and its groups in a JSON column under a multi-valued index. `sync_mutations` keys its outcome on one hashed column, because a MySQL unique index treats nulls as distinct. `sync_record_groups` holds its groups as JSON under a multi-valued index too. A ninth table, `sync_sequence`, holds the counter and is the sync lock. Key columns use `utf8mb4_bin`, so they compare byte for byte, as Postgres `text` does.

| Table | Holds | Key |
| --- | --- | --- |
| `sync_changes` | The version log. One row for each written record, with the record's groups in a `text[]` column under a GIN index, and the writing transaction's id in `xact_id`. An index on `(table_name, record_id, version)` finds a record's newest row. | `version`, from `sync_version_seq` |
| `sync_field_versions` | The version that last wrote each field of each record. | `table_name`, `record_id`, `field` |
| `sync_mutations` | Every outcome, with its result as sent on the wire. | Unique index on the outcome key and the user, `NULLS NOT DISTINCT` |
| `sync_commands` | Commands, their status, and their results. | `id`, and unique `device_id`, `seq` |
| `sync_user_groups` | Each user's groups, with the version at which the user joined or left each group. | `user_id`, `group_key` |
| `sync_prunes` | Each prune that deleted changes, with the highest version it deleted. The highest `pruned_through` is the watermark of the reset check. | `pruned_through` |
| `sync_devices` | Each registration of a device: its `device_no`, its user, its device id, and the token it is bound to. The newest row of a user's device is the device, and only it keeps the token. | `device_no`, never reused, an index on `user_id`, `device_id`, `device_no`, and unique `token_id` |
| `sync_record_groups` | Each logged record's current groups, in a `text[]` column under a GIN index. `sync_log_change` keeps it current in the writing transaction, a deleted record keeps its last groups, and the prune never touches it. Installing a table's trigger fills it in for the rows already there. A bootstrap or a load reads a group's records from it instead of filtering the whole table, so its cost follows the rows it sends. | `table_name`, `record_id` |

Each synced app table has a string or bigint `id` primary key and the triggers that the section The cursor never skips a change describes. A table with a nullable `deleted_at` timestamp soft-deletes its records. A table that also lists `deleted_at` among its synced fields keeps them as records instead. `deleted_at` is then a field like any other: the trigger logs setting it as an `update`, a pull, a bootstrap and a load send the row with it, and a push edits the row. A pushed `delete` sets `deleted_at`, and a `delete` of a record whose `deleted_at` is set gets `applied` and writes nothing. A table without `deleted_at` deletes its rows, and its trigger logs the `DELETE`. Either way the server tells `deleted_on_server` from `out_of_scope`, from the row or from the record's last groups in `sync_record_groups`.

## Enums

Every fixed set of values is an enum in each server and client. Each server sends exactly these wire values. [`common.json`](schemas/common.json) defines the same values, and `validate-examples` fails when the two lists differ.

### `FieldPolicy`

| Case | Wire value |
| --- | --- |
| `LastWriterWins` | `last_writer_wins` |
| `Reject` | `reject` |
| `Counter` | `counter` |
| `ServerOwned` | `server_owned` |

`LastWriterWins` means the last write to reach the server, not the last write made on a device.

### `Outcome`

| Case | Wire value |
| --- | --- |
| `Applied` | `applied` |
| `Merged` | `merged` |
| `Overridden` | `overridden` |
| `Rejected` | `rejected` |

### `RejectionReason`

| Case | Wire value |
| --- | --- |
| `BusinessRule` | `business_rule` |
| `Validation` | `validation` |
| `FieldConflict` | `field_conflict` |
| `DeletedOnServer` | `deleted_on_server` |
| `OutOfScope` | `out_of_scope` |

### `ChangeOperation`

| Case | Wire value |
| --- | --- |
| `Create` | `create` |
| `Update` | `update` |
| `Delete` | `delete` |

### `CommandStatus`

| Case | Wire value |
| --- | --- |
| `Pending` | `pending` |
| `Done` | `done` |
| `Refused` | `refused` |

### `LoadStrategy`

| Case | Wire value |
| --- | --- |
| `Instant` | `instant` |
| `Lazy` | `lazy` |
| `Partial` | `partial` |
| `OnRequest` | `on_request` |

## Examples

Each example in [`examples/`](examples/) is named `<schema>.<case>.json` and is valid against [`schemas/<schema>.json`](schemas/). A `bootstrap-response` or `load-response` example is a JSON array of the stream's lines, in order. An example whose case starts with `invalid-` is a negative fixture, and `validate-examples` requires it to fail.

Run the check from the repository root:

```sh
protocol/scripts/validate-examples
```

The script needs [uv](https://docs.astral.sh/uv/), which installs its one dependency, `jsonschema`.

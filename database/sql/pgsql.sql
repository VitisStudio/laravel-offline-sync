-- Sync tables for protocol version 1. Postgres 16.
-- protocol/protocol.md describes each table, and the trigger that each synced app table
-- gets, which calls the functions at the end of this file at commit.

CREATE SEQUENCE sync_version_seq AS bigint;

CREATE TABLE sync_changes (
	version bigint PRIMARY KEY DEFAULT nextval('sync_version_seq'),
	table_name text NOT NULL,
	record_id text NOT NULL,
	op text NOT NULL CHECK (op IN ('create', 'update', 'delete')),
	groups text[] NOT NULL CHECK (cardinality(groups) > 0),
	xact_id xid8 NOT NULL DEFAULT pg_current_xact_id(),
	created_at timestamptz NOT NULL DEFAULT now()
);

ALTER SEQUENCE sync_version_seq OWNED BY sync_changes.version;

CREATE INDEX sync_changes_groups_idx ON sync_changes USING gin (groups);
CREATE INDEX sync_changes_created_at_idx ON sync_changes (created_at);
CREATE INDEX sync_changes_xact_id_idx ON sync_changes (xact_id);
CREATE INDEX sync_changes_record_idx ON sync_changes (table_name, record_id, version);

CREATE TABLE sync_field_versions (
	table_name text NOT NULL,
	record_id text NOT NULL,
	field text NOT NULL,
	version bigint NOT NULL,
	PRIMARY KEY (table_name, record_id, field)
);

CREATE TABLE sync_mutations (
	id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
	table_name text NOT NULL,
	record_id text NOT NULL,
	op text NOT NULL CHECK (op IN ('create', 'update', 'delete')),
	field text,
	base bigint,
	value_hash text,
	outcome text NOT NULL CHECK (outcome IN ('applied', 'merged', 'overridden', 'rejected')),
	reason text CHECK (reason IN ('business_rule', 'validation', 'field_conflict', 'deleted_on_server', 'out_of_scope')),
	result jsonb NOT NULL,
	user_id text NOT NULL,
	device_id text NOT NULL,
	created_at timestamptz NOT NULL DEFAULT now(),
	CHECK ((outcome = 'rejected') = (reason IS NOT NULL))
);

CREATE UNIQUE INDEX sync_mutations_key_idx ON sync_mutations (table_name, record_id, user_id, op, field, base, value_hash) NULLS NOT DISTINCT;
CREATE INDEX sync_mutations_created_at_idx ON sync_mutations (created_at);

CREATE TABLE sync_commands (
	id text PRIMARY KEY,
	user_id text NOT NULL,
	device_id text NOT NULL,
	seq bigint NOT NULL CHECK (seq > 0),
	name text NOT NULL,
	payload jsonb NOT NULL,
	status text NOT NULL CHECK (status IN ('pending', 'done', 'refused')),
	reason text CHECK (reason IN ('business_rule', 'validation', 'deleted_on_server', 'out_of_scope')),
	message text,
	result jsonb,
	created_at timestamptz NOT NULL DEFAULT now(),
	updated_at timestamptz NOT NULL DEFAULT now(),
	UNIQUE (device_id, seq),
	CHECK ((status = 'refused') = (reason IS NOT NULL))
);

CREATE TABLE sync_user_groups (
	user_id text NOT NULL,
	group_key text NOT NULL,
	joined_version bigint NOT NULL,
	left_version bigint CHECK (left_version > joined_version),
	PRIMARY KEY (user_id, group_key)
);

CREATE INDEX sync_user_groups_current_idx ON sync_user_groups (group_key) WHERE left_version IS NULL;
CREATE INDEX sync_user_groups_joined_idx ON sync_user_groups (joined_version);
CREATE INDEX sync_user_groups_left_idx ON sync_user_groups (left_version);

-- The current groups of each logged record, which the prune never deletes. A bootstrap or a load
-- finds a group's records through its GIN index, so its cost follows the rows it sends, not the
-- size of the table. sync_log_change keeps it current in the writing transaction.
CREATE TABLE sync_record_groups (
	table_name text NOT NULL,
	record_id text NOT NULL,
	groups text[] NOT NULL,
	PRIMARY KEY (table_name, record_id)
);

CREATE INDEX sync_record_groups_groups_idx ON sync_record_groups USING gin (groups);

-- One row for each prune that deleted changes, with the highest version it deleted. The log holds
-- every change above the highest pruned_through, so only a cursor below it resets.
CREATE TABLE sync_prunes (
	pruned_through bigint PRIMARY KEY,
	pruned_at timestamptz NOT NULL DEFAULT now()
);

-- One row for each time a user registered a device, which mints the ids of the records it creates
-- from the block of integer keys that row's number names. A device number is never handed out
-- twice, so a device that registers again gets a new block and keeps its earlier rows, whose ids
-- its unsent creates may still hold. Its newest row is the device. token_id names the token the
-- device signs in with, if any, and only the newest row keeps it.
CREATE TABLE sync_devices (
	device_no bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
	user_id text NOT NULL,
	device_id text NOT NULL,
	token_id text UNIQUE,
	created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX sync_devices_user_device_idx ON sync_devices (user_id, device_id, device_no);

-- A list of groups without its nulls, keeping a repeated group once, in first-seen order.
CREATE OR REPLACE FUNCTION sync_groups_compact(p_groups text[])
RETURNS text[] LANGUAGE sql IMMUTABLE AS $$
	SELECT ARRAY(
		SELECT g FROM unnest(p_groups) WITH ORDINALITY AS u (g, n)
		WHERE g IS NOT NULL GROUP BY g ORDER BY min(n)
	)
$$;

-- Appends one change to the version log, gives each field in p_fields the change's version, and
-- keeps the change's groups as the record's current ones in sync_record_groups.
-- A delete also logs under the record's stored groups: the clients that hold the record hold it
-- under those, and a group read from a parent row computes empty once a cascade deleted the parent.
-- A synced table's trigger calls it at commit. The lock comes before nextval, so versions are
-- handed out in commit order. A null group is dropped, and a repeated one is kept once.
-- The notify reaches listeners only once the transaction commits, never on a rollback. Its payload
-- is the transaction id, so Postgres folds a transaction's notifies into one; a listener reads the
-- versions and groups from sync_changes.
CREATE OR REPLACE FUNCTION sync_log_change(p_table text, p_record_id text, p_op text, p_groups text[], p_fields text[])
RETURNS void LANGUAGE plpgsql AS $$
DECLARE
	v_groups text[] := sync_groups_compact(p_groups);
	v_version bigint;
BEGIN
	IF p_op = 'delete' THEN
		v_groups := sync_groups_compact(v_groups || (SELECT groups FROM sync_record_groups WHERE table_name = p_table AND record_id = p_record_id));
	END IF;

	IF cardinality(v_groups) = 0 THEN
		RAISE EXCEPTION 'sync: % row % has no sync groups', p_table, p_record_id USING ERRCODE = 'check_violation';
	END IF;

	PERFORM pg_advisory_xact_lock(8027216031979037473);

	INSERT INTO sync_changes (table_name, record_id, op, groups)
	VALUES (p_table, p_record_id, p_op, v_groups)
	RETURNING version INTO v_version;

	INSERT INTO sync_field_versions (table_name, record_id, field, version)
	SELECT p_table, p_record_id, f, v_version FROM unnest(p_fields) AS f
	ON CONFLICT (table_name, record_id, field) DO UPDATE SET version = excluded.version;

	INSERT INTO sync_record_groups (table_name, record_id, groups)
	VALUES (p_table, p_record_id, v_groups)
	ON CONFLICT (table_name, record_id) DO UPDATE SET groups = excluded.groups
	WHERE sync_record_groups.groups IS DISTINCT FROM excluded.groups;

	PERFORM pg_notify('offline_sync', pg_current_xact_id()::text);
END
$$;

-- Logs an UPDATE of a synced row. Setting deleted_at is the protocol's delete. A row that moves
-- group logs two changes: one with its old groups, so the clients that held it list it, then
-- one with its new groups, which carries the change and leaves the row's newest groups current.
-- An update that changes no synced field, no group and not deleted_at, such as a touch of
-- updated_at, logs nothing.
-- The old groups are the record's stored ones, which the clients hold it under, and p_old_groups
-- only for a record that has none. A group read from a parent row computes the same for OLD and
-- NEW at commit, so only the stored groups show that the row moved.
CREATE OR REPLACE FUNCTION sync_log_update(p_table text, p_record_id text, p_was_deleted boolean, p_is_deleted boolean, p_old_groups text[], p_new_groups text[], p_fields text[])
RETURNS void LANGUAGE plpgsql AS $$
DECLARE
	v_old_groups text[] := coalesce(
		(SELECT groups FROM sync_record_groups WHERE table_name = p_table AND record_id = p_record_id),
		sync_groups_compact(p_old_groups)
	);
	v_moved boolean := v_old_groups IS DISTINCT FROM sync_groups_compact(p_new_groups);
BEGIN
	IF cardinality(p_fields) = 0 AND p_was_deleted = p_is_deleted AND NOT v_moved THEN
		RETURN;
	END IF;

	IF v_moved THEN
		PERFORM sync_log_change(p_table, p_record_id, 'update', v_old_groups, '{}');
	END IF;

	PERFORM sync_log_change(
		p_table, p_record_id,
		CASE WHEN p_is_deleted AND NOT p_was_deleted THEN 'delete' ELSE 'update' END,
		p_new_groups, p_fields
	);
END
$$;

-- A change to a user's groups wakes the listeners too, as sync_log_change does, so it nudges that user.
CREATE OR REPLACE FUNCTION sync_user_groups_notify()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
	PERFORM pg_notify('offline_sync', pg_current_xact_id()::text);

	RETURN NULL;
END
$$;

CREATE TRIGGER sync_user_groups_notify AFTER INSERT OR UPDATE ON sync_user_groups
FOR EACH STATEMENT EXECUTE FUNCTION sync_user_groups_notify();

-- TRUNCATE fires no row trigger, so it would skip the log. A synced table refuses it.
CREATE OR REPLACE FUNCTION sync_refuse_truncate()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
	RAISE EXCEPTION 'sync: TRUNCATE of % would skip the version log; delete the rows instead', TG_TABLE_NAME
		USING ERRCODE = 'feature_not_supported';
END
$$;

-- Logs each command row in the reserved group of its user, so the status and result that the
-- server writes onto the row reach the user's devices through a pull. A command is never
-- deleted through sync, so only an insert and an update log.
CREATE OR REPLACE FUNCTION sync_commands_sync_log()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change('sync_commands', NEW.id, 'create', ARRAY['_user:' || NEW.user_id],
			ARRAY['seq', 'name', 'payload', 'status', 'reason', 'message', 'result']);
	ELSE
		PERFORM sync_log_update('sync_commands', NEW.id, false, false,
			ARRAY['_user:' || OLD.user_id], ARRAY['_user:' || NEW.user_id], array_remove(ARRAY[
				CASE WHEN NEW.status IS DISTINCT FROM OLD.status THEN 'status' END,
				CASE WHEN NEW.reason IS DISTINCT FROM OLD.reason THEN 'reason' END,
				CASE WHEN NEW.message IS DISTINCT FROM OLD.message THEN 'message' END,
				CASE WHEN NEW.result IS DISTINCT FROM OLD.result THEN 'result' END
			]::text[], NULL));
	END IF;

	RETURN NULL;
END
$$;

CREATE CONSTRAINT TRIGGER sync_commands_sync AFTER INSERT OR UPDATE ON sync_commands
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION sync_commands_sync_log();

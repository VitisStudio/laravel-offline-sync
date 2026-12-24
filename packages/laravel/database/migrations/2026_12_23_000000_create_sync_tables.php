<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The sync tables of protocol version 1, statement for statement as in protocol/sql/sync_tables.sql.
 * The schema builder cannot express text[], CHECK constraints, partial indexes or a NULLS NOT DISTINCT
 * unique index, so the DDL runs as written, and tests/Feature/SyncTablesTest.php diffs the result.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE SEQUENCE sync_version_seq AS bigint;

CREATE TABLE sync_changes (
	version bigint PRIMARY KEY DEFAULT nextval('sync_version_seq'),
	table_name text NOT NULL,
	record_id text NOT NULL,
	op text NOT NULL CHECK (op IN ('create', 'update', 'delete')),
	groups text[] NOT NULL CHECK (cardinality(groups) > 0),
	created_at timestamptz NOT NULL DEFAULT now()
);

ALTER SEQUENCE sync_version_seq OWNED BY sync_changes.version;

CREATE INDEX sync_changes_groups_idx ON sync_changes USING gin (groups);
CREATE INDEX sync_changes_created_at_idx ON sync_changes (created_at);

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

CREATE UNIQUE INDEX sync_mutations_key_idx ON sync_mutations (table_name, record_id, op, field, base, value_hash) NULLS NOT DISTINCT;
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
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_user_groups');
        Schema::dropIfExists('sync_commands');
        Schema::dropIfExists('sync_mutations');
        Schema::dropIfExists('sync_field_versions');
        Schema::dropIfExists('sync_changes');
    }
};

-- Sync tables for protocol version 1. MySQL 8.0.17 or later, which has multi-valued indexes.
-- MariaDB has none, so it is not supported. Run this file with the mysql client, which reads the
-- DELIMITER lines. protocol/protocol.md describes each table.
--
-- MySQL has no deferred trigger and no lock that ends with a transaction's commit, so the order
-- comes after the commit instead. Each synced table's triggers append an unnumbered row to
-- sync_changes. A stamper then numbers committed rows in insert order under the sync lock, the
-- row lock on sync_sequence, and moves their fields' sync_field_versions to the new version. A
-- row gets its version only once it has committed, so a pull cursor never skips one.
--
-- Key columns compare byte for byte, as Postgres text does, so they use utf8mb4_bin.

CREATE TABLE sync_sequence (
	id tinyint NOT NULL PRIMARY KEY CHECK (id = 1),
	version bigint NOT NULL
) ENGINE = InnoDB;

INSERT INTO sync_sequence (id, version) VALUES (1, 0);

CREATE TABLE sync_changes (
	id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
	version bigint NULL,
	table_name varchar(64) NOT NULL,
	record_id varchar(255) NOT NULL,
	op varchar(6) NOT NULL CHECK (op IN ('create', 'update', 'delete')),
	`groups` json NOT NULL,
	fields json NULL,
	push_id char(36) NULL,
	created_at timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
	UNIQUE KEY sync_changes_version_idx (version),
	KEY sync_changes_groups_idx ((CAST(`groups`->'$' AS char(255) ARRAY))),
	KEY sync_changes_created_at_idx (created_at),
	KEY sync_changes_record_idx (table_name, record_id, version),
	KEY sync_changes_push_idx (push_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE sync_field_versions (
	table_name varchar(64) NOT NULL,
	record_id varchar(255) NOT NULL,
	field varchar(64) NOT NULL,
	version bigint NOT NULL,
	PRIMARY KEY (table_name, record_id, field)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

-- MySQL treats NULLs in a unique index as distinct, so the outcome key is one hashed column.
CREATE TABLE sync_mutations (
	id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
	table_name varchar(64) NOT NULL,
	record_id varchar(255) NOT NULL,
	op varchar(6) NOT NULL CHECK (op IN ('create', 'update', 'delete')),
	field varchar(64) NULL,
	base bigint NULL,
	value_hash varchar(64) NULL,
	outcome varchar(10) NOT NULL CHECK (outcome IN ('applied', 'merged', 'overridden', 'rejected')),
	reason varchar(17) NULL CHECK (reason IN ('business_rule', 'validation', 'field_conflict', 'deleted_on_server', 'out_of_scope')),
	result json NOT NULL,
	user_id varchar(255) NOT NULL,
	device_id varchar(255) NOT NULL,
	created_at timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
	outcome_key binary(32) AS (UNHEX(SHA2(JSON_ARRAY(table_name, record_id, user_id, op, field, base, value_hash), 256))) STORED NOT NULL,
	UNIQUE KEY sync_mutations_key_idx (outcome_key),
	KEY sync_mutations_record_idx (table_name, record_id),
	KEY sync_mutations_created_at_idx (created_at),
	CHECK ((outcome = 'rejected') = (reason IS NOT NULL))
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE sync_commands (
	id varchar(255) NOT NULL PRIMARY KEY,
	user_id varchar(255) NOT NULL,
	device_id varchar(255) NOT NULL,
	seq bigint NOT NULL CHECK (seq > 0),
	name varchar(255) NOT NULL,
	payload json NOT NULL,
	status varchar(7) NOT NULL CHECK (status IN ('pending', 'done', 'refused')),
	reason varchar(17) NULL CHECK (reason IN ('business_rule', 'validation', 'deleted_on_server', 'out_of_scope')),
	message text NULL,
	result json NULL,
	created_at timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
	updated_at timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
	UNIQUE KEY sync_commands_device_seq_idx (device_id, seq),
	CHECK ((status = 'refused') = (reason IS NOT NULL))
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

CREATE TABLE sync_user_groups (
	user_id varchar(255) NOT NULL,
	group_key varchar(255) NOT NULL,
	joined_version bigint NOT NULL,
	left_version bigint NULL,
	PRIMARY KEY (user_id, group_key),
	KEY sync_user_groups_current_idx (group_key, left_version),
	KEY sync_user_groups_joined_idx (joined_version),
	KEY sync_user_groups_left_idx (left_version),
	CHECK (left_version > joined_version)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

-- The current groups of each logged record, which the prune never deletes. A bootstrap or a load
-- finds a group's records through its multi-valued index, so its cost follows the rows it sends,
-- not the size of the table. sync_log_change keeps it current in the writing transaction.
CREATE TABLE sync_record_groups (
	table_name varchar(64) NOT NULL,
	record_id varchar(255) NOT NULL,
	`groups` json NOT NULL,
	PRIMARY KEY (table_name, record_id),
	KEY sync_record_groups_groups_idx ((CAST(`groups`->'$' AS char(255) ARRAY)))
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

-- One row for each prune that deleted changes, with the highest version it deleted. The log holds
-- every change above the highest pruned_through, so only a cursor below it resets.
CREATE TABLE sync_prunes (
	pruned_through bigint NOT NULL PRIMARY KEY,
	pruned_at timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE = InnoDB;

-- One row for each time a user registered a device, which mints the ids of the records it creates
-- from the block of integer keys that row's number names. A device number is never handed out
-- twice, so a device that registers again gets a new block and keeps its earlier rows, whose ids
-- its unsent creates may still hold. Its newest row is the device. token_id names the token the
-- device signs in with, if any, and only the newest row keeps it.
CREATE TABLE sync_devices (
	device_no bigint NOT NULL AUTO_INCREMENT PRIMARY KEY,
	user_id varchar(255) NOT NULL,
	device_id varchar(255) NOT NULL,
	token_id varchar(255) NULL,
	created_at timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
	KEY sync_devices_user_device_idx (user_id, device_id, device_no),
	UNIQUE KEY sync_devices_token_idx (token_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;

DELIMITER $$

-- A database wipe drops tables but keeps procedures, so each one is created afresh.

-- Copies the JSON array p_values into p_compact without its nulls, keeping a repeated value once.
DROP PROCEDURE IF EXISTS sync_compact$$
CREATE PROCEDURE sync_compact(IN p_values json, OUT p_compact json)
BEGIN
	DECLARE v_value json;
	DECLARE i int DEFAULT 0;

	SET p_compact = JSON_ARRAY();

	WHILE i < JSON_LENGTH(p_values) DO
		SET v_value = JSON_EXTRACT(p_values, CONCAT('$[', i, ']'));

		IF JSON_TYPE(v_value) <> 'NULL' AND NOT JSON_CONTAINS(p_compact, v_value) THEN
			SET p_compact = JSON_ARRAY_APPEND(p_compact, '$', v_value);
		END IF;

		SET i = i + 1;
	END WHILE;
END$$

-- Appends one unnumbered change to the version log, with the fields it changed. The stamper gives
-- it a version once it has committed. A null group is dropped, and a repeated one is kept once.
-- A row with no groups fails the write. @offline_sync_push is set only by a push handler, which
-- reads its own versions back by it. A delete also logs under the record's stored groups: the
-- clients that hold the record hold it under those, and a group read from a parent row computes
-- empty once the parent is gone.
DROP PROCEDURE IF EXISTS sync_log_change$$
CREATE PROCEDURE sync_log_change(IN p_table varchar(64), IN p_record_id varchar(255), IN p_op varchar(6), IN p_groups json, IN p_fields json)
BEGIN
	DECLARE v_groups json;
	DECLARE v_fields json;
	DECLARE v_message varchar(255);

	IF p_op = 'delete' THEN
		CALL sync_compact(JSON_MERGE_PRESERVE(p_groups, coalesce((SELECT `groups` FROM sync_record_groups WHERE table_name = p_table COLLATE utf8mb4_bin AND record_id = p_record_id COLLATE utf8mb4_bin), JSON_ARRAY())), v_groups);
	ELSE
		CALL sync_compact(p_groups, v_groups);
	END IF;

	CALL sync_compact(p_fields, v_fields);

	IF JSON_LENGTH(v_groups) = 0 THEN
		SET v_message = LEFT(CONCAT('sync: ', p_table, ' row ', p_record_id, ' has no sync groups'), 255);
		SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = v_message;
	END IF;

	INSERT INTO sync_changes (table_name, record_id, op, `groups`, fields, push_id)
	VALUES (p_table, p_record_id, p_op, v_groups, v_fields, @offline_sync_push);

	INSERT INTO sync_record_groups (table_name, record_id, `groups`)
	VALUES (p_table, p_record_id, v_groups)
	ON DUPLICATE KEY UPDATE `groups` = v_groups;
END$$

-- Logs an UPDATE of a synced row. Setting deleted_at is the protocol's delete. A row that moves
-- group logs two changes: one with its old groups, so the clients that held it list it, then
-- one with its new groups, which carries the change and leaves the row's newest groups current.
-- An update that changes no synced field, no group and not deleted_at, such as a touch of
-- updated_at, logs nothing.
-- The old groups are the record's stored ones, which the clients hold it under, and p_old_groups
-- only for a record that has none, so a row whose parent moved it shows the move.
DROP PROCEDURE IF EXISTS sync_log_update$$
CREATE PROCEDURE sync_log_update(IN p_table varchar(64), IN p_record_id varchar(255), IN p_was_deleted boolean, IN p_is_deleted boolean, IN p_old_groups json, IN p_new_groups json, IN p_fields json)
body: BEGIN
	DECLARE v_fields json;
	DECLARE v_old_groups json DEFAULT (SELECT `groups` FROM sync_record_groups WHERE table_name = p_table COLLATE utf8mb4_bin AND record_id = p_record_id COLLATE utf8mb4_bin);
	DECLARE v_new_groups json;
	DECLARE v_moved boolean;

	IF v_old_groups IS NULL THEN
		CALL sync_compact(p_old_groups, v_old_groups);
	END IF;

	CALL sync_compact(p_new_groups, v_new_groups);
	CALL sync_compact(p_fields, v_fields);
	SET v_moved = NOT (v_old_groups <=> v_new_groups);

	IF JSON_LENGTH(v_fields) = 0 AND p_was_deleted = p_is_deleted AND NOT v_moved THEN
		LEAVE body;
	END IF;

	IF v_moved THEN
		CALL sync_log_change(p_table, p_record_id, 'update', v_old_groups, JSON_ARRAY());
	END IF;

	CALL sync_log_change(
		p_table, p_record_id,
		IF(p_is_deleted AND NOT p_was_deleted, 'delete', 'update'),
		p_new_groups, v_fields
	);
END$$

-- Logs each command row in the reserved group of its user, so the status and result that the
-- server writes onto the row reach the user's devices through a pull. A command is never
-- deleted through sync, so only an insert and an update log.
CREATE TRIGGER sync_commands_sync_insert AFTER INSERT ON sync_commands FOR EACH ROW
CALL sync_log_change('sync_commands', NEW.id, 'create', JSON_ARRAY(CONCAT('_user:', NEW.user_id)),
	JSON_ARRAY('seq', 'name', 'payload', 'status', 'reason', 'message', 'result'))$$

CREATE TRIGGER sync_commands_sync_update AFTER UPDATE ON sync_commands FOR EACH ROW
CALL sync_log_update('sync_commands', NEW.id, false, false,
	JSON_ARRAY(CONCAT('_user:', OLD.user_id)), JSON_ARRAY(CONCAT('_user:', NEW.user_id)), JSON_ARRAY(
		IF(NEW.status <=> OLD.status, NULL, 'status'),
		IF(NEW.reason <=> OLD.reason, NULL, 'reason'),
		IF(NEW.message <=> OLD.message, NULL, 'message'),
		IF(NEW.result <=> OLD.result, NULL, 'result')
	))$$

DELIMITER ;

<?php

namespace VitisStudio\OfflineSync\Drivers;

use Closure;
use Illuminate\Database\Connection;
use VitisStudio\OfflineSync\Commands\CommandStore;
use VitisStudio\OfflineSync\Commands\MySqlCommandStore;
use VitisStudio\OfflineSync\Devices\KeyBlock;
use VitisStudio\OfflineSync\Nudge\ChangeFeed;
use VitisStudio\OfflineSync\Nudge\MySqlChangeFeed;
use VitisStudio\OfflineSync\Nudge\MySqlNudgeStore;
use VitisStudio\OfflineSync\Nudge\NudgeStore;
use VitisStudio\OfflineSync\Pull\MySqlPullStore;
use VitisStudio\OfflineSync\Pull\PullStore;
use VitisStudio\OfflineSync\Push\MySqlPushStore;
use VitisStudio\OfflineSync\Push\PushStore;

/**
 * Logs each synced table through three row triggers that append unnumbered changes, because
 * MySQL has no deferred trigger and no lock that ends with the commit. MySqlStamper numbers
 * committed changes under the sync lock, so versions still follow commit order. It runs after
 * each Eloquent write to a synced model commits, before every pull, bootstrap and load, inside
 * every push, from sync:nudge, and from sync:stamp every minute for every other write path.
 */
final readonly class MySqlDriver implements SyncDriver
{
    /** The oldest MySQL with multi-valued indexes, which the groups column needs. */
    public const string MINIMUM_VERSION = '8.0.17';

    public function __construct(private Connection $db) {}

    public function installSql(): string
    {
        return self::withoutDelimiters(file_get_contents(__DIR__.'/../../database/sql/mysql.sql'));
    }

    public function uninstallSql(): string
    {
        return <<<'SQL'
            DROP TRIGGER IF EXISTS sync_commands_sync_insert;
            DROP TRIGGER IF EXISTS sync_commands_sync_update;
            DROP PROCEDURE IF EXISTS sync_log_update;
            DROP PROCEDURE IF EXISTS sync_log_change;
            DROP PROCEDURE IF EXISTS sync_compact;
            DROP TABLE IF EXISTS sync_devices, sync_record_groups, sync_prunes, sync_user_groups, sync_commands, sync_mutations, sync_field_versions, sync_changes, sync_sequence;
            SQL;
    }

    /**
     * MySQL cannot replace a trigger in place, so the table stays locked for writes while its
     * triggers are dropped and created, and no write lands between the two unlogged.
     */
    public function triggerSql(SyncedTable $table): string
    {
        $qualified = self::identifier($table->table);
        $statements = [];

        foreach ($this->followProcedures($table) as $name => $procedure) {
            $statements[] = 'DROP PROCEDURE IF EXISTS '.self::identifier($name);
            $statements[] = 'CREATE PROCEDURE '.self::identifier($name).$procedure;
        }

        $parents = array_map(fn (array $parent) => self::identifier($parent['table']).' WRITE', array_values($table->parents()));
        $statements[] = 'LOCK TABLES '.implode(', ', array_unique(["{$qualified} WRITE", 'sync_record_groups WRITE', ...$parents]));

        foreach ($this->triggers($table) as $name => [$event, $body]) {
            $statements[] = 'DROP TRIGGER IF EXISTS '.self::identifier($name);
            $statements[] = 'CREATE TRIGGER '.self::identifier($name)." AFTER {$event} ON {$qualified} FOR EACH ROW {$body}";
        }

        foreach ($this->followTriggers($table) as $name => [$timing, $event, $parent, $body]) {
            $statements[] = 'DROP TRIGGER IF EXISTS '.self::identifier($name);
            $statements[] = 'CREATE TRIGGER '.self::identifier($name)." {$timing} {$event} ON ".self::identifier($parent)." FOR EACH ROW {$body}";
        }

        // Rows written before the trigger, or under another groups declaration, get their groups
        // after the unlock, so a bootstrap finds every row. A groups expression may read other
        // tables, which LOCK TABLES would have to name. A row that a trigger has recorded since
        // keeps the trigger's groups, which are newer.
        $statements[] = 'DELETE FROM sync_record_groups WHERE table_name = '.self::literal($table->table);
        $statements[] = 'UNLOCK TABLES';
        $statements[] = 'INSERT INTO sync_record_groups (table_name, record_id, `groups`) SELECT '.self::literal($table->table).", {$qualified}.".self::identifier($table->key).", {$this->groups($table, $qualified.'.')} FROM {$qualified} ON DUPLICATE KEY UPDATE record_id = record_id";

        return implode(";\n", $statements).';';
    }

    public function dropTriggerSql(SyncedTable $table): string
    {
        return implode("\n", [
            ...array_map(fn (string $name) => 'DROP TRIGGER IF EXISTS '.self::identifier($name).';', [...array_keys($this->triggers($table)), ...array_keys($this->followTriggers($table))]),
            ...array_map(fn (string $name) => 'DROP PROCEDURE IF EXISTS '.self::identifier($name).';', array_keys($this->followProcedures($table))),
        ]);
    }

    public function installedTriggerSql(SyncedTable $table): ?string
    {
        $installed = $this->installed($table);

        if ($installed === []) {
            return null;
        }

        $qualified = self::identifier($table->table);
        $statements = ["LOCK TABLES {$qualified} WRITE"];

        foreach (array_keys($this->triggers($table)) as $name) {
            $statements[] = 'DROP TRIGGER IF EXISTS '.self::identifier($name);
        }

        foreach ($installed as $name => $trigger) {
            $statements[] = 'CREATE TRIGGER '.self::identifier($name)." {$trigger->ACTION_TIMING} {$trigger->EVENT_MANIPULATION} ON {$qualified} FOR EACH ROW {$trigger->ACTION_STATEMENT}";
        }

        $statements[] = 'UNLOCK TABLES';

        // The follow triggers and their procedures, as they stand, so a down() restores them too.
        foreach ($this->followTriggers($table) as $name => [, , $parent]) {
            $statements[] = 'DROP TRIGGER IF EXISTS '.self::identifier($name);
            $trigger = $this->installedTrigger($parent, $name);

            if ($trigger !== null) {
                $statements[] = 'CREATE TRIGGER '.self::identifier($name)." {$trigger->ACTION_TIMING} {$trigger->EVENT_MANIPULATION} ON ".self::identifier($parent)." FOR EACH ROW {$trigger->ACTION_STATEMENT}";
            }
        }

        foreach (array_keys($this->followProcedures($table)) as $name) {
            $statements[] = 'DROP PROCEDURE IF EXISTS '.self::identifier($name);
            $routine = $this->installedProcedure($name);

            if ($routine !== null) {
                $statements[] = 'CREATE PROCEDURE '.self::identifier($name).$routine;
            }
        }

        return implode(";\n", $statements).';';
    }

    public function triggerState(SyncedTable $table): TriggerState
    {
        $installed = $this->installed($table);

        if ($installed === []) {
            return TriggerState::Missing;
        }

        foreach ($this->triggers($table) as $name => [$event, $body]) {
            $trigger = $installed[$name] ?? null;

            if ($trigger === null || $trigger->EVENT_MANIPULATION !== $event || $trigger->ACTION_TIMING !== 'AFTER' || $trigger->ACTION_STATEMENT !== $body) {
                return TriggerState::Stale;
            }
        }

        foreach ($this->followTriggers($table) as $name => [$timing, $event, $parent, $body]) {
            $trigger = $this->installedTrigger($parent, $name);

            if ($trigger === null || $trigger->EVENT_MANIPULATION !== $event || $trigger->ACTION_TIMING !== $timing || $trigger->ACTION_STATEMENT !== $body) {
                return TriggerState::Stale;
            }
        }

        foreach ($this->followProcedures($table) as $name => $procedure) {
            if ($this->installedProcedure($name) !== $procedure) {
                return TriggerState::Stale;
            }
        }

        return TriggerState::Current;
    }

    public function rowGroups(SyncedTable $table, int|string $id): array
    {
        $qualified = self::identifier($table->table);
        $row = $this->db->scalar("SELECT {$this->groups($table, $qualified.'.')} FROM {$qualified} WHERE ".self::identifier($table->key).' = ?', [$id]);

        return array_values(array_unique(array_filter(json_decode($row ?? '[]'), fn ($group) => $group !== null)));
    }

    public function groupsColumnType(): string
    {
        return 'json';
    }

    /** Written as `column->'$'`, the expression of the multi-valued index, so MySQL can use it. */
    public function groupsOverlap(string $column, array $groups): array
    {
        $column = str_contains($column, '.') || str_contains($column, '`') ? $column : self::identifier($column);

        return ["JSON_OVERLAPS({$column}->'$', CAST(? AS JSON))", [json_encode(array_values($groups), JSON_THROW_ON_ERROR)]];
    }

    /**
     * One byte-for-byte IN list per declared group rather than JSON_OVERLAPS over the row's JSON
     * array: a bootstrap filters every row of the table, and building the array costs it about
     * three times as much.
     */
    public function rowGroupsOverlap(SyncedTable $table, array $groups): array
    {
        $groups = array_values($groups);

        if ($groups === []) {
            return ['1 = 0', []];
        }

        $list = '('.implode(', ', array_fill(0, count($groups), '?')).')';
        $conditions = array_map(fn (string $group) => "CAST({$group} AS binary) IN {$list}", $this->groupList($table, self::identifier($table->table).'.'));

        return ['('.implode(' OR ', $conditions).')', array_merge(...array_fill(0, count($conditions), $groups))];
    }

    public function rowSyncColumns(SyncedTable $table): array
    {
        $qualified = self::identifier($table->table);
        $key = $qualified.'.'.self::identifier($table->key);

        return [
            "(SELECT coalesce(JSON_OBJECTAGG(v.field, v.version), JSON_OBJECT()) FROM sync_field_versions v WHERE v.table_name = ? AND v.record_id = CAST({$key} AS char) COLLATE utf8mb4_bin) AS _sync_field_versions, "
            ."{$this->groups($table, $qualified.'.')} AS _sync_groups",
            [$table->table],
        ];
    }

    /**
     * One read of the multi-valued index on sync_record_groups finds every member, about 15 ms
     * for each 1,000. It holds the keys, about 100 bytes each, and not the rows. Paging the
     * index by key instead would keep memory flat, but MySQL 8.0 reads a key range after a
     * multi-valued index value on to the end of the whole index once the value runs out.
     */
    public function groupMembers(SyncedTable $table, array $groups, int $size): iterable
    {
        if ($groups === []) {
            return;
        }

        $keys = array_column($this->db->select(
            "SELECT record_id FROM sync_record_groups WHERE JSON_OVERLAPS(`groups`->'$', CAST(? AS JSON)) AND table_name = ? ORDER BY record_id",
            [json_encode(array_values($groups), JSON_THROW_ON_ERROR), $table->table],
        ), 'record_id');

        yield from array_chunk($keys, $size);
    }

    /**
     * Takes the sync lock as the transaction's first statement and numbers the transaction's own
     * changes before it commits, so they commit with their versions.
     */
    public function transaction(Closure $callback): mixed
    {
        $stamper = $this->stamper();
        $stamper->readCommitted();

        return $this->db->transaction(function () use ($callback, $stamper) {
            $stamper->lock();
            $result = $callback();
            $stamper->stampLocked();

            return $result;
        });
    }

    public function changeFeed(): ChangeFeed
    {
        return new MySqlChangeFeed($this->stamper(), new MySqlNudgeStore);
    }

    public function pullStore(): PullStore
    {
        return new MySqlPullStore($this->stamper());
    }

    public function pushStore(): PushStore
    {
        return new MySqlPushStore($this->stamper());
    }

    public function nudgeStore(): NudgeStore
    {
        return new MySqlNudgeStore;
    }

    public function commandStore(): CommandStore
    {
        return new MySqlCommandStore;
    }

    /**
     * AUTO_INCREMENT has no maximum, and InnoDB moves it past every id inserted, so the first id a
     * device mints would move the table's next ids into device space. A trigger instead takes
     * each id the insert leaves out from the AUTO_INCREMENT of a key table of its own, which only
     * the table's own ids reach, and refuses one past the cap. An id the app gives below the cap
     * moves that counter as AUTO_INCREMENT would. The table stays locked while the trigger is
     * replaced, and the counter starts past the table's highest own id.
     */
    public function capKeys(SyncedTable $table): void
    {
        $qualified = self::identifier($table->table);
        $keys = self::identifier($table->table.'_sync_keys');
        $key = self::identifier($table->key);
        $trigger = self::identifier($table->table.'_sync_key');
        $last = KeyBlock::OFFICE_LAST;

        $this->db->unprepared(<<<SQL
            CREATE TABLE IF NOT EXISTS {$keys} (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE = InnoDB;
            LOCK TABLES {$qualified} WRITE, {$keys} WRITE;
            DROP TRIGGER IF EXISTS {$trigger};
            CREATE TRIGGER {$trigger} BEFORE INSERT ON {$qualified} FOR EACH ROW {$this->keyTriggerBody($table)};
            INSERT INTO {$keys} (id) SELECT max({$key}) FROM {$qualified} WHERE {$key} <= {$last} HAVING max({$key}) IS NOT NULL;
            DELETE FROM {$keys};
            UNLOCK TABLES;
            SQL);
    }

    public function keysCapped(SyncedTable $table): bool
    {
        return $this->db->scalar(
            "SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ? AND TRIGGER_NAME = ? AND ACTION_TIMING = 'BEFORE' AND EVENT_MANIPULATION = 'INSERT'",
            [$table->table, $table->table.'_sync_key'],
        ) === $this->keyTriggerBody($table);
    }

    public function written(): void
    {
        $this->stamper()->afterCommit();
    }

    public function stamper(): MySqlStamper
    {
        return new MySqlStamper($this->db);
    }

    /**
     * The mysql client's DELIMITER lines, which the server does not know, turned into plain
     * statements. The server parses each compound statement whole.
     */
    public static function withoutDelimiters(string $sql): string
    {
        return preg_replace(['/^DELIMITER .*\R?/m', '/\$\$$/m'], ['', ';'], $sql);
    }

    /**
     * Each trigger by name, with its event and its body: one CALL, so the body holds no semicolon.
     *
     * @return array<string, array{string, string}>
     */
    private function triggers(SyncedTable $table): array
    {
        $name = self::literal($table->table);
        $key = self::identifier($table->key);
        $deleted = $table->deletedAt === null ? 'false, false' : 'OLD.'.self::identifier($table->deletedAt).' IS NOT NULL, NEW.'.self::identifier($table->deletedAt).' IS NOT NULL';
        $fields = 'JSON_ARRAY('.implode(', ', array_map(self::literal(...), $table->fields)).')';
        $changed = implode(",\n\t", array_map(
            fn (string $field) => 'IF(CAST(NEW.'.self::identifier($field).' AS binary) <=> CAST(OLD.'.self::identifier($field).' AS binary), NULL, '.self::literal($field).')',
            $table->fields,
        ));

        return [
            "{$table->table}_sync_insert" => ['INSERT', "CALL sync_log_change({$name}, NEW.{$key}, 'create', {$this->groups($table, 'NEW.')}, {$fields})"],
            "{$table->table}_sync_update" => ['UPDATE', "CALL sync_log_update({$name}, NEW.{$key}, {$deleted},\n\t{$this->groups($table, 'OLD.')},\n\t{$this->groups($table, 'NEW.')},\n\tJSON_ARRAY(\n\t{$changed}\n\t))"],
            "{$table->table}_sync_delete" => ['DELETE', "CALL sync_log_change({$name}, OLD.{$key}, 'delete', {$this->groups($table, 'OLD.')}, JSON_ARRAY())"],
        ];
    }

    /**
     * The row's groups as a JSON array, over the row that $row names: NEW., OLD. or a qualified
     * table. A SQL expression in `$syncGroups` names the row as `new.`, as on Postgres.
     */
    private function groups(SyncedTable $table, string $row): string
    {
        return 'JSON_ARRAY('.implode(', ', $this->groupList($table, $row)).')';
    }

    /**
     * Each declared group as a SQL string expression, null when its column or expression is.
     *
     * @return list<string>
     */
    private function groupList(SyncedTable $table, string $row): array
    {
        $groups = [];

        foreach ($table->groups as $name => $value) {
            $groups[] = match (true) {
                is_int($name) => self::literal($value),
                is_array($value) => 'CONCAT('.self::literal("{$name}:").', (SELECT p.'.self::identifier($value[2]).' FROM '.self::identifier($value[0]).' p WHERE p.`id` = '.$row.self::identifier($value[1]).'))',
                SyncedTable::isColumn($value) => 'CONCAT('.self::literal("{$name}:").', '.$row.self::identifier($value).')',
                default => 'CONCAT('.self::literal("{$name}:").', ('.preg_replace('/\bnew\./i', $row, $value).'))',
            };
        }

        return $groups;
    }

    /**
     * For each parent that the table's groups follow, a procedure that logs the parent's children
     * again: after an update, each child whose groups moved, and before a delete that cascades to
     * them, each child as deleted, because MySQL fires no trigger for a cascaded write.
     *
     * @return array<string, string> the parameters and body of each procedure, by name
     */
    private function followProcedures(SyncedTable $table): array
    {
        $procedures = [];
        $name = self::literal($table->table);
        $deleted = $table->deletedAt === null ? 'false' : 'c.'.self::identifier($table->deletedAt).' IS NOT NULL';

        foreach (array_keys($table->parents()) as $foreignKey) {
            $parentId = $this->asColumn($table->table, $foreignKey, 'p_parent_id');
            $procedures[$this->followName($table, $foreignKey)] = <<<SQL
                (IN p_parent_id varchar(255), IN p_op varchar(6))
                body: BEGIN
                	DECLARE v_done boolean DEFAULT false;
                	DECLARE v_id varchar(255);
                	DECLARE v_groups json;
                	DECLARE v_deleted boolean;
                	DECLARE v_children CURSOR FOR
                		SELECT c.{$this->identifier($table->key)}, {$this->groups($table, 'c.')}, {$deleted}
                		FROM {$this->identifier($table->table)} c WHERE c.{$this->identifier($foreignKey)} = {$parentId};
                	DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = true;

                	IF p_op IS NULL THEN
                		LEAVE body;
                	END IF;

                	OPEN v_children;

                	children: LOOP
                		FETCH v_children INTO v_id, v_groups, v_deleted;

                		IF v_done THEN
                			LEAVE children;
                		END IF;

                		IF p_op = 'delete' THEN
                			CALL sync_log_change({$name}, v_id, 'delete', v_groups, JSON_ARRAY());
                		ELSE
                			CALL sync_log_update({$name}, v_id, v_deleted, v_deleted, v_groups, v_groups, JSON_ARRAY());
                		END IF;
                	END LOOP;

                	CLOSE v_children;
                END
                SQL;
        }

        return $procedures;
    }

    /**
     * The triggers on each parent that call its follow procedure, by name: after an update of a
     * followed column, and before a delete when the foreign key cascades it to the children.
     *
     * @return array<string, array{string, string, string, string}> timing, event, parent table and body
     */
    private function followTriggers(SyncedTable $table): array
    {
        $triggers = [];

        foreach ($table->parents() as $foreignKey => $parent) {
            $procedure = self::identifier($this->followName($table, $foreignKey));
            $unchanged = implode(' AND ', array_map(fn (string $column) => 'CAST(NEW.'.self::identifier($column).' AS binary) <=> CAST(OLD.'.self::identifier($column).' AS binary)', $parent['columns']));
            $triggers[$this->followName($table, $foreignKey)] = ['AFTER', 'UPDATE', $parent['table'], "CALL {$procedure}(NEW.`id`, IF({$unchanged}, NULL, 'update'))"];

            if ($this->cascades($table->table, $foreignKey)) {
                $triggers[$this->followName($table, $foreignKey).'_delete'] = ['BEFORE', 'DELETE', $parent['table'], "CALL {$procedure}(OLD.`id`, 'delete')"];
            }
        }

        return $triggers;
    }

    /** Whether a foreign key on the column deletes the table's rows with their parent. */
    private function cascades(string $table, string $column): bool
    {
        return $this->db->table('information_schema.KEY_COLUMN_USAGE as k')
            ->join('information_schema.REFERENTIAL_CONSTRAINTS as r', fn ($join) => $join->on('r.CONSTRAINT_SCHEMA', '=', 'k.CONSTRAINT_SCHEMA')->on('r.CONSTRAINT_NAME', '=', 'k.CONSTRAINT_NAME'))
            ->whereRaw('k.TABLE_SCHEMA = DATABASE()')->where('k.TABLE_NAME', $table)->where('k.COLUMN_NAME', $column)
            ->where('r.DELETE_RULE', 'CASCADE')->exists();
    }

    /**
     * A procedure parameter compared as the column is: a parameter takes the database's default
     * collation, and MySQL refuses to compare two implicit collations that differ.
     */
    private function asColumn(string $table, string $column, string $parameter): string
    {
        $type = $this->db->selectOne(
            'SELECT CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column],
        );

        return $type?->collation === null ? $parameter : "CONVERT({$parameter} USING {$type->charset}) COLLATE {$type->collation}";
    }

    /** The follow procedures and their triggers on the parent share one name. */
    private function followName(SyncedTable $table, string $foreignKey): string
    {
        return "{$table->table}_sync_follow_{$foreignKey}";
    }

    /** @return object{EVENT_MANIPULATION: string, ACTION_TIMING: string, ACTION_STATEMENT: string}|null */
    private function installedTrigger(string $table, string $name): ?object
    {
        return $this->db->selectOne(
            'SELECT EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ? AND TRIGGER_NAME = ?',
            [$table, $name],
        );
    }

    /** The parameters and body of an installed procedure, as followProcedures() writes them, or null. */
    private function installedProcedure(string $name): ?string
    {
        $routine = $this->db->selectOne(
            "SELECT ROUTINE_DEFINITION AS body, (SELECT group_concat(concat(PARAMETER_MODE, ' ', PARAMETER_NAME, ' ', DTD_IDENTIFIER) ORDER BY ORDINAL_POSITION SEPARATOR ', ') FROM information_schema.PARAMETERS p WHERE p.SPECIFIC_SCHEMA = r.ROUTINE_SCHEMA AND p.SPECIFIC_NAME = r.ROUTINE_NAME) AS parameters FROM information_schema.ROUTINES r WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE' AND ROUTINE_NAME = ?",
            [$name],
        );

        // MySQL keeps the statement separator that followed the body in a multi-statement batch.
        return $routine === null ? null : "({$routine->parameters})\n".rtrim($routine->body, ';');
    }

    private function keyTriggerBody(SyncedTable $table): string
    {
        $keys = self::identifier($table->table.'_sync_keys');
        $key = 'NEW.'.self::identifier($table->key);
        $last = KeyBlock::OFFICE_LAST;
        $message = self::literal("sync: {$table->table} has no id left at or below {$last}");

        return <<<SQL
            BEGIN
            	IF {$key} IS NULL OR {$key} = 0 THEN
            		INSERT INTO {$keys} () VALUES ();
            		SET {$key} = LAST_INSERT_ID();
            		DELETE FROM {$keys} WHERE id = {$key};

            		IF {$key} > {$last} THEN
            			SIGNAL SQLSTATE '22003' SET MESSAGE_TEXT = {$message};
            		END IF;
            	ELSEIF {$key} <= {$last} THEN
            		INSERT IGNORE INTO {$keys} (id) VALUES ({$key});
            		DELETE FROM {$keys} WHERE id = {$key};
            	END IF;
            END
            SQL;
    }

    /** @return array<string, object{EVENT_MANIPULATION: string, ACTION_TIMING: string, ACTION_STATEMENT: string}> */
    private function installed(SyncedTable $table): array
    {
        $names = array_keys($this->triggers($table));
        $rows = $this->db->select(
            'SELECT TRIGGER_NAME, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ? AND TRIGGER_NAME IN (?, ?, ?) ORDER BY TRIGGER_NAME',
            [$table->table, ...$names],
        );
        $installed = [];

        foreach ($rows as $row) {
            $installed[$row->TRIGGER_NAME] = $row;
        }

        return $installed;
    }

    private static function identifier(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    private static function literal(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "''"], $value)."'";
    }
}

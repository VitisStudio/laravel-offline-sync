<?php

namespace VitisStudio\OfflineSync\Drivers;

use Closure;
use Illuminate\Database\Connection;
use VitisStudio\OfflineSync\Commands\CommandStore;
use VitisStudio\OfflineSync\Commands\MySqlCommandStore;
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
            DROP TABLE IF EXISTS sync_record_groups, sync_prunes, sync_user_groups, sync_commands, sync_mutations, sync_field_versions, sync_changes, sync_sequence;
            SQL;
    }

    /**
     * MySQL cannot replace a trigger in place, so the table stays locked for writes while its
     * triggers are dropped and created, and no write lands between the two unlogged.
     */
    public function triggerSql(SyncedTable $table): string
    {
        $qualified = self::identifier($table->table);
        $statements = ["LOCK TABLES {$qualified} WRITE, sync_record_groups WRITE"];

        foreach ($this->triggers($table) as $name => [$event, $body]) {
            $statements[] = 'DROP TRIGGER IF EXISTS '.self::identifier($name);
            $statements[] = 'CREATE TRIGGER '.self::identifier($name)." AFTER {$event} ON {$qualified} FOR EACH ROW {$body}";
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
        return implode("\n", array_map(fn (string $name) => 'DROP TRIGGER IF EXISTS '.self::identifier($name).';', array_keys($this->triggers($table))));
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
                SyncedTable::isColumn($value) => 'CONCAT('.self::literal("{$name}:").', '.$row.self::identifier($value).')',
                default => 'CONCAT('.self::literal("{$name}:").', ('.preg_replace('/\bnew\./i', $row, $value).'))',
            };
        }

        return $groups;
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

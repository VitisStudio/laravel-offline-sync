<?php

namespace VitisStudio\OfflineSync\Drivers;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use VitisStudio\OfflineSync\Commands\CommandStore;
use VitisStudio\OfflineSync\Commands\PostgresCommandStore;
use VitisStudio\OfflineSync\Nudge\ChangeFeed;
use VitisStudio\OfflineSync\Nudge\NudgeStore;
use VitisStudio\OfflineSync\Nudge\PostgresChangeFeed;
use VitisStudio\OfflineSync\Nudge\PostgresNudgeStore;
use VitisStudio\OfflineSync\Protocol;
use VitisStudio\OfflineSync\Pull\PostgresPullStore;
use VitisStudio\OfflineSync\Pull\PullStore;
use VitisStudio\OfflineSync\Push\PostgresPushStore;
use VitisStudio\OfflineSync\Push\PushStore;

/**
 * Logs each synced table through a deferred constraint trigger. The trigger runs at commit,
 * after the transaction has taken every row lock it will take, and its function takes the sync
 * lock before it draws a version. The lock is held only from there to the end of the commit,
 * so versions follow commit order and no lock order can deadlock against it.
 */
final readonly class PostgresDriver implements SyncDriver
{
    public function __construct(private Connection $db) {}

    public function installSql(): string
    {
        return file_get_contents(__DIR__.'/../../database/sql/pgsql.sql');
    }

    public function uninstallSql(): string
    {
        return <<<'SQL'
            DROP FUNCTION IF EXISTS sync_log_update(text, text, boolean, boolean, text[], text[], text[]);
            DROP FUNCTION IF EXISTS sync_log_change(text, text, text, text[], text[]);
            DROP FUNCTION IF EXISTS sync_refuse_truncate();
            DROP TABLE IF EXISTS sync_record_groups, sync_prunes, sync_user_groups, sync_commands, sync_mutations, sync_field_versions, sync_changes;
            DROP FUNCTION IF EXISTS sync_commands_sync_log();
            DROP FUNCTION IF EXISTS sync_user_groups_notify();
            SQL;
    }

    /**
     * The log trigger, then the current groups of the rows already in the table, so a bootstrap
     * finds rows written before the trigger or under another groups declaration. CREATE TRIGGER
     * holds off writes to the table until these statements commit, so none is missed.
     */
    public function triggerSql(SyncedTable $table): string
    {
        [$groups] = $this->names($table);
        $name = self::literal($table->table);
        $key = self::identifier($table->key);
        $qualified = self::identifier($table->table);

        return $this->logTriggerSql($table)."\n".<<<SQL
            DELETE FROM sync_record_groups WHERE table_name = {$name};
            INSERT INTO sync_record_groups (table_name, record_id, groups)
            SELECT {$name}, t.{$key}::text, array_remove({$groups}(t), NULL) FROM {$qualified} t;
            SQL;
    }

    /** The trigger alone, which the Rust package generates byte for byte (its tests/golden). */
    public function logTriggerSql(SyncedTable $table): string
    {
        [$groups, $log, $trigger, $truncate] = $this->names($table);
        $qualified = self::identifier($table->table);

        return <<<SQL
            CREATE OR REPLACE FUNCTION {$groups}(new {$qualified}) RETURNS text[] LANGUAGE sql STABLE AS \$sync\${$this->groupsBody($table)}\$sync\$;

            CREATE OR REPLACE FUNCTION {$log}() RETURNS trigger LANGUAGE plpgsql AS \$sync\${$this->logBody($table)}\$sync\$;

            DROP TRIGGER IF EXISTS {$trigger} ON {$qualified};
            CREATE CONSTRAINT TRIGGER {$trigger} AFTER INSERT OR UPDATE OR DELETE ON {$qualified}
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION {$log}();

            DROP TRIGGER IF EXISTS {$truncate} ON {$qualified};
            CREATE TRIGGER {$truncate} BEFORE TRUNCATE ON {$qualified} FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();
            SQL;
    }

    public function dropTriggerSql(SyncedTable $table): string
    {
        [$groups, $log, $trigger, $truncate] = $this->names($table);
        $qualified = self::identifier($table->table);

        return <<<SQL
            DROP TRIGGER IF EXISTS {$truncate} ON {$qualified};
            DROP TRIGGER IF EXISTS {$trigger} ON {$qualified};
            DROP FUNCTION IF EXISTS {$log}();
            DROP FUNCTION IF EXISTS {$groups}({$qualified});
            SQL;
    }

    public function installedTriggerSql(SyncedTable $table): ?string
    {
        if ($this->triggerState($table) === TriggerState::Missing) {
            return null;
        }

        [$groups, $log, $trigger, $truncate] = $this->names($table);
        $qualified = self::identifier($table->table);

        $definitions = $this->db->selectOne(<<<'SQL'
            SELECT
                pg_get_functiondef(to_regprocedure(?)) AS groups,
                pg_get_functiondef(to_regprocedure(?)) AS log,
                (SELECT string_agg(pg_get_triggerdef(oid), E';\n' ORDER BY tgname) FROM pg_trigger WHERE tgrelid = to_regclass(?) AND tgname IN (?, ?)) AS triggers
            SQL, ["{$groups}({$qualified})", "{$log}()", $qualified, $table->table.'_sync', $table->table.'_sync_truncate']);

        return "{$definitions->groups};\n{$definitions->log};\nDROP TRIGGER IF EXISTS {$trigger} ON {$qualified};\nDROP TRIGGER IF EXISTS {$truncate} ON {$qualified};\n{$definitions->triggers};";
    }

    public function triggerState(SyncedTable $table): TriggerState
    {
        [$groups, $log] = $this->names($table);
        $qualified = self::identifier($table->table);

        $installed = $this->db->selectOne(<<<'SQL'
            SELECT
                (SELECT prosrc FROM pg_proc WHERE oid = to_regprocedure(?)) AS groups,
                (SELECT prosrc FROM pg_proc WHERE oid = to_regprocedure(?)) AS log,
                (SELECT count(*) FROM pg_trigger WHERE tgrelid = to_regclass(?) AND tgname IN (?, ?)) AS triggers
            SQL, ["{$groups}({$qualified})", "{$log}()", $qualified, $table->table.'_sync', $table->table.'_sync_truncate']);

        return match (true) {
            $installed->triggers === 0 => TriggerState::Missing,
            $installed->triggers === 2 && $installed->groups === $this->groupsBody($table) && $installed->log === $this->logBody($table) => TriggerState::Current,
            default => TriggerState::Stale,
        };
    }

    public function rowGroups(SyncedTable $table, int|string $id): array
    {
        [$groups] = $this->names($table);
        $qualified = self::identifier($table->table);
        $key = self::identifier($table->key);

        $row = $this->db->scalar("SELECT array_to_json({$groups}(t)) FROM {$qualified} t WHERE {$key} = ?", [$id]);

        return array_values(array_unique(array_filter(json_decode($row ?? '[]'), fn ($group) => $group !== null)));
    }

    public function groupsColumnType(): string
    {
        return 'text[]';
    }

    public function groupsOverlap(string $column, array $groups): array
    {
        $placeholders = implode(', ', array_fill(0, count($groups), '?'));

        return ["{$column} && ARRAY[{$placeholders}]::text[]", array_values($groups)];
    }

    public function rowGroupsOverlap(SyncedTable $table, array $groups): array
    {
        [$function] = $this->names($table);

        return $this->groupsOverlap("{$function}(".self::identifier($table->table).')', $groups);
    }

    public function rowSyncColumns(SyncedTable $table): array
    {
        [$function] = $this->names($table);
        $qualified = self::identifier($table->table);
        $key = $qualified.'.'.self::identifier($table->key);

        return [
            "(SELECT coalesce(json_object_agg(v.field, v.version ORDER BY v.field), '{}') FROM sync_field_versions v WHERE v.table_name = ? AND v.record_id = {$key}::text) AS _sync_field_versions, "
            ."array_to_json({$function}({$qualified})) AS _sync_groups",
            [$table->table],
        ];
    }

    public function transaction(Closure $callback): mixed
    {
        return $this->db->transaction(function () use ($callback) {
            $this->db->statement('SELECT pg_advisory_xact_lock(?)', [Protocol::LOCK_KEY]);

            return $callback();
        });
    }

    /**
     * One read of the GIN index on sync_record_groups finds every member, about 4 ms for 5,000
     * and 25 ms for 50,000. It holds the keys as one JSON array, about 100 bytes each once
     * decoded, and not the rows: a row object per key would take five times that. Paging
     * the index by key instead reads every member again for each page, because a GIN index
     * keeps no order.
     */
    public function groupMembers(SyncedTable $table, array $groups, int $size): iterable
    {
        if ($groups === []) {
            return;
        }

        [$overlap, $bindings] = $this->groupsOverlap('groups', $groups);
        $keys = $this->db->scalar(
            "SELECT coalesce(json_agg(record_id ORDER BY record_id COLLATE \"C\"), '[]') FROM sync_record_groups WHERE {$overlap} AND table_name = ?",
            [...$bindings, $table->table],
        );

        yield from array_chunk(json_decode($keys, flags: JSON_THROW_ON_ERROR), $size);
    }

    /** The deferred trigger versions each write as it commits. */
    public function written(): void {}

    /** A connection of its own, because LISTEN holds a session that the app's queries must not share. */
    public function changeFeed(): ChangeFeed
    {
        $connection = app(ConnectionFactory::class)->make([...$this->db->getConfig(), 'application_name' => PostgresChangeFeed::APPLICATION], $this->db->getName());

        return new PostgresChangeFeed($connection->getPdo());
    }

    public function pullStore(): PullStore
    {
        return new PostgresPullStore;
    }

    public function pushStore(): PushStore
    {
        return new PostgresPushStore;
    }

    public function nudgeStore(): NudgeStore
    {
        return new PostgresNudgeStore;
    }

    public function commandStore(): CommandStore
    {
        return new PostgresCommandStore;
    }

    /**
     * The groups function, the log function, the row trigger and the truncate trigger.
     *
     * @return array{string, string, string, string}
     */
    private function names(SyncedTable $table): array
    {
        return array_map(fn (string $suffix) => self::identifier($table->table.$suffix), ['_sync_groups', '_sync_log', '_sync', '_sync_truncate']);
    }

    /** One SQL function per table gives a row's groups, so a moved row's old groups come from OLD. */
    private function groupsBody(SyncedTable $table): string
    {
        $groups = [];

        foreach ($table->groups as $name => $value) {
            $groups[] = match (true) {
                is_int($name) => self::literal($value),
                SyncedTable::isColumn($value) => self::literal("{$name}:").' || new.'.self::identifier($value),
                default => self::literal("{$name}:")." || ({$value})",
            };
        }

        return "\nSELECT ARRAY[".implode(', ', $groups)."]::text[]\n";
    }

    private function logBody(SyncedTable $table): string
    {
        $name = self::literal($table->table);
        $key = self::identifier($table->key);
        $groups = self::identifier($table->table.'_sync_groups');
        $fields = 'ARRAY['.implode(', ', array_map(self::literal(...), $table->fields)).']::text[]';
        $deleted = $table->deletedAt === null ? 'false, false' : 'OLD.'.self::identifier($table->deletedAt).' IS NOT NULL, NEW.'.self::identifier($table->deletedAt).' IS NOT NULL';
        $changed = implode(",\n\t\t\t", array_map(
            fn (string $field) => 'CASE WHEN NEW.'.self::identifier($field).' IS DISTINCT FROM OLD.'.self::identifier($field).' THEN '.self::literal($field).' END',
            $table->fields,
        ));

        return <<<SQL

            BEGIN
            	IF TG_OP = 'INSERT' THEN
            		PERFORM sync_log_change({$name}, NEW.{$key}::text, 'create', {$groups}(NEW), {$fields});
            	ELSIF TG_OP = 'DELETE' THEN
            		PERFORM sync_log_change({$name}, OLD.{$key}::text, 'delete', {$groups}(OLD), '{}');
            	ELSE
            		PERFORM sync_log_update({$name}, NEW.{$key}::text, {$deleted}, {$groups}(OLD), {$groups}(NEW), array_remove(ARRAY[
            			{$changed}
            		]::text[], NULL));
            	END IF;

            	RETURN NULL;
            END

            SQL;
    }

    private static function identifier(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    private static function literal(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}

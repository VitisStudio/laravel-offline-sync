<?php

namespace VitisStudio\OfflineSync\Drivers;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use LogicException;
use VitisStudio\OfflineSync\Commands\CommandStore;
use VitisStudio\OfflineSync\Commands\PostgresCommandStore;
use VitisStudio\OfflineSync\Devices\KeyBlock;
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
            DROP FUNCTION IF EXISTS sync_groups_compact(text[]);
            DROP FUNCTION IF EXISTS sync_refuse_truncate();
            DROP TABLE IF EXISTS sync_devices, sync_record_groups, sync_prunes, sync_user_groups, sync_commands, sync_mutations, sync_field_versions, sync_changes;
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

        return $this->logTriggerSql($table)."\n".$this->followSql($table).<<<SQL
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
        $follows = '';

        foreach ($table->parents() as $foreignKey => $parent) {
            $follow = $this->followName($table, $foreignKey);
            $follows .= 'DROP TRIGGER IF EXISTS '.self::identifier($follow).' ON '.self::identifier($parent['table']).";\n";
            $follows .= 'DROP FUNCTION IF EXISTS '.self::identifier($follow)."();\n";
        }

        return $follows.<<<SQL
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

        $sql = "{$definitions->groups};\n{$definitions->log};\nDROP TRIGGER IF EXISTS {$trigger} ON {$qualified};\nDROP TRIGGER IF EXISTS {$truncate} ON {$qualified};\n{$definitions->triggers};";

        foreach ($table->parents() as $foreignKey => $parent) {
            $follow = $this->followName($table, $foreignKey);
            $installed = $this->db->selectOne(
                'SELECT pg_get_functiondef(to_regprocedure(?)) AS function, (SELECT pg_get_triggerdef(oid) FROM pg_trigger WHERE tgrelid = to_regclass(?) AND tgname = ?) AS trigger',
                [self::identifier($follow).'()', self::identifier($parent['table']), $follow],
            );
            $sql .= "\nDROP TRIGGER IF EXISTS ".self::identifier($follow).' ON '.self::identifier($parent['table']).';';
            $sql .= $installed->function === null ? "\nDROP FUNCTION IF EXISTS ".self::identifier($follow).'();' : "\n{$installed->function};";
            $sql .= $installed->trigger === null ? '' : "\n{$installed->trigger};";
        }

        return $sql;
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
            $installed->triggers === 2 && $installed->groups === $this->groupsBody($table) && $installed->log === $this->logBody($table) && $this->followsCurrent($table) => TriggerState::Current,
            default => TriggerState::Stale,
        };
    }

    /** Whether each parent that the table's groups follow has the current follow trigger. */
    private function followsCurrent(SyncedTable $table): bool
    {
        foreach ($table->parents() as $foreignKey => $parent) {
            $follow = $this->followName($table, $foreignKey);
            $installed = $this->db->selectOne(
                'SELECT (SELECT prosrc FROM pg_proc WHERE oid = to_regprocedure(?)) AS function, (SELECT count(*) FROM pg_trigger WHERE tgrelid = to_regclass(?) AND tgname = ?) AS triggers',
                [self::identifier($follow).'()', self::identifier($parent['table']), $follow],
            );

            if ($installed->triggers !== 1 || $installed->function !== $this->followBody($table, $foreignKey, $parent['columns'])) {
                return false;
            }
        }

        return true;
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

    /** The key's sequence gets a MAXVALUE, so nextval fails past it. A sequence already past it fails the ALTER. */
    public function capKeys(SyncedTable $table): void
    {
        $sequence = $this->db->scalar('SELECT pg_get_serial_sequence(?, ?)', [self::identifier($table->table), $table->key])
            ?? throw new LogicException("{$table->table}.{$table->key} takes its default from no sequence, so its keys cannot be capped.");

        $this->db->statement("ALTER SEQUENCE {$sequence} MAXVALUE ".KeyBlock::OFFICE_LAST);
    }

    public function keysCapped(SyncedTable $table): bool
    {
        return $this->db->scalar(
            'SELECT seqmax <= ? FROM pg_sequence WHERE seqrelid = pg_get_serial_sequence(?, ?)::regclass',
            [KeyBlock::OFFICE_LAST, self::identifier($table->table), $table->key],
        ) === true;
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
                is_array($value) => self::literal("{$name}:").' || (SELECT p.'.self::identifier($value[2]).' FROM '.self::identifier($value[0]).' p WHERE p."id" = new.'.self::identifier($value[1]).')',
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

    /**
     * For each parent that the table's groups follow, a deferred trigger on the parent that logs
     * the children again when a followed column changes, so a child moves with its parent.
     */
    private function followSql(SyncedTable $table): string
    {
        $sql = '';

        foreach ($table->parents() as $foreignKey => $parent) {
            $follow = self::identifier($this->followName($table, $foreignKey));
            $qualified = self::identifier($parent['table']);
            $columns = implode(', ', array_map(self::identifier(...), $parent['columns']));

            $sql .= <<<SQL
                CREATE OR REPLACE FUNCTION {$follow}() RETURNS trigger LANGUAGE plpgsql AS \$sync\${$this->followBody($table, $foreignKey, $parent['columns'])}\$sync\$;

                DROP TRIGGER IF EXISTS {$follow} ON {$qualified};
                CREATE CONSTRAINT TRIGGER {$follow} AFTER UPDATE OF {$columns} ON {$qualified}
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION {$follow}();

                SQL;
        }

        return $sql;
    }

    /**
     * Logs each child of the updated parent with its groups as computed now. sync_log_update
     * compares them with the child's stored groups, so only a child whose groups moved logs.
     *
     * @param  list<string>  $columns
     */
    private function followBody(SyncedTable $table, string $foreignKey, array $columns): string
    {
        $name = self::literal($table->table);
        $qualified = self::identifier($table->table);
        $key = self::identifier($table->key);
        $groups = self::identifier($table->table.'_sync_groups');
        $deleted = $table->deletedAt === null ? 'false, false' : 'c.'.self::identifier($table->deletedAt).' IS NOT NULL, c.'.self::identifier($table->deletedAt).' IS NOT NULL';
        $unchanged = implode(' AND ', array_map(fn (string $column) => 'NEW.'.self::identifier($column).' IS NOT DISTINCT FROM OLD.'.self::identifier($column), $columns));
        $fk = self::identifier($foreignKey);

        return <<<SQL

            BEGIN
            	IF {$unchanged} THEN
            		RETURN NULL;
            	END IF;

            	PERFORM sync_log_update({$name}, c.{$key}::text, {$deleted}, {$groups}(c), {$groups}(c), '{}')
            	FROM {$qualified} c WHERE c.{$fk} = NEW."id";

            	RETURN NULL;
            END

            SQL;
    }

    /** The follow function and its trigger on the parent share one name. */
    private function followName(SyncedTable $table, string $foreignKey): string
    {
        return "{$table->table}_sync_follow_{$foreignKey}";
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

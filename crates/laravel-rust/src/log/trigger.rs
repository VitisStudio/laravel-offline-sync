//! Compiles a [`SyncedTable`] into its trigger SQL, byte for byte as the PHP package's
//! `PostgresDriver::triggerSql` does, so both servers install the same trigger for the same
//! declaration. tests/triggers.rs holds the two to one golden file.

use laravel::db;

use super::SyncedTable;
use crate::groups::GroupKind;

/// Whether a table's trigger is the one its declaration compiles to.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum TriggerState {
    Missing,
    /// It logs the wrong fields or groups.
    Stale,
    Current,
}

/// The table's groups function, log function, row trigger and truncate trigger, then the current
/// groups of the rows already in the table, so a bootstrap finds rows written before the trigger
/// or under another groups declaration. `CREATE TRIGGER` holds off writes to the table until these
/// statements commit, so none is missed. Running it again brings an existing trigger up to date.
#[must_use]
pub fn trigger_sql(table: &SyncedTable) -> String {
    let [groups, ..] = names(table);
    let name = literal(table.table);
    let key = identifier(table.key);
    let qualified = identifier(table.table);

    format!(
        "{}
DELETE FROM sync_record_groups WHERE table_name = {name};
INSERT INTO sync_record_groups (table_name, record_id, groups)
SELECT {name}, t.{key}::text, array_remove({groups}(t), NULL) FROM {qualified} t;",
        log_trigger_sql(table)
    )
}

/// The trigger alone, as the PHP package's `PostgresDriver::logTriggerSql` writes it.
fn log_trigger_sql(table: &SyncedTable) -> String {
    let [groups, log, trigger, truncate] = names(table);
    let qualified = identifier(table.table);
    let groups_body = groups_body(table);
    let log_body = log_body(table);

    format!(
        "CREATE OR REPLACE FUNCTION {groups}(new {qualified}) RETURNS text[] LANGUAGE sql STABLE AS $sync${groups_body}$sync$;

CREATE OR REPLACE FUNCTION {log}() RETURNS trigger LANGUAGE plpgsql AS $sync${log_body}$sync$;

DROP TRIGGER IF EXISTS {trigger} ON {qualified};
CREATE CONSTRAINT TRIGGER {trigger} AFTER INSERT OR UPDATE OR DELETE ON {qualified}
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION {log}();

DROP TRIGGER IF EXISTS {truncate} ON {qualified};
CREATE TRIGGER {truncate} BEFORE TRUNCATE ON {qualified} FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();"
    )
}

/// Compares the installed functions' bodies with the ones the declaration compiles to, as the
/// PHP package's `triggerState` does.
pub async fn trigger_state(table: &SyncedTable) -> laravel::Result<TriggerState> {
    let [groups, log, ..] = names(table);
    let qualified = identifier(table.table);
    let groups = format!("{groups}({qualified})");
    let log = format!("{log}()");
    let (trigger, truncate) = (
        format!("{}_sync", table.table),
        format!("{}_sync_truncate", table.table),
    );
    let connection = match table.connection {
        Some(name) => db::connection(name)?,
        None => db::default_connection()?,
    };

    let installed = db::query!(
        connection,
        "SELECT
            (SELECT prosrc FROM pg_proc WHERE oid = to_regprocedure({groups})) AS groups,
            (SELECT prosrc FROM pg_proc WHERE oid = to_regprocedure({log})) AS log,
            (SELECT count(*) FROM pg_trigger WHERE tgrelid = to_regclass({qualified}) AND tgname IN ({trigger}, {truncate})) AS triggers"
    )
    .select_one()
    .await?
    .expect("a SELECT without FROM returns one row");

    let triggers: i64 = installed.try_get("triggers")?;
    let current = installed.try_get::<Option<String>>("groups")?.as_deref()
        == Some(&groups_body(table))
        && installed.try_get::<Option<String>>("log")?.as_deref() == Some(&log_body(table));

    Ok(match triggers {
        0 => TriggerState::Missing,
        2 if current => TriggerState::Current,
        _ => TriggerState::Stale,
    })
}

fn names(table: &SyncedTable) -> [String; 4] {
    ["_sync_groups", "_sync_log", "_sync", "_sync_truncate"]
        .map(|suffix| identifier(&format!("{}{suffix}", table.table)))
}

/// One SQL function per table gives a row's groups, so a moved row's old groups come from OLD.
fn groups_body(table: &SyncedTable) -> String {
    let groups: Vec<String> = table
        .groups
        .iter()
        .map(|group| match *group {
            GroupKind::Literal(group) => literal(group),
            GroupKind::Column { name, column } => format!(
                "{} || new.{}",
                literal(&format!("{name}:")),
                identifier(column)
            ),
            GroupKind::Sql { name, sql } => format!("{} || ({sql})", literal(&format!("{name}:"))),
        })
        .collect();

    format!("\nSELECT ARRAY[{}]::text[]\n", groups.join(", "))
}

fn log_body(table: &SyncedTable) -> String {
    let name = literal(table.table);
    let key = identifier(table.key);
    let deleted = match table.deleted_at {
        Some(column) => {
            let column = identifier(column);
            format!("OLD.{column} IS NOT NULL, NEW.{column} IS NOT NULL")
        }
        None => "false, false".to_owned(),
    };
    let groups = identifier(&format!("{}_sync_groups", table.table));
    let fields: Vec<String> = table
        .fields
        .iter()
        .map(|(field, _)| literal(field))
        .collect();
    let fields = format!("ARRAY[{}]::text[]", fields.join(", "));
    let changed: Vec<String> = table
        .fields
        .iter()
        .map(|(field, _)| {
            let column = identifier(field);
            format!(
                "CASE WHEN NEW.{column} IS DISTINCT FROM OLD.{column} THEN {} END",
                literal(field)
            )
        })
        .collect();
    let changed = changed.join(",\n\t\t\t");

    format!(
        "
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change({name}, NEW.{key}::text, 'create', {groups}(NEW), {fields});
	ELSIF TG_OP = 'DELETE' THEN
		PERFORM sync_log_change({name}, OLD.{key}::text, 'delete', {groups}(OLD), '{{}}');
	ELSE
		PERFORM sync_log_update({name}, NEW.{key}::text, {deleted}, {groups}(OLD), {groups}(NEW), array_remove(ARRAY[
			{changed}
		]::text[], NULL));
	END IF;

	RETURN NULL;
END
"
    )
}

pub(crate) fn identifier(name: &str) -> String {
    format!("\"{}\"", name.replace('"', "\"\""))
}

pub(crate) fn literal(value: &str) -> String {
    format!("'{}'", value.replace('\'', "''"))
}

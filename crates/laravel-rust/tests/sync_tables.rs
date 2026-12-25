//! The same schema check as the PHP package's tests/Feature/SyncTablesTest.php, so both servers
//! are held to protocol/sql/sync_tables.sql.

use laravel::db;
use laravel::testing::prelude::*;
use laravel_offline_sync::{OfflineSyncServiceProvider, SYNC_TABLES_SQL};
use serde_json::Value;

fn create() -> Application {
    Application::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_providers(|providers| {
            providers.add(OfflineSyncServiceProvider);
        })
        .refresh_database()
        .create()
}

/// Each query lists one kind of object Postgres holds for the sync tables in the current schema.
/// pg_get_indexdef qualifies the table whatever the search path, so that prefix is stripped.
const SHAPE: [(&str, &str); 6] = [
    (
        "tables",
        "SELECT relname AS table
        FROM pg_class
        WHERE relnamespace = current_schema()::regnamespace AND relkind = 'r' AND relname LIKE 'sync\\_%'
        ORDER BY relname",
    ),
    (
        "columns",
        "SELECT c.relname AS table, a.attnum AS position, a.attname AS column,
            format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull AS not_null,
            a.attidentity AS identity, pg_get_expr(d.adbin, d.adrelid) AS default
        FROM pg_attribute a
        JOIN pg_class c ON c.oid = a.attrelid
        LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
        WHERE c.relnamespace = current_schema()::regnamespace AND c.relkind = 'r' AND c.relname LIKE 'sync\\_%'
            AND a.attnum > 0 AND NOT a.attisdropped
        ORDER BY c.relname, a.attnum",
    ),
    (
        "constraints",
        "SELECT c.relname AS table, k.conname AS name, k.contype AS type,
            pg_get_constraintdef(k.oid) AS definition
        FROM pg_constraint k
        JOIN pg_class c ON c.oid = k.conrelid
        WHERE k.connamespace = current_schema()::regnamespace AND c.relname LIKE 'sync\\_%'
        ORDER BY c.relname, k.conname",
    ),
    (
        "indexes",
        "SELECT t.relname AS table, i.relname AS name,
            replace(pg_get_indexdef(i.oid), ' ON ' || current_schema() || '.', ' ON ') AS definition
        FROM pg_index x
        JOIN pg_class i ON i.oid = x.indexrelid
        JOIN pg_class t ON t.oid = x.indrelid
        WHERE t.relnamespace = current_schema()::regnamespace AND t.relname LIKE 'sync\\_%'
        ORDER BY t.relname, i.relname",
    ),
    (
        "sequences",
        "SELECT s.relname AS name, format_type(q.seqtypid, NULL) AS type, q.seqstart AS start,
            q.seqincrement AS increment, q.seqmin AS min, q.seqmax AS max, q.seqcache AS cache,
            q.seqcycle AS cycle, d.deptype AS owned, t.relname AS owner_table, a.attname AS owner_column
        FROM pg_sequence q
        JOIN pg_class s ON s.oid = q.seqrelid
        LEFT JOIN pg_depend d ON d.objid = s.oid AND d.classid = 'pg_class'::regclass AND d.deptype IN ('a', 'i')
        LEFT JOIN pg_class t ON t.oid = d.refobjid
        LEFT JOIN pg_attribute a ON a.attrelid = d.refobjid AND a.attnum = d.refobjsubid
        WHERE s.relnamespace = current_schema()::regnamespace AND s.relname LIKE 'sync\\_%'
        ORDER BY s.relname",
    ),
    (
        "functions",
        "SELECT proname AS name, pg_get_function_identity_arguments(oid) AS arguments,
            pg_get_function_result(oid) AS result, prosrc AS body
        FROM pg_proc
        WHERE pronamespace = current_schema()::regnamespace AND proname LIKE 'sync\\_%'
        ORDER BY proname",
    ),
];

/// Everything Postgres knows about the sync tables in one schema, keyed as in `SHAPE`.
async fn shape(schema: &str) -> laravel::Result<serde_json::Map<String, Value>> {
    let connection = db::default_connection()?;
    connection
        .query(db::AssertSqlSafe(format!(
            "SET LOCAL search_path TO {schema}"
        )))
        .statement()
        .await?;

    let mut shape = serde_json::Map::new();
    for (kind, sql) in SHAPE {
        let json = connection
            .query(db::AssertSqlSafe(format!(
                "SELECT coalesce(json_agg(row_to_json(r)), '[]')::text FROM ({sql}) r"
            )))
            .scalar::<String>()
            .await?
            .unwrap_or_default();
        shape.insert(
            kind.to_owned(),
            serde_json::from_str(&json).expect("Postgres returns JSON"),
        );
    }

    Ok(shape)
}

fn names(shape: &serde_json::Map<String, Value>, kind: &str, key: &str) -> Vec<String> {
    shape[kind]
        .as_array()
        .expect("a list")
        .iter()
        .map(|row| row[key].as_str().expect("a name").to_owned())
        .collect()
}

#[laravel::test(app = create)]
async fn migrate_creates_the_sync_tables_exactly_as_the_protocol_sql_does() -> laravel::Result<()> {
    let connection = db::default_connection()?;
    connection
        .query("CREATE SCHEMA protocol_ddl")
        .statement()
        .await?;
    connection
        .query("SET LOCAL search_path TO protocol_ddl")
        .statement()
        .await?;
    connection.query(SYNC_TABLES_SQL).unprepared().await?;

    let expected = shape("protocol_ddl").await?;
    let actual = shape("public").await?;

    assert_eq!(
        names(&actual, "tables", "table"),
        [
            "sync_changes",
            "sync_commands",
            "sync_devices",
            "sync_field_versions",
            "sync_mutations",
            "sync_prunes",
            "sync_record_groups",
            "sync_user_groups",
        ]
    );
    let functions = names(&actual, "functions", "name");
    for function in [
        "sync_groups_compact",
        "sync_log_change",
        "sync_log_update",
        "sync_refuse_truncate",
    ] {
        assert!(
            functions.iter().any(|name| name == function),
            "{function} is missing from {functions:?}"
        );
    }
    assert_eq!(functions.len(), 6, "{functions:?}");
    for (kind, _) in SHAPE {
        assert_eq!(
            actual[kind], expected[kind],
            "the {kind} differ from protocol/sql/sync_tables.sql"
        );
    }

    Ok(())
}

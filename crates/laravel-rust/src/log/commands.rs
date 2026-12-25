//! `make:sync-fields` and `sync:check`, the Rust counterparts of the PHP package's commands.

use std::fs::OpenOptions;
use std::io::Write as _;

use laravel::console::{Console, command};
use laravel::container::Inject;
use laravel::db;

use super::{SyncModels, SyncedTable, TriggerState, trigger_sql, trigger_state};

/// Postgres types whose values reach the wire as strings.
const STRING_KEY_TYPES: [&str; 4] = ["character varying", "character", "text", "uuid"];

/// Create a migration that adds the column and the trigger a synced model table needs.
///
/// protocol.md asks of a synced table a string id primary key, which a migration cannot safely
/// retrofit, and the trigger that logs every write to it. A model that soft deletes also needs
/// its nullable deleted_at. The migration adds whichever of the last two is missing or stale.
#[command("make:sync-fields")]
pub async fn make_sync_fields(
    /// The model's struct name or table, such as Pile or piles.
    model: String,
    models: Inject<SyncModels>,
    console: &mut Console,
) -> laravel::Result<u8> {
    let Some(table) = models.find(&model) else {
        console.error(format!(
            "No synced model named [{model}]. Add it with app.sync_models().add::<{model}>()."
        ));

        return Ok(1);
    };

    let columns = columns_of(table, table.table).await?;
    let key_type = columns
        .iter()
        .find(|(name, _)| name == table.key)
        .map(|(_, kind)| kind.as_str());

    if !key_type.is_some_and(|kind| STRING_KEY_TYPES.contains(&kind)) {
        console.error(format!(
            "{}.{} is {}. The protocol needs a string id, such as a ULID.",
            table.table,
            table.key,
            key_type.unwrap_or("missing")
        ));

        return Ok(1);
    }

    let mut missing: Vec<&str> = table
        .columns()
        .filter(|column| !columns.iter().any(|(name, _)| name == column))
        .collect();
    let mut seen = std::collections::HashSet::new();
    missing.retain(|column| seen.insert(*column));

    if !missing.is_empty() {
        console.error(format!(
            "{} has no column {}, which the model syncs.",
            table.table,
            missing.join(", ")
        ));

        return Ok(1);
    }

    for parent in table.parents() {
        let parent_columns = columns_of(table, parent.table).await?;
        let missing: Vec<&str> = std::iter::once("id")
            .chain(parent.columns.iter().copied())
            .filter(|column| !parent_columns.iter().any(|(name, _)| name == column))
            .collect();

        if !missing.is_empty() {
            console.error(format!(
                "{} has no column {}, which a group of {} follows.",
                parent.table,
                missing.join(", "),
                table.table
            ));

            return Ok(1);
        }
    }

    let add_deleted_at = table
        .deleted_at
        .filter(|deleted_at| !columns.iter().any(|(name, _)| name == deleted_at));

    if add_deleted_at.is_none() && trigger_state(table).await? == TriggerState::Current {
        console.info(format!(
            "{} already has every column the protocol needs and a current sync trigger.",
            table.table
        ));

        return Ok(0);
    }

    let path = format!(
        "database/migrations/{}_add_sync_fields_to_{}_table.rs",
        laravel::now().strftime("%Y_%m_%d_%H%M%S"),
        table.table
    );
    let file = laravel::config().app.base_path.join(&path);
    std::fs::create_dir_all(file.parent().expect("the path has a directory"))?;
    OpenOptions::new()
        .write(true)
        .create_new(true)
        .open(&file)?
        .write_all(migration(table, add_deleted_at).as_bytes())?;

    console.success(format!(
        "Migration [{path}] created. Rebuild, then run migrate."
    ));

    Ok(0)
}

/// Check that every synced model's table has the trigger its declaration compiles to.
#[command("sync:check")]
pub async fn check(models: Inject<SyncModels>, console: &mut Console) -> laravel::Result<u8> {
    let mut failed = false;

    for table in models.iter() {
        match trigger_state(table).await? {
            TriggerState::Current => console.info(format!("{} OK", table.model)),
            _ => {
                failed = true;
                console.error(format!(
                    "{} has no current sync trigger, so its writes do not reach sync_changes with their groups. Run make:sync-fields for it and migrate.",
                    table.model
                ));
            }
        }
    }

    Ok(u8::from(failed))
}

/// Each column of the table `name`, on the synced table's connection, and its Postgres type.
async fn columns_of(table: &SyncedTable, name: &str) -> laravel::Result<Vec<(String, String)>> {
    let connection = match table.connection {
        Some(name) => db::connection(name)?,
        None => db::default_connection()?,
    };

    db::query!(
        connection,
        "SELECT column_name::text, data_type::text FROM information_schema.columns
        WHERE table_schema = current_schema() AND table_name = {name} ORDER BY ordinal_position"
    )
    .select()
    .await?
    .iter()
    .map(|row| Ok((row.try_get(0)?, row.try_get(1)?)))
    .collect()
}

/// A forward-only migration, as Laravel Rust's are. A raw string with a delimiter the SQL lacks
/// holds the trigger SQL as written.
fn migration(table: &SyncedTable, add_deleted_at: Option<&str>) -> String {
    let sql = trigger_sql(table);
    let hashes = "#".repeat(
        (1..)
            .find(|n| !sql.contains(&format!("\"{}", "#".repeat(*n))))
            .expect("a delimiter"),
    );
    let add_column = if let Some(column) = add_deleted_at {
        format!(
            "    tx.schema()
        .alter({table:?}, |table| {{
            table.timestamp({column:?}).nullable();
        }})
        .await?;

",
            table = table.table,
        )
    } else {
        String::new()
    };

    format!(
        "use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {{
{add_column}    tx.query(r{hashes}\"{sql}\"{hashes}).unprepared().await?;

    Ok(())
}}
"
    )
}

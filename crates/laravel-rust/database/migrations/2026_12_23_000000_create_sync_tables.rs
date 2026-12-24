use laravel::db::{Driver, Transaction};

/// Runs the protocol's DDL as written, as the PHP package does, so both servers create the same
/// tables.
pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    if tx.driver() != Driver::Postgres {
        return Err(laravel::Error::msg("offline sync needs Postgres; protocol version 1 supports no other database"));
    }

    tx.query(crate::SYNC_TABLES_SQL).unprepared().await?;

    Ok(())
}

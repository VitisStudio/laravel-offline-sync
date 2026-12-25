use laravel::db::Transaction;

/// The `crew_jobs` fixture table of conformance/README.md, which has integer keys.
pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("crew_jobs", |table| {
            table.id();
            table.big_integer("company_id");
            table.text("name").nullable();
            table.timestamp("deleted_at").nullable();
            table.timestamps();
        })
        .await
}

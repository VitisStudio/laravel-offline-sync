use laravel::db::Transaction;

/// The `pile_checks` fixture table of conformance/README.md, which has no deleted_at.
pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("pile_checks", |table| {
            table.ulid("id").primary();
            table.ulid("pile_id").index();
            table.text("result").nullable();
            table.timestamps();
        })
        .await
}

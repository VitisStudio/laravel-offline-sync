use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("piles", |table| {
            table.ulid("id").primary();
            table.big_integer("company_id");
            table.big_integer("project_id");
            table.text("status").nullable();
            table.timestamps();
        })
        .await
}

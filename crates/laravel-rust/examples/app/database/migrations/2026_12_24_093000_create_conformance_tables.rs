use laravel::db::Transaction;

/// The rest of the fixture tables of conformance/README.md, and the test build's users.
pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("piles", |table| {
            table.text("notes").nullable();
            table.big_integer("hours").nullable();
            table.boolean("approved").default(false);
        })
        .await?;

    tx.schema()
        .create("pile_photos", |table| {
            table.ulid("id").primary();
            table.ulid("pile_id");
            table.text("caption").nullable();
            table.timestamp("deleted_at").nullable();
            table.timestamps();
        })
        .await?;

    tx.schema()
        .create("test_users", |table| {
            table.id();
            table.text("key").unique();
            table.text("groups");
            table.text("api_token").unique();
        })
        .await
}

use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.query(r#"CREATE OR REPLACE FUNCTION "piles_sync_groups"(new "piles") RETURNS text[] LANGUAGE sql STABLE AS $sync$
SELECT ARRAY['company:' || new."company_id", 'project:' || new."project_id"]::text[]
$sync$;

CREATE OR REPLACE FUNCTION "piles_sync_log"() RETURNS trigger LANGUAGE plpgsql AS $sync$
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change('piles', NEW."id"::text, 'create', "piles_sync_groups"(NEW), ARRAY['company_id', 'project_id', 'status', 'notes', 'hours', 'approved']::text[]);
	ELSIF TG_OP = 'DELETE' THEN
		PERFORM sync_log_change('piles', OLD."id"::text, 'delete', "piles_sync_groups"(OLD), '{}');
	ELSE
		PERFORM sync_log_update('piles', NEW."id"::text, OLD."deleted_at" IS NOT NULL, NEW."deleted_at" IS NOT NULL, "piles_sync_groups"(OLD), "piles_sync_groups"(NEW), array_remove(ARRAY[
			CASE WHEN NEW."company_id" IS DISTINCT FROM OLD."company_id" THEN 'company_id' END,
			CASE WHEN NEW."project_id" IS DISTINCT FROM OLD."project_id" THEN 'project_id' END,
			CASE WHEN NEW."status" IS DISTINCT FROM OLD."status" THEN 'status' END,
			CASE WHEN NEW."notes" IS DISTINCT FROM OLD."notes" THEN 'notes' END,
			CASE WHEN NEW."hours" IS DISTINCT FROM OLD."hours" THEN 'hours' END,
			CASE WHEN NEW."approved" IS DISTINCT FROM OLD."approved" THEN 'approved' END
		]::text[], NULL));
	END IF;

	RETURN NULL;
END
$sync$;

DROP TRIGGER IF EXISTS "piles_sync" ON "piles";
CREATE CONSTRAINT TRIGGER "piles_sync" AFTER INSERT OR UPDATE OR DELETE ON "piles"
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION "piles_sync_log"();

DROP TRIGGER IF EXISTS "piles_sync_truncate" ON "piles";
CREATE TRIGGER "piles_sync_truncate" BEFORE TRUNCATE ON "piles" FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();"#).unprepared().await?;

    Ok(())
}

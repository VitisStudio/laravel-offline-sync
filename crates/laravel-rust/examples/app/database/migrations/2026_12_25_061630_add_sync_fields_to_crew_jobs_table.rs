use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.query(r#"CREATE OR REPLACE FUNCTION "crew_jobs_sync_groups"(new "crew_jobs") RETURNS text[] LANGUAGE sql STABLE AS $sync$
SELECT ARRAY['company:' || new."company_id"]::text[]
$sync$;

CREATE OR REPLACE FUNCTION "crew_jobs_sync_log"() RETURNS trigger LANGUAGE plpgsql AS $sync$
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change('crew_jobs', NEW."id"::text, 'create', "crew_jobs_sync_groups"(NEW), ARRAY['company_id', 'name']::text[]);
	ELSIF TG_OP = 'DELETE' THEN
		PERFORM sync_log_change('crew_jobs', OLD."id"::text, 'delete', "crew_jobs_sync_groups"(OLD), '{}');
	ELSE
		PERFORM sync_log_update('crew_jobs', NEW."id"::text, OLD."deleted_at" IS NOT NULL, NEW."deleted_at" IS NOT NULL, "crew_jobs_sync_groups"(OLD), "crew_jobs_sync_groups"(NEW), array_remove(ARRAY[
			CASE WHEN NEW."company_id" IS DISTINCT FROM OLD."company_id" THEN 'company_id' END,
			CASE WHEN NEW."name" IS DISTINCT FROM OLD."name" THEN 'name' END
		]::text[], NULL));
	END IF;

	RETURN NULL;
END
$sync$;

DROP TRIGGER IF EXISTS "crew_jobs_sync" ON "crew_jobs";
CREATE CONSTRAINT TRIGGER "crew_jobs_sync" AFTER INSERT OR UPDATE OR DELETE ON "crew_jobs"
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION "crew_jobs_sync_log"();

DROP TRIGGER IF EXISTS "crew_jobs_sync_truncate" ON "crew_jobs";
CREATE TRIGGER "crew_jobs_sync_truncate" BEFORE TRUNCATE ON "crew_jobs" FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();
DELETE FROM sync_record_groups WHERE table_name = 'crew_jobs';
INSERT INTO sync_record_groups (table_name, record_id, groups)
SELECT 'crew_jobs', t."id"::text, array_remove("crew_jobs_sync_groups"(t), NULL) FROM "crew_jobs" t;"#).unprepared().await?;

    Ok(())
}

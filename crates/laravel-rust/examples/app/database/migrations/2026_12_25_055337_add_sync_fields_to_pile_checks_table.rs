use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.query(r#"CREATE OR REPLACE FUNCTION "pile_checks_sync_groups"(new "pile_checks") RETURNS text[] LANGUAGE sql STABLE AS $sync$
SELECT ARRAY['company:' || ((SELECT company_id FROM piles WHERE id = NEW.pile_id)), 'project:' || ((SELECT project_id FROM piles WHERE id = NEW.pile_id))]::text[]
$sync$;

CREATE OR REPLACE FUNCTION "pile_checks_sync_log"() RETURNS trigger LANGUAGE plpgsql AS $sync$
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change('pile_checks', NEW."id"::text, 'create', "pile_checks_sync_groups"(NEW), ARRAY['pile_id', 'result']::text[]);
	ELSIF TG_OP = 'DELETE' THEN
		PERFORM sync_log_change('pile_checks', OLD."id"::text, 'delete', "pile_checks_sync_groups"(OLD), '{}');
	ELSE
		PERFORM sync_log_update('pile_checks', NEW."id"::text, false, false, "pile_checks_sync_groups"(OLD), "pile_checks_sync_groups"(NEW), array_remove(ARRAY[
			CASE WHEN NEW."pile_id" IS DISTINCT FROM OLD."pile_id" THEN 'pile_id' END,
			CASE WHEN NEW."result" IS DISTINCT FROM OLD."result" THEN 'result' END
		]::text[], NULL));
	END IF;

	RETURN NULL;
END
$sync$;

DROP TRIGGER IF EXISTS "pile_checks_sync" ON "pile_checks";
CREATE CONSTRAINT TRIGGER "pile_checks_sync" AFTER INSERT OR UPDATE OR DELETE ON "pile_checks"
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION "pile_checks_sync_log"();

DROP TRIGGER IF EXISTS "pile_checks_sync_truncate" ON "pile_checks";
CREATE TRIGGER "pile_checks_sync_truncate" BEFORE TRUNCATE ON "pile_checks" FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();
DELETE FROM sync_record_groups WHERE table_name = 'pile_checks';
INSERT INTO sync_record_groups (table_name, record_id, groups)
SELECT 'pile_checks', t."id"::text, array_remove("pile_checks_sync_groups"(t), NULL) FROM "pile_checks" t;"#).unprepared().await?;

    Ok(())
}

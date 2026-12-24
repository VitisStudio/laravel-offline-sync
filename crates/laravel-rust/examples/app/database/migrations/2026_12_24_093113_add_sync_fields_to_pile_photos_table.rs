use laravel::db::Transaction;

pub async fn migrate(tx: &mut Transaction<'_>) -> laravel::Result<()> {
    tx.query(r#"CREATE OR REPLACE FUNCTION "pile_photos_sync_groups"(new "pile_photos") RETURNS text[] LANGUAGE sql STABLE AS $sync$
SELECT ARRAY['company:' || ((SELECT company_id FROM piles WHERE id = NEW.pile_id)), 'project:' || ((SELECT project_id FROM piles WHERE id = NEW.pile_id))]::text[]
$sync$;

CREATE OR REPLACE FUNCTION "pile_photos_sync_log"() RETURNS trigger LANGUAGE plpgsql AS $sync$
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change('pile_photos', NEW."id"::text, 'create', "pile_photos_sync_groups"(NEW), ARRAY['pile_id', 'caption']::text[]);
	ELSIF TG_OP = 'DELETE' THEN
		PERFORM sync_log_change('pile_photos', OLD."id"::text, 'delete', "pile_photos_sync_groups"(OLD), '{}');
	ELSE
		PERFORM sync_log_update('pile_photos', NEW."id"::text, OLD."deleted_at" IS NOT NULL, NEW."deleted_at" IS NOT NULL, "pile_photos_sync_groups"(OLD), "pile_photos_sync_groups"(NEW), array_remove(ARRAY[
			CASE WHEN NEW."pile_id" IS DISTINCT FROM OLD."pile_id" THEN 'pile_id' END,
			CASE WHEN NEW."caption" IS DISTINCT FROM OLD."caption" THEN 'caption' END
		]::text[], NULL));
	END IF;

	RETURN NULL;
END
$sync$;

DROP TRIGGER IF EXISTS "pile_photos_sync" ON "pile_photos";
CREATE CONSTRAINT TRIGGER "pile_photos_sync" AFTER INSERT OR UPDATE OR DELETE ON "pile_photos"
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION "pile_photos_sync_log"();

DROP TRIGGER IF EXISTS "pile_photos_sync_truncate" ON "pile_photos";
CREATE TRIGGER "pile_photos_sync_truncate" BEFORE TRUNCATE ON "pile_photos" FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();"#).unprepared().await?;

    Ok(())
}

-- piles
CREATE OR REPLACE FUNCTION "piles_sync_groups"(new "piles") RETURNS text[] LANGUAGE sql STABLE AS $sync$
SELECT ARRAY['company:' || new."company_id", 'project:' || new."project_id"]::text[]
$sync$;

CREATE OR REPLACE FUNCTION "piles_sync_log"() RETURNS trigger LANGUAGE plpgsql AS $sync$
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change('piles', NEW."id"::text, 'create', "piles_sync_groups"(NEW), ARRAY['project_id', 'status', 'notes', 'hours']::text[]);
	ELSIF TG_OP = 'DELETE' THEN
		PERFORM sync_log_change('piles', OLD."id"::text, 'delete', "piles_sync_groups"(OLD), '{}');
	ELSE
		PERFORM sync_log_update('piles', NEW."id"::text, OLD."deleted_at" IS NOT NULL, NEW."deleted_at" IS NOT NULL, "piles_sync_groups"(OLD), "piles_sync_groups"(NEW), array_remove(ARRAY[
			CASE WHEN NEW."project_id" IS DISTINCT FROM OLD."project_id" THEN 'project_id' END,
			CASE WHEN NEW."status" IS DISTINCT FROM OLD."status" THEN 'status' END,
			CASE WHEN NEW."notes" IS DISTINCT FROM OLD."notes" THEN 'notes' END,
			CASE WHEN NEW."hours" IS DISTINCT FROM OLD."hours" THEN 'hours' END
		]::text[], NULL));
	END IF;

	RETURN NULL;
END
$sync$;

DROP TRIGGER IF EXISTS "piles_sync" ON "piles";
CREATE CONSTRAINT TRIGGER "piles_sync" AFTER INSERT OR UPDATE OR DELETE ON "piles"
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION "piles_sync_log"();

DROP TRIGGER IF EXISTS "piles_sync_truncate" ON "piles";
CREATE TRIGGER "piles_sync_truncate" BEFORE TRUNCATE ON "piles" FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();
DELETE FROM sync_record_groups WHERE table_name = 'piles';
INSERT INTO sync_record_groups (table_name, record_id, groups)
SELECT 'piles', t."id"::text, array_remove("piles_sync_groups"(t), NULL) FROM "piles" t;
-- pile_photos
CREATE OR REPLACE FUNCTION "pile_photos_sync_groups"(new "pile_photos") RETURNS text[] LANGUAGE sql STABLE AS $sync$
SELECT ARRAY['public', 'project:' || ((SELECT project_id FROM piles WHERE id = NEW.pile_id)), 'o''brien:' || new."pile_id"]::text[]
$sync$;

CREATE OR REPLACE FUNCTION "pile_photos_sync_log"() RETURNS trigger LANGUAGE plpgsql AS $sync$
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change('pile_photos', NEW."id"::text, 'create', "pile_photos_sync_groups"(NEW), ARRAY['caption']::text[]);
	ELSIF TG_OP = 'DELETE' THEN
		PERFORM sync_log_change('pile_photos', OLD."id"::text, 'delete', "pile_photos_sync_groups"(OLD), '{}');
	ELSE
		PERFORM sync_log_update('pile_photos', NEW."id"::text, OLD."removed_at" IS NOT NULL, NEW."removed_at" IS NOT NULL, "pile_photos_sync_groups"(OLD), "pile_photos_sync_groups"(NEW), array_remove(ARRAY[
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
CREATE TRIGGER "pile_photos_sync_truncate" BEFORE TRUNCATE ON "pile_photos" FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();
DELETE FROM sync_record_groups WHERE table_name = 'pile_photos';
INSERT INTO sync_record_groups (table_name, record_id, groups)
SELECT 'pile_photos', t."id"::text, array_remove("pile_photos_sync_groups"(t), NULL) FROM "pile_photos" t;
-- pile_checks
CREATE OR REPLACE FUNCTION "pile_checks_sync_groups"(new "pile_checks") RETURNS text[] LANGUAGE sql STABLE AS $sync$
SELECT ARRAY['company:' || (SELECT p."company_id" FROM "piles" p WHERE p."id" = new."pile_id"), 'project:' || (SELECT p."project_id" FROM "piles" p WHERE p."id" = new."pile_id")]::text[]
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
CREATE OR REPLACE FUNCTION "pile_checks_sync_follow_pile_id"() RETURNS trigger LANGUAGE plpgsql AS $sync$
BEGIN
	IF NEW."company_id" IS NOT DISTINCT FROM OLD."company_id" AND NEW."project_id" IS NOT DISTINCT FROM OLD."project_id" THEN
		RETURN NULL;
	END IF;

	PERFORM sync_log_update('pile_checks', c."id"::text, false, false, "pile_checks_sync_groups"(c), "pile_checks_sync_groups"(c), '{}')
	FROM "pile_checks" c WHERE c."pile_id" = NEW."id";

	RETURN NULL;
END
$sync$;

DROP TRIGGER IF EXISTS "pile_checks_sync_follow_pile_id" ON "piles";
CREATE CONSTRAINT TRIGGER "pile_checks_sync_follow_pile_id" AFTER UPDATE OF "company_id", "project_id" ON "piles"
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION "pile_checks_sync_follow_pile_id"();
DELETE FROM sync_record_groups WHERE table_name = 'pile_checks';
INSERT INTO sync_record_groups (table_name, record_id, groups)
SELECT 'pile_checks', t."id"::text, array_remove("pile_checks_sync_groups"(t), NULL) FROM "pile_checks" t;
-- piles
CREATE OR REPLACE FUNCTION "piles_sync_groups"(new "piles") RETURNS text[] LANGUAGE sql STABLE AS $sync$
SELECT ARRAY['company:' || new."company_id", 'project:' || new."project_id"]::text[]
$sync$;

CREATE OR REPLACE FUNCTION "piles_sync_log"() RETURNS trigger LANGUAGE plpgsql AS $sync$
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change('piles', NEW."id"::text, 'create', "piles_sync_groups"(NEW), ARRAY['project_id', 'status', 'notes', 'hours', 'deleted_at']::text[]);
	ELSIF TG_OP = 'DELETE' THEN
		PERFORM sync_log_change('piles', OLD."id"::text, 'delete', "piles_sync_groups"(OLD), '{}');
	ELSE
		PERFORM sync_log_update('piles', NEW."id"::text, false, false, "piles_sync_groups"(OLD), "piles_sync_groups"(NEW), array_remove(ARRAY[
			CASE WHEN NEW."project_id" IS DISTINCT FROM OLD."project_id" THEN 'project_id' END,
			CASE WHEN NEW."status" IS DISTINCT FROM OLD."status" THEN 'status' END,
			CASE WHEN NEW."notes" IS DISTINCT FROM OLD."notes" THEN 'notes' END,
			CASE WHEN NEW."hours" IS DISTINCT FROM OLD."hours" THEN 'hours' END,
			CASE WHEN NEW."deleted_at" IS DISTINCT FROM OLD."deleted_at" THEN 'deleted_at' END
		]::text[], NULL));
	END IF;

	RETURN NULL;
END
$sync$;

DROP TRIGGER IF EXISTS "piles_sync" ON "piles";
CREATE CONSTRAINT TRIGGER "piles_sync" AFTER INSERT OR UPDATE OR DELETE ON "piles"
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION "piles_sync_log"();

DROP TRIGGER IF EXISTS "piles_sync_truncate" ON "piles";
CREATE TRIGGER "piles_sync_truncate" BEFORE TRUNCATE ON "piles" FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();
DELETE FROM sync_record_groups WHERE table_name = 'piles';
INSERT INTO sync_record_groups (table_name, record_id, groups)
SELECT 'piles', t."id"::text, array_remove("piles_sync_groups"(t), NULL) FROM "piles" t;

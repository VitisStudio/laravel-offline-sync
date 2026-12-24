<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION "installs_sync_groups"(new "installs") RETURNS text[] LANGUAGE sql STABLE AS $sync$
SELECT ARRAY['company:' || new."company_id"]::text[]
$sync$;

CREATE OR REPLACE FUNCTION "installs_sync_log"() RETURNS trigger LANGUAGE plpgsql AS $sync$
BEGIN
	IF TG_OP = 'INSERT' THEN
		PERFORM sync_log_change('installs', NEW."id"::text, 'create', "installs_sync_groups"(NEW), ARRAY['name']::text[]);
	ELSIF TG_OP = 'DELETE' THEN
		PERFORM sync_log_change('installs', OLD."id"::text, 'delete', "installs_sync_groups"(OLD), '{}');
	ELSE
		PERFORM sync_log_update('installs', NEW."id"::text, OLD."deleted_at" IS NOT NULL, NEW."deleted_at" IS NOT NULL, "installs_sync_groups"(OLD), "installs_sync_groups"(NEW), array_remove(ARRAY[
			CASE WHEN NEW."name" IS DISTINCT FROM OLD."name" THEN 'name' END
		]::text[], NULL));
	END IF;

	RETURN NULL;
END
$sync$;

DROP TRIGGER IF EXISTS "installs_sync" ON "installs";
CREATE CONSTRAINT TRIGGER "installs_sync" AFTER INSERT OR UPDATE OR DELETE ON "installs"
DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION "installs_sync_log"();

DROP TRIGGER IF EXISTS "installs_sync_truncate" ON "installs";
CREATE TRIGGER "installs_sync_truncate" BEFORE TRUNCATE ON "installs" FOR EACH STATEMENT EXECUTE FUNCTION sync_refuse_truncate();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS "installs_sync_truncate" ON "installs";
DROP TRIGGER IF EXISTS "installs_sync" ON "installs";
DROP FUNCTION IF EXISTS "installs_sync_log"();
DROP FUNCTION IF EXISTS "installs_sync_groups"("installs");
SQL);
    }
};

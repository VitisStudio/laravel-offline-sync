<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/*
 * The sync tables and the shared trigger functions, from the connection's sync driver. For
 * Postgres that is database/sql/pgsql.sql, a copy of protocol/sql/sync_tables.sql, which
 * tests/Feature/SyncTablesTest.php diffs against the original.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(OfflineSync::driver()->installSql());
    }

    public function down(): void
    {
        DB::unprepared(OfflineSync::driver()->uninstallSql());
    }
};

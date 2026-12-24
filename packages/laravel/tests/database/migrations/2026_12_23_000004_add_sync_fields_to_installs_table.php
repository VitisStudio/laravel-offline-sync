<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\Install;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new Install)));
    }

    public function down(): void
    {
        DB::unprepared(OfflineSync::driver()->dropTriggerSql(SyncedTable::of(new Install)));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\CrewJob;

/** A table with a bigint key, synced and capped as make:sync-fields and sync:install leave it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crew_jobs', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $synced = SyncedTable::of(new CrewJob);
        DB::unprepared(OfflineSync::driver()->triggerSql($synced));
        OfflineSync::driver()->capKeys($synced);
    }

    public function down(): void
    {
        DB::unprepared(OfflineSync::driver()->dropTriggerSql(SyncedTable::of(new CrewJob)));
        Schema::dropIfExists('crew_jobs');
        Schema::dropIfExists('crew_jobs_sync_keys');
    }
};

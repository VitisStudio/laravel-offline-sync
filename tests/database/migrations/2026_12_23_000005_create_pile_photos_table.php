<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\PilePhoto;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pile_photos', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('pile_id', 26)->index();
            $table->string('caption')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new PilePhoto)));
    }

    public function down(): void
    {
        DB::unprepared(OfflineSync::driver()->dropTriggerSql(SyncedTable::of(new PilePhoto)));
        Schema::dropIfExists('pile_photos');
    }
};

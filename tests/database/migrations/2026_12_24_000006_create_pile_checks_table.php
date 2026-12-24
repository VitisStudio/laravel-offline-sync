<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\PileCheck;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pile_checks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('pile_id', 26)->index();
            $table->string('result')->nullable();
            $table->timestamps();
        });

        DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new PileCheck)));
    }

    public function down(): void
    {
        DB::unprepared(OfflineSync::driver()->dropTriggerSql(SyncedTable::of(new PileCheck)));
        Schema::dropIfExists('pile_checks');
    }
};

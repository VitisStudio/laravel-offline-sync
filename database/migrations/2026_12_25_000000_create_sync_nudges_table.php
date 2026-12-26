<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use VitisStudio\OfflineSync\Nudge\NudgeStore;

/*
 * The version that the nudges have reached, in one row, so every process that nudges starts from
 * the same place. It is this package's own table, not the protocol's, so the protocol DDL that the
 * Rust server ships stays as it is. It starts at the newest version, so an install that already
 * holds changes does not nudge for them all at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_nudges', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->bigInteger('nudged_through');
        });

        Schema::getConnection()->table('sync_nudges')->insert(['id' => 1, 'nudged_through' => app(NudgeStore::class)->head()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_nudges');
    }
};

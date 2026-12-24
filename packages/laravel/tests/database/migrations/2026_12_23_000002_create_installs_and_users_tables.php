<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->string('name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('test_users', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->jsonb('groups');
            $table->string('api_token')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('test_users');
        Schema::dropIfExists('installs');
    }
};

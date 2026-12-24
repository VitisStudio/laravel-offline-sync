<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('piles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('project_id');
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('hours')->nullable();
            $table->boolean('approved')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('piles');
    }
};

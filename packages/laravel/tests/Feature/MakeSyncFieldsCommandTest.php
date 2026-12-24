<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use VitisStudio\OfflineSync\Tests\Fixtures\Crew;
use VitisStudio\OfflineSync\Tests\Fixtures\Machine;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;

uses(RefreshDatabase::class);

/** @return list<string> */
function syncFieldMigrations(): array
{
    return File::glob(database_path('migrations/*_add_sync_fields_to_*_table.php'));
}

afterEach(fn () => File::delete(syncFieldMigrations()));

it('writes a migration that adds a nullable deleted_at', function () {
    Schema::create('crews', fn (Blueprint $table) => $table->ulid('id')->primary());

    $this->artisan('make:sync-fields', ['model' => Crew::class])->assertSuccessful();

    expect(syncFieldMigrations())->toHaveCount(1);

    $this->artisan('migrate', ['--path' => syncFieldMigrations()[0], '--realpath' => true])->assertSuccessful();

    $deletedAt = collect(Schema::getColumns('crews'))->firstWhere('name', 'deleted_at');

    expect($deletedAt)->toMatchArray(['nullable' => true, 'type_name' => 'timestamp']);
});

it('writes nothing for a table that already has every column', function () {
    $this->artisan('make:sync-fields', ['model' => Pile::class])
        ->expectsOutputToContain('already has every column')
        ->assertSuccessful();

    expect(syncFieldMigrations())->toBe([]);
});

it('refuses a table whose id is not a string', function () {
    Schema::create('machines', fn (Blueprint $table) => $table->id());

    $this->artisan('make:sync-fields', ['model' => Machine::class])
        ->expectsOutputToContain('machines.id is int8')
        ->assertFailed();

    expect(syncFieldMigrations())->toBe([]);
});

it('refuses a name that is not an Eloquent model', function () {
    $this->artisan('make:sync-fields', ['model' => 'Nope'])->assertFailed();
});

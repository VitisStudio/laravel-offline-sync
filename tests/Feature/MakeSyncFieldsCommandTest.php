<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Drivers\TriggerState;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\Crew;
use VitisStudio\OfflineSync\Tests\Fixtures\CrewJob;
use VitisStudio\OfflineSync\Tests\Fixtures\Machine;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Fixtures\PileCheck;
use VitisStudio\OfflineSync\Tests\Fixtures\Rig;

usesCommittedWrites();

/** @return list<string> */
function syncFieldMigrations(): array
{
    return File::glob(database_path('migrations/*_add_sync_fields_to_*_table.php'));
}

function migrateGenerated(): void
{
    test()->artisan('migrate', ['--path' => syncFieldMigrations()[0], '--realpath' => true])->assertSuccessful();
}

function pileTrigger(): TriggerState
{
    return OfflineSync::driver()->triggerState(SyncedTable::of(new Pile));
}

afterEach(fn () => File::delete(syncFieldMigrations()));

it('writes a migration that adds a nullable deleted_at and a trigger that logs the table', function () {
    Schema::create('rigs', function (Blueprint $table) {
        $table->ulid('id')->primary();
        $table->string('pile_id');
        $table->string('name');
        $table->timestamps();
    });

    $this->artisan('make:sync-fields', ['model' => Rig::class])->assertSuccessful();
    migrateGenerated();

    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);
    $rig = Rig::create(['pile_id' => $pile->id, 'name' => 'Crane 2']);

    expect(collect(Schema::getColumns('rigs'))->firstWhere('name', 'deleted_at'))->toMatchArray(['nullable' => true, 'type_name' => 'timestamp'])
        ->and(loggedChanges()[1])->toBe(['version' => 2, 'table' => 'rigs', 'id' => $rig->id, 'op' => 'create', 'groups' => ['project:12']])
        ->and(fieldVersions($rig->id))->toBe(['name' => 2])
        ->and(fn () => Rig::create(['pile_id' => 'no-such-pile', 'name' => 'Crane 3']))->toThrow(QueryException::class, 'has no sync groups')
        ->and(Rig::count())->toBe(1);
});

it('adds no deleted_at for a model without SoftDeletes, and its trigger logs updates and hard deletes', function () {
    DB::unprepared(OfflineSync::driver()->dropTriggerSql(SyncedTable::of(new PileCheck)));

    $this->artisan('make:sync-fields', ['model' => PileCheck::class])->assertSuccessful();
    migrateGenerated();

    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);
    $check = PileCheck::create(['pile_id' => $pile->id, 'result' => 'pass']);
    $check->update(['result' => 'fail']);
    $check->delete();

    expect(file_get_contents(syncFieldMigrations()[0]))->not->toContain('softDeletes')
        ->and(Schema::hasColumn('pile_checks', 'deleted_at'))->toBeFalse()
        ->and(array_column(array_slice(loggedChanges(), 1), 'op'))->toBe(['create', 'update', 'delete'])
        ->and(OfflineSync::driver()->triggerState(SyncedTable::of(new PileCheck)))->toBe(TriggerState::Current);
});

it('writes nothing for a table that already has every column and a current trigger', function () {
    $this->artisan('make:sync-fields', ['model' => Pile::class])
        ->expectsOutputToContain('already has every column the protocol needs and a current sync trigger')
        ->assertSuccessful();

    expect(syncFieldMigrations())->toBe([]);
});

it('replaces a stale trigger, and restores the old one on rollback', function () {
    DB::unprepared(<<<'SQL'
        CREATE OR REPLACE FUNCTION piles_sync_groups(new piles) RETURNS text[] LANGUAGE sql STABLE AS $$ SELECT ARRAY['company:' || new.company_id] $$
        SQL);
    $stale = pileTrigger();

    $this->artisan('make:sync-fields', ['model' => Pile::class])->assertSuccessful();
    migrateGenerated();
    $replaced = pileTrigger();

    $this->artisan('migrate:rollback', ['--path' => syncFieldMigrations()[0], '--realpath' => true])->assertSuccessful();

    expect([$stale, $replaced, pileTrigger()])->toBe([TriggerState::Stale, TriggerState::Current, TriggerState::Stale])
        ->and(DB::scalar("SELECT prosrc FROM pg_proc WHERE proname = 'piles_sync_groups'"))->toBe(" SELECT ARRAY['company:' || new.company_id] ");
});

it('refuses a table that lacks a column the model syncs', function () {
    Schema::create('rigs', fn (Blueprint $table) => $table->ulid('id')->primary());

    $this->artisan('make:sync-fields', ['model' => Rig::class])
        ->expectsOutputToContain('rigs has no column name')
        ->assertFailed();

    expect(syncFieldMigrations())->toBe([]);
});

it('refuses a model that is not Syncable', function () {
    Schema::create('crews', fn (Blueprint $table) => $table->ulid('id')->primary());

    $this->artisan('make:sync-fields', ['model' => Crew::class])
        ->expectsOutputToContain('does not use')
        ->assertFailed();
});

it('writes the trigger of a table with a bigint id, which logs the id as text', function () {
    DB::unprepared(OfflineSync::driver()->dropTriggerSql(SyncedTable::of(new CrewJob)));

    $this->artisan('make:sync-fields', ['model' => CrewJob::class])->assertSuccessful();
    migrateGenerated();
    $job = CrewJob::create(['company_id' => 3, 'name' => 'Dig']);

    expect(loggedChanges())->toBe([['version' => 1, 'table' => 'crew_jobs', 'id' => (string) $job->id, 'op' => 'create', 'groups' => ['company:3']]]);
});

it('refuses a table whose id is neither a string nor a bigint', function () {
    Schema::create('machines', fn (Blueprint $table) => $table->integer('id')->primary());

    $this->artisan('make:sync-fields', ['model' => Machine::class])
        ->expectsOutputToContain('machines.id is int4')
        ->assertFailed();

    expect(syncFieldMigrations())->toBe([]);
});

it('refuses a name that is not an Eloquent model', function () {
    $this->artisan('make:sync-fields', ['model' => 'Nope'])->assertFailed();
});

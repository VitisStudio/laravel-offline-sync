<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Drivers\PostgresDriver;
use VitisStudio\OfflineSync\Drivers\UnsupportedDatabase;
use VitisStudio\OfflineSync\Facades\OfflineSync;

uses(RefreshDatabase::class);

it('picks the Postgres driver for a pgsql connection', function () {
    expect(OfflineSync::driver())->toBeInstanceOf(PostgresDriver::class);
});

it('refuses a database it has no driver for, before sync:install creates anything', function () {
    config(['database.connections.lite' => ['driver' => 'sqlite', 'database' => ':memory:'], 'database.default' => 'lite']);

    expect(fn () => OfflineSync::driver())->toThrow(UnsupportedDatabase::class, 'uses [sqlite]')
        ->and(fn () => $this->artisan('sync:install'))->toThrow(UnsupportedDatabase::class);
});

it('still fails loudly when a server migrates on a database it has no driver for', function () {
    config(['database.connections.lite' => ['driver' => 'sqlite', 'database' => ':memory:'], 'database.default' => 'lite']);

    expect(fn () => $this->artisan('migrate'))->toThrow(UnsupportedDatabase::class, 'uses [sqlite]');
});

it('stores groups in the column type it names, and finds the changes that share a group', function () {
    $driver = OfflineSync::driver();
    DB::table('sync_changes')->insert([
        ['table_name' => 'piles', 'record_id' => 'a', 'op' => 'create', 'groups' => '{company:7,project:12}'],
        ['table_name' => 'piles', 'record_id' => 'b', 'op' => 'create', 'groups' => '{company:8}'],
    ]);

    [$overlap, $bindings] = $driver->groupsOverlap('groups', ['project:12', 'project:99']);

    expect(DB::scalar("SELECT format_type(atttypid, atttypmod) FROM pg_attribute WHERE attrelid = 'sync_changes'::regclass AND attname = 'groups'"))->toBe($driver->groupsColumnType())
        ->and(DB::table('sync_changes')->whereRaw($overlap, $bindings)->pluck('record_id')->all())->toBe(['a']);
});

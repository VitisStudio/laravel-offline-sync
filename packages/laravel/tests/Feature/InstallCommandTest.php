<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use VitisStudio\OfflineSync\Protocol;

afterEach(fn () => File::delete(config_path('offline-sync.php')));

it('publishes the config and creates the five sync tables', function () {
    $this->artisan('db:wipe')->assertSuccessful();

    $this->artisan('sync:install')->assertSuccessful();

    expect(File::exists(config_path('offline-sync.php')))->toBeTrue()
        ->and(Schema::getTableListing(schema: 'public', schemaQualified: false))->toContain(...syncTableNames());
});

it('changes nothing when run again', function () {
    $this->artisan('db:wipe')->assertSuccessful();
    $this->artisan('sync:install')->assertSuccessful();
    DB::table('sync_user_groups')->insert(['user_id' => '1', 'group_key' => 'company:7', 'joined_version' => 1]);

    $this->artisan('sync:install')->assertSuccessful();

    expect(DB::table('sync_user_groups')->count())->toBe(1);
});

it('uses the lock key that protocol.md derives from "offsync!"', function () {
    expect(Protocol::LOCK_KEY)->toBe(unpack('J', 'offsync!')[1]);
});

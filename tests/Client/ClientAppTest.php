<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;

it('mounts no sync routes', function () {
    expect(Route::has('offline-sync.pull'))->toBeFalse()
        ->and(Route::has('offline-sync.push'))->toBeFalse()
        ->and(collect(Route::getRoutes()->getRoutes())->map->uri()->filter(fn ($uri) => str_starts_with($uri, 'sync'))->all())->toBe([]);
});

it('migrates on SQLite without the sync migrations', function () {
    $this->artisan('migrate')->assertSuccessful();

    expect(DB::getDriverName())->toBe('sqlite')
        ->and(DB::table('migrations')->pluck('migration')->filter(fn ($name) => str_contains($name, 'sync'))->all())->toBe([])
        ->and(Schema::hasTable('sync_changes'))->toBeFalse();
});

it('registers no sync commands', function () {
    expect(array_keys(Artisan::all()))->not->toContain('sync:install', 'sync:check', 'make:sync-fields', 'sync:prune', 'sync:nudge');
});

it('schedules no prune', function () {
    expect(collect(app(Schedule::class)->events())->map->command->filter(fn ($command) => str_contains($command, 'sync:prune'))->all())->toBe([]);
});

it('still boots a model that declares its synced fields', function () {
    expect((new Pile)->syncFields())->each->toBeInstanceOf(FieldPolicy::class);
});

it('authorizes no sync channel', function () {
    expect(Broadcast::driver()->getChannels()->keys()->all())->toBe([]);
});

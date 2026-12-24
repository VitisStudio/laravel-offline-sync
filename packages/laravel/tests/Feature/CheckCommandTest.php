<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use VitisStudio\OfflineSync\Tests\Fixtures\Crew;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;

uses(RefreshDatabase::class);

beforeEach(fn () => config(['offline-sync.resolver' => GroupsFromUser::class]));

it('passes when every model has a current sync trigger and a resolver is set', function () {
    config(['offline-sync.models' => [Pile::class => []]]);

    $this->artisan('sync:check')->expectsOutputToContain(Pile::class)->assertSuccessful();
});

it('fails for a model with no sync trigger', function () {
    config(['offline-sync.models' => [Pile::class => [], Crew::class => []]]);

    $this->artisan('sync:check')
        ->expectsOutputToContain(Crew::class.' has no current sync trigger')
        ->assertExitCode(1);
});

it('fails with no group resolver', function () {
    config(['offline-sync.models' => [Pile::class => []], 'offline-sync.resolver' => null]);

    $this->artisan('sync:check')->expectsOutputToContain('The group resolver does not resolve')->assertExitCode(1);
});

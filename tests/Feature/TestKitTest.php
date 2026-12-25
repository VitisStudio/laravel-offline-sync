<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Testing\InteractsWithSync;
use VitisStudio\OfflineSync\Tests\Fixtures\CommandOnlyJob;
use VitisStudio\OfflineSync\Tests\Fixtures\Crew;
use VitisStudio\OfflineSync\Tests\Fixtures\CrewJob;
use VitisStudio\OfflineSync\Tests\Fixtures\EveryCompany;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

// The test kit as an app's own suite uses it: inside RefreshDatabase's transaction, which never commits.
uses(RefreshDatabase::class, InteractsWithSync::class);

beforeEach(function () {
    config([
        'offline-sync.models' => [ConformancePile::class => ['push' => [AllowPush::class]]],
        'offline-sync.resolver' => GroupsFromUser::class,
    ]);
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));

    $this->alice = User::create(['key' => 'alice', 'groups' => ['company:1'], 'api_token' => 'alice']);
    $this->bob = User::create(['key' => 'bob', 'groups' => ['company:2'], 'api_token' => 'bob']);

    foreach ([1, 1, 2] as $company) {
        (new ConformancePile)->forceFill(['company_id' => $company, 'project_id' => 1, 'notes' => "company {$company}"])->save();
    }
});

it('passes for users who share no group', function () {
    $this->assertIsolated($this->alice, $this->bob);

    expect($this->syncPull($this->alice)->json('changes.piles.upserted'))->toHaveCount(2)
        ->and($this->syncPull($this->bob)->json('changes.piles.upserted'))->toHaveCount(1);
});

it('fails when a resolver gives both users the same rows', function () {
    config(['offline-sync.resolver' => EveryCompany::class]);

    expect(fn () => $this->assertIsolated($this->alice, $this->bob))
        ->toThrow(AssertionFailedError::class, "user {$this->alice->id} pulls no row that user {$this->bob->id} cannot also pull");
});

it('fails when one user can see none of their own rows', function () {
    $this->bob->update(['groups' => ['company:9']]);

    expect(fn () => $this->assertIsolated($this->alice, $this->bob))
        ->toThrow(AssertionFailedError::class, "user {$this->bob->id} pulls no row that user {$this->alice->id} cannot also pull");
});

it('passes when every model has its groups, a current trigger and a push pipe', function () {
    $this->assertFailsClosed();

    config(['offline-sync.models' => [ConformancePile::class => []], 'offline-sync.pipes.push' => [AllowPush::class]]);
    $this->assertFailsClosed();
});

it('passes for a command-only model with no push pipe, which refuses every pushed write', function () {
    config(['offline-sync.models' => [CommandOnlyJob::class => []]]);
    [$edited, $deleted] = [CrewJob::create(['company_id' => 1, 'name' => 'office']), CrewJob::create(['company_id' => 1, 'name' => 'yard'])];
    $version = collect($this->syncPull($this->alice)->json('changes.crew_jobs.upserted'))->firstWhere('id', (string) $edited->id)['_field_versions']['name'];

    $this->assertFailsClosed();

    $push = $this->syncPush($this->alice, [
        ['table' => 'crew_jobs', 'id' => (string) $edited->id, 'op' => 'update', 'fields' => ['name' => ['value' => 'Renamed', 'base' => $version]]],
        ['table' => 'crew_jobs', 'id' => (string) $deleted->id, 'op' => 'delete'],
    ])->assertOk();

    expect(array_column($push->json('changes'), 'message'))->toBe(['No push pipe authorizes writes to crew_jobs.', 'crew_jobs records are created and deleted only through commands.'])
        ->and(CrewJob::pluck('name')->sort()->values()->all())->toBe(['office', 'yard']);
});

it('fails closed', function (array $config, string $message) {
    config($config);

    expect(fn () => $this->assertFailsClosed())->toThrow(AssertionFailedError::class, $message);
})->with([
    'a model with no push pipe' => [['offline-sync.models' => [ConformancePile::class => []]], ConformancePile::class.' has no push pipe'],
    'a model with no sync trigger' => [['offline-sync.models' => [Crew::class => ['push' => [AllowPush::class]]]], Crew::class.' has no current sync trigger'],
    'no group resolver' => [['offline-sync.resolver' => null], 'The group resolver does not resolve'],
    'no synced model' => [['offline-sync.models' => []], 'No model is synced'],
]);

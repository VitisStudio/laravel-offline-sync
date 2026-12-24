<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Testing\InteractsWithSync;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

// The test kit as an app's own suite uses it on MySQL: inside RefreshDatabase's transaction, which never commits.
uses(RefreshDatabase::class, InteractsWithSync::class);

beforeEach(function () {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Needs DB_CONNECTION=mysql.');
    }

    config([
        'offline-sync.models' => [Pile::class => ['push' => [AllowPush::class]]],
        'offline-sync.resolver' => GroupsFromUser::class,
    ]);
    $this->alice = User::create(['key' => 'alice', 'groups' => ['company:1'], 'api_token' => 'alice']);
    $this->bob = User::create(['key' => 'bob', 'groups' => ['company:2'], 'api_token' => 'bob']);

    foreach ([1, 1, 2] as $company) {
        Pile::create(['company_id' => $company, 'project_id' => 1, 'notes' => "company {$company}"]);
    }
});

it('passes for users who share no group, and pushes after a pull in the same transaction', function () {
    $this->assertIsolated($this->alice, $this->bob);
    $row = $this->syncPull($this->alice)->json('changes.piles.upserted.0');

    $push = $this->syncPush($this->alice, [['table' => 'piles', 'id' => $row['id'], 'op' => 'update', 'fields' => ['notes' => ['value' => 'edited', 'base' => $row['_field_versions']['notes']]]]]);

    expect($this->syncPull($this->bob)->json('changes.piles.upserted'))->toHaveCount(1)
        ->and($push->assertOk()->json('changes.0.fields.notes.outcome'))->toBe('applied');
});

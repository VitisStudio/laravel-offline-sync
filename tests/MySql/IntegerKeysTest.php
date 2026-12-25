<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Devices\DeviceLimitReached;
use VitisStudio\OfflineSync\Devices\KeyBlock;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Pull\SyncModel;
use VitisStudio\OfflineSync\Tests\Fixtures\CrewJob;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

// InnoDB moves AUTO_INCREMENT past every id inserted, so on MySQL a capped table takes its own
// ids from a key table that a device's id never reaches.
onMySql();

beforeEach(fn () => config([
    'offline-sync.models' => [CrewJob::class => ['push' => [AllowPush::class]]],
    'offline-sync.resolver' => GroupsFromUser::class,
]));

function officeJob(string $name = 'office'): CrewJob
{
    return CrewJob::create(['company_id' => 1, 'name' => $name]);
}

it('keeps the office ids below 2^50 after a device inserts a minted id', function () {
    officeJob();
    (new CrewJob)->forceFill(['id' => KeyBlock::of(1)->first, 'company_id' => 1, 'name' => 'phone'])->save();

    expect(officeJob('office 2')->id)->toBe(2)
        ->and(CrewJob::orderBy('id')->pluck('id')->all())->toBe([1, 2, KeyBlock::of(1)->first]);
});

it('refuses an office insert past the cap', function () {
    DB::statement('ALTER TABLE crew_jobs_sync_keys AUTO_INCREMENT = '.KeyBlock::OFFICE_LAST);

    expect(officeJob('last')->id)->toBe(KeyBlock::OFFICE_LAST)
        ->and(fn () => officeJob('past the cap'))->toThrow(QueryException::class, 'crew_jobs has no id left at or below '.KeyBlock::OFFICE_LAST)
        ->and(CrewJob::count())->toBe(1);
});

it('moves the counter past an office id the app gives, as AUTO_INCREMENT does', function () {
    (new CrewJob)->forceFill(['id' => 500, 'company_id' => 1])->save();

    expect(officeJob()->id)->toBe(501);
});

it('starts the counter past the table\'s highest office id when the cap is installed, and installs it again unchanged', function () {
    $table = SyncedTable::of(new CrewJob);
    DB::unprepared('DROP TRIGGER crew_jobs_sync_key');
    (new CrewJob)->forceFill(['id' => 40, 'company_id' => 1])->save();
    (new CrewJob)->forceFill(['id' => KeyBlock::of(2)->first, 'company_id' => 1])->save();

    expect(OfflineSync::driver()->keysCapped($table))->toBeFalse()
        ->and(SyncModel::fromConfig(CrewJob::class, [])->problems())->toHaveCount(1);

    OfflineSync::driver()->capKeys($table);
    OfflineSync::driver()->capKeys($table);

    expect(OfflineSync::driver()->keysCapped($table))->toBeTrue()
        ->and(officeJob()->id)->toBe(41);
});

it('refuses to register a device past the last block below 2^53', function () {
    DB::statement('ALTER TABLE sync_devices AUTO_INCREMENT = '.KeyBlock::LAST_DEVICE);
    $alice = User::create(['key' => 'alice', 'groups' => ['company:1'], 'api_token' => 'alice']);

    expect(OfflineSync::registerDevice($alice, 'phone-1')->number)->toBe(KeyBlock::LAST_DEVICE)
        ->and(fn () => OfflineSync::registerDevice($alice, 'phone-2'))->toThrow(DeviceLimitReached::class)
        ->and(DB::table('sync_devices')->pluck('device_id')->all())->toBe(['phone-1']);
});

it('applies a pushed create with a minted id, and the next office id stays below 2^50', function () {
    $alice = User::create(['key' => 'alice', 'groups' => ['company:1'], 'api_token' => 'alice']);
    $id = (string) OfflineSync::registerDevice($alice, 'phone-1')->block()->first;

    $push = $this->actingAs($alice)->postJson('/sync/push?schema=1', ['cursor' => 0, 'device' => 'phone-1', 'commands' => [], 'changes' => [
        ['table' => 'crew_jobs', 'id' => $id, 'op' => 'create', 'fields' => ['company_id' => ['value' => 1], 'name' => ['value' => 'Dig']]],
    ]])->assertOk();

    expect($push->json('changes.0.fields.name.outcome'))->toBe('applied')
        ->and(officeJob()->id)->toBe(1)
        ->and($this->actingAs($alice)->getJson('/sync/pull?cursor=0&schema=1')->json('changes.crew_jobs.upserted.*.id'))->toBe([$id, '1']);
});

it('applies a create minted from the device\'s earlier block after it registered again', function () {
    $alice = User::create(['key' => 'alice', 'groups' => ['company:1'], 'api_token' => 'alice']);
    $first = OfflineSync::registerDevice($alice, 'phone-1')->block()->first;
    OfflineSync::registerDevice($alice, 'phone-1');
    OfflineSync::registerDevice($alice, 'phone-2');
    $id = (string) ($first + 7);
    $create = fn (string $device, string $id) => $this->actingAs($alice)->postJson('/sync/push?schema=1', ['cursor' => 0, 'device' => $device, 'commands' => [], 'changes' => [
        ['table' => 'crew_jobs', 'id' => $id, 'op' => 'create', 'fields' => ['company_id' => ['value' => 1], 'name' => ['value' => 'Dig']]],
    ]])->assertOk();

    expect($create('phone-2', (string) ($first + 8))->json('changes.0.reason'))->toBe('validation');

    $applied = $create('phone-1', $id);

    expect($applied->json('changes.0.message'))->toBeNull()
        ->and($applied->json('changes.0.fields.name.outcome'))->toBe('applied')
        ->and(CrewJob::find($id)->name)->toBe('Dig');
});

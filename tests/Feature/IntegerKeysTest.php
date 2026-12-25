<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use VitisStudio\OfflineSync\Devices\Device;
use VitisStudio\OfflineSync\Devices\DeviceLimitReached;
use VitisStudio\OfflineSync\Devices\KeyBlock;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Pull\SyncModel;
use VitisStudio\OfflineSync\Tests\Fixtures\CommandOnlyJob;
use VitisStudio\OfflineSync\Tests\Fixtures\CrewJob;
use VitisStudio\OfflineSync\Tests\Fixtures\TokenUser;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;

// Integer keys: the server's own ids stay below 2^50, and each device mints the ids of the rows it
// creates from a block of its own above that, so a push cannot spend another device's ids.
usesCommittedWrites();

beforeEach(fn () => config([
    'offline-sync.models' => [CrewJob::class => ['push' => [AllowPush::class]]],
    'offline-sync.resolver' => GroupsFromUser::class,
]));

function crewUser(string $key = 'alice', ?string $token = null): TokenUser
{
    return TokenUser::create(['key' => $key, 'groups' => ['company:1'], 'api_token' => $key])->withToken($token);
}

/** @param  list<array<string, mixed>>  $changes */
function pushJobs(TokenUser $user, array $changes, string $device = 'phone-1'): TestResponse
{
    return test()->actingAs($user)->postJson('/sync/push?schema=1', ['cursor' => 0, 'device' => $device, 'changes' => $changes, 'commands' => []]);
}

/** @return array<string, mixed> */
function createJob(int|string $id, string $name = 'Dig'): array
{
    return ['table' => 'crew_jobs', 'id' => (string) $id, 'op' => 'create', 'fields' => ['company_id' => ['value' => 1], 'name' => ['value' => $name]]];
}

/** @return array<string, mixed> The one change result, without its table. */
function jobResult(TestResponse $push): array
{
    $push->assertOk();

    return array_diff_key($push->json('changes.0'), ['table' => true]);
}

it('gives each device a block of 2^24 ids above 2^50 that ends below 2^53', function () {
    expect(KeyBlock::of(0))->toEqual(new KeyBlock(2 ** 50, 2 ** 50 + 2 ** 24 - 1))
        ->and(KeyBlock::of(1)->first)->toBe(KeyBlock::of(0)->last + 1)
        ->and(KeyBlock::of(KeyBlock::LAST_DEVICE)->last)->toBe(2 ** 53 - 1)
        ->and(KeyBlock::of(KeyBlock::LAST_DEVICE + 1)->last)->toBeGreaterThan(2 ** 53 - 1);
});

it('owns only the ids of its own block, given as integers or wire strings', function () {
    $device = new Device(3, '1', 'phone-1', null);
    $block = KeyBlock::of(3);

    expect(KeyBlock::owns($device, $block->first))->toBeTrue()
        ->and(KeyBlock::owns($device, (string) $block->last))->toBeTrue()
        ->and(KeyBlock::owns($device, $block->first - 1))->toBeFalse()
        ->and(KeyBlock::owns($device, (string) ($block->last + 1)))->toBeFalse()
        ->and(KeyBlock::owns($device, '0'.$block->first))->toBeFalse()
        ->and(KeyBlock::owns($device, $block->first.' '))->toBeFalse()
        ->and(KeyBlock::owns($device, '42'))->toBeFalse();
});

it('registers each device under a number no device had before, and keeps the earlier numbers of one that registers again', function () {
    $alice = crewUser();
    $first = OfflineSync::registerDevice($alice, 'phone-1', 'token-1');
    $second = OfflineSync::registerDevice($alice, 'phone-2');
    $again = OfflineSync::registerDevice($alice, 'phone-1', 'token-3');

    expect($second->number)->toBeGreaterThan($first->number)
        ->and($again->number)->toBeGreaterThan($second->number)
        ->and($again->token)->toBe('token-3')
        ->and($again->earlier)->toBe([$first->number])
        ->and(DB::table('sync_devices')->orderBy('device_no')->pluck('token_id', 'device_no')->all())->toBe([$first->number => null, $second->number => null, $again->number => 'token-3']);
});

it('refuses to register a device past the last block below 2^53', function () {
    DB::statement('ALTER TABLE sync_devices ALTER COLUMN device_no RESTART WITH '.KeyBlock::LAST_DEVICE);
    $alice = crewUser();

    expect(OfflineSync::registerDevice($alice, 'phone-1')->number)->toBe(KeyBlock::LAST_DEVICE)
        ->and(fn () => OfflineSync::registerDevice($alice, 'phone-2'))->toThrow(DeviceLimitReached::class)
        ->and(DB::table('sync_devices')->pluck('device_id')->all())->toBe(['phone-1']);
});

it('caps the table sequence below the device blocks, so an office insert fails before it takes a device id', function () {
    CrewJob::create(['company_id' => 1, 'name' => 'office']);
    $minted = KeyBlock::of(1)->first;
    (new CrewJob)->forceFill(['id' => $minted, 'company_id' => 1, 'name' => 'phone'])->save();

    expect(CrewJob::create(['company_id' => 1, 'name' => 'office 2'])->id)->toBe(2);

    DB::statement("SELECT setval(pg_get_serial_sequence('crew_jobs', 'id'), ".(KeyBlock::OFFICE_LAST - 1).')');

    expect(CrewJob::create(['company_id' => 1, 'name' => 'last'])->id)->toBe(KeyBlock::OFFICE_LAST)
        ->and(fn () => CrewJob::create(['company_id' => 1, 'name' => 'past the cap']))->toThrow(QueryException::class, 'reached maximum value');
});

it('fails closed for an integer-keyed model whose sequence is not capped, and sync:install caps it', function () {
    DB::statement('ALTER SEQUENCE '.DB::scalar("SELECT pg_get_serial_sequence('crew_jobs', 'id')").' NO MAXVALUE');

    expect(SyncModel::fromConfig(CrewJob::class, [])->problems())->toBe([CrewJob::class.' has integer keys that are not capped below the device id blocks, so the table\'s next id could be a device\'s. Run sync:install.']);

    $this->artisan('sync:install')->expectsOutputToContain('The keys of crew_jobs stop at '.KeyBlock::OFFICE_LAST)->assertSuccessful();

    expect(SyncModel::fromConfig(CrewJob::class, [])->problems())->toBe([]);
    unlink(config_path('offline-sync.php'));
});

it('applies a create whose id comes from the pushing device\'s block, and pulls it back as a string', function () {
    $alice = crewUser();
    $device = OfflineSync::registerDevice($alice, 'phone-1');
    $id = (string) ($device->block()->first + 7);

    $result = jobResult(pushJobs($alice, [createJob($id)]));

    expect($result['id'])->toBe($id)
        ->and(array_column($result['fields'], 'outcome'))->toBe(['applied', 'applied'])
        ->and(CrewJob::find($id)->name)->toBe('Dig');

    $pull = $this->actingAs($alice)->getJson('/sync/pull?cursor=0&schema=1')->assertOk();
    expect($pull->json('changes.crew_jobs.upserted.0.id'))->toBe($id);
});

it('answers a resend of an applied create with its stored outcome after the device registered again', function () {
    $alice = crewUser();
    $id = (string) (OfflineSync::registerDevice($alice, 'phone-1')->block()->first + 7);
    $applied = jobResult(pushJobs($alice, [createJob($id)]));

    OfflineSync::registerDevice($alice, 'phone-1');
    $resent = jobResult(pushJobs($alice, [createJob($id)]));

    expect($resent)->toBe($applied)
        ->and(array_column($resent['fields'], 'outcome'))->toBe(['applied', 'applied'])
        ->and(CrewJob::count())->toBe(1);
});

it('applies a create minted from the device\'s earlier block after it registered again, for that device only', function () {
    $alice = crewUser(token: 'token-2');
    $first = OfflineSync::registerDevice($alice, 'phone-1', 'token-1')->block()->first;
    $id = (string) ($first + 7);
    OfflineSync::registerDevice($alice, 'phone-1', 'token-2');
    OfflineSync::registerDevice($alice, 'phone-2');
    OfflineSync::registerDevice($bob = crewUser('bob'), 'phone-1');

    pushJobs($alice->withToken('token-1'), [createJob($id)])->assertForbidden();

    expect(jobResult(pushJobs($alice->withToken(null), [createJob($first + 8)], 'phone-2'))['reason'])->toBe('validation')
        ->and(jobResult(pushJobs($bob, [createJob($first + 9)]))['reason'])->toBe('validation');

    $applied = jobResult(pushJobs($alice->withToken('token-2'), [createJob($id)]));

    expect($applied['message'] ?? null)->toBeNull()
        ->and(array_column($applied['fields'], 'outcome'))->toBe(['applied', 'applied'])
        ->and(CrewJob::find($id)->name)->toBe('Dig');
});

it('refuses a create outside the pushing device\'s block as validation', function (Closure $id) {
    $alice = crewUser();
    OfflineSync::registerDevice($alice, 'phone-1');
    $other = OfflineSync::registerDevice(crewUser('bob'), 'phone-2');
    $id = (string) $id($other);

    expect(jobResult(pushJobs($alice, [createJob($id)])))->toBe(['id' => $id, 'outcome' => 'rejected', 'reason' => 'validation', 'message' => 'A new id must come from the id block of the device that pushes it.'])
        ->and(CrewJob::count())->toBe(0);
})->with([
    'another device\'s block' => [fn (Device $other) => $other->block()->first],
    'the server\'s own ids' => [fn () => 42],
]);

it('refuses a create from a device that never registered', function () {
    $alice = crewUser();
    $id = KeyBlock::of(1)->first;

    expect(jobResult(pushJobs($alice, [createJob($id)]))['reason'])->toBe('validation');
});

it('refuses an id that is not a decimal integer without failing the rest of the push', function () {
    $alice = crewUser();
    $job = CrewJob::create(['company_id' => 1, 'name' => 'office']);
    $version = DB::table('sync_field_versions')->where('table_name', 'crew_jobs')->where('field', 'name')->value('version');
    $edit = fn (string $id) => ['table' => 'crew_jobs', 'id' => $id, 'op' => 'update', 'fields' => ['name' => ['value' => 'Moved', 'base' => $version]]];

    $push = pushJobs($alice, [$edit('01JFZ8T3M6Q2W9D4H7K1N5R8VB'), $edit('0'.$job->id), $edit('99999999999999999999'), $edit((string) $job->id)])->assertOk();

    expect(array_column($push->json('changes'), 'reason'))->toBe(['validation', 'validation', 'validation'])
        ->and($push->json('changes.3.fields.name.outcome'))->toBe('applied')
        ->and($job->refresh()->name)->toBe('Moved');
});

it('refuses a pushed create or delete of a command-only table, and still merges an update', function () {
    config(['offline-sync.models' => [CommandOnlyJob::class => ['push' => [AllowPush::class]]]]);
    $alice = crewUser();
    $device = OfflineSync::registerDevice($alice, 'phone-1');
    $job = CrewJob::create(['company_id' => 1, 'name' => 'office']);
    $version = DB::table('sync_field_versions')->where('table_name', 'crew_jobs')->where('field', 'name')->value('version');

    $push = pushJobs($alice, [
        createJob($device->block()->first),
        ['table' => 'crew_jobs', 'id' => (string) $job->id, 'op' => 'delete'],
    ])->assertOk();
    $update = pushJobs($alice, [['table' => 'crew_jobs', 'id' => (string) $job->id, 'op' => 'update', 'fields' => ['name' => ['value' => 'Renamed', 'base' => $version]]]]);

    expect(array_column($push->json('changes'), 'reason'))->toBe(['validation', 'validation'])
        ->and($push->json('changes.0.message'))->toBe('crew_jobs records are created and deleted only through commands.')
        ->and(jobResult($update)['fields']['name']['outcome'])->toBe('applied')
        ->and(CrewJob::withTrashed()->count())->toBe(1)
        ->and($job->refresh()->name)->toBe('Renamed');
});

it('binds a device to its token both ways', function () {
    $alice = crewUser(token: 'token-1');
    $device = OfflineSync::registerDevice($alice, 'phone-1', 'token-1');
    OfflineSync::registerDevice($alice, 'phone-2', 'token-2');
    $id = $device->block()->first;

    pushJobs($alice, [createJob($id)], 'phone-2')->assertForbidden()->assertJson(['message' => 'This token is bound to another device.']);
    pushJobs($alice->withToken('token-2'), [createJob($id)], 'phone-1')->assertForbidden();
    pushJobs($alice->withToken(null), [createJob($id)], 'phone-1')->assertForbidden()->assertJson(['message' => 'This device is bound to another token.']);
    pushJobs(crewUser('bob', 'token-1'), [createJob($id)], 'phone-1')->assertForbidden();

    expect(CrewJob::count())->toBe(0)
        ->and(jobResult(pushJobs($alice->withToken('token-1'), [createJob($id)], 'phone-1'))['fields']['name']['outcome'])->toBe('applied');
});

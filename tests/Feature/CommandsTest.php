<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\AppendNote;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

usesCommittedWrites();

beforeEach(function () {
    config([
        'offline-sync.models' => [ConformancePile::class => ['push' => [AllowPush::class]]],
        'offline-sync.resolver' => GroupsFromUser::class,
        'offline-sync.commands' => ['pile.append_note' => AppendNote::class],
    ]);
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));
    $this->pile = tap((new ConformancePile)->forceFill(['company_id' => 1, 'project_id' => 1, 'notes' => '']))->save();
});

function commander(string $key = 'alice'): User
{
    return User::firstOrCreate(['key' => $key], ['groups' => ['company:1'], 'api_token' => $key]);
}

/** @param  list<array<string, mixed>>  $commands */
function sendCommands(array $commands, string $key = 'alice', string $device = 'device-1'): TestResponse
{
    return test()->actingAs(commander($key))->postJson('/sync/push?schema=1', ['cursor' => 0, 'device' => $device, 'changes' => [], 'commands' => $commands])->assertOk();
}

/** @param  array<string, mixed>  $payload */
function appendNote(string $id, int $seq, string $text, array $payload = []): array
{
    return ['id' => $id, 'seq' => $seq, 'name' => 'pile.append_note', 'payload' => ['pile_id' => test()->pile->id, 'text' => $text, ...$payload]];
}

function notes(): string
{
    return test()->pile->fresh()->notes;
}

it('runs the commands of one device in seq order, whatever order they arrive in', function () {
    $push = sendCommands([appendNote('c3', 3, 'c'), appendNote('c1', 1, 'a'), appendNote('c2', 2, 'b')]);

    expect(notes())->toBe('abc')
        ->and($push->json('commands'))->toBe([
            ['id' => 'c3', 'status' => 'done', 'result' => ['seq' => 3, 'notes' => 'abc']],
            ['id' => 'c1', 'status' => 'done', 'result' => ['seq' => 1, 'notes' => 'a']],
            ['id' => 'c2', 'status' => 'done', 'result' => ['seq' => 2, 'notes' => 'ab']],
        ]);
});

it('keeps a command pending behind a missing seq, and runs it when the gap fills', function () {
    $early = sendCommands([appendNote('c2', 2, 'b'), appendNote('c3', 3, 'c')]);

    expect($early->json('commands'))->toBe([['id' => 'c2', 'status' => 'pending'], ['id' => 'c3', 'status' => 'pending']])
        ->and(notes())->toBe('');

    // The client sends its pending commands again with the one it had not sent.
    $filled = sendCommands([appendNote('c2', 2, 'b'), appendNote('c3', 3, 'c'), appendNote('c1', 1, 'a')]);

    expect(array_column($filled->json('commands'), 'status'))->toBe(['done', 'done', 'done'])
        ->and(notes())->toBe('abc');
});

it('runs a resent command id once and returns its stored status', function () {
    $first = sendCommands([appendNote('c1', 1, 'a')]);
    $logged = DB::table('sync_changes')->count();
    $resent = sendCommands([appendNote('c1', 1, 'a')]);
    $changedPayload = sendCommands([appendNote('c1', 1, 'zzz')]);

    expect(notes())->toBe('a')
        ->and($resent->getContent())->toBe($first->getContent())
        ->and($changedPayload->getContent())->toBe($first->getContent())
        ->and(DB::table('sync_commands')->count())->toBe(1)
        ->and(DB::table('sync_changes')->count())->toBe($logged);
});

it('refuses a command in its authorize or handle step, rolls back its writes, and runs the next seq', function () {
    $push = sendCommands([appendNote('c1', 1, 'forbidden'), appendNote('c2', 2, 'refused'), appendNote('c3', 3, 'c')]);

    expect($push->json('commands'))->toBe([
        ['id' => 'c1', 'status' => 'refused', 'reason' => 'business_rule', 'message' => 'You may not run pile.append_note.'],
        ['id' => 'c2', 'status' => 'refused', 'reason' => 'business_rule', 'message' => 'This pile takes no refusals.'],
        ['id' => 'c3', 'status' => 'done', 'result' => ['seq' => 3, 'notes' => 'c']],
    ])->and(notes())->toBe('c');
});

it('refuses an unknown command name, and a payload that fails validation, as validation', function () {
    $push = sendCommands([
        ['id' => 'c1', 'seq' => 1, 'name' => 'pile.unknown', 'payload' => (object) []],
        appendNote('c2', 2, 'b', ['pile_id' => 7]),
    ]);

    expect($push->json('commands'))->toBe([
        ['id' => 'c1', 'status' => 'refused', 'reason' => 'validation', 'message' => 'No command is named pile.unknown.'],
        ['id' => 'c2', 'status' => 'refused', 'reason' => 'validation', 'message' => 'The pile id field must be a string.'],
    ]);
});

it('refuses another user\'s command id and a reused seq without storing either', function () {
    sendCommands([appendNote('c1', 1, 'a')]);

    expect(sendCommands([appendNote('c1', 1, 'b')], 'bob')->json('commands'))->toBe([['id' => 'c1', 'status' => 'refused', 'reason' => 'out_of_scope']])
        ->and(sendCommands([appendNote('other', 1, 'b')])->json('commands'))->toBe([['id' => 'other', 'status' => 'refused', 'reason' => 'validation', 'message' => 'This device already sent another command with seq 1.']])
        ->and(DB::table('sync_commands')->pluck('id')->all())->toBe(['c1'])
        ->and(notes())->toBe('a');
});

it('syncs the stored status and result back to the user\'s devices through the pull, and to no one else', function () {
    $alice = commander();
    $cursor = $this->actingAs($alice)->getJson('/sync/pull?cursor=0&schema=1')->json('cursor');
    $bobCursor = $this->actingAs(commander('bob'))->getJson('/sync/pull?cursor=0&schema=1')->json('cursor');
    sendCommands([appendNote('c1', 1, 'a'), appendNote('c3', 3, 'c')]);

    $pull = $this->actingAs($alice)->getJson("/sync/pull?cursor={$cursor}&schema=1")->assertOk();
    $rows = collect($pull->json('changes.sync_commands.upserted'))->keyBy('id');

    expect($rows->keys()->sort()->values()->all())->toBe(['c1', 'c3'])
        ->and(collect($rows['c1'])->except('_field_versions')->all())->toBe([
            'id' => 'c1', 'seq' => 1, 'name' => 'pile.append_note', 'payload' => ['text' => 'a', 'pile_id' => $this->pile->id],
            'status' => 'done', 'reason' => null, 'message' => null, 'result' => ['seq' => 1, 'notes' => 'a'], '_groups' => ["_user:{$alice->id}"],
        ])
        ->and(array_keys($rows['c1']['_field_versions']))->toEqualCanonicalizing(['seq', 'name', 'payload', 'status', 'reason', 'message', 'result'])
        ->and($rows['c3']['status'])->toBe('pending')
        ->and($this->actingAs(commander('bob'))->getJson("/sync/pull?cursor={$bobCursor}&schema=1")->json('changes.sync_commands'))->toBeNull();
});

it('lists the refused commands for an inbox, newest refusal first, with payload, reason and message', function () {
    sendCommands([appendNote('c1', 1, 'forbidden'), appendNote('c2', 2, 'refused'), appendNote('c3', 3, 'c'), appendNote('c5', 5, 'waits')]);
    sendCommands([['id' => 'c4', 'seq' => 1, 'name' => 'pile.unknown', 'payload' => ['pile_id' => 'p1']]], 'bob', 'device-2');

    $refused = OfflineSync::refusedCommands()->get()->map(fn (object $row) => [
        'id' => $row->id, 'user_id' => $row->user_id, 'device_id' => $row->device_id, 'name' => $row->name,
        'payload' => json_decode($row->payload, true), 'reason' => $row->reason, 'message' => $row->message,
    ]);
    [$alice, $bob] = [(string) commander()->id, (string) commander('bob')->id];

    expect($refused->all())->toBe([
        ['id' => 'c4', 'user_id' => $bob, 'device_id' => 'device-2', 'name' => 'pile.unknown', 'payload' => ['pile_id' => 'p1'], 'reason' => 'validation', 'message' => 'No command is named pile.unknown.'],
        ['id' => 'c1', 'user_id' => $alice, 'device_id' => 'device-1', 'name' => 'pile.append_note', 'payload' => ['text' => 'forbidden', 'pile_id' => $this->pile->id], 'reason' => 'business_rule', 'message' => 'You may not run pile.append_note.'],
        ['id' => 'c2', 'user_id' => $alice, 'device_id' => 'device-1', 'name' => 'pile.append_note', 'payload' => ['text' => 'refused', 'pile_id' => $this->pile->id], 'reason' => 'business_rule', 'message' => 'This pile takes no refusals.'],
    ])->and(OfflineSync::refusedCommands()->where('user_id', $alice)->count())->toBe(2);
});

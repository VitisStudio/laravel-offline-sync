<?php

use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\KeptPile;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

// The kept soft deletes of tests/Feature/KeptDeletesTest.php, on the MySQL trigger and stamper.
onMySql();

beforeEach(function () {
    config([
        'offline-sync.models' => [KeptPile::class => ['push' => [AllowPush::class]]],
        'offline-sync.resolver' => GroupsFromUser::class,
    ]);
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new KeptPile)));
});

it('logs a soft delete as an update, pulls the trashed pile as a row, and applies an edit of it', function () {
    $user = User::create(['key' => 'alice', 'groups' => ['company:1'], 'api_token' => 'alice']);
    $pile = KeptPile::create(['company_id' => 1, 'project_id' => 1, 'notes' => 'Refusal at 30 ft']);
    $pile->delete();
    $pile = KeptPile::withTrashed()->find($pile->id);
    stampNow();

    expect(array_column(mySqlLog(), 'op'))->toBe(['create', 'update']);

    $pull = test()->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1')->assertOk();

    expect($pull->json('changes.piles.upserted.0'))->toMatchArray(['id' => $pile->id, 'deleted_at' => $pile->deleted_at->toJSON()])
        ->and($pull->json('changes.piles.deleted') ?? [])->toBe([]);

    $base = DB::table('sync_field_versions')->where('record_id', $pile->id)->where('field', 'notes')->value('version');
    $push = test()->actingAs($user)->postJson('/sync/push?schema=1', ['cursor' => 0, 'device' => 'device-1', 'commands' => [], 'changes' => [
        ['table' => 'piles', 'id' => $pile->id, 'op' => 'update', 'fields' => ['notes' => ['value' => 'Redriven', 'base' => $base]]],
    ]])->assertOk();

    expect($push->json('changes.0.fields.notes.outcome'))->toBe('applied')
        ->and(KeptPile::withTrashed()->find($pile->id))->notes->toBe('Redriven')->trashed()->toBeTrue();
});

it('bootstraps a trashed pile with its deleted_at', function () {
    $user = User::create(['key' => 'alice', 'groups' => ['company:1'], 'api_token' => 'alice']);
    $pile = tap(KeptPile::create(['company_id' => 1, 'project_id' => 1]))->delete();
    $pile = KeptPile::withTrashed()->find($pile->id);
    $stream = streamLines(test()->actingAs($user)->get('/sync/bootstrap?schema=1'));

    expect(streamedIds($stream))->toBe([$pile->id])
        ->and($stream['rows'][0]['row']['deleted_at'])->toBe($pile->deleted_at->toJSON());
});

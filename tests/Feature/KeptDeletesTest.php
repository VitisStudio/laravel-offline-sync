<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\KeptPile;
use VitisStudio\OfflineSync\Tests\Fixtures\LazyKeptPile;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

// KeptPile lists deleted_at in $sync, so its soft-deleted rows stay rows on devices. Pile, the
// same table without it, is the control: its soft delete is the protocol's delete.
usesCommittedWrites();

beforeEach(fn () => syncPilesKept(KeptPile::class));

afterEach(fn () => File::delete(File::glob(database_path('migrations/*_add_sync_fields_to_*_table.php'))));

/** @param  class-string<Pile>  $class */
function syncPilesKept(string $class): void
{
    config([
        'offline-sync.models' => [$class => ['push' => [AllowPush::class]]],
        'offline-sync.resolver' => GroupsFromUser::class,
    ]);
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new $class)));
}

function keptUser(): User
{
    return User::create(['key' => 'alice', 'groups' => ['company:1'], 'api_token' => 'alice']);
}

/** @param  class-string<Pile>  $class */
function trashedPile(string $class = KeptPile::class): Pile
{
    $pile = $class::create(['company_id' => 1, 'project_id' => 1, 'notes' => 'Refusal at 30 ft']);
    $pile->delete();

    return $class::withTrashed()->findOrFail($pile->id);
}

/** @param  list<array<string, mixed>>  $changes */
function keptPush(User $user, array $changes, string $device = 'device-1'): TestResponse
{
    return test()->actingAs($user)->postJson('/sync/push?schema=1', ['cursor' => 0, 'device' => $device, 'changes' => $changes, 'commands' => []])->assertOk();
}

/** @param  array<string, array{mixed, int}>  $fields  Each field's value and base version. */
function keptUpdate(string $id, array $fields): array
{
    return ['table' => 'piles', 'id' => $id, 'op' => 'update', 'fields' => array_map(fn (array $field) => ['value' => $field[0], 'base' => $field[1]], $fields)];
}

function lastKeptOp(): string
{
    return collect(loggedChanges())->last()['op'];
}

it('logs a soft delete as an update of deleted_at, where the control logs a delete', function (string $class, string $op) {
    syncPilesKept($class);
    $pile = trashedPile($class);

    expect(array_column(loggedChanges(), 'op'))->toBe(['create', $op])
        ->and(array_key_exists('deleted_at', fieldVersions($pile->id)))->toBe($class === KeptPile::class);
})->with([
    'kept' => [KeptPile::class, 'update'],
    'control' => [Pile::class, 'delete'],
]);

it('pulls a trashed pile as a row with its deleted_at, where the control lists it as deleted', function () {
    $user = keptUser();
    $kept = trashedPile();
    $pull = test()->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1')->assertOk();

    expect($pull->json('changes.piles.upserted.0'))->toMatchArray(['id' => $kept->id, 'notes' => 'Refusal at 30 ft', 'deleted_at' => $kept->deleted_at->toJSON()])
        ->and($pull->json('changes.piles.deleted') ?? [])->toBe([]);

    syncPilesKept(Pile::class);
    $control = trashedPile(Pile::class);
    $pull = test()->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1')->assertOk();

    expect($pull->json('changes.piles.deleted'))->toContain($control->id)
        ->and(array_column($pull->json('changes.piles.upserted') ?? [], 'id'))->not->toContain($control->id);
});

it('bootstraps a trashed pile with its deleted_at, where the control leaves it out', function () {
    $user = keptUser();
    $kept = trashedPile();
    $stream = streamLines(test()->actingAs($user)->get('/sync/bootstrap?schema=1'));

    expect(array_column($stream['rows'], 'row'))->toHaveCount(1)
        ->and($stream['rows'][0]['row'])->toMatchArray(['id' => $kept->id, 'deleted_at' => $kept->deleted_at->toJSON()]);

    syncPilesKept(Pile::class);
    trashedPile(Pile::class);

    expect(streamLines(test()->actingAs($user)->get('/sync/bootstrap?schema=1'))['rows'])->toBe([]);
});

it('loads a trashed pile with its deleted_at', function () {
    syncPilesKept(LazyKeptPile::class);
    $user = keptUser();
    $kept = trashedPile(LazyKeptPile::class);
    $stream = streamLines(test()->actingAs($user)->postJson('/sync/load?schema=1', ['requests' => [['table' => 'piles']]]));

    expect(streamedIds($stream))->toBe([$kept->id])
        ->and($stream['rows'][0]['row']['deleted_at'])->toBe($kept->deleted_at->toJSON());
});

it('applies an edit of a trashed pile, where the control refuses it deleted_on_server', function () {
    $user = keptUser();
    $kept = trashedPile();
    $result = keptPush($user, [keptUpdate($kept->id, ['notes' => ['Redriven', fieldVersions($kept->id)['notes']]])])->json('changes.0');

    expect($result)->toHaveKey('fields.notes.outcome', 'applied')
        ->and(KeptPile::withTrashed()->find($kept->id))->notes->toBe('Redriven')->trashed()->toBeTrue();

    syncPilesKept(Pile::class);
    $control = trashedPile(Pile::class);

    expect(keptPush($user, [keptUpdate($control->id, ['notes' => ['Redriven', fieldVersions($control->id)['notes']]])])->json('changes.0'))
        ->toBe(['table' => 'piles', 'id' => $control->id, 'outcome' => 'rejected', 'reason' => 'deleted_on_server']);
});

it('trashes the row when a device pushes its deleted_at, and restores it when a device pushes null', function () {
    $user = keptUser();
    $pile = KeptPile::create(['company_id' => 1, 'project_id' => 1]);
    $trash = keptPush($user, [keptUpdate($pile->id, ['deleted_at' => ['2026-12-25T10:00:00.000000Z', fieldVersions($pile->id)['deleted_at']]])])->json('changes.0.fields.deleted_at');

    expect($trash['outcome'])->toBe('applied')
        ->and(KeptPile::withTrashed()->find($pile->id)->deleted_at->toJSON())->toBe('2026-12-25T10:00:00.000000Z')
        ->and(KeptPile::find($pile->id))->toBeNull()
        ->and(lastKeptOp())->toBe('update');

    $restore = keptPush($user, [keptUpdate($pile->id, ['deleted_at' => [null, $trash['version']]])])->json('changes.0.fields.deleted_at');

    expect($restore['outcome'])->toBe('applied')
        ->and(KeptPile::find($pile->id))->not->toBeNull()
        ->and(lastKeptOp())->toBe('update');
});

it('soft-deletes the row on a pushed delete and logs an update, and a second delete writes nothing', function () {
    $user = keptUser();
    $pile = KeptPile::create(['company_id' => 1, 'project_id' => 1]);
    $delete = ['table' => 'piles', 'id' => $pile->id, 'op' => 'delete'];

    expect(keptPush($user, [$delete])->json('changes.0.outcome'))->toBe('applied')
        ->and(KeptPile::withTrashed()->find($pile->id)->trashed())->toBeTrue()
        ->and(lastKeptOp())->toBe('update');

    $deletedAt = KeptPile::withTrashed()->find($pile->id)->deleted_at;
    $logged = count(loggedChanges());

    expect(keptPush($user, [$delete], 'device-2')->json('changes.0.outcome'))->toBe('applied')
        ->and(KeptPile::withTrashed()->find($pile->id)->deleted_at)->toEqual($deletedAt)
        ->and(loggedChanges())->toHaveCount($logged);
});

it('compiles deleted_at into the trigger as a field with make:sync-fields, and sync:check passes', function () {
    syncPilesKept(Pile::class);
    config(['offline-sync.models' => [KeptPile::class => []]]);

    $this->artisan('make:sync-fields', ['model' => KeptPile::class])->assertSuccessful();
    $this->artisan('migrate', ['--path' => File::glob(database_path('migrations/*_add_sync_fields_to_piles_table.php'))[0], '--realpath' => true])->assertSuccessful();
    $this->artisan('sync:check')->expectsOutputToContain(KeptPile::class)->assertSuccessful();

    $pile = trashedPile();

    expect(array_column(loggedChanges(), 'op'))->toBe(['create', 'update'])
        ->and(fieldVersions($pile->id)['deleted_at'])->toBe(2);
});

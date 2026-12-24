<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Pipes\Pull\PullQuery;
use VitisStudio\OfflineSync\Tests\Fixtures\CountedPile;
use VitisStudio\OfflineSync\Tests\Fixtures\PileCheck;
use VitisStudio\OfflineSync\Tests\Fixtures\RefuseApproved;
use VitisStudio\OfflineSync\Tests\Fixtures\RunDuringPush;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

usesCommittedWrites();

beforeEach(function () {
    config([
        'offline-sync.models' => [ConformancePile::class => ['push' => [AllowPush::class]]],
        'offline-sync.resolver' => GroupsFromUser::class,
    ]);
    syncPilesAs(new ConformancePile);
});

/** Installs the trigger that the model's `$sync` compiles to on the piles table. */
function syncPilesAs(ConformancePile|CountedPile $model): void
{
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of($model)));
}

/** @param  list<string>  $groups */
function pusher(string $key = 'alice', array $groups = ['company:1']): User
{
    return User::create(['key' => $key, 'groups' => $groups, 'api_token' => $key]);
}

/**
 * @param  list<array<string, mixed>>  $changes
 * @param  list<array<string, mixed>>  $commands
 */
function push(User $user, array $changes, array $commands = [], string $device = 'device-1'): TestResponse
{
    return test()->actingAs($user)->postJson('/sync/push?schema=1', ['cursor' => 0, 'device' => $device, 'changes' => $changes, 'commands' => $commands]);
}

/** @param  array<string, array{mixed, int}>  $fields  Each field's value and base version. */
function updateOf(string $id, array $fields): array
{
    return ['table' => 'piles', 'id' => $id, 'op' => 'update', 'fields' => array_map(fn (array $field) => ['value' => $field[0], 'base' => $field[1]], $fields)];
}

/** @param  array<string, mixed>  $values */
function seedPile(array $values = []): ConformancePile
{
    return tap((new ConformancePile)->forceFill(['company_id' => 1, 'project_id' => 1, ...$values]))->save()->refresh();
}

/** @return array<string, mixed> The one change result of a push. */
function resultOf(TestResponse $push): array
{
    return $push->assertOk()->json('changes.0');
}

/** @return array{version: int, table: string, id: string, op: string, groups: list<string>} */
function lastLogged(): array
{
    return collect(loggedChanges())->last();
}

function mutationCount(): int
{
    return DB::table('sync_mutations')->count();
}

describe('FieldPolicy', function () {
    it('applies a last_writer_wins field from its current version, and merges it over a newer write', function () {
        $pile = seedPile(['notes' => 'planned']);
        $v1 = fieldVersions($pile->id)['notes'];

        $applied = resultOf(push(pusher(), [updateOf($pile->id, ['notes' => ['first', $v1]])]));
        $v2 = fieldVersions($pile->id)['notes'];
        $merged = resultOf(push(pusher('bob'), [updateOf($pile->id, ['notes' => ['second', $v1]])]));

        expect($applied['fields'])->toBe(['notes' => ['outcome' => 'applied', 'version' => $v2]])
            ->and($merged['fields'])->toBe(['notes' => ['outcome' => 'merged', 'version' => fieldVersions($pile->id)['notes']]])
            ->and(fieldVersions($pile->id)['notes'])->toBeGreaterThan($v2)
            ->and($pile->fresh()->notes)->toBe('second')
            ->and(DB::table('sync_mutations')->where('outcome', 'merged')->count())->toBe(1);
    });

    it('refuses only the reject field of a same-field conflict, with the server value, and applies the rest', function () {
        $pile = seedPile(['hours' => 6, 'notes' => 'planned']);
        $v1 = fieldVersions($pile->id)['hours'];
        $pile->update(['hours' => 8]);
        $v2 = fieldVersions($pile->id)['hours'];

        $result = resultOf(push(pusher(), [updateOf($pile->id, ['hours' => [7, $v1], 'notes' => ['Refusal at 28 ft', $v1]])]));

        expect($result['fields'])->toBe([
            'hours' => ['outcome' => 'rejected', 'reason' => 'field_conflict', 'server_value' => 8, 'server_version' => $v2],
            'notes' => ['outcome' => 'applied', 'version' => fieldVersions($pile->id)['notes']],
        ])->and($pile->fresh()->only('hours', 'notes'))->toBe(['hours' => 8, 'notes' => 'Refusal at 28 ft']);
    });

    it('keeps the server value of a counter field and gives it a new version, so a pull corrects the device', function () {
        config(['offline-sync.models' => [CountedPile::class => ['push' => [AllowPush::class]]]]);
        syncPilesAs(new CountedPile);
        $pile = seedPile(['hours' => 6]);
        $v1 = fieldVersions($pile->id)['hours'];
        $logged = count(loggedChanges());

        $result = resultOf(push(pusher(), [updateOf($pile->id, ['hours' => [40, $v1]])]));

        expect($result['fields'])->toBe(['hours' => ['outcome' => 'overridden', 'version' => fieldVersions($pile->id)['hours'], 'server_value' => 6]])
            ->and(fieldVersions($pile->id)['hours'])->toBeGreaterThan($v1)
            ->and(loggedChanges())->toHaveCount($logged + 1)
            ->and(lastLogged()['version'])->toBe(fieldVersions($pile->id)['hours'])
            ->and($pile->fresh()->hours)->toBe(6);
    });

    it('overrides a server_owned field with the same new version as the fields written beside it', function () {
        $pile = seedPile();
        $v1 = fieldVersions($pile->id)['approved'];

        $result = resultOf(push(pusher(), [updateOf($pile->id, ['approved' => [true, $v1], 'notes' => ['Driven', $v1]])]));
        $version = $result['fields']['notes']['version'];

        expect($result['fields'])->toBe([
            'approved' => ['outcome' => 'overridden', 'version' => $version, 'server_value' => false],
            'notes' => ['outcome' => 'applied', 'version' => $version],
        ])->and(fieldVersions($pile->id))->toMatchArray(['approved' => $version, 'notes' => $version])
            ->and(lastLogged()['version'])->toBe($version)
            ->and($pile->fresh()->approved)->toBeFalse();
    });

    it('overrides a create\'s server_owned field with the column default', function () {
        $result = resultOf(push(pusher(), [[
            'table' => 'piles', 'id' => '01JFZ8T3M6Q2W9D4H7K1N5R8VC', 'op' => 'create',
            'fields' => ['company_id' => ['value' => 1], 'project_id' => ['value' => 3], 'approved' => ['value' => true]],
        ]]));
        $version = loggedChanges()[0]['version'];

        expect($result['fields'])->toBe([
            'company_id' => ['outcome' => 'applied', 'version' => $version],
            'project_id' => ['outcome' => 'applied', 'version' => $version],
            'approved' => ['outcome' => 'overridden', 'version' => $version, 'server_value' => false],
        ])->and(loggedChanges())->toHaveCount(1)
            ->and(ConformancePile::find('01JFZ8T3M6Q2W9D4H7K1N5R8VC')->only('project_id', 'approved'))->toBe(['project_id' => 3, 'approved' => false]);
    });
});

describe('RejectionReason', function () {
    it('refuses a record that a push pipe refuses for a business rule, with each pushed field\'s server value', function () {
        config(['offline-sync.models' => [ConformancePile::class => ['push' => [RefuseApproved::class]]]]);
        $pile = seedPile(['notes' => 'Refusal at 30 ft', 'approved' => true]);
        $versions = fieldVersions($pile->id);
        $logged = loggedChanges();

        $result = resultOf(push(pusher(), [updateOf($pile->id, ['notes' => ['changed', $versions['notes']], 'nope' => [1, 0]])]));

        expect($result)->toBe([
            'table' => 'piles', 'id' => $pile->id, 'outcome' => 'rejected', 'reason' => 'business_rule',
            'message' => 'This pile is signed off.',
            'server_fields' => ['notes' => ['value' => 'Refusal at 30 ft', 'version' => $versions['notes']]],
        ])->and(loggedChanges())->toBe($logged);
    });

    it('refuses a field with validation for a base the server never gave out, or a field that does not sync', function () {
        $pile = seedPile(['notes' => 'planned']);
        $version = fieldVersions($pile->id)['notes'];

        $result = resultOf(push(pusher(), [updateOf($pile->id, ['notes' => ['x', $version + 5], 'deleted_at' => [null, $version]])]));

        expect($result['fields'])->toBe([
            'notes' => ['outcome' => 'rejected', 'reason' => 'validation', 'server_value' => 'planned', 'server_version' => $version, 'message' => 'The base version '.($version + 5)." is newer than the field's version {$version}."],
            'deleted_at' => ['outcome' => 'rejected', 'reason' => 'validation', 'message' => 'deleted_at is not a synced field of piles.'],
        ])->and(loggedChanges())->toHaveCount(1);
    });

    it('refuses with validation a create of an id that exists, and a record the database refuses, without failing the push', function () {
        $pile = seedPile();
        $other = seedPile();

        $push = push(pusher(), [
            ['table' => 'piles', 'id' => $pile->id, 'op' => 'create', 'fields' => ['company_id' => ['value' => 1], 'project_id' => ['value' => 1]]],
            ['table' => 'piles', 'id' => 'no-company', 'op' => 'create', 'fields' => ['project_id' => ['value' => 1]]],
            updateOf($other->id, ['hours' => ['many', fieldVersions($other->id)['hours']]]),
            ['table' => 'piles', 'id' => 'new-pile', 'op' => 'create', 'fields' => ['company_id' => ['value' => 1], 'project_id' => ['value' => 2]]],
        ])->assertOk();

        expect($push->json('changes.0'))->toBe(['table' => 'piles', 'id' => $pile->id, 'outcome' => 'rejected', 'reason' => 'validation', 'message' => 'A record with this id already exists.'])
            ->and($push->json('changes.1'))->toBe(['table' => 'piles', 'id' => 'no-company', 'outcome' => 'rejected', 'reason' => 'validation', 'message' => 'The database refused the record (SQLSTATE 23502).'])
            ->and($push->json('changes.2'))->toBe(['table' => 'piles', 'id' => $other->id, 'outcome' => 'rejected', 'reason' => 'validation', 'message' => 'The database refused the record (SQLSTATE 22P02).'])
            ->and($push->json('changes.3.fields.project_id.outcome'))->toBe('applied')
            ->and(ConformancePile::find('no-company'))->toBeNull()
            ->and(ConformancePile::find('new-pile')->project_id)->toBe(2);
    });

    it('refuses a reject field that someone else wrote after the edit began, with field_conflict', function () {
        $pile = seedPile(['hours' => 6]);
        $base = fieldVersions($pile->id)['hours'];
        $pile->update(['hours' => 9]);

        expect(resultOf(push(pusher(), [updateOf($pile->id, ['hours' => [7, $base]])]))['fields']['hours'])
            ->toBe(['outcome' => 'rejected', 'reason' => 'field_conflict', 'server_value' => 9, 'server_version' => fieldVersions($pile->id)['hours']]);
    });

    it('refuses an update of a record deleted on the server, and applies a delete of it without writing', function () {
        $pile = seedPile(['notes' => 'planned']);
        $base = fieldVersions($pile->id)['notes'];
        $pile->delete();
        $logged = loggedChanges();

        $update = resultOf(push(pusher(), [updateOf($pile->id, ['notes' => ['x', $base]])]));
        $delete = resultOf(push(pusher('bob'), [['table' => 'piles', 'id' => $pile->id, 'op' => 'delete']]));

        expect($update)->toBe(['table' => 'piles', 'id' => $pile->id, 'outcome' => 'rejected', 'reason' => 'deleted_on_server'])
            ->and($delete)->toBe(['table' => 'piles', 'id' => $pile->id, 'outcome' => 'applied'])
            ->and(loggedChanges())->toBe($logged);
    });

    it('refuses out of scope an update or delete of an id that does not exist, and a create outside the user\'s groups', function () {
        $push = push(pusher(), [
            updateOf('missing', ['notes' => ['x', 0]]),
            ['table' => 'piles', 'id' => 'missing-too', 'op' => 'delete'],
            ['table' => 'piles', 'id' => 'elsewhere', 'op' => 'create', 'fields' => ['company_id' => ['value' => 2], 'project_id' => ['value' => 1]]],
        ])->assertOk();

        expect(array_map(fn ($change) => [$change['id'], $change['reason']], $push->json('changes')))
            ->toBe([['missing', 'out_of_scope'], ['missing-too', 'out_of_scope'], ['elsewhere', 'out_of_scope']])
            ->and($push->json('changes.2.message'))->toBe('The change would move the record out of your sync groups.')
            ->and(ConformancePile::withTrashed()->count())->toBe(0)
            ->and(loggedChanges())->toBe([]);
    });
});

it('lets two users who edit different fields from the same base both keep their change', function () {
    $pile = seedPile(['status' => 'planned', 'notes' => 'planned']);
    $base = fieldVersions($pile->id)['status'];

    $alice = resultOf(push(pusher('alice'), [updateOf($pile->id, ['status' => ['driven', $base]])]));
    $bob = resultOf(push(pusher('bob'), [updateOf($pile->id, ['notes' => ['Refusal at 28 ft', $base]])]));

    expect($alice['fields']['status']['outcome'])->toBe('applied')
        ->and($bob['fields']['notes']['outcome'])->toBe('applied')
        ->and($bob['fields']['notes']['version'])->toBeGreaterThan($alice['fields']['status']['version'])
        ->and($pile->fresh()->only('status', 'notes'))->toBe(['status' => 'driven', 'notes' => 'Refusal at 28 ft']);
});

it('answers a resend after a lost response with the stored outcomes and changes nothing', function () {
    $pile = seedPile(['notes' => 'planned', 'hours' => 6]);
    $base = fieldVersions($pile->id)['notes'];
    $changes = [
        updateOf($pile->id, ['notes' => ['Refusal at 28 ft', $base], 'hours' => [7, $base]]),
        ['table' => 'piles', 'id' => '01JFZ8T3M6Q2W9D4H7K1N5R8VD', 'op' => 'create', 'fields' => ['company_id' => ['value' => 1], 'project_id' => ['value' => 1]]],
        ['table' => 'piles', 'id' => 'missing', 'op' => 'delete'],
    ];

    $first = push(pusher(), $changes)->assertOk()->json();
    // The response is lost, and the office changes the notes before the device sends again.
    $pile->update(['notes' => 'Office edit']);
    [$logged, $mutations, $rows] = [loggedChanges(), mutationCount(), ConformancePile::withTrashed()->orderBy('id')->get()->toArray()];

    $resend = push(User::firstWhere('key', 'alice'), $changes)->assertOk()->json();

    expect($resend)->toBe($first)
        ->and(loggedChanges())->toBe($logged)
        ->and(mutationCount())->toBe($mutations)
        ->and(ConformancePile::withTrashed()->orderBy('id')->get()->toArray())->toBe($rows)
        ->and($pile->fresh()->notes)->toBe('Office edit');
});

it('never writes a guessed id of another company\'s record, and shows nothing of it', function () {
    $theirs = seedPile(['company_id' => 2, 'notes' => 'Their notes']);
    $base = fieldVersions($theirs->id)['notes'];
    $before = [loggedChanges(), $theirs->fresh()->toArray()];

    $push = push(pusher('alice', ['company:1']), [
        updateOf($theirs->id, ['notes' => ['Overwritten', $base], 'company_id' => [1, $base]]),
    ])->assertOk();
    $delete = push(pusher('bob', ['company:1']), [['table' => 'piles', 'id' => $theirs->id, 'op' => 'delete']])->assertOk();
    $create = push(pusher('carol', ['company:1']), [
        ['table' => 'piles', 'id' => $theirs->id, 'op' => 'create', 'fields' => ['company_id' => ['value' => 1], 'project_id' => ['value' => 1]]],
    ])->assertOk();

    expect($push->json('changes.0'))->toBe(['table' => 'piles', 'id' => $theirs->id, 'outcome' => 'rejected', 'reason' => 'out_of_scope'])
        ->and($delete->json('changes.0'))->toBe(['table' => 'piles', 'id' => $theirs->id, 'outcome' => 'rejected', 'reason' => 'out_of_scope'])
        ->and($create->json('changes.0'))->toBe(['table' => 'piles', 'id' => $theirs->id, 'outcome' => 'rejected', 'reason' => 'out_of_scope'])
        ->and($push->getContent().$delete->getContent().$create->getContent())->not->toContain('Their notes')
        ->and([loggedChanges(), $theirs->fresh()->toArray()])->toBe($before);
});

it('refuses an update that would move a record into another company', function () {
    $pile = seedPile(['notes' => 'planned']);
    $base = fieldVersions($pile->id)['notes'];

    $result = resultOf(push(pusher(), [updateOf($pile->id, ['company_id' => [2, $base], 'notes' => ['moved', $base]])]));

    expect($result)->toBe(['table' => 'piles', 'id' => $pile->id, 'outcome' => 'rejected', 'reason' => 'out_of_scope', 'message' => 'The change would move the record out of your sync groups.'])
        ->and($pile->fresh()->only('company_id', 'notes'))->toBe(['company_id' => 1, 'notes' => 'planned']);
});

it('refuses every write to a model that no push pipe authorizes', function () {
    config(['offline-sync.models' => [ConformancePile::class => []], 'offline-sync.pipes.push' => []]);
    $pile = seedPile(['notes' => 'planned']);
    $base = fieldVersions($pile->id)['notes'];
    $before = [loggedChanges(), $pile->fresh()->toArray()];

    $push = push(pusher(), [
        updateOf($pile->id, ['notes' => ['x', $base]]),
        ['table' => 'piles', 'id' => 'new-pile', 'op' => 'create', 'fields' => ['company_id' => ['value' => 1], 'project_id' => ['value' => 1]]],
    ])->assertOk();
    $delete = push(pusher('bob'), [['table' => 'piles', 'id' => $pile->id, 'op' => 'delete']])->assertOk();

    expect(array_column([...$push->json('changes'), ...$delete->json('changes')], 'reason'))->toBe(['business_rule', 'business_rule', 'business_rule'])
        ->and($push->json('changes.1.message'))->toBe('No push pipe authorizes writes to piles.')
        ->and([loggedChanges(), $pile->fresh()->toArray()])->toBe($before)
        ->and(ConformancePile::find('new-pile'))->toBeNull();
});

it('accepts a global push pipe as the authorization of every model', function () {
    config(['offline-sync.models' => [ConformancePile::class => []], 'offline-sync.pipes.push' => [AllowPush::class]]);
    $pile = seedPile(['notes' => 'planned']);

    expect(resultOf(push(pusher(), [updateOf($pile->id, ['notes' => ['x', fieldVersions($pile->id)['notes']]])]))['fields']['notes']['outcome'])->toBe('applied');
});

it('writes a value that a push pipe changed and reports it as overridden', function () {
    config(['offline-sync.models' => [ConformancePile::class => ['push' => [RefuseApproved::class]]]]);
    $pile = seedPile(['notes' => 'planned']);

    $result = resultOf(push(pusher(), [updateOf($pile->id, ['notes' => ['  Driven  ', fieldVersions($pile->id)['notes']]])]));

    expect($result['fields']['notes'])->toBe(['outcome' => 'overridden', 'version' => fieldVersions($pile->id)['notes'], 'server_value' => 'Driven'])
        ->and($pile->fresh()->notes)->toBe('Driven');
});

it('soft deletes a record and logs the delete', function () {
    $pile = seedPile();

    expect(resultOf(push(pusher(), [['table' => 'piles', 'id' => $pile->id, 'op' => 'delete']])))->toBe(['table' => 'piles', 'id' => $pile->id, 'outcome' => 'applied'])
        ->and($pile->fresh()->trashed())->toBeTrue()
        ->and(lastLogged()['op'])->toBe('delete');
});

it('deletes a record of a model without SoftDeletes for good and logs the delete', function () {
    config(['offline-sync.models' => [PileCheck::class => ['push' => [AllowPush::class]]]]);
    $check = PileCheck::create(['pile_id' => seedPile()->id]);

    expect(resultOf(push(pusher(), [['table' => 'pile_checks', 'id' => $check->id, 'op' => 'delete']])))->toBe(['table' => 'pile_checks', 'id' => $check->id, 'outcome' => 'applied'])
        ->and(DB::table('pile_checks')->where('id', $check->id)->exists())->toBeFalse()
        ->and(lastLogged())->toMatchArray(['table' => 'pile_checks', 'id' => $check->id, 'op' => 'delete', 'groups' => ['company:1', 'project:1']]);
});

it('answers pushes to a record the server deleted the same way, whether the model soft deletes or not', function (string $table, string $field, Closure $seed) {
    config(['offline-sync.models' => [ConformancePile::class => ['push' => [AllowPush::class]], PileCheck::class => ['push' => [AllowPush::class]]]]);
    $record = $seed();
    $base = fieldVersions($record->id)[$field];
    $edit = fn (string $value) => ['table' => $table, 'id' => $record->id, 'op' => 'update', 'fields' => [$field => ['value' => $value, 'base' => $base]]];
    $record->delete();
    $logged = loggedChanges();

    $mine = resultOf(push(pusher('alice'), [$edit('mine')]));
    $delete = resultOf(push(pusher('bob'), [['table' => $table, 'id' => $record->id, 'op' => 'delete']]));
    $theirs = resultOf(push(pusher('carol', ['company:2']), [$edit('theirs')]));
    $unknown = resultOf(push(pusher('dave'), [['table' => $table, 'id' => 'never-written', 'op' => 'update', 'fields' => [$field => ['value' => 'x', 'base' => 0]]]]));

    expect([$mine['outcome'], $mine['reason']])->toBe(['rejected', 'deleted_on_server'])
        ->and($delete['outcome'])->toBe('applied')
        ->and([$theirs['outcome'], $theirs['reason']])->toBe(['rejected', 'out_of_scope'])
        ->and([$unknown['outcome'], $unknown['reason']])->toBe(['rejected', 'out_of_scope'])
        ->and(loggedChanges())->toBe($logged);
})->with([
    'with SoftDeletes' => ['piles', 'notes', fn () => seedPile(['notes' => 'planned'])],
    'without SoftDeletes' => ['pile_checks', 'result', fn () => PileCheck::create(['pile_id' => seedPile()->id, 'result' => 'pass'])],
]);

it('refuses an edit of a record that a pull pipe hides as out_of_scope, though the record\'s groups are the user\'s', function () {
    config(['offline-sync.models' => [PileCheck::class => ['push' => [AllowPush::class], 'pull' => [HideHiddenChecks::class]]]]);
    $hidden = PileCheck::create(['pile_id' => seedPile()->id, 'result' => 'hidden']);

    $edit = resultOf(push(pusher(), [['table' => 'pile_checks', 'id' => $hidden->id, 'op' => 'update', 'fields' => ['result' => ['value' => 'x', 'base' => fieldVersions($hidden->id)['result']]]]]));

    expect([$edit['outcome'], $edit['reason']])->toBe(['rejected', 'out_of_scope']);
});

it('refuses a table that does not sync, with validation', function () {
    expect(resultOf(push(pusher(), [['table' => 'installs', 'id' => 'x', 'op' => 'delete']])))
        ->toBe(['table' => 'installs', 'id' => 'x', 'outcome' => 'rejected', 'reason' => 'validation', 'message' => 'installs is not a synced table.']);
});

it('answers 422 for a body that breaks the push schema, and 409 for another schema version', function (array $body) {
    $this->actingAs(pusher())->postJson('/sync/push?schema=1', $body)->assertStatus(422)->assertJsonStructure(['message']);
})->with([
    'no device' => [['cursor' => 0, 'changes' => [], 'commands' => []]],
    'update without base' => [['cursor' => 0, 'device' => 'd', 'changes' => [['table' => 'piles', 'id' => 'a', 'op' => 'update', 'fields' => ['notes' => ['value' => 'x']]]], 'commands' => []]],
    'unknown op' => [['cursor' => 0, 'device' => 'd', 'changes' => [['table' => 'piles', 'id' => 'a', 'op' => 'upsert']], 'commands' => []]],
    'delete with fields' => [['cursor' => 0, 'device' => 'd', 'changes' => [['table' => 'piles', 'id' => 'a', 'op' => 'delete', 'fields' => ['notes' => ['value' => 1]]]], 'commands' => []]],
    'negative base' => [['cursor' => 0, 'device' => 'd', 'changes' => [updateOf('a', ['notes' => ['x', -1]])], 'commands' => []]],
    'two changes to one record' => [['cursor' => 0, 'device' => 'd', 'changes' => [updateOf('a', ['notes' => ['x', 1]]), ['table' => 'piles', 'id' => 'a', 'op' => 'delete']], 'commands' => []]],
]);

it('answers 409 for a schema version the server does not serve', function () {
    $this->actingAs(pusher())->postJson('/sync/push?schema=2', ['cursor' => 0, 'device' => 'd', 'changes' => [], 'commands' => []])
        ->assertStatus(409)->assertExactJson(['message' => 'This server does not serve schema version 2.']);
});

it('reports its own version when a writer waiting on the same row commits right after it', function () {
    config(['offline-sync.models' => [ConformancePile::class => ['push' => [RunDuringPush::class]]]]);
    config(['database.connections.observer' => config('database.connections.pgsql')]);
    $pile = seedPile(['notes' => 'planned']);
    $base = fieldVersions($pile->id)['notes'];

    $input = new InputStream;
    $writer = new Process([PHP_BINARY, dirname(__DIR__).'/Support/update-pile.php', $pile->id, 'Writer']);
    $writer->setInput($input)->setTimeout(60)->start();
    $writer->waitUntil(fn () => str_contains($writer->getOutput(), "ready\n"));

    // While the push holds the row, the writer's update starts and waits on the row lock, so it
    // commits the moment the push commits, with the very next version.
    RunDuringPush::$callback = function () use ($input, $writer) {
        $input->write("go\n");
        $input->close();

        $deadline = microtime(true) + 10;

        while (! DB::connection('observer')->table('pg_stat_activity')->where('wait_event_type', 'Lock')->where('query', 'like', 'update "piles"%')->exists()) {
            // Reading the output also pumps the writer's input, which delivers the start signal.
            expect(microtime(true))->toBeLessThan($deadline, $writer->getOutput().$writer->getErrorOutput());
            usleep(1000);
        }
    };

    $result = resultOf(push(pusher(), [updateOf($pile->id, ['notes' => ['Pushed', $base]])]));
    RunDuringPush::$callback = null;
    $writer->wait();
    $log = loggedChanges();

    expect($writer->isSuccessful())->toBeTrue($writer->getErrorOutput())
        ->and($result['fields']['notes'])->toBe(['outcome' => 'applied', 'version' => $log[1]['version']])
        ->and($log)->toHaveCount(3)
        ->and($log[2]['version'])->toBe($log[1]['version'] + 1)
        ->and(fieldVersions($pile->id)['notes'])->toBe($log[2]['version'])
        ->and(json_decode(DB::table('sync_mutations')->value('result'), true))->toBe($result['fields']['notes'])
        ->and($pile->fresh()->notes)->toBe('Writer');
});

final class HideHiddenChecks
{
    public function handle(PullQuery $pull, Closure $next): mixed
    {
        $pull->query->where('result', '!=', 'hidden');

        return $next($pull);
    }
}

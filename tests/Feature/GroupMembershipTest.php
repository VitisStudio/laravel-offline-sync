<?php

use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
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
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));
});

function projectPile(int $project, string $notes = ''): ConformancePile
{
    return tap((new ConformancePile)->forceFill(['company_id' => 1, 'project_id' => $project, 'notes' => $notes]))->save()->refresh();
}

/** @return array<string, mixed> */
function memberGroups(User $user): array
{
    return DB::table('sync_user_groups')->where('user_id', (string) $user->id)->orderBy('group_key')->get(['group_key', 'left_version'])
        ->mapWithKeys(fn ($row) => [$row->group_key => $row->left_version === null ? 'current' : 'left'])->all();
}

it('records a leave on groupsChanged, then the next pull lists it as left and sends none of its changes', function () {
    $user = User::create(['key' => 'chief', 'groups' => ['project:1', 'project:2'], 'api_token' => 'chief']);
    $kept = projectPile(1);
    $moved = projectPile(2);
    $cursor = $this->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1')->json('cursor');

    $user->update(['groups' => ['project:1']]);
    OfflineSync::groupsChanged($user);

    expect(memberGroups($user))->toMatchArray(['project:1' => 'current', 'project:2' => 'left']);

    $moved->forceFill(['notes' => 'after the leave'])->save();
    $kept->forceFill(['notes' => 'still mine'])->save();
    $pull = $this->actingAs($user)->getJson("/sync/pull?cursor={$cursor}&schema=1")->assertOk();

    expect($pull->json('groups'))->toBe(['joined' => [], 'left' => ['project:2']])
        ->and(array_column($pull->json('changes.piles.upserted'), 'id'))->toBe([$kept->id])
        ->and($pull->json('changes.piles.deleted'))->toBe([]);
});

it('refuses a push to a row only in a left group as out_of_scope, and never writes it', function () {
    $user = User::create(['key' => 'chief', 'groups' => ['project:2'], 'api_token' => 'chief']);
    $pile = projectPile(2, 'theirs now');
    $base = $this->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1')->json('changes.piles.upserted.0._field_versions.notes');

    $user->update(['groups' => ['project:1']]);
    OfflineSync::groupsChanged($user);

    $push = $this->actingAs($user)->postJson('/sync/push?schema=1', ['cursor' => 0, 'device' => 'd', 'commands' => [], 'changes' => [
        ['table' => 'piles', 'id' => $pile->id, 'op' => 'update', 'fields' => ['notes' => ['value' => 'mine', 'base' => $base]]],
    ]]);

    expect($push->assertOk()->json('changes.0'))->toBe(['table' => 'piles', 'id' => $pile->id, 'outcome' => 'rejected', 'reason' => 'out_of_scope'])
        ->and($pile->fresh()->notes)->toBe('theirs now');
});

it('waits for the app\'s commit before it records the change', function () {
    $user = User::create(['key' => 'chief', 'groups' => ['project:1'], 'api_token' => 'chief']);
    OfflineSync::groupsChanged($user);

    DB::transaction(function () use ($user) {
        $user->update(['groups' => ['project:2']]);
        OfflineSync::groupsChanged($user);

        expect(memberGroups($user))->toMatchArray(['project:1' => 'current']);
    });

    expect(memberGroups($user))->toMatchArray(['project:1' => 'left', 'project:2' => 'current']);
});

it('takes no lock on a pull whose groups did not change, whatever the collation', function () {
    DB::statement('CREATE COLLATION IF NOT EXISTS sync_test_icu (provider = icu, locale = \'en-US\')');
    DB::statement('ALTER TABLE sync_user_groups ALTER COLUMN group_key TYPE text COLLATE sync_test_icu');
    $user = User::create(['key' => 'chief', 'groups' => ['Project:1', 'company:1'], 'api_token' => 'chief']);
    $this->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1')->assertOk();
    $locks = 0;
    DB::listen(function ($query) use (&$locks) {
        $locks += (int) str_contains($query->sql, 'pg_advisory_xact_lock');
    });

    $this->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1')->assertOk();

    expect($locks)->toBe(0);
});

it('refuses a resolver group key that starts with the server\'s prefix', function () {
    $user = User::create(['key' => 'chief', 'groups' => ['_user:99'], 'api_token' => 'chief']);

    $this->withoutExceptionHandling();
    $this->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1');
})->throws(LogicException::class, 'is the server\'s');

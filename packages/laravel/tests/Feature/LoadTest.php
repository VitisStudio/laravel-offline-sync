<?php

use Illuminate\Testing\TestResponse;
use VitisStudio\OfflineSync\Pipes\Pull\PullQuery;
use VitisStudio\OfflineSync\Tests\Fixtures\LazyInstall;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Fixtures\PilePhoto;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

usesCommittedWrites();

beforeEach(function () {
    config([
        'offline-sync.models' => [Pile::class => [], PilePhoto::class => [], LazyInstall::class => []],
        'offline-sync.resolver' => GroupsFromUser::class,
    ]);
});

/** @param  list<array<string, mixed>>  $requests */
function load(User $user, array $requests, int $schema = 1): TestResponse
{
    return test()->actingAs($user)->postJson("/sync/load?schema={$schema}", ['requests' => $requests]);
}

it('loads a pile\'s photos by pile_id, and nothing outside the user\'s groups', function () {
    $user = streamUser(['project:1']);
    $mine = Pile::create(['company_id' => 7, 'project_id' => 1]);
    $theirs = Pile::create(['company_id' => 7, 'project_id' => 2]);
    $before = PilePhoto::create(['pile_id' => $mine->id, 'caption' => 'Before driving']);
    $after = PilePhoto::create(['pile_id' => $mine->id, 'caption' => 'After driving']);
    PilePhoto::create(['pile_id' => $mine->id, 'caption' => 'Discarded'])->delete();
    PilePhoto::create(['pile_id' => $theirs->id, 'caption' => 'Another project']);

    $mineStream = streamLines(load($user, [['table' => 'pile_photos', 'key' => 'pile_id', 'value' => $mine->id]]));
    $theirsStream = streamLines(load($user, [['table' => 'pile_photos', 'key' => 'pile_id', 'value' => $theirs->id]]));
    $pull = test()->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1')->json();

    expect(streamedIds($mineStream, 'pile_photos'))->toEqualCanonicalizing([$before->id, $after->id])
        ->and(array_column($mineStream['rows'], 'table'))->toBe(['pile_photos', 'pile_photos'])
        ->and(collect($mineStream['rows'])->pluck('row')->sortBy('id')->values()->all())->toEqual(collect($pull['changes']['pile_photos']['upserted'])->sortBy('id')->values()->all())
        ->and($mineStream['rows'][0]['row']['_groups'])->toBe(['company:7', 'project:1'])
        ->and($theirsStream['rows'])->toBe([])
        ->and($mineStream['end'])->toBe(['cursor' => $pull['cursor'], 'groups' => ["_user:{$user->id}", 'project:1', 'public']]);
});

it('loads a Lazy model in full, and several requests in order, in one stream', function () {
    $user = streamUser(['company:7']);
    $install = LazyInstall::create(['company_id' => 7, 'name' => 'Riverside']);
    LazyInstall::create(['company_id' => 8, 'name' => 'Elsewhere']);
    $pile = Pile::create(['company_id' => 7, 'project_id' => 1]);
    $photo = PilePhoto::create(['pile_id' => $pile->id, 'caption' => 'Before driving']);

    $stream = streamLines(load($user, [['table' => 'installs'], ['table' => 'pile_photos', 'key' => 'pile_id', 'value' => $pile->id]]));

    expect(array_map(fn ($line) => [$line['table'], $line['row']['id']], $stream['rows']))->toBe([['installs', $install->id], ['pile_photos', $photo->id]])
        ->and($stream['rows'][0]['row'])->toMatchArray(['name' => 'Riverside', '_groups' => ['company:7']]);
});

it('loads through the pull pipes', function () {
    $user = streamUser(['company:7']);
    $pile = Pile::create(['company_id' => 7, 'project_id' => 1]);
    PilePhoto::create(['pile_id' => $pile->id, 'caption' => 'Before driving']);
    $kept = PilePhoto::create(['pile_id' => $pile->id, 'caption' => 'Keep']);
    config(['offline-sync.models' => [PilePhoto::class => ['pull' => [OnlyKeptCaptions::class]]]]);

    expect(streamedIds(streamLines(load($user, [['table' => 'pile_photos', 'key' => 'pile_id', 'value' => $pile->id]])), 'pile_photos'))->toBe([$kept->id]);
});

it('refuses an Instant model, an unknown table, an undeclared key or a Partial model in full with 422', function (array $request) {
    $user = streamUser(['company:7']);

    load($user, [$request])->assertStatus(422)->assertJsonStructure(['message']);
})->with([
    'instant model' => [['table' => 'piles']],
    'instant model by key' => [['table' => 'piles', 'key' => 'project_id', 'value' => 1]],
    'unknown table' => [['table' => 'equipment']],
    'the commands table' => [['table' => 'sync_commands']],
    'undeclared key' => [['table' => 'pile_photos', 'key' => 'caption', 'value' => 'x']],
    'partial model in full' => [['table' => 'pile_photos']],
    'key without value' => [['table' => 'pile_photos', 'key' => 'pile_id']],
    'value of another type' => [['table' => 'pile_photos', 'key' => 'pile_id', 'value' => ['x']]],
    'extra field' => [['table' => 'installs', 'limit' => 1]],
]);

it('refuses a malformed body with 422 and another schema with 409', function () {
    $user = streamUser(['company:7']);

    foreach ([[], ['requests' => []], ['requests' => 'installs'], ['requests' => [['table' => 'installs']], 'extra' => true], ['requests' => ['installs']]] as $body) {
        test()->actingAs($user)->postJson('/sync/load?schema=1', $body)->assertStatus(422);
    }

    test()->actingAs($user)->postJson('/sync/load', ['requests' => [['table' => 'installs']]])->assertStatus(422);
    load($user, [['table' => 'installs']], schema: 2)->assertStatus(409);
});

final class OnlyKeptCaptions
{
    public function handle(PullQuery $pull, Closure $next): mixed
    {
        $pull->query->where('caption', 'Keep');

        return $next($pull);
    }
}

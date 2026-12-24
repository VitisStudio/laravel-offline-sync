<?php

use Illuminate\Testing\TestResponse;
use VitisStudio\OfflineSync\Pipes\Pull\PullQuery;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Fixtures\PilePhoto;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

usesCommittedWrites();

beforeEach(function () {
    config([
        'offline-sync.models' => [Pile::class => [], PilePhoto::class => []],
        'offline-sync.resolver' => GroupsFromUser::class,
    ]);
});

function bootstrap(User $user, ?string $groups = null, int $schema = 1): TestResponse
{
    $query = http_build_query(array_filter(['groups' => $groups, 'schema' => $schema], fn ($value) => $value !== null));

    return test()->actingAs($user)->get("/sync/bootstrap?{$query}");
}

it('streams the instant rows of all the user\'s groups and ends with the pull\'s cursor and the groups', function () {
    $user = streamUser(['company:7']);
    $mine = Pile::create(['company_id' => 7, 'project_id' => 1, 'status' => 'driven', 'hours' => 6]);
    $mine->update(['notes' => 'Refusal at 30 ft']);
    $other = Pile::create(['company_id' => 8, 'project_id' => 2]);
    Pile::create(['company_id' => 7, 'project_id' => 3])->delete();

    $stream = streamLines(bootstrap($user));
    $pull = test()->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1')->json();

    expect($stream['rows'])->toBe([['table' => 'piles', 'row' => $pull['changes']['piles']['upserted'][0]]])
        ->and($stream['rows'][0]['row']['id'])->toBe($mine->id)
        ->and($stream['end'])->toBe(['cursor' => $pull['cursor'], 'groups' => ["_user:{$user->id}", 'company:7', 'public']])
        ->and(streamedIds($stream))->not->toContain($other->id);
});

it('streams only the requested groups that the user holds', function () {
    $user = streamUser(['company:7', 'project:1', 'project:2']);
    $one = Pile::create(['company_id' => 7, 'project_id' => 1]);
    $two = Pile::create(['company_id' => 7, 'project_id' => 2]);
    Pile::create(['company_id' => 7, 'project_id' => 3]);
    $foreign = Pile::create(['company_id' => 9, 'project_id' => 9]);

    expect(streamedIds(streamLines(bootstrap($user, 'project:1,project:9'))))->toBe([$one->id])
        ->and(streamedIds(streamLines(bootstrap($user, 'project:2,company:9'))))->toBe([$two->id])
        ->and(streamLines(bootstrap($user, 'project:9'))['rows'])->toBe([])
        ->and(streamLines(bootstrap($user, 'project:9'))['end']['groups'])->toBe(["_user:{$user->id}", 'company:7', 'project:1', 'project:2', 'public'])
        ->and(streamedIds(streamLines(bootstrap($user))))->not->toContain($foreign->id);
});

it('holds no Partial rows', function () {
    $user = streamUser(['company:7']);
    $pile = Pile::create(['company_id' => 7, 'project_id' => 1]);
    PilePhoto::create(['pile_id' => $pile->id, 'caption' => 'Before driving']);

    $stream = streamLines(bootstrap($user));

    expect(array_unique(array_column($stream['rows'], 'table')))->toBe(['piles'])
        ->and(test()->actingAs($user)->getJson('/sync/pull?cursor=0&schema=1')->json('changes.pile_photos.upserted'))->toHaveCount(1);
});

it('streams through the pull pipes', function () {
    $user = streamUser(['company:7']);
    Pile::create(['company_id' => 7, 'project_id' => 1, 'status' => 'planned']);
    $driven = Pile::create(['company_id' => 7, 'project_id' => 1, 'status' => 'driven']);
    config(['offline-sync.models' => [Pile::class => ['pull' => [StreamOnlyDriven::class]]]]);

    expect(streamedIds(streamLines(bootstrap($user))))->toBe([$driven->id]);
});

it('streams every row of a set larger than one chunk, each once', function () {
    $user = streamUser(['company:7']);
    Pile::insert(array_map(fn (int $n) => ['id' => sprintf('%026d', $n), 'company_id' => 7, 'project_id' => $n % 3, 'created_at' => now(), 'updated_at' => now()], range(1, 2500)));
    Pile::insert([['id' => sprintf('%026d', 9999), 'company_id' => 8, 'project_id' => 1, 'created_at' => now(), 'updated_at' => now()]]);

    $ids = streamedIds(streamLines(bootstrap($user)));

    expect($ids)->toHaveCount(2500)->and(array_unique($ids))->toHaveCount(2500)->and($ids)->not->toContain(sprintf('%026d', 9999));
});

it('brings a client that applies the stream and then pulls from its cursor to the server\'s rows, whatever commits during the stream', function () {
    $user = streamUser(['company:7']);
    Pile::insert(array_map(fn (int $n) => ['id' => sprintf('1%025d', $n), 'company_id' => 7, 'project_id' => 1, 'status' => 'planned', 'created_at' => now(), 'updated_at' => now()], range(1, 1500)));
    $streamed = sprintf('1%025d', 10);
    $deletedEarly = sprintf('1%025d', 20);
    $deletedLate = sprintf('1%025d', 1400);
    $movedLate = sprintf('1%025d', 1450);

    // Once the first chunk is read, and before the second, other writers commit: a row already
    // streamed changes and another is deleted, a row that sorts before the read position is
    // created, and rows not yet read are deleted or moved out of the user's groups.
    $wrote = false;
    Pile::retrieved(function () use (&$wrote, $streamed, $deletedEarly, $deletedLate, $movedLate) {
        if ($wrote) {
            return;
        }
        $wrote = true;
        Pile::whereKey($streamed)->update(['status' => 'driven']);
        Pile::whereKey($deletedEarly)->first()->delete();
        (new Pile)->forceFill(['id' => sprintf('0%025d', 1), 'company_id' => 7, 'project_id' => 1, 'status' => 'new'])->save();
        Pile::whereKey($deletedLate)->first()->delete();
        Pile::whereKey($movedLate)->update(['company_id' => 8]);
    });

    $stream = streamLines(bootstrap($user));
    $client = [];
    foreach ($stream['rows'] as $line) {
        $client[$line['row']['id']] = $line['row']['status'];
    }

    $pull = test()->actingAs($user)->getJson("/sync/pull?cursor={$stream['end']['cursor']}&schema=1")->assertOk()->json();
    foreach ($pull['changes']['piles']['upserted'] as $row) {
        $client[$row['id']] = $row['status'];
    }
    foreach ($pull['changes']['piles']['deleted'] as $id) {
        unset($client[$id]);
    }
    ksort($client);

    $server = Pile::where('company_id', 7)->orderBy('id')->pluck('status', 'id')->all();

    expect($wrote)->toBeTrue()
        ->and(array_key_exists(sprintf('0%025d', 1), $server))->toBeTrue()
        ->and(streamedIds($stream))->not->toContain(sprintf('0%025d', 1))
        ->and($client)->toBe($server)
        ->and($client[$streamed])->toBe('driven');
});

it('answers a bad schema or groups parameter with 422, and another schema with 409', function () {
    $user = streamUser(['company:7']);

    foreach (['schema=x', '', 'schema=1&groups=', 'schema=1&groups=a,,b', 'schema=1&groups=a%20b'] as $query) {
        test()->actingAs($user)->getJson("/sync/bootstrap?{$query}")->assertStatus(422)->assertJsonStructure(['message']);
    }

    test()->actingAs($user)->getJson('/sync/bootstrap?schema=2')->assertStatus(409);
});

final class StreamOnlyDriven
{
    public function handle(PullQuery $pull, Closure $next): mixed
    {
        $pull->query->where('status', 'driven');

        return $next($pull);
    }
}

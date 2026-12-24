<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use VitisStudio\OfflineSync\Pipes\Pull\PullQuery;
use VitisStudio\OfflineSync\Tests\Fixtures\Crew;
use VitisStudio\OfflineSync\Tests\Fixtures\Install;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

usesCommittedWrites();

beforeEach(function () {
    config(['offline-sync.models' => [Pile::class => []], 'offline-sync.resolver' => GroupsFromUser::class]);
});

/** @param  list<string>  $groups */
function syncUser(array $groups, string $key = 'alice'): User
{
    return User::create(['key' => $key, 'groups' => $groups, 'api_token' => $key]);
}

function pull(User $user, int $cursor, int $schema = 1): TestResponse
{
    return test()->actingAs($user)->getJson("/sync/pull?cursor={$cursor}&schema={$schema}");
}

/** @return list<string> */
function upsertedIds(TestResponse $pull, string $table = 'piles'): array
{
    return array_column($pull->json("changes.{$table}.upserted") ?? [], 'id');
}

/** Whether a 4xx or 5xx body is exactly protocol/schemas/error-response.json: a message and nothing else. */
function isErrorBody(TestResponse $response): bool
{
    return array_keys($response->json()) === ['message'] && is_string($response->json('message'));
}

it('serves an empty pull and reports the groups a new user joined, the server\'s own included', function () {
    $user = syncUser(['company:1']);
    $pull = pull($user, 0);

    $pull->assertOk()->assertExactJson([
        'cursor' => 1,
        'reset' => false,
        'groups' => ['joined' => ["_user:{$user->id}", 'company:1', 'public'], 'left' => []],
        'changes' => [],
    ]);
    expect($pull->getContent())->toContain('"changes":{}');
});

it('lists every change in the user\'s groups as upserted rows, with field versions and groups', function () {
    $user = syncUser(['company:7', 'project:12']);
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12, 'status' => 'planned', 'hours' => 6]);
    $pile->update(['notes' => 'Refusal at 30 ft']);
    $versions = DB::table('sync_changes')->orderBy('version')->pluck('version')->all();

    $pull = pull($user, 0)->assertOk();

    expect($pull->json('changes.piles'))->toBe([
        'upserted' => [[
            'id' => $pile->id,
            'project_id' => 12,
            'status' => 'planned',
            'notes' => 'Refusal at 30 ft',
            'hours' => 6,
            '_field_versions' => ['hours' => $versions[0], 'notes' => $versions[1], 'project_id' => $versions[0], 'status' => $versions[0]],
            '_groups' => ['company:7', 'project:12'],
        ]],
        'deleted' => [],
    ])->and($pull->json('cursor'))->toBe(3);
});

it('never lists a change in a group the user lacks', function () {
    $alice = syncUser(['company:7', 'project:12']);
    $mine = Pile::create(['company_id' => 7, 'project_id' => 12]);
    $otherCompany = Pile::create(['company_id' => 8, 'project_id' => 40]);
    $otherCompany->update(['status' => 'driven']);
    $otherCompany->delete();
    Pile::create(['company_id' => 9, 'project_id' => 13]);

    $pull = pull($alice, 0)->assertOk();

    expect($pull->json('changes'))->toBe(['piles' => ['upserted' => [$pull->json('changes.piles.upserted.0')], 'deleted' => []]])
        ->and(upsertedIds($pull))->toBe([$mine->id]);
});

it('gives a client with cursor N every change after N and none before', function () {
    $user = syncUser(['company:7']);
    $before = Pile::create(['company_id' => 7, 'project_id' => 1]);
    $cursor = pull($user, 0)->json('cursor');
    $after = Pile::create(['company_id' => 7, 'project_id' => 2]);
    $before->update(['status' => 'driven']);

    $pull = pull($user, $cursor)->assertOk();

    expect(upsertedIds($pull))->toBe([$after->id, $before->id])
        ->and($pull->json('changes.piles.upserted.1.status'))->toBe('driven')
        ->and($pull->json('cursor'))->toBe((int) DB::table('sync_changes')->max('version'))
        ->and(pull($user, $pull->json('cursor'))->json('changes'))->toBe([]);
});

it('lists a record once, with its current values, however many changes it had', function () {
    $user = syncUser(['company:7']);
    $pile = Pile::create(['company_id' => 7, 'project_id' => 1, 'status' => 'planned']);
    $pile->update(['status' => 'set']);
    $pile->update(['status' => 'driven']);

    $pull = pull($user, 0);

    expect($pull->json('changes.piles.upserted'))->toHaveCount(1)
        ->and($pull->json('changes.piles.upserted.0.status'))->toBe('driven');
});

it('lists a soft-deleted record as deleted', function () {
    $user = syncUser(['company:7']);
    $pile = Pile::create(['company_id' => 7, 'project_id' => 1]);
    $cursor = pull($user, 0)->json('cursor');

    $pile->delete();

    expect(pull($user, $cursor)->json('changes.piles'))->toBe(['upserted' => [], 'deleted' => [$pile->id]]);
});

it('lists a deleted record with a numeric id as a string', function () {
    $user = syncUser(['company:7']);
    $pile = new Pile(['company_id' => 7, 'project_id' => 1]);
    $pile->id = '42';
    $pile->save();
    $cursor = pull($user, 0)->json('cursor');

    $pile->delete();
    $pull = pull($user, $cursor)->assertOk();

    expect($pull->json('changes.piles.deleted'))->toBe(['42'])
        ->and($pull->getContent())->toContain('"deleted":["42"]');
});

it('lists a record that the app moved out of the user\'s groups as deleted', function () {
    $user = syncUser(['project:1']);
    $pile = Pile::create(['company_id' => 7, 'project_id' => 1]);
    $cursor = pull($user, 0)->json('cursor');

    $pile->update(['project_id' => 2]);

    expect(pull($user, $cursor)->json('changes.piles'))->toBe(['upserted' => [], 'deleted' => [$pile->id]]);
});

it('reports joined and left groups after the cursor, and again after a lost response', function () {
    $user = syncUser(['company:7', 'project:1']);
    $cursor = pull($user, 0)->json('cursor');

    $user->update(['groups' => ['company:7', 'project:2']]);

    $first = pull($user, $cursor)->assertOk();
    $resent = pull($user, $cursor)->assertOk();

    expect($first->json('groups'))->toBe(['joined' => ['project:2'], 'left' => ['project:1']])
        ->and($resent->json('groups'))->toBe($first->json('groups'))
        ->and($first->json('cursor'))->toBeGreaterThan($cursor)
        ->and(pull($user, $first->json('cursor'))->json('groups'))->toBe(['joined' => [], 'left' => []]);
});

it('lists changes in a group the user joins, once the pull has recorded it', function () {
    $user = syncUser(['company:7']);
    $cursor = pull($user, 0)->json('cursor');
    $pile = Pile::create(['company_id' => 8, 'project_id' => 3]);

    expect(upsertedIds(pull($user, $cursor)))->toBe([]);

    $user->update(['groups' => ['company:7', 'project:3']]);

    expect(upsertedIds(pull($user, $cursor)))->toBe([$pile->id]);
});

it('resets a cursor newer than any version the server gave out', function () {
    $user = syncUser(['company:7']);
    Pile::create(['company_id' => 7, 'project_id' => 1]);

    pull($user, 999)->assertOk()->assertExactJson(['cursor' => 2, 'reset' => true, 'groups' => ['joined' => [], 'left' => []], 'changes' => []]);
});

it('resets a cursor below the newest prune\'s watermark, and serves the watermark itself', function () {
    $user = syncUser(['company:7']);
    foreach (range(1, 4) as $project) {
        Pile::create(['company_id' => 7, 'project_id' => $project]);
    }
    $through = (int) DB::table('sync_changes')->min('version') + 1;
    DB::table('sync_changes')->where('version', '<=', $through)->delete();
    DB::table('sync_prunes')->insert(['pruned_through' => $through]);

    expect(pull($user, $through - 1)->json('reset'))->toBeTrue()
        ->and(pull($user, $through)->json('reset'))->toBeFalse()
        ->and(pull($user, $through)->json('changes.piles.upserted'))->toHaveCount(2);
});

it('serves cursor 0 on a fresh server whose first version went to a group join', function () {
    $user = syncUser(['company:7']);
    pull($user, 0)->assertOk();
    $pile = Pile::create(['company_id' => 7, 'project_id' => 1]);

    expect((int) DB::table('sync_changes')->min('version'))->toBe(2);
    pull($user, 0)->assertOk()->assertJsonPath('reset', false)->assertJsonPath('changes.piles.upserted.0.id', $pile->id);
});

it('keeps a cursor at the watermark valid when the prune deleted the whole log', function () {
    $user = syncUser(['company:7']);
    pull($user, 0)->assertOk();
    Pile::create(['company_id' => 7, 'project_id' => 1]);
    $through = (int) DB::table('sync_changes')->max('version');
    DB::table('sync_changes')->delete();
    DB::table('sync_prunes')->insert(['pruned_through' => $through]);

    pull($user, $through)->assertOk()->assertJsonPath('reset', false)->assertJsonPath('cursor', $through);
});

it('runs the global pull pipes, then the model\'s own, and lists what they hide as deleted', function () {
    $user = syncUser(['company:7']);
    $planned = Pile::create(['company_id' => 7, 'project_id' => 1, 'status' => 'planned']);
    $driven = Pile::create(['company_id' => 7, 'project_id' => 1, 'status' => 'driven']);
    $hidden = Pile::create(['company_id' => 7, 'project_id' => 1, 'status' => 'driven', 'hours' => 9]);

    PipeLog::$calls = [];
    config([
        'offline-sync.pipes.pull' => [OnlyDriven::class],
        'offline-sync.models' => [Pile::class => ['pull' => [HoursBelowNine::class]]],
    ]);

    $pull = pull($user, 0)->assertOk();

    expect(upsertedIds($pull))->toBe([$driven->id])
        ->and($pull->json('changes.piles.deleted'))->toBe([$planned->id, $hidden->id])
        ->and(PipeLog::$calls)->toBe([OnlyDriven::class, HoursBelowNine::class]);
});

it('never lists a Syncable model that is not in config', function () {
    $user = syncUser(['company:7']);
    Install::create(['company_id' => 7, 'name' => 'Riverside']);

    $pull = pull($user, 0)->assertOk();

    expect($pull->json('changes'))->toBe([])
        ->and($pull->json('cursor'))->toBe(2);
});

it('refuses to pull while a configured model has no sync trigger', function () {
    $user = syncUser(['company:7']);
    Pile::create(['company_id' => 7, 'project_id' => 1]);
    config(['offline-sync.models' => [Pile::class => [], Crew::class => []]]);

    $pull = pull($user, 0)->assertStatus(500);

    expect(isErrorBody($pull))->toBeTrue()
        ->and($pull->getContent())->not->toContain('company:7');
});

it('refuses to pull with no group resolver', function () {
    $user = syncUser(['company:7']);
    config(['offline-sync.resolver' => null]);

    pull($user, 0)->assertStatus(500);
});

it('answers a bad cursor with 422, another schema with 409, and no user with 401', function () {
    $user = syncUser(['company:7']);

    foreach (['cursor=-1&schema=1', 'cursor=01&schema=1', 'cursor=1.5&schema=1', 'schema=1', 'cursor=9007199254740992&schema=1', 'cursor=0'] as $query) {
        $response = test()->actingAs($user)->getJson("/sync/pull?{$query}")->assertStatus(422);
        expect(isErrorBody($response))->toBeTrue();
    }

    expect(isErrorBody(pull($user, 0, schema: 2)->assertStatus(409)))->toBeTrue();

    auth()->forgetGuards();
    $anonymous = $this->getJson('/sync/pull?cursor=0&schema=1')->assertStatus(401);
    expect(isErrorBody($anonymous))->toBeTrue();
});

final class PipeLog
{
    /** @var list<string> */
    public static array $calls = [];
}

final class OnlyDriven
{
    public function handle(PullQuery $pull, Closure $next): mixed
    {
        PipeLog::$calls[] = self::class;
        $pull->query->where('status', 'driven');

        return $next($pull);
    }
}

final class HoursBelowNine
{
    public function handle(PullQuery $pull, Closure $next): mixed
    {
        PipeLog::$calls[] = self::class;
        $pull->query->where(fn ($query) => $query->whereNull('hours')->orWhere('hours', '<', 9));

        return $next($pull);
    }
}

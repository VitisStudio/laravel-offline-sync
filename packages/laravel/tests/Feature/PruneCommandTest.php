<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

usesCommittedWrites();

beforeEach(fn () => config(['offline-sync.models' => [Pile::class => []], 'offline-sync.resolver' => GroupsFromUser::class]));

/** Writes a pile in company 7 whose log row is $days old, and returns that row's version. */
function changeAged(float $days): int
{
    $pile = Pile::create(['company_id' => 7, 'project_id' => 1]);
    $version = (int) DB::table('sync_changes')->where('record_id', $pile->id)->value('version');
    DB::update('UPDATE sync_changes SET created_at = now() - make_interval(secs => ?::float8 * 86400) WHERE version = ?', [$days, $version]);

    return $version;
}

function prunePull(User $user, int $cursor): array
{
    return test()->actingAs($user)->getJson("/sync/pull?cursor={$cursor}&schema=1")->assertOk()->json();
}

it('resets a 31-day-old cursor after a 30-day prune, and serves a 29-day-old one', function () {
    $user = User::create(['key' => 'alice', 'groups' => ['company:7'], 'api_token' => 'alice']);
    prunePull($user, 0);
    changeAged(32);
    $cursor31 = changeAged(31);
    $pruned = changeAged(30.5);
    $cursor29 = changeAged(29);
    $recent = changeAged(0);
    config(['offline-sync.retention_days' => 30]);

    $this->artisan('sync:prune')->expectsOutputToContain("through version {$pruned}")->assertSuccessful();

    expect(DB::table('sync_changes')->orderBy('version')->pluck('version')->all())->toBe([$cursor29, $recent])
        ->and(DB::table('sync_prunes')->pluck('pruned_through')->all())->toBe([$pruned])
        ->and(prunePull($user, $cursor31))->toMatchArray(['reset' => true, 'changes' => []])
        ->and(prunePull($user, $cursor29)['reset'])->toBeFalse()
        ->and(prunePull($user, $cursor29)['changes']['piles']['upserted'])->toHaveCount(1);
});

it('deletes a younger row below the newest old version, so the log holds every change above the watermark', function () {
    $younger = changeAged(1);
    $old = changeAged(40);

    $this->artisan('sync:prune')->assertSuccessful();

    expect($younger)->toBeLessThan($old)
        ->and(DB::table('sync_changes')->count())->toBe(0)
        ->and(DB::table('sync_prunes')->value('pruned_through'))->toBe($old);
});

it('changes nothing when no row is older than the retention, and again when run twice', function () {
    changeAged(10);

    $this->artisan('sync:prune')->expectsOutputToContain('No sync_changes row is older than 30 days.')->assertSuccessful();
    expect(DB::table('sync_changes')->count())->toBe(1)->and(DB::table('sync_prunes')->count())->toBe(0);

    changeAged(31);
    $this->artisan('sync:prune')->assertSuccessful();
    $this->artisan('sync:prune')->assertSuccessful();

    expect(DB::table('sync_prunes')->count())->toBe(1);
});

it('deletes the groups a user left at or below the watermark, and keeps the rest', function () {
    DB::table('sync_user_groups')->insert([
        ['user_id' => '1', 'group_key' => 'project:1', 'joined_version' => 1, 'left_version' => 2],
        ['user_id' => '1', 'group_key' => 'project:2', 'joined_version' => 1, 'left_version' => 99],
        ['user_id' => '1', 'group_key' => 'company:7', 'joined_version' => 1, 'left_version' => null],
    ]);
    DB::statement("SELECT setval('sync_version_seq', 2)");
    changeAged(31);

    $this->artisan('sync:prune')->assertSuccessful();

    expect(DB::table('sync_user_groups')->orderBy('group_key')->pluck('group_key')->all())->toBe(['company:7', 'project:2']);
});

it('refuses a retention below one day', function () {
    changeAged(31);
    config(['offline-sync.retention_days' => 0]);

    $this->artisan('sync:prune')->assertFailed();

    expect(DB::table('sync_changes')->count())->toBe(1);
});

it('runs every day', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains($event->command, 'sync:prune'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('0 0 * * *');
});

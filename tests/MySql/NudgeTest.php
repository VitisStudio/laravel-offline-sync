<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Events\SyncChanged;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Groups\UserGroups;
use VitisStudio\OfflineSync\Nudge\Nudger;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

onMySql();

beforeEach(function () {
    config(['offline-sync.resolver' => GroupsFromUser::class]);
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));
    Event::fake([SyncChanged::class]);
});

/** @param  list<string>  $groups */
function mySqlMember(string $key, array $groups): User
{
    $user = User::create(['key' => $key, 'groups' => $groups, 'api_token' => $key]);
    app(UserGroups::class)->refresh($user);

    return $user;
}

it('nudges after a raw UPDATE, because each poll of the feed stamps first', function () {
    $user = mySqlMember('first', ['project:12']);
    mySqlMember('other', ['project:9']);
    DB::insert("INSERT INTO piles (id, company_id, project_id) VALUES ('raw', 1, 12)");
    nudgedThroughNow();
    $nudger = app(Nudger::class);
    $nudger->turn(0);

    DB::update("UPDATE piles SET notes = 'typed by hand' WHERE id = 'raw'");
    $started = hrtime(true);
    $nudged = $nudger->turn(2000);
    $ms = (hrtime(true) - $started) / 1e6;

    expect($nudged)->toBe(1)
        ->and($ms)->toBeLessThan(500.0);
    Event::assertDispatchedTimes(SyncChanged::class, 1);
    Event::assertDispatched(SyncChanged::class, fn (SyncChanged $event) => $event->userIds === [(string) $user->id]
        && $event->cursor === (int) DB::table('sync_changes')->max('version') && $event->groups === ['project:12']);
});

it('nudges a user whose own groups change, and no one for a rolled-back write', function () {
    $user = mySqlMember('first', ['project:9']);
    nudgedThroughNow();
    $nudger = app(Nudger::class);
    $nudger->turn(0);

    rescue(fn () => DB::transaction(function () {
        DB::insert("INSERT INTO piles (id, company_id, project_id) VALUES ('never', 1, 9)");

        throw new RuntimeException('roll back');
    }), report: false);
    $quiet = $nudger->turn(300);

    $user->update(['groups' => ['project:9', 'project:12']]);
    app(UserGroups::class)->refresh($user);

    expect($quiet)->toBe(0)
        ->and($nudger->turn(2000))->toBe(1);
    Event::assertDispatched(SyncChanged::class, fn (SyncChanged $event) => $event->userIds === [(string) $user->id] && $event->groups === ['project:12']);
});

<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Events\SyncChanged;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Groups\UserGroups;
use VitisStudio\OfflineSync\Nudge\Nudger;
use VitisStudio\OfflineSync\Nudge\SendNudges;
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

describe('connection mode', function () {
    beforeEach(function () {
        $_ENV['OFFLINE_SYNC_NUDGE'] = 'connection';
        (fn () => $this->refreshApplication())->call(test());
        config(['offline-sync.resolver' => GroupsFromUser::class, 'queue.default' => 'sync', 'cache.default' => 'array']);
    });
    afterEach(function () {
        unset($_ENV['OFFLINE_SYNC_NUDGE']);
    });

    it('queues one SendNudges for a raw INSERT and for a transaction of two writes', function () {
        mySqlMember('first', ['project:12']);
        Queue::fake();

        DB::insert("INSERT INTO piles (id, company_id, project_id) VALUES ('raw', 1, 12)");
        Queue::assertPushed(SendNudges::class, 1);

        // The fake never runs the job, so it would hold the unique lock: start again.
        (fn () => $this->refreshApplication())->call(test());
        config(['cache.default' => 'array']);
        Queue::fake();

        DB::transaction(function () {
            DB::update("UPDATE piles SET notes = 'one' WHERE id = 'raw'");
            DB::update("UPDATE piles SET status = 'two' WHERE id = 'raw'");
        });
        Queue::assertPushed(SendNudges::class, 1);
    });

    it('queues nothing for a rolled-back write or a write to a table that is not synced', function () {
        mySqlMember('first', ['project:12']);
        Queue::fake();

        rescue(fn () => DB::transaction(function () {
            DB::insert("INSERT INTO piles (id, company_id, project_id) VALUES ('never', 1, 12)");

            throw new RuntimeException('roll back');
        }), report: false);
        DB::table('test_users')->insert(['key' => 'plain', 'groups' => '[]', 'api_token' => 'plain']);
        DB::table('piles')->count();

        Queue::assertNothingPushed();
    });

    it('queues one SendNudges when a user\'s own groups change', function () {
        $user = mySqlMember('first', ['project:9']);
        Queue::fake();

        $user->update(['groups' => ['project:9', 'project:12']]);
        app(UserGroups::class)->refresh($user);

        Queue::assertPushed(SendNudges::class, 1);
    });

    it('broadcasts SyncChanged from the job to the users that hold the changed group only', function () {
        $user = mySqlMember('first', ['project:12']);
        mySqlMember('other', ['project:9']);
        Event::fake([SyncChanged::class]);

        // The sync queue runs the job at once.
        DB::insert("INSERT INTO piles (id, company_id, project_id) VALUES ('raw', 1, 12)");

        Event::assertDispatchedTimes(SyncChanged::class, 1);
        Event::assertDispatched(SyncChanged::class, fn (SyncChanged $event) => $event->userIds === [(string) $user->id]
            && $event->cursor === (int) DB::table('sync_changes')->max('version') && $event->groups === ['project:12']);
    });
});

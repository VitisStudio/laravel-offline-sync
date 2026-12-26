<?php

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Events\SyncChanged;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Groups\UserGroups;
use VitisStudio\OfflineSync\Nudge\NudgePass;
use VitisStudio\OfflineSync\Nudge\Nudger;
use VitisStudio\OfflineSync\Nudge\PostgresChangeFeed;
use VitisStudio\OfflineSync\Nudge\SendNudges;
use VitisStudio\OfflineSync\Tests\Fixtures\RecordingBroadcaster;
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

/** @param  list<string>  $groups */
function member(string $key, array $groups): User
{
    $user = User::create(['key' => $key, 'groups' => $groups, 'api_token' => $key]);
    app(UserGroups::class)->refresh($user);

    return $user;
}

/** A nudger that has started listening, after the setup's own commits, which it does not nudge for. */
function listening(): Nudger
{
    nudgedThroughNow();
    $nudger = app(Nudger::class);
    $nudger->turn(0);

    return $nudger;
}

function nudgePile(int $project, string $notes = ''): ConformancePile
{
    return tap((new ConformancePile)->forceFill(['company_id' => 1, 'project_id' => $project, 'notes' => $notes]))->save()->refresh();
}

function recordBroadcasts(): RecordingBroadcaster
{
    $recorder = new RecordingBroadcaster;
    Broadcast::extend('recording', fn () => $recorder);
    config(['broadcasting.default' => 'recording', 'broadcasting.connections.recording' => ['driver' => 'recording']]);

    return $recorder;
}

function newestVersion(): int
{
    return (int) DB::table('sync_changes')->max('version');
}

it('fires one SyncChanged for the two users of project:12 after one commit there, and for no one else', function () {
    Event::fake([SyncChanged::class]);
    $first = member('first', ['project:12']);
    $second = member('second', ['project:12']);
    member('other', ['project:9']);
    $nudger = listening();

    nudgePile(12);

    expect($nudger->turn(1000))->toBe(2);
    Event::assertDispatchedTimes(SyncChanged::class, 1);
    Event::assertDispatched(SyncChanged::class, fn (SyncChanged $event) => $event->userIds === [(string) $first->id, (string) $second->id]
        && $event->cursor === newestVersion() && $event->groups === ['project:12']);
});

it('broadcasts that commit to the private channels of those two users only, with no row data', function () {
    $broadcasts = recordBroadcasts();
    $first = member('first', ['project:12']);
    $second = member('second', ['project:12']);
    member('other', ['project:9']);
    $nudger = listening();

    nudgePile(12, 'the row data that must stay off the wire');
    $nudger->turn(1000);

    expect($broadcasts->sent)->toHaveCount(1)
        ->and($broadcasts->sent[0]['channels'])->toBe(["private-offline-sync.user.{$first->id}", "private-offline-sync.user.{$second->id}"])
        ->and($broadcasts->sent[0]['event'])->toBe('SyncChanged')
        ->and($broadcasts->sent[0]['payload'])->toBe(['cursor' => newestVersion(), 'groups' => ['project:12']])
        ->and(json_encode($broadcasts->sent[0]['payload']))->not->toContain('row data');
});

it('lets a user subscribe to their own channel and to no other user\'s', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => [
        'driver' => 'reverb', 'key' => 'key', 'secret' => 'secret', 'app_id' => 'app', 'options' => ['host' => '127.0.0.1', 'port' => 8085, 'scheme' => 'http', 'useTLS' => false],
    ]]);
    Broadcast::routes();
    $first = member('first', ['project:12']);
    $second = member('second', ['project:12']);

    $this->actingAs($first)->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-offline-sync.user.{$second->id}"])->assertForbidden();
    $this->actingAs($first)->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-offline-sync.user.{$first->id}"])
        ->assertOk()->assertJsonStructure(['auth']);
});

it('nudges after a raw DB::statement UPDATE', function () {
    Event::fake([SyncChanged::class]);
    $user = member('first', ['project:12']);
    $pile = nudgePile(12);
    $nudger = listening();

    DB::statement("UPDATE piles SET notes = 'typed by hand' WHERE id = ?", [$pile->id]);

    expect($nudger->turn(1000))->toBe(1);
    Event::assertDispatched(SyncChanged::class, fn (SyncChanged $event) => $event->userIds === [(string) $user->id] && $event->cursor === newestVersion());
});

it('nudges no one for a rolled-back write', function () {
    Event::fake([SyncChanged::class]);
    member('first', ['project:12']);
    $pile = nudgePile(12);
    $nudger = listening();

    rescue(fn () => DB::transaction(function () use ($pile) {
        DB::statement("UPDATE piles SET notes = 'never' WHERE id = ?", [$pile->id]);

        throw new RuntimeException('roll back');
    }), report: false);

    expect($nudger->turn(300))->toBe(0);
    Event::assertNotDispatched(SyncChanged::class);
});

it('nudges a user whose own groups change', function () {
    Event::fake([SyncChanged::class]);
    $user = member('first', ['project:9']);
    $nudger = listening();

    $user->update(['groups' => ['project:12']]);
    app(UserGroups::class)->refresh($user);

    expect($nudger->turn(1000))->toBe(1);
    Event::assertDispatched(SyncChanged::class, fn (SyncChanged $event) => $event->userIds === [(string) $user->id] && $event->groups === ['project:12', 'project:9']);
});

it('catches up on the changes that committed while its connection was down', function () {
    Event::fake([SyncChanged::class]);
    $user = member('first', ['project:12']);
    $pile = nudgePile(12);
    $nudger = listening();

    DB::statement('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE application_name = ?', [PostgresChangeFeed::APPLICATION]);
    DB::statement("UPDATE piles SET notes = 'while it was down' WHERE id = ?", [$pile->id]);
    $missed = newestVersion();

    expect(fn () => $nudger->turn(1000))->toThrow(PDOException::class);
    Event::assertNotDispatched(SyncChanged::class);

    expect($nudger->turn(1000))->toBe(1);
    Event::assertDispatched(SyncChanged::class, fn (SyncChanged $event) => $event->userIds === [(string) $user->id] && $event->cursor === $missed);
});

it('nudges on its first turn for the changes committed while sync:nudge was stopped', function () {
    Event::fake([SyncChanged::class]);
    $user = member('first', ['project:12']);
    $pile = nudgePile(12);
    listening();

    DB::statement("UPDATE piles SET notes = 'while it was stopped' WHERE id = ?", [$pile->id]);
    $missed = newestVersion();

    expect(app(Nudger::class)->turn(1000))->toBe(1)
        ->and(app(Nudger::class)->turn(0))->toBe(0);
    Event::assertDispatchedTimes(SyncChanged::class, 1);
    Event::assertDispatched(SyncChanged::class, fn (SyncChanged $event) => $event->userIds === [(string) $user->id] && $event->cursor === $missed);
});

it('sends each change once when four processes run rounds at the same time, and skips none', function () {
    $groups = array_map(fn (int $n) => "project:{$n}", range(1, 40));
    member('crew', $groups);
    nudgedThroughNow();
    $rounds = [];

    try {
        foreach (range(1, 4) as $n) {
            $input = new InputStream;
            $process = (new Process([PHP_BINARY, dirname(__DIR__).'/Support/nudge-rounds.php']))->setInput($input)->setTimeout(120);
            $process->start();
            $rounds[] = [$process, $input];
            waitUntilReady($process);
        }

        // One change in each group, so a group named twice is a change sent twice.
        foreach (range(1, 40) as $n) {
            nudgePile($n);
        }

        foreach ($rounds as [$process, $input]) {
            $input->close();
            $process->wait();
            expect($process->getOutput())->toContain("stopped\n");
        }
    } finally {
        foreach ($rounds as [$process]) {
            $process->stop(0);
        }
    }

    $sent = [];

    foreach ($rounds as [$process]) {
        preg_match_all('/^nudge (.+)$/m', $process->getOutput(), $lines);
        array_push($sent, ...array_map(fn (string $line) => json_decode($line, true), $lines[1]));
    }

    Event::listen(SyncChanged::class, function (SyncChanged $nudge) use (&$sent) {
        $sent[] = ['users' => $nudge->userIds, 'cursor' => $nudge->cursor, 'groups' => $nudge->groups];
    });
    app(NudgePass::class)->run();

    $named = array_merge(...array_column($sent, 'groups'));
    sort($named);
    $expected = $groups;
    sort($expected);

    expect($named)->toBe($expected)
        ->and(max(array_column($sent, 'cursor')))->toBe(newestVersion());
});

// The nudge probe of plan L7: 20 commits in project:12, which 200 users hold, each timed from
// the commit's return to the broadcast leaving the nudger. Fails above 500 ms at p95.
it('broadcasts a change that 200 users see within 500 ms of its commit at p95', function () {
    $broadcasts = recordBroadcasts();

    foreach (range(1, 200) as $n) {
        member("crew{$n}", ['project:12']);
    }

    $pile = nudgePile(12);
    $nudger = listening();
    $timings = [];

    foreach (range(1, 20) as $run) {
        DB::statement('UPDATE piles SET notes = ? WHERE id = ?', ["run {$run}", $pile->id]);
        $committed = hrtime(true);
        $nudger->turn(1000);
        $timings[] = (end($broadcasts->sent)['at'] - $committed) / 1e6;
    }

    sort($timings);
    $p95 = $timings[(int) ceil(0.95 * count($timings)) - 1];
    fwrite(STDOUT, sprintf("\n  20 commits seen by 200 users, commit to broadcast: p50 %.1f ms, p95 %.1f ms, max %.1f ms\n", $timings[9], $p95, $timings[19]));

    expect($broadcasts->sent)->toHaveCount(20)
        ->and(array_map(fn ($sent) => count($sent['channels']), $broadcasts->sent))->each->toBe(200)
        ->and($p95)->toBeLessThan(500.0);
});

/**
 * Boots the app again with OFFLINE_SYNC_NUDGE set, as a deploy that sets it would. The sync queue
 * runs each job at once, so a job that the setup queues has let go of its unique lock, and the
 * array cache holds no lock from an earlier boot.
 */
function bootInNudgeMode(string $mode): void
{
    $_ENV['OFFLINE_SYNC_NUDGE'] = $mode;
    (fn () => $this->refreshApplication())->call(test());
    config([
        'queue.default' => 'sync',
        'cache.default' => 'array',
        'offline-sync.models' => [ConformancePile::class => ['push' => [AllowPush::class]]],
        'offline-sync.resolver' => GroupsFromUser::class,
    ]);
}

describe('connection mode', function () {
    beforeEach(fn () => bootInNudgeMode('connection'));
    afterEach(function () {
        unset($_ENV['OFFLINE_SYNC_NUDGE']);
    });

    it('queues one SendNudges for a committed Eloquent save, on the configured queue', function () {
        member('first', ['project:12']);
        config(['offline-sync.nudge.queue_connection' => 'redis', 'offline-sync.nudge.queue' => 'nudges']);
        Queue::fake();

        nudgePile(12);

        Queue::assertPushed(SendNudges::class, 1);
        Queue::assertPushedOn('nudges', SendNudges::class);
        Queue::assertPushed(SendNudges::class, fn (SendNudges $job) => $job->connection === 'redis');
    });

    it('queues one SendNudges for a transaction of two raw DB::statement writes', function () {
        $pile = nudgePile(12);
        Queue::fake();

        DB::transaction(function () use ($pile) {
            DB::statement("UPDATE piles SET notes = 'typed by hand' WHERE id = ?", [$pile->id]);
            DB::statement("UPDATE piles SET status = 'done' WHERE id = ?", [$pile->id]);
            Queue::assertNothingPushed();
        });

        Queue::assertPushed(SendNudges::class, 1);
    });

    it('queues one SendNudges for a write that a trigger on a plain table cascades into a synced one', function () {
        $pile = nudgePile(12);
        DB::unprepared(<<<'SQL'
            CREATE TABLE pile_notes (pile_id text NOT NULL, note text NOT NULL);
            CREATE OR REPLACE FUNCTION pile_notes_copy() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE piles SET notes = NEW.note WHERE id = NEW.pile_id;
                RETURN NULL;
            END
            $$;
            CREATE TRIGGER pile_notes_copy AFTER INSERT ON pile_notes FOR EACH ROW EXECUTE FUNCTION pile_notes_copy();
            SQL);
        Queue::fake();

        DB::insert('INSERT INTO pile_notes (pile_id, note) VALUES (?, ?)', [$pile->id, 'cascaded']);

        Queue::assertPushed(SendNudges::class, 1);
        expect(DB::table('sync_changes')->where('record_id', $pile->id)->count())->toBe(2);
    });

    it('queues nothing for a rolled-back write, or for reads and writes of tables that are not synced', function () {
        $pile = nudgePile(12);
        Queue::fake();

        rescue(fn () => DB::transaction(function () use ($pile) {
            DB::statement("UPDATE piles SET notes = 'never' WHERE id = ?", [$pile->id]);

            throw new RuntimeException('roll back');
        }), report: false);
        DB::table('test_users')->insert(['key' => 'plain', 'groups' => '[]', 'api_token' => 'plain']);
        DB::transaction(fn () => DB::table('test_users')->where('key', 'plain')->update(['api_token' => 'other']));
        DB::table('piles')->count();

        Queue::assertNothingPushed();
    });

    it('queues nothing for a commit that another process makes', function () {
        $pile = nudgePile(12);
        bootInNudgeMode('connection');
        DB::connection()->getPdo();
        Queue::fake();

        $writer = new Process([PHP_BINARY, dirname(__DIR__).'/Support/update-pile.php', $pile->id, 'from another process']);
        $writer->setInput("go\n")->mustRun();
        DB::table('test_users')->count();
        DB::transaction(fn () => DB::table('test_users')->count());

        Queue::assertNothingPushed();
    });

    it('queues one SendNudges when a user\'s own groups change', function () {
        $user = member('first', ['project:9']);
        Queue::fake();

        $user->update(['groups' => ['project:12']]);
        app(UserGroups::class)->refresh($user);

        Queue::assertPushed(SendNudges::class, 1);
    });

    it('broadcasts SyncChanged from the job to the users that hold the changed group only', function () {
        $first = member('first', ['project:12']);
        $second = member('second', ['project:12']);
        member('other', ['project:9']);
        $broadcasts = recordBroadcasts();

        // The sync queue runs the job at once.
        nudgePile(12, 'the row data that must stay off the wire');

        expect($broadcasts->sent)->toHaveCount(1)
            ->and($broadcasts->sent[0]['channels'])->toBe(["private-offline-sync.user.{$first->id}", "private-offline-sync.user.{$second->id}"])
            ->and($broadcasts->sent[0]['payload'])->toBe(['cursor' => newestVersion(), 'groups' => ['project:12']]);
    });

    it('listens again after the connection reconnects', function () {
        $pile = nudgePile(12);
        DB::reconnect();
        Queue::fake();

        DB::statement("UPDATE piles SET notes = 'after reconnect' WHERE id = ?", [$pile->id]);

        Queue::assertPushed(SendNudges::class, 1);
    });

    it('refuses to run sync:nudge', function () {
        $this->artisan('sync:nudge')->expectsOutputToContain("offline-sync.nudge.mode is 'connection'")->assertFailed();
    });
});

describe('off mode', function () {
    beforeEach(fn () => bootInNudgeMode('off'));
    afterEach(function () {
        unset($_ENV['OFFLINE_SYNC_NUDGE']);
    });

    it('queues nothing after a sync write and refuses to run sync:nudge', function () {
        member('first', ['project:12']);
        Queue::fake();

        nudgePile(12);

        Queue::assertNothingPushed();
        $this->artisan('sync:nudge')->expectsOutputToContain("offline-sync.nudge.mode is 'off'")->assertFailed();
    });
});

it('refuses to boot with a mode it does not know', function () {
    $_ENV['OFFLINE_SYNC_NUDGE'] = 'sometimes';

    try {
        expect(fn () => (fn () => $this->refreshApplication())->call(test()))->toThrow(LogicException::class, "offline-sync.nudge.mode (OFFLINE_SYNC_NUDGE) is 'sometimes'");
    } finally {
        unset($_ENV['OFFLINE_SYNC_NUDGE']);
        (fn () => $this->refreshApplication())->call(test());
    }
});

<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Groups\UserGroups;
use VitisStudio\OfflineSync\Tests\Fixtures\RunDuringPush;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

onMySql();

beforeEach(function () {
    config([
        'offline-sync.models' => [ConformancePile::class => ['push' => [AllowPush::class]]],
        'offline-sync.resolver' => GroupsFromUser::class,
    ]);
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));
});

afterEach(fn () => RunDuringPush::$callback = null);

/** A user whose groups are already recorded, so a push takes no group version first. */
function mySqlPusher(): User
{
    $user = User::create(['key' => 'alice', 'groups' => ['company:1'], 'api_token' => 'alice']);
    app(UserGroups::class)->refresh($user);

    return $user;
}

/** @param  array<string, array{mixed, int}>  $fields */
function mySqlPush(User $user, string $id, array $fields): TestResponse
{
    return test()->actingAs($user)->postJson('/sync/push?schema=1', ['cursor' => 0, 'device' => 'device-1', 'commands' => [], 'changes' => [
        ['table' => 'piles', 'id' => $id, 'op' => 'update', 'fields' => array_map(fn (array $field) => ['value' => $field[0], 'base' => $field[1]], $fields)],
    ]]);
}

function mySqlPile(array $values = []): ConformancePile
{
    return tap((new ConformancePile)->forceFill(['company_id' => 1, 'project_id' => 1, ...$values]))->save()->refresh();
}

/** Starts a writer process that runs one update of a pile once it reads a line, and prints "committed". */
function mySqlWriter(string $id, string $notes): array
{
    $input = new InputStream;
    $writer = new Process([PHP_BINARY, dirname(__DIR__).'/Support/update-pile.php', $id, $notes]);
    $writer->setInput($input)->setTimeout(60)->start();
    $writer->waitUntil(fn () => str_contains($writer->getOutput(), "ready\n"));

    return [$writer, $input];
}

it('refuses a reject field that a committed write changed before any stamp numbered it', function () {
    $user = mySqlPusher();
    $pile = mySqlPile(['hours' => 6]);
    $base = fieldVersions($pile->id)['hours'];

    // A raw write fires no model event, so nothing stamps it before the push.
    DB::update('UPDATE piles SET hours = 9 WHERE id = ?', [$pile->id]);
    $unnumbered = DB::table('sync_changes')->whereNull('version')->count();

    $result = mySqlPush($user, $pile->id, ['hours' => [7, $base]])->assertOk()->json('changes.0.fields.hours');

    expect($unnumbered)->toBe(1)
        ->and($result)->toBe(['outcome' => 'rejected', 'reason' => 'field_conflict', 'server_value' => 9, 'server_version' => $base + 1])
        ->and($pile->fresh()->hours)->toBe(9)
        ->and(fieldVersions($pile->id)['hours'])->toBe($base + 1);
});

it('reports only its own version when another writer commits a change during the push', function () {
    config(['offline-sync.models' => [ConformancePile::class => ['push' => [RunDuringPush::class]]]]);
    $user = mySqlPusher();
    $pile = mySqlPile(['notes' => 'planned']);
    $other = mySqlPile(['notes' => 'other']);
    $base = fieldVersions($pile->id)['notes'];
    [$writer, $input] = mySqlWriter($other->id, 'Writer');

    // The writer's change commits after the push locked its row and before the push stamps, so
    // the push's own stamp numbers it with the push's change.
    RunDuringPush::$callback = function () use ($writer, $input) {
        $input->write("go\n");
        $input->close();
        $writer->waitUntil(fn () => str_contains($writer->getOutput(), "committed\n"));
    };

    $result = mySqlPush($user, $pile->id, ['notes' => ['Pushed', $base]])->assertOk()->json('changes.0.fields.notes');
    $writer->wait();
    $versions = DB::table('sync_changes')->where('op', 'update')->pluck('version', 'record_id')->all();

    expect($writer->isSuccessful())->toBeTrue($writer->getErrorOutput())
        ->and($result)->toBe(['outcome' => 'applied', 'version' => $versions[$pile->id]])
        ->and($versions[$other->id])->toBe($versions[$pile->id] - 1)
        ->and(DB::table('sync_changes')->where('record_id', $other->id)->whereNotNull('push_id')->count())->toBe(0)
        ->and(fieldVersions($pile->id)['notes'])->toBe($versions[$pile->id]);
});

it('reports its own version when a writer waiting on the same row commits right after it', function () {
    config(['offline-sync.models' => [ConformancePile::class => ['push' => [RunDuringPush::class]]]]);
    config(['database.connections.observer' => config('database.connections.mysql')]);
    $user = mySqlPusher();
    $pile = mySqlPile(['notes' => 'planned']);
    $base = fieldVersions($pile->id)['notes'];
    [$writer, $input] = mySqlWriter($pile->id, 'Writer');

    RunDuringPush::$callback = function () use ($input, $writer) {
        $input->write("go\n");
        $input->close();
        $deadline = microtime(true) + 10;

        // The writer's update cannot finish while the push holds the row, so once it runs, it waits.
        while (DB::connection('observer')->table('information_schema.PROCESSLIST')->where('info', 'like', 'update `piles`%')->doesntExist()) {
            // Polling the writer also pumps its input, which delivers the start signal.
            expect($writer->isRunning())->toBeTrue($writer->getErrorOutput())
                ->and(microtime(true))->toBeLessThan($deadline, $writer->getOutput());
            usleep(1000);
        }
    };

    $result = mySqlPush($user, $pile->id, ['notes' => ['Pushed', $base]])->assertOk()->json('changes.0.fields.notes');
    $writer->wait();
    stampNow();
    $log = mySqlLog();

    expect($writer->isSuccessful())->toBeTrue($writer->getErrorOutput())
        ->and($result)->toBe(['outcome' => 'applied', 'version' => $log[1]['version']])
        ->and($log)->toHaveCount(3)
        ->and($log[2]['version'])->toBe($log[1]['version'] + 1)
        ->and(fieldVersions($pile->id)['notes'])->toBe($log[2]['version'])
        ->and(json_decode(DB::table('sync_mutations')->value('result'), true))->toBe($result)
        ->and($pile->fresh()->notes)->toBe('Writer');
});

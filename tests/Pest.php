<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Nudge\NudgeStore;
use VitisStudio\OfflineSync\Tests\ClientTestCase;
use VitisStudio\OfflineSync\Tests\TestCase;
use VitisStudio\OfflineSync\Tests\Workbench\User;

pest()->extend(TestCase::class)->in('Feature', 'MySql');
pest()->extend(ClientTestCase::class)->in('Client');

/** @return list<string> */
function syncTableNames(): array
{
    return ['sync_changes', 'sync_commands', 'sync_devices', 'sync_field_versions', 'sync_mutations', 'sync_nudges', 'sync_prunes', 'sync_record_groups', 'sync_user_groups'];
}

/**
 * The trigger logs a write when its transaction commits, so a test that reads the log commits
 * for real, outside the RefreshDatabase transaction, and leaves the tables empty after it for
 * the files that use RefreshDatabase.
 */
function usesCommittedWrites(): void
{
    beforeEach(fn () => test()->artisan('migrate:fresh'));
    afterEach(fn () => emptyTables());
}

/**
 * Empties the fixture and sync tables. A synced table refuses TRUNCATE, because it skips the
 * log, so the reset runs with triggers off, which needs a superuser, as the test database has.
 * The versions start again from 1, so the nudges' saved position does too.
 */
function emptyTables(): void
{
    DB::unprepared(<<<'SQL'
        SET session_replication_role = replica;
        TRUNCATE piles, installs, pile_photos, pile_checks, crew_jobs, test_users, sync_devices, sync_changes, sync_field_versions, sync_mutations, sync_commands, sync_user_groups, sync_prunes, sync_record_groups RESTART IDENTITY;
        SET session_replication_role = DEFAULT;
        UPDATE sync_nudges SET nudged_through = 0;
        SQL);
}

/** Moves the nudges' saved position to the newest change, so the next round nudges only for later ones. */
function nudgedThroughNow(): void
{
    OfflineSync::driver()->written();
    DB::table('sync_nudges')->update(['nudged_through' => app(NudgeStore::class)->head()]);
}

/** @return list<array{version: int, table: string, id: string, op: string, groups: list<string>}> */
function loggedChanges(): array
{
    return DB::table('sync_changes')->orderBy('version')
        ->selectRaw('version, table_name, record_id, op, array_to_json(groups) AS groups')->get()
        ->map(fn ($row) => ['version' => $row->version, 'table' => $row->table_name, 'id' => $row->record_id, 'op' => $row->op, 'groups' => json_decode($row->groups)])
        ->all();
}

/** @return array<string, int> */
function fieldVersions(string $id): array
{
    return DB::table('sync_field_versions')->where('record_id', $id)->orderBy('field')->pluck('version', 'field')->all();
}

/** @param  list<string>  $groups */
function streamUser(array $groups, string $key = 'alice'): User
{
    return User::create(['key' => $key, 'groups' => $groups, 'api_token' => $key]);
}

/**
 * The lines of a stream, checked for the line format: row lines, then exactly one end line.
 *
 * @return array{rows: list<array{table: string, row: array<string, mixed>}>, end: array{cursor: int, groups: list<string>}}
 */
function streamLines(TestResponse $response): array
{
    $response->assertOk()->assertHeader('Content-Type', 'application/x-ndjson');
    $text = $response->streamedContent();
    expect($text)->toEndWith("\n");

    $lines = array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", rtrim($text, "\n")));
    $end = array_pop($lines);

    expect(array_keys($end))->toBe(['cursor', 'groups'])
        ->and(array_filter($lines, fn (array $line) => array_keys($line) !== ['table', 'row']))->toBe([]);

    return ['rows' => $lines, 'end' => $end];
}

/** @return list<string> */
function streamedIds(array $stream, string $table = 'piles'): array
{
    return array_values(array_map(fn (array $line) => $line['row']['id'], array_filter($stream['rows'], fn (array $line) => $line['table'] === $table)));
}

/**
 * The MySQL tests run only on a mysql connection, each from a fresh database, because the
 * stamper numbers only committed changes and so the tests commit their writes.
 */
function onMySql(): void
{
    beforeEach(function () {
        if (DB::getDriverName() !== 'mysql') {
            test()->markTestSkipped('Needs DB_CONNECTION=mysql.');
        }

        test()->artisan('migrate:fresh');
    });
}

/** Numbers every committed change, as a pull does first. */
function stampNow(): int
{
    return OfflineSync::driver()->stamper()->stamp();
}

/** @return list<array{version: int|null, table: string, id: string, op: string, groups: list<string>}> */
function mySqlLog(): array
{
    return DB::table('sync_changes')->orderByRaw('version IS NULL, version, id')->get()
        ->map(fn ($row) => ['version' => $row->version, 'table' => $row->table_name, 'id' => $row->record_id, 'op' => $row->op, 'groups' => json_decode($row->groups)])
        ->all();
}

/** Both output streams of a child process, for a failure message that names its cause. */
function processOutput(Process $process): string
{
    return "stdout:\n{$process->getOutput()}\nstderr:\n{$process->getErrorOutput()}";
}

/**
 * Waits until a child process prints "ready" on a line of its own, or exits. A connection error
 * such as "too many clients already" also ends in "ready", so the line must match whole. This
 * polls isRunning() because waitUntil() keeps waiting after the child exits while its stdin is open.
 */
function waitUntilReady(Process $process): void
{
    $ready = fn () => preg_match('/^ready$/m', $process->getOutput()) === 1;

    while (! $ready() && $process->isRunning()) {
        $process->checkTimeout();
        usleep(10_000);
    }

    expect($ready())->toBeTrue(processOutput($process));
}

/** Waits for a writer process to exit and returns the failed saves it reports. */
function failedSaves(Process $process): int
{
    $process->wait();

    expect($process->isSuccessful())->toBeTrue(processOutput($process))
        ->and(preg_match('/^failed (\d+)$/m', $process->getOutput(), $match))->toBe(1, processOutput($process));

    return (int) $match[1];
}

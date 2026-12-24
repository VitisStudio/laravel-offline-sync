<?php

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

// Writers in other processes must see each other's commits, so these tests run outside the
// RefreshDatabase transaction and empty the tables afterwards.
beforeEach(function () {
    $this->artisan('migrate:fresh');
    config([
        'offline-sync.models' => [Pile::class => []],
        'offline-sync.resolver' => GroupsFromUser::class,
        'database.connections.writer' => config('database.connections.pgsql'),
        'database.connections.other' => config('database.connections.pgsql'),
    ]);
});

afterEach(function () {
    foreach (WriterProcesses::$started as $process) {
        $process->stop(0);
    }
    WriterProcesses::$started = [];
    emptyTables();
});

/** Writers that a failed test left running, so their open transactions cannot block the cleanup. */
final class WriterProcesses
{
    /** @var list<Process> */
    public static array $started = [];
}

/** @return array{process: Process, input: InputStream} */
function startWriter(int $company, string $mode): array
{
    $input = new InputStream;
    $process = new Process([PHP_BINARY, dirname(__DIR__).'/Support/write-pile.php', (string) $company, $mode]);
    $process->setInput($input)->setTimeout(60)->start();
    WriterProcesses::$started[] = $process;
    $process->waitUntil(fn () => str_contains($process->getOutput(), "ready\n") || ! $process->isRunning());
    $input->write("go\n");

    return ['process' => $process, 'input' => $input];
}

function waitForOutput(Process $process, string $text): void
{
    $process->waitUntil(fn () => str_contains($process->getOutput(), $text) || ! $process->isRunning());
    expect($process->getOutput())->toContain($text, $process->getErrorOutput());
}

/** @return list<string> */
function pulledIds(User $user, int $cursor, ?int &$next = null): array
{
    $pull = test()->actingAs($user)->getJson("/sync/pull?cursor={$cursor}&schema=1")->assertOk();
    $next = $pull->json('cursor');

    return array_column($pull->json('changes.piles.upserted') ?? [], 'id');
}

it('gives a write its version only at commit, so a pull never passes a write still open', function () {
    $user = User::create(['key' => 'alice', 'groups' => ['company:1', 'company:2'], 'api_token' => 'alice']);
    pulledIds($user, 0, $cursor);

    // Writer one writes first and holds its transaction open while writer two commits.
    $one = startWriter(company: 1, mode: 'hold');
    waitForOutput($one['process'], 'wrote');
    $two = startWriter(company: 2, mode: 'commit');
    $two['input']->close();
    $two['process']->wait();
    waitForOutput($two['process'], 'committed');

    $during = pulledIds($user, $cursor, $afterDuring);

    $one['input']->write("commit\n");
    $one['input']->close();
    $one['process']->wait();
    waitForOutput($one['process'], 'committed');

    $next = pulledIds($user, $afterDuring, $final);

    expect($during)->toBe([Pile::where('company_id', 2)->value('id')])
        ->and($next)->toBe([Pile::where('company_id', 1)->value('id')])
        ->and($afterDuring)->toBeLessThan($final)
        ->and($final)->toBe((int) DB::table('sync_changes')->max('version'));
});

it('would skip the earlier version if a writer took no lock, which is what the test above guards', function () {
    // A committed change outside alice's groups keeps the oldest kept version below the race,
    // so the reset check cannot hide the skip.
    Pile::create(['company_id' => 3, 'project_id' => 1]);
    $user = User::create(['key' => 'alice', 'groups' => ['company:1', 'company:2'], 'api_token' => 'alice']);
    pulledIds($user, 0, $cursor);
    $insert = "INSERT INTO sync_changes (table_name, record_id, op, groups) VALUES ('piles', ?, 'create', ?::text[]) RETURNING version";
    // The test writes these two log rows by hand, as a writer that took no lock would.
    DB::statement('ALTER TABLE piles DISABLE TRIGGER piles_sync');
    $first = Pile::create(['company_id' => 1, 'project_id' => 1]);
    $second = Pile::create(['company_id' => 2, 'project_id' => 1]);
    DB::statement('ALTER TABLE piles ENABLE TRIGGER piles_sync');

    $writer = DB::connection('writer');
    $writer->beginTransaction();
    $early = $writer->selectOne($insert, [$first->id, '{company:1}'])->version;
    $late = DB::connection('other')->selectOne($insert, [$second->id, '{company:2}'])->version;

    $during = pulledIds($user, $cursor, $afterDuring);
    $writer->commit();
    $next = pulledIds($user, $afterDuring);

    expect($early)->toBeLessThan($late)
        ->and($during)->toBe([$second->id])
        ->and($afterDuring)->toBe($late)
        ->and($next)->toBe([]);
});

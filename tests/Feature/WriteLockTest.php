<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Protocol;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;

usesCommittedWrites();

beforeEach(fn () => config(['database.connections.observer' => config('database.connections.pgsql')]));

/**
 * The transaction boundaries and the statements the callback runs, in order, each statement
 * cut to its first three words.
 *
 * @return list<string>
 */
function statementsOf(Closure $callback): array
{
    $log = [];

    Event::listen(TransactionBeginning::class, function ($event) use (&$log) {
        $log[] = $event->connection->transactionLevel() === 1 ? 'BEGIN' : 'SAVEPOINT';
    });
    Event::listen(TransactionCommitted::class, function ($event) use (&$log) {
        $log[] = $event->connection->transactionLevel() === 0 ? 'COMMIT' : 'RELEASE';
    });
    Event::listen(TransactionRolledBack::class, function () use (&$log) {
        $log[] = 'ROLLBACK';
    });
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = Str::words(preg_replace('/\s+/', ' ', trim($query->sql)), 3, '');
    });

    $callback();

    return $log;
}

/** Whether the backend holds the sync lock, as another connection sees it in pg_locks. */
function holdsSyncLock(int $pid): bool
{
    return DB::connection('observer')->table('pg_locks')
        ->where(['locktype' => 'advisory', 'pid' => $pid, 'granted' => true])
        ->whereRaw('(classid::bigint << 32) | objid::bigint = ?', [Protocol::LOCK_KEY])
        ->exists();
}

/**
 * Starts the writer processes, waits until every one has booted and connected, then times
 * them from the start signal until the last one exits, calling $whileRunning in a loop until then.
 *
 * @return array{seconds: float, failed: int}
 */
function runWriters(int $writers, int $saves, ?Closure $whileRunning = null): array
{
    $processes = [];

    foreach (range(1, $writers) as $company) {
        $input = new InputStream;
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/Support/save-piles.php', (string) $saves, (string) $company]);
        $process->setInput($input)->setTimeout(120)->start();
        $processes[] = [$process, $input];
    }

    foreach ($processes as [$process]) {
        $process->waitUntil(fn () => str_contains($process->getOutput(), "ready\n"));
        expect($process->getOutput())->toContain("ready\n", $process->getErrorOutput());
    }

    $started = hrtime(true);

    foreach ($processes as [, $input]) {
        $input->write("go\n");
        $input->close();
    }

    while ($whileRunning && array_filter($processes, fn ($pair) => $pair[0]->isRunning())) {
        $whileRunning();
    }

    $failed = 0;

    foreach ($processes as [$process]) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        $failed += preg_match('/failed (\d+)/', $process->getOutput(), $match) ? (int) $match[1] : $saves;
    }

    return ['seconds' => (hrtime(true) - $started) / 1e9, 'failed' => $failed];
}

it('takes the lock as the first statement of an OfflineSync::transaction', function () {
    $statements = statementsOf(fn () => OfflineSync::transaction(fn () => DB::scalar("SELECT nextval('sync_version_seq')")));

    expect($statements)->toBe(['BEGIN', 'SELECT pg_advisory_xact_lock(?)', "SELECT nextval('sync_version_seq')", 'COMMIT']);
});

it('takes the lock only when the writing transaction commits', function () {
    $pid = DB::scalar('SELECT pg_backend_pid()');
    $logged = fn () => DB::connection('observer')->table('sync_changes')->count();

    [$heldInside, $loggedInside] = DB::transaction(function () use ($pid, $logged) {
        Pile::create(['company_id' => 7, 'project_id' => 12]);
        Pile::where('project_id', 12)->update(['status' => 'driven']);

        return [holdsSyncLock($pid), $logged()];
    });

    expect($heldInside)->toBeFalse()
        ->and($loggedInside)->toBe(0)
        ->and(holdsSyncLock($pid))->toBeFalse()
        ->and($logged())->toBe(2);
});

/**
 * Runs 10 writer processes of 100 saves each while this process takes snapshots of the log.
 * Versions start at 1 and never skip here, so a snapshot whose count is below its highest
 * version saw a later version commit before an earlier one, which a pull cursor would skip.
 *
 * @return array{seconds: float, failed: int, snapshots: int, outOfOrder: int}
 */
function watchTenWriters(): array
{
    $snapshots = $outOfOrder = 0;

    $run = runWriters(writers: 10, saves: 100, whileRunning: function () use (&$snapshots, &$outOfOrder) {
        $snapshot = DB::selectOne('SELECT count(*) AS committed, coalesce(max(version), 0) AS newest FROM sync_changes');
        $snapshots++;
        $outOfOrder += (int) ($snapshot->committed !== $snapshot->newest);
    });

    fwrite(STDOUT, sprintf("\n  10 writers x 100 saves: %.3f s, %d snapshots, %d out of order\n", $run['seconds'], $snapshots, $outOfOrder));

    return [...$run, 'snapshots' => $snapshots, 'outOfOrder' => $outOfOrder];
}

it('logs 1,000 saves from 10 processes with no gaps, no repeats and no version out of commit order', function () {
    $run = watchTenWriters();

    $log = DB::selectOne('SELECT count(*) AS rows, count(DISTINCT version) AS versions, min(version) AS first, max(version) AS last, count(DISTINCT record_id) AS records FROM sync_changes');

    expect($run['failed'])->toBe(0)
        ->and($run['snapshots'])->toBeGreaterThan(10)
        ->and($run['outOfOrder'])->toBe(0)
        ->and((array) $log)->toBe(['rows' => 1000, 'versions' => 1000, 'first' => 1, 'last' => 1000, 'records' => 1000])
        ->and(Pile::count())->toBe(1000);
});

it('sees versions commit out of order once the trigger takes no lock, so the check above can fail', function () {
    $definition = DB::scalar("SELECT pg_get_functiondef('sync_log_change(text, text, text, text[], text[])'::regprocedure)");
    $unlocked = str_replace('PERFORM pg_advisory_xact_lock(8027216031979037473);', '', $definition, $removed);
    DB::unprepared($unlocked);

    $run = watchTenWriters();

    expect($removed)->toBe(1)
        ->and($run['failed'])->toBe(0)
        ->and($run['outOfOrder'])->toBeGreaterThan(0);
});

it('runs 20 parallel writers of raw saves within 5 seconds', function () {
    $run = runWriters(writers: 20, saves: 50);

    fwrite(STDOUT, sprintf("\n  20 writers x 50 saves: %.3f s, %d failed\n", $run['seconds'], $run['failed']));

    expect($run['failed'])->toBe(0)
        ->and(DB::table('sync_changes')->count())->toBe(1000)
        ->and($run['seconds'])->toBeLessThan(5.0);
});

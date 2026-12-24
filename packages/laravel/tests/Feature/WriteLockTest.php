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

// These tests need real commits, which other connections and processes can see, so they run
// outside the RefreshDatabase transaction and leave the tables empty for the files that use it.
beforeEach(function () {
    $this->artisan('migrate:fresh');
    config(['database.connections.observer' => config('database.connections.pgsql')]);
});

afterEach(fn () => DB::statement('TRUNCATE piles, sync_changes, sync_field_versions RESTART IDENTITY'));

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

it('takes the lock as the first statement of a save outside a transaction', function () {
    $statements = statementsOf(fn () => Pile::create(['company_id' => 7, 'project_id' => 12]));

    expect($statements)->toBe(['BEGIN', 'SELECT pg_advisory_xact_lock(?)', 'insert into "piles"', 'WITH change AS', 'COMMIT']);
});

it('takes the lock once, before the first synced write, inside an outer DB::transaction', function () {
    $statements = statementsOf(fn () => DB::transaction(function () {
        Pile::count();
        Pile::create(['company_id' => 7, 'project_id' => 12]);
        Pile::create(['company_id' => 7, 'project_id' => 13]);
    }));

    expect($statements)->toBe([
        'BEGIN',
        'select count(*) as',
        'SELECT pg_advisory_xact_lock(?)',
        'SAVEPOINT', 'insert into "piles"', 'WITH change AS', 'RELEASE',
        'SAVEPOINT', 'insert into "piles"', 'WITH change AS', 'RELEASE',
        'COMMIT',
    ]);
});

it('holds the lock until the outer transaction commits', function () {
    $pid = DB::scalar('SELECT pg_backend_pid()');

    $heldInside = DB::transaction(function () use ($pid) {
        Pile::create(['company_id' => 7, 'project_id' => 12]);

        return holdsSyncLock($pid);
    });

    expect($heldInside)->toBeTrue()
        ->and(holdsSyncLock($pid))->toBeFalse();
});

it('takes the lock before the row locks of an OfflineSync::transaction', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);

    $statements = statementsOf(fn () => OfflineSync::transaction(function () use ($pile) {
        $locked = Pile::lockForUpdate()->find($pile->id);
        $locked->update(['status' => 'driven']);
    }));

    expect($statements)->toBe([
        'BEGIN',
        'SELECT pg_advisory_xact_lock(?)',
        'select * from',
        'SAVEPOINT', 'update "piles" set', 'WITH change AS', 'RELEASE',
        'COMMIT',
    ]);
});

it('takes the lock again after a rollback to a savepoint released it', function () {
    $pid = DB::scalar('SELECT pg_backend_pid()');
    $heldAfterRollback = null;

    $statements = statementsOf(function () use ($pid, &$heldAfterRollback) {
        DB::transaction(function () use ($pid, &$heldAfterRollback) {
            try {
                DB::transaction(function () {
                    Pile::create(['company_id' => 7, 'project_id' => 12]);

                    throw new RuntimeException('undo the inner write');
                });
            } catch (RuntimeException) {
            }

            $heldAfterRollback = holdsSyncLock($pid);

            Pile::create(['company_id' => 7, 'project_id' => 13]);
        });
    });

    expect($heldAfterRollback)->toBeFalse()
        ->and(array_count_values($statements)['SELECT pg_advisory_xact_lock(?)'])->toBe(2)
        ->and(DB::table('sync_changes')->count())->toBe(1)
        ->and(Pile::sole()->project_id)->toBe(13);
});

it('logs 1,000 saves from 10 processes with no gaps and no repeats in version', function () {
    // Versions start at 1 and never skip here, so a snapshot whose count is below its highest
    // version saw a later version commit before an earlier one, which a pull cursor would skip.
    $snapshots = $outOfOrder = 0;

    $run = runWriters(writers: 10, saves: 100, whileRunning: function () use (&$snapshots, &$outOfOrder) {
        $snapshot = DB::selectOne('SELECT count(*) AS committed, coalesce(max(version), 0) AS newest FROM sync_changes');
        $snapshots++;
        $outOfOrder += (int) ($snapshot->committed !== $snapshot->newest);
    });

    fwrite(STDOUT, sprintf("\n  10 writers x 100 saves: %.3f s, %d snapshots, %d out of order\n", $run['seconds'], $snapshots, $outOfOrder));

    $log = DB::selectOne('SELECT count(*) AS rows, count(DISTINCT version) AS versions, min(version) AS first, max(version) AS last, count(DISTINCT record_id) AS records FROM sync_changes');

    expect($run['failed'])->toBe(0)
        ->and($snapshots)->toBeGreaterThan(10)
        ->and($outOfOrder)->toBe(0)
        ->and((array) $log)->toBe(['rows' => 1000, 'versions' => 1000, 'first' => 1, 'last' => 1000, 'records' => 1000])
        ->and(Pile::count())->toBe(1000);
});

it('runs 20 parallel writers of raw saves within 5 seconds', function () {
    $run = runWriters(writers: 20, saves: 50);

    fwrite(STDOUT, sprintf("\n  20 writers x 50 saves: %.3f s, %d failed\n", $run['seconds'], $run['failed']));

    expect($run['failed'])->toBe(0)
        ->and(DB::table('sync_changes')->count())->toBe(1000)
        ->and($run['seconds'])->toBeLessThan(5.0);
});

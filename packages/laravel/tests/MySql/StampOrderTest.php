<?php

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;

onMySql();

/**
 * Runs 10 writer processes of 100 saves each, every save in its own commit followed by its own
 * stamp, while this process takes snapshots of the log. Versions start at 1 and never skip, so
 * a snapshot whose count of numbered changes is below its highest version saw a later version
 * commit before an earlier one, which a pull cursor would skip.
 *
 * @return array{seconds: float, failed: int, snapshots: int, outOfOrder: int}
 */
function watchTenStampingWriters(): array
{
    $processes = [];

    foreach (range(1, 10) as $company) {
        $input = new InputStream;
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/Support/save-piles.php', '100', (string) $company]);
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

    $snapshots = $outOfOrder = 0;

    while (array_filter($processes, fn ($pair) => $pair[0]->isRunning())) {
        $snapshot = DB::selectOne('SELECT count(version) AS numbered, coalesce(max(version), 0) AS newest FROM sync_changes');
        $snapshots++;
        $outOfOrder += (int) ($snapshot->numbered !== $snapshot->newest);
    }

    $failed = 0;

    foreach ($processes as [$process]) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        $failed += preg_match('/failed (\d+)/', $process->getOutput(), $match) ? (int) $match[1] : 100;
    }

    $seconds = (hrtime(true) - $started) / 1e9;
    fwrite(STDOUT, sprintf("\n  10 writers x 100 saves on MySQL: %.3f s, %d snapshots, %d out of order\n", $seconds, $snapshots, $outOfOrder));

    return ['seconds' => $seconds, 'failed' => $failed, 'snapshots' => $snapshots, 'outOfOrder' => $outOfOrder];
}

it('numbers 1,000 saves from 10 processes 1 to 1,000, with no gaps and no version out of commit order', function () {
    $run = watchTenStampingWriters();
    stampNow();

    $log = DB::selectOne('SELECT count(*) AS changes, count(DISTINCT version) AS versions, min(version) AS first, max(version) AS last, count(DISTINCT record_id) AS records FROM sync_changes');

    expect($run['failed'])->toBe(0)
        ->and($run['snapshots'])->toBeGreaterThan(10)
        ->and($run['outOfOrder'])->toBe(0)
        ->and((array) $log)->toBe(['changes' => 1000, 'versions' => 1000, 'first' => 1, 'last' => 1000, 'records' => 1000])
        ->and(DB::table('sync_sequence')->value('version'))->toBe(1000)
        ->and(Pile::count())->toBe(1000);
});

it('sees versions commit out of order once the sequencer takes no lock, so the check above can fail', function () {
    // MyISAM has no transactions and no row locks: each draw is still atomic, but the lock that
    // stamps hold until they commit is gone, exactly what a sequence without the lock would be.
    DB::statement('ALTER TABLE sync_sequence ENGINE = MyISAM');

    // A violation needs two stamps to commit in the window between two snapshots, so a run can
    // miss one by chance. Up to five runs, each from an empty log.
    $runs = [];

    do {
        DB::unprepared('TRUNCATE piles; TRUNCATE sync_changes; TRUNCATE sync_field_versions; UPDATE sync_sequence SET version = 0;');
        $runs[] = watchTenStampingWriters();
    } while (end($runs)['outOfOrder'] === 0 && count($runs) < 5);

    expect(array_sum(array_column($runs, 'failed')))->toBe(0)
        ->and(end($runs)['outOfOrder'])->toBeGreaterThan(0);
});

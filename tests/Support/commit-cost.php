<?php

/*
 * Times the commits of one write to a synced row in a nudge mode, for the README's cost figures:
 * php tests/Support/commit-cost.php <off|connection> <writes> [push]
 * Each write is one autocommit UPDATE of a pile. The nudge job goes to the null queue. Without
 * "push", the first job's unique lock stays held, as while a job waits in a busy queue, so later
 * writes only probe and try the lock. With "push", the lock is released after each write, so each
 * write also queues a job. Prints the median and p95 in microseconds.
 */

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Foundation\Application;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Nudge\SendNudges;
use VitisStudio\OfflineSync\OfflineSyncServiceProvider;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $writes, $push] = $argv + [2 => '200', 3 => ''];
$_ENV['OFFLINE_SYNC_NUDGE'] = $mode;

Application::create(options: ['extra' => ['providers' => [OfflineSyncServiceProvider::class]]]);
config(['queue.default' => 'null', 'cache.default' => 'array']);

DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));
$id = DB::table('piles')->value('id') ?? tap((new ConformancePile)->forceFill(['company_id' => 1, 'project_id' => 1]))->save()->id;
$timings = [];

foreach (range(1, (int) $writes) as $n) {
    $started = hrtime(true);
    DB::update('UPDATE piles SET notes = ? WHERE id = ?', ["write {$n}", $id]);
    $timings[] = (hrtime(true) - $started) / 1e3;

    if ($push === 'push') {
        (new UniqueLock(app(Repository::class)))->release(new SendNudges);
    }
}

sort($timings);
printf("%s%s n=%d median %.0f us p95 %.0f us\n", $mode, $push === 'push' ? ' push' : '', count($timings), $timings[intdiv(count($timings), 2)], $timings[(int) ceil(0.95 * count($timings)) - 1]);

<?php

/*
 * One writer process for the two-writer pull test: boots the package in its own Laravel app,
 * with its own database connection, prints "ready" and waits for a line on stdin. It then saves
 * one pile in company <company> in a transaction and prints "wrote".
 * With "hold", it keeps that transaction open until a second line arrives. It prints "committed"
 * after the commit.
 */

use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Foundation\Application;
use VitisStudio\OfflineSync\OfflineSyncServiceProvider;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $company, $mode] = $argv + [2 => 'commit'];

Application::create(options: ['extra' => ['providers' => [OfflineSyncServiceProvider::class]]]);

DB::connection()->getPdo();

echo "ready\n";
fgets(STDIN);

DB::transaction(function () use ($company, $mode) {
    Pile::create(['company_id' => (int) $company, 'project_id' => 1]);
    echo "wrote\n";

    if ($mode === 'hold') {
        fgets(STDIN);
    }
});

echo "committed\n";

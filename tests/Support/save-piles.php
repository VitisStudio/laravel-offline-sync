<?php

/*
 * One writer process for the concurrency tests: boots the package in its own Laravel app, with
 * its own database connection, prints "ready", waits for a line on stdin, then saves
 * <count> piles in company <company> one by one and prints the number of failed saves.
 */

use Orchestra\Testbench\Foundation\Application;
use VitisStudio\OfflineSync\OfflineSyncServiceProvider;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $count, $company] = $argv;

Application::create(options: ['extra' => ['providers' => [OfflineSyncServiceProvider::class]]]);

Pile::query()->getConnection()->getPdo();

echo "ready\n";
fgets(STDIN);

$failed = 0;

for ($i = 0; $i < (int) $count; $i++) {
    try {
        Pile::create(['company_id' => (int) $company, 'project_id' => $i % 5, 'hours' => $i]);
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, $e->getMessage()."\n");
    }
}

echo "failed {$failed}\n";

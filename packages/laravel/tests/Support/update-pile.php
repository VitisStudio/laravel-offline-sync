<?php

/*
 * One writer process for the push version test: boots the package in its own Laravel app, with
 * its own database connection, prints "ready" and waits for a line on stdin. It then sets the
 * notes of pile <id> in a transaction, which waits while a push holds the row, and prints
 * "committed" after the commit.
 */

use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Foundation\Application;
use VitisStudio\OfflineSync\OfflineSyncServiceProvider;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $id, $notes] = $argv;

Application::create(options: ['extra' => ['providers' => [OfflineSyncServiceProvider::class]]]);

DB::connection()->getPdo();

echo "ready\n";
fgets(STDIN);

DB::transaction(fn () => DB::table('piles')->where('id', $id)->update(['notes' => $notes]));

echo "committed\n";

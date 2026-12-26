<?php

/*
 * One nudging process for the concurrent rounds test: boots the package in its own Laravel app,
 * with its own database connection, prints "ready", then runs nudge rounds back to back until its
 * stdin closes. It prints each SyncChanged it fires as "nudge <json>" and "stopped" at the end.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\Foundation\Application;
use VitisStudio\OfflineSync\Events\SyncChanged;
use VitisStudio\OfflineSync\Nudge\NudgePass;
use VitisStudio\OfflineSync\OfflineSyncServiceProvider;

require dirname(__DIR__, 2).'/vendor/autoload.php';

Application::create(options: ['extra' => ['providers' => [OfflineSyncServiceProvider::class]]]);
config(['broadcasting.default' => 'null']);

Event::listen(SyncChanged::class, function (SyncChanged $nudge) {
    echo 'nudge '.json_encode(['users' => $nudge->userIds, 'cursor' => $nudge->cursor, 'groups' => $nudge->groups])."\n";
});

DB::connection()->getPdo();
stream_set_blocking(STDIN, false);

echo "ready\n";

while (! feof(STDIN)) {
    fgets(STDIN);
    app(NudgePass::class)->run();
}

echo "stopped\n";

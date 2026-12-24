<?php

use Illuminate\Support\Facades\Route;
use VitisStudio\OfflineSync\Bootstrap\BootstrapController;
use VitisStudio\OfflineSync\Load\LoadController;
use VitisStudio\OfflineSync\Pull\PullController;
use VitisStudio\OfflineSync\Push\PushController;

Route::prefix(config('offline-sync.route.prefix'))
    ->middleware(config('offline-sync.route.middleware'))
    ->name('offline-sync.')
    ->group(function () {
        Route::get('pull', PullController::class)->name('pull');
        Route::post('push', PushController::class)->name('push');
        Route::get('bootstrap', BootstrapController::class)->name('bootstrap');
        Route::post('load', LoadController::class)->name('load');
    });

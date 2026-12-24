<?php

namespace VitisStudio\OfflineSync;

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use VitisStudio\OfflineSync\Console\InstallCommand;
use VitisStudio\OfflineSync\Console\MakeSyncFieldsCommand;
use VitisStudio\OfflineSync\Log\VersionLog;

class OfflineSyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/offline-sync.php', 'offline-sync');

        $this->app->singleton(VersionLog::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        Event::listen([TransactionBeginning::class, TransactionRolledBack::class], [VersionLog::class, 'forgetReleasedLock']);

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/offline-sync.php' => config_path('offline-sync.php'),
            ], 'offline-sync-config');

            $this->commands([InstallCommand::class, MakeSyncFieldsCommand::class]);
        }
    }
}

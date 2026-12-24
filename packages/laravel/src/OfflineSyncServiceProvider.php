<?php

namespace VitisStudio\OfflineSync;

use Illuminate\Support\ServiceProvider;
use VitisStudio\OfflineSync\Console\InstallCommand;

class OfflineSyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/offline-sync.php', 'offline-sync');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/offline-sync.php' => config_path('offline-sync.php'),
            ], 'offline-sync-config');

            $this->commands([InstallCommand::class]);
        }
    }
}

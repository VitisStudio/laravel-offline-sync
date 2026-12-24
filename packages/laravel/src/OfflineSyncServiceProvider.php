<?php

namespace VitisStudio\OfflineSync;

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use LogicException;
use VitisStudio\OfflineSync\Console\CheckCommand;
use VitisStudio\OfflineSync\Console\InstallCommand;
use VitisStudio\OfflineSync\Console\MakeSyncFieldsCommand;
use VitisStudio\OfflineSync\Groups\SyncGroupResolver;
use VitisStudio\OfflineSync\Log\VersionLog;

class OfflineSyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/offline-sync.php', 'offline-sync');

        $this->app->singleton(VersionLog::class);

        // Fails closed: with no resolver configured, resolving one throws, so every pull fails.
        $this->app->bind(SyncGroupResolver::class, fn ($app) => $app->make(
            config('offline-sync.resolver') ?? throw new LogicException("Set 'resolver' in config/offline-sync.php to the app's ".SyncGroupResolver::class.'.'),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/sync.php');

        Event::listen([TransactionBeginning::class, TransactionRolledBack::class], [VersionLog::class, 'forgetReleasedLock']);

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/offline-sync.php' => config_path('offline-sync.php'),
            ], 'offline-sync-config');

            $this->commands([CheckCommand::class, InstallCommand::class, MakeSyncFieldsCommand::class]);
        }
    }
}

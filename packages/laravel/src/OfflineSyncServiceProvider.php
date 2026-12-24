<?php

namespace VitisStudio\OfflineSync;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use LogicException;
use VitisStudio\OfflineSync\Console\CheckCommand;
use VitisStudio\OfflineSync\Console\InstallCommand;
use VitisStudio\OfflineSync\Console\MakeSyncFieldsCommand;
use VitisStudio\OfflineSync\Console\NudgeCommand;
use VitisStudio\OfflineSync\Console\PruneCommand;
use VitisStudio\OfflineSync\Console\SchemaCommand;
use VitisStudio\OfflineSync\Groups\SyncGroupResolver;

class OfflineSyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/offline-sync.php', 'offline-sync');

        // Fails closed: with no resolver configured, resolving one throws, so every pull fails.
        $this->app->bind(SyncGroupResolver::class, fn ($app) => $app->make(
            config('offline-sync.resolver') ?? throw new LogicException("Set 'resolver' in config/offline-sync.php to the app's ".SyncGroupResolver::class.'.'),
        ));
    }

    public function boot(): void
    {
        // A client app requires this package only for the model declarations, so it gets nothing that touches its database.
        if (! config('offline-sync.server')) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/sync.php');
        $this->callAfterResolving(BroadcastManager::class, fn () => require __DIR__.'/../routes/channels.php');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/offline-sync.php' => config_path('offline-sync.php'),
            ], 'offline-sync-config');

            $this->commands([CheckCommand::class, InstallCommand::class, MakeSyncFieldsCommand::class, NudgeCommand::class, PruneCommand::class, SchemaCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('sync:prune')->daily());
    }
}

<?php

namespace VitisStudio\OfflineSync;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use LogicException;
use VitisStudio\OfflineSync\Commands\CommandStore;
use VitisStudio\OfflineSync\Console\CheckCommand;
use VitisStudio\OfflineSync\Console\InstallCommand;
use VitisStudio\OfflineSync\Console\MakeSyncFieldsCommand;
use VitisStudio\OfflineSync\Console\NudgeCommand;
use VitisStudio\OfflineSync\Console\PruneCommand;
use VitisStudio\OfflineSync\Console\SchemaCommand;
use VitisStudio\OfflineSync\Console\StampCommand;
use VitisStudio\OfflineSync\Enums\NudgeMode;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Groups\SyncGroupResolver;
use VitisStudio\OfflineSync\Nudge\ConnectionNudges;
use VitisStudio\OfflineSync\Nudge\NudgeStore;
use VitisStudio\OfflineSync\Pull\PullStore;
use VitisStudio\OfflineSync\Push\PushStore;

class OfflineSyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/offline-sync.php', 'offline-sync');

        // Fails closed: with no resolver configured, resolving one throws, so every pull fails.
        $this->app->bind(SyncGroupResolver::class, fn ($app) => $app->make(
            config('offline-sync.resolver') ?? throw new LogicException("Set 'resolver' in config/offline-sync.php to the app's ".SyncGroupResolver::class.'.'),
        ));

        // Each store holds the database-specific statements of one lane, so the connection's driver picks it.
        $this->app->bind(PullStore::class, fn () => OfflineSync::driver()->pullStore());
        $this->app->bind(PushStore::class, fn () => OfflineSync::driver()->pushStore());
        $this->app->bind(NudgeStore::class, fn () => OfflineSync::driver()->nudgeStore());
        $this->app->bind(CommandStore::class, fn () => OfflineSync::driver()->commandStore());
        $this->app->singleton(ConnectionNudges::class);
    }

    public function boot(): void
    {
        // A client app requires this package only for the model declarations, so it gets nothing that touches its database.
        if (! config('offline-sync.server')) {
            return;
        }

        if (NudgeMode::configured() === NudgeMode::Connection) {
            $this->app->make(ConnectionNudges::class)->register($this->app->make('events'));
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/sync.php');
        $this->callAfterResolving(BroadcastManager::class, fn () => require __DIR__.'/../routes/channels.php');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/offline-sync.php' => config_path('offline-sync.php'),
            ], 'offline-sync-config');

            $this->commands([CheckCommand::class, InstallCommand::class, MakeSyncFieldsCommand::class, NudgeCommand::class, PruneCommand::class, SchemaCommand::class, StampCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('sync:prune')->daily();

            // Postgres versions each write as it commits. MySQL numbers writes after their commit,
            // and this catches the ones that no pull, push or nudge has numbered yet.
            if (DB::connection()->getDriverName() === 'mysql') {
                $schedule->command('sync:stamp')->everyMinute();
            }
        });
    }
}

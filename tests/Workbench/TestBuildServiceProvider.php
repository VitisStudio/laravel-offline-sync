<?php

namespace VitisStudio\OfflineSync\Tests\Workbench;

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use VitisStudio\OfflineSync\Tests\Fixtures\CrewJob;
use VitisStudio\OfflineSync\Tests\Fixtures\PileCheck;
use VitisStudio\OfflineSync\Tests\Fixtures\PilePhoto;

/**
 * Turns `vendor/bin/testbench serve` into the test build that conformance/README.md describes:
 * the fixture models, token auth, and the seeding routes. It does nothing unless
 * OFFLINE_SYNC_TEST_BUILD is true outside production, and it ships in no install, because tests/
 * is autoload-dev.
 */
class TestBuildServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! $this->enabled()) {
            return;
        }

        config([
            'offline-sync.models' => [ConformancePile::class => ['push' => [AllowPush::class]], PilePhoto::class => ['push' => [AllowPush::class]], PileCheck::class => ['push' => [AllowPush::class]], CrewJob::class => ['push' => [AllowPush::class]]],
            'offline-sync.resolver' => GroupsFromUser::class,
            'offline-sync.commands' => ['pile.append_note' => AppendNote::class],
            'offline-sync.route.middleware' => ['auth:sync-test'],
            'auth.guards.sync-test' => ['driver' => 'token', 'provider' => 'sync-test-users', 'hash' => false],
            'auth.providers.sync-test-users' => ['driver' => 'eloquent', 'model' => User::class],
        ]);
    }

    public function boot(): void
    {
        if (! $this->enabled()) {
            return;
        }

        $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');

        Broadcast::routes(['middleware' => ['auth:sync-test']]);

        Route::post('_sync-test/reset', [TestBuildController::class, 'reset']);
        Route::post('_sync-test/seed', [TestBuildController::class, 'seed']);
        Route::post('_sync-test/await', [TestBuildController::class, 'await']);
        Route::post('_sync-test/release', [TestBuildController::class, 'release']);
        Route::post('_sync-test/device', [TestBuildController::class, 'device']);
        Route::post('_sync-test/groups', [TestBuildController::class, 'groups']);
        Route::post('_sync-test/age', [TestBuildController::class, 'age']);
        Route::post('_sync-test/prune', [TestBuildController::class, 'prune']);
    }

    /**
     * Testbench turns putenv off while it boots, so env() sees only $_SERVER and $_ENV. Under the
     * built-in server with variables_order=GPCS both lack the process environment, and getenv() does
     * not. There env('APP_ENV') reads the skeleton's .env, so a production APP_ENV shows only in getenv().
     */
    private function enabled(): bool
    {
        if ($this->app->environment('production') || getenv('APP_ENV') === 'production') {
            return false;
        }

        return filter_var(env('OFFLINE_SYNC_TEST_BUILD') ?? getenv('OFFLINE_SYNC_TEST_BUILD'), FILTER_VALIDATE_BOOL);
    }
}

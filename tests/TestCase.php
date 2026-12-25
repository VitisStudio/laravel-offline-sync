<?php

namespace VitisStudio\OfflineSync\Tests;

use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use WithWorkbench;

    /**
     * A test that commits for real skips RefreshDatabase, which is what closes a test's
     * connections, so each such test would leave one open until the server runs out.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->beforeApplicationDestroyed(function () {
            foreach (DB::getConnections() as $connection) {
                $connection->disconnect();
            }
        });
    }

    /** Every migrate in a test, RefreshDatabase's included, also creates the fixture tables. */
    protected function defineEnvironment($app): void
    {
        $app->afterResolving('migrator', fn ($migrator) => $migrator->path(__DIR__.'/database/migrations'));
    }
}

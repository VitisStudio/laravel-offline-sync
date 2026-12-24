<?php

namespace VitisStudio\OfflineSync\Tests;

use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use WithWorkbench;

    /** Every migrate in a test, RefreshDatabase's included, also creates the fixture tables. */
    protected function defineEnvironment($app): void
    {
        $app->afterResolving('migrator', fn ($migrator) => $migrator->path(__DIR__.'/database/migrations'));
    }
}

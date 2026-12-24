<?php

namespace VitisStudio\OfflineSync\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use VitisStudio\OfflineSync\OfflineSyncServiceProvider;

/** An app that requires the package for its declarations only: the switch off, on SQLite. */
abstract class ClientTestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [OfflineSyncServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'offline-sync.server' => false,
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
    }
}

<?php

namespace VitisStudio\OfflineSync;

use Closure;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Drivers\PostgresDriver;
use VitisStudio\OfflineSync\Drivers\SyncDriver;
use VitisStudio\OfflineSync\Drivers\UnsupportedDatabase;

/** Picks the sync driver for a database connection by the connection's driver name. */
final class SyncManager
{
    public function driver(?string $connection = null): SyncDriver
    {
        $db = DB::connection($connection);

        return match ($db->getDriverName()) {
            'pgsql' => new PostgresDriver($db),
            default => throw UnsupportedDatabase::driver($db->getName(), $db->getDriverName()),
        };
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @see SyncDriver::transaction()
     */
    public function transaction(Closure $callback, ?string $connection = null): mixed
    {
        return $this->driver($connection)->transaction($callback);
    }
}

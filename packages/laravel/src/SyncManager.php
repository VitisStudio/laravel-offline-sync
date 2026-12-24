<?php

namespace VitisStudio\OfflineSync;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Drivers\PostgresDriver;
use VitisStudio\OfflineSync\Drivers\SyncDriver;
use VitisStudio\OfflineSync\Drivers\UnsupportedDatabase;
use VitisStudio\OfflineSync\Groups\UserGroups;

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

    /**
     * Records the user's groups as the resolver now returns them, so the user's next pull
     * reports the groups joined and left. Inside a transaction it waits for the commit: the
     * resolver then sees the committed access, and the sync lock is never held while the app's
     * transaction goes on to lock more rows.
     */
    public function groupsChanged(Authenticatable $user): void
    {
        DB::afterCommit(fn () => app(UserGroups::class)->refresh($user));
    }
}

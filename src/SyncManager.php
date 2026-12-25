<?php

namespace VitisStudio\OfflineSync;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Devices\Device;
use VitisStudio\OfflineSync\Devices\Devices;
use VitisStudio\OfflineSync\Drivers\MySqlDriver;
use VitisStudio\OfflineSync\Drivers\PostgresDriver;
use VitisStudio\OfflineSync\Drivers\SyncDriver;
use VitisStudio\OfflineSync\Drivers\UnsupportedDatabase;
use VitisStudio\OfflineSync\Enums\CommandStatus;
use VitisStudio\OfflineSync\Groups\UserGroups;

/** Picks the sync driver for a database connection by the connection's driver name. */
final class SyncManager
{
    public function driver(?string $connection = null): SyncDriver
    {
        $db = DB::connection($connection);

        return match ($db->getDriverName()) {
            'pgsql' => new PostgresDriver($db),
            'mysql' => self::mySql($db),
            'mariadb' => throw UnsupportedDatabase::mariaDb($db->getName()),
            default => throw UnsupportedDatabase::driver($db->getName(), $db->getDriverName()),
        };
    }

    /** MariaDB answers to the mysql driver name too, so the server's own version decides. */
    private static function mySql(MySqlConnection $db): MySqlDriver
    {
        if ($db->isMaria()) {
            throw UnsupportedDatabase::mariaDb($db->getName());
        }

        $version = $db->getServerVersion();

        if (version_compare(preg_replace('/^(\d+\.\d+\.\d+).*$/', '$1', $version), MySqlDriver::MINIMUM_VERSION, '<')) {
            throw UnsupportedDatabase::mySqlVersion($db->getName(), $version);
        }

        return new MySqlDriver($db);
    }

    /** Runs after an Eloquent write to a synced model on the connection, in a server app. */
    public function written(?string $connection = null): void
    {
        if (config('offline-sync.server')) {
            $this->driver($connection)->written();
        }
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

    /**
     * The refused commands, newest refusal first, for an app's inbox of refused work. Each row
     * holds the command's id, user_id, device_id, seq, name, payload as JSON text, reason,
     * message, created_at, when it was pushed, and updated_at, when it was refused.
     */
    public function refusedCommands(): Builder
    {
        return DB::table('sync_commands')
            ->select(['id', 'user_id', 'device_id', 'seq', 'name', 'payload', 'reason', 'message', 'created_at', 'updated_at'])
            ->where('status', CommandStatus::Refused->value)
            ->orderByDesc('updated_at')
            ->orderBy('device_id')
            ->orderBy('seq');
    }

    /** @see Devices::register() */
    public function registerDevice(Authenticatable $user, string $device, int|string|null $token = null): Device
    {
        return app(Devices::class)->register($user, $device, $token);
    }
}

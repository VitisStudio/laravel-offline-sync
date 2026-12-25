<?php

namespace VitisStudio\OfflineSync\Facades;

use Illuminate\Support\Facades\Facade;
use VitisStudio\OfflineSync\SyncManager;

/**
 * @method static \VitisStudio\OfflineSync\Drivers\SyncDriver driver(?string $connection = null)
 * @method static mixed transaction(\Closure $callback, ?string $connection = null)
 * @method static void groupsChanged(\Illuminate\Contracts\Auth\Authenticatable $user)
 * @method static void written(?string $connection = null)
 * @method static \Illuminate\Database\Query\Builder refusedCommands()
 * @method static \VitisStudio\OfflineSync\Devices\Device registerDevice(\Illuminate\Contracts\Auth\Authenticatable $user, string $device, int|string|null $token = null)
 *
 * @see SyncManager
 */
class OfflineSync extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return SyncManager::class;
    }
}

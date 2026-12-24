<?php

namespace VitisStudio\OfflineSync\Facades;

use Illuminate\Support\Facades\Facade;
use VitisStudio\OfflineSync\Log\VersionLog;

/**
 * @method static mixed transaction(\Closure $callback, ?string $connection = null)
 * @method static int bulkUpdate(\Illuminate\Database\Eloquent\Builder $query, array $values)
 * @method static int record(\Illuminate\Database\Eloquent\Model $model, \VitisStudio\OfflineSync\Enums\ChangeOperation $op, array $fields, array $groups)
 *
 * @see VersionLog
 */
class OfflineSync extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return VersionLog::class;
    }
}

<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Closure;
use VitisStudio\OfflineSync\Pipes\Push\PushRecord;

/** Runs a test's callback in the middle of a push, after the core locked the pushed rows. */
class RunDuringPush
{
    public static ?Closure $callback = null;

    public function handle(PushRecord $record, Closure $next): mixed
    {
        if (self::$callback) {
            (self::$callback)();
        }

        return $next($record);
    }
}

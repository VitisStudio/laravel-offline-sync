<?php

namespace VitisStudio\OfflineSync\Tests\Workbench;

use Closure;
use VitisStudio\OfflineSync\Pipes\Push\PushRecord;

/**
 * The test build's push authorization: every write that the user's groups and the pull pipes
 * allow. A model with no push pipe at all would refuse every write.
 */
class AllowPush
{
    public function handle(PushRecord $record, Closure $next): mixed
    {
        return $next($record);
    }
}

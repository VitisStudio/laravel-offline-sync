<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Closure;
use VitisStudio\OfflineSync\Pipes\Push\PushRecord;

/** Refuses any write to an approved pile, and trims pushed notes. */
class RefuseApproved
{
    public function handle(PushRecord $record, Closure $next): mixed
    {
        if ($record->row?->approved) {
            return $record->refuse('This pile is signed off.');
        }

        if (isset($record->values['notes']) && is_string($record->values['notes'])) {
            $record->values['notes'] = trim($record->values['notes']);
        }

        return $next($record);
    }
}

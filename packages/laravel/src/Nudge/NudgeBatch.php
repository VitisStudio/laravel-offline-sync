<?php

namespace VitisStudio\OfflineSync\Nudge;

use VitisStudio\OfflineSync\Events\SyncChanged;

/** The nudges for the changes after a version, and the version they run through. */
final readonly class NudgeBatch
{
    /** @param  list<SyncChanged>  $nudges */
    public function __construct(
        public int $head,
        public array $nudges,
    ) {}
}

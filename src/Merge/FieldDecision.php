<?php

namespace VitisStudio\OfflineSync\Merge;

use VitisStudio\OfflineSync\Enums\Outcome;
use VitisStudio\OfflineSync\Enums\RejectionReason;

/** What the merge decided for one pushed field, before the write gives it a version. */
final readonly class FieldDecision
{
    public function __construct(
        public Outcome $outcome,
        public ?RejectionReason $reason = null,
    ) {}

    /** Whether the pushed value is written. An overridden field keeps the server's value. */
    public function writes(): bool
    {
        return $this->outcome === Outcome::Applied || $this->outcome === Outcome::Merged;
    }
}

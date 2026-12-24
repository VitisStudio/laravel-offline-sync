<?php

namespace VitisStudio\OfflineSync\Pipes\Push;

use VitisStudio\OfflineSync\Enums\RejectionReason;

/** A push pipe's refusal of a whole record. Build one with PushRecord::refuse(). */
final readonly class PushRefusal
{
    public function __construct(
        public RejectionReason $reason,
        public string $message,
    ) {}
}

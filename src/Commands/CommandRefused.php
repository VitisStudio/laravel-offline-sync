<?php

namespace VitisStudio\OfflineSync\Commands;

use LogicException;
use RuntimeException;
use VitisStudio\OfflineSync\Enums\RejectionReason;

/** Thrown from a command's authorize or handle step to refuse it. Its writes roll back. */
final class CommandRefused extends RuntimeException
{
    public function __construct(string $message, public readonly RejectionReason $reason = RejectionReason::BusinessRule)
    {
        if ($reason === RejectionReason::FieldConflict) {
            throw new LogicException('A command is refused for business_rule, validation, deleted_on_server or out_of_scope, not field_conflict.');
        }

        parent::__construct($message);
    }
}

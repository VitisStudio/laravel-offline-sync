<?php

namespace VitisStudio\OfflineSync\Merge;

use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Enums\Outcome;
use VitisStudio\OfflineSync\Enums\RejectionReason;

/**
 * The field merge of protocol.md: each pushed field is compared with the version that last
 * wrote it, and the field's policy settles a same-field conflict. No decision uses a clock.
 */
final class FieldMerge
{
    public static function update(FieldPolicy $policy, int $base, int $current): FieldDecision
    {
        return match (true) {
            // The client sent a version that the server never gave out.
            $base > $current => new FieldDecision(Outcome::Rejected, RejectionReason::Validation),
            $policy === FieldPolicy::Counter, $policy === FieldPolicy::ServerOwned => new FieldDecision(Outcome::Overridden),
            $base === $current => new FieldDecision(Outcome::Applied),
            $policy === FieldPolicy::LastWriterWins => new FieldDecision(Outcome::Merged),
            $policy === FieldPolicy::Reject => new FieldDecision(Outcome::Rejected, RejectionReason::FieldConflict),
        };
    }

    public static function create(FieldPolicy $policy): FieldDecision
    {
        return match ($policy) {
            FieldPolicy::Counter, FieldPolicy::ServerOwned => new FieldDecision(Outcome::Overridden),
            FieldPolicy::LastWriterWins, FieldPolicy::Reject => new FieldDecision(Outcome::Applied),
        };
    }
}

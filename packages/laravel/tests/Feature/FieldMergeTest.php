<?php

use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Enums\Outcome;
use VitisStudio\OfflineSync\Enums\RejectionReason;
use VitisStudio\OfflineSync\Merge\FieldMerge;

it('decides each update by policy and by the base against the current version', function (FieldPolicy $policy, int $base, Outcome $outcome, ?RejectionReason $reason) {
    $decision = FieldMerge::update($policy, $base, current: 5);

    expect([$decision->outcome, $decision->reason])->toBe([$outcome, $reason]);
})->with([
    'last_writer_wins, no conflict' => [FieldPolicy::LastWriterWins, 5, Outcome::Applied, null],
    'last_writer_wins, conflict' => [FieldPolicy::LastWriterWins, 3, Outcome::Merged, null],
    'reject, no conflict' => [FieldPolicy::Reject, 5, Outcome::Applied, null],
    'reject, conflict' => [FieldPolicy::Reject, 3, Outcome::Rejected, RejectionReason::FieldConflict],
    'counter, no conflict' => [FieldPolicy::Counter, 5, Outcome::Overridden, null],
    'counter, conflict' => [FieldPolicy::Counter, 3, Outcome::Overridden, null],
    'server_owned, no conflict' => [FieldPolicy::ServerOwned, 5, Outcome::Overridden, null],
    'server_owned, conflict' => [FieldPolicy::ServerOwned, 3, Outcome::Overridden, null],
    'a base the server never gave out' => [FieldPolicy::LastWriterWins, 6, Outcome::Rejected, RejectionReason::Validation],
    'a base the server never gave out, server_owned' => [FieldPolicy::ServerOwned, 6, Outcome::Rejected, RejectionReason::Validation],
]);

it('applies a create\'s field unless its policy keeps the server value', function (FieldPolicy $policy, Outcome $outcome) {
    expect(FieldMerge::create($policy)->outcome)->toBe($outcome);
})->with([
    [FieldPolicy::LastWriterWins, Outcome::Applied],
    [FieldPolicy::Reject, Outcome::Applied],
    [FieldPolicy::Counter, Outcome::Overridden],
    [FieldPolicy::ServerOwned, Outcome::Overridden],
]);

<?php

namespace VitisStudio\OfflineSync\Pipes\Push;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use VitisStudio\OfflineSync\Enums\ChangeOperation;
use VitisStudio\OfflineSync\Enums\RejectionReason;

/**
 * What a push pipe receives: one pushed record, after the core loaded it through the user's
 * groups and pull pipes. A pipe passes it on with `return $next($record)`, changes a pushed
 * value in `$record->values` first, or refuses the record with `return $record->refuse('...')`.
 * A changed value is written and reaches the client as `overridden`.
 */
final class PushRecord
{
    /**
     * @param  class-string<Model>  $model
     * @param  Model|null  $row  The stored row, locked for update. Null for a create.
     * @param  array<string, mixed>  $values  The pushed value of each synced field, by field.
     */
    public function __construct(
        public readonly Authenticatable $user,
        public readonly string $model,
        public readonly ChangeOperation $op,
        public readonly string $id,
        public readonly ?Model $row,
        public array $values,
    ) {}

    public function refuse(string $message, RejectionReason $reason = RejectionReason::BusinessRule): PushRefusal
    {
        if ($reason !== RejectionReason::BusinessRule && $reason !== RejectionReason::Validation) {
            throw new LogicException("A push pipe refuses a record for business_rule or validation, not {$reason->value}.");
        }

        return new PushRefusal($reason, $message);
    }
}

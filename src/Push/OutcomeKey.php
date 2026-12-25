<?php

namespace VitisStudio\OfflineSync\Push;

use VitisStudio\OfflineSync\Enums\ChangeOperation;

/** The key that sync_mutations stores an outcome under, with the pushing user, so that the same user's resend finds it. */
final readonly class OutcomeKey
{
    public function __construct(
        public string $table,
        public string $id,
        public ChangeOperation $op,
        public ?string $field,
        public ?int $base,
        public ?string $valueHash,
    ) {}

    /** One string per key, for lookups in PHP. */
    public function id(): string
    {
        return json_encode([$this->table, $this->id, $this->op->value, $this->field, $this->base, $this->valueHash]);
    }
}

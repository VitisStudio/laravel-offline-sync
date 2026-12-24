<?php

namespace VitisStudio\OfflineSync\Push;

use VitisStudio\OfflineSync\Enums\ChangeOperation;

/** One entry of a push's `changes`, parsed. */
final readonly class PushedChange
{
    /**
     * @param  array<string, PushedField>  $fields  Empty for a delete.
     * @param  string|null  $hash  The hash of the whole `fields` object, null for a delete.
     */
    public function __construct(
        public string $table,
        public string $id,
        public ChangeOperation $op,
        public array $fields,
        public ?string $hash,
    ) {}

    /** The key of this change's record result in sync_mutations. */
    public function recordKey(): OutcomeKey
    {
        return new OutcomeKey($this->table, $this->id, $this->op, null, null, $this->hash);
    }

    public function fieldKey(string $field): OutcomeKey
    {
        return new OutcomeKey($this->table, $this->id, $this->op, $field, $this->fields[$field]->base, $this->fields[$field]->hash);
    }
}

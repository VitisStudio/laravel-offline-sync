<?php

namespace VitisStudio\OfflineSync\Push;

use Illuminate\Database\Eloquent\Model;
use VitisStudio\OfflineSync\Enums\Outcome;
use VitisStudio\OfflineSync\Enums\RejectionReason;

/**
 * The result of one change while its push runs. It holds either a record result or field
 * results. A field result that the write gives a version holds 'version' => null until the
 * versions are known, just before the commit.
 */
final class ChangeDraft
{
    /** @var array<string, mixed>|null */
    public ?array $record = null;

    public bool $recordStored = false;

    /** @var array<string, array<string, mixed>> */
    public array $fields = [];

    /** @var array<string, true> */
    public array $storedFields = [];

    /** @var list<string> Overridden fields, which take the record's new version. */
    public array $stamp = [];

    /** The row as written, for the versions and the server values of overridden fields. */
    public ?Model $row = null;

    public function __construct(public readonly PushedChange $change) {}

    /** @param  array<string, array{value: mixed, version: int}>|null  $serverFields */
    public function refuse(RejectionReason $reason, ?string $message = null, ?array $serverFields = null): self
    {
        $this->fields = $this->storedFields = $this->stamp = [];
        $this->row = null;
        $this->record = array_filter([
            'outcome' => Outcome::Rejected->value,
            'reason' => $reason->value,
            'message' => $message,
            'server_fields' => $serverFields === [] ? null : $serverFields,
        ], fn ($value) => $value !== null);

        return $this;
    }

    public function applied(): self
    {
        $this->record = ['outcome' => Outcome::Applied->value];

        return $this;
    }

    /** @return array<string, mixed> The change's entry in the push response. */
    public function response(): array
    {
        $entry = ['table' => $this->change->table, 'id' => $this->change->id];

        if ($this->record !== null) {
            return [...$entry, ...$this->record];
        }

        return [...$entry, 'fields' => array_replace(array_intersect_key(array_fill_keys(array_keys($this->change->fields), null), $this->fields), $this->fields)];
    }

    /**
     * The outcomes this push decided, each under its key, for sync_mutations.
     *
     * @return list<array{OutcomeKey, array<string, mixed>}>
     */
    public function newOutcomes(): array
    {
        if ($this->record !== null) {
            return $this->recordStored ? [] : [[$this->change->recordKey(), $this->record]];
        }

        $outcomes = [];

        foreach ($this->fields as $field => $result) {
            if (! isset($this->storedFields[$field])) {
                $outcomes[] = [$this->change->fieldKey($field), $result];
            }
        }

        return $outcomes;
    }
}

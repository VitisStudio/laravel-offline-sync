<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use VitisStudio\OfflineSync\Enums\FieldPolicy;

/** The piles table with deleted_at among its synced fields, so a trashed pile stays a row on devices. */
class KeptPile extends Pile
{
    /******************************************/
    /* Configuration */
    /******************************************/

    protected $table = 'piles';

    /** @var array<string, FieldPolicy> */
    protected array $sync = [
        'project_id' => FieldPolicy::LastWriterWins,
        'status' => FieldPolicy::LastWriterWins,
        'notes' => FieldPolicy::LastWriterWins,
        'hours' => FieldPolicy::Reject,
        'deleted_at' => FieldPolicy::LastWriterWins,
    ];
}

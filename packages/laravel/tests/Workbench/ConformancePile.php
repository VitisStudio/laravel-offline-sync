<?php

namespace VitisStudio\OfflineSync\Tests\Workbench;

use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;

/** The `piles` fixture table of conformance/README.md, with the `approved` field the suite expects. */
class ConformancePile extends Pile
{
    /******************************************/
    /* Configuration */
    /******************************************/

    protected $table = 'piles';

    /** MySQL stores a boolean as tinyint, so the cast keeps it a JSON boolean on the wire. */
    protected $casts = ['approved' => 'boolean'];

    /** @var array<string, FieldPolicy> */
    protected array $sync = [
        'company_id' => FieldPolicy::LastWriterWins,
        'project_id' => FieldPolicy::LastWriterWins,
        'status' => FieldPolicy::LastWriterWins,
        'notes' => FieldPolicy::LastWriterWins,
        'hours' => FieldPolicy::Reject,
        'approved' => FieldPolicy::ServerOwned,
    ];
}

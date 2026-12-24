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

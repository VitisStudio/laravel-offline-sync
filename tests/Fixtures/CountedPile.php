<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use VitisStudio\OfflineSync\Enums\FieldPolicy;

/** The piles table with `hours` as a tally, which only commands change. */
class CountedPile extends Pile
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
        'hours' => FieldPolicy::Counter,
    ];
}

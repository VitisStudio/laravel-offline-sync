<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use VitisStudio\OfflineSync\Attributes\CommandOnly;

/** The crew_jobs table, declared command-only, so devices create and delete its rows only through commands. */
#[CommandOnly]
class CommandOnlyJob extends CrewJob
{
    /******************************************/
    /* Configuration */
    /******************************************/

    protected $table = 'crew_jobs';
}

<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use VitisStudio\OfflineSync\Attributes\SyncLoad;
use VitisStudio\OfflineSync\Enums\LoadStrategy;

/** The kept piles as a model that a client loads in full the first time a screen needs it. */
#[SyncLoad(LoadStrategy::Lazy)]
class LazyKeptPile extends KeptPile
{
    /******************************************/
    /* Configuration */
    /******************************************/

    protected $table = 'piles';
}

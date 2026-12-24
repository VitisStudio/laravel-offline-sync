<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use VitisStudio\OfflineSync\Groups\SyncGroupResolver;

/** A broken resolver that ignores the user, so every user sees every company's rows. */
class EveryCompany implements SyncGroupResolver
{
    public function groupsFor(Authenticatable $user): array
    {
        return ['company:1', 'company:2'];
    }
}

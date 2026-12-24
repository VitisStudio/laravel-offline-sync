<?php

namespace VitisStudio\OfflineSync\Tests\Workbench;

use Illuminate\Contracts\Auth\Authenticatable;
use VitisStudio\OfflineSync\Groups\SyncGroupResolver;

class GroupsFromUser implements SyncGroupResolver
{
    public function groupsFor(Authenticatable $user): array
    {
        return $user->fresh()->groups;
    }
}

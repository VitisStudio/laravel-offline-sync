<?php

namespace VitisStudio\OfflineSync\Groups;

use Illuminate\Contracts\Auth\Authenticatable;

/** The app's answer to which sync groups a user may see. */
interface SyncGroupResolver
{
    /**
     * Group keys such as 'company:7' or 'project:12', each non-empty with no comma and no
     * whitespace. The server adds the reserved group 'public' itself.
     *
     * @return list<string>
     */
    public function groupsFor(Authenticatable $user): array;
}

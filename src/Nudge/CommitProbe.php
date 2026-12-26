<?php

namespace VitisStudio\OfflineSync\Nudge;

/** Tells, on the app's own connection, whether a commit that just ended logged a sync change. */
interface CommitProbe
{
    /**
     * @param  string|null  $statement  The statement that committed on its own, or null when a
     *                                  transaction committed.
     */
    public function heard(?string $statement): bool;
}

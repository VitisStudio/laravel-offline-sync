<?php

namespace VitisStudio\OfflineSync\Nudge;

/** The database statements of the nudges. The sync driver picks the implementation. */
interface NudgeStore
{
    /** The newest version of the log and of every user's groups. */
    public function head(): int;

    /** The nudges for every change and group change after the version, read in one statement. */
    public function since(int $version): NudgeBatch;
}

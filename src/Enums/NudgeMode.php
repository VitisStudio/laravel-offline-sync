<?php

namespace VitisStudio\OfflineSync\Enums;

use LogicException;

/** How the server tells devices to pull after a commit, set by offline-sync.nudge.mode. */
enum NudgeMode: string
{
    /** A long-running sync:nudge process LISTENs on a connection of its own. */
    case Process = 'process';

    /** The process that commits a sync change hears it on its own connection and queues the nudge. */
    case Connection = 'connection';

    case Off = 'off';

    public static function configured(): self
    {
        $mode = config('offline-sync.nudge.mode');

        return self::tryFrom((string) $mode) ?? throw new LogicException(
            "offline-sync.nudge.mode (OFFLINE_SYNC_NUDGE) is '{$mode}'. Set it to process, connection or off.",
        );
    }
}

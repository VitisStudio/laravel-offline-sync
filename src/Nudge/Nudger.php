<?php

namespace VitisStudio\OfflineSync\Nudge;

use Throwable;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/**
 * Turns commits into SyncChanged events for sync:nudge. The feed only wakes it: what to send
 * always comes from the log after the saved position, so a lost session, which loses the notifies
 * sent while it was down, costs only latency. The next turn listens again and then reads from there.
 */
final class Nudger
{
    private ?ChangeFeed $feed = null;

    public function __construct(private readonly NudgePass $pass) {}

    /**
     * Waits up to $milliseconds for a commit and fires the nudges for every change since the
     * saved position. Throws when the database is unreachable; call it again to reconnect.
     *
     * @return int The users nudged.
     */
    public function turn(int $milliseconds): int
    {
        try {
            if ($this->feed === null) {
                // Listen before the round reads, so no commit falls between the two.
                $this->feed = OfflineSync::driver()->changeFeed();
            } elseif (! $this->feed->wait($milliseconds)) {
                return 0;
            }

            return $this->pass->run();
        } catch (Throwable $e) {
            $this->feed = null;

            throw $e;
        }
    }
}

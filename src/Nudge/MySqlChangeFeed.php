<?php

namespace VitisStudio\OfflineSync\Nudge;

use Illuminate\Support\Sleep;
use VitisStudio\OfflineSync\Drivers\MySqlStamper;

/**
 * MySQL has no LISTEN, so the feed polls: each poll stamps, which numbers every write that has
 * committed however it was made, then compares the newest version with the last one it saw.
 */
final class MySqlChangeFeed implements ChangeFeed
{
    /** How often a wait polls. */
    public const int POLL_MILLISECONDS = 100;

    private int $seen;

    public function __construct(
        private readonly MySqlStamper $stamper,
        private readonly MySqlNudgeStore $store,
    ) {
        $this->seen = $this->poll();
    }

    public function wait(int $milliseconds): bool
    {
        $deadline = hrtime(true) + $milliseconds * 1_000_000;

        while (true) {
            $head = $this->poll();

            if ($head > $this->seen) {
                $this->seen = $head;

                return true;
            }

            $left = intdiv($deadline - hrtime(true), 1_000_000);

            if ($left <= 0) {
                return false;
            }

            Sleep::for(min($left, self::POLL_MILLISECONDS))->milliseconds();
        }
    }

    private function poll(): int
    {
        $this->stamper->stamp();

        return $this->store->head();
    }
}

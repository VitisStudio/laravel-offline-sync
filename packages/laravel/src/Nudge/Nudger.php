<?php

namespace VitisStudio\OfflineSync\Nudge;

use Illuminate\Contracts\Events\Dispatcher;
use Throwable;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/**
 * Turns commits into SyncChanged events. The feed only wakes it: what to send always comes from
 * the log after the last version it handled, so a lost session, which loses the notifies sent
 * while it was down, costs only latency. The next turn listens again and then reads from there.
 */
final class Nudger
{
    private ?ChangeFeed $feed = null;

    private ?int $handled = null;

    public function __construct(
        private readonly PostgresNudgeStore $store,
        private readonly Dispatcher $events,
    ) {}

    /**
     * Waits up to $milliseconds for a commit and fires the nudges for every change since the
     * last turn. Throws when the database is unreachable; call it again to reconnect.
     *
     * @return int The users nudged.
     */
    public function turn(int $milliseconds): int
    {
        try {
            if ($this->feed === null) {
                // Listen before reading the head, so no commit falls between the two.
                $this->feed = OfflineSync::driver()->changeFeed();
                $this->handled ??= $this->store->head();
            } elseif (! $this->feed->wait($milliseconds)) {
                return 0;
            }

            $batch = $this->store->since($this->handled);
        } catch (Throwable $e) {
            $this->feed = null;

            throw $e;
        }

        foreach ($batch->nudges as $nudge) {
            $this->events->dispatch($nudge);
        }

        $this->handled = $batch->head;

        return array_sum(array_map(fn ($nudge) => count($nudge->userIds), $batch->nudges));
    }
}

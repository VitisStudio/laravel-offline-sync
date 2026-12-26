<?php

namespace VitisStudio\OfflineSync\Nudge;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use LogicException;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/**
 * One round of nudges: fires SyncChanged for every change after sync_nudges.nudged_through and
 * moves it to the head that the round read. The row lock on sync_nudges makes rounds in different
 * processes take turns, and the next round reads the position this one wrote, so no two rounds
 * send the same change and none skips one. The nudges fire before the commit: a round that fails
 * keeps the old position, so the next round sends them again rather than never.
 */
final readonly class NudgePass
{
    public function __construct(
        private NudgeStore $store,
        private Dispatcher $events,
    ) {}

    /** @return int The users nudged. */
    public function run(): int
    {
        // MySQL numbers committed changes only when something stamps; Postgres numbers them at commit.
        OfflineSync::driver()->written();

        return DB::transaction(function () {
            $through = DB::table('sync_nudges')->where('id', 1)->lockForUpdate()->value('nudged_through')
                ?? throw new LogicException('sync_nudges has no row. Run php artisan migrate.');
            $batch = $this->store->since((int) $through);

            if ($batch->head > $through) {
                DB::table('sync_nudges')->where('id', 1)->update(['nudged_through' => $batch->head]);
            }

            foreach ($batch->nudges as $nudge) {
                $this->events->dispatch($nudge);
            }

            return array_sum(array_map(fn ($nudge) => count($nudge->userIds), $batch->nudges));
        });
    }
}

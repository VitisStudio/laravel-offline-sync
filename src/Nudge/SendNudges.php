<?php

namespace VitisStudio\OfflineSync\Nudge;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * The connection mode's nudge: one round, queued after a commit that logged a change. While one
 * waits in the queue no other is queued. The lock lets go when the job starts, so a commit during
 * its round queues the next one, and after a minute in case a worker lost the job.
 */
final class SendNudges implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $uniqueFor = 60;

    public function __construct()
    {
        $this->onConnection(config('offline-sync.nudge.queue_connection'));
        $this->onQueue(config('offline-sync.nudge.queue'));
    }

    public function handle(NudgePass $pass, ConnectionNudges $nudges): void
    {
        $nudges->paused($pass->run(...));
    }
}

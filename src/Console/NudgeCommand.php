<?php

namespace VitisStudio\OfflineSync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Throwable;
use VitisStudio\OfflineSync\Enums\NudgeMode;
use VitisStudio\OfflineSync\Nudge\Nudger;

class NudgeCommand extends Command
{
    protected $signature = 'sync:nudge';

    protected $description = 'Broadcast SyncChanged to the users whose groups each commit changes, until stopped';

    public function handle(Nudger $nudger): int
    {
        $mode = NudgeMode::configured();

        // The other modes run no process that LISTENs all the time, so one started by mistake stops loudly.
        if ($mode !== NudgeMode::Process) {
            $this->components->error("offline-sync.nudge.mode is '{$mode->value}', so sync:nudge has nothing to do. Set OFFLINE_SYNC_NUDGE=process to run it, or stop this process.");

            return self::FAILURE;
        }

        $running = true;
        $this->trap([SIGINT, SIGTERM], function () use (&$running) {
            $running = false;
        });

        $this->components->info('Nudging devices after each sync commit. Stop with SIGTERM or Ctrl+C.');

        while ($running) {
            try {
                $users = $nudger->turn(1000);

                if ($users > 0 && $this->output->isVerbose()) {
                    $this->line(now()->format('H:i:s.v')." nudged {$users} users");
                }
            } catch (Throwable $e) {
                report($e);
                $this->components->warn('Lost the database: '.$e->getMessage().' Reconnecting in 1 s.');
                Sleep::for(1)->second();
            }
        }

        return self::SUCCESS;
    }
}

<?php

namespace VitisStudio\OfflineSync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Throwable;
use VitisStudio\OfflineSync\Nudge\Nudger;

class NudgeCommand extends Command
{
    protected $signature = 'sync:nudge';

    protected $description = 'Broadcast SyncChanged to the users whose groups each commit changes, until stopped';

    public function handle(Nudger $nudger): int
    {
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

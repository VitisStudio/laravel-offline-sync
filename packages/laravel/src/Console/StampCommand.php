<?php

namespace VitisStudio\OfflineSync\Console;

use Illuminate\Console\Command;
use VitisStudio\OfflineSync\Drivers\MySqlDriver;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/**
 * On MySQL, numbers the committed changes that no stamp has numbered yet, such as raw SQL writes
 * on a server with no sync:nudge running. Pulls and pushes stamp first, so this bounds how long a
 * change can wait for its version, not whether a client sees it.
 */
class StampCommand extends Command
{
    protected $signature = 'sync:stamp';

    protected $description = 'Give committed changes their versions on MySQL; Postgres versions each change as it commits';

    public function handle(): int
    {
        $driver = OfflineSync::driver();

        if (! $driver instanceof MySqlDriver) {
            $this->components->info('This database versions each change as it commits, so there is nothing to stamp.');

            return self::SUCCESS;
        }

        $this->components->info('Stamped '.$driver->stamper()->stamp().' changes.');

        return self::SUCCESS;
    }
}

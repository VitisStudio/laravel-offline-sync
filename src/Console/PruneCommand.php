<?php

namespace VitisStudio\OfflineSync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneCommand extends Command
{
    protected $signature = 'sync:prune';

    protected $description = 'Delete sync_changes rows older than the retention and record the reset watermark';

    public function handle(): int
    {
        $days = config('offline-sync.retention_days');

        if (! is_int($days) || $days < 1) {
            $this->error('Set retention_days in config/offline-sync.php to a whole number of days, 1 or more.');

            return self::FAILURE;
        }

        // The cutoff carries its UTC offset, so the database compares it right whatever its time zone.
        $cutoff = now()->subDays($days)->format('Y-m-d H:i:s.uP');

        // The log must hold every change above the watermark, so the prune deletes up to the
        // newest old version, which takes along any younger row below it, and records that
        // version in the same transaction that deletes, so no pull sees one without the other.
        $through = DB::transaction(function () use ($cutoff) {
            $through = DB::table('sync_changes')->where('created_at', '<', $cutoff)->max('version');

            if ($through === null) {
                return null;
            }

            DB::table('sync_changes')->where('version', '<=', $through)->delete();
            DB::table('sync_user_groups')->where('left_version', '<=', $through)->delete();
            DB::table('sync_prunes')->insertOrIgnore(['pruned_through' => $through]);

            return (int) $through;
        });

        $this->info($through === null
            ? "No sync_changes row is older than {$days} days."
            : "Pruned sync_changes through version {$through}, the rows older than {$days} days.");

        return self::SUCCESS;
    }
}

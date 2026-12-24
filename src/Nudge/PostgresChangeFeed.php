<?php

namespace VitisStudio\OfflineSync\Nudge;

use PDO;
use Pdo\Pgsql;

/** LISTENs on the channel that sync_log_change and sync_user_groups_notify notify at commit. */
final readonly class PostgresChangeFeed implements ChangeFeed
{
    public const string CHANNEL = 'offline_sync';

    /** Names the session in pg_stat_activity. */
    public const string APPLICATION = 'offline-sync-nudge';

    public function __construct(private Pgsql $pdo)
    {
        $this->pdo->exec('LISTEN '.self::CHANNEL);
    }

    public function wait(int $milliseconds): bool
    {
        if ($this->pdo->getNotify(PDO::FETCH_ASSOC, $milliseconds) === false) {
            // A half-open connection never fails a wait, so a quiet turn proves the session is alive.
            $this->pdo->query('SELECT 1');

            return false;
        }

        while ($this->pdo->getNotify(PDO::FETCH_ASSOC, 0) !== false) {
        }

        return true;
    }
}

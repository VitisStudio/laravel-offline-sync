<?php

namespace VitisStudio\OfflineSync\Nudge;

use PDO;
use Pdo\Pgsql;

/**
 * LISTENs on the app's own connection. Postgres hands a session the notifies of its own commit
 * with the commit's reply, so reading them takes no round trip. Notifies from other sessions are
 * dropped: the process that made each of those commits hears its own.
 */
final readonly class PostgresCommitProbe implements CommitProbe
{
    private int $pid;

    public function __construct(private Pgsql $pdo)
    {
        $this->pdo->exec('LISTEN '.PostgresChangeFeed::CHANNEL);
        $this->pid = (int) $this->pdo->query('SELECT pg_backend_pid()')->fetchColumn();
    }

    public function heard(?string $statement): bool
    {
        $heard = false;

        while (($notify = $this->pdo->getNotify(PDO::FETCH_ASSOC, 0)) !== false) {
            $heard = $heard || (int) $notify['pid'] === $this->pid;
        }

        return $heard;
    }
}

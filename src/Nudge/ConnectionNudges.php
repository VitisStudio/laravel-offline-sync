<?php

namespace VitisStudio\OfflineSync\Nudge;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;

/**
 * The connection mode. Each time the app's default connection opens it gets a commit probe, and
 * after each commit on it, a transaction's or a single statement's, a probe that heard a sync
 * change queues SendNudges. It hooks the connection, not model events, so raw SQL and writes
 * that a trigger cascades nudge too.
 */
final class ConnectionNudges
{
    private ?CommitProbe $probe = null;

    private bool $paused = false;

    public function register(Dispatcher $events): void
    {
        // A provider that queried before this one booted has opened the connection already.
        if (($open = DB::getConnections()[DB::getDefaultConnection()] ?? null) !== null) {
            $this->open($open);
        }

        $events->listen(ConnectionEstablished::class, function (ConnectionEstablished $event) {
            if ($event->connectionName === DB::getDefaultConnection()) {
                $this->open($event->connection);
            }
        });

        $events->listen(TransactionCommitted::class, function (TransactionCommitted $event) {
            if ($event->connection->transactionLevel() === 0) {
                $this->check($event->connection, null);
            }
        });

        $events->listen(QueryExecuted::class, function (QueryExecuted $event) {
            if ($event->connection->transactionLevel() === 0) {
                $this->check($event->connection, $event->sql);
            }
        });

        // A queue worker can sit idle for hours. Reading the other sessions' notifies on each loop
        // keeps Postgres from holding them back for this session, which would fill its notify queue.
        $events->listen(Looping::class, function () {
            if ($this->probe instanceof PostgresCommitProbe && DB::connection()->transactionLevel() === 0) {
                $this->check(DB::connection(), null);
            }
        });
    }

    /**
     * Runs a nudge round without checking its own commits: on MySQL its stamp moves the head past
     * the saved position, which would queue a round for the round that is running.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function paused(Closure $callback): mixed
    {
        [$was, $this->paused] = [$this->paused, true];

        try {
            return $callback();
        } finally {
            $this->paused = $was;
        }
    }

    private function open(Connection $connection): void
    {
        $this->probe = match ($connection->getDriverName()) {
            'pgsql' => new PostgresCommitProbe($connection->getPdo()),
            'mysql' => new MySqlCommitProbe($connection),
            default => null,
        };
    }

    private function check(Connection $connection, ?string $statement): void
    {
        if (! $this->paused && $this->probe !== null && $connection->getName() === DB::getDefaultConnection() && $this->probe->heard($statement)) {
            SendNudges::dispatch();
        }
    }
}

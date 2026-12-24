<?php

namespace VitisStudio\OfflineSync\Commands;

use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Enums\CommandStatus;
use VitisStudio\OfflineSync\Enums\RejectionReason;
use VitisStudio\OfflineSync\Pull\PostgresPullStore;

/**
 * Every Postgres-specific statement of the commands lane, in one place, so that another database
 * driver can replace this class without touching the lane itself.
 */
final class PostgresCommandStore implements CommandStore
{
    /** Rows per statement, well under Postgres's limit of 65,535 bound parameters. */
    private const int CHUNK = 1000;

    /**
     * Stores each command as pending. A command id that the table already holds, or a seq that
     * the device already used, writes nothing, so a resend changes nothing.
     *
     * @param  list<PushedCommand>  $commands
     */
    public function insert(string $userId, string $device, array $commands): void
    {
        foreach (array_chunk($commands, self::CHUNK) as $chunk) {
            DB::table('sync_commands')->insertOrIgnore(array_map(fn (PushedCommand $command) => [
                'id' => $command->id,
                'user_id' => $userId,
                'device_id' => $device,
                'seq' => $command->seq,
                'name' => $command->name,
                'payload' => $command->payload,
                'status' => CommandStatus::Pending->value,
            ], $chunk));
        }
    }

    /**
     * The device's pending commands that may run now, locked, in seq order: each one whose lower
     * seqs are all stored and settled. Everything after the first missing seq waits.
     *
     * @return list<object{id: string, user_id: string, seq: int, name: string, payload: string}>
     */
    public function runnable(string $device): array
    {
        $pending = DB::select(
            "SELECT id, user_id, seq, name, payload::text AS payload FROM sync_commands WHERE device_id = ? AND status = 'pending' ORDER BY seq FOR UPDATE",
            [$device],
        );

        if ($pending === []) {
            return [];
        }

        // Seqs start at 1 and are unique per device, so every lower seq is settled exactly when
        // the settled rows below the first pending one number one less than its seq.
        $next = 1 + (int) DB::scalar(
            "SELECT count(*) FROM sync_commands WHERE device_id = ? AND seq < ? AND status <> 'pending'",
            [$device, $pending[0]->seq],
        );
        $runnable = [];

        foreach ($pending as $row) {
            if ((int) $row->seq !== $next++) {
                break;
            }

            $runnable[] = $row;
        }

        return $runnable;
    }

    public function settle(string $id, CommandStatus $status, ?RejectionReason $reason = null, ?string $message = null, ?string $result = null): void
    {
        DB::update(
            'UPDATE sync_commands SET status = ?, reason = ?, message = ?, result = ?::jsonb, updated_at = now() WHERE id = ?',
            [$status->value, $reason?->value, $message, $result, $id],
        );
    }

    /**
     * The stored commands with these ids, by id.
     *
     * @param  list<string>  $ids
     * @return array<string, object{id: string, user_id: string, seq: int, name: string, payload: string, status: string, reason: ?string, message: ?string, result: ?string}>
     */
    public function find(array $ids): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            $rows = DB::select(
                'SELECT id, user_id, seq, name, payload::text AS payload, status, reason, message, result::text AS result FROM sync_commands WHERE id = ANY(?::text[])',
                [PostgresPullStore::textArray($chunk)],
            );

            foreach ($rows as $row) {
                $found[$row->id] = $row;
            }
        }

        return $found;
    }
}

<?php

namespace VitisStudio\OfflineSync\Commands;

use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Enums\CommandStatus;
use VitisStudio\OfflineSync\Enums\RejectionReason;

/** Every MySQL-specific statement of the commands lane. */
final class MySqlCommandStore implements CommandStore
{
    /** Rows per statement. */
    private const int CHUNK = 1000;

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

    public function runnable(string $device): array
    {
        $pending = DB::select(
            "SELECT id, user_id, seq, name, payload FROM sync_commands WHERE device_id = ? AND status = 'pending' ORDER BY seq FOR UPDATE",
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
            'UPDATE sync_commands SET status = ?, reason = ?, message = ?, result = CAST(? AS JSON), updated_at = CURRENT_TIMESTAMP(6) WHERE id = ?',
            [$status->value, $reason?->value, $message, $result, $id],
        );
    }

    public function find(array $ids): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            $rows = DB::table('sync_commands')->whereIn('id', $chunk)->get(['id', 'user_id', 'seq', 'name', 'payload', 'status', 'reason', 'message', 'result']);

            foreach ($rows as $row) {
                $found[$row->id] = $row;
            }
        }

        return $found;
    }
}

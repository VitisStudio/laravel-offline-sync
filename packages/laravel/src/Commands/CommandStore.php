<?php

namespace VitisStudio\OfflineSync\Commands;

use VitisStudio\OfflineSync\Enums\CommandStatus;
use VitisStudio\OfflineSync\Enums\RejectionReason;

/** The database statements of the commands lane. The sync driver picks the implementation. */
interface CommandStore
{
    /**
     * Stores each command as pending. A known id or a used seq writes nothing.
     *
     * @param  list<PushedCommand>  $commands
     */
    public function insert(string $userId, string $device, array $commands): void;

    /**
     * The device's pending commands that may run now, locked, in seq order.
     *
     * @return list<object{id: string, user_id: string, seq: int, name: string, payload: string}>
     */
    public function runnable(string $device): array;

    public function settle(string $id, CommandStatus $status, ?RejectionReason $reason = null, ?string $message = null, ?string $result = null): void;

    /**
     * The stored commands with these ids, by id.
     *
     * @param  list<string>  $ids
     * @return array<string, object{id: string, user_id: string, seq: int, name: string, payload: string, status: string, reason: ?string, message: ?string, result: ?string}>
     */
    public function find(array $ids): array;
}

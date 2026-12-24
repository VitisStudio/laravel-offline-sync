<?php

namespace VitisStudio\OfflineSync\Commands;

/**
 * A business action that a device sends, such as a crew punch, registered by name in
 * config('offline-sync.commands'). The server runs authorize, then handle, once per command id.
 * Either step refuses the command by throwing CommandRefused. Any other exception fails the push,
 * and the device sends the command again on its next push.
 */
interface SyncCommand
{
    /** Whether the user may run this command. False refuses it as business_rule. */
    public function authorize(Command $command): bool;

    /** Runs the command and returns its result, any JSON value, which the device gets back. */
    public function handle(Command $command): mixed;
}

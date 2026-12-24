<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Illuminate\Support\Facades\Validator;
use VitisStudio\OfflineSync\Commands\Command;
use VitisStudio\OfflineSync\Commands\CommandRefused;
use VitisStudio\OfflineSync\Commands\SyncCommand;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;

/**
 * Appends the payload's text to a pile's notes, so the notes show which commands ran and in what
 * order. The text 'forbidden' fails authorize, and 'refused' is refused after its write.
 */
class AppendNote implements SyncCommand
{
    public function authorize(Command $command): bool
    {
        return ($command->payload['text'] ?? null) !== 'forbidden';
    }

    public function handle(Command $command): mixed
    {
        Validator::validate($command->payload, ['pile_id' => 'required|string', 'text' => 'required|string']);

        $pile = ConformancePile::findOrFail($command->payload['pile_id']);
        $pile->forceFill(['notes' => $pile->notes.$command->payload['text']])->save();

        if ($command->payload['text'] === 'refused') {
            throw new CommandRefused('This pile takes no refusals.');
        }

        return ['notes' => $pile->notes, 'seq' => $command->seq];
    }
}

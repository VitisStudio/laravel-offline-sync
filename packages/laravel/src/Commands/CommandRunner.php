<?php

namespace VitisStudio\OfflineSync\Commands;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use VitisStudio\OfflineSync\Enums\CommandStatus;
use VitisStudio\OfflineSync\Enums\RejectionReason;

/**
 * The create-only commands lane of a push. Each command runs once, in its device's seq order,
 * and its status and result go onto its sync_commands row, which syncs back through the log.
 */
final class CommandRunner
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public function __construct(private readonly PostgresCommandStore $store) {}

    /**
     * Stores the push's new commands, then runs every command of the device that is next in seq
     * order, the stored ones from earlier pushes included. It runs inside the push transaction,
     * after the changes and before the push takes the sync lock, because a step may lock rows.
     *
     * @param  list<PushedCommand>  $commands
     * @return list<array<string, mixed>> One result for each command, in request order.
     */
    public function run(Authenticatable $user, string $device, array $commands): array
    {
        if ($commands === []) {
            return [];
        }

        $userId = (string) $user->getAuthIdentifier();
        $this->store->insert($userId, $device, $commands);

        foreach ($this->store->runnable($device) as $row) {
            // Another user's command on a shared device waits for that user's push.
            if ($row->user_id !== $userId) {
                break;
            }

            $this->execute(new Command($user, $device, $row->id, (int) $row->seq, $row->name, json_decode($row->payload, true)));
        }

        $stored = $this->store->find(array_map(fn (PushedCommand $command) => $command->id, $commands));

        return array_map(fn (PushedCommand $command) => self::result($command, $stored[$command->id] ?? null, $userId), $commands);
    }

    private function execute(Command $command): void
    {
        $class = config('offline-sync.commands', [])[$command->name] ?? null;

        if ($class === null) {
            $this->store->settle($command->id, CommandStatus::Refused, RejectionReason::Validation, "No command is named {$command->name}.");

            return;
        }

        try {
            // A savepoint, so a refused command's writes roll back alone.
            $result = DB::transaction(function () use ($class, $command) {
                $handler = app($class);

                if (! $handler instanceof SyncCommand) {
                    throw new LogicException("The command {$command->name} maps to {$class}, which does not implement ".SyncCommand::class.'.');
                }

                if (! $handler->authorize($command)) {
                    throw new CommandRefused("You may not run {$command->name}.");
                }

                return $handler->handle($command);
            });
        } catch (CommandRefused $refused) {
            $this->store->settle($command->id, CommandStatus::Refused, $refused->reason, $refused->getMessage());

            return;
        } catch (ValidationException $invalid) {
            $this->store->settle($command->id, CommandStatus::Refused, RejectionReason::Validation, $invalid->getMessage());

            return;
        }

        $this->store->settle($command->id, CommandStatus::Done, result: json_encode($result, self::JSON));
    }

    /**
     * The wire result of one pushed command, from its stored row, so a resend answers as the
     * first send did.
     *
     * @return array<string, mixed>
     */
    private static function result(PushedCommand $command, ?object $row, string $userId): array
    {
        $refused = ['id' => $command->id, 'status' => CommandStatus::Refused->value];

        if ($row === null) {
            return [...$refused, 'reason' => RejectionReason::Validation->value, 'message' => "This device already sent another command with seq {$command->seq}."];
        }

        if ($row->user_id !== $userId) {
            return [...$refused, 'reason' => RejectionReason::OutOfScope->value];
        }

        return match (CommandStatus::from($row->status)) {
            CommandStatus::Pending => ['id' => $command->id, 'status' => $row->status],
            CommandStatus::Done => ['id' => $command->id, 'status' => $row->status, 'result' => json_decode($row->result)],
            CommandStatus::Refused => [...$refused, 'reason' => $row->reason, ...($row->message === null ? [] : ['message' => $row->message])],
        };
    }
}

<?php

namespace VitisStudio\OfflineSync\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;

/**
 * Tells the listed users that their groups changed up to $cursor, so their devices pull. A nudge
 * round fires it, from sync:nudge or a SendNudges job, it broadcasts to each user's private channel, and the app may listen for it on the
 * server to send push notifications. A failed broadcast is reported and the listeners still run.
 */
final class SyncChanged implements ShouldBroadcastNow, ShouldRescue
{
    /**
     * @param  list<string>  $userIds
     * @param  list<string>  $groups  The changed groups that the users hold, or joined or left.
     */
    public function __construct(
        public readonly array $userIds,
        public readonly int $cursor,
        public readonly array $groups,
    ) {}

    public static function channel(string $userId): string
    {
        return 'offline-sync.user.'.$userId;
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_map(fn (string $userId) => new PrivateChannel(self::channel($userId)), $this->userIds);
    }

    public function broadcastAs(): string
    {
        return 'SyncChanged';
    }

    /**
     * The protocol's payload, protocol/schemas/sync-changed.json, which carries no row data.
     *
     * @return array{cursor: int, groups: list<string>}
     */
    public function broadcastWith(): array
    {
        return ['cursor' => $this->cursor, 'groups' => $this->groups];
    }
}

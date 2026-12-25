<?php

namespace VitisStudio\OfflineSync\Devices;

/** A user's device, the id it pushes as, and the token it is bound to, from its newest sync_devices row. */
final readonly class Device
{
    /**
     * @param  list<int>  $earlier  The numbers the device registered under before, whose blocks its unsent creates may still use.
     */
    public function __construct(
        public int $number,
        public string $userId,
        public string $id,
        public ?string $token,
        public array $earlier = [],
    ) {}

    public function block(): KeyBlock
    {
        return KeyBlock::of($this->number);
    }

    /** @param  list<object>  $rows  The device's sync_devices rows, oldest first. */
    public static function fromRows(array $rows): self
    {
        $newest = array_pop($rows);

        return new self((int) $newest->device_no, $newest->user_id, $newest->device_id, $newest->token_id, array_map(fn (object $row) => (int) $row->device_no, $rows));
    }
}

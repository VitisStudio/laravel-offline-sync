<?php

namespace VitisStudio\OfflineSync\Devices;

/** One row of sync_devices: a user's device, the id it pushes as, and the token it is bound to. */
final readonly class Device
{
    public function __construct(
        public int $number,
        public string $userId,
        public string $id,
        public ?string $token,
    ) {}

    public function block(): KeyBlock
    {
        return KeyBlock::of($this->number);
    }

    public static function fromRow(object $row): self
    {
        return new self((int) $row->device_no, $row->user_id, $row->device_id, $row->token_id);
    }
}

<?php

namespace VitisStudio\OfflineSync\Push;

/** One pushed field: its value, the version its edit began from, and the hash of the value. */
final readonly class PushedField
{
    /** @param  int|null  $base  Null for a create, which has no base versions. */
    public function __construct(
        public mixed $value,
        public ?int $base,
        public string $hash,
    ) {}
}

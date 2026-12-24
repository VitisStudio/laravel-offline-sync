<?php

namespace VitisStudio\OfflineSync\Commands;

/** One entry of a push's `commands`, parsed. */
final readonly class PushedCommand
{
    /** @param  string  $payload  The payload object as JSON. */
    public function __construct(
        public string $id,
        public int $seq,
        public string $name,
        public string $payload,
    ) {}
}

<?php

namespace VitisStudio\OfflineSync\Commands;

use Illuminate\Contracts\Auth\Authenticatable;

/** One command as its steps see it. */
final readonly class Command
{
    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public Authenticatable $user,
        public string $device,
        public string $id,
        public int $seq,
        public string $name,
        public array $payload,
    ) {}
}

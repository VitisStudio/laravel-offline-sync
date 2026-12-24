<?php

namespace VitisStudio\OfflineSync\Drivers;

use RuntimeException;

class UnsupportedDatabase extends RuntimeException
{
    public static function driver(string $connection, string $driver): self
    {
        return new self("Offline sync supports Postgres only, and the [{$connection}] connection uses [{$driver}].");
    }
}

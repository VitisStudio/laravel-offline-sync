<?php

namespace VitisStudio\OfflineSync\Drivers;

use RuntimeException;

class UnsupportedDatabase extends RuntimeException
{
    public static function driver(string $connection, string $driver): self
    {
        return new self('Offline sync supports Postgres and MySQL '.MySqlDriver::MINIMUM_VERSION." or later, and the [{$connection}] connection uses [{$driver}].");
    }

    public static function mariaDb(string $connection): self
    {
        return new self("Offline sync does not support MariaDB, which the [{$connection}] connection uses: it has no multi-valued index for the sync groups. Use MySQL ".MySqlDriver::MINIMUM_VERSION.' or later, or Postgres.');
    }

    public static function mySqlVersion(string $connection, string $version): self
    {
        return new self('Offline sync needs MySQL '.MySqlDriver::MINIMUM_VERSION." or later for multi-valued indexes, and the [{$connection}] connection runs MySQL {$version}.");
    }
}

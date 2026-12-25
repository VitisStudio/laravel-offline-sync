<?php

namespace VitisStudio\OfflineSync\Devices;

use RuntimeException;

/** Every device number whose block ends below 2^53 is taken. */
final class DeviceLimitReached extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No device number is left: device '.(KeyBlock::LAST_DEVICE + 1).' would mint ids past 2^53.');
    }
}

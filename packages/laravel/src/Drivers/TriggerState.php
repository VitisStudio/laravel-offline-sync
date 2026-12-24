<?php

namespace VitisStudio\OfflineSync\Drivers;

enum TriggerState
{
    case Missing;
    case Stale;
    case Current;
}

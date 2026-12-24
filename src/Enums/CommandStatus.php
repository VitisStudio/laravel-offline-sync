<?php

namespace VitisStudio\OfflineSync\Enums;

enum CommandStatus: string
{
    case Pending = 'pending';
    case Done = 'done';
    case Refused = 'refused';
}

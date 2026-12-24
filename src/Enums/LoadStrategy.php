<?php

namespace VitisStudio\OfflineSync\Enums;

enum LoadStrategy: string
{
    case Instant = 'instant';
    case Lazy = 'lazy';
    case Partial = 'partial';
    case OnRequest = 'on_request';
}

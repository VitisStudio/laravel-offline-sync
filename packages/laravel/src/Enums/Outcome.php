<?php

namespace VitisStudio\OfflineSync\Enums;

enum Outcome: string
{
    case Applied = 'applied';
    case Merged = 'merged';
    case Overridden = 'overridden';
    case Rejected = 'rejected';
}

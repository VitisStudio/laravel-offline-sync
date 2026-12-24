<?php

namespace VitisStudio\OfflineSync\Enums;

enum FieldPolicy: string
{
    case LastWriterWins = 'last_writer_wins';
    case Reject = 'reject';
    case Counter = 'counter';
    case ServerOwned = 'server_owned';
}

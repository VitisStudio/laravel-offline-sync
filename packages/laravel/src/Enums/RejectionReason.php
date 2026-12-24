<?php

namespace VitisStudio\OfflineSync\Enums;

enum RejectionReason: string
{
    case BusinessRule = 'business_rule';
    case Validation = 'validation';
    case FieldConflict = 'field_conflict';
    case DeletedOnServer = 'deleted_on_server';
    case OutOfScope = 'out_of_scope';
}

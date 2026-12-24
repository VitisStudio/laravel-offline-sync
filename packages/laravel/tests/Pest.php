<?php

use VitisStudio\OfflineSync\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

/** @return list<string> */
function syncTableNames(): array
{
    return ['sync_changes', 'sync_commands', 'sync_field_versions', 'sync_mutations', 'sync_user_groups'];
}

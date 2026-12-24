<?php

use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Tests\ClientTestCase;
use VitisStudio\OfflineSync\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');
pest()->extend(ClientTestCase::class)->in('Client');

/** @return list<string> */
function syncTableNames(): array
{
    return ['sync_changes', 'sync_commands', 'sync_field_versions', 'sync_mutations', 'sync_prunes', 'sync_user_groups'];
}

/**
 * The trigger logs a write when its transaction commits, so a test that reads the log commits
 * for real, outside the RefreshDatabase transaction, and leaves the tables empty after it for
 * the files that use RefreshDatabase.
 */
function usesCommittedWrites(): void
{
    beforeEach(fn () => test()->artisan('migrate:fresh'));
    afterEach(fn () => emptyTables());
}

/**
 * Empties the fixture and sync tables. A synced table refuses TRUNCATE, because it skips the
 * log, so the reset runs with triggers off, which needs a superuser, as the test database has.
 */
function emptyTables(): void
{
    DB::unprepared(<<<'SQL'
        SET session_replication_role = replica;
        TRUNCATE piles, installs, test_users, sync_changes, sync_field_versions, sync_mutations, sync_commands, sync_user_groups, sync_prunes RESTART IDENTITY;
        SET session_replication_role = DEFAULT;
        SQL);
}

/** @return list<array{version: int, table: string, id: string, op: string, groups: list<string>}> */
function loggedChanges(): array
{
    return DB::table('sync_changes')->orderBy('version')
        ->selectRaw('version, table_name, record_id, op, array_to_json(groups) AS groups')->get()
        ->map(fn ($row) => ['version' => $row->version, 'table' => $row->table_name, 'id' => $row->record_id, 'op' => $row->op, 'groups' => json_decode($row->groups)])
        ->all();
}

/** @return array<string, int> */
function fieldVersions(string $id): array
{
    return DB::table('sync_field_versions')->where('record_id', $id)->orderBy('field')->pluck('version', 'field')->all();
}

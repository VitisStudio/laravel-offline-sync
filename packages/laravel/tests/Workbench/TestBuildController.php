<?php

namespace VitisStudio\OfflineSync\Tests\Workbench;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/** The seeding contract of conformance/README.md. */
class TestBuildController
{
    public function reset(): Response
    {
        // RESTART IDENTITY also restarts sync_version_seq, which sync_changes.version owns. The
        // piles trigger refuses TRUNCATE, which skips the log, so the reset turns triggers off.
        DB::unprepared(<<<'SQL'
            SET session_replication_role = replica;
            TRUNCATE test_users, piles, sync_changes, sync_field_versions, sync_mutations, sync_commands, sync_user_groups RESTART IDENTITY;
            SET session_replication_role = DEFAULT;
            SQL);

        // The fixture migrations install the trigger of the Pile fixture, which syncs fewer fields.
        DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));

        return response()->noContent();
    }

    public function seed(Request $request): JsonResponse
    {
        try {
            $users = OfflineSync::transaction(fn () => $this->write($request->json()->all()));
        } catch (InvalidArgumentException|QueryException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'users' => (object) $users,
            'version' => (int) DB::scalar('SELECT coalesce(max(version), 0) FROM sync_changes'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $seed
     * @return array<string, array{id: string, token: string}>
     */
    private function write(array $seed): array
    {
        $users = [];

        foreach ($seed['users'] ?? throw new InvalidArgumentException('The seed has no users.') as $user) {
            if (User::where('key', $user['key'])->exists()) {
                throw new InvalidArgumentException("The user key {$user['key']} exists.");
            }

            $created = User::create(['key' => $user['key'], 'groups' => $user['groups'], 'api_token' => Str::random(40)]);
            $created->update(['api_token' => "{$created->id}|{$created->api_token}"]);
            $users[$user['key']] = ['id' => (string) $created->id, 'token' => $created->api_token];
        }

        $fields = ['company_id', ...array_keys((new ConformancePile)->syncFields())];

        foreach ($seed['records'] ?? [] as $record) {
            if ($record['table'] !== 'piles') {
                throw new InvalidArgumentException("{$record['table']} is not a fixture table.");
            }

            if ($unknown = array_diff(array_keys($record['fields']), $fields)) {
                throw new InvalidArgumentException('Unknown fields: '.implode(', ', $unknown).'.');
            }

            if (ConformancePile::withTrashed()->whereKey($record['id'])->exists()) {
                throw new InvalidArgumentException("The pile {$record['id']} exists.");
            }

            $pile = (new ConformancePile)->forceFill(['id' => $record['id'], ...$record['fields']]);
            $pile->save();

            if ($record['deleted'] ?? false) {
                $pile->delete();
            }
        }

        return $users;
    }
}

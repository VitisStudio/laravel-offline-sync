<?php

namespace VitisStudio\OfflineSync\Tests\Workbench;

use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use VitisStudio\OfflineSync\Console\PruneCommand;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\CrewJob;
use VitisStudio\OfflineSync\Tests\Fixtures\PileCheck;
use VitisStudio\OfflineSync\Tests\Fixtures\PilePhoto;

/** The seeding contract of conformance/README.md. */
class TestBuildController
{
    /** How long a held seed waits for its release, and an await for its hold, before each gives up. */
    private const int HOLD_SECONDS = 10;

    public function reset(): Response
    {
        // RESTART IDENTITY also restarts sync_version_seq, which sync_changes.version owns. The
        // piles trigger refuses TRUNCATE, which skips the log, so the reset turns triggers off.
        // MySQL has no TRUNCATE trigger, and its versions come from sync_sequence.
        DB::unprepared(DB::getDriverName() === 'mysql'
            ? <<<'SQL'
                TRUNCATE test_users; TRUNCATE piles; TRUNCATE pile_photos; TRUNCATE pile_checks; TRUNCATE crew_jobs; TRUNCATE sync_changes; TRUNCATE sync_field_versions;
                TRUNCATE sync_mutations; TRUNCATE sync_commands; TRUNCATE sync_user_groups; TRUNCATE sync_record_groups; TRUNCATE sync_prunes; TRUNCATE sync_devices;
                UPDATE sync_sequence SET version = 0; UPDATE sync_nudges SET nudged_through = 0;
                SQL
            : <<<'SQL'
                SET session_replication_role = replica;
                TRUNCATE test_users, piles, pile_photos, pile_checks, crew_jobs, sync_changes, sync_field_versions, sync_mutations, sync_commands, sync_user_groups, sync_record_groups, sync_prunes, sync_devices RESTART IDENTITY;
                SET session_replication_role = DEFAULT;
                UPDATE sync_nudges SET nudged_through = 0;
                SQL);

        // The fixture migrations install the trigger of the Pile fixture, which syncs fewer fields.
        DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));
        File::deleteDirectory(self::holds());

        return response()->noContent();
    }

    public function seed(Request $request): JsonResponse
    {
        $seed = $request->json()->all();
        $hold = $seed['hold'] ?? null;

        try {
            // A held seed is a plain app transaction, as a slow app write would be. It takes the
            // sync lock only at commit, through the trigger, so other writers commit meanwhile.
            $users = $hold === null
                ? OfflineSync::transaction(fn () => $this->write($seed))
                : DB::transaction(function () use ($seed, $hold) {
                    $users = $this->write($seed);
                    $this->signal($hold, 'open');
                    $this->wait($hold, 'released');

                    return $users;
                });
        } catch (InvalidArgumentException|QueryException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'users' => (object) $users,
            'version' => (int) DB::scalar('SELECT coalesce(max(version), 0) FROM sync_changes'),
        ]);
    }

    public function await(Request $request): Response|JsonResponse
    {
        try {
            $this->wait($this->holdKey($request), 'open');
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->noContent();
    }

    public function release(Request $request): Response|JsonResponse
    {
        try {
            $this->signal($this->holdKey($request), 'released');
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->noContent();
    }

    public function device(Request $request): JsonResponse
    {
        $user = User::where('key', $request->json('user'))->first();
        $device = $request->json('device');

        if ($user === null || ! is_string($device) || $device === '') {
            return response()->json(['message' => 'The request needs a seeded user key and a device id.'], 422);
        }

        $registered = OfflineSync::registerDevice($user, $device);

        return response()->json(['device_no' => $registered->number, 'first' => $registered->block()->first, 'last' => $registered->block()->last]);
    }

    public function groups(Request $request): Response|JsonResponse
    {
        $user = User::where('key', $request->json('user'))->first();
        $groups = $request->json('groups');

        if ($user === null || ! is_array($groups) || ! array_is_list($groups)) {
            return response()->json(['message' => 'The request needs a seeded user key and a list of groups.'], 422);
        }

        $user->update(['groups' => $groups]);

        return response()->noContent();
    }

    public function age(Request $request): Response|JsonResponse
    {
        $days = $request->json('days');

        if (! is_int($days) || $days < 1 || $days > 3650) {
            return response()->json(['message' => 'The request needs days, a whole number from 1 to 3650.'], 422);
        }

        DB::update(DB::getDriverName() === 'mysql'
            ? 'UPDATE sync_changes SET created_at = created_at - INTERVAL ? DAY'
            : 'UPDATE sync_changes SET created_at = created_at - make_interval(days => ?)', [$days]);

        return response()->noContent();
    }

    public function prune(): Response
    {
        // The package registers its commands only in the console, so the route runs this one itself.
        config(['offline-sync.retention_days' => 30]);
        $command = app(PruneCommand::class);
        $command->setLaravel(app());
        $command->run(new ArrayInput([]), new NullOutput);

        return response()->noContent();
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

        $tables = ['piles' => ConformancePile::class, 'pile_photos' => PilePhoto::class, 'pile_checks' => PileCheck::class, 'crew_jobs' => CrewJob::class];

        foreach ($seed['records'] ?? [] as $record) {
            $class = $tables[$record['table']] ?? throw new InvalidArgumentException("{$record['table']} is not a fixture table.");
            $fields = array_keys((new $class)->syncFields());

            if ($unknown = array_diff(array_keys($record['fields']), $fields)) {
                throw new InvalidArgumentException('Unknown fields: '.implode(', ', $unknown).'.');
            }

            if ($class::query()->withoutGlobalScope(SoftDeletingScope::class)->whereKey($record['id'])->exists()) {
                throw new InvalidArgumentException("The {$record['table']} record {$record['id']} exists.");
            }

            $model = (new $class)->forceFill(['id' => $record['id'], ...$record['fields']]);
            $model->save();

            if ($record['deleted'] ?? false) {
                $model->delete();
            }
        }

        return $users;
    }

    private function holdKey(Request $request): string
    {
        $hold = $request->json('hold');

        if (! is_string($hold) || preg_match('/^[a-z][a-z0-9_]*$/', $hold) !== 1) {
            throw new InvalidArgumentException('The request needs a hold key.');
        }

        return $hold;
    }

    /** Held seeds and their callers meet through files, because each request runs in its own server process. */
    private function signal(string $hold, string $state): void
    {
        File::ensureDirectoryExists(self::holds());
        File::put(self::holds()."/{$hold}.{$state}", '');
    }

    private function wait(string $hold, string $state): void
    {
        $deadline = microtime(true) + self::HOLD_SECONDS;

        while (! File::exists(self::holds()."/{$hold}.{$state}")) {
            if (microtime(true) > $deadline) {
                throw new InvalidArgumentException("The hold {$hold} was not {$state} within ".self::HOLD_SECONDS.' seconds.');
            }

            usleep(10_000);
        }
    }

    private static function holds(): string
    {
        return storage_path('framework/sync-test-holds');
    }
}

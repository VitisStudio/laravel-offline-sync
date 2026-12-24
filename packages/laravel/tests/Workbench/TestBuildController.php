<?php

namespace VitisStudio\OfflineSync\Tests\Workbench;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/** The seeding contract of conformance/README.md. */
class TestBuildController
{
    /** How long a held seed waits for its release, and an await for its hold, before each gives up. */
    private const int HOLD_SECONDS = 10;

    // TEMP trace for the hold flake.
    public static function trace(string $event): void
    {
        $file = getenv('HOLD_TRACE');
        if ($file) {
            file_put_contents($file, sprintf("%.4f pid=%d ppid=%d %s\n", microtime(true), getmypid(), posix_getppid(), $event), FILE_APPEND | LOCK_EX);
        }
    }

    public function reset(): Response
    {
        self::trace('reset start holds='.self::holds());
        // RESTART IDENTITY also restarts sync_version_seq, which sync_changes.version owns. The
        // piles trigger refuses TRUNCATE, which skips the log, so the reset turns triggers off.
        DB::unprepared(<<<'SQL'
            SET session_replication_role = replica;
            TRUNCATE test_users, piles, sync_changes, sync_field_versions, sync_mutations, sync_commands, sync_user_groups RESTART IDENTITY;
            SET session_replication_role = DEFAULT;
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
        self::trace('seed start hold='.($hold ?? '-'));

        try {
            // A held seed is a plain app transaction, as a slow app write would be. It takes the
            // sync lock only at commit, through the trigger, so other writers commit meanwhile.
            $users = $hold === null
                ? OfflineSync::transaction(fn () => $this->write($seed))
                : DB::transaction(function () use ($seed, $hold) {
                    self::trace("seed tx begun {$hold}");
                    $users = $this->write($seed);
                    self::trace("seed written {$hold}");
                    $this->signal($hold, 'open');
                    self::trace("seed signalled {$hold} holds=".self::holds());
                    $this->wait($hold, 'released');

                    return $users;
                });
        } catch (InvalidArgumentException|QueryException $e) {
            self::trace('seed 422 '.$e->getMessage());

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'users' => (object) $users,
            'version' => (int) DB::scalar('SELECT coalesce(max(version), 0) FROM sync_changes'),
        ]);
    }

    public function await(Request $request): Response|JsonResponse
    {
        self::trace('await start '.json_encode($request->json()->all()).' holds='.self::holds());
        try {
            $this->wait($this->holdKey($request), 'open');
            self::trace('await saw open');
        } catch (InvalidArgumentException $e) {
            clearstatcache();
            self::trace('await 422 after clearstatcache exists='.var_export(file_exists(self::holds().'/'.$request->json('hold').'.open'), true).' ls='.json_encode(@scandir(self::holds())));
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->noContent();
    }

    public function release(Request $request): Response|JsonResponse
    {
        self::trace('release start');
        try {
            $this->signal($this->holdKey($request), 'released');
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->noContent();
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

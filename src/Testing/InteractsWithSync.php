<?php

namespace VitisStudio\OfflineSync\Testing;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Throwable;
use VitisStudio\OfflineSync\Groups\SyncGroupResolver;
use VitisStudio\OfflineSync\Groups\UserGroups;
use VitisStudio\OfflineSync\Pull\SyncModels;

/**
 * Sync assertions for an app's own tests, through the app's own sync routes and middleware.
 * Use it in a Laravel TestCase, or in Pest with `uses(InteractsWithSync::class)`.
 */
trait InteractsWithSync
{
    /** GET /sync/pull as $user. */
    public function syncPull(Authenticatable $user, int $cursor = 0): TestResponse
    {
        $this->logPendingWrites();

        return $this->actingAs($user, $this->syncGuard())
            ->getJson($this->syncUrl('pull').'?'.http_build_query(['cursor' => $cursor, 'schema' => config('offline-sync.schema')]));
    }

    /**
     * POST /sync/push as $user, with changes and commands shaped as protocol/schemas/push-request.json.
     *
     * @param  list<array<string, mixed>>  $changes
     * @param  list<array<string, mixed>>  $commands
     */
    public function syncPush(Authenticatable $user, array $changes, array $commands = [], string $device = 'test-device'): TestResponse
    {
        $this->logPendingWrites();

        return $this->actingAs($user, $this->syncGuard())
            ->postJson($this->syncUrl('push').'?schema='.config('offline-sync.schema'), ['cursor' => 0, 'device' => $device, 'changes' => $changes, 'commands' => $commands]);
    }

    /**
     * Fails unless each user pulls only rows in their own groups, each sees at least one row the
     * other cannot, and a push to such a row of the other user's comes back out_of_scope.
     */
    public function assertIsolated(Authenticatable $userA, Authenticatable $userB): void
    {
        $rowsA = $this->pulledRows($userA);
        $rowsB = $this->pulledRows($userB);
        $problems = [
            ...$this->rowsOutsideGroups($userA, $rowsA),
            ...$this->rowsOutsideGroups($userB, $rowsB),
        ];

        foreach ([[$userA, $rowsA, $userB, $rowsB], [$userB, $rowsB, $userA, $rowsA]] as [$owner, $ownRows, $other, $otherRows]) {
            $private = array_diff_key($ownRows, $otherRows);

            if ($private === []) {
                $problems[] = "{$this->describe($owner)} pulls no row that {$this->describe($other)} cannot also pull, so the two are not isolated. Seed a row only {$this->describe($owner)}'s groups hold.";

                continue;
            }

            // One row per table is enough: the scope check runs before any push pipe.
            foreach ($this->firstPerTable($private) as $row) {
                $problems = [...$problems, ...$this->pushOutOfScope($other, $row)];
            }
        }

        Assert::assertSame([], $problems, "The users are not isolated:\n- ".implode("\n- ", $problems));
    }

    /**
     * Fails unless the group resolver resolves, at least one model is synced, and every synced
     * model has its groups, a current sync trigger, and a push pipe to authorize writes. A
     * #[CommandOnly] model may have no push pipe: devices then write it only through commands.
     */
    public function assertFailsClosed(): void
    {
        $problems = [];

        try {
            app(SyncGroupResolver::class);
        } catch (Throwable $e) {
            $problems[] = 'The group resolver does not resolve: '.$e->getMessage();
        }

        $models = SyncModels::configured();

        if ($models === []) {
            $problems[] = "No model is synced. Add one to 'models' in config/offline-sync.php.";
        }

        foreach ($models as $model) {
            $problems = [...$problems, ...$model->problems()];

            if (! $model->commandOnly() && [...config('offline-sync.pipes.push', []), ...$model->pushPipes] === []) {
                $problems[] = "{$model->class} has no push pipe, so every write to it is refused. Add one under 'push' for it, or under 'pipes.push', in config/offline-sync.php, or mark it #[CommandOnly] if devices write it only through commands.";
            }
        }

        Assert::assertSame([], $problems, "The sync config does not fail closed:\n- ".implode("\n- ", $problems));
    }

    /**
     * The Postgres sync triggers log a write when its transaction commits. A test that runs
     * inside a transaction, as RefreshDatabase does, never commits, so this fires them now
     * instead. On MySQL a stamp on the test's own connection already numbers its writes.
     */
    private function logPendingWrites(): void
    {
        if (DB::transactionLevel() > 0 && DB::getDriverName() === 'pgsql') {
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        }
    }

    /**
     * Every row $user pulls from cursor 0, keyed by table and id.
     *
     * @return array<string, array{table: string, row: array<string, mixed>}>
     */
    private function pulledRows(Authenticatable $user): array
    {
        $pull = $this->syncPull($user);
        Assert::assertSame(200, $pull->status(), "The pull as {$this->describe($user)} answered {$pull->status()}: {$pull->getContent()}");
        $rows = [];

        foreach (SyncModels::configured() as $model) {
            $table = $model->table();

            foreach ($pull->json("changes.{$table}.upserted") ?? [] as $row) {
                $rows["{$table}:{$row['id']}"] = ['table' => $table, 'row' => $row];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, array{table: string, row: array<string, mixed>}>  $rows
     * @return list<string>
     */
    private function rowsOutsideGroups(Authenticatable $user, array $rows): array
    {
        $groups = app(UserGroups::class)->refresh($user);
        $problems = [];

        foreach ($rows as $key => $pulled) {
            if (array_intersect($pulled['row']['_groups'] ?? [], $groups) === []) {
                $problems[] = "{$this->describe($user)} pulled {$key}, whose groups ".json_encode($pulled['row']['_groups'] ?? []).' are not among its own '.json_encode($groups).'.';
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, array{table: string, row: array<string, mixed>}>  $rows
     * @return list<array{table: string, row: array<string, mixed>}>
     */
    private function firstPerTable(array $rows): array
    {
        $first = [];

        foreach ($rows as $pulled) {
            $first[$pulled['table']] ??= $pulled;
        }

        return array_values($first);
    }

    /**
     * Pushes the row's current value of one field back as $user, who cannot see the row.
     *
     * @param  array{table: string, row: array<string, mixed>}  $pulled
     * @return list<string>
     */
    private function pushOutOfScope(Authenticatable $user, array $pulled): array
    {
        $row = $pulled['row'];
        $field = array_key_first($row['_field_versions'] ?? []);

        if ($field === null) {
            return ["{$pulled['table']}:{$row['id']} came with no field versions, so no push of it could be tried."];
        }

        $push = $this->syncPush($user, [[
            'table' => $pulled['table'],
            'id' => $row['id'],
            'op' => 'update',
            'fields' => [$field => ['value' => $row[$field] ?? null, 'base' => $row['_field_versions'][$field]]],
        ]]);
        $result = $push->json('changes.0');

        if ($push->status() === 200 && ($result['outcome'] ?? null) === 'rejected' && ($result['reason'] ?? null) === 'out_of_scope') {
            return [];
        }

        return ["{$this->describe($user)} pushed {$pulled['table']}:{$row['id']}, which it cannot pull, and got {$push->status()} ".json_encode($result ?? $push->json()).' instead of rejected out_of_scope.'];
    }

    /** The guard of the first `auth:` middleware on the sync routes, or the default guard. */
    private function syncGuard(): ?string
    {
        foreach (config('offline-sync.route.middleware', []) as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'auth:')) {
                return Str::before(Str::after($middleware, 'auth:'), ',');
            }
        }

        return null;
    }

    private function syncUrl(string $endpoint): string
    {
        return '/'.ltrim(trim(config('offline-sync.route.prefix') ?? '', '/').'/'.$endpoint, '/');
    }

    private function describe(Authenticatable $user): string
    {
        return 'user '.$user->getAuthIdentifier();
    }
}

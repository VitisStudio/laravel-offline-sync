<?php

use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

// The pull probe of plan L3: 1,000,000 sync_changes rows across 500 groups, pulled from a cursor
// 100 changes back. The planner needs fresh statistics, so the rows commit and get ANALYZE.
usesCommittedWrites();

beforeEach(fn () => config(['offline-sync.models' => [Pile::class => []], 'offline-sync.resolver' => GroupsFromUser::class]));

/**
 * The scan nodes and timing of EXPLAIN ANALYZE for the one statement that a pull from $cursor runs.
 *
 * @return list<string>
 */
function explainPull(User $user, int $cursor): array
{
    $statement = null;
    DB::listen(function ($query) use (&$statement) {
        $statement ??= str_contains($query->sql, 'WITH bounds AS') ? $query : null;
    });
    test()->actingAs($user)->getJson("/sync/pull?cursor={$cursor}&schema=1")->assertOk();

    $plan = DB::select('EXPLAIN (ANALYZE, COSTS OFF) '.$statement->sql, $statement->bindings);

    return array_values(array_filter(
        array_map(fn ($row) => trim($row->{'QUERY PLAN'}), $plan),
        fn (string $line) => preg_match('/Scan|Execution Time/', $line) === 1,
    ));
}

/**
 * 100,000 piles in 500 projects; change i rewrites pile i % 100,000, in that pile's project. The
 * seed writes the log itself, so the piles trigger is off while it inserts the piles. Returns an
 * office user in the given projects, whose groups the first pull records.
 *
 * @param  list<int>  $projects
 */
function seedPullProbe(array $projects): User
{
    $seeded = hrtime(true);

    DB::statement('ALTER TABLE piles DISABLE TRIGGER piles_sync');
    DB::statement("INSERT INTO piles (id, company_id, project_id, status, created_at, updated_at)
        SELECT lpad(i::text, 26, '0'), 1, i % 500, 'driven', now(), now() FROM generate_series(0, 99999) AS i");
    DB::statement('ALTER TABLE piles ENABLE TRIGGER piles_sync');
    DB::statement("INSERT INTO sync_changes (table_name, record_id, op, groups)
        SELECT 'piles', lpad((i % 100000)::text, 26, '0'), 'update', ARRAY['project:' || (i % 500)] FROM generate_series(1, 1000000) AS i");
    DB::statement("INSERT INTO sync_field_versions (table_name, record_id, field, version)
        SELECT 'piles', record_id, 'status', max(version) FROM sync_changes GROUP BY record_id");
    DB::statement('ANALYZE sync_changes, sync_field_versions, piles');

    $user = User::create(['key' => 'office', 'groups' => array_map(fn ($p) => "project:{$p}", $projects), 'api_token' => 'office']);
    test()->actingAs($user)->getJson('/sync/pull?cursor=999999999&schema=1')->assertOk();

    fwrite(STDOUT, sprintf("\n  seeded in %.1f s\n", (hrtime(true) - $seeded) / 1e9));

    return $user;
}

/**
 * Pulls from $cursor $runs times after 10% as many warm-up runs.
 *
 * @return array{p50: float, p95: float, listed: int}
 */
function probePull(User $user, int $cursor, int $runs): array
{
    $timings = [];
    $listed = 0;
    $warmup = intdiv($runs, 10);

    foreach (range(1, $runs + $warmup) as $run) {
        $started = hrtime(true);
        $pull = test()->actingAs($user)->getJson("/sync/pull?cursor={$cursor}&schema=1")->assertOk();
        $elapsed = (hrtime(true) - $started) / 1e6;

        if ($run > $warmup) {
            $timings[] = $elapsed;
        }
        $listed = count($pull->json('changes.piles.upserted') ?? []);
        unset($pull);
    }

    sort($timings);

    return [
        'p50' => $timings[(int) floor(count($timings) * 0.50)],
        'p95' => $timings[(int) ceil(count($timings) * 0.95) - 1],
        'listed' => $listed,
    ];
}

it('pulls from a cursor 100 changes back in under 50 ms at p95, with 1,000,000 changes in 500 groups', function () {
    // Change i is in project i % 500, so the 100 newest changes fall in projects 401 to 499 and 0.
    // The plan from cursor 0 lists all 20,000 piles of those projects in one JSON body.
    ini_set('memory_limit', '512M');
    $user = seedPullProbe([0, ...range(401, 499)]);
    $cursor = 1000000 - 100;

    $probe = probePull($user, $cursor, 200);
    fwrite(STDOUT, sprintf("  pull listing %d rows from 100 changes back, 200 runs: p50 %.2f ms, p95 %.2f ms\n", $probe['listed'], $probe['p50'], $probe['p95']));

    foreach (['100 changes back' => $cursor, 'cursor 0' => 0] as $label => $from) {
        fwrite(STDOUT, "  plan of the pull statement, {$label}:\n    ".implode("\n    ", explainPull($user, $from))."\n");
    }

    expect($probe['listed'])->toBe(100)->and($probe['p95'])->toBeLessThan(50.0);
});

it('pulls from a cursor 100,000 changes back with no scan of the whole log', function () {
    // A pull answers in one JSON body, so 10,000 listed rows sit in memory at once, on top of
    // what the earlier tests of the run hold. The probe measures time, not memory.
    ini_set('memory_limit', '512M');
    $user = seedPullProbe(range(0, 49));
    $cursor = 1000000 - 100000;

    $probe = probePull($user, $cursor, 20);
    $plan = explainPull($user, $cursor);
    fwrite(STDOUT, sprintf("  pull listing %d rows from 100,000 changes back, 20 runs: p50 %.2f ms, p95 %.2f ms, test process peak %.0f MB\n", $probe['listed'], $probe['p50'], $probe['p95'], memory_get_peak_usage(true) / 1048576));
    fwrite(STDOUT, "  plan of the pull statement, 100,000 changes back:\n    ".implode("\n    ", $plan)."\n");

    expect($probe['listed'])->toBe(10000)
        ->and(array_filter($plan, fn (string $line) => str_contains($line, 'Seq Scan on sync_changes')))->toBe([])
        ->and($probe['p95'])->toBeLessThan(2000.0);
});

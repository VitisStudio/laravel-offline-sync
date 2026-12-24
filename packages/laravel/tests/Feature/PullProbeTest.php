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

it('pulls from a cursor 100 changes back in under 50 ms at p95, with 1,000,000 changes in 500 groups', function () {
    $seeded = hrtime(true);

    // 100,000 piles in 500 projects; change i rewrites pile i % 100,000, in that pile's project.
    // The seed writes the log itself, so the piles trigger is off while it inserts the piles.
    DB::statement('ALTER TABLE piles DISABLE TRIGGER piles_sync');
    DB::statement("INSERT INTO piles (id, company_id, project_id, status, created_at, updated_at)
        SELECT lpad(i::text, 26, '0'), 1, i % 500, 'driven', now(), now() FROM generate_series(0, 99999) AS i");
    DB::statement('ALTER TABLE piles ENABLE TRIGGER piles_sync');
    DB::statement("INSERT INTO sync_changes (table_name, record_id, op, groups)
        SELECT 'piles', lpad((i % 100000)::text, 26, '0'), 'update', ARRAY['project:' || (i % 500)] FROM generate_series(1, 1000000) AS i");
    DB::statement("INSERT INTO sync_field_versions (table_name, record_id, field, version)
        SELECT 'piles', record_id, 'status', max(version) FROM sync_changes GROUP BY record_id");
    DB::statement('ANALYZE sync_changes, sync_field_versions, piles');

    // An office user in 50 of the 500 projects, whose groups the first pull records.
    $user = User::create(['key' => 'office', 'groups' => array_map(fn ($p) => "project:{$p}", range(0, 49)), 'api_token' => 'office']);
    $this->actingAs($user)->getJson('/sync/pull?cursor=999999999&schema=1')->assertOk();
    $cursor = 1000000 - 100;

    fwrite(STDOUT, sprintf("\n  seeded in %.1f s\n", (hrtime(true) - $seeded) / 1e9));

    $timings = [];
    $listed = 0;

    foreach (range(1, 220) as $run) {
        $started = hrtime(true);
        $pull = $this->actingAs($user)->getJson("/sync/pull?cursor={$cursor}&schema=1")->assertOk();
        $elapsed = (hrtime(true) - $started) / 1e6;

        if ($run > 20) {
            $timings[] = $elapsed;
        }
        $listed = count($pull->json('changes.piles.upserted') ?? []);
    }

    sort($timings);
    $p50 = $timings[(int) floor(count($timings) * 0.50)];
    $p95 = $timings[(int) ceil(count($timings) * 0.95) - 1];

    fwrite(STDOUT, sprintf("  pull listing %d rows from 100 changes back, 200 runs: p50 %.2f ms, p95 %.2f ms\n", $listed, $p50, $p95));

    foreach (['100 changes back' => $cursor, 'cursor 0' => 0] as $label => $from) {
        fwrite(STDOUT, "  plan of the pull statement, {$label}:\n    ".implode("\n    ", explainPull($user, $from))."\n");
    }

    expect($listed)->toBeGreaterThan(0)->and($p95)->toBeLessThan(50.0);
});

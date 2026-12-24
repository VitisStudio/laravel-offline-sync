<?php

use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

// The push probe of plan L4: 20 pushes in a row, each updating two fields of the same 200 piles
// from the versions the previous push returned, so every field is applied and every push writes.
usesCommittedWrites();

beforeEach(function () {
    config([
        'offline-sync.models' => [ConformancePile::class => ['push' => [AllowPush::class]]],
        'offline-sync.resolver' => GroupsFromUser::class,
    ]);
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));
});

it('pushes 200 records 20 times with no failure, under 1 s at p95 and 10 s in total', function () {
    DB::transaction(fn () => DB::statement("INSERT INTO piles (id, company_id, project_id, notes, hours, created_at, updated_at)
        SELECT lpad(i::text, 26, '0'), 1, i % 10, 'seeded', 1, now(), now() FROM generate_series(1, 200) AS i"));
    $user = User::create(['key' => 'crew', 'groups' => ['company:1'], 'api_token' => 'crew']);
    $bases = [];

    foreach (DB::table('sync_field_versions')->whereIn('field', ['notes', 'hours'])->get() as $row) {
        $bases[$row->record_id][$row->field] = $row->version;
    }

    $timings = $queries = $queryMs = [];
    $failed = 0;
    DB::listen(function ($query) use (&$queries, &$queryMs) {
        $queries[array_key_last($queries)]++;
        $queryMs[array_key_last($queryMs)] += $query->time;
    });

    foreach (range(1, 20) as $run) {
        $changes = [];

        foreach ($bases as $id => $base) {
            $changes[] = ['table' => 'piles', 'id' => $id, 'op' => 'update', 'fields' => ['notes' => ['value' => "run {$run}", 'base' => $base['notes']], 'hours' => ['value' => $run + 1, 'base' => $base['hours']]]];
        }

        $queries[] = 0;
        $queryMs[] = 0.0;
        $started = hrtime(true);
        $push = $this->actingAs($user)->postJson('/sync/push?schema=1', ['cursor' => 0, 'device' => 'probe', 'changes' => $changes, 'commands' => []]);
        $timings[] = (hrtime(true) - $started) / 1e6;

        $applied = array_filter($push->json('changes') ?? [], fn ($change) => ($change['fields']['notes']['outcome'] ?? null) === 'applied' && ($change['fields']['hours']['outcome'] ?? null) === 'applied');
        $failed += (int) ($push->status() !== 200 || count($applied) !== 200);

        foreach ($push->json('changes') ?? [] as $change) {
            foreach (['notes', 'hours'] as $field) {
                $bases[$change['id']][$field] = $change['fields'][$field]['version'] ?? $bases[$change['id']][$field];
            }
        }
    }

    $sorted = $timings;
    sort($sorted);
    $p95 = $sorted[(int) ceil(0.95 * count($sorted)) - 1];
    $total = array_sum($timings);

    fwrite(STDOUT, sprintf(
        "\n  20 pushes x 200 records: p50 %.1f ms, p95 %.1f ms, max %.1f ms, total %.0f ms, %d failed, %d queries and %.0f ms in queries per push\n",
        $sorted[9], $p95, $sorted[19], $total, $failed, $queries[0], array_sum($queryMs) / count($queryMs),
    ));

    expect($failed)->toBe(0)
        ->and($p95)->toBeLessThan(1000.0)
        ->and($total)->toBeLessThan(10000.0)
        ->and(DB::table('sync_changes')->count())->toBe(200 * 21)
        ->and(DB::table('sync_mutations')->count())->toBe(200 * 2 * 20);
});

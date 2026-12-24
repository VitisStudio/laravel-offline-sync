<?php

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

// The pull, push and bootstrap probes of plans L3, L4 and L6 on MySQL, with the Postgres limits.
// Seeds write the log themselves with the piles triggers dropped, and give the sequence the
// highest version, as committed and stamped changes would have left it.
onMySql();

beforeEach(fn () => DB::statement('SET SESSION cte_max_recursion_depth = 2000000'));

/** Runs $statement with the piles triggers off, then puts back the triggers of $model. */
function withoutPilesTriggers(Pile $model, Closure $seed): void
{
    $driver = OfflineSync::driver();
    DB::unprepared($driver->dropTriggerSql(SyncedTable::of($model)));
    $seed();
    DB::unprepared($driver->triggerSql(SyncedTable::of($model)));
    DB::update('UPDATE sync_sequence SET version = (SELECT coalesce(max(version), 0) FROM sync_changes) WHERE id = 1');
    DB::select('ANALYZE TABLE piles, sync_changes, sync_field_versions, sync_record_groups');
}

/**
 * The scan lines and time of EXPLAIN ANALYZE for the one statement that $run sends whose SQL holds $marker.
 *
 * @return list<string>
 */
function explainMySql(string $marker, Closure $run): array
{
    $statement = null;
    DB::listen(function ($query) use (&$statement, $marker) {
        $statement ??= str_contains($query->sql, $marker) ? $query : null;
    });
    $run();

    $plan = DB::scalar('EXPLAIN ANALYZE '.$statement->sql, $statement->bindings);

    return array_values(array_map('trim', array_filter(explode("\n", $plan), fn (string $line) => preg_match('/ scan | lookup | using /i', $line) === 1)));
}

/**
 * 100,000 piles in 500 projects, and 1,000,000 changes: change i rewrites pile i % 100,000, in
 * project i % 500. Returns two office users whose groups the first pull records: near is in
 * projects 0 and 401 to 499, where the 100 newest changes fall, and far is in projects 0 to 49.
 *
 * @return array{near: User, far: User}
 */
function seedMySqlPullProbe(): array
{
    config(['offline-sync.models' => [Pile::class => []], 'offline-sync.resolver' => GroupsFromUser::class]);
    $seeded = hrtime(true);

    withoutPilesTriggers(new Pile, function () {
        DB::statement("INSERT INTO piles (id, company_id, project_id, status, created_at, updated_at)
            WITH RECURSIVE n (i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < 99999)
            SELECT LPAD(i, 26, '0'), 1, i % 500, 'driven', NOW(), NOW() FROM n");
        DB::statement("INSERT INTO sync_changes (version, table_name, record_id, op, `groups`)
            WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 1000000)
            SELECT i, 'piles', LPAD(i % 100000, 26, '0'), 'update', JSON_ARRAY(CONCAT('project:', i % 500)) FROM n");
        DB::statement("INSERT INTO sync_field_versions (table_name, record_id, field, version)
            SELECT 'piles', record_id, 'status', max(version) FROM sync_changes GROUP BY record_id");
    });

    $users = [];

    foreach (['near' => [0, ...range(401, 499)], 'far' => range(0, 49)] as $key => $projects) {
        $users[$key] = User::create(['key' => $key, 'groups' => array_map(fn ($p) => "project:{$p}", $projects), 'api_token' => $key]);
        test()->actingAs($users[$key])->getJson('/sync/pull?cursor=999999999&schema=1')->assertOk();
    }

    fwrite(STDOUT, sprintf("\n  seeded in %.1f s\n", (hrtime(true) - $seeded) / 1e9));

    return $users;
}

/** @return array{p50: float, p95: float, listed: int} */
function probeMySqlPull(User $user, int $cursor, int $runs): array
{
    $timings = [];
    $listed = 0;

    foreach (range(1, $runs + intdiv($runs, 10)) as $run) {
        $started = hrtime(true);
        $pull = test()->actingAs($user)->getJson("/sync/pull?cursor={$cursor}&schema=1")->assertOk();
        $elapsed = (hrtime(true) - $started) / 1e6;

        if ($run > intdiv($runs, 10)) {
            $timings[] = $elapsed;
        }

        $listed = count($pull->json('changes.piles.upserted') ?? []);
        unset($pull);
    }

    sort($timings);

    return ['p50' => $timings[(int) floor(count($timings) * 0.50)], 'p95' => $timings[(int) ceil(count($timings) * 0.95) - 1], 'listed' => $listed];
}

it('pulls from 100 and from 100,000 changes back within the Postgres limits, through the version and groups indexes', function () {
    ini_set('memory_limit', '512M');
    $users = seedMySqlPullProbe();
    $near = probeMySqlPull($users['near'], 1000000 - 100, 200);
    $far = probeMySqlPull($users['far'], 1000000 - 100000, 20);
    $pull = fn (User $user, int $cursor) => fn () => test()->actingAs($user)->getJson("/sync/pull?cursor={$cursor}&schema=1")->assertOk();
    $plans = [
        '100 changes back' => explainMySql('WITH bounds AS', $pull($users['near'], 1000000 - 100)),
        '100,000 changes back' => explainMySql('WITH bounds AS', $pull($users['far'], 1000000 - 100000)),
        'cursor 0' => explainMySql('WITH bounds AS', $pull($users['far'], 0)),
    ];

    fwrite(STDOUT, sprintf("  pull listing %d rows from 100 changes back, 200 runs: p50 %.2f ms, p95 %.2f ms\n", $near['listed'], $near['p50'], $near['p95']));
    fwrite(STDOUT, sprintf("  pull listing %d rows from 100,000 changes back, 20 runs: p50 %.2f ms, p95 %.2f ms\n", $far['listed'], $far['p50'], $far['p95']));

    foreach ($plans as $label => $plan) {
        fwrite(STDOUT, "  plan of the pull statement, {$label}:\n    ".implode("\n    ", $plan)."\n");
    }

    $listing = fn (array $plan) => implode("\n", array_filter($plan, fn (string $line) => str_contains($line, ' on c ')));

    expect($near['listed'])->toBe(100)
        ->and($near['p95'])->toBeLessThan(50.0)
        ->and($far['listed'])->toBe(10000)
        ->and($far['p95'])->toBeLessThan(2000.0)
        ->and($listing($plans['100 changes back']))->toContain('sync_changes_version_idx')
        ->and($listing($plans['cursor 0']))->toContain('sync_changes_groups_idx')
        ->and(implode("\n", array_merge(...array_values($plans))))->not->toContain('Table scan on c ');
});

it('pushes 200 records 20 times with no failure, under 1 s at p95 and 10 s in total', function () {
    config(['offline-sync.models' => [ConformancePile::class => ['push' => [AllowPush::class]]], 'offline-sync.resolver' => GroupsFromUser::class]);
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));
    DB::statement("INSERT INTO piles (id, company_id, project_id, notes, hours, created_at, updated_at)
        WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 200)
        SELECT LPAD(i, 26, '0'), 1, i % 10, 'seeded', 1, NOW(), NOW() FROM n");
    stampNow();
    $user = User::create(['key' => 'crew', 'groups' => ['company:1'], 'api_token' => 'crew']);
    $bases = [];

    foreach (DB::table('sync_field_versions')->whereIn('field', ['notes', 'hours'])->get() as $row) {
        $bases[$row->record_id][$row->field] = $row->version;
    }

    $timings = [];
    $failed = 0;

    foreach (range(1, 20) as $run) {
        $changes = [];

        foreach ($bases as $id => $base) {
            $changes[] = ['table' => 'piles', 'id' => $id, 'op' => 'update', 'fields' => ['notes' => ['value' => "run {$run}", 'base' => $base['notes']], 'hours' => ['value' => $run + 1, 'base' => $base['hours']]]];
        }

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
    fwrite(STDOUT, sprintf("\n  20 pushes x 200 records on MySQL: p50 %.1f ms, p95 %.1f ms, max %.1f ms, total %.0f ms, %d failed\n", $sorted[9], $p95, $sorted[19], $total, $failed));

    expect($failed)->toBe(0)
        ->and($p95)->toBeLessThan(1000.0)
        ->and($total)->toBeLessThan(10000.0)
        ->and(DB::table('sync_changes')->count())->toBe(200 * 21)
        ->and(DB::table('sync_changes')->whereNull('version')->count())->toBe(0)
        ->and(DB::table('sync_mutations')->count())->toBe(200 * 2 * 20);
});

/** Streams one bootstrap to its end and counts its lines. */
function timedMySqlBootstrap(string $url, string $token): array
{
    $buffer = $last = '';
    $rows = 0;
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}"],
        CURLOPT_WRITEFUNCTION => function ($curl, string $chunk) use (&$buffer, &$rows, &$last) {
            $buffer .= $chunk;

            while (($newline = strpos($buffer, "\n")) !== false) {
                $last = substr($buffer, 0, $newline);
                $buffer = substr($buffer, $newline + 1);
                $rows++;
            }

            return strlen($chunk);
        },
    ]);

    $started = hrtime(true);
    curl_exec($curl);
    $ms = (hrtime(true) - $started) / 1e6;
    expect(curl_getinfo($curl, CURLINFO_RESPONSE_CODE))->toBe(200);

    return ['ms' => $ms, 'rows' => $rows - 1, 'end' => json_decode($last, true)];
}

it('bootstraps 5,000 of 1,000,000 rows in under 2 s at p95, with the serving process under 128 MB', function () {
    $port = (int) (getenv('SYNC_PROBE_PORT') ?: 8773);
    expect(@fsockopen('127.0.0.1', $port, timeout: 0.2))->toBeFalse("Port {$port} is taken. Set SYNC_PROBE_PORT to a free port.");
    $seeded = hrtime(true);

    // Pile i is in company i % 200 and project i % 1,000, so company:7 holds 5,000 piles.
    withoutPilesTriggers(new ConformancePile, function () {
        DB::statement("INSERT INTO piles (id, company_id, project_id, status, notes, hours, created_at, updated_at)
            WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 1000000)
            SELECT LPAD(i, 26, '0'), i % 200, i % 1000, 'driven', 'Refusal at 30 ft', 6, NOW(), NOW() FROM n");
        DB::statement("INSERT INTO sync_changes (version, table_name, record_id, op, `groups`)
            SELECT ROW_NUMBER() OVER (ORDER BY id), 'piles', id, 'create', JSON_ARRAY(CONCAT('company:', company_id), CONCAT('project:', project_id)) FROM piles");
        DB::statement('INSERT INTO sync_record_groups (table_name, record_id, `groups`) SELECT table_name, record_id, `groups` FROM sync_changes');
        DB::statement("INSERT INTO sync_field_versions (table_name, record_id, field, version)
            SELECT 'piles', c.record_id, f.field, c.version FROM sync_changes c
            CROSS JOIN JSON_TABLE('[\"company_id\", \"project_id\", \"status\", \"notes\", \"hours\"]', '$[*]' COLUMNS (field varchar(64) PATH '$')) AS f");
    });
    $user = User::create(['key' => 'chief', 'groups' => ['company:7'], 'api_token' => 'chief-token']);
    fwrite(STDOUT, sprintf("\n  seeded in %.1f s\n", (hrtime(true) - $seeded) / 1e9));

    $server = new Process(['php', 'vendor/bin/testbench', 'serve', '--host=127.0.0.1', "--port={$port}", '--no-reload'], dirname(__DIR__, 2), [
        'OFFLINE_SYNC_TEST_BUILD' => 'true',
        'PHP_CLI_SERVER_WORKERS' => '1',
    ]);
    $server->start();
    $samples = tempnam(sys_get_temp_dir(), 'bootstrap-rss');
    $sampler = null;
    $sample = fn (int $pid) => tap(new Process(['sh', '-c', 'while kill -0 "$0" 2>/dev/null; do ps -o rss= -p "$0" >> "$1"; sleep 0.002; done', (string) $pid, $samples]))->start();
    $megabytes = fn () => array_map(fn (string $kb) => (int) trim($kb) / 1024, array_filter(file($samples) ?: [], fn (string $line) => trim($line) !== ''));

    try {
        $deadline = microtime(true) + 15;

        while (@fsockopen('127.0.0.1', $port, timeout: 0.2) === false) {
            expect($server->isRunning() && microtime(true) < $deadline)->toBeTrue('testbench serve did not start: '.$server->getErrorOutput());
            usleep(100_000);
        }

        $worker = (int) trim((new Process(['pgrep', '-P', (string) $server->getPid()]))->mustRun()->getOutput());
        $url = "http://127.0.0.1:{$port}/sync/bootstrap?schema=1";
        timedMySqlBootstrap($url, $user->api_token);
        file_put_contents($samples, '');

        $sampler = $sample($worker);
        $runs = array_map(fn () => timedMySqlBootstrap($url, $user->api_token), range(1, 20));
        $sampler->stop();
        $memory = $megabytes();
        $timings = array_column($runs, 'ms');
        sort($timings);

        fwrite(STDOUT, sprintf("  bootstrap of %d rows on MySQL, 20 runs after 1 warm-up: p50 %.0f ms, p95 %.0f ms, max %.0f ms, serving process RSS peak %.1f MB over %d samples\n",
            $runs[0]['rows'], $timings[9], $timings[18], max($timings), max($memory), count($memory)));

        // In process, the time of each statement of one bootstrap, and the plan of its first row chunk.
        config(['offline-sync.models' => [ConformancePile::class => []], 'offline-sync.resolver' => GroupsFromUser::class]);
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query;
        });
        test()->actingAs($user)->get('/sync/bootstrap?schema=1')->streamedContent();
        $members = array_values(array_filter($statements, fn ($query) => str_contains($query->sql, 'FROM sync_record_groups')));
        $chunks = array_values(array_filter($statements, fn ($query) => str_contains($query->sql, '_sync_field_versions')));
        $chunkPlan = array_map('trim', array_filter(explode("\n", DB::scalar('EXPLAIN ANALYZE '.$chunks[0]->sql, $chunks[0]->bindings)), fn (string $line) => str_contains($line, 'on piles')));
        fwrite(STDOUT, sprintf("  in process: member read %.1f ms, %d row chunks %s ms\n  plan of the first row chunk: %s\n",
            $members[0]->time, count($chunks), implode(', ', array_map(fn ($query) => sprintf('%.1f', $query->time), $chunks)), implode(' | ', $chunkPlan)));

        expect(array_unique(array_column($runs, 'rows')))->toBe([5000])
            ->and($runs[0]['end'])->toMatchArray(['groups' => ["_user:{$user->id}", 'company:7', 'public']])
            ->and(count($memory))->toBeGreaterThan(20)
            ->and($timings[18])->toBeLessThan(2000.0)
            ->and(max($memory))->toBeLessThan(128.0);
    } finally {
        $sampler?->stop();
        $server->stop(10, SIGTERM);
        @unlink($samples);
    }
});

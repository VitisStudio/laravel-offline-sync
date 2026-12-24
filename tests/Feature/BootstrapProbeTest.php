<?php

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;
use VitisStudio\OfflineSync\Tests\Workbench\GroupsFromUser;
use VitisStudio\OfflineSync\Tests\Workbench\User;

// The bootstrap probe of plan L6: one user's 5,000 piles out of 1,000,000, streamed by the test
// build under `testbench serve`, so the memory measured is the serving process's own. The rows
// commit and get ANALYZE, because the planner needs fresh statistics.
usesCommittedWrites();

/** The serving process's resident memory in MB, sampled every few milliseconds into $file. */
function sampleMemory(int $pid, string $file): Process
{
    $sampler = new Process(['sh', '-c', 'while kill -0 "$0" 2>/dev/null; do ps -o rss= -p "$0" >> "$1"; sleep 0.002; done', (string) $pid, $file]);
    $sampler->start();

    return $sampler;
}

/** @return list<float> */
function sampledMegabytes(string $file): array
{
    return array_map(fn (string $kb) => (int) trim($kb) / 1024, array_filter(file($file) ?: [], fn (string $line) => trim($line) !== ''));
}

/**
 * Streams one bootstrap to its end and counts its lines.
 *
 * @return array{ms: float, rows: int, end: array<string, mixed>|null}
 */
function timedBootstrap(string $url, string $token): array
{
    $buffer = '';
    $rows = 0;
    $last = '';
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

/**
 * The scan of piles in each chunk query of one in-process bootstrap: the rows it read, those its
 * filter removed, and the chunk's execution time.
 *
 * @return list<array{scan: string, rows: int, removed: int, ms: float}>
 */
function explainBootstrapChunks(User $user): array
{
    $user->save();
    config(['offline-sync.models' => [ConformancePile::class => []], 'offline-sync.resolver' => GroupsFromUser::class]);
    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        if (str_contains($query->sql, '_sync_field_versions')) {
            $statements[] = $query;
        }
    });
    test()->actingAs($user)->get('/sync/bootstrap?schema=1')->streamedContent();

    return array_map(function ($statement) {
        $plan = array_map(fn ($row) => trim($row->{'QUERY PLAN'}), DB::select('EXPLAIN (ANALYZE, COSTS OFF) '.$statement->sql, $statement->bindings));
        $at = array_key_first(array_filter($plan, fn (string $line) => str_contains($line, 'on piles')));
        $removed = current(array_filter(array_slice($plan, $at + 1, 3), fn (string $line) => str_starts_with($line, 'Rows Removed by Filter')));
        preg_match('/rows=(\d+)/', $plan[$at], $rows);

        return [
            'scan' => preg_replace('/ on piles.*$/', '', ltrim($plan[$at], '-> ')),
            'rows' => (int) $rows[1],
            'removed' => $removed === false ? 0 : (int) preg_replace('/\D/', '', $removed),
            'ms' => (float) preg_replace('/[^\d.]/', '', end($plan)),
        ];
    }, $statements);
}

it('bootstraps 5,000 of 1,000,000 rows in under 2 s at p95, with the serving process under 128 MB', function () {
    $port = (int) (getenv('SYNC_PROBE_PORT') ?: 8773);
    expect(@fsockopen('127.0.0.1', $port, timeout: 0.2))->toBeFalse("Port {$port} is taken. Set SYNC_PROBE_PORT to a free port.");

    $seeded = hrtime(true);

    // Pile i is in company i % 200 and project i % 1,000, so company:7 holds 5,000 piles. The
    // seed writes the log itself, so the trigger is off while it inserts the piles, and installing
    // the trigger fills in their groups.
    DB::statement('ALTER TABLE piles DISABLE TRIGGER piles_sync');
    DB::statement("INSERT INTO piles (id, company_id, project_id, status, notes, hours, created_at, updated_at)
        SELECT lpad(i::text, 26, '0'), i % 200, i % 1000, 'driven', 'Refusal at 30 ft', 6, now(), now() FROM generate_series(1, 1000000) AS i");
    DB::statement('ALTER TABLE piles ENABLE TRIGGER piles_sync');
    DB::statement("INSERT INTO sync_changes (table_name, record_id, op, groups)
        SELECT 'piles', id, 'create', ARRAY['company:' || company_id, 'project:' || project_id] FROM piles ORDER BY id");
    DB::statement("INSERT INTO sync_field_versions (table_name, record_id, field, version)
        SELECT 'piles', record_id, f, version FROM sync_changes, unnest(ARRAY['company_id', 'project_id', 'status', 'notes', 'hours']) AS f");
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of(new ConformancePile)));
    DB::statement('ANALYZE piles, sync_changes, sync_field_versions, sync_record_groups');
    $user = User::create(['key' => 'chief', 'groups' => ['company:7'], 'api_token' => 'chief-token']);

    fwrite(STDOUT, sprintf("\n  seeded in %.1f s\n", (hrtime(true) - $seeded) / 1e9));

    $server = new Process(['php', 'vendor/bin/testbench', 'serve', '--host=127.0.0.1', "--port={$port}", '--no-reload'], dirname(__DIR__, 2), [
        'OFFLINE_SYNC_TEST_BUILD' => 'true',
        'PHP_CLI_SERVER_WORKERS' => '1',
    ]);
    $server->start();
    $samples = tempnam(sys_get_temp_dir(), 'bootstrap-rss');
    $sampler = null;

    try {
        $deadline = microtime(true) + 15;
        while (@fsockopen('127.0.0.1', $port, timeout: 0.2) === false) {
            expect($server->isRunning() && microtime(true) < $deadline)->toBeTrue('testbench serve did not start: '.$server->getErrorOutput());
            usleep(100_000);
        }

        // testbench serve runs `php -S` as its one child, which serves every request.
        $worker = (int) trim((new Process(['pgrep', '-P', (string) $server->getPid()]))->mustRun()->getOutput());
        $url = "http://127.0.0.1:{$port}/sync/bootstrap?schema=1";

        $warmup = timedBootstrap($url, $user->api_token);
        $idle = (int) trim((new Process(['ps', '-o', 'rss=', '-p', (string) $worker]))->mustRun()->getOutput()) / 1024;
        file_put_contents($samples, '');

        $sampler = sampleMemory($worker, $samples);
        $runs = array_map(fn () => timedBootstrap($url, $user->api_token), range(1, 20));
        $sampler->stop();
        $memory = sampledMegabytes($samples);
        $peak = max($memory);

        // Ten times the rows, to show that memory stays flat as the stream grows.
        $user->update(['groups' => array_map(fn (int $company) => "company:{$company}", range(7, 16))]);
        file_put_contents($samples, '');
        $sampler = sampleMemory($worker, $samples);
        $large = timedBootstrap($url, $user->api_token);
        $sampler->stop();
        $largePeak = max(sampledMegabytes($samples));
        file_put_contents($samples, '');

        $timings = array_column($runs, 'ms');
        sort($timings);
        $p50 = $timings[9];
        $p95 = $timings[18];

        fwrite(STDOUT, sprintf(
            "  bootstrap of %d rows, 20 runs after 1 warm-up: p50 %.0f ms, p95 %.0f ms, max %.0f ms\n  serving process RSS: %.1f MB idle after warm-up, peak %.1f MB over %d samples\n  bootstrap of %d rows: %.0f ms, serving process RSS peak %.1f MB\n",
            $warmup['rows'], $p50, $p95, max($timings), $idle, $peak, count($memory), $large['rows'], $large['ms'], $largePeak,
        ));
        $chunks = explainBootstrapChunks($user->refresh()->forceFill(['groups' => ['company:7']]));
        fwrite(STDOUT, '  plans of the chunk queries, 5,000 rows: '.implode(', ', array_map(fn (array $chunk) => sprintf('%s read %d removed %d in %.1f ms', $chunk['scan'], $chunk['rows'], $chunk['removed'], $chunk['ms']), $chunks))."\n");

        expect(array_unique(array_column($runs, 'rows')))->toBe([5000])
            ->and($runs[0]['end'])->toMatchArray(['groups' => ["_user:{$user->id}", 'company:7', 'public']])
            ->and(count($memory))->toBeGreaterThan(20)
            ->and($chunks[0]['rows'] + $chunks[0]['removed'])->toBeLessThanOrEqual(1000)
            ->and($p95)->toBeLessThan(2000.0)
            ->and($peak)->toBeLessThan(128.0)
            ->and($large['rows'])->toBe(50000)
            ->and($largePeak)->toBeLessThan($peak + 16.0);
    } finally {
        $sampler?->stop();
        $server->stop(10, SIGTERM);
        @unlink($samples);
    }
});

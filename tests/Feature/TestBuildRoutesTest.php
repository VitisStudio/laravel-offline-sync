<?php

use Symfony\Component\Process\Process;

// The seeding routes of the test build, served by `testbench serve` as the conformance suite
// reaches them, so the environment is read the way a served request reads it.

/**
 * The status of POST /_sync-test/{route} for each seeding route, from a test build served with $env.
 *
 * @param  array<string, string|false>  $env  false unsets a variable.
 * @return array<string, int>
 */
function seedingRouteStatuses(array $env): array
{
    $port = (int) (getenv('SYNC_PROBE_PORT') ?: 8773);
    expect(@fsockopen('127.0.0.1', $port, timeout: 0.2))->toBeFalse("Port {$port} is taken. Set SYNC_PROBE_PORT to a free port.");

    $server = new Process(['php', 'vendor/bin/testbench', 'serve', '--host=127.0.0.1', "--port={$port}", '--no-reload'], dirname(__DIR__, 2), $env);
    $server->start();

    try {
        $deadline = microtime(true) + 15;
        while (@fsockopen('127.0.0.1', $port, timeout: 0.2) === false) {
            expect($server->isRunning() && microtime(true) < $deadline)->toBeTrue('testbench serve did not start: '.$server->getErrorOutput());
            usleep(100_000);
        }

        $statuses = [];
        foreach (['reset', 'seed', 'await', 'release', 'device', 'groups', 'age', 'prune'] as $route) {
            $curl = curl_init("http://127.0.0.1:{$port}/_sync-test/{$route}");
            curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{}', CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'], CURLOPT_RETURNTRANSFER => true]);
            curl_exec($curl);
            $statuses[$route] = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        }

        return $statuses;
    } finally {
        $server->stop(10, SIGTERM);
    }
}

it('serves the seeding routes in the test build', function () {
    $statuses = seedingRouteStatuses(['OFFLINE_SYNC_TEST_BUILD' => 'true', 'APP_ENV' => 'local']);

    expect($statuses['reset'])->toBe(204)
        ->and(array_filter($statuses, fn (int $status) => $status === 404))->toBe([]);
});

it('answers 404 for every seeding route in a production config', function (array $env) {
    expect(array_values(array_unique(seedingRouteStatuses($env))))->toBe([404]);
})->with([
    'APP_ENV=production with the flag set' => [['APP_ENV' => 'production', 'OFFLINE_SYNC_TEST_BUILD' => 'true']],
    'the flag unset' => [['APP_ENV' => 'local', 'OFFLINE_SYNC_TEST_BUILD' => false]],
]);

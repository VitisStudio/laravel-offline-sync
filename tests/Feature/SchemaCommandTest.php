<?php

use Illuminate\Support\Facades\Artisan;
use Opis\JsonSchema\Validator;
use VitisStudio\OfflineSync\Tests\Fixtures\Crew;
use VitisStudio\OfflineSync\Tests\Fixtures\PilePhoto;
use VitisStudio\OfflineSync\Tests\Workbench\AllowPush;
use VitisStudio\OfflineSync\Tests\Workbench\AppendNote;
use VitisStudio\OfflineSync\Tests\Workbench\ConformancePile;

beforeEach(fn () => config([
    'offline-sync.models' => [ConformancePile::class => ['push' => [AllowPush::class]], PilePhoto::class => []],
    'offline-sync.commands' => ['pile.append_note' => AppendNote::class],
]));

it('exports every synced table and command in the shape of protocol/schemas/sync-schema.json', function () {
    expect(Artisan::call('sync:schema'))->toBe(0);
    $export = json_decode(Artisan::output(), flags: JSON_THROW_ON_ERROR);

    $schemas = dirname(__DIR__, 2).'/protocol/schemas';
    $validator = new Validator;
    $validator->resolver()->registerPrefix('https://raw.githubusercontent.com/VitisStudio/laravel-offline-sync/main/protocol/schemas/', $schemas);
    $schema = file_get_contents("{$schemas}/sync-schema.json");
    $result = $validator->validate($export, $schema);
    $negative = json_decode(file_get_contents(dirname($schemas).'/examples/sync-schema.invalid-unknown-policy.json'));

    expect($validator->validate($negative, $schema)->isValid())->toBeFalse();

    expect($result->isValid())->toBeTrue(json_encode($result->error()?->info()->path()).' '.$result->error()?->message())
        ->and(json_decode(json_encode($export), true))->toBe([
            'schema' => 1,
            'tables' => [
                'pile_photos' => [
                    'key' => 'id',
                    'fields' => ['pile_id' => 'last_writer_wins', 'caption' => 'last_writer_wins'],
                    'load' => ['strategy' => 'partial', 'keys' => ['pile_id']],
                ],
                'piles' => [
                    'key' => 'id',
                    'fields' => ['company_id' => 'last_writer_wins', 'project_id' => 'last_writer_wins', 'status' => 'last_writer_wins', 'notes' => 'last_writer_wins', 'hours' => 'reject', 'approved' => 'server_owned'],
                    'load' => ['strategy' => 'instant', 'keys' => []],
                ],
            ],
            'commands' => ['pile.append_note'],
        ]);
});

it('exports an empty object of tables when no model is configured', function () {
    config(['offline-sync.models' => [], 'offline-sync.commands' => []]);

    expect(Artisan::call('sync:schema'))->toBe(0)
        ->and(Artisan::output())->toContain('"tables": {}');
});

it('fails for a configured model that does not declare what it syncs', function () {
    config(['offline-sync.models' => [Crew::class => []]]);

    $this->artisan('sync:schema')
        ->expectsOutputToContain(Crew::class.' does not use')
        ->assertExitCode(1);
});

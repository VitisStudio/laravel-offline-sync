<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;

uses(RefreshDatabase::class);

/** @return list<array{version: int, table: string, id: string, op: string, groups: list<string>}> */
function loggedChanges(): array
{
    return DB::table('sync_changes')->orderBy('version')
        ->selectRaw('version, table_name, record_id, op, array_to_json(groups) AS groups')->get()
        ->map(fn ($row) => ['version' => $row->version, 'table' => $row->table_name, 'id' => $row->record_id, 'op' => $row->op, 'groups' => json_decode($row->groups)])
        ->all();
}

/** @return array<string, int> */
function fieldVersions(string $id): array
{
    return DB::table('sync_field_versions')->where('record_id', $id)->orderBy('field')->pluck('version', 'field')->all();
}

it('logs a created row with its groups and gives every synced field its version', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12, 'status' => 'planned']);

    $version = loggedChanges()[0]['version'];

    expect(loggedChanges())->toBe([['version' => $version, 'table' => 'piles', 'id' => $pile->id, 'op' => 'create', 'groups' => ['company:7', 'project:12']]])
        ->and(fieldVersions($pile->id))->toBe(['hours' => $version, 'notes' => $version, 'project_id' => $version, 'status' => $version]);
});

it('gives an update a higher version and moves only the written synced fields to it', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12, 'status' => 'planned']);
    $created = loggedChanges()[0]['version'];

    $pile->update(['notes' => 'Refusal at 30 ft']);

    [, $update] = loggedChanges();

    expect($update)->toMatchArray(['op' => 'update', 'id' => $pile->id, 'groups' => ['company:7', 'project:12']])
        ->and($update['version'])->toBeGreaterThan($created)
        ->and(fieldVersions($pile->id))->toBe(['hours' => $created, 'notes' => $update['version'], 'project_id' => $created, 'status' => $created]);
});

it('logs both the old and the new groups of a row that moves to another project', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);

    $pile->update(['project_id' => 13]);

    expect(loggedChanges()[1]['groups'])->toBe(['company:7', 'project:13', 'project:12']);
});

it('soft deletes a row and logs the delete', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);

    $pile->delete();

    expect(array_column(loggedChanges(), 'op'))->toBe(['create', 'delete'])
        ->and(loggedChanges()[1]['groups'])->toBe(['company:7', 'project:12'])
        ->and(Pile::withTrashed()->find($pile->id)->trashed())->toBeTrue();
});

it('logs a restore and an increment as updates', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12, 'hours' => 6]);
    $pile->delete();

    $pile->restore();
    $pile->increment('hours');

    expect(array_column(loggedChanges(), 'op'))->toBe(['create', 'delete', 'update', 'update'])
        ->and(fieldVersions($pile->id)['hours'])->toBe(loggedChanges()[3]['version']);
});

it('logs every row of a bulk update, with the old groups of each moved row', function () {
    $moved = Pile::create(['company_id' => 7, 'project_id' => 12]);
    $stays = Pile::create(['company_id' => 7, 'project_id' => 13]);
    $other = Pile::create(['company_id' => 8, 'project_id' => 14]);

    $updated = OfflineSync::bulkUpdate(Pile::where('company_id', 7), ['project_id' => 13, 'status' => 'driven']);

    $bulk = array_slice(loggedChanges(), 3);
    $byId = array_column($bulk, 'groups', 'id');

    expect($updated)->toBe(2)
        ->and(array_column($bulk, 'op'))->toBe(['update', 'update'])
        ->and($byId)->toEqualCanonicalizing([$moved->id => ['company:7', 'project:13', 'project:12'], $stays->id => ['company:7', 'project:13']])
        ->and(fieldVersions($other->id)['status'])->toBe(loggedChanges()[2]['version'])
        ->and(Pile::where('status', 'driven')->count())->toBe(2);
});

it('refuses a bulk update of a model that is not synced', function () {
    $model = new class extends Model
    {
        protected $table = 'sync_changes';
    };

    OfflineSync::bulkUpdate($model->newQuery(), ['op' => 'delete']);
})->throws(LogicException::class, 'does not use');

it('writes nothing for a row with no sync groups', function () {
    $pile = new class extends Pile
    {
        protected $table = 'piles';

        public function syncGroups(): array
        {
            return [];
        }
    };

    expect(fn () => $pile->fill(['company_id' => 7, 'project_id' => 12])->save())->toThrow(LogicException::class, 'returned no groups')
        ->and(DB::table('piles')->count())->toBe(0)
        ->and(loggedChanges())->toBe([]);
});

it('requires a synced model to declare its sync map', function () {
    new class extends Model
    {
        use Syncable;

        public function syncGroups(): array
        {
            return ['public'];
        }
    };
})->throws(LogicException::class, 'must declare protected array $sync');

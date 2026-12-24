<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Concerns\Syncable;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;

usesCommittedWrites();

/** Every synced field of a pile, each at the given version. */
function allFieldsAt(int $version): array
{
    return ['hours' => $version, 'notes' => $version, 'project_id' => $version, 'status' => $version];
}

it('logs a created row with its groups and gives every synced field its version', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12, 'status' => 'planned']);

    expect(loggedChanges())->toBe([['version' => 1, 'table' => 'piles', 'id' => $pile->id, 'op' => 'create', 'groups' => ['company:7', 'project:12']]])
        ->and(fieldVersions($pile->id))->toBe(allFieldsAt(1));
});

it('gives an update the next version and moves only the changed synced fields to it', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12, 'status' => 'planned']);

    $pile->update(['notes' => 'Refusal at 30 ft']);

    expect(loggedChanges()[1])->toBe(['version' => 2, 'table' => 'piles', 'id' => $pile->id, 'op' => 'update', 'groups' => ['company:7', 'project:12']])
        ->and(fieldVersions($pile->id))->toBe([...allFieldsAt(1), 'notes' => 2]);
});

it('logs a move to another project as a change in the old groups, then the change in the new ones', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);

    $pile->update(['project_id' => 13]);

    expect(array_slice(loggedChanges(), 1))->toBe([
        ['version' => 2, 'table' => 'piles', 'id' => $pile->id, 'op' => 'update', 'groups' => ['company:7', 'project:12']],
        ['version' => 3, 'table' => 'piles', 'id' => $pile->id, 'op' => 'update', 'groups' => ['company:7', 'project:13']],
    ])->and(fieldVersions($pile->id))->toBe([...allFieldsAt(1), 'project_id' => 3]);
});

it('logs a soft delete as the delete, and a restore and an increment as updates', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12, 'hours' => 6]);

    $pile->delete();
    $pile->restore();
    $pile->increment('hours');

    expect(array_column(loggedChanges(), 'op'))->toBe(['create', 'delete', 'update', 'update'])
        ->and(fieldVersions($pile->id)['hours'])->toBe(4);
});

it('logs saveQuietly and deleteQuietly, which fire no model events', function () {
    $pile = new Pile(['company_id' => 7, 'project_id' => 12]);

    $pile->saveQuietly();
    $pile->fill(['status' => 'driven'])->saveQuietly();
    $pile->deleteQuietly();

    expect(array_column(loggedChanges(), 'op'))->toBe(['create', 'update', 'delete'])
        ->and(fieldVersions($pile->id)['status'])->toBe(2)
        ->and(Pile::withTrashed()->find($pile->id)->trashed())->toBeTrue();
});

it('logs each row of Model::insert as a create', function () {
    Pile::insert([
        ['id' => 'pile-a', 'company_id' => 7, 'project_id' => 12],
        ['id' => 'pile-b', 'company_id' => 8, 'project_id' => 14],
    ]);

    expect(array_map(fn ($change) => [$change['id'], $change['op'], $change['groups']], loggedChanges()))->toEqualCanonicalizing([
        ['pile-a', 'create', ['company:7', 'project:12']],
        ['pile-b', 'create', ['company:8', 'project:14']],
    ])->and(array_keys(fieldVersions('pile-b')))->toBe(['hours', 'notes', 'project_id', 'status']);
});

it('logs an upsert as a create for a new row and an update for an existing one', function () {
    Pile::insert(['id' => 'pile-a', 'company_id' => 7, 'project_id' => 12, 'status' => 'planned']);

    Pile::upsert([
        ['id' => 'pile-a', 'company_id' => 7, 'project_id' => 12, 'status' => 'driven'],
        ['id' => 'pile-b', 'company_id' => 7, 'project_id' => 12, 'status' => 'planned'],
    ], uniqueBy: ['id'], update: ['status']);

    expect(array_map(fn ($change) => [$change['version'], $change['id'], $change['op']], loggedChanges()))->toBe([[1, 'pile-a', 'create'], [2, 'pile-a', 'update'], [3, 'pile-b', 'create']])
        ->and(fieldVersions('pile-a'))->toBe([...allFieldsAt(1), 'status' => 2]);
});

it('logs every row of a query builder update, with the old groups first for each moved row', function () {
    $moved = Pile::create(['company_id' => 7, 'project_id' => 12]);
    $stays = Pile::create(['company_id' => 7, 'project_id' => 13]);
    $other = Pile::create(['company_id' => 8, 'project_id' => 14]);

    $updated = Pile::where('company_id', 7)->update(['project_id' => 13, 'status' => 'driven']);

    $bulk = array_map(fn ($change) => [$change['id'], $change['groups']], array_slice(loggedChanges(), 3));
    $movedRows = array_values(array_filter($bulk, fn ($change) => $change[0] === $moved->id));

    expect($updated)->toBe(2)
        ->and($bulk)->toHaveCount(3)
        ->and($movedRows)->toBe([[$moved->id, ['company:7', 'project:12']], [$moved->id, ['company:7', 'project:13']]])
        ->and(array_values(array_filter($bulk, fn ($change) => $change[0] === $stays->id)))->toBe([[$stays->id, ['company:7', 'project:13']]])
        ->and(array_keys(array_filter(fieldVersions($stays->id), fn ($version) => $version > 3)))->toBe(['status'])
        ->and(fieldVersions($other->id))->toBe(allFieldsAt(3));
});

it('logs a query builder delete of the rows, soft or hard', function () {
    $soft = Pile::create(['company_id' => 7, 'project_id' => 12]);
    $hard = Pile::create(['company_id' => 8, 'project_id' => 14]);

    Pile::whereKey($soft->id)->delete();
    DB::table('piles')->where('id', $hard->id)->delete();

    expect(array_slice(loggedChanges(), 2))->toBe([
        ['version' => 3, 'table' => 'piles', 'id' => $soft->id, 'op' => 'delete', 'groups' => ['company:7', 'project:12']],
        ['version' => 4, 'table' => 'piles', 'id' => $hard->id, 'op' => 'delete', 'groups' => ['company:8', 'project:14']],
    ])->and(DB::table('piles')->pluck('id')->all())->toBe([$soft->id]);
});

it('logs a raw SQL update', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);

    DB::statement("UPDATE piles SET notes = 'Hit rock', project_id = 15 WHERE id = ?", [$pile->id]);

    expect(array_column(loggedChanges(), 'groups', 'version'))->toBe([1 => ['company:7', 'project:12'], 2 => ['company:7', 'project:12'], 3 => ['company:7', 'project:15']])
        ->and(fieldVersions($pile->id))->toBe([...allFieldsAt(1), 'notes' => 3, 'project_id' => 3]);
});

it('logs nothing for an update that changes no synced field, group or deletion', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);

    $pile->touch();
    DB::statement('UPDATE piles SET status = status');

    expect(loggedChanges())->toHaveCount(1);
});

it('logs nothing and consumes no version for a transaction that rolls back', function () {
    try {
        DB::transaction(function () {
            Pile::create(['company_id' => 7, 'project_id' => 12]);

            throw new RuntimeException('undo');
        });
    } catch (RuntimeException) {
    }

    $pile = Pile::create(['company_id' => 7, 'project_id' => 13]);

    expect(loggedChanges())->toBe([['version' => 1, 'table' => 'piles', 'id' => $pile->id, 'op' => 'create', 'groups' => ['company:7', 'project:13']]]);
});

it('marks every change with the transaction that wrote it', function () {
    $xact = DB::transaction(function () {
        Pile::create(['company_id' => 7, 'project_id' => 12]);
        Pile::create(['company_id' => 7, 'project_id' => 13]);

        return DB::scalar('SELECT pg_current_xact_id()::text');
    });
    Pile::create(['company_id' => 7, 'project_id' => 14]);

    expect(DB::table('sync_changes')->whereRaw('xact_id = ?::xid8', [$xact])->orderBy('version')->pluck('version')->all())->toBe([1, 2]);
});

it('refuses to truncate a synced table, which would skip the log', function () {
    Pile::create(['company_id' => 7, 'project_id' => 12]);

    expect(fn () => DB::statement('TRUNCATE piles'))->toThrow(QueryException::class, 'would skip the version log')
        ->and(Pile::count())->toBe(1);
});

it('reads a row\'s groups the way its trigger computes them', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);

    expect($pile->syncGroups())->toBe(['company:7', 'project:12']);
});

it('compiles a list entry of $syncGroups to a literal group', function () {
    $model = new class extends Pile
    {
        protected $table = 'piles';

        protected array $syncGroups = ['public', 'company' => 'company_id'];
    };
    DB::unprepared(OfflineSync::driver()->triggerSql(SyncedTable::of($model)));

    Pile::create(['company_id' => 7, 'project_id' => 12]);

    expect(loggedChanges()[0]['groups'])->toBe(['public', 'company:7']);
});

it('requires a synced model to declare its sync map', function () {
    new class extends Model
    {
        use Syncable;
    };
})->throws(LogicException::class, 'must declare protected array $sync');

it('keeps each record\'s current groups for the bootstrap, and fills them in for rows written before the trigger', function () {
    $driver = OfflineSync::driver();
    DB::unprepared($driver->dropTriggerSql(SyncedTable::of(new Pile)));
    DB::insert("INSERT INTO piles (id, company_id, project_id) VALUES ('before', 7, 12)");
    DB::unprepared($driver->triggerSql(SyncedTable::of(new Pile)));
    $moved = Pile::create(['company_id' => 7, 'project_id' => 12]);
    $moved->update(['project_id' => 13]);
    $deleted = Pile::create(['company_id' => 8, 'project_id' => 14]);
    $deleted->forceDelete();

    $members = fn (array $groups) => array_merge(...$driver->groupMembers(SyncedTable::of(new Pile), $groups, 1000));

    expect($members(['project:12']))->toBe(['before'])
        ->and($members(['project:13', 'company:9']))->toBe([$moved->id])
        ->and($members(['company:7']))->toEqualCanonicalizing(['before', $moved->id])
        ->and($members(['company:8']))->toBe([$deleted->id])
        ->and(json_decode(DB::table('sync_record_groups')->where('record_id', $moved->id)->selectRaw('array_to_json(groups) AS groups')->value('groups')))->toBe(['company:7', 'project:13']);
});

<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use VitisStudio\OfflineSync\Drivers\MySqlDriver;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Drivers\TriggerState;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Tests\Fixtures\Pile;
use VitisStudio\OfflineSync\Tests\Fixtures\PileCheck;

onMySql();

/** Every synced field of a pile, each at the given version. */
function mySqlFieldsAt(int $version): array
{
    return ['hours' => $version, 'notes' => $version, 'project_id' => $version, 'status' => $version];
}

/** @return list<array{int|null, string, list<string>}> */
function versionsOpsGroups(): array
{
    return array_map(fn (array $change) => [$change['version'], $change['op'], $change['groups']], mySqlLog());
}

it('picks the MySQL driver for a mysql connection, with a current trigger on each fixture table', function () {
    expect(OfflineSync::driver())->toBeInstanceOf(MySqlDriver::class)
        ->and(OfflineSync::driver()->triggerState(SyncedTable::of(new Pile)))->toBe(TriggerState::Current);
});

it('numbers a create once its save commits, and gives every synced field that version', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12, 'status' => 'planned']);

    expect(versionsOpsGroups())->toBe([[1, 'create', ['company:7', 'project:12']]])
        ->and(fieldVersions($pile->id))->toBe(mySqlFieldsAt(1));
});

it('leaves a change unnumbered until its transaction commits', function () {
    [$inside, $pile] = DB::transaction(function () {
        $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);
        $pile->update(['notes' => 'Refusal at 30 ft']);
        // A stamp on another connection, as any other request's, skips the uncommitted changes.
        OfflineSync::driver()->stamper()->aside()->stamp();

        return [versionsOpsGroups(), $pile];
    });

    expect($inside)->toBe([[null, 'create', ['company:7', 'project:12']], [null, 'update', ['company:7', 'project:12']]])
        ->and(versionsOpsGroups())->toBe([[1, 'create', ['company:7', 'project:12']], [2, 'update', ['company:7', 'project:12']]])
        ->and(fieldVersions($pile->id))->toBe([...mySqlFieldsAt(1), 'notes' => 2]);
});

it('logs the update and the hard delete of a row whose table has no deleted_at', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);
    $check = PileCheck::create(['pile_id' => $pile->id, 'result' => 'pass']);

    $check->update(['result' => 'fail']);
    $check->delete();

    expect(array_slice(versionsOpsGroups(), 1))->toBe([[2, 'create', ['company:7', 'project:12']], [3, 'update', ['company:7', 'project:12']], [4, 'delete', ['company:7', 'project:12']]])
        ->and(OfflineSync::driver()->triggerState(SyncedTable::of($check)))->toBe(TriggerState::Current)
        ->and(PileCheck::count())->toBe(0);
});

it('logs a move to another project as a change in the old groups, then the change in the new ones', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);

    $pile->update(['project_id' => 13]);

    expect(array_slice(versionsOpsGroups(), 1))->toBe([[2, 'update', ['company:7', 'project:12']], [3, 'update', ['company:7', 'project:13']]])
        ->and(fieldVersions($pile->id))->toBe([...mySqlFieldsAt(1), 'project_id' => 3]);
});

it('logs a soft delete as the delete, a restore and an increment as updates, and a force delete', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12, 'hours' => 6]);

    $pile->delete();
    $pile->restore();
    $pile->increment('hours');
    $pile->forceDelete();

    expect(array_column(mySqlLog(), 'op'))->toBe(['create', 'delete', 'update', 'update', 'delete'])
        ->and(array_column(mySqlLog(), 'version'))->toBe([1, 2, 3, 4, 5])
        ->and(fieldVersions($pile->id)['hours'])->toBe(4);
});

it('logs saveQuietly and deleteQuietly, which fire no model events, and numbers them at the next stamp', function () {
    $pile = new Pile(['company_id' => 7, 'project_id' => 12]);

    $pile->saveQuietly();
    $pile->fill(['status' => 'driven'])->saveQuietly();
    $pile->deleteQuietly();
    $unnumbered = array_column(mySqlLog(), 'version');
    stampNow();

    expect($unnumbered)->toBe([null, null, null])
        ->and(array_column(mySqlLog(), 'op'))->toBe(['create', 'update', 'delete'])
        ->and(fieldVersions($pile->id)['status'])->toBe(2);
});

it('logs each row of insert, upsert, a builder update and delete, and raw SQL', function () {
    Pile::insert([
        ['id' => 'pile-a', 'company_id' => 7, 'project_id' => 12],
        ['id' => 'pile-b', 'company_id' => 8, 'project_id' => 14],
    ]);
    Pile::upsert([['id' => 'pile-a', 'company_id' => 7, 'project_id' => 12, 'notes' => 'upserted'], ['id' => 'pile-c', 'company_id' => 9, 'project_id' => 15, 'notes' => null]], ['id'], ['notes']);
    Pile::where('company_id', 8)->update(['status' => 'driven']);
    Pile::where('id', 'pile-c')->delete();
    DB::statement("UPDATE piles SET hours = 6 WHERE id = 'pile-b'");
    DB::delete("DELETE FROM piles WHERE id = 'pile-a'");
    stampNow();

    expect(array_map(fn ($change) => [$change['version'], $change['id'], $change['op']], mySqlLog()))->toBe([
        [1, 'pile-a', 'create'], [2, 'pile-b', 'create'],
        [3, 'pile-a', 'update'], [4, 'pile-c', 'create'],
        [5, 'pile-b', 'update'],
        [6, 'pile-c', 'delete'],
        [7, 'pile-b', 'update'],
        [8, 'pile-a', 'delete'],
    ])->and(fieldVersions('pile-a'))->toBe([...mySqlFieldsAt(1), 'notes' => 3])
        ->and(fieldVersions('pile-b'))->toBe([...mySqlFieldsAt(2), 'hours' => 7, 'status' => 5]);
});

it('logs nothing for an update that changes no synced field, but sees a change of case', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12, 'status' => 'driven']);

    $pile->touch();
    DB::update('UPDATE piles SET status = ? WHERE id = ?', ['Driven', $pile->id]);
    stampNow();

    expect(array_column(mySqlLog(), 'op'))->toBe(['create', 'update'])
        ->and(fieldVersions($pile->id)['status'])->toBe(2);
});

it('refuses a row with no groups with SQLSTATE 23000, and logs nothing for it', function () {
    DB::unprepared(OfflineSync::driver()->triggerSql(new SyncedTable('piles', 'id', 'deleted_at', ['notes'], ['status' => 'status'])));

    expect(fn () => DB::insert("INSERT INTO piles (id, company_id, project_id) VALUES ('orphan', 7, 12)"))
        ->toThrow(fn (QueryException $e) => expect([$e->getCode(), $e->getMessage()])->toMatchArray([0 => '23000'])->and($e->getMessage())->toContain('piles row orphan has no sync groups'));

    expect(DB::table('sync_changes')->count())->toBe(0);
});

it('marks a trigger stale when the model changes, and restores the installed one from its SQL', function () {
    $driver = OfflineSync::driver();
    $installed = $driver->installedTriggerSql(SyncedTable::of(new Pile));
    $other = new SyncedTable('piles', 'id', 'deleted_at', ['notes'], ['company' => 'company_id']);

    DB::unprepared($driver->triggerSql($other));
    $stale = $driver->triggerState(SyncedTable::of(new Pile));
    DB::unprepared($installed);

    expect($stale)->toBe(TriggerState::Stale)
        ->and($driver->triggerState(SyncedTable::of(new Pile)))->toBe(TriggerState::Current)
        ->and($driver->installedTriggerSql(SyncedTable::of(new Pile)))->toBe($installed);
});

it('reads a stored row\'s groups and finds rows by their groups, as the trigger computes them', function () {
    $pile = Pile::create(['company_id' => 7, 'project_id' => 12]);
    Pile::create(['company_id' => 8, 'project_id' => 14]);
    [$overlap, $bindings] = OfflineSync::driver()->rowGroupsOverlap(SyncedTable::of(new Pile), ['project:12', 'project:99']);

    expect($pile->syncGroups())->toBe(['company:7', 'project:12'])
        ->and(Pile::whereRaw($overlap, $bindings)->pluck('id')->all())->toBe([$pile->id]);
});

it('runs sync:stamp, which numbers what no stamp has numbered yet', function () {
    DB::insert("INSERT INTO piles (id, company_id, project_id) VALUES ('raw', 7, 12)");

    $this->artisan('sync:stamp')->expectsOutputToContain('Stamped 1 changes.')->assertSuccessful();

    expect(array_column(mySqlLog(), 'version'))->toBe([1]);
});

it('keeps each record\'s current groups for the bootstrap, and fills them in for rows written before the trigger', function () {
    $driver = OfflineSync::driver();
    DB::unprepared($driver->dropTriggerSql(SyncedTable::of(new Pile)));
    DB::insert("INSERT INTO piles (id, company_id, project_id) VALUES ('before', 7, 12)");
    DB::unprepared($driver->triggerSql(SyncedTable::of(new Pile)));
    $moved = Pile::create(['company_id' => 7, 'project_id' => 12]);
    $moved->update(['project_id' => 13]);
    Pile::create(['company_id' => 8, 'project_id' => 14]);

    $members = fn (array $groups) => array_merge(...$driver->groupMembers(SyncedTable::of(new Pile), $groups, 1000));

    expect($members(['project:12']))->toBe(['before'])
        ->and($members(['project:13', 'company:9']))->toBe([$moved->id])
        ->and($members(['company:7']))->toEqualCanonicalizing(['before', $moved->id])
        ->and(json_decode(DB::table('sync_record_groups')->where('record_id', $moved->id)->value('groups')))->toBe(['company:7', 'project:13']);
});

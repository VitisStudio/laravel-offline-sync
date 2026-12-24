<?php

// Field merging and the record checks of protocol.md: each pushed field against its base version and its policy.

it('refuses an offline edit of a reject field that someone changed first, and keeps the other fields', function () {
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'bob', 'groups' => ['company:1']]],
		'records' => [pile(id(1), ['hours' => 6, 'notes' => 'Driven'])],
	])->users;
	$seeded = row($sync->pull($users->alice->token, cursor: 0), id(1));

	$bob = $sync->push($users->bob->token, [edit(id(1), ['hours' => [8, version($seeded, 'hours')]])]);
	$alice = $sync->push($users->alice->token, [edit(id(1), ['hours' => [7, version($seeded, 'hours')], 'notes' => ['Refusal at 28 ft', version($seeded, 'notes')]])]);

	$bobHours = $bob->data->changes[0]->fields->hours;
	expect($bobHours->outcome)->toBe('applied')
		->and($alice->status)->toBe(200)
		->and($alice->data->changes[0]->fields->hours)->toEqual((object) ['outcome' => 'rejected', 'reason' => 'field_conflict', 'server_value' => 8, 'server_version' => $bobHours->version])
		->and($alice->data->changes[0]->fields->notes->outcome)->toBe('applied');

	$now = row($sync->pull($users->alice->token, cursor: 0), id(1));
	expect($now->hours)->toBe(8)
		->and(version($now, 'hours'))->toBe($bobHours->version)
		->and($now->notes)->toBe('Refusal at 28 ft');
});

it('keeps both edits when two users change different fields of one record', function () {
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'bob', 'groups' => ['company:1']]],
		'records' => [pile(id(1), ['status' => 'planned', 'notes' => 'Driven'])],
	])->users;
	$seeded = row($sync->pull($users->alice->token, cursor: 0), id(1));

	$alice = $sync->push($users->alice->token, [edit(id(1), ['notes' => ['Refusal at 28 ft', version($seeded, 'notes')]])]);
	$bob = $sync->push($users->bob->token, [edit(id(1), ['status' => ['driven', version($seeded, 'status')]])]);

	$notes = $alice->data->changes[0]->fields->notes;
	$status = $bob->data->changes[0]->fields->status;
	expect($notes->outcome)->toBe('applied')
		->and($status->outcome)->toBe('applied')
		->and($status->version)->toBeGreaterThan($notes->version);

	$now = row($sync->pull($users->bob->token, cursor: 0), id(1));
	expect($now->notes)->toBe('Refusal at 28 ft')
		->and($now->status)->toBe('driven')
		->and(version($now, 'notes'))->toBe($notes->version)
		->and(version($now, 'status'))->toBe($status->version);
});

it('overrides a write to a server-owned field and gives the field a new version', function () {
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']]],
		'records' => [pile(id(1))],
	])->users;
	$first = $sync->pull($users->alice->token, cursor: 0);
	$seeded = row($first, id(1));

	$push = $sync->push($users->alice->token, [edit(id(1), ['approved' => [true, version($seeded, 'approved')]])]);

	$approved = $push->data->changes[0]->fields->approved;
	expect($approved->outcome)->toBe('overridden')
		->and($approved->server_value)->toBeFalse()
		->and($approved->version)->toBeGreaterThan($first->data->cursor);

	// The next pull corrects the device, which still shows its own value.
	$next = row($sync->pull($users->alice->token, cursor: $first->data->cursor), id(1));
	expect($next)->not->toBeNull()
		->and($next->approved)->toBeFalse()
		->and(version($next, 'approved'))->toBe($approved->version);
});

it('refuses an edit to a record that was deleted on the server', function () {
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'bob', 'groups' => ['company:1']]],
		'records' => [pile(id(1), ['notes' => 'Driven'])],
	])->users;
	$first = $sync->pull($users->alice->token, cursor: 0);
	$seeded = row($first, id(1));

	$delete = $sync->push($users->bob->token, [['table' => 'piles', 'id' => id(1), 'op' => 'delete']]);
	$edit = $sync->push($users->alice->token, [edit(id(1), ['notes' => ['Refusal at 28 ft', version($seeded, 'notes')]])]);

	expect($delete->data->changes[0]->outcome)->toBe('applied')
		->and($edit->status)->toBe(200)
		->and($edit->data->changes[0]->outcome)->toBe('rejected')
		->and($edit->data->changes[0]->reason)->toBe('deleted_on_server');

	$pull = $sync->pull($users->alice->token, cursor: $first->data->cursor);
	expect($pull->data->changes->piles->deleted)->toBe([id(1)])
		->and($pull->data->changes->piles->upserted)->toBe([]);

	// A delete of a record that is already deleted is applied and writes nothing.
	$again = $sync->push($users->alice->token, [['table' => 'piles', 'id' => id(1), 'op' => 'delete']]);
	expect($again->data->changes[0]->outcome)->toBe('applied')
		->and($sync->pull($users->alice->token, cursor: $pull->data->cursor)->data->changes)->toEqual(new stdClass);
});

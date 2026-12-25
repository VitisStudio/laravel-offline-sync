<?php

// A table with integer keys sends each id as its decimal digits. A device mints the ids of the
// records it creates from its own block, and the server refuses an id from anywhere else.

it('serves and merges records with integer keys, whose ids are strings on the wire', function () {
	requires('integer-keys');
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']]],
		'records' => [job(42, ['name' => 'Dig']), job(7, ['name' => 'Drive'])],
	])->users;
	$first = $sync->pull($users->alice->token, cursor: 0);
	$rows = [];

	foreach ($first->data->changes->crew_jobs->upserted as $row) {
		$rows[$row->id] = $row;
	}

	expect(array_keys($rows))->toEqualCanonicalizing(['42', '7']);

	$edit = fn (string $id) => ['table' => 'crew_jobs', 'id' => $id, 'op' => 'update', 'fields' => ['name' => ['value' => 'Dig deeper', 'base' => version($rows['42'], 'name')]]];
	$push = $sync->push($users->alice->token, [$edit('042'), $edit('42')]);

	expect($push->data->changes[0]->outcome)->toBe('rejected')
		->and($push->data->changes[0]->reason)->toBe('validation')
		->and($push->data->changes[1]->fields->name->outcome)->toBe('applied');

	$pull = $sync->pull($users->alice->token, cursor: $first->data->cursor);
	expect($pull->data->changes->crew_jobs->upserted)->toHaveCount(1)
		->and($pull->data->changes->crew_jobs->upserted[0]->id)->toBe('42')
		->and($pull->data->changes->crew_jobs->upserted[0]->name)->toBe('Dig deeper');
});

it('applies a create whose id comes from the device\'s block, and refuses one from anywhere else', function () {
	requires('integer-keys');
	$sync = server();
	$users = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'bob', 'groups' => ['company:1']]]])->users;
	$mine = $sync->registerDevice('alice', 'phone-a');
	$theirs = $sync->registerDevice('bob', 'phone-b');

	expect($theirs->device_no)->not->toBe($mine->device_no)
		->and($mine->last - $mine->first)->toBe(2 ** 24 - 1);

	$push = $sync->push($users->alice->token, [newJob($mine->first + 3, 'Minted'), newJob($theirs->first, 'Borrowed'), newJob(43, 'Office id')], device: 'phone-a');

	expect($push->data->changes[0]->message ?? null)->toBeNull()
		->and($push->data->changes[0]->fields->name->outcome)->toBe('applied')
		->and($push->data->changes[1]->reason)->toBe('validation')
		->and($push->data->changes[2]->reason)->toBe('validation');

	$pull = $sync->pull($users->bob->token, cursor: 0);
	expect(array_map(fn (object $row) => $row->id, $pull->data->changes->crew_jobs->upserted))->toBe([(string) ($mine->first + 3)]);

	// The same create from the device that does not own the id is refused too.
	$stolen = $sync->push($users->bob->token, [newJob($mine->first + 4, 'Stolen')], device: 'phone-b');
	expect($stolen->data->changes[0]->reason)->toBe('validation');
});

it('applies a create minted from the device\'s earlier block after the device registered again', function () {
	requires('integer-keys');
	requires('kept-blocks');
	$sync = server();
	$users = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'bob', 'groups' => ['company:1']]]])->users;
	$before = $sync->registerDevice('alice', 'phone-a');
	$after = $sync->registerDevice('alice', 'phone-a');
	$sync->registerDevice('bob', 'phone-a');

	expect($after->device_no)->not->toBe($before->device_no);

	// The phone signed in again while it held this create, minted from its earlier block.
	$push = $sync->push($users->alice->token, [newJob($before->first + 5, 'Offline'), newJob($after->first, 'Online')], device: 'phone-a');

	expect($push->data->changes[0]->message ?? null)->toBeNull()
		->and($push->data->changes[0]->fields->name->outcome)->toBe('applied')
		->and($push->data->changes[1]->fields->name->outcome)->toBe('applied');

	// Another user's device under the same device id never owns the earlier block.
	$stolen = $sync->push($users->bob->token, [newJob($before->first + 6, 'Stolen')], device: 'phone-a');
	expect($stolen->data->changes[0]->reason)->toBe('validation');
});

<?php

// A synced table without deleted_at deletes its rows for good. The server still tells an edit of
// a deleted record apart from an id the user never had.

it('refuses an edit to a record that was deleted for good on the server', function () {
	requires('hard-deletes');
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'bob', 'groups' => ['company:1']], ['key' => 'carol', 'groups' => ['company:2']]],
		'records' => [pile(id(1)), check(id(2), id(1), ['result' => 'pass'])],
	])->users;
	$first = $sync->pull($users->alice->token, cursor: 0);
	$seeded = null;

	foreach ($first->data->changes->pile_checks->upserted as $row) {
		$seeded = $row->id === id(2) ? $row : $seeded;
	}

	$delete = $sync->push($users->bob->token, [['table' => 'pile_checks', 'id' => id(2), 'op' => 'delete']]);
	$edit = fn (string $result) => ['table' => 'pile_checks', 'id' => id(2), 'op' => 'update', 'fields' => ['result' => ['value' => $result, 'base' => version($seeded, 'result')]]];
	$mine = $sync->push($users->alice->token, [$edit('fail')]);
	$theirs = $sync->push($users->carol->token, [$edit('retest')]);

	expect($delete->data->changes[0]->outcome)->toBe('applied')
		->and($mine->data->changes[0]->outcome)->toBe('rejected')
		->and($mine->data->changes[0]->reason)->toBe('deleted_on_server')
		->and($theirs->data->changes[0]->outcome)->toBe('rejected')
		->and($theirs->data->changes[0]->reason)->toBe('out_of_scope');

	$pull = $sync->pull($users->alice->token, cursor: $first->data->cursor);
	expect($pull->data->changes->pile_checks->deleted)->toBe([id(2)])
		->and($pull->data->changes->pile_checks->upserted)->toBe([]);

	// A delete of a record that is already deleted is applied and writes nothing.
	$again = $sync->push($users->alice->token, [['table' => 'pile_checks', 'id' => id(2), 'op' => 'delete']]);
	expect($again->data->changes[0]->outcome)->toBe('applied')
		->and($sync->pull($users->alice->token, cursor: $pull->data->cursor)->data->changes)->toEqual(new stdClass);
});

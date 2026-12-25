<?php

// Resends of protocol.md: every outcome is stored under its key, and a resend gets the stored outcome and changes nothing.

it('refuses a refused edit again when it is sent again, even after the server value moved on', function () {
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'bob', 'groups' => ['company:1']]],
		'records' => [pile(id(1), ['hours' => 6])],
	])->users;
	$seeded = row($sync->pull($users->alice->token, cursor: 0), id(1));
	$bob = $sync->push($users->bob->token, [edit(id(1), ['hours' => [8, version($seeded, 'hours')]])]);
	$offline = [edit(id(1), ['hours' => [7, version($seeded, 'hours')]])];

	$refused = $sync->push($users->alice->token, $offline);
	$resent = $sync->push($users->alice->token, $offline);
	$sync->push($users->bob->token, [edit(id(1), ['hours' => [9, $bob->data->changes[0]->fields->hours->version]])]);
	$later = $sync->push($users->alice->token, $offline);

	expect($refused->data->changes[0]->fields->hours->reason)->toBe('field_conflict')
		->and($resent->data)->toEqual($refused->data)
		->and($later->data)->toEqual($refused->data)
		->and(row($sync->pull($users->alice->token, cursor: 0), id(1))->hours)->toBe(9);
});

it('refuses a refused record again when it is sent again', function () {
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']]],
		'records' => [pile(id(1), ['notes' => 'Driven']), pile(id(2), ['company_id' => 2, 'project_id' => 2])],
	])->users;
	$seeded = row($sync->pull($users->alice->token, cursor: 0), id(1));
	$sync->push($users->alice->token, [['table' => 'piles', 'id' => id(1), 'op' => 'delete']]);
	$offline = [
		edit(id(1), ['notes' => ['Refusal at 28 ft', version($seeded, 'notes')]]),
		edit(id(2), ['notes' => ['Guessed', 1]]),
	];

	$refused = $sync->push($users->alice->token, $offline);
	$cursor = $sync->pull($users->alice->token, cursor: 0)->data->cursor;
	$resent = $sync->push($users->alice->token, $offline);

	expect(array_map(fn (object $result) => $result->reason, $refused->data->changes))->toBe(['deleted_on_server', 'out_of_scope'])
		->and($resent->data)->toEqual($refused->data)
		->and($sync->pull($users->alice->token, cursor: $cursor)->data->changes)->toEqual(new stdClass);
});

it('answers a resend after a lost response with the stored outcome, and does not overwrite a later edit', function () {
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'bob', 'groups' => ['company:1']]],
		'records' => [pile(id(1), ['notes' => 'Driven'])],
	])->users;
	$seeded = row($sync->pull($users->alice->token, cursor: 0), id(1));
	$push = [edit(id(1), ['notes' => ['Refusal at 28 ft', version($seeded, 'notes')]])];

	// The server applies alice's push, and the response never reaches her phone.
	$lost = $sync->push($users->alice->token, $push);
	$applied = $lost->data->changes[0]->fields->notes;
	$sync->push($users->bob->token, [edit(id(1), ['notes' => ['Redriven', $applied->version]])]);
	$before = $sync->pull($users->bob->token, cursor: 0);

	$resent = $sync->push($users->alice->token, $push);

	expect($applied->outcome)->toBe('applied')
		->and($resent->data)->toEqual($lost->data);

	$after = $sync->pull($users->bob->token, cursor: $before->data->cursor);
	expect($after->data->changes)->toEqual(new stdClass)
		->and($after->data->cursor)->toBe($before->data->cursor)
		->and(row($before, id(1))->notes)->toBe('Redriven');
});

it('answers a stored outcome only to the user who pushed it', function () {
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'carol', 'groups' => ['company:2']]],
		'records' => [pile(id(1), ['notes' => 'Driven']), pile(id(2), ['notes' => 'Driven'])],
	])->users;
	$pull = $sync->pull($users->alice->token, cursor: 0);
	$first = [edit(id(1), ['notes' => ['Refusal at 28 ft', version(row($pull, id(1)), 'notes')]])];
	$second = [edit(id(2), ['notes' => ['Refusal at 28 ft', version(row($pull, id(2)), 'notes')]])];

	// Carol cannot see either pile. Her refusal must not answer alice, and alice's result must not answer carol.
	$carolFirst = $sync->push($users->carol->token, $first);
	$aliceAfter = $sync->push($users->alice->token, $first);
	$aliceFirst = $sync->push($users->alice->token, $second);
	$carolAfter = $sync->push($users->carol->token, $second);

	expect($carolFirst->data->changes[0]->reason)->toBe('out_of_scope')
		->and($aliceAfter->data->changes[0]->fields->notes->outcome)->toBe('applied')
		->and($aliceFirst->data->changes[0]->fields->notes->outcome)->toBe('applied')
		->and($carolAfter->data->changes[0]->outcome)->toBe('rejected')
		->and($carolAfter->data->changes[0]->reason)->toBe('out_of_scope')
		->and($carolAfter->data->changes[0])->not->toHaveProperty('fields')
		->and(row($sync->pull($users->alice->token, cursor: 0), id(1))->notes)->toBe('Refusal at 28 ft');
});

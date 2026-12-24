<?php

// Sync groups of protocol.md: a user reads and writes only the records in their groups.

it('refuses a guessed id from another company and never writes it', function () {
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1', 'project:1']], ['key' => 'bob', 'groups' => ['company:2', 'project:2']]],
		'records' => [pile(id(2), ['company_id' => 2, 'project_id' => 2, 'notes' => 'Theirs'])],
	])->users;
	$before = row($sync->pull($users->bob->token, cursor: 0), id(2));

	$push = $sync->push($users->alice->token, [
		edit(id(2), ['notes' => ['Mine', version($before, 'notes')]]),
		['table' => 'piles', 'id' => id(3), 'op' => 'create', 'fields' => ['company_id' => ['value' => 2], 'project_id' => ['value' => 2]]],
	]);
	$create = $sync->push($users->alice->token, [['table' => 'piles', 'id' => id(2), 'op' => 'create', 'fields' => ['company_id' => ['value' => 1], 'project_id' => ['value' => 1]]]]);
	$delete = $sync->push($users->alice->token, [['table' => 'piles', 'id' => id(2), 'op' => 'delete']]);

	// The refusal is the same whether the id exists or not, and carries no value.
	$outOfScope = fn (string $id) => (object) ['table' => 'piles', 'id' => $id, 'outcome' => 'rejected', 'reason' => 'out_of_scope'];
	$withoutMessage = fn (object $result) => (object) array_diff_key((array) $result, ['message' => true]);
	expect(array_map($withoutMessage, $push->data->changes))->toEqual([$outOfScope(id(2)), $outOfScope(id(3))])
		->and($withoutMessage($create->data->changes[0]))->toEqual($outOfScope(id(2)))
		->and($withoutMessage($delete->data->changes[0]))->toEqual($outOfScope(id(2)));

	$after = $sync->pull($users->bob->token, cursor: 0);
	expect(row($after, id(2)))->toEqual($before)
		->and(row($after, id(3)))->toBeNull()
		->and($sync->pull($users->alice->token, cursor: 0)->data->changes)->toEqual(new stdClass);
});

it('reports joined and left groups, and serves only the current groups after the change', function () {
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['project:1']]],
		'records' => [pile(id(1), ['notes' => 'Driven']), pile(id(2), ['project_id' => 2])],
	])->users;
	$first = $sync->pull($users->alice->token, cursor: 0);
	expect(array_keys(array_column($first->data->changes->piles->upserted, null, 'id')))->toBe([id(1)])
		->and($first->data->groups->joined)->toContain('project:1')
		->and($first->data->groups->joined)->not->toContain('project:2');

	$sync->setGroups('alice', ['project:2']);
	$moved = $sync->pull($users->alice->token, cursor: $first->data->cursor);
	$lost = $sync->pull($users->alice->token, cursor: $first->data->cursor);

	expect($moved->data->groups)->toEqual((object) ['joined' => ['project:2'], 'left' => ['project:1']])
		->and($moved->data->changes)->toEqual(new stdClass)
		->and($moved->data->cursor)->toBeGreaterThan($first->data->cursor)
		->and($lost->data->groups)->toEqual($moved->data->groups);

	$sync->seed(['users' => [], 'records' => [pile(id(3)), pile(id(4), ['project_id' => 2])]]);
	$next = $sync->pull($users->alice->token, cursor: $moved->data->cursor);
	$push = $sync->push($users->alice->token, [edit(id(1), ['notes' => ['Refusal at 28 ft', version(row($first, id(1)), 'notes')]])]);

	expect(array_column($next->data->changes->piles->upserted, 'id'))->toBe([id(4)])
		->and($next->data->groups)->toEqual((object) ['joined' => [], 'left' => []])
		->and($push->data->changes[0]->reason)->toBe('out_of_scope');
});

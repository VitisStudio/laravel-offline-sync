<?php

// A record whose groups follow a parent row moves with the parent. A `pile_checks` row takes its
// groups from its pile, so a pile moved to another project takes its checks with it.

it('moves the children of a moved parent to the phones of its new groups', function () {
	requires('hard-deletes');
	requires('parent-groups');
	$sync = server();
	$users = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'pete', 'groups' => ['project:1']], ['key' => 'quinn', 'groups' => ['project:2']]],
		'records' => [pile(id(1)), check(id(2), id(1), ['result' => 'pass'])],
	])->users;
	$pete = $sync->pull($users->pete->token, cursor: 0);
	$quinn = $sync->pull($users->quinn->token, cursor: 0);

	$moved = $sync->push($users->alice->token, [edit(id(1), ['project_id' => [2, version(row($pete, id(1)), 'project_id')]])]);
	$peteAfter = $sync->pull($users->pete->token, cursor: $pete->data->cursor);
	$quinnAfter = $sync->pull($users->quinn->token, cursor: $quinn->data->cursor);
	$checks = fn (object $pull) => array_map(fn (object $row) => $row->id, $pull->data->changes->pile_checks->upserted ?? []);

	expect($checks($pete))->toBe([id(2)])
		->and($checks($quinn))->toBe([])
		->and($moved->data->changes[0]->fields->project_id->outcome)->toBe('applied')
		->and($peteAfter->data->changes->pile_checks->deleted)->toBe([id(2)])
		->and($checks($quinnAfter))->toBe([id(2)])
		->and($quinnAfter->data->changes->pile_checks->upserted[0]->result)->toBe('pass');
});

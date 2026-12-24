<?php

// Commands of protocol.md, run through the fixture command `pile.append_note`.

/** A `pile.append_note` command. */
function appendNote(string $id, int $seq, string $pile, string $text): array
{
	return ['id' => $id, 'seq' => $seq, 'name' => 'pile.append_note', 'payload' => ['pile_id' => $pile, 'text' => $text]];
}

it('runs the commands of one device in seq order, whatever order they arrive in', function () {
	$sync = server();
	$users = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]], 'records' => [pile(id(1), ['notes' => ''])]])->users;
	$token = $users->alice->token;

	$early = $sync->push($token, [], commands: [appendNote(id(13), 3, id(1), 'c'), appendNote(id(12), 2, id(1), 'b')]);
	$filled = $sync->push($token, [], commands: [appendNote(id(13), 3, id(1), 'c'), appendNote(id(11), 1, id(1), 'a'), appendNote(id(12), 2, id(1), 'b')]);

	expect(array_column($early->data->commands, 'status'))->toBe(['pending', 'pending'])
		->and($filled->data->commands)->toEqual([
			(object) ['id' => id(13), 'status' => 'done', 'result' => (object) ['notes' => 'abc', 'seq' => 3]],
			(object) ['id' => id(11), 'status' => 'done', 'result' => (object) ['notes' => 'a', 'seq' => 1]],
			(object) ['id' => id(12), 'status' => 'done', 'result' => (object) ['notes' => 'ab', 'seq' => 2]],
		])
		->and(row($sync->pull($token, cursor: 0), id(1))->notes)->toBe('abc');
});

it('runs a resent command id once and returns its stored status', function () {
	$sync = server();
	$users = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]], 'records' => [pile(id(1), ['notes' => ''])]])->users;
	$token = $users->alice->token;

	$first = $sync->push($token, [], commands: [appendNote(id(11), 1, id(1), 'a')]);
	$resent = $sync->push($token, [], commands: [appendNote(id(11), 1, id(1), 'a')]);
	$pull = $sync->pull($token, cursor: 0);
	$synced = array_values(array_filter($pull->data->changes->sync_commands->upserted ?? [], fn (object $row) => $row->id === id(11)));

	expect($first->data->commands)->toEqual([(object) ['id' => id(11), 'status' => 'done', 'result' => (object) ['notes' => 'a', 'seq' => 1]]])
		->and($resent->data)->toEqual($first->data)
		->and(row($pull, id(1))->notes)->toBe('a')
		->and($synced)->toHaveCount(1)
		->and($synced[0]->status)->toBe('done')
		->and($synced[0]->result)->toEqual($first->data->commands[0]->result);
});

it('refuses a command with an unknown name as validation', function () {
	$sync = server();
	$users = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]], 'records' => [pile(id(1), ['notes' => ''])]])->users;

	$push = $sync->push($users->alice->token, [], commands: [
		['id' => id(11), 'seq' => 1, 'name' => 'pile.unknown', 'payload' => new stdClass],
		appendNote(id(12), 2, id(1), 'b'),
	]);

	expect($push->data->commands[0]->status)->toBe('refused')
		->and($push->data->commands[0]->reason)->toBe('validation')
		->and($push->data->commands[1]->status)->toBe('done');
});

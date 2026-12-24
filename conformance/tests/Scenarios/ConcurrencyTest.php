<?php

use GuzzleHttp\Promise\Utils;

// The cursor never skips a change, and overlapping writers neither deadlock nor lose a write.

it('never skips a write that commits after a later write', function () {
	$sync = server();
	$users = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]]])->users;

	// The first writer writes its row and holds its transaction open.
	$first = $sync->hold(['users' => [], 'records' => [pile(id(1))]]);
	$sync->seed(['users' => [], 'records' => [pile(id(2))]]);
	$between = $sync->pull($users->alice->token, cursor: 0);
	$first->release();
	$after = $sync->pull($users->alice->token, cursor: $between->data->cursor);

	expect(array_column($between->data->changes->piles->upserted, 'id'))->toBe([id(2)])
		->and(array_column($after->data->changes->piles->upserted ?? [], 'id'))->toBe([id(1)])
		->and($after->data->cursor)->toBeGreaterThan($between->data->cursor);
});

it('settles two overlapping pushes of the same records, one write per field', function () {
	$sync = server();
	$rounds = 5;
	$records = [];
	foreach (range(1, $rounds) as $round) {
		$records[] = pile(id($round * 2 - 1), ['hours' => 1]);
		$records[] = pile(id($round * 2), ['hours' => 1]);
	}
	$users = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']], ['key' => 'bob', 'groups' => ['company:1']]], 'records' => $records])->users;
	$seeded = $sync->pull($users->alice->token, cursor: 0);

	foreach (range(1, $rounds) as $round) {
		$a = id($round * 2 - 1);
		$b = id($round * 2);
		$base = fn (string $id) => version(row($seeded, $id), 'hours');

		// The two pushes list the records in opposite orders, so a server that locks in request order deadlocks.
		[$alice, $bob] = Utils::unwrap([
			$sync->pushAsync($users->alice->token, [edit($a, ['hours' => [10, $base($a)]]), edit($b, ['hours' => [10, $base($b)]])]),
			$sync->pushAsync($users->bob->token, [edit($b, ['hours' => [20, $base($b)]]), edit($a, ['hours' => [20, $base($a)]])]),
		]);
		expect($alice->status)->toBe(200)->and($bob->status)->toBe(200);

		$results = [
			$a => [$alice->data->changes[0]->fields->hours, $bob->data->changes[1]->fields->hours],
			$b => [$alice->data->changes[1]->fields->hours, $bob->data->changes[0]->fields->hours],
		];
		$pulled = $sync->pull($users->alice->token, cursor: 0);

		foreach ($results as $id => [$fromAlice, $fromBob]) {
			[$winner, $loser, $value] = $fromAlice->outcome === 'applied' ? [$fromAlice, $fromBob, 10] : [$fromBob, $fromAlice, 20];
			expect($winner->outcome)->toBe('applied')
				->and($loser)->toEqual((object) ['outcome' => 'rejected', 'reason' => 'field_conflict', 'server_value' => $value, 'server_version' => $winner->version])
				->and(row($pulled, $id)->hours)->toBe($value)
				->and(version(row($pulled, $id), 'hours'))->toBe($winner->version);
		}
	}
});

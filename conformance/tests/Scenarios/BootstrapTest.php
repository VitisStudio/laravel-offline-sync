<?php

// Bootstrap, on-demand loading and log retention of protocol.md.

it('streams the instant rows of the requested groups and ends with the cursor and the groups', function () {
	$sync = server();
	$alice = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['company:1', 'project:1', 'project:2']]],
		'records' => [
			pile(id(1), ['project_id' => 1, 'status' => 'driven']),
			pile(id(2), ['project_id' => 2]),
			pile(id(3), ['project_id' => 3]),
			pile(id(4), ['company_id' => 2, 'project_id' => 9]),
			pile(id(5), ['project_id' => 1]) + ['deleted' => true],
			photo(id(6), id(1)),
		],
	])->users->alice;

	$all = $sync->bootstrap($alice->token);
	$pull = $sync->pull($alice->token, cursor: 0);
	$some = $sync->bootstrap($alice->token, groups: 'project:2,project:9');

	$ids = $all->data->ids('piles');
	sort($ids);
	expect($all->status)->toBe(200)
		->and($ids)->toBe([id(1), id(2), id(3)])
		->and(array_unique(array_column($all->data->rows, 'table')))->toBe(['piles'])
		->and(streamed($all->data, id(1)))->toEqual(row($pull, id(1)))
		->and($all->data->end->cursor)->toBe($pull->data->cursor)
		->and($all->data->end->groups)->toEqualCanonicalizing($pull->data->groups->joined)
		->and($all->data->end->groups)->toContain('company:1', 'project:1', 'project:2', 'public')
		->and($some->data->ids('piles'))->toBe([id(2)])
		->and($some->data->end)->toEqual($all->data->end);
});

it('brings a write that commits during a bootstrap to the next pull from the stream\'s cursor', function () {
	$sync = server();
	$alice = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]], 'records' => [pile(id(1))]])->users->alice;

	$held = $sync->hold(['users' => [], 'records' => [pile(id(2), ['status' => 'driven'])]]);
	$bootstrap = $sync->bootstrap($alice->token);
	$held->release();
	$next = $sync->pull($alice->token, cursor: $bootstrap->data->end->cursor);

	expect($bootstrap->data->ids('piles'))->toBe([id(1)])
		->and(array_column($next->data->changes->piles->upserted ?? [], 'id'))->toBe([id(2)])
		->and(row($next, id(2))->status)->toBe('driven');
});

it('loads the rows of a partial model by its index key, only in the user\'s groups', function () {
	$sync = server();
	$alice = $sync->seed([
		'users' => [['key' => 'alice', 'groups' => ['project:1']]],
		'records' => [
			pile(id(1), ['project_id' => 1]),
			pile(id(2), ['project_id' => 2]),
			photo(id(3), id(1), ['caption' => 'Before driving']),
			photo(id(4), id(1), ['caption' => 'After driving']),
			photo(id(5), id(2), ['caption' => 'Another project']),
			photo(id(6), id(1)) + ['deleted' => true],
		],
	])->users->alice;

	$mine = $sync->load($alice->token, [['table' => 'pile_photos', 'key' => 'pile_id', 'value' => id(1)]]);
	$theirs = $sync->load($alice->token, [['table' => 'pile_photos', 'key' => 'pile_id', 'value' => id(2)]]);
	$pull = $sync->pull($alice->token, cursor: 0);
	$photos = $mine->data->ids('pile_photos');
	sort($photos);
	$pulled = array_values(array_filter($pull->data->changes->pile_photos->upserted, fn (object $row) => $row->id === id(3)));

	expect($mine->status)->toBe(200)
		->and($photos)->toBe([id(3), id(4)])
		->and(streamed($mine->data, id(3)))->toEqual($pulled[0])
		->and(streamed($mine->data, id(3))->_groups)->toEqualCanonicalizing(['company:1', 'project:1'])
		->and($theirs->data->rows)->toBe([])
		->and($mine->data->end->cursor)->toBe($pull->data->cursor)
		->and($sync->load($alice->token, [['table' => 'piles']])->status)->toBe(422)
		->and($sync->load($alice->token, [['table' => 'pile_photos', 'key' => 'caption', 'value' => 'x']])->status)->toBe(422);
});

it('answers a pull whose cursor is older than the retention with a reset', function () {
	$sync = server();
	$alice = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]], 'records' => [pile(id(1))]])->users->alice;
	$stale = $sync->pull($alice->token, cursor: 0)->data->cursor;
	$sync->seed(['users' => [], 'records' => [pile(id(2))]]);
	$current = $sync->pull($alice->token, cursor: $stale)->data->cursor;

	// Every change so far is now 31 days old. Then one more is written today, and the prune runs.
	$sync->age(31);
	$sync->seed(['users' => [], 'records' => [pile(id(3))]]);
	$sync->prune();

	$reset = $sync->pull($alice->token, cursor: $stale);
	$kept = $sync->pull($alice->token, cursor: $current);
	$bootstrap = $sync->bootstrap($alice->token);
	$ids = $bootstrap->data->ids('piles');
	sort($ids);

	expect($reset->data->reset)->toBeTrue()
		->and($reset->data->changes)->toEqual(new stdClass)
		->and($kept->data->reset)->toBeFalse()
		->and(array_column($kept->data->changes->piles->upserted, 'id'))->toBe([id(3)])
		->and($ids)->toBe([id(1), id(2), id(3)])
		->and($sync->pull($alice->token, cursor: $bootstrap->data->end->cursor)->data->reset)->toBeFalse();
});

it('serves a pull from cursor 0 on a fresh server whose first version went to a group join', function () {
	$sync = server();
	$alice = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]]])->users->alice;
	$sync->pull($alice->token, cursor: 0);
	$sync->seed(['users' => [], 'records' => [pile(id(1))]]);

	$pull = $sync->pull($alice->token, cursor: 0);

	expect($pull->data->reset)->toBeFalse()
		->and(array_column($pull->data->changes->piles->upserted ?? [], 'id'))->toBe([id(1)]);
});

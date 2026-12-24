<?php

use OfflineSync\Conformance\SyncClient;

it('serves an empty pull to a user with no records', function () {
	$sync = SyncClient::fromEnvironment();
	$sync->reset();
	$token = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]]])->users->alice->token;

	$pull = $sync->pull($token, cursor: 0);

	expect($pull->status)->toBe(200)
		->and($pull->data->reset)->toBeFalse()
		->and($pull->data->changes)->toEqual(new stdClass)
		->and($pull->data->groups->left)->toBe([]);
});

it('lists a deleted record with a numeric id as a string', function () {
	$sync = server();
	$token = $sync->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]], 'records' => [[...pile('42'), 'deleted' => true]]])->users->alice->token;

	$pull = $sync->pull($token, cursor: 0);

	expect($pull->status)->toBe(200)
		->and($pull->data->changes->piles->deleted)->toBe(['42']);
});

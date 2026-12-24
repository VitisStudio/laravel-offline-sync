<?php

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as HttpResponse;
use OfflineSync\Conformance\ProtocolViolation;
use OfflineSync\Conformance\SyncClient;

/** A fake server that answers each request with the next fixed response, and records what it received. */
function fakeServer(HttpResponse ...$responses): object
{
	$fake = new class
	{
		public SyncClient $client;

		/** @var list<array{request: Psr\Http\Message\RequestInterface}> */
		public array $received = [];
	};

	$stack = HandlerStack::create(new MockHandler($responses));
	$stack->push(Middleware::history($fake->received));
	$fake->client = new SyncClient(new Client(['handler' => $stack, 'base_uri' => 'http://server.test/', 'http_errors' => false]));

	return $fake;
}

function json(int $status, string $body): HttpResponse
{
	return new HttpResponse($status, ['Content-Type' => 'application/json'], $body);
}

function example(string $name): string
{
	return file_get_contents(dirname(__DIR__, 3)."/protocol/examples/{$name}.json");
}

it('sends the pull query and the bearer token, and returns the body', function () {
	$fake = fakeServer(json(200, example('pull-response.no-changes')));

	$response = $fake->client->pull('token-1', cursor: 12);

	$request = $fake->received[0]['request'];
	expect($request->getMethod())->toBe('GET')
		->and($request->getUri()->getPath())->toBe('/sync/pull')
		->and($request->getUri()->getQuery())->toBe('cursor=12&schema=1')
		->and($request->getHeaderLine('Authorization'))->toBe('Bearer token-1')
		->and($response->status)->toBe(200)
		->and($response->data->cursor)->toBe(14)
		->and($response->data->changes)->toEqual(new stdClass);
});

it('accepts each valid protocol pull example and refuses each invalid one', function (string $name) {
	$fake = fakeServer(json(200, example($name)));

	$pull = fn () => $fake->client->pull('token-1', cursor: 0);

	str_contains($name, '.invalid-')
		? expect($pull)->toThrow(ProtocolViolation::class)
		: expect($pull()->status)->toBe(200);
})->with(array_map(
	fn (string $path) => basename($path, '.json'),
	glob(dirname(__DIR__, 3).'/protocol/examples/pull-response.*.json'),
));

it('names the offending path when a pull lists created rows separately', function () {
	$fake = fakeServer(json(200, example('pull-response.invalid-created-list')));

	expect(fn () => $fake->client->pull('token-1', cursor: 0))
		->toThrow(ProtocolViolation::class, '/changes/piles');
});

it('checks a 4xx body against error-response.json', function () {
	$valid = fakeServer(json(401, '{"message":"Unauthenticated."}'));
	$invalid = fakeServer(json(401, '{"error":"Unauthenticated."}'));

	expect($valid->client->pull('token-1', cursor: 0)->status)->toBe(401)
		->and(fn () => $invalid->client->pull('token-1', cursor: 0))->toThrow(ProtocolViolation::class);
});

it('refuses a body that is not JSON', function (HttpResponse $response) {
	$fake = fakeServer($response);

	expect(fn () => $fake->client->pull('token-1', cursor: 0))->toThrow(ProtocolViolation::class);
})->with([
	'malformed JSON' => fn () => json(200, '{"cursor":'),
	'an HTML page' => fn () => new HttpResponse(200, ['Content-Type' => 'text/html'], example('pull-response.no-changes')),
]);

it('seeds users and returns their tokens', function () {
	$fake = fakeServer(json(200, '{"users":{"alice":{"id":"1","token":"token-1"}},"version":0}'));

	$seeded = $fake->client->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]]]);

	$request = $fake->received[0]['request'];
	expect($request->getMethod())->toBe('POST')
		->and($request->getUri()->getPath())->toBe('/_sync-test/seed')
		->and(json_decode((string) $request->getBody(), true))->toBe(['users' => [['key' => 'alice', 'groups' => ['company:1']]]])
		->and($seeded->users->alice->token)->toBe('token-1');
});

it('refuses a seed response without the version', function () {
	$fake = fakeServer(json(200, '{"users":{"alice":{"id":"1","token":"token-1"}}}'));

	expect(fn () => $fake->client->seed(['users' => [['key' => 'alice', 'groups' => ['company:1']]]]))
		->toThrow(ProtocolViolation::class);
});

it('refuses to send a seed request that breaks the contract', function () {
	$fake = fakeServer();

	expect(fn () => $fake->client->seed(['users' => [['key' => 'Alice', 'groups' => ['company 1']]]]))
		->toThrow(ProtocolViolation::class)
		->and($fake->received)->toBe([]);
});

it('expects an empty 204 from reset', function (HttpResponse $response, bool $passes) {
	$fake = fakeServer($response);

	$passes
		? expect($fake->client->reset())->toBeNull()
		: expect(fn () => $fake->client->reset())->toThrow(ProtocolViolation::class);
})->with([
	'204 with no body' => [fn () => new HttpResponse(204), true],
	'200 with a body' => [fn () => json(200, '{}'), false],
]);

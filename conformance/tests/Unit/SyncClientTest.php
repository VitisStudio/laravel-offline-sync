<?php

use GuzzleHttp\Client;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as HttpResponse;
use OfflineSync\Conformance\ProtocolViolation;
use OfflineSync\Conformance\SyncClient;

/** A fake server that answers each request with the next fixed response or transfer error, and records what it received. */
function fakeServer(HttpResponse|Throwable ...$responses): object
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

it('sends a push with the schema query and checks the response', function () {
	$fake = fakeServer(json(200, example('push-response.applied')), json(200, example('push-response.invalid-unknown-reason')));
	$change = ['table' => 'piles', 'id' => '01JFZ8T3M6Q2W9D4H7K1N5R8VB', 'op' => 'update', 'fields' => ['notes' => ['value' => 'Driven', 'base' => 12]]];

	$push = $fake->client->push('token-1', [$change], cursor: 14);

	$request = $fake->received[0]['request'];
	expect($request->getMethod())->toBe('POST')
		->and((string) $request->getUri())->toBe('http://server.test/sync/push?schema=1')
		->and(json_decode((string) $request->getBody(), true))->toBe(['cursor' => 14, 'device' => 'device-1', 'changes' => [$change], 'commands' => []])
		->and($push->status)->toBe(200)
		->and(fn () => $fake->client->push('token-1', [$change]))->toThrow(ProtocolViolation::class);
});

it('refuses to send a push that breaks the protocol', function () {
	$fake = fakeServer();

	expect(fn () => $fake->client->push('token-1', [['table' => 'piles', 'id' => 'x', 'op' => 'update', 'fields' => ['notes' => ['value' => 1]]]]))
		->toThrow(ProtocolViolation::class)
		->and($fake->received)->toBe([]);
});

it('holds a seed open until the scenario releases it', function () {
	$fake = fakeServer(
		json(200, '{"users":{},"version":3}'),
		new HttpResponse(204),
		new HttpResponse(204),
	);

	$held = $fake->client->hold(['users' => []]);
	$paths = fn () => array_map(fn (array $sent) => $sent['request']->getUri()->getPath(), $fake->received);
	$beforeRelease = $paths();
	$seeded = $held->release();

	$seed = json_decode((string) $fake->received[0]['request']->getBody(), true);
	$hold = json_decode((string) $fake->received[1]['request']->getBody(), true);
	expect($beforeRelease)->toBe(['/_sync-test/seed', '/_sync-test/await'])
		->and($paths())->toBe(['/_sync-test/seed', '/_sync-test/await', '/_sync-test/release'])
		->and($seed['hold'])->toMatch('/^[a-z][a-z0-9_]*$/')
		->and($hold)->toBe(['hold' => $seed['hold']])
		->and($seeded->version)->toBe(3);
});

it('sends the await again when the server leaves it unanswered', function () {
	$fake = fakeServer(
		json(200, '{"users":{},"version":3}'),
		new NetworkTimeoutException('Operation timed out', new Request('POST', '_sync-test/await')),
		new HttpResponse(204),
		new HttpResponse(204),
	);

	$seeded = $fake->client->hold(['users' => []])->release();

	$paths = array_map(fn (array $sent) => $sent['request']->getUri()->getPath(), $fake->received);
	expect($paths)->toBe(['/_sync-test/seed', '/_sync-test/await', '/_sync-test/await', '/_sync-test/release'])
		->and((string) $fake->received[2]['request']->getBody())->toBe((string) $fake->received[1]['request']->getBody())
		->and($seeded->version)->toBe(3);
});

it('sets a seeded user\'s groups', function () {
	$fake = fakeServer(new HttpResponse(204), json(422, '{"message":"Unknown user."}'));

	$fake->client->setGroups('alice', ['project:2']);

	expect(json_decode((string) $fake->received[0]['request']->getBody(), true))->toBe(['user' => 'alice', 'groups' => ['project:2']])
		->and(fn () => $fake->client->setGroups('bob', ['project:2']))->toThrow(ProtocolViolation::class);
});

/** A protocol stream example, a JSON array of lines, as the NDJSON body a server sends. */
function ndjson(string $name): HttpResponse
{
	$lines = array_map(fn ($line) => json_encode($line), json_decode(example($name)));

	return new HttpResponse(200, ['Content-Type' => 'application/x-ndjson'], implode("\n", $lines)."\n");
}

it('accepts each valid protocol stream example and refuses each invalid one', function (string $name) {
	$fake = fakeServer(ndjson($name));
	$lines = json_decode(example($name));

	$stream = fn () => str_starts_with($name, 'load-')
		? $fake->client->load('token-1', [['table' => 'pile_photos', 'key' => 'pile_id', 'value' => 'x']])
		: $fake->client->bootstrap('token-1', 'project:12');

	str_contains($name, '.invalid-')
		? expect($stream)->toThrow(ProtocolViolation::class)
		: expect($stream()->data->end->cursor)->toBe($lines[count($lines) - 1]->cursor);
})->with(array_map(
	fn (string $path) => basename($path, '.json'),
	[...glob(dirname(__DIR__, 3).'/protocol/examples/bootstrap-response.*.json'), ...glob(dirname(__DIR__, 3).'/protocol/examples/load-response.*.json')],
));

it('sends the bootstrap query and the load body, and splits the stream into rows and the end line', function () {
	$fake = fakeServer(ndjson('bootstrap-response.joined-group'), ndjson('load-response.pile-photos'));

	$bootstrap = $fake->client->bootstrap('token-1', 'project:12');
	$load = $fake->client->load('token-1', [['table' => 'equipment']]);

	expect($fake->received[0]['request']->getUri()->getQuery())->toBe('groups=project%3A12&schema=1')
		->and((string) $fake->received[1]['request']->getBody())->toBe('{"requests":[{"table":"equipment"}]}')
		->and($bootstrap->data->ids('piles'))->toBe(['01JFZ8T3M6Q2W9D4H7K1N5R8VB'])
		->and($load->data->ids('pile_photos'))->toHaveCount(2)
		->and($load->data->end->groups)->toBe(['company:7', 'crew:3', 'project:12']);
});

it('refuses a stream with no end line, a cut last line or another content type', function (HttpResponse $response) {
	expect(fn () => fakeServer($response)->client->bootstrap('token-1'))->toThrow(ProtocolViolation::class);
})->with([
	'no end line' => [new HttpResponse(200, ['Content-Type' => 'application/x-ndjson'], '{"table":"piles","row":{"id":"a","_field_versions":{},"_groups":["g"]}}'."\n")],
	'cut last line' => [new HttpResponse(200, ['Content-Type' => 'application/x-ndjson'], '{"cursor":1,"groups":[]}')],
	'json content type' => [json(200, '{"cursor":1,"groups":[]}'."\n")],
]);

it('checks a refused load against error-response.json', function () {
	$fake = fakeServer(json(422, '{"message":"piles loads in the bootstrap."}'));

	expect($fake->client->load('token-1', [['table' => 'piles']])->status)->toBe(422);
});

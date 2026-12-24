<?php

namespace OfflineSync\Conformance;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\PromiseInterface;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Talks to the server under test over HTTP and checks every request it sends and every response it gets
 * against the protocol's JSON Schemas, so a scenario cannot forget the shape check.
 */
final readonly class SyncClient
{
	/** The schema version of the fixture app that every test build serves. */
	public const int SCHEMA_VERSION = 1;

	/** How long the server may take to answer an await or a held seed, in seconds, as conformance/README.md says. */
	private const int HOLD_SECONDS = 10;

	/** How long one await may go unanswered before the suite sends it again, in seconds. */
	private const int AWAIT_ATTEMPT_SECONDS = 1;

	public function __construct(private ClientInterface $http) {}

	public static function fromEnvironment(): self
	{
		$base = getenv('SYNC_BASE_URL');

		if ($base === false || $base === '') {
			throw new RuntimeException('Set SYNC_BASE_URL to the server under test, such as http://127.0.0.1:8000.');
		}

		return new self(new Client([
			'base_uri' => rtrim($base, '/').'/',
			'http_errors' => false,
			'timeout' => 10,
		]));
	}

	public function reset(): void
	{
		$this->expectNoContent($this->send('POST', '_sync-test/reset'), 'POST /_sync-test/reset');
	}

	/**
	 * @param array{users: list<array{key: string, groups: list<string>}>, records?: list<array{table: string, id: string, fields: array<string, mixed>, deleted?: bool}>} $seed
	 * @return object The seed response: `users.<key>.id`, `users.<key>.token` and `version`.
	 */
	public function seed(array $seed): object
	{
		return $this->seedAsync($seed)->wait();
	}

	/**
	 * Starts a seed that the server holds open before its commit, and returns once the server has written its records.
	 * Other requests run meanwhile, and the seed commits when the scenario calls `release()`.
	 *
	 * @param array{users: list<array{key: string, groups: list<string>}>, records?: list<array{table: string, id: string, fields: array<string, mixed>, deleted?: bool}>} $seed
	 */
	public function hold(array $seed): HeldSeed
	{
		$hold = 'hold_'.bin2hex(random_bytes(4));
		$seeded = $this->seedAsync([...$seed, 'hold' => $hold]);
		$this->await($hold);

		return new HeldSeed(function () use ($hold, $seeded) {
			$this->expectNoContent($this->send('POST', '_sync-test/release', body: ['hold' => $hold]), 'POST /_sync-test/release');

			return $seeded->wait();
		});
	}

	/**
	 * A server with worker processes, such as PHP's built-in server, can accept the await in the worker that is about to run
	 * the held seed, and serve it only after the seed gives up. Once the seed runs, that worker takes no new request, so an
	 * await sent again reaches another worker.
	 */
	private function await(string $hold): void
	{
		$deadline = microtime(true) + self::HOLD_SECONDS;

		while (true) {
			try {
				$response = $this->sendAsync('POST', '_sync-test/await', body: ['hold' => $hold], timeout: self::AWAIT_ATTEMPT_SECONDS)->wait();
				break;
			} catch (NetworkTimeoutException $timeout) {
				if (microtime(true) >= $deadline) {
					throw $timeout;
				}
			}
		}

		$this->expectNoContent($response, 'POST /_sync-test/await');
	}

	/**
	 * Sets the groups that the test build's group resolver returns for a seeded user from now on.
	 *
	 * @param list<string> $groups
	 */
	public function setGroups(string $user, array $groups): void
	{
		$body = ['user' => $user, 'groups' => $groups];
		self::assertMatches('conformance/schemas/groups-request.json', json_decode(json_encode($body)), 'The groups request');
		$this->expectNoContent($this->send('POST', '_sync-test/groups', body: $body), 'POST /_sync-test/groups');
	}

	public function pull(string $token, int $cursor, int $schema = self::SCHEMA_VERSION): Response
	{
		$query = ['cursor' => (string) $cursor, 'schema' => (string) $schema];
		self::assertMatches('protocol/schemas/pull-request.json', (object) $query, 'The pull request');

		return $this->send('GET', 'sync/pull', $query, token: $token, schema: 'protocol/schemas/pull-response.json');
	}

	/**
	 * @param list<array<string, mixed>> $changes
	 * @param list<array<string, mixed>> $commands
	 */
	public function push(string $token, array $changes, int $cursor = 0, string $device = 'device-1', array $commands = [], int $schema = self::SCHEMA_VERSION): Response
	{
		return $this->pushAsync($token, $changes, $cursor, $device, $commands, $schema)->wait();
	}

	/**
	 * A push that runs alongside others until the scenario waits on it.
	 *
	 * @param list<array<string, mixed>> $changes
	 * @param list<array<string, mixed>> $commands
	 * @return PromiseInterface<Response>
	 */
	public function pushAsync(string $token, array $changes, int $cursor = 0, string $device = 'device-1', array $commands = [], int $schema = self::SCHEMA_VERSION): PromiseInterface
	{
		$body = ['cursor' => $cursor, 'device' => $device, 'changes' => $changes, 'commands' => $commands];
		self::assertMatches('protocol/schemas/push-request.json', json_decode(json_encode($body)), 'The push request');

		return $this->sendAsync('POST', 'sync/push', ['schema' => (string) $schema], $body, $token, 'protocol/schemas/push-response.json');
	}

	/** @return PromiseInterface<object> */
	private function seedAsync(array $seed): PromiseInterface
	{
		self::assertMatches('conformance/schemas/seed-request.json', json_decode(json_encode($seed)), 'The seed request');

		return $this->sendAsync('POST', '_sync-test/seed', body: $seed, schema: 'conformance/schemas/seed-response.json')
			->then(function (Response $response) {
				if ($response->status !== 200) {
					throw new ProtocolViolation("POST /_sync-test/seed answered {$response->status}, expected 200.");
				}

				return $response->data;
			});
	}

	private function expectNoContent(Response $response, string $route): void
	{
		if ($response->status !== 204) {
			throw new ProtocolViolation("{$route} answered {$response->status}, expected 204.");
		}
	}

	/**
	 * @param array<string, string> $query
	 * @param array<string, mixed>|null $body
	 * @param string|null $schema The schema of a 2xx body. A 4xx or 5xx body must match `error-response.json`.
	 */
	private function send(string $method, string $path, array $query = [], ?array $body = null, ?string $token = null, ?string $schema = null): Response
	{
		return $this->sendAsync($method, $path, $query, $body, $token, $schema)->wait();
	}

	/**
	 * @param array<string, string> $query
	 * @param array<string, mixed>|null $body
	 * @param int|null $timeout Seconds, in place of the client's own timeout.
	 * @return PromiseInterface<Response>
	 */
	private function sendAsync(string $method, string $path, array $query = [], ?array $body = null, ?string $token = null, ?string $schema = null, ?int $timeout = null): PromiseInterface
	{
		$options = ['query' => $query, 'headers' => ['Accept' => 'application/json']];
		if ($timeout !== null) {
			$options['timeout'] = $timeout;
		}
		if ($token !== null) {
			$options['headers']['Authorization'] = "Bearer {$token}";
		}
		if ($body !== null) {
			$options['json'] = $body;
		}

		return $this->http->requestAsync($method, $path, $options)
			->then(fn ($raw) => $this->check($raw, "{$method} /{$path}", $schema));
	}

	private function check(ResponseInterface $raw, string $route, ?string $schema): Response
	{
		$status = $raw->getStatusCode();
		$text = (string) $raw->getBody();
		$label = "The {$route} response ({$status})";

		if ($status === 204) {
			if ($text !== '') {
				throw new ProtocolViolation("{$label} has a body.");
			}

			return new Response($status, null);
		}

		$type = $raw->getHeaderLine('Content-Type');
		if (! str_starts_with($type, 'application/json')) {
			throw new ProtocolViolation("{$label} has Content-Type '{$type}', expected application/json.");
		}

		try {
			$data = json_decode($text, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException $error) {
			throw new ProtocolViolation("{$label} is not JSON: {$error->getMessage()}");
		}

		$schema = $status >= 400 ? 'protocol/schemas/error-response.json' : $schema;
		if ($schema === null) {
			throw new ProtocolViolation("{$label} has a body, and none is expected.");
		}
		self::assertMatches($schema, $data, $label);

		return new Response($status, $data);
	}

	private static function assertMatches(string $schema, mixed $document, string $label): void
	{
		$errors = Schemas::errors($schema, $document);

		if ($errors !== []) {
			throw new ProtocolViolation("{$label} does not match {$schema}:\n  ".implode("\n  ", $errors));
		}
	}
}

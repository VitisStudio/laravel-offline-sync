<?php

namespace OfflineSync\Conformance;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use JsonException;
use RuntimeException;

/**
 * Talks to the server under test over HTTP and checks every request it sends and every response it gets
 * against the protocol's JSON Schemas, so a scenario cannot forget the shape check.
 */
final readonly class SyncClient
{
	/** The schema version of the fixture app that every test build serves. */
	public const int SCHEMA_VERSION = 1;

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
		$response = $this->send('POST', '_sync-test/reset');

		if ($response->status !== 204) {
			throw new ProtocolViolation("POST /_sync-test/reset answered {$response->status}, expected 204.");
		}
	}

	/**
	 * @param array{users: list<array{key: string, groups: list<string>}>, records?: list<array{table: string, id: string, fields: array<string, mixed>, deleted?: bool}>} $seed
	 * @return object The seed response: `users.<key>.id`, `users.<key>.token` and `version`.
	 */
	public function seed(array $seed): object
	{
		self::assertMatches('conformance/schemas/seed-request.json', json_decode(json_encode($seed)), 'The seed request');
		$response = $this->send('POST', '_sync-test/seed', body: $seed, schema: 'conformance/schemas/seed-response.json');

		if ($response->status !== 200) {
			throw new ProtocolViolation("POST /_sync-test/seed answered {$response->status}, expected 200.");
		}

		return $response->data;
	}

	public function pull(string $token, int $cursor, int $schema = self::SCHEMA_VERSION): Response
	{
		$query = ['cursor' => (string) $cursor, 'schema' => (string) $schema];
		self::assertMatches('protocol/schemas/pull-request.json', (object) $query, 'The pull request');

		return $this->send('GET', 'sync/pull', $query, token: $token, schema: 'protocol/schemas/pull-response.json');
	}

	/**
	 * @param array<string, string> $query
	 * @param array<string, mixed>|null $body
	 * @param string|null $schema The schema of a 2xx body. A 4xx or 5xx body must match `error-response.json`.
	 */
	private function send(string $method, string $path, array $query = [], ?array $body = null, ?string $token = null, ?string $schema = null): Response
	{
		$options = ['query' => $query, 'headers' => ['Accept' => 'application/json']];
		if ($token !== null) {
			$options['headers']['Authorization'] = "Bearer {$token}";
		}
		if ($body !== null) {
			$options['json'] = $body;
		}

		$raw = $this->http->request($method, $path, $options);
		$status = $raw->getStatusCode();
		$text = (string) $raw->getBody();
		$label = "The {$method} /{$path} response ({$status})";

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

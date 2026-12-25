<?php

use OfflineSync\Conformance\Response;
use OfflineSync\Conformance\Stream;
use OfflineSync\Conformance\SyncClient;

/** A client for the server under test, which it resets to its empty state. */
function server(): SyncClient
{
	$sync = SyncClient::fromEnvironment();
	$sync->reset();

	return $sync;
}

/**
 * A seed record of the `piles` fixture table, in company 1 and project 1 unless the fields say otherwise.
 *
 * @param array<string, mixed> $fields
 * @return array{table: string, id: string, fields: array<string, mixed>}
 */
function pile(string $id, array $fields = []): array
{
	return ['table' => 'piles', 'id' => $id, 'fields' => ['company_id' => 1, 'project_id' => 1, ...$fields]];
}

/**
 * An `update` change of a pile. Each field maps to `[value, base]`.
 *
 * @param array<string, array{mixed, int}> $fields
 * @return array<string, mixed>
 */
function edit(string $id, array $fields): array
{
	return ['table' => 'piles', 'id' => $id, 'op' => 'update', 'fields' => array_map(fn (array $field) => ['value' => $field[0], 'base' => $field[1]], $fields)];
}

/** The pile with this id in a pull's `upserted` list, or null. */
function row(Response $pull, string $id): ?object
{
	foreach ($pull->data->changes->piles->upserted ?? [] as $row) {
		if ($row->id === $id) {
			return $row;
		}
	}

	return null;
}

/** The version that last wrote a field of a pulled row. */
function version(object $row, string $field): int
{
	return $row->_field_versions->{$field} ?? 0;
}

/** A record id. The fixture's ids are ULIDs, so every id has 26 characters. */
function id(int $n): string
{
	return sprintf('01JFZ8T3M6Q2W9D4H7K1N%05d', $n);
}

/**
 * A seed record of the `pile_photos` fixture table, a photo of the pile with this id.
 *
 * @param array<string, mixed> $fields
 * @return array{table: string, id: string, fields: array<string, mixed>}
 */
function photo(string $id, string $pileId, array $fields = []): array
{
	return ['table' => 'pile_photos', 'id' => $id, 'fields' => ['pile_id' => $pileId, ...$fields]];
}

/** The row with this id in a stream, or null. */
function streamed(Stream $stream, string $id): ?object
{
	foreach ($stream->rows as $line) {
		if ($line->row->id === $id) {
			return $line->row;
		}
	}

	return null;
}

/** Skips the scenario on a server whose `SYNC_WITHOUT` lists the feature, which it does not have yet. */
function requires(string $feature): void
{
	if (in_array($feature, explode(',', (string) getenv('SYNC_WITHOUT')), true)) {
		test()->markTestSkipped("The server under test has no {$feature} yet.");
	}
}

/**
 * A seed record of the `pile_checks` fixture table, a check of the pile with this id. The table has no `deleted_at`.
 *
 * @param array<string, mixed> $fields
 * @return array{table: string, id: string, fields: array<string, mixed>}
 */
function check(string $id, string $pileId, array $fields = []): array
{
	return ['table' => 'pile_checks', 'id' => $id, 'fields' => ['pile_id' => $pileId, ...$fields]];
}

/**
 * A seed record of the `crew_jobs` fixture table, which has integer keys, in company 1 unless the fields say otherwise.
 *
 * @param array<string, mixed> $fields
 * @return array{table: string, id: string, fields: array<string, mixed>}
 */
function job(int|string $id, array $fields = []): array
{
	return ['table' => 'crew_jobs', 'id' => (string) $id, 'fields' => ['company_id' => 1, ...$fields]];
}

/**
 * A `create` change of a crew job.
 *
 * @return array<string, mixed>
 */
function newJob(int|string $id, string $name): array
{
	return ['table' => 'crew_jobs', 'id' => (string) $id, 'op' => 'create', 'fields' => ['company_id' => ['value' => 1], 'name' => ['value' => $name]]];
}

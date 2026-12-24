<?php

namespace VitisStudio\OfflineSync\Load;

use VitisStudio\OfflineSync\Enums\LoadStrategy;
use VitisStudio\OfflineSync\Pull\SyncModel;
use VitisStudio\OfflineSync\Pull\SyncModels;

/** One entry of a load's `requests`: a model, and the index key and value to match, or none for all its rows. */
final readonly class LoadRequest
{
    private function __construct(
        public SyncModel $model,
        public ?string $key,
        public string|int|null $value,
    ) {}

    /**
     * Checks the whole body before any row streams, so a refusal is a 422 and never a cut stream.
     *
     * @return list<self>
     *
     * @throws InvalidLoad
     */
    public static function parse(mixed $body, SyncModels $models): array
    {
        $requests = is_array($body) ? $body['requests'] ?? null : null;

        if (! is_array($requests) || $requests === [] || ! array_is_list($requests) || array_diff(array_keys($body), ['requests']) !== []) {
            throw new InvalidLoad('The body must be {"requests": [...]} with at least one request.');
        }

        return array_map(fn (mixed $request) => self::one($request, $models), $requests);
    }

    private static function one(mixed $request, SyncModels $models): self
    {
        $fields = is_array($request) ? array_keys($request) : [];
        sort($fields);

        if (! is_string($request['table'] ?? null) || ! in_array($fields, [['table'], ['key', 'table', 'value']], true)
            || (isset($request['key']) && (! is_string($request['key']) || preg_match('/^[a-z][a-z0-9_]*$/', $request['key']) !== 1 || ! (is_string($request['value']) || is_int($request['value']))))) {
            throw new InvalidLoad('Each request is {"table"} or {"table", "key", "value"}, with a string or integer value.');
        }

        $table = $request['table'];
        $model = $models->find($table) ?? throw new InvalidLoad("{$table} is not a synced table.");
        $load = $model->load();
        $key = $request['key'] ?? null;

        if ($load->strategy === LoadStrategy::Instant) {
            throw new InvalidLoad("{$table} loads in the bootstrap, not through a load.");
        }

        if ($key === null && $load->strategy !== LoadStrategy::Lazy) {
            throw new InvalidLoad("{$table} loads only by an index key: ".implode(', ', $load->keys).'.');
        }

        if ($key !== null && ! in_array($key, $load->keys, true)) {
            throw new InvalidLoad("{$table} declares no index key {$key}.");
        }

        return new self($model, $key, $request['value'] ?? null);
    }
}

<?php

namespace VitisStudio\OfflineSync\Push;

use stdClass;
use VitisStudio\OfflineSync\Commands\PushedCommand;
use VitisStudio\OfflineSync\Enums\ChangeOperation;

/**
 * A push body, parsed at the boundary against protocol/schemas/push-request.json. Anything that
 * does not match throws InvalidPush, so the core only ever sees a well-formed push.
 */
final readonly class PushRequest
{
    /** The largest version a JSON integer holds exactly, 2^53 - 1. */
    private const int MAX_VERSION = 9007199254740991;

    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * @param  list<PushedChange>  $changes
     * @param  list<PushedCommand>  $commands
     */
    public function __construct(
        public int $cursor,
        public string $device,
        public array $changes,
        public array $commands,
    ) {}

    public static function parse(string $body): self
    {
        $push = json_decode($body, false, 512, JSON_BIGINT_AS_STRING);

        if (json_last_error() !== JSON_ERROR_NONE || ! $push instanceof stdClass) {
            throw new InvalidPush('The push body must be a JSON object.');
        }

        self::keys($push, ['cursor', 'device', 'changes', 'commands'], ['cursor', 'device', 'changes', 'commands'], 'The push');

        if (! self::isVersion($push->cursor)) {
            throw new InvalidPush('cursor must be a version.');
        }

        if (! is_string($push->device) || $push->device === '' || mb_strlen($push->device) > 255) {
            throw new InvalidPush('device must be a string of 1 to 255 characters.');
        }

        if (! is_array($push->changes) || ! is_array($push->commands)) {
            throw new InvalidPush('changes and commands must be arrays.');
        }

        $changes = [];

        foreach ($push->changes as $i => $change) {
            $parsed = self::change($change, "changes[{$i}]");
            $key = json_encode([$parsed->table, $parsed->id]);

            if (isset($changes[$key])) {
                throw new InvalidPush("changes[{$i}]: a push holds at most one change for each table and id.");
            }

            $changes[$key] = $parsed;
        }

        return new self($push->cursor, $push->device, array_values($changes), array_map(self::command(...), $push->commands, array_keys($push->commands)));
    }

    private static function change(mixed $change, string $at): PushedChange
    {
        if (! $change instanceof stdClass) {
            throw new InvalidPush("{$at} must be an object.");
        }

        $op = is_string($change->op ?? null) ? ChangeOperation::tryFrom($change->op) : null;

        if ($op === null) {
            throw new InvalidPush("{$at}.op must be create, update or delete.");
        }

        $required = $op === ChangeOperation::Delete ? ['table', 'id', 'op'] : ['table', 'id', 'op', 'fields'];
        self::keys($change, $required, $required, $at);

        if (! is_string($change->table) || preg_match('/^[a-z][a-z0-9_]*$/', $change->table) !== 1) {
            throw new InvalidPush("{$at}.table must be a table name.");
        }

        if (! self::isRecordId($change->id)) {
            throw new InvalidPush("{$at}.id must be a string of 1 to 255 characters.");
        }

        if ($op === ChangeOperation::Delete) {
            return new PushedChange($change->table, $change->id, $op, [], null);
        }

        if (! $change->fields instanceof stdClass || (array) $change->fields === []) {
            throw new InvalidPush("{$at}.fields must be an object with at least one field.");
        }

        $fields = [];

        foreach ((array) $change->fields as $name => $field) {
            $name = (string) $name;
            $fieldAt = "{$at}.fields.{$name}";

            if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
                throw new InvalidPush("{$fieldAt}: a field name is lowercase ASCII.");
            }

            if (! $field instanceof stdClass) {
                throw new InvalidPush("{$fieldAt} must be an object.");
            }

            $keys = $op === ChangeOperation::Update ? ['value', 'base'] : ['value'];
            self::keys($field, $keys, $keys, $fieldAt);

            if ($op === ChangeOperation::Update && ! self::isVersion($field->base)) {
                throw new InvalidPush("{$fieldAt}.base must be a version.");
            }

            $fields[$name] = new PushedField(
                json_decode(json_encode($field->value, self::JSON), true, 512, JSON_BIGINT_AS_STRING),
                $field->base ?? null,
                self::hash($field->value),
            );
        }

        return new PushedChange($change->table, $change->id, $op, $fields, self::hash($change->fields));
    }

    private static function command(mixed $command, int $i): PushedCommand
    {
        $at = "commands[{$i}]";

        if (! $command instanceof stdClass) {
            throw new InvalidPush("{$at} must be an object.");
        }

        self::keys($command, ['id', 'seq', 'name', 'payload'], ['id', 'seq', 'name', 'payload'], $at);

        if (! self::isRecordId($command->id) || ! is_int($command->seq) || $command->seq < 1
            || ! is_string($command->name) || preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/', $command->name) !== 1
            || ! $command->payload instanceof stdClass) {
            throw new InvalidPush("{$at} must have a string id, a positive integer seq, a dotted lowercase name and an object payload.");
        }

        return new PushedCommand($command->id, $command->seq, $command->name, json_encode($command->payload, self::JSON));
    }

    /**
     * @param  list<string>  $required
     * @param  list<string>  $allowed
     */
    private static function keys(stdClass $object, array $required, array $allowed, string $at): void
    {
        $keys = array_map('strval', array_keys((array) $object));

        if ($missing = array_diff($required, $keys)) {
            throw new InvalidPush("{$at} is missing ".implode(', ', $missing).'.');
        }

        if ($unknown = array_diff($keys, $allowed)) {
            throw new InvalidPush("{$at} has unknown keys: ".implode(', ', $unknown).'.');
        }
    }

    private static function isVersion(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= self::MAX_VERSION;
    }

    private static function isRecordId(mixed $value): bool
    {
        return is_string($value) && $value !== '' && mb_strlen($value) <= 255;
    }

    /** The lowercase hex SHA-256 of the value as JSON, with object keys sorted and no whitespace. */
    private static function hash(mixed $value): string
    {
        return hash('sha256', self::canonical($value));
    }

    private static function canonical(mixed $value): string
    {
        if ($value instanceof stdClass) {
            $members = [];

            foreach ((array) $value as $key => $member) {
                $members[(string) $key] = self::canonical($member);
            }

            ksort($members, SORT_STRING);

            return '{'.implode(',', array_map(fn (string $key) => json_encode($key, self::JSON).':'.$members[$key], array_keys($members))).'}';
        }

        if (is_array($value)) {
            return '['.implode(',', array_map(self::canonical(...), $value)).']';
        }

        return json_encode($value, self::JSON);
    }
}

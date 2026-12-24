<?php

namespace VitisStudio\OfflineSync\Drivers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use ReflectionProperty;
use VitisStudio\OfflineSync\Concerns\Syncable;

/** What a driver needs to log one synced table, read from its model's `$sync` and `$syncGroups`. */
final readonly class SyncedTable
{
    /**
     * @param  ?string  $deletedAt  the soft delete column, null for a model that deletes rows for good
     * @param  list<string>  $fields
     * @param  array<int|string, string>  $groups  the model's `$syncGroups`, as declared
     */
    public function __construct(
        public string $table,
        public string $key,
        public ?string $deletedAt,
        public array $fields,
        public array $groups,
    ) {}

    public static function of(Model $model): self
    {
        if (! in_array(Syncable::class, class_uses_recursive($model))) {
            throw new LogicException($model::class.' does not use '.Syncable::class.'.');
        }

        $groups = property_exists($model, 'syncGroups') ? (new ReflectionProperty($model, 'syncGroups'))->getValue($model) : null;

        if (! is_array($groups) || $groups === [] || array_filter($groups, fn ($value) => ! is_string($value) || $value === '') !== []) {
            throw new LogicException($model::class.' must declare protected array $syncGroups, mapping each group name to a column or a SQL expression over NEW.');
        }

        $deletedAt = in_array(SoftDeletes::class, class_uses_recursive($model)) ? $model->getDeletedAtColumn() : null;

        return new self($model->getTable(), $model->getKeyName(), $deletedAt, array_keys($model->syncFields()), $groups);
    }

    /** Whether a `$syncGroups` value names a column of the row rather than a SQL expression. */
    public static function isColumn(string $value): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value) === 1;
    }
}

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
     * @param  ?string  $deletedAt  the soft delete column, null for a model that deletes rows for good or syncs the column as a field
     * @param  list<string>  $fields
     * @param  array<int|string, string|array{string, string, string}>  $groups  the model's `$syncGroups`, as declared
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

        if (! is_array($groups) || $groups === [] || array_filter($groups, fn ($value, $name) => ! self::isGroup($value, $name), ARRAY_FILTER_USE_BOTH) !== []) {
            throw new LogicException($model::class.' must declare protected array $syncGroups, mapping each group name to a column, a SQL expression over NEW, or [parent table, foreign key, parent column].');
        }

        $deletedAt = in_array(SoftDeletes::class, class_uses_recursive($model)) ? $model->getDeletedAtColumn() : null;

        // A model that lists its deleted-at column in `$sync` syncs it as a field, so its soft-deleted rows stay rows.
        if ($deletedAt !== null && array_key_exists($deletedAt, $model->syncFields())) {
            $deletedAt = null;
        }

        return new self($model->getTable(), $model->getKeyName(), $deletedAt, array_keys($model->syncFields()), $groups);
    }

    /** Whether a `$syncGroups` value names a column of the row rather than a SQL expression. */
    public static function isColumn(string|array $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value) === 1;
    }

    /**
     * The parent rows that groups follow, by the foreign key that points at each, with the parent
     * columns the groups read. A change to one of those columns logs the children again.
     *
     * @return array<string, array{table: string, columns: list<string>}>
     */
    public function parents(): array
    {
        $parents = [];

        foreach ($this->groups as $value) {
            if (is_array($value)) {
                [$parent, $foreignKey, $column] = $value;
                $parents[$foreignKey]['table'] = $parent;
                $parents[$foreignKey]['columns'][] = $column;
            }
        }

        return array_map(fn (array $parent) => ['table' => $parent['table'], 'columns' => array_values(array_unique($parent['columns']))], $parents);
    }

    /** A literal group, a column, a SQL expression, or a named group that follows a parent row. */
    private static function isGroup(mixed $value, int|string $name): bool
    {
        if (is_array($value)) {
            return is_string($name) && array_is_list($value) && count($value) === 3
                && array_filter($value, fn ($part) => ! self::isColumn($part)) === [];
        }

        return is_string($value) && $value !== '';
    }
}

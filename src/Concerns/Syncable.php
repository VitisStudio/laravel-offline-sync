<?php

namespace VitisStudio\OfflineSync\Concerns;

use LogicException;
use ReflectionProperty;
use VitisStudio\OfflineSync\Drivers\SyncedTable;
use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/**
 * Makes a model synced. The model declares `protected array $sync`, mapping each synced field
 * to a FieldPolicy case, and `protected array $syncGroups`, which `make:sync-fields` compiles
 * into the table's trigger. The trigger logs every write to the table, however it is made.
 * A group written `'job' => ['days', 'day_id', 'job_id']` reads `job_id` from the `days` row
 * whose `id` is `day_id`, and the row moves with its parent when that column changes.
 * A model that also uses SoftDeletes syncs its soft deletes, and any other model its hard deletes.
 * A model that lists its deleted-at column in `$sync` syncs that column as a field instead, so
 * its soft-deleted rows stay rows on every device.
 */
trait Syncable
{
    public static function bootSyncable(): void
    {
        $sync = property_exists(static::class, 'sync') ? (new ReflectionProperty(static::class, 'sync'))->getDefaultValue() : null;

        if (! is_array($sync) || array_filter($sync, fn ($policy) => ! $policy instanceof FieldPolicy) !== []) {
            throw new LogicException(static::class.' must declare protected array $sync, mapping each synced field to a FieldPolicy case.');
        }

        // A restore and a force delete fire these too. The trigger has logged the write already;
        // this only tells a driver that numbers writes after their commit to do so.
        static::saved(fn (self $model) => OfflineSync::written($model->getConnectionName()));
        static::deleted(fn (self $model) => OfflineSync::written($model->getConnectionName()));
    }

    /** @return array<string, FieldPolicy> */
    public function syncFields(): array
    {
        return $this->sync;
    }

    /**
     * The sync groups of this row as stored, such as ['company:7', 'project:12'], computed the
     * way the table's trigger computes them.
     *
     * @return list<string>
     */
    public function syncGroups(): array
    {
        return OfflineSync::driver($this->getConnectionName())->rowGroups(SyncedTable::of($this), $this->getKey());
    }
}

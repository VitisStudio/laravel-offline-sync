<?php

namespace VitisStudio\OfflineSync\Concerns;

use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use ReflectionProperty;
use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Observers\SyncableObserver;

/**
 * Makes a model synced. The model declares `protected array $sync`, mapping each synced field
 * to a FieldPolicy case, and its sync groups in syncGroups().
 */
trait Syncable
{
    use SoftDeletes;

    /**
     * The sync groups of this row, such as ['company:7', 'project:12']. Read only the row's own
     * columns, because a moved row's old groups come from its original attributes.
     *
     * @return list<string>
     */
    abstract public function syncGroups(): array;

    public static function bootSyncable(): void
    {
        $sync = property_exists(static::class, 'sync') ? (new ReflectionProperty(static::class, 'sync'))->getDefaultValue() : null;

        if (! is_array($sync) || array_filter($sync, fn ($policy) => ! $policy instanceof FieldPolicy) !== []) {
            throw new LogicException(static::class.' must declare protected array $sync, mapping each synced field to a FieldPolicy case.');
        }

        static::whenBooted(fn () => static::observe(SyncableObserver::class));
    }

    /** @return array<string, FieldPolicy> */
    public function syncFields(): array
    {
        return $this->sync;
    }

    /**
     * Saves under the sync lock, so the row and its log entry commit together and in version order.
     *
     * @return bool
     */
    public function save(array $options = [])
    {
        return OfflineSync::transaction(fn () => parent::save($options), $this->getConnectionName());
    }

    /** @return bool|null */
    public function delete()
    {
        return OfflineSync::transaction(fn () => parent::delete(), $this->getConnectionName());
    }
}

<?php

namespace VitisStudio\OfflineSync\Observers;

use Illuminate\Database\Eloquent\Model;
use VitisStudio\OfflineSync\Enums\ChangeOperation;
use VitisStudio\OfflineSync\Facades\OfflineSync;

/** Logs the app's own writes to a Syncable model. */
class SyncableObserver
{
    public function created(Model $model): void
    {
        OfflineSync::record($model, ChangeOperation::Create, array_keys($model->syncFields()), $model->syncGroups());
    }

    /** A row that moves group logs its old groups too, so clients that held it learn it left. */
    public function updated(Model $model): void
    {
        $before = (clone $model)->setRawAttributes($model->getRawOriginal());
        $fields = array_intersect(array_keys($model->syncFields()), array_keys($model->getChanges()));

        OfflineSync::record($model, ChangeOperation::Update, array_values($fields), [...$model->syncGroups(), ...$before->syncGroups()]);
    }

    /** Fires for a soft delete, the protocol's record of a deletion, and for a force delete. */
    public function deleted(Model $model): void
    {
        OfflineSync::record($model, ChangeOperation::Delete, [], $model->syncGroups());
    }
}

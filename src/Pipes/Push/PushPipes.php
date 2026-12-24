<?php

namespace VitisStudio\OfflineSync\Pipes\Push;

use Illuminate\Pipeline\Pipeline;
use LogicException;
use VitisStudio\OfflineSync\Pull\SyncModel;

/** Runs the global push pipes, then the model's own, over one pushed record. */
final class PushPipes
{
    /**
     * Fails closed: a model that no push pipe covers refuses every write, so an app that forgot
     * its authorization never accepts a write it did not mean to.
     */
    public function run(SyncModel $model, PushRecord $record): PushRecord|PushRefusal
    {
        $pipes = [...config('offline-sync.pipes.push', []), ...$model->pushPipes];

        if ($pipes === []) {
            return $record->refuse("No push pipe authorizes writes to {$model->table()}.");
        }

        $pushed = array_keys($record->values);
        $result = app(Pipeline::class)->send($record)->through($pipes)->then(fn (PushRecord $record) => $record);

        if ($result instanceof PushRecord && array_keys($result->values) !== $pushed) {
            throw new LogicException('A push pipe may change a pushed value, but not add or remove a field.');
        }

        return $result instanceof PushRecord || $result instanceof PushRefusal
            ? $result
            : throw new LogicException('A push pipe returns $next($record) or $record->refuse(), not '.get_debug_type($result).'.');
    }
}

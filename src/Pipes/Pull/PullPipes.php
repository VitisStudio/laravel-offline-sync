<?php

namespace VitisStudio\OfflineSync\Pipes\Pull;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pipeline\Pipeline;
use VitisStudio\OfflineSync\Pull\SyncModel;

/** Runs the global pull pipes, then the model's own, over the query that loads its rows. */
final class PullPipes
{
    public function scope(Authenticatable $user, SyncModel $model, Builder $query): Builder
    {
        $pipes = [...config('offline-sync.pipes.pull', []), ...$model->pullPipes];

        return app(Pipeline::class)->send(new PullQuery($user, $model->class, $query))
            ->through($pipes)
            ->then(fn (PullQuery $pull) => $pull->query);
    }
}

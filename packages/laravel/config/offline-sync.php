<?php

return [

    /*
    | Each synced model, keyed by class, with the pipes that run for that model only.
    | 'pull' pipes narrow what a user sees. 'push' pipes run once for each pushed record.
    | A model with no push pipe refuses every write to it.
    |
    | App\Models\Pile::class => ['pull' => [], 'push' => [App\Sync\OwnsPile::class]],
    */
    'models' => [],

    /*
    | Pipes that run for every model, before the model's own pipes.
    */
    'pipes' => [
        'pull' => [],
        'push' => [],
    ],

    /*
    | Days to keep sync_changes rows. A client whose cursor is older resets.
    */
    'retention_days' => (int) env('OFFLINE_SYNC_RETENTION_DAYS', 30),

];

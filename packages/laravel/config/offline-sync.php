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

    /*
    | The advisory lock that every write to synced data takes first. protocol.md fixes
    | the key, the ASCII bytes of "offsync!" as a signed 64-bit integer, so that every
    | server on one database queues behind the same lock. Do not change it.
    */
    'lock_key' => 8027216031979037473,

];

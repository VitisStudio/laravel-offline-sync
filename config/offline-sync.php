<?php

return [

    /*
    | Whether this app is a sync server. Set it to false in a client app that requires this package
    | only for the model declarations: the package then adds no routes, migrations or commands.
    */
    'server' => (bool) env('OFFLINE_SYNC_SERVER', true),

    /*
    | Each synced model, keyed by class, with the pipes that run for that model only.
    | 'pull' pipes narrow what a user sees. 'push' pipes run once for each pushed record.
    | A model with no push pipe refuses every write to it. Run sync:check after a change here.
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
    | Each command a device may send, by name, mapped to the app's class that implements
    | VitisStudio\OfflineSync\Commands\SyncCommand. A command with any other name is refused.
    |
    | 'crew.punch' => App\Sync\PunchCrew::class,
    */
    'commands' => [],

    /*
    | The app's class that implements VitisStudio\OfflineSync\Groups\SyncGroupResolver,
    | which returns the sync groups each user may see. With none, every pull fails.
    */
    'resolver' => null,

    /*
    | The schema version of the app's synced models. A request for any other version gets 409.
    */
    'schema' => 1,

    /*
    | Where the sync routes live and the middleware that authenticates them, such as auth:sanctum.
    */
    'route' => [
        'prefix' => 'sync',
        'middleware' => ['auth'],
    ],

    /*
    | Days to keep sync_changes rows. sync:prune, which runs daily, deletes older rows, and a
    | client whose cursor is below the newest pruned version resets.
    */
    'retention_days' => (int) env('OFFLINE_SYNC_RETENTION_DAYS', 30),

    /*
    | How devices hear that they should pull. 'process': a sync:nudge process that LISTENs all the
    | time, for an always-on server. 'connection': the process that commits a sync change queues a
    | job that nudges, for a host that sleeps when idle; writes made outside the app, such as in
    | psql, then nudge no one. 'off': no nudges. The queue settings are for the connection mode's
    | job; null means the app's default connection and queue.
    */
    'nudge' => [
        'mode' => env('OFFLINE_SYNC_NUDGE', 'process'),
        'queue_connection' => env('OFFLINE_SYNC_NUDGE_QUEUE_CONNECTION'),
        'queue' => env('OFFLINE_SYNC_NUDGE_QUEUE'),
    ],

];

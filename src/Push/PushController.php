<?php

namespace VitisStudio\OfflineSync\Push;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use VitisStudio\OfflineSync\Devices\Devices;
use VitisStudio\OfflineSync\Groups\UserGroups;
use VitisStudio\OfflineSync\Pull\SyncModels;

/** POST /sync/push: each pushed change merged field by field, and each command run once, each with its outcome, as the device its token is bound to. */
final class PushController
{
    public function __invoke(Request $request, UserGroups $userGroups, Pusher $pusher, Devices $devices): JsonResponse
    {
        $schema = $request->query('schema');

        if (! is_string($schema) || preg_match('/^(0|[1-9][0-9]{0,15})$/', $schema) !== 1) {
            return response()->json(['message' => 'The schema query parameter must be a non-negative integer.'], 422);
        }

        if ((int) $schema !== (int) config('offline-sync.schema')) {
            return response()->json(['message' => "This server does not serve schema version {$schema}."], 409);
        }

        $push = PushRequest::parse($request->getContent());
        $models = SyncModels::fromConfig();
        $user = $request->user();
        $device = $devices->resolve($user, $push->device);

        return response()->json(
            $pusher->push($user, $userGroups->refresh($user), $models, $push, $device),
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }
}

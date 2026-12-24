<?php

namespace VitisStudio\OfflineSync\Push;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use VitisStudio\OfflineSync\Enums\CommandStatus;
use VitisStudio\OfflineSync\Groups\UserGroups;
use VitisStudio\OfflineSync\Pull\SyncModels;

/** POST /sync/push: each pushed change merged field by field, each with its outcome. */
final class PushController
{
    public function __invoke(Request $request, UserGroups $userGroups, Pusher $pusher): JsonResponse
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

        return response()->json([
            'changes' => $pusher->push($user, $userGroups->refresh($user), $models, $push),
            // Commands run from L5 on. Until then each stays pending, so the client keeps it and
            // sends it again, and no command is lost or refused for good.
            'commands' => array_map(fn (string $id) => ['id' => $id, 'status' => CommandStatus::Pending->value], $push->commandIds),
        ], options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}

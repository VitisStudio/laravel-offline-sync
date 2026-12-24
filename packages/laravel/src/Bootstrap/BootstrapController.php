<?php

namespace VitisStudio\OfflineSync\Bootstrap;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use VitisStudio\OfflineSync\Enums\LoadStrategy;
use VitisStudio\OfflineSync\Groups\UserGroups;
use VitisStudio\OfflineSync\Protocol;
use VitisStudio\OfflineSync\Pull\PostgresPullStore;
use VitisStudio\OfflineSync\Pull\SyncModels;

/** GET /sync/bootstrap: the rows of every Instant model in the requested groups, as a line stream. */
final class BootstrapController
{
    public function __invoke(Request $request, UserGroups $userGroups, PostgresPullStore $store, RowStream $stream): JsonResponse|StreamedResponse
    {
        $schema = Protocol::queryInteger($request->query('schema'));
        // An empty groups parameter is a bad request, not an absent one, even after middleware
        // such as ConvertEmptyStringsToNull has turned it into null.
        $requested = $request->query('groups');

        if ($schema === null || ($request->query->has('groups') && (! is_string($requested) || preg_match('/^[^,\s]+(,[^,\s]+)*$/', $requested) !== 1))) {
            return response()->json(['message' => 'The schema query parameter must be a non-negative integer, and groups a comma-separated list of group keys.'], 422);
        }

        if ($schema !== (int) config('offline-sync.schema')) {
            return response()->json(['message' => "This server does not serve schema version {$schema}."], 409);
        }

        $models = SyncModels::fromConfig();
        $user = $request->user();
        $userGroups->refresh($user);
        $head = $store->head((string) $user->getAuthIdentifier());

        // The rows' groups come from the same read as the end line's, so a group that the user
        // joins or leaves during the stream reaches the client through the next pull.
        $groups = $requested === null ? $head->groups : array_values(array_intersect($head->groups, explode(',', $requested)));
        $parts = [];

        foreach ($models->tables() as $table) {
            $model = $models->forTable($table);

            if ($model->load()->strategy === LoadStrategy::Instant) {
                $parts[] = [$model, null];
            }
        }

        return $stream->respond($user, $parts, $groups, $head);
    }
}

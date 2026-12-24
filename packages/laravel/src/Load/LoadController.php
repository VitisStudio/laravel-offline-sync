<?php

namespace VitisStudio\OfflineSync\Load;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use VitisStudio\OfflineSync\Bootstrap\RowStream;
use VitisStudio\OfflineSync\Groups\UserGroups;
use VitisStudio\OfflineSync\Protocol;
use VitisStudio\OfflineSync\Pull\PostgresPullStore;
use VitisStudio\OfflineSync\Pull\SyncModels;

/** POST /sync/load: the rows of Lazy, Partial and OnRequest models by index key, as a line stream. */
final class LoadController
{
    public function __invoke(Request $request, UserGroups $userGroups, PostgresPullStore $store, RowStream $stream): JsonResponse|StreamedResponse
    {
        $schema = Protocol::queryInteger($request->query('schema'));

        if ($schema === null) {
            return response()->json(['message' => 'The schema query parameter must be a non-negative integer.'], 422);
        }

        if ($schema !== (int) config('offline-sync.schema')) {
            return response()->json(['message' => "This server does not serve schema version {$schema}."], 409);
        }

        try {
            $requests = LoadRequest::parse($request->json()->all(), SyncModels::fromConfig());
        } catch (InvalidLoad $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $user = $request->user();
        $userGroups->refresh($user);
        $head = $store->head((string) $user->getAuthIdentifier());
        $parts = array_map(fn (LoadRequest $load) => [
            $load->model,
            $load->key === null ? null : fn (Builder $query) => $query->where($query->qualifyColumn($load->key), $load->value),
        ], $requests);

        return $stream->respond($user, $parts, $head->groups, $head);
    }
}

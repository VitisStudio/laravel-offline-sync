<?php

namespace VitisStudio\OfflineSync\Pull;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;
use VitisStudio\OfflineSync\Commands\CommandRows;
use VitisStudio\OfflineSync\Groups\UserGroups;

/** GET /sync/pull: every change after the cursor in the user's sync groups. */
final class PullController
{
    /** The largest version a JSON integer holds exactly, 2^53 - 1. */
    private const int MAX_VERSION = 9007199254740991;

    public function __invoke(Request $request, UserGroups $userGroups, PostgresPullStore $store, VisibleRecords $records, CommandRows $commands): JsonResponse
    {
        $cursor = self::queryInteger($request->query('cursor'));
        $schema = self::queryInteger($request->query('schema'));

        if ($cursor === null || $schema === null) {
            return response()->json(['message' => 'The cursor and schema query parameters must be non-negative integers.'], 422);
        }

        if ($schema !== (int) config('offline-sync.schema')) {
            return response()->json(['message' => "This server does not serve schema version {$schema}."], 409);
        }

        $models = SyncModels::fromConfig();
        $user = $request->user();
        $userId = (string) $user->getAuthIdentifier();
        $groups = $userGroups->refresh($user);
        $window = $store->read($cursor, $userId, [...$models->tables(), CommandRows::TABLE]);

        if ($window->reset) {
            return self::respond($window->cursor, true, [], [], []);
        }

        $changes = [];

        foreach ($window->listed as $table => $listed) {
            $changes[$table] = $table === CommandRows::TABLE
                ? $commands->rows($userId, $listed)
                : $records->rows($user, $groups, $models->forTable($table), $listed);
        }

        return self::respond($window->cursor, false, $window->joined, $window->left, $changes);
    }

    /**
     * @param  list<string>  $joined
     * @param  list<string>  $left
     * @param  array<string, mixed>  $changes
     */
    private static function respond(int $cursor, bool $reset, array $joined, array $left, array $changes): JsonResponse
    {
        return response()->json([
            'cursor' => $cursor,
            'reset' => $reset,
            'groups' => ['joined' => $joined, 'left' => $left],
            'changes' => $changes === [] ? new stdClass : $changes,
        ]);
    }

    private static function queryInteger(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^(0|[1-9][0-9]{0,15})$/', $value) !== 1 || (int) $value > self::MAX_VERSION) {
            return null;
        }

        return (int) $value;
    }
}

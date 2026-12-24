<?php

namespace VitisStudio\OfflineSync\Pull;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A configured model breaks a fail-closed rule. `sync:check` lists the same problems. */
final class UnsyncableModel extends RuntimeException
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems).' Run sync:check.');
    }

    /** A 5xx tells the client to retry later with the same cursor, so it misses nothing once fixed. */
    public function render(): JsonResponse
    {
        return response()->json(['message' => 'Sync is misconfigured on the server.'], 500);
    }
}

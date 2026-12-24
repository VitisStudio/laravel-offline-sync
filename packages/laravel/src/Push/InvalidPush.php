<?php

namespace VitisStudio\OfflineSync\Push;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** The push body does not match protocol/schemas/push-request.json: a client bug, so a 422. */
final class InvalidPush extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}

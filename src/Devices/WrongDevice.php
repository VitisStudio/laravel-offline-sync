<?php

namespace VitisStudio\OfflineSync\Devices;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A push names a device other than the one its token is bound to, so it fails as a whole. */
final class WrongDevice extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 403);
    }
}

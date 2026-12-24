<?php

namespace VitisStudio\OfflineSync;

/**
 * Values that protocol.md fixes for every server, so no app can configure them away.
 */
final class Protocol
{
    /** The pg_advisory_xact_lock key: the ASCII bytes of "offsync!" as a signed 64-bit integer. */
    public const int LOCK_KEY = 8027216031979037473;

    /** The largest version a JSON integer holds exactly, 2^53 - 1. */
    public const int MAX_VERSION = 9007199254740991;

    /** A query parameter that holds a version or a schema version, or null when it holds anything else. */
    public static function queryInteger(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^(0|[1-9][0-9]{0,15})$/', $value) !== 1 || (int) $value > self::MAX_VERSION) {
            return null;
        }

        return (int) $value;
    }
}

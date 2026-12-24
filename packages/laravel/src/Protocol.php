<?php

namespace VitisStudio\OfflineSync;

/**
 * Values that protocol.md fixes for every server, so no app can configure them away.
 */
final class Protocol
{
    /** The pg_advisory_xact_lock key: the ASCII bytes of "offsync!" as a signed 64-bit integer. */
    public const int LOCK_KEY = 8027216031979037473;
}

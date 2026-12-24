<?php

namespace VitisStudio\OfflineSync\Nudge;

/** A database session that hears each commit that logs a change or changes a user's groups. */
interface ChangeFeed
{
    /**
     * Waits up to $milliseconds for a commit, then takes every other commit already heard, so one
     * read of the log covers them all. Throws when the session is lost, which drops what it held.
     *
     * @return bool Whether a commit arrived.
     */
    public function wait(int $milliseconds): bool;
}

<?php

namespace VitisStudio\OfflineSync\Nudge;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

/**
 * MySQL has no LISTEN, so after each commit that may have written, one indexed query asks whether
 * a committed change waits for a stamp, or a stamped one waits for its nudge, as a group change
 * does. It also sees changes that other sessions committed, which costs at most an extra job.
 */
final readonly class MySqlCommitProbe implements CommitProbe
{
    /** Statements that write no table. A plain read is most of what runs outside a transaction. */
    private const string READS = '/^\s*(select|show|explain|describe|desc|set|use)\b/i';

    public function __construct(private Connection $db) {}

    public function heard(?string $statement): bool
    {
        if ($statement !== null && preg_match(self::READS, $statement) === 1) {
            return false;
        }

        try {
            return (bool) $this->db->scalar(<<<'SQL'
                SELECT EXISTS (SELECT 1 FROM sync_changes WHERE version IS NULL)
                    OR (SELECT nudged_through FROM sync_nudges WHERE id = 1) < greatest(
                        coalesce((SELECT max(version) FROM sync_changes), 0),
                        coalesce((SELECT max(joined_version) FROM sync_user_groups), 0),
                        coalesce((SELECT max(left_version) FROM sync_user_groups), 0)
                    )
                SQL);
        } catch (QueryException $e) {
            // Before the sync tables are installed, as during the migrations that create them, nothing is logged.
            if ($e->getCode() === '42S02') {
                return false;
            }

            throw $e;
        }
    }
}

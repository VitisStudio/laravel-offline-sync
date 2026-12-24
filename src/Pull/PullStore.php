<?php

namespace VitisStudio\OfflineSync\Pull;

/** The database statements of the pull and of the user's groups. The sync driver picks the implementation. */
interface PullStore
{
    /**
     * The changes after the cursor in the user's groups, with the cursor and the user's joined
     * and left groups, read in one statement.
     *
     * @param  list<string>  $groups  The user's current groups, as UserGroups::refresh() returned them.
     * @param  list<string>  $tables  Only changes to these tables are listed.
     */
    public function read(int $cursor, string $userId, array $groups, array $tables): ChangeWindow;

    /** The cursor of a stream's end line and the user's current groups, read in one statement. */
    public function head(string $userId): StreamHead;

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, int>>
     */
    public function fieldVersions(string $table, array $ids): array;

    /**
     * The user's current groups in byte order.
     *
     * @return list<string>
     */
    public function currentGroups(string $userId): array;

    /**
     * Records the groups the user joined and left under one new version. The caller runs in
     * OfflineSync::transaction().
     *
     * @param  list<string>  $joined
     * @param  list<string>  $left
     */
    public function writeGroups(string $userId, array $joined, array $left): void;
}

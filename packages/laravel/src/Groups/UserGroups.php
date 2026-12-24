<?php

namespace VitisStudio\OfflineSync\Groups;

use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;
use VitisStudio\OfflineSync\Facades\OfflineSync;
use VitisStudio\OfflineSync\Pull\PostgresPullStore;

/**
 * Keeps sync_user_groups equal to the resolver's latest answer for each user. Each change in
 * a user's groups takes a version, so a pull can report the groups joined and left after its cursor.
 */
final class UserGroups
{
    /** The reserved group that every user holds and that holds the rows of public models. */
    public const string PUBLIC = 'public';

    /** The prefix of the groups that only the server hands out, such as a user's own group. */
    public const string RESERVED = '_';

    /** The reserved group of one user, which holds that user's sync_commands rows. */
    public static function own(string $userId): string
    {
        return self::RESERVED.'user:'.$userId;
    }

    public function __construct(
        private readonly SyncGroupResolver $resolver,
        private readonly PostgresPullStore $store,
    ) {}

    /**
     * Recomputes the user's groups and records any difference from the stored rows.
     *
     * @return list<string> The user's current groups.
     */
    public function refresh(Authenticatable $user): array
    {
        $userId = (string) $user->getAuthIdentifier();
        $groups = $this->resolved($user, $userId);

        // This first read skips the lock, so a pull whose groups did not change never waits on
        // a writer. Under the lock, read again, because another request may have just written.
        if ($this->store->currentGroups($userId) !== $groups) {
            OfflineSync::transaction(function () use ($userId, $groups) {
                $current = $this->store->currentGroups($userId);
                $joined = array_values(array_diff($groups, $current));
                $left = array_values(array_diff($current, $groups));

                if ($joined !== [] || $left !== []) {
                    $this->store->writeGroups($userId, $joined, $left);
                }
            });
        }

        return $groups;
    }

    /** @return list<string> */
    private function resolved(Authenticatable $user, string $userId): array
    {
        $groups = $this->resolver->groupsFor($user);

        foreach ($groups as $group) {
            if (! is_string($group) || preg_match('/^[^,\s_][^,\s]*$/', $group) !== 1) {
                throw new LogicException($this->resolver::class.' returned the group key '.json_encode($group).'. A key is a non-empty string with no comma and no whitespace, and a key that starts with '.self::RESERVED.' is the server\'s.');
            }
        }

        $groups = array_values(array_unique([...$groups, self::PUBLIC, self::own($userId)]));
        sort($groups);

        return $groups;
    }
}

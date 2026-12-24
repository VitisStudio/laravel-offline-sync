<?php

namespace VitisStudio\OfflineSync\Commands;

use VitisStudio\OfflineSync\Pull\PostgresPullStore;

/** The pull rows of a user's own commands, which the log lists in the user's reserved group. */
final class CommandRows
{
    public const string TABLE = 'sync_commands';

    /** The fields of a command row, as its trigger logs them. */
    private const array FIELDS = ['seq', 'name', 'payload', 'status', 'reason', 'message', 'result'];

    public function __construct(
        private readonly PostgresCommandStore $store,
        private readonly PostgresPullStore $pullStore,
    ) {}

    /**
     * @param  array<string, list<string>>  $listed  Each listed command's groups from its newest log row, by id.
     * @return array{upserted: list<array<string, mixed>>, deleted: list<string>}
     */
    public function rows(string $userId, array $listed): array
    {
        $stored = array_filter($this->store->find(array_map('strval', array_keys($listed))), fn (object $row) => $row->user_id === $userId);
        $versions = $this->pullStore->fieldVersions(self::TABLE, array_keys($stored));
        $upserted = $deleted = [];

        foreach (array_keys($listed) as $id) {
            $row = $stored[$id] ?? null;

            if ($row === null) {
                $deleted[] = (string) $id;

                continue;
            }

            $upserted[] = [
                'id' => $row->id,
                'seq' => (int) $row->seq,
                'name' => $row->name,
                'payload' => json_decode($row->payload),
                'status' => $row->status,
                'reason' => $row->reason,
                'message' => $row->message,
                'result' => $row->result === null ? null : json_decode($row->result),
                '_field_versions' => (object) array_intersect_key($versions[$row->id] ?? [], array_flip(self::FIELDS)),
                '_groups' => $listed[$id],
            ];
        }

        return ['upserted' => $upserted, 'deleted' => $deleted];
    }
}

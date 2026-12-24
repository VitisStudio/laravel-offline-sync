<?php

namespace VitisStudio\OfflineSync\Drivers;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Numbers the committed changes that the MySQL triggers appended without a version, in insert
 * order, and moves their fields' sync_field_versions to the new versions. It holds the sync lock,
 * the row lock on sync_sequence, until its transaction commits, so stamps commit one after the
 * other and versions follow commit order. A change that has not committed holds the row lock of
 * its insert, so SKIP LOCKED leaves it for a later stamp: a row gets its version only once it has
 * committed, and a pull cursor never passes an unnumbered row.
 */
final readonly class MySqlStamper
{
    /** Changes per statement. */
    private const int BATCH = 1000;

    public function __construct(private Connection $db) {}

    /**
     * Numbers every committed change in a short transaction of its own.
     *
     * @return int The changes numbered.
     */
    public function stamp(): int
    {
        $this->readCommitted();

        return $this->db->transaction(function () {
            $this->lock();

            return $this->stampLocked();
        });
    }

    /**
     * Numbers the committed changes, and this transaction's own, under the lock the caller holds.
     *
     * @return int The changes numbered.
     */
    public function stampLocked(): int
    {
        $stamped = 0;

        do {
            $rows = $this->db->select('SELECT id, table_name, record_id, fields FROM sync_changes WHERE version IS NULL ORDER BY id LIMIT '.self::BATCH.' FOR UPDATE SKIP LOCKED');

            if ($rows === []) {
                break;
            }

            $version = $this->draw(count($rows));
            $versions = $fields = [];

            foreach ($rows as $row) {
                $versions[] = [(int) $row->id, $version];

                foreach (json_decode($row->fields ?? '[]') as $field) {
                    $fields["{$row->table_name}\0{$row->record_id}\0{$field}"] = [$row->table_name, $row->record_id, $field, $version];
                }

                $version++;
            }

            $this->db->update(
                "UPDATE sync_changes c JOIN JSON_TABLE(?, '$[*]' COLUMNS (id bigint unsigned PATH '$[0]', version bigint PATH '$[1]')) AS j ON c.id = j.id SET c.version = j.version, c.fields = NULL",
                [json_encode($versions, JSON_THROW_ON_ERROR)],
            );

            foreach (array_chunk(array_values($fields), self::BATCH * 4) as $chunk) {
                $this->writeFieldVersions($chunk);
            }

            $stamped += count($rows);
        } while (count($rows) === self::BATCH);

        return $stamped;
    }

    /**
     * Sets each field's version, as [table, record id, field, version] tuples.
     *
     * @param  list<array{string, string, string, int}>  $fields
     */
    public function writeFieldVersions(array $fields): void
    {
        $this->db->insert(
            "INSERT INTO sync_field_versions (table_name, record_id, field, version)
            SELECT j.table_name, j.record_id, j.field, j.version FROM JSON_TABLE(?, '$[*]' COLUMNS (table_name varchar(64) PATH '$[0]', record_id varchar(255) PATH '$[1]', field varchar(64) PATH '$[2]', version bigint PATH '$[3]')) AS j
            ON DUPLICATE KEY UPDATE version = j.version",
            [json_encode($fields, JSON_THROW_ON_ERROR)],
        );
    }

    /** Takes the sync lock, held until the transaction ends. */
    public function lock(): void
    {
        $this->db->select('SELECT version FROM sync_sequence WHERE id = 1 FOR UPDATE');
    }

    /**
     * Draws $count versions in one atomic step and returns the first. The caller holds the lock.
     */
    public function draw(int $count): int
    {
        $this->db->update('UPDATE sync_sequence SET version = LAST_INSERT_ID(version + ?) WHERE id = 1', [$count]);

        return (int) $this->db->scalar('SELECT LAST_INSERT_ID()') - $count + 1;
    }

    /**
     * Makes the next transaction READ COMMITTED, as Postgres runs by default. Each statement then
     * reads what has committed, and a locking read takes no gap lock that would hold up the
     * triggers' inserts. Inside a transaction it changes nothing.
     */
    public function readCommitted(): void
    {
        if ($this->db->transactionLevel() === 0) {
            $this->db->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }

    /**
     * Stamps once the current transaction commits, or now outside one. One stamp covers every
     * write of the transaction. A failed stamp is reported, not thrown, because the write has
     * already committed and the next stamp numbers it.
     */
    public function afterCommit(): void
    {
        $queued = $this->db->getName().'.offline-sync-stamp';

        if ($this->db->transactionLevel() === 0) {
            $this->stampQuietly();

            return;
        }

        if (app()->bound($queued)) {
            return;
        }

        app()->instance($queued, true);
        $this->db->afterCommit(function () use ($queued) {
            app()->forgetInstance($queued);
            $this->stampQuietly();
        });
        $this->db->afterRollBack(fn () => app()->forgetInstance($queued));
    }

    /**
     * A stamper on a second connection to the same database, whose stamp commits while this
     * connection's transaction stays open.
     */
    public function aside(): self
    {
        $name = $this->db->getName().'-offline-sync-stamper';

        if (config("database.connections.{$name}") === null) {
            config(["database.connections.{$name}" => array_diff_key($this->db->getConfig(), ['name' => true])]);
        }

        return new self(DB::connection($name));
    }

    private function stampQuietly(): void
    {
        try {
            $this->stamp();
        } catch (Throwable $e) {
            report($e);
        }
    }
}

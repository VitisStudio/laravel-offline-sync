<?php

/*
 * Prints the trigger SQL that the PHP package's PostgresDriver generates for the fixtures in
 * tests/support/mod.rs, so tests/triggers.rs can hold the Rust generator to the same text.
 * Run from crates/laravel-rust: php tests/golden/triggers.php > tests/golden/triggers.sql
 */

$drivers = dirname(__DIR__, 4).'/src/Drivers';

require "{$drivers}/SyncDriver.php";
require "{$drivers}/SyncedTable.php";
require "{$drivers}/PostgresDriver.php";

use VitisStudio\OfflineSync\Drivers\PostgresDriver;
use VitisStudio\OfflineSync\Drivers\SyncedTable;

$tables = [
    new SyncedTable('piles', 'id', 'deleted_at', ['project_id', 'status', 'notes', 'hours'], ['company' => 'company_id', 'project' => 'project_id']),
    new SyncedTable('pile_photos', 'id', 'removed_at', ['caption'], ['public', 'project' => '(SELECT project_id FROM piles WHERE id = NEW.pile_id)', "o'brien" => 'pile_id']),
    new SyncedTable('pile_checks', 'id', null, ['pile_id', 'result'], ['company' => ['piles', 'pile_id', 'company_id'], 'project' => ['piles', 'pile_id', 'project_id']]),
    // KeptPile lists deleted_at among its fields, so SyncedTable::of() reports no deleted-at column for it.
    new SyncedTable('piles', 'id', null, ['project_id', 'status', 'notes', 'hours', 'deleted_at'], ['company' => 'company_id', 'project' => 'project_id']),
];

$driver = (new ReflectionClass(PostgresDriver::class))->newInstanceWithoutConstructor();

foreach ($tables as $table) {
    echo "-- {$table->table}\n", $driver->triggerSql($table), "\n";
}

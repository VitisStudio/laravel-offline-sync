<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

/**
 * Everything Postgres knows about the sync tables in one schema, read with that schema as the
 * search path so that names print unqualified. pg_get_indexdef qualifies the table regardless.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function syncTableShape(string $schema): array
{
    DB::statement('SET LOCAL search_path TO '.$schema);

    $rows = fn (string $sql) => array_map(fn ($row) => (array) $row, DB::select($sql));

    return [
        'tables' => $rows("
            SELECT relname AS table
            FROM pg_class
            WHERE relnamespace = current_schema()::regnamespace AND relkind = 'r' AND relname LIKE 'sync\_%'
            ORDER BY relname
        "),
        'columns' => $rows("
            SELECT c.relname AS table, a.attnum AS position, a.attname AS column,
                format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull AS not_null,
                a.attidentity AS identity, pg_get_expr(d.adbin, d.adrelid) AS default
            FROM pg_attribute a
            JOIN pg_class c ON c.oid = a.attrelid
            LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
            WHERE c.relnamespace = current_schema()::regnamespace AND c.relkind = 'r' AND c.relname LIKE 'sync\_%'
                AND a.attnum > 0 AND NOT a.attisdropped
            ORDER BY c.relname, a.attnum
        "),
        'constraints' => $rows("
            SELECT c.relname AS table, k.conname AS name, k.contype AS type,
                pg_get_constraintdef(k.oid) AS definition
            FROM pg_constraint k
            JOIN pg_class c ON c.oid = k.conrelid
            WHERE k.connamespace = current_schema()::regnamespace AND c.relname LIKE 'sync\_%'
            ORDER BY c.relname, k.conname
        "),
        'indexes' => $rows("
            SELECT t.relname AS table, i.relname AS name, replace(pg_get_indexdef(i.oid), ' ON '||current_schema()||'.', ' ON ') AS definition
            FROM pg_index x
            JOIN pg_class i ON i.oid = x.indexrelid
            JOIN pg_class t ON t.oid = x.indrelid
            WHERE t.relnamespace = current_schema()::regnamespace AND t.relname LIKE 'sync\_%'
            ORDER BY t.relname, i.relname
        "),
        'sequences' => $rows("
            SELECT s.relname AS name, format_type(q.seqtypid, NULL) AS type, q.seqstart AS start,
                q.seqincrement AS increment, q.seqmin AS min, q.seqmax AS max, q.seqcache AS cache,
                q.seqcycle AS cycle, d.deptype AS owned, t.relname AS owner_table, a.attname AS owner_column
            FROM pg_sequence q
            JOIN pg_class s ON s.oid = q.seqrelid
            LEFT JOIN pg_depend d ON d.objid = s.oid AND d.classid = 'pg_class'::regclass AND d.deptype IN ('a', 'i')
            LEFT JOIN pg_class t ON t.oid = d.refobjid
            LEFT JOIN pg_attribute a ON a.attrelid = d.refobjid AND a.attnum = d.refobjsubid
            WHERE s.relnamespace = current_schema()::regnamespace AND s.relname LIKE 'sync\_%'
            ORDER BY s.relname
        "),
        'functions' => $rows("
            SELECT proname AS name, pg_get_function_identity_arguments(oid) AS arguments,
                pg_get_function_result(oid) AS result, prosrc AS body
            FROM pg_proc
            WHERE pronamespace = current_schema()::regnamespace AND proname LIKE 'sync\_%'
            ORDER BY proname
        "),
    ];
}

it('creates the sync tables exactly as protocol/sql/sync_tables.sql does', function () {
    $protocolSql = file_get_contents(dirname(__DIR__, 2).'/protocol/sql/sync_tables.sql');

    DB::statement('CREATE SCHEMA protocol_ddl');
    DB::statement('SET LOCAL search_path TO protocol_ddl');
    DB::unprepared($protocolSql);

    $expected = syncTableShape('protocol_ddl');
    // sync_nudges is this package's own table, which its own migration adds.
    $actual = array_map(fn (array $rows) => array_values(array_filter($rows, fn (array $row) => ($row['table'] ?? null) !== 'sync_nudges')), syncTableShape('public'));

    expect($expected['tables'])->toHaveCount(8)
        ->and($expected['functions'])->toHaveCount(6)
        ->and($actual)->toEqual($expected);
});

it('drops every sync table, the version sequence and the trigger functions on rollback', function () {
    $this->artisan('migrate:rollback')->assertSuccessful();

    expect(Schema::getTableListing(schema: 'public', schemaQualified: false))->not->toContain(...syncTableNames())
        ->and(DB::scalar("SELECT to_regclass('sync_version_seq')"))->toBeNull()
        ->and(DB::scalar("SELECT count(*) FROM pg_proc WHERE proname LIKE 'sync\\_%'"))->toBe(0);
});

it('ships protocol/sql/mysql/sync_tables.sql unchanged as the MySQL driver\'s install SQL', function () {
    expect(file_get_contents(dirname(__DIR__, 2).'/database/sql/mysql.sql'))
        ->toBe(file_get_contents(dirname(__DIR__, 2).'/protocol/sql/mysql/sync_tables.sql'));
});

<?php
/**
 * Shared helpers of the module-view oracle scripts (21 Dec 2026): sentinel ids, bootstrap, the "every sentinel row" sweep, the ledger of rows the oracle's own requests inserted.
 *
 * Sentinel organisations 99701 ("A") and 99702 ("B") belong to THIS track only (99001..99610 belong to other sessions: never touch them).
 * Nothing in this file writes to the database except the ledger helpers writing two JSON files beside the scripts (ids and table names, no secrets).
 */

use Illuminate\Support\Facades\DB;

const AU_ORG_A = 99701;
const AU_ORG_B = 99702;
const AU_SENTINELS = [AU_ORG_A, AU_ORG_B];

function au_root(): string
{
    return realpath(__DIR__ . '/../../../../../../');
}

/** Bootstrap the application. $http = the HTTP kernel (the oracle makes real requests through it); otherwise the console kernel is enough. */
function au_boot(bool $http = false): object
{
    require_once au_root() . '/vendor/autoload.php';
    $app = require_once au_root() . '/bootstrap/app.php';
    $kernel = $app->make($http ? Illuminate\Contracts\Http\Kernel::class : Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();

    return (object) ['app' => $app, 'kernel' => $kernel];
}

function au_manifest_path(): string
{
    return __DIR__ . '/au_module_manifest.json';
}

function au_ledger_path(): string
{
    return __DIR__ . '/au_module_ledger.json';
}

function au_read_json(string $path): ?array
{
    return is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
}

function au_write_json(string $path, array $data): void
{
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n");
}

/**
 * Every base table of the current database with a tenant column, and how to compare it. `sub_institute_id` is a number on most tables but text on some (the rights table holds
 * text, NULL or a CSV), so a text column is compared as a TEXT equal to the sentinel and never numerically.
 *
 * @return array<string, array{column:string, text:bool}>
 */
function au_tenant_tables(): array
{
    $rows = DB::select("SELECT c.TABLE_NAME t, c.COLUMN_NAME c, c.DATA_TYPE d FROM information_schema.COLUMNS c JOIN information_schema.TABLES x ON x.TABLE_SCHEMA = c.TABLE_SCHEMA AND x.TABLE_NAME = c.TABLE_NAME AND x.TABLE_TYPE = 'BASE TABLE'
        WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME = 'sub_institute_id' ORDER BY c.TABLE_NAME");
    $tables = [];
    foreach ($rows as $r) {
        $tables[$r->t] = ['column' => $r->c, 'text' => !in_array(strtolower($r->d), ['int', 'bigint', 'smallint', 'mediumint', 'tinyint', 'decimal'], true)];
    }
    $tables['school_setup'] = ['column' => 'id', 'text' => false]; // the organisation row itself: its id IS the tenant

    return $tables;
}

function au_tenant_predicate(array $info, array $ids = AU_SENTINELS): array
{
    $values = $info['text'] ? array_map('strval', $ids) : array_map('intval', $ids);

    return [$info['column'], $values];
}

/**
 * Count the rows carrying a sentinel id in EVERY tenant table. This is the "back to baseline" measure (other sessions' rows are never counted: only the sentinel ids).
 *
 * @return array{counts: array<string,int>, tables_checked:int, seconds:float}
 */
function au_sweep(array $ids = AU_SENTINELS): array
{
    $started = microtime(true);
    $counts = [];
    $checked = 0;
    foreach (au_tenant_tables() as $table => $info) {
        [$column, $values] = au_tenant_predicate($info, $ids);
        $n = (int) DB::table($table)->whereIn($column, $values)->count();
        $checked++;
        if ($n > 0) {
            $counts[$table] = $n;
        }
    }

    return ['counts' => $counts, 'tables_checked' => $checked, 'seconds' => round(microtime(true) - $started, 1)];
}

/** Turn a binlog slice into the compact list of rows its attributed transactions inserted / updated / deleted. */
function au_changes_of(array $slice): array
{
    $out = ['inserted' => [], 'updated' => [], 'deleted' => [], 'totals' => []];
    foreach ($slice['transactions'] as $t) {
        foreach ($t['rows'] as $r) {
            $entry = ['table' => $r['table'], 'db' => $r['db'], 'pk' => $r['pk'], 'gtid' => $t['gtid']];
            if ($r['op'] === 'INSERT') {
                $out['inserted'][] = $entry;
            } elseif ($r['op'] === 'UPDATE') {
                $out['updated'][] = $entry + ['changed' => $r['changed']];
            } else {
                $out['deleted'][] = $entry;
            }
            $out['totals'][$r['table']][$r['op']] = ($out['totals'][$r['table']][$r['op']] ?? 0) + 1;
        }
    }

    return $out;
}

function au_ledger_append(string $source, array $changes, array $extra = []): void
{
    $ledger = au_read_json(au_ledger_path()) ?? ['entries' => [], 'totals' => []];
    $ledger['entries'][] = ['source' => $source, 'at' => date('c'), 'inserted' => $changes['inserted'], 'updated' => $changes['updated'], 'deleted' => $changes['deleted']] + $extra;
    foreach ($changes['totals'] as $table => $ops) {
        foreach ($ops as $op => $n) {
            $ledger['totals'][$table][$op] = ($ledger['totals'][$table][$op] ?? 0) + $n;
        }
    }
    au_write_json(au_ledger_path(), $ledger);
}

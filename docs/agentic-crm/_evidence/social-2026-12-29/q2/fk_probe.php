<?php
/**
 * Q2 cleanup helper. Q1's cleanup.php stopped at `delete from tbluser` because the app shell (a browser session) wrote rows that point at the throw-away users (a foreign key:
 * user_preferences.user_id). Q1 never drove the real shell, so its cleanup does not know those tables.
 *
 *   python stack.py php <this file> probe      READ ONLY: every table with a foreign key to tbluser, and how many rows point at the throw-away users (1776 writer, 1777 outsider)
 *                                              and at the pre-existing administrator (843, rows created after the seed only)
 *   python stack.py php <this file> remove     deletes ONLY rows that point at the two throw-away users (ids read from seed-manifest.json) and rows of the administrator created
 *                                              after the seed started, in the tables the probe found; prints what it removed
 * DEV only (q1_guard). Nothing secret is printed.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require 'C:/Users/MILAN/Downloads/hp_erp/Docs/agentic-crm/_evidence/social-2026-12-29/q1/lib.php';
q1_boot();
q1_guard('q2-fk-probe');
q1_graph_off();

$mode = $argv[1] ?? 'probe';
$manifest = json_decode((string) file_get_contents(q1_dir() . '/seed-manifest.json'), true) ?: [];
$throwaway = array_map('intval', $manifest['created_users'] ?? []);
$admin = (int) ($manifest['admin_user_id'] ?? 0);
$since = isset($manifest['seeded_at']) ? \Illuminate\Support\Carbon::parse(str_replace(' UTC', '', $manifest['seeded_at']), 'UTC')->subMinutes(2)->toDateTimeString() : null;

$fks = DB::select("SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'tbluser' AND REFERENCED_COLUMN_NAME = 'id'");
$report = ['throwaway_users' => $throwaway, 'admin_user' => $admin, 'seeded_since_utc' => $since, 'tables' => []];
foreach ($fks as $fk) {
    $t = $fk->t;
    $c = $fk->c;
    if (! preg_match('/^[A-Za-z0-9_]+$/', $t . $c)) {
        continue;
    }
    $mine = (int) DB::table($t)->whereIn($c, $throwaway ?: [0])->count();
    $adminAll = (int) DB::table($t)->where($c, $admin)->count();
    $adminNew = ($since !== null && Schema::hasColumn($t, 'created_at')) ? (int) DB::table($t)->where($c, $admin)->where('created_at', '>=', $since)->count() : null;
    if ($mine > 0 || $adminNew) {
        $report['tables'][] = ['table' => $t, 'column' => $c, 'rows_of_throwaway_users' => $mine, 'rows_of_admin_total' => $adminAll, 'rows_of_admin_created_after_seed' => $adminNew];
    }
}
$report['fk_tables_checked'] = count($fks);

if ($mode === 'remove') {
    $removed = [];
    foreach ($report['tables'] as $row) {
        $t = $row['table'];
        $c = $row['column'];
        $n = (int) DB::table($t)->whereIn($c, $throwaway ?: [0])->delete();
        if ($n > 0) {
            $removed[$t . '.' . $c . ' (throw-away users)'] = $n;
        }
        if ($row['rows_of_admin_created_after_seed'] && $since !== null) {
            $m = (int) DB::table($t)->where($c, $admin)->where('created_at', '>=', $since)->delete();
            if ($m > 0) {
                $removed[$t . '.' . $c . ' (administrator, created after the seed)'] = $m;
            }
        }
    }
    $report['removed'] = $removed;
}
q1_out($report);

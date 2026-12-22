<?php
/**
 * Second half of sentinel_cleanup.php (added 15 Dec 2026 after sentinel_remaining_check.php found 157 rows it had missed): the graph-sync outbox rows that the
 * sentinel organisations' own users and tasks caused. DEV only. Deletes ONLY rows whose sub_institute_id is 99201 or 99202, writes a before-image first, and prints
 * the count before and after (and the count of every other organisation's rows, which must not change).
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const SENTINELS = [99201, 99202];
$rows = DB::table('g2g_graph_outbox')->whereIn('sub_institute_id', SENTINELS)->orderBy('id')->get();
$othersBefore = DB::table('g2g_graph_outbox')->whereNotIn('sub_institute_id', SENTINELS)->count();
file_put_contents(__DIR__ . '/graph_outbox_before_image_' . gmdate('Ymd_His') . '.json', json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
$deleted = DB::table('g2g_graph_outbox')->whereIn('sub_institute_id', SENTINELS)->delete();
echo json_encode([
    'sentinel_rows_before' => $rows->count(),
    'deleted' => $deleted,
    'sentinel_rows_after' => DB::table('g2g_graph_outbox')->whereIn('sub_institute_id', SENTINELS)->count(),
    'other_organisations_rows_before' => $othersBefore,
    'other_organisations_rows_after' => DB::table('g2g_graph_outbox')->whereNotIn('sub_institute_id', SENTINELS)->count(),
], JSON_PRETTY_PRINT), "\n";

<?php
/*
 * Removes exactly the development plans fw_insert_plans.php made (helper H2, 30 Dec 2026), BY ID from plans-inserted.json, and only while each row still belongs to a sentinel
 * organisation and still carries the `S4-SENTINEL ` title mark. Prints the counts before and after (the table total, the two sentinel organisations, and the marked rows). DEV only.
 *
 *   php Docs/week-2026-12-28/evidence-s4/tools/fw_remove_plans.php
 */
require __DIR__ . '/fw_common.php';

use Illuminate\Support\Facades\DB;

fw_guard();
$manifest = json_decode((string) file_get_contents(fw_dir() . '/plans-inserted.json'), true, 512, JSON_THROW_ON_ERROR);
$ids = array_map(fn ($p) => (int) $p['id'], $manifest['plans']);

$count = fn () => [
    'table total' => DB::table('s_competency_development_plans')->count(),
    '99201' => DB::table('s_competency_development_plans')->where('sub_institute_id', FW_ORG)->count(),
    '99202' => DB::table('s_competency_development_plans')->where('sub_institute_id', FW_ORG_OTHER)->count(),
    'S4-SENTINEL marked' => DB::table('s_competency_development_plans')->where('title', 'like', 'S4-SENTINEL %')->count(),
    'of my ids still there' => DB::table('s_competency_development_plans')->whereIn('id', $ids)->count(),
];
$before = $count();
echo 'before ', json_encode($before), "\n";

$deleted = DB::table('s_competency_development_plans')->whereIn('id', $ids)->whereIn('sub_institute_id', [FW_ORG, FW_ORG_OTHER])->where('title', 'like', 'S4-SENTINEL %')->delete();
echo 'deleted ', $deleted, " rows (by id)\n";

$after = $count();
echo 'after  ', json_encode($after), "\n";
$ok = $deleted === count($ids) && $after['table total'] === $before['table total'] - $deleted && $after['S4-SENTINEL marked'] === 0 && $after['of my ids still there'] === 0;
echo $ok ? "removed exactly the rows that were inserted; nothing else changed\n" : "PROBLEM: the counts do not add up\n";
exit($ok ? 0 : 5);

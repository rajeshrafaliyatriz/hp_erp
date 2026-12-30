<?php
/*
 * Inserts the hand-made development plans of the first-workflow run (helper H2, 30 Dec 2026) from expected-before-run.json: 15 rows, every one with sub_institute_id 99201 (one with
 * 99202, the isolation row) and a title that starts `S4-SENTINEL `. DEV only; refuses to run on another day, refuses if such plans already exist, writes nothing else, and records the
 * ids it made in plans-inserted.json so that fw_remove_plans.php can remove exactly those rows by id.
 *
 *   php Docs/week-2026-12-28/evidence-s4/tools/fw_insert_plans.php
 */
require __DIR__ . '/fw_common.php';

use Illuminate\Support\Facades\DB;

fw_guard();
$expected = fw_expected();
if (now()->toDateString() !== $expected['valid_only_on_date_utc']) {
    fwrite(STDERR, "REFUSED: today is not the day the expectations were written for\n");
    exit(3);
}
if (DB::table('s_competency_development_plans')->where('title', 'like', 'S4-SENTINEL %')->exists()) {
    fwrite(STDERR, "REFUSED: S4-SENTINEL plans already exist; remove them first (fw_remove_plans.php)\n");
    exit(4);
}

$count = fn () => [
    'table total' => DB::table('s_competency_development_plans')->count(),
    '99201' => DB::table('s_competency_development_plans')->where('sub_institute_id', FW_ORG)->count(),
    '99202' => DB::table('s_competency_development_plans')->where('sub_institute_id', FW_ORG_OTHER)->count(),
];
$before = $count();
echo 'before ', json_encode($before), "\n";

$made = [];
DB::transaction(function () use ($expected, &$made) {
    $now = gmdate('Y-m-d H:i:s');
    foreach ($expected['plans'] as $plan) {
        if (! in_array($plan['org'], [FW_ORG, FW_ORG_OTHER], true) || ! str_starts_with($plan['title'], 'S4-SENTINEL ')) {
            throw new RuntimeException('a plan outside the sentinel organisations or without the title mark: ' . $plan['title']);
        }
        $id = (int) DB::table('s_competency_development_plans')->insertGetId([
            'sub_institute_id' => $plan['org'],
            'title' => $plan['title'],
            'user_id' => $plan['person'],
            'status' => $plan['status'],
            'approval_status' => $plan['approval_status'],
            'approver_id' => $plan['approver_id'],
            'due_date' => $plan['due'],
            'completed_at' => $plan['completed_at'],
            'deleted_at' => $plan['deleted'] ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $made[] = ['n' => $plan['n'], 'id' => $id, 'org' => $plan['org'], 'title' => $plan['title'], 'due' => $plan['due']];
    }
});

$after = $count();
echo 'after  ', json_encode($after), "\n";
$ok = $after['table total'] === $before['table total'] + count($made) && $after['99201'] === $before['99201'] + 14 && $after['99202'] === $before['99202'] + 1;
echo 'inserted ', count($made), ' rows; only the two sentinel organisations grew: ', $ok ? 'yes' : 'NO', "\n";
file_put_contents(fw_dir() . '/plans-inserted.json', json_encode(['at' => fw_utc(), 'plans' => $made], JSON_PRETTY_PRINT) . "\n");
echo "wrote plans-inserted.json\n";
foreach ($made as $row) {
    echo sprintf("  plan %s id %d org %d due %s\n", $row['n'], $row['id'], $row['org'], $row['due']);
}
exit($ok ? 0 : 5);

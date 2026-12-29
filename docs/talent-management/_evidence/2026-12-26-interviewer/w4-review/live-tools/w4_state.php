<?php
/*
 * READ-ONLY state of one shared database host before the wave 4 apply (Talent interviewer programme, 28 Dec 2026).
 *   python w4db.py <dev|live> -- php w4_state.php <dev|live>
 * Proves the host (the address must match the label, else nothing is read), then prints: the server version, the database name, the strict mode, what the `migrations` table says about the programme's
 * eight migrations and the two round-2 ones, whether each table the programme touches is there (and its row count), whether any write on the host is stuck (a disk-full host shows a long
 * "Waiting for someone to free space"), and the number of connections.  No row data, no credential.
 */
chdir('D:/dev/w1-scratch/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label])) {
    fwrite(STDERR, "usage: php w4_state.php <dev|live>\n");
    exit(2);
}
$cfg = config('database.connections.' . config('database.default'));
echo "label {$label} -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
if (! str_contains((string) $cfg['host'], $expect[$label])) {
    fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n");
    exit(2);
}

echo 'server: ' . DB::selectOne('select version() as v')->v . "\n";
echo 'taken: ' . date('Y-m-d H:i:s') . " (this laptop's clock)\n";
echo 'session sql_mode: ' . DB::selectOne('select @@SESSION.sql_mode as m')->m . "\n";

$programme = [
    '2027_02_03_100000_create_talent_team_roles_and_member_role_id',
    '2027_02_03_110000_add_candidate_assessment_competency_scores',
    '2027_02_04_080000_add_my_interviews_menu_and_rights',
    '2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications',
    '2027_02_04_100000_add_rounds_to_talent_assessments',
    '2027_02_04_110000_create_talent_interview_interviewers',
    '2027_02_04_120000_add_scorecard_and_meeting_columns',
    '2027_02_04_130000_add_assessment_integrity',
    '2027_02_04_140000_add_interview_notice_templates',
    '2027_02_04_150000_add_erasure_marker_to_talent_job_applications',
];
$done = DB::table('migrations')->whereIn('migration', $programme)->pluck('batch', 'migration')->all();
echo "\nmigrations table: " . DB::table('migrations')->count() . " rows; last batch " . DB::table('migrations')->max('batch') . "\n";
foreach ($programme as $name) {
    echo '  ' . (isset($done[$name]) ? 'APPLIED (batch ' . $done[$name] . ')' : 'not applied') . '  ' . $name . "\n";
}

$tables = ['talent_job_applications', 'talent_assessment_blueprints', 'talent_candidate_assessments', 'talent_interview_interviewers', 'talent_evaluation_form', 'talent_interview_schedules',
    'talent_team_roles', 'talent_candidate_competency_scores', 'g2g_notification_template', 'tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'g2g_ms_policy_version', 'talent_candidates'];
echo "\ntables the programme touches:\n";
foreach ($tables as $table) {
    $there = count(DB::select("SHOW TABLES LIKE '" . $table . "'")) > 0;
    echo '  ' . str_pad($table, 40) . ($there ? 'there, ' . DB::selectOne("SELECT COUNT(*) AS n FROM `$table`")->n . ' rows' : '(no table)') . "\n";
}

echo "\nconnections not asleep (a stuck write shows here):\n";
$busy = DB::select("select id, user, time, state, left(info, 60) as info from information_schema.processlist where command <> 'Sleep' and id <> connection_id() order by time desc limit 8");
if ($busy === []) {
    echo "  none\n";
}
foreach ($busy as $row) {
    echo "  id {$row->id} user {$row->user} time {$row->time}s state " . ($row->state ?: '-') . ' | ' . preg_replace('/\s+/', ' ', (string) $row->info) . "\n";
}
echo 'threads connected: ' . DB::selectOne("show global status like 'Threads_connected'")->Value . "\n";

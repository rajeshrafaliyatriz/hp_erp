<?php
/*
 * READ ONLY. How many interview panels would the new interviewer check (BE-1: every interviewer must be a person of the caller's organisation who is not deleted) refuse?
 *   php cr1_panels.php <mysql|live>        Only SELECT, counts only. Run it in a shell WITHOUT the local-clone environment.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php cr1_panels.php <mysql|live>\n");
    exit(2);
}
$cfg = config("database.connections.$name");
echo "connection $name -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
$db = DB::connection($name);

$users = $db->table('tbluser')->get(['id', 'sub_institute_id', 'status', 'deleted_at'])->keyBy('id');
$panels = $db->table('talent_interview_panel')->whereNull('deleted_at')->get(['id', 'sub_institute_id', 'available_interviewers']);

$count = ['panels' => $panels->count(), 'refused_by_the_check' => 0, 'naming_a_deleted_person' => 0, 'naming_a_missing_id' => 0, 'naming_a_person_of_another_organisation' => 0, 'naming_only_a_disabled_person_(allowed)' => 0, 'unreadable_list' => 0];
foreach ($panels as $panel) {
    $raw = (string) $panel->available_interviewers;
    $ids = json_decode($raw, true);
    if (!is_array($ids)) {
        $ids = array_filter(array_map('trim', explode(',', $raw)), fn ($v) => $v !== '');
        if ($raw !== '' && $ids === []) {
            $count['unreadable_list']++;
        }
    }
    $bad = false;
    $disabledOnly = false;
    foreach ($ids as $id) {
        if (!is_numeric($id)) {
            $count['unreadable_list']++;
            $bad = true;
            continue;
        }
        $user = $users->get((int) $id);
        if (!$user) {
            $count['naming_a_missing_id']++;
            $bad = true;
        } elseif ($user->deleted_at !== null) {
            $count['naming_a_deleted_person']++;
            $bad = true;
        } elseif ((int) $user->sub_institute_id !== (int) $panel->sub_institute_id) {
            $count['naming_a_person_of_another_organisation']++;
            $bad = true;
        } elseif ((int) $user->status !== 1) {
            $disabledOnly = true;
        }
    }
    if ($bad) {
        $count['refused_by_the_check']++;
    } elseif ($disabledOnly) {
        $count['naming_only_a_disabled_person_(allowed)']++;
    }
}
foreach ($count as $label => $n) {
    echo str_pad($label, 50) . $n . "\n";
}
echo 'panels per organisation: ' . json_encode($panels->groupBy('sub_institute_id')->map->count()->all()) . "\n";

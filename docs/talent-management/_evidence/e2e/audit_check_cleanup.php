<?php
/*
 * LOCAL CLONE ONLY (refuses anything else): puts the clone back after audit_real_routes.py (23 Dec 2026). Exactly five rows, each checked before it is touched:
 *   talent_offer_templates 4          the template the run created (title starts "E2E audit check")
 *   talent_onboarding_tasks 1181      user 63's own task the run completed: back to pending (the same columns as its pending sibling 1182 carries)
 *   talent_onboarding_activity_log 127  the line the completion wrote
 *   talent_offboarding_cases 7        the resignation the run filed and withdrew
 *   talent_candidate_messages 17      the closed-gate "not sent" row of the one e-mail step
 * The Audit rows themselves (g2g_event, g2g_audit_change) are NOT touched: an audit store is never edited, and they are the evidence.
 *   php audit_check_cleanup.php          shows what is there and what would be done (changes nothing)
 *   php audit_check_cleanup.php --apply  does it, inside one transaction, and reads it back
 */
chdir(dirname(__DIR__, 4));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    fwrite(STDERR, "REFUSED: not the local clone\n");
    exit(2);
}

$apply = in_array('--apply', $argv, true);

$template = DB::table('talent_offer_templates')->where('id', 4)->where('sub_institute_id', 6)->where('title', 'like', 'E2E audit check%')->first();
$task = DB::table('talent_onboarding_tasks')->where('id', 1181)->first();
$sibling = DB::table('talent_onboarding_tasks')->where('id', 1182)->first();
$log = DB::table('talent_onboarding_activity_log')->where('id', 127)->first();
$case = DB::table('talent_offboarding_cases')->where('id', 7)->where('employee_id', 63)->first();
$message = DB::table('talent_candidate_messages')->where('id', 17)->first();

printf("template 4:   %s\n", $template ? "found '{$template->title}'" : 'NOT FOUND (already clean?)');
printf("task 1181:    %s\n", $task ? "status {$task->status}, owner {$task->owner_id}, completed_at " . var_export($task->completed_at ?? null, true) : 'NOT FOUND');
printf("task 1182:    %s\n", $sibling ? "status {$sibling->status} (the shape of a pending task)" : 'NOT FOUND');
printf("activity 127: %s\n", $log ? 'found' : 'NOT FOUND');
printf("case 7:       %s\n", $case ? "found, status {$case->status}, exit_type {$case->exit_type}" : 'NOT FOUND');
printf("message 17:   %s\n", $message ? "found, result {$message->result}" : 'NOT FOUND');

if ($task && $sibling) {
    $differs = [];
    foreach ((array) $task as $column => $value) {
        if (in_array($column, ['id', 'title', 'description', 'sort_order', 'due_date', 'created_at', 'updated_at', 'stage_id', 'task_code', 'owner_id', 'owner_role', 'category', 'priority', 'journey_id'], true)) {
            continue;
        }
        if (($sibling->{$column} ?? null) !== $value) {
            $differs[$column] = [$value, $sibling->{$column} ?? null];
        }
    }
    echo 'columns of 1181 that differ from its pending sibling: ', json_encode($differs), "\n";
}

if (!$apply) {
    echo "\n(dry run: nothing changed. Run with --apply to put the clone back.)\n";
    exit(0);
}

DB::transaction(function () use ($template, $task, $sibling, $log, $case, $message) {
    if ($template) {
        DB::table('talent_offer_templates')->where('id', 4)->delete();
    }
    if ($task && $sibling && $task->status === 'completed') {
        $restore = ['status' => $sibling->status];
        foreach (['completed_at', 'completed_by', 'completed_on', 'updated_by'] as $column) {
            if (property_exists($task, $column)) {
                $restore[$column] = $sibling->{$column} ?? null;
            }
        }
        DB::table('talent_onboarding_tasks')->where('id', 1181)->update($restore);
    }
    if ($log) {
        DB::table('talent_onboarding_activity_log')->where('id', 127)->delete();
    }
    if ($case) {
        DB::table('talent_offboarding_cases')->where('id', 7)->delete();
    }
    if ($message) {
        DB::table('talent_candidate_messages')->where('id', 17)->delete();
    }
});

echo "\nreadback:\n";
printf("  template 4 exists: %s\n", DB::table('talent_offer_templates')->where('id', 4)->exists() ? 'YES' : 'no');
$t = DB::table('talent_onboarding_tasks')->where('id', 1181)->first();
printf("  task 1181: status %s, completed_at %s\n", $t->status, var_export($t->completed_at ?? null, true));
printf("  activity 127 exists: %s\n", DB::table('talent_onboarding_activity_log')->where('id', 127)->exists() ? 'YES' : 'no');
printf("  case 7 exists: %s\n", DB::table('talent_offboarding_cases')->where('id', 7)->exists() ? 'YES' : 'no');
printf("  message 17 exists: %s\n", DB::table('talent_candidate_messages')->where('id', 17)->exists() ? 'YES' : 'no');
printf("  recruiter of 1012 and 1013: %s\n", json_encode(DB::table('talent_job_applications')->whereIn('id', [1012, 1013])->pluck('recruiter_id', 'id')));

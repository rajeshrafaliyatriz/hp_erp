<?php
/*
 * READ-ONLY (helper H2, first-workflow run): the run history of the switched-on workflow of organisation 99201 as plain text: the workflow, its published version, every run with its steps,
 * and the notices and tasks those runs made. Sentinel data only; prints ids, statuses, sentences and times, no token and no contact detail.
 *
 *   php Docs/week-2026-12-28/evidence-s4/tools/fw_run_history.php
 */
require __DIR__ . '/fw_common.php';

use Illuminate\Support\Facades\DB;

fw_guard();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$wf = DB::table('g2g_automation')->where('sub_institute_id', FW_ORG)->where('template_key', 'competency.plan_overdue_follow_up')->whereNull('deleted_at')->first();
if ($wf === null) {
    echo "no workflow of this template in 99201\n";
    exit(1);
}
echo 'exported ', fw_utc(), "\n\n";
echo "== the workflow ==\n";
echo sprintf("#%d \"%s\" | organisation %d | module %s | scope %s | owner user %d | status %s | listens for %s | template %s | activated %s UTC | current version %d\n",
    $wf->id, $wf->name, $wf->sub_institute_id, $wf->module, $wf->scope_type, $wf->owner_user_id, $wf->status, $wf->trigger_event, $wf->template_key, $wf->activated_at, $wf->current_version_id);
$version = DB::table('g2g_automation_version')->where('id', $wf->current_version_id)->first();
echo sprintf("version %d published by user %d at %s UTC. Its sentence: %s\n", $version->version_no, $version->published_by, $version->published_at, $version->summary);
echo "its steps: ";
foreach ((json_decode($version->definition, true)['steps'] ?? []) as $step) {
    echo $step['key'], ' (', $step['type'], ' -> ', $step['params']['to'], ', due in ', $step['params']['due_in_days'] ?? '-', "d) ; ";
}
echo "\n\n== the runs ==\n";
foreach (DB::table('g2g_automation_run')->where('automation_id', $wf->id)->orderBy('id')->get() as $run) {
    $event = DB::table('g2g_event')->where('id', $run->event_id)->first(['id', 'idempotency_key', 'occurred_at']);
    echo sprintf("run #%d | %s | trigger %s | event #%d %s | about user %s | attempt %d | started %s | finished %s | records %d\n", $run->id, strtoupper($run->status), $run->trigger_kind, $run->event_id, $event->idempotency_key ?? '-', $run->subject_user_id, $run->attempt, $run->started_at, $run->finished_at, $run->records_affected);
    echo '        ', $run->status === 'succeeded' ? 'summary: ' . $run->summary : 'reason: ' . $run->reason, "\n";
    foreach (DB::table('g2g_automation_run_step')->where('run_id', $run->id)->orderBy('position')->get() as $step) {
        echo sprintf("        step %d %-13s %-10s %-9s records %d | %s\n", $step->position + 1, $step->step_key, $step->step_type, $step->status, $step->records_affected, $step->result ?? ('ERROR: ' . $step->error));
    }
}
echo "\n== the in-app notices the runs made (tenant 99201) ==\n";
foreach (DB::table('g2g_notification')->where('sub_institute_id', FW_ORG)->orderBy('id')->get() as $n) {
    echo sprintf("notice #%d | to user %d | %s | %s | reason %s | %s UTC\n        %s\n        %s\n", $n->id, $n->user_id, $n->channel, $n->event_type, $n->recipient_reason, $n->created_at, $n->subject, $n->body);
}
echo "\n== the tasks the runs made (tenant 99201) ==\n";
foreach (DB::table('task')->where('sub_institute_id', FW_ORG)->orderBy('id')->get() as $t) {
    echo sprintf("task #%d | to user %d from user %d | due %s | priority %s | status %s\n        %s\n        %s\n", $t->id, $t->task_allocated_to, $t->task_allocated, $t->task_date, $t->task_type, $t->status, $t->task_title, $t->task_description);
}

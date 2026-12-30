<?php
/*
 * Compares what the first-workflow run really left in the dev database (and printed) with expected-before-run.json, which was written BEFORE the run from the rules (helper H2,
 * 30 Dec 2026). One line per check: PASS, or FAIL with the expectation and the finding side by side. A difference is a finding to investigate, never a reason to edit the
 * expectation. Reads only; exit code 0 when every check passed.
 *
 *   php fw_compare.php outputs     the saved command outputs against the expected numbers and lines
 *   php fw_compare.php first       the database after the FIRST clock beat (also saves the counts it saw, to prove the second beat added nothing)
 *   php fw_compare.php second      the database after the SECOND beat: the same expectations, and the very same rows as after the first
 */
require __DIR__ . '/fw_common.php';

use Illuminate\Support\Facades\DB;

fw_guard();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$stage = $argv[1] ?? '';
$E = fw_expected();
$fails = 0;
$passes = 0;

function check(string $name, mixed $expected, mixed $found): void
{
    global $fails, $passes;
    if ($expected === $found) {
        $passes++;
        echo "PASS  $name\n";

        return;
    }
    $fails++;
    echo "FAIL  $name\n        expected: ", json_encode($expected, JSON_UNESCAPED_SLASHES), "\n        found:    ", json_encode($found, JSON_UNESCAPED_SLASHES), "\n";
}

function fill(string $text, array $values): string
{
    return strtr($text, $values);
}

// The saved outputs were piped through tee, so artisan's colour codes (ESC [ 32 m ...) are in them: they are not part of the sentence and are taken out before comparing.
$read = fn (string $file) => (string) preg_replace('/\x1b\[[0-9;]*m/', '', str_replace("\r", '', (string) file_get_contents(fw_dir() . '/' . $file)));

if ($stage === 'outputs') {
    $dry = $read('dry-run-switch-on.txt');
    $d = $E['totals']['dry_run_first_run'];
    $num = fn (string $re, string $text) => preg_match($re, $text, $m) ? $m[1] : null;
    check('dry run: plans that fit the rule today', (string) $d['fit'], $num('/plans that fit the rule today\s+(\d+)/', $dry));
    check('dry run: told about before', (string) $d['told_before'], $num('/told about before \(never again\)\s+(\d+)/', $dry));
    check('dry run: plans the next sweep would announce', (string) $d['announce'], $num('/plans the next sweep would announce\s+(\d+)/', $dry));
    check('dry run: with a manager to tell', (string) $d['with_manager'], $num('/person has a manager to tell\s+(\d+)/', $dry));
    check('dry run: no manager recorded', (string) $d['no_manager'], $num('/no manager recorded\s+(\d+)/', $dry));
    check('dry run: follow-up tasks', (string) $d['tasks'], $num('/follow-up tasks\s+(\d+)/', $dry));
    check('dry run: active people without a manager', $d['active_without_manager'], $num('/(\d+ of \d+) active people have no reporting manager recorded/', $dry));
    check('dry run: says no copy existed', true, str_contains($dry, 'no copy exists in this organisation'));
    check('dry run: wrote nothing (says so)', true, str_contains($dry, 'Dry run: nothing was written.'));

    $lastLine = fn (string $file) => trim((string) collect(explode("\n", trim($read($file))))->filter()->last());
    check('sweep dry run: last line', $E['totals']['sweep_dry_run_line'], $lastLine('sweep-dry-run.txt'));
    check('sweep real: line', $E['totals']['sweep_line'], $lastLine('sweep-real.txt'));
    check('sweep again: line', $E['totals']['sweep_second_line'], $lastLine('sweep-again.txt'));
    check('apply: made one workflow', 1, preg_match_all('/^Switched on: workflow #\d+/m', $read('apply-switch-on.txt')));
    check('apply again: made nothing', [0, true], [preg_match_all('/^Switched on:/m', $read('apply-again-switch-on.txt')), str_contains($read('apply-again-switch-on.txt'), 'Already there: nothing was written.')]);

    $tick1 = json_decode(trim(substr($read('tick-1.txt'), strlen('tick: '))), true);
    check('first beat: events read, matched, runs made', [5, 5, 5], [$tick1['events']['events'] ?? null, $tick1['events']['matched'] ?? null, $tick1['events']['runs'] ?? null]);
    check('first beat: runs claimed, succeeded, failed', [5, 4, 1], [$tick1['runs']['claimed'] ?? null, $tick1['runs']['succeeded'] ?? null, $tick1['runs']['failed'] ?? null]);
    if (is_file(fw_dir() . '/tick-2.txt')) {
        $tick2 = json_decode(trim(substr($read('tick-2.txt'), strlen('tick: '))), true);
        check('second beat: events read, runs made, runs claimed', [0, 0, 0], [$tick2['events']['events'] ?? null, $tick2['events']['runs'] ?? null, $tick2['runs']['claimed'] ?? null]);
    }
    echo "\n$passes passed, $fails failed\n";
    exit($fails === 0 ? 0 : 1);
}

if (! in_array($stage, ['first', 'second'], true)) {
    fwrite(STDERR, "usage: php fw_compare.php outputs|first|second\n");
    exit(2);
}

$org = $E['organisation'];
$hr = $E['people']['hr'];
$manager = $E['people']['manager'];
$owner = $E['people']['owner'];

// ─── the workflow ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
$workflows = DB::table('g2g_automation')->where('sub_institute_id', $org)->where('template_key', 'competency.plan_overdue_follow_up')->whereNull('deleted_at')->get();
check('exactly one workflow of this template in 99201, and it is switched on', [1, 'active', $owner, 'development_plan.overdue', 'tenant'], [$workflows->count(), $workflows[0]->status ?? null, isset($workflows[0]) ? (int) $workflows[0]->owner_user_id : null, $workflows[0]->trigger_event ?? null, $workflows[0]->scope_type ?? null]);
$wf = (int) ($workflows[0]->id ?? 0);
check('one published version', 1, DB::table('g2g_automation_version')->where('automation_id', $wf)->count());

// ─── per plan ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
$eventIds = [];
$runIds = [];
$noticeSubjects = [];
foreach ($E['plans'] as $plan) {
    $n = $plan['n'];
    $row = DB::table('s_competency_development_plans')->where('title', $plan['title'])->first();
    if ($row === null) {
        check("plan $n: the row exists", true, false);
        continue;
    }
    check("plan $n: the row is as inserted", [$plan['org'], $plan['person'], $plan['due'], $plan['status'], $plan['approval_status'], $plan['completed_at'], $plan['deleted']],
        [(int) $row->sub_institute_id, (int) $row->user_id, substr((string) $row->due_date, 0, 10), $row->status, $row->approval_status, $row->completed_at, $row->deleted_at !== null]);
    $id = (int) $row->id;

    // the event
    $key = 'development_plan.overdue:' . $plan['org'] . ':' . $id . ':' . $plan['due'];
    $events = DB::table('g2g_event')->where('type', 'development_plan.overdue')->where('entity_id', $id)->get();
    check("plan $n: " . ($plan['announced'] ? 'one event, with the sweep\'s key, no actor, about the plan\'s person' : 'no event'),
        $plan['announced'] ? [1, $key, null, $plan['person'], $plan['org']] : 0,
        $plan['announced'] ? [$events->count(), $events[0]->idempotency_key ?? null, isset($events[0]) && $events[0]->actor_id !== null ? (int) $events[0]->actor_id : null, isset($events[0]) ? (int) (json_decode($events[0]->payload, true)['user_id'] ?? 0) : null, isset($events[0]) ? (int) $events[0]->sub_institute_id : null] : $events->count());
    $event = $events[0] ?? null;
    if ($plan['announced'] && $event !== null) {
        $eventIds[$n] = (int) $event->id;
        $delivery = DB::table('g2g_event_delivery')->where('event_id', $event->id)->where('consumer', 'automation_runner')->get();
        check("plan $n: the clock's ledger row says done", [1, 'done'], [$delivery->count(), $delivery[0]->status ?? null]);
    }

    // the run
    $runs = $plan['announced'] && $event !== null ? DB::table('g2g_automation_run')->where('automation_id', $wf)->where('event_id', $event->id)->get() : collect();
    check("plan $n: " . ($plan['run'] === null ? 'no run' : 'one run, ' . $plan['run'] . ', about the person'), $plan['run'] === null ? [0, null, null] : [1, $plan['run'], $plan['person']],
        [$runs->count(), $runs[0]->status ?? null, isset($runs[0]) ? (int) $runs[0]->subject_user_id : null]);
    $run = $runs[0] ?? null;

    $subject = fill($E['texts']['notice_subject'], ['<person_name>' => $plan['person_name'], '<title>' => $plan['title']]);
    $values = ['<person_name>' => $plan['person_name'], '<title>' => $plan['title'], '<due_label>' => $plan['due_label'], '<notice_subject>' => $subject];
    if ($run !== null) {
        $runIds[$n] = (int) $run->id;
        $steps = DB::table('g2g_automation_run_step')->where('run_id', $run->id)->orderBy('position')->get();
        if ($plan['run'] === 'succeeded') {
            check("plan $n: run summary and records", [fill($E['texts']['run_summary'], $values), 2, null], [$run->summary, (int) $run->records_affected, $run->reason]);
            check("plan $n: both steps succeeded, in the order HR then manager", ['follow_up:succeeded', 'tell_manager:succeeded'], $steps->map(fn ($s) => $s->step_key . ':' . $s->status)->all());
        } else {
            check("plan $n: failed with the plain sentence", $E['texts']['failed_reason'], $run->reason);
            check("plan $n: HR step done, manager step failed with the same sentence", ['follow_up:succeeded', 'tell_manager:failed', $E['texts']['failed_reason']],
                [...$steps->map(fn ($s) => $s->step_key . ':' . $s->status)->all(), $steps[1]->error ?? null]);
        }
    }

    // the notice to the manager
    $notices = DB::table('g2g_notification')->where('sub_institute_id', $plan['org'])->where('event_type', 'automation.notice')->where('subject', $subject)->get();
    check("plan $n: " . ($plan['notice'] ? 'one in-app notice to the manager' : 'no notice'),
        $plan['notice'] ? [1, $manager, fill($E['texts']['notice_body'], $values), 'inapp', 'workflow'] : 0,
        $plan['notice'] ? [$notices->count(), isset($notices[0]) ? (int) $notices[0]->user_id : null, $notices[0]->body ?? null, $notices[0]->channel ?? null, $notices[0]->recipient_reason ?? null] : $notices->count());
    if ($plan['notice']) {
        $noticeSubjects[] = $subject;
    }

    // the task for HR
    $description = fill($E['texts']['task_description'], $values);
    $tasks = DB::table('task')->where('sub_institute_id', $plan['org'])->where('task_description', $description)->get();
    check("plan $n: " . ($plan['task'] ? 'one task to the HR manager' : 'no task'),
        $plan['task'] ? [1, $hr, fill($E['texts']['task_title'], $values), $owner, $E['task_due'], 'Medium', 'PENDING', 1] : 0,
        $plan['task'] ? [$tasks->count(), isset($tasks[0]) ? (int) $tasks[0]->task_allocated_to : null, $tasks[0]->task_title ?? null, isset($tasks[0]) ? (int) $tasks[0]->task_allocated : null, isset($tasks[0]) ? substr((string) $tasks[0]->task_date, 0, 10) : null, $tasks[0]->task_type ?? null, $tasks[0]->status ?? null,
            isset($tasks[0]) ? DB::table('task_management_idempotency_keys')->where('task_id', $tasks[0]->id)->count() : null] : $tasks->count());
}

// ─── totals ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
$T = $E['totals'];
check('totals: events of type development_plan.overdue in 99201 / 99202', [$T['events_overdue_99201'], $T['events_overdue_99202']],
    [DB::table('g2g_event')->where('type', 'development_plan.overdue')->where('sub_institute_id', 99201)->count(), DB::table('g2g_event')->where('type', 'development_plan.overdue')->where('sub_institute_id', 99202)->count()]);
check('totals: the clock\'s ledger rows on those events, all done', [$T['deliveries_done_for_those_events']], [DB::table('g2g_event_delivery')->whereIn('event_id', array_values($eventIds))->where('consumer', 'automation_runner')->where('status', 'done')->count()]);
check('totals: runs, succeeded, failed, steps', [$T['runs'], $T['runs_succeeded'], $T['runs_failed'], $T['run_steps']], [
    DB::table('g2g_automation_run')->where('automation_id', $wf)->count(), DB::table('g2g_automation_run')->where('automation_id', $wf)->where('status', 'succeeded')->count(),
    DB::table('g2g_automation_run')->where('automation_id', $wf)->where('status', 'failed')->count(), DB::table('g2g_automation_run_step')->whereIn('run_id', array_values($runIds))->count()]);
check('totals: in-app notices made by the workflow (all of 99201), all to the manager', [$T['notices_automation_99201'], $T['notices_to_manager']], [
    DB::table('g2g_notification')->where('sub_institute_id', $org)->where('event_type', 'automation.notice')->count(), DB::table('g2g_notification')->where('sub_institute_id', $org)->where('event_type', 'automation.notice')->where('user_id', $manager)->count()]);
check('totals: inbox rows of the dispatcher (events:react never ran)', $T['inbox_rows_development_plan_overdue'], DB::table('g2g_notification')->whereIn('sub_institute_id', [99201, 99202])->where('event_type', 'development_plan.overdue')->count());
check('totals: every notification row of the sentinel organisations is one of the workflow\'s', $T['notices_automation_99201'], DB::table('g2g_notification')->whereIn('sub_institute_id', [99201, 99202])->count());
check('totals: tasks in 99201, all to the HR manager, each with its idempotency key', [$T['tasks_99201'], $T['tasks_to_hr'], $T['task_idempotency_keys_99201']], [
    DB::table('task')->where('sub_institute_id', $org)->count(), DB::table('task')->where('sub_institute_id', $org)->where('task_allocated_to', $hr)->count(), DB::table('task_management_idempotency_keys')->where('sub_institute_id', $org)->count()]);
check('isolation: nothing at all was made in 99202 (events, runs, notices, tasks)', [0, 0, 0, 0], [
    DB::table('g2g_event')->where('sub_institute_id', 99202)->count(), DB::table('g2g_automation_run')->where('sub_institute_id', 99202)->count(),
    DB::table('g2g_notification')->where('sub_institute_id', 99202)->count(), DB::table('task')->where('sub_institute_id', 99202)->count()]);

// ─── the second beat added nothing ───────────────────────────────────────────────────────────────────────────────────────────────────
$snapshot = [
    'events' => DB::table('g2g_event')->whereIn('sub_institute_id', [99201, 99202])->orderBy('id')->pluck('id')->all(),
    'runs' => DB::table('g2g_automation_run')->where('automation_id', $wf)->orderBy('id')->pluck('id')->all(),
    'steps' => DB::table('g2g_automation_run_step')->whereIn('run_id', array_values($runIds))->orderBy('id')->pluck('id')->all(),
    'notices' => DB::table('g2g_notification')->whereIn('sub_institute_id', [99201, 99202])->orderBy('id')->pluck('id')->all(),
    'tasks' => DB::table('task')->whereIn('sub_institute_id', [99201, 99202])->orderBy('id')->pluck('id')->all(),
    'deliveries' => DB::table('g2g_event_delivery')->whereIn('event_id', DB::table('g2g_event')->whereIn('sub_institute_id', [99201, 99202])->pluck('id')->all() ?: [0])->orderBy('id')->pluck('id')->all(),
];
$file = fw_dir() . '/after-first-beat-ids.json';
if ($stage === 'first') {
    file_put_contents($file, json_encode(['at' => fw_utc(), 'ids' => $snapshot], JSON_PRETTY_PRINT) . "\n");
    echo "saved the ids of every row the first beat left (after-first-beat-ids.json)\n";
} else {
    $first = json_decode((string) file_get_contents($file), true)['ids'] ?? null;
    check('second beat: the very same rows as after the first beat (events, runs, steps, notices, tasks, ledger rows), nothing new', $first, $snapshot);
    $counts = array_map('count', $snapshot);
    // The two audit-line totals below are derived from the Audit::record calls in AutomationService and RunExecutor (read, not run), AFTER the first beat had printed its summary but before any
    // row was read: events of the two sentinel organisations = 2 that were there + 2 (workflow created, activated) + 5 (plans) + 4 (notices) + 4 (runs finished) + 1 (run failed) = 18;
    // clock ledger rows = 2 that were there + 5 (the five plan events) = 7.
    check('second beat: row counts', ['events' => 18, 'runs' => 5, 'steps' => 10, 'notices' => 4, 'tasks' => 5, 'deliveries' => 7], $counts);
}

echo "\n$passes passed, $fails failed\n";
exit($fails === 0 ? 0 : 1);

<?php
/**
 * Put a SENTINEL task back to known dates before a proof run (Track C only). DEV only; refuses any task whose tenant is not one of Track C's (99604, 99605, 99606, 99610).
 *
 *   php Docs/support-projects/_evidence/e2e/sp_c2_set_dates.php <task id> <due YYYY-MM-DD | null> [start YYYY-MM-DD | null] [--time=10:00:00-11:00:00 | --time=null]
 *
 * Writes only task_date, planned_start_date (and, with --time, time_start / time_end) of that one row, with the graph-outbox switch on. Prints the row afterwards. A proof that moves a task
 * (a drag) calls this first, so every run starts from the same state and a stale result of the previous run cannot be mistaken for a pass.
 */

require __DIR__ . '/c2_common.php';
c2_boot();

use Illuminate\Support\Facades\DB;

c2_guard('sp_c2_set_dates');
c2_graph_off();
$id = (int) ($argv[1] ?? 0);
$due = $argv[2] ?? null;
$start = ($argv[3] ?? 'null');
$time = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--time=')) {
        $time = substr($a, 7);
    }
}
$date = fn (?string $v) => ($v === null || $v === 'null' || str_starts_with((string) $v, '--')) ? null : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : throw new InvalidArgumentException("not a date: $v"));
if ($id <= 0 || $due === null) {
    fwrite(STDERR, "usage: php sp_c2_set_dates.php <task id> <due|null> [start|null] [--time=HH:MM:SS-HH:MM:SS|null]\n");
    exit(2);
}
$task = DB::table('task')->where('id', $id)->first(['id', 'sub_institute_id']);
if (! $task || ! in_array((int) $task->sub_institute_id, C2_ALLOWED, true)) {
    fwrite(STDERR, "refusing: task $id is not a Track C sentinel task (tenants " . implode(', ', C2_ALLOWED) . " only).\n");
    exit(2);
}
$update = ['task_date' => $date($due), 'planned_start_date' => $date($start)];
if ($time !== null) {
    [$ts, $te] = $time === 'null' ? [null, null] : explode('-', $time) + [1 => null];
    $update['time_start'] = $ts;
    $update['time_end'] = $te;
}
DB::table('task')->where('id', $id)->where('sub_institute_id', $task->sub_institute_id)->update($update);
$row = DB::table('task')->where('id', $id)->first(['id', 'task_title', 'task_date', 'planned_start_date', 'time_start', 'time_end', 'status']);
echo json_encode($row) . "\n";

<?php
/**
 * Sets a SENTINEL task's dates directly in the database, to stage a conflict (another person changed the task between the screen's read and the drop) or to put a task back to its starting dates.
 * DEV only; refuses live and any task of a non-sentinel tenant.
 *   php sp_task_set.php <task id> <due yyyy-mm-dd|null> [<start yyyy-mm-dd>|null]      ("null" empties that date; a start that is left out is not touched)
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

[$self, $id, $due, $start] = array_pad($argv, 4, null);
$isDate = static fn ($v) => $v === 'null' || (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v);
if (config('database.default') === 'live' || ! $id || ! $isDate($due) || ($start !== null && ! $isDate($start))) {
    fwrite(STDERR, "usage: php sp_task_set.php <id> <due|null> [<start>|null]; never on live\n");
    exit(2);
}
$row = DB::table('task')->where('id', (int) $id)->first(['sub_institute_id']);
if (! $row || (int) $row->sub_institute_id < 99000) {
    fwrite(STDERR, "not a sentinel task\n");
    exit(3);
}
$update = ['task_date' => $due === 'null' ? null : $due, 'updated_at' => now()];
if ($start !== null) {
    $update['planned_start_date'] = $start === 'null' ? null : $start;
}
DB::table('task')->where('id', (int) $id)->update($update);
echo "task $id set to due $due" . ($start !== null ? ", start $start" : '') . "\n";

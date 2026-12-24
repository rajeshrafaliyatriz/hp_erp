<?php
/**
 * Prints one task row (the columns the Task SLA proof needs) as JSON. Dev only; reads only; sentinel tenants only.
 *   php ms_task_row.php <task id>
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) { fwrite(STDERR, "REFUSED\n"); exit(2); }
$row = DB::table('task')->where('id', (int) ($argv[1] ?? 0))->where('sub_institute_id', '>=', 99000)->first(['id', 'sub_institute_id', 'task_title', 'task_date', 'time_start', 'time_end', 'task_type', 'task_allocated_to']);
echo json_encode($row ?: new stdClass(), JSON_PRETTY_PRINT), "\n";

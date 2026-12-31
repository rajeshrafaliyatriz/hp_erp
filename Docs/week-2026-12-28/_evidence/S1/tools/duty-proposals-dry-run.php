<?php
/**
 * S1 / B: THE "DUTY LINKS" PROPOSALS FOR ONE ORGANISATION ON THE DEVELOPMENT DATA, a dry run through the real service (App\Services\TaskManagement\DutyLinks::proposals, the code behind
 * `php artisan tasks:duty-link-proposals`), written as ids and scores only: no task text, no duty text, no name.
 *
 *   python -I docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools/w4db.py dev -- php <absolute path of this file> <org> [--out=<file.csv>]
 *
 * READ-ONLY BY CONSTRUCTION: the session is put in read-only mode first, the live host is refused, only SELECTs are issued, and nothing is linked (the service writes only through `link` and `skip`,
 * which this tool never calls).
 */
$root = dirname(__DIR__, 5);
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
// the HTTP kernel, not the console one: it does not load every artisan command, so another session's unfinished command cannot stop this tool
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Services\TaskManagement\DutyLinks;
use Illuminate\Support\Facades\DB;

if (! str_contains((string) config('database.connections.mysql.host'), '202.47.117.220')) {
    fwrite(STDERR, "REFUSED: this tool reads the development database only (the host is not the development host).\n");
    exit(2);
}
DB::statement('SET SESSION TRANSACTION READ ONLY');

$org = (int) ($argv[1] ?? 0);
$out = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--out=')) {
        $out = substr($a, 6);
    }
}
if ($org <= 0) {
    fwrite(STDERR, "usage: php duty-proposals-dry-run.php <organisation id> [--out=file.csv]\n");
    exit(2);
}

$links = new DutyLinks();
$result = $links->proposals($org, null, PHP_INT_MAX >> 8, 0, 100000);
$items = $result['items'];

$unlinked = (int) DB::table('task')->where('sub_institute_id', $org)->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('jobrole_task_id')->orWhere('jobrole_task_id', 0))->where('task_allocated_to', '>', 0)->count();
echo 'organisation ' . $org . ': tasks with no duty and an assignee: ' . $unlinked . '; read: ' . $result['scanned'] . '; with a proposal at or above ' . DutyLinks::PROPOSAL_THRESHOLD . ': ' . count($items) . "\n";

$bands = [];
foreach ([[0.9, '0.90 and over'], [0.7, '0.70 to 0.90'], [0.5, '0.50 to 0.70'], [0.0, 'below 0.50']] as [$floor, $name]) {
    $bands[$name] = 0;
}
foreach ($items as $item) {
    foreach ([[0.9, '0.90 and over'], [0.7, '0.70 to 0.90'], [0.5, '0.50 to 0.70'], [0.0, 'below 0.50']] as [$floor, $name]) {
        if ($item['score'] >= $floor) {
            $bands[$name]++;

            break;
        }
    }
}
foreach ($bands as $name => $count) {
    printf("  %-14s %d\n", $name, $count);
}
$people = count(array_unique(array_column($items, 'assignee_id')));
$duties = count(array_unique(array_column($items, 'duty_id')));
echo "  the proposals are for $people different people and name $duties different duties\n";

$lines = ['task_id,assignee_id,duty_id,score'];
foreach ($items as $item) {
    $lines[] = $item['task_id'] . ',' . $item['assignee_id'] . ',' . $item['duty_id'] . ',' . $item['score'];
}
$csv = implode("\n", $lines) . "\n";
echo 'sha256 of the CSV: ' . hash('sha256', $csv) . "\n";
if ($out !== null) {
    file_put_contents($out, $csv);
    echo "wrote $out\n";
}
echo "Nothing was written to the database.\n";

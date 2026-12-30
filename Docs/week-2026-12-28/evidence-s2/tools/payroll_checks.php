<?php
/**
 * S2 / F: two read-only checks of the payroll change on the DEV database (SELECT only, READ ONLY session, never the live host).
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/payroll_checks.php [--tenant=3] [--month=2026-10]
 *
 * 1. THE SATURDAY-LATE SQL ON MARIADB. `getSaturdayLateCount` got an optional list of dates to leave out (a Saturday that is the person's weekly off cannot be late). The unit
 *    tests stub the MariaDB date functions, so this runs the REAL method on the two punches the 22 Dec baseline names (organisation 3, person 6: Saturday 2025-12-13 09:30:44 and
 *    Saturday 2026-02-07 12:03:32, against a 09:00:00 start): without an exclusion each counts 1; with that Saturday excluded 0; with another date excluded still 1.
 * 2. THE QUERY BUDGET (F-121). Monthly Payroll once timed out because it asked the database a set of questions per employee. The weekly offs and holidays of the whole
 *    organisation are now loaded ONCE and handed to every `getTotalDays` call. This counts the statements: the one-time load, then the per-employee cost with that calendar handed
 *    in, then (for ten people) the cost when each call loads its own.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Payroll\PayrollController;
use App\Services\Attendance\WorkingDays;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: never the live host.\n");
    exit(2);
}
$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}
$tenant = (int) ($opt['tenant'] ?? 3);
$month = $opt['month'] ?? '2026-10';

$conn = DB::connection('mysql');
$conn->getPdo()->exec('SET SESSION TRANSACTION READ ONLY');
if ((int) $conn->selectOne('select @@session.tx_read_only as r')->r !== 1) {
    fwrite(STDERR, "not READ ONLY\n");
    exit(2);
}
$verbs = [];
$queries = 0;
DB::listen(function ($q) use (&$verbs, &$queries) {
    $verb = strtoupper(strtok(ltrim($q->sql), " (\n"));
    $verbs[$verb] = ($verbs[$verb] ?? 0) + 1;
    $queries++;
});

$ok = true;
$check = function (string $what, $expected, $got) use (&$ok) {
    $pass = $expected === $got;
    $ok = $ok && $pass;
    echo ($pass ? '[PASS] ' : '[FAIL] ') . $what . ' (expected ' . json_encode($expected) . ', got ' . json_encode($got) . ")\n";
};

$payroll = new PayrollController();

echo "== 1. the Saturday-late SQL on MariaDB (organisation 3, person 6)\n";
$check('2025-12, nothing excluded', 1, (int) $payroll->getSaturdayLateCount('2025-12-01', '2025-12-31', 6));
$check('2025-12, Saturday 13th excluded (it is a weekly off)', 0, (int) $payroll->getSaturdayLateCount('2025-12-01', '2025-12-31', 6, ['2025-12-13']));
$check('2025-12, another date excluded', 1, (int) $payroll->getSaturdayLateCount('2025-12-01', '2025-12-31', 6, ['2025-12-06', '2025-12-14']));
$check('2026-02, nothing excluded', 1, (int) $payroll->getSaturdayLateCount('2026-02-01', '2026-02-28', 6));
$check('2026-02, Saturday 7th excluded', 0, (int) $payroll->getSaturdayLateCount('2026-02-01', '2026-02-28', 6, ['2026-02-07']));

echo "\n== 2. the query budget, organisation $tenant, $month\n";
$from = $month . '-01';
$to = date('Y-m-t', strtotime($from));
$ids = $conn->table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
echo 'people: ' . count($ids) . "\n";

$before = $queries;
$t0 = microtime(true);
$calendars = WorkingDays::forUsers($tenant, $ids, $from, $to);
$loadQueries = $queries - $before;
printf("one-time load for the organisation: %d statements, %.2f s\n", $loadQueries, microtime(true) - $t0);

$request = fn (int $id) => new Request(['type' => 'API', 'sub_institute_id' => $tenant, 'syear' => (int) substr($month, 0, 4), 'from_date' => $from, 'to_date' => $to, 'emp_id' => $id]);

$before = $queries;
$t0 = microtime(true);
foreach ($ids as $id) {
    $payroll->getTotalDays($request($id), $tenant, $calendars[$id] ?? null);
}
$shared = $queries - $before;
printf("getTotalDays with the shared calendar, %d people: %d statements = %.2f per person, %.2f s\n", count($ids), $shared, $shared / max(count($ids), 1), microtime(true) - $t0);

$sample = array_slice($ids, 0, 10);
$before = $queries;
foreach ($sample as $id) {
    $payroll->getTotalDays($request($id), $tenant);
}
$own = $queries - $before;
printf("getTotalDays loading its own calendar, 10 people: %d statements = %.2f per person\n", $own, $own / 10);

$perPersonShared = $shared / max(count($ids), 1);
$check('with the calendar handed in, a person costs the same handful of statements as before (at most 8)', true, $perPersonShared <= 8);
$check('the organisation-wide load is one set of statements, not one per person (at most 25)', true, $loadQueries <= 25);

echo "\nstatements by verb: " . json_encode($verbs) . '; READ ONLY at the end: ' . ((int) $conn->selectOne('select @@session.tx_read_only as r')->r === 1 ? 'yes' : 'NO') . "\n";
$allSelect = array_diff(array_keys($verbs), ['SELECT', 'SET', 'SHOW']) === [];
$check('only SELECT-type statements were sent', true, $allSelect);
echo $ok ? "\nALL CHECKS PASSED\n" : "\nSOME CHECK FAILED\n";
exit($ok ? 0 : 1);

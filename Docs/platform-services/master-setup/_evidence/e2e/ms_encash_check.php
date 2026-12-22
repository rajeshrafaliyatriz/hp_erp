<?php
/**
 * READ-ONLY: what an approved encashment left behind for a sentinel person, and what PAYROLL ITSELF now says for the month (the real PayrollController::getEmpMonthlyData).
 *   php ms_encash_check.php <org letter A-D> <person> <Mon e.g. Dec> <year e.g. 2026> <financial-year start year e.g. 2026> <total payable days>
 * Refuses the live host. Prints numbers and names only.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Payroll\PayrollController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) { fwrite(STDERR, "REFUSED\n"); exit(2); }
[$script, $org, $person, $mon, $year, $fy, $days] = $argv + [null, 'C', 'priya', 'Dec', 2026, 2026, 26];
$m = json_decode(file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true)['orgs'][strtoupper($org)];
$tenant = (int) $m['tenant'];
$uid = (int) $m['users'][strtolower($person)];

echo "requests: ", json_encode(DB::table('hrms_leave_encashment')->where('sub_institute_id', $tenant)->where('user_id', $uid)->get(['id', 'leave_type_id', 'hundredths', 'status', 'payroll_month', 'payroll_year', 'basic_monthly', 'month_days', 'amount', 'decided_by'])), PHP_EOL;
echo "ledger encash rows: ", json_encode(DB::table('hrms_leave_ledger')->where('sub_institute_id', $tenant)->where('user_id', $uid)->where('kind', 'encash')->get(['kind', 'hundredths', 'effective_on', 'ref_key'])), PHP_EOL;
$head = DB::table('payroll_types')->where('sub_institute_id', $tenant)->where('payroll_name', 'Leave encashment')->first(['id', 'payroll_type', 'amount_type', 'day_count', 'status', 'sort_order']);
echo "pay head: ", json_encode($head), PHP_EOL;
$struct = DB::table('employee_salary_structures')->where('sub_institute_id', $tenant)->where('employee_id', $uid)->where('year', (int) $year)->first(['employee_salary_data']);
echo "head in the person's salary structure: ", $head && $struct ? json_encode(json_decode($struct->employee_salary_data, true)[$head->id] ?? 'ABSENT') : 'n/a', PHP_EOL;
echo "pay rows: ", json_encode(DB::table('hrms_emp_payroll_deduction')->where('sub_institute_id', $tenant)->where('employee_id', $uid)->get(['month', 'year', 'deduction_type', 'deduction_amount'])), PHP_EOL;

$req = new Request(['type' => 'API', 'sub_institute_id' => $tenant, 'emp_id' => $uid, 'month' => $mon, 'year' => (int) $fy, 'totalDay' => (int) $days]);
config(['session.driver' => 'array']);
$session = app('session')->driver();
$session->put('sub_institute_id', $tenant);
$session->put('user_id', 1);
$req->setLaravelSession($session);
$res = (new PayrollController())->getEmpMonthlyData($req);
$res = is_array($res) ? $res : (method_exists($res, 'getData') ? (array) $res->getData(true) : []);
echo "PAYROLL's own answer for $mon (payable days $days): total_payment = ", json_encode($res['total_payment'] ?? ($res['employeefinalDisplayData']['total_payment'] ?? null)), PHP_EOL;
foreach (['allowanceTypes', 'preparPayrollType'] as $k) {
    if (isset($res[$k])) { echo "  $k: ", substr(json_encode($res[$k]), 0, 600), PHP_EOL; }
}
echo "  salaryData: ", substr(json_encode($res['salaryData'] ?? null), 0, 900), PHP_EOL;

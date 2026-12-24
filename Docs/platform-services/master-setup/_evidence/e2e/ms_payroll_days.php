<?php
/**
 * READ-ONLY: the payroll day count (the real PayrollController::getTotalDays) for sentinel people and a month.
 *   php ms_payroll_days.php <org letter A-D> <person> <YYYY-MM>
 * Reads ids from ms_sentinel_manifest.json. Refuses the live host. Prints numbers only.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Payroll\PayrollController;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) { fwrite(STDERR, "REFUSED\n"); exit(2); }
[$script, $org, $person, $ym] = $argv + [null, 'A', 'priya', date('Y-m')];
$m = json_decode(file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true)['orgs'][strtoupper($org)];
$uid = $m['users'][strtolower($person)];
$dept = DB::table('tbluser')->where('id', $uid)->value('department_id');
$from = Carbon::createFromFormat('Y-m-d', $ym . '-01')->startOfMonth();
$req = new Request(['type' => 'API', 'sub_institute_id' => $m['tenant'], 'syear' => (int) $from->format('Y'), 'from_date' => $from->format('Y-m-d'), 'to_date' => (clone $from)->endOfMonth()->format('Y-m-d'), 'department_id' => $dept, 'emp_id' => $uid]);
$res = (new PayrollController())->getTotalDays($req, $m['tenant']);
echo strtoupper($org) . ' ' . $person . ' ' . $ym . ' payroll days = ' . $res['totalDays'] . '   ' . $res['json'] . "\n";

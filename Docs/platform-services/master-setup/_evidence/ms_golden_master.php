<?php
/**
 * Master Setup: GOLDEN MASTER of today's leave and payroll-day arithmetic (21 Dec 2026). READ-ONLY.
 *
 * Records what the CURRENT code returns, so that any later change can be compared byte for byte:
 *   - PayrollController::getTotalDays()  (the payroll day count: json + totalDays) per employee per month
 *   - LeaveAnalyticsService::balancesForEmployee()  (total / used / remaining per leave type) per employee per year
 *
 *   Record :  php docs/platform-services/master-setup/_evidence/ms_golden_master.php --tenants=3,6,7 --out=golden/gm-dev-20261221.json
 *   Compare:  php docs/platform-services/master-setup/_evidence/ms_golden_master.php --tenants=3,6,7 --compare=golden/gm-dev-20261221.json
 *
 * Options: --tenants=3,6,7 (default)  --months=2026-07,2026-08,... (default Jul-Dec 2026)  --years=2025,2026  --per-tenant=12 (employees)
 *
 * Safety: the two functions only read (read in source: PayrollController.php:3901-4170, LeaveAnalyticsService.php:201-241); every statement this script
 * itself runs is SELECT; it refuses the live host; output holds organisation id, employee id and numbers only (no names, no e-mails).
 * Paths in --out / --compare are relative to this script's folder.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\Payroll\PayrollController;
use App\Services\Leave\LeaveAnalyticsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$host = (string) config('database.connections.mysql.host');
if (str_contains($host, '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: never the live host.\n");
    exit(2);
}

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}
$tenants = array_map('intval', explode(',', $opt['tenants'] ?? '3,6,7'));
$months = explode(',', $opt['months'] ?? '2026-07,2026-08,2026-09,2026-10,2026-11,2026-12');
$years = array_map('intval', explode(',', $opt['years'] ?? '2025,2026'));
$perTenant = (int) ($opt['per-tenant'] ?? 12);

$conn = DB::connection('mysql');
$payroll = new PayrollController();
$leave = new LeaveAnalyticsService();

$rows = ['payroll_days' => [], 'balances' => []];

foreach ($tenants as $tenant) {
    $ids = [];
    foreach ([
        'select distinct user_id as u from hrms_emp_leaves where sub_institute_id = ? and user_id is not null order by user_id limit 100',
        'select distinct employee_id as u from hrms_leave_allocation where sub_institute_id = ? and employee_id is not null order by employee_id limit 100',
        "select distinct user_id as u from hrms_attendances where sub_institute_id = ? and day >= '2026-07-01' order by user_id limit 100",
    ] as $sql) {
        foreach ($conn->select($sql, [$tenant]) as $r) {
            $ids[(int) $r->u] = true;
        }
    }
    $ids = array_slice(array_keys($ids), 0, $perTenant);
    sort($ids);

    foreach ($ids as $uid) {
        $u = $conn->selectOne('select department_id from tbluser where id = ?', [$uid]);
        $dept = $u->department_id ?? null;

        foreach ($months as $ym) {
            $from = Carbon::createFromFormat('Y-m-d', $ym . '-01')->startOfMonth();
            $to = (clone $from)->endOfMonth();
            $req = new Request([
                'type' => 'API', 'sub_institute_id' => $tenant, 'syear' => (int) $from->format('Y'),
                'from_date' => $from->format('Y-m-d'), 'to_date' => $to->format('Y-m-d'),
                'department_id' => $dept, 'emp_id' => $uid,
            ]);
            try {
                $res = $payroll->getTotalDays($req, $tenant);
                $rows['payroll_days']["$tenant|$uid|$ym"] = ['totalDays' => (float) $res['totalDays'], 'json' => (string) ($res['json'] ?? '')];
            } catch (Throwable $e) {
                $rows['payroll_days']["$tenant|$uid|$ym"] = ['error' => get_class($e) . ': ' . substr($e->getMessage(), 0, 120)];
            }
        }

        foreach ($years as $year) {
            try {
                $rows['balances']["$tenant|$uid|$year"] = $leave->balancesForEmployee($tenant, $year, $uid);
            } catch (Throwable $e) {
                $rows['balances']["$tenant|$uid|$year"] = ['error' => get_class($e) . ': ' . substr($e->getMessage(), 0, 120)];
            }
        }
    }
}

ksort($rows['payroll_days']);
ksort($rows['balances']);
$meta = [
    'recorded_at' => date('c'),
    'tenants' => $tenants, 'months' => $months, 'years' => $years, 'per_tenant' => $perTenant,
    'git_head' => trim((string) @shell_exec('git -C ' . escapeshellarg(base_path()) . ' rev-parse --short HEAD')),
    'payroll_rows' => count($rows['payroll_days']), 'balance_rows' => count($rows['balances']),
];

if (isset($opt['compare'])) {
    $path = __DIR__ . '/' . $opt['compare'];
    $old = json_decode((string) file_get_contents($path), true);
    if (! $old) {
        fwrite(STDERR, "cannot read $path\n");
        exit(2);
    }
    $diff = [];
    foreach (['payroll_days', 'balances'] as $bucket) {
        $keys = array_unique(array_merge(array_keys($old['rows'][$bucket]), array_keys($rows[$bucket])));
        foreach ($keys as $k) {
            $a = json_encode($old['rows'][$bucket][$k] ?? null);
            $b = json_encode($rows[$bucket][$k] ?? null);
            if ($a !== $b) {
                $diff[] = "$bucket $k";
            }
        }
    }
    echo 'compared ' . ($meta['payroll_rows'] + $meta['balance_rows']) . ' rows against ' . $opt['compare'] . ': ' . (count($diff) === 0 ? 'IDENTICAL' : count($diff) . ' DIFFER') . "\n";
    foreach (array_slice($diff, 0, 15) as $d) {
        echo "  differs: $d\n";
    }
    exit(count($diff) === 0 ? 0 : 1);
}

$out = $opt['out'] ?? ('golden/gm-dev-' . date('Ymd') . '.json');
$path = __DIR__ . '/' . $out;
@mkdir(dirname($path), 0777, true);
file_put_contents($path, json_encode(['meta' => $meta, 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo 'recorded ' . $meta['payroll_rows'] . ' payroll-day rows and ' . $meta['balance_rows'] . ' balance rows -> ' . $out . ' (git ' . $meta['git_head'] . ")\n";

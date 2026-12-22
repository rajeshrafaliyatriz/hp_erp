# B: how to recompute payable days and Saturday-late from raw rows with the EXISTING code (read-only)

Tags: **[verified]** ran it, **[source]** read in source. Written 22 Dec 2026 by Stage-0 agent B.

## Verdict
The existing controller function CAN be run read-only [verified]. `PayrollController::getTotalDays(Request $request, ?int $tenantId)` (public, `app/Http/Controllers/Payroll/PayrollController.php:3901`) and `getSaturdayLateCount($from, $to, $userId)` (:4242) issue only SELECTs (`hrms_holidays`, `hrms_attendances`, `hrms_emp_leaves` + `tbluser` EXISTS, `general_data`, `tenant_setting` via `LeaveCountingPolicy`) and one pure helper, `calculateLeaveCounts` (:4206) [source, read in full]. They do not write, queue, mail, fire events or call HTTP. Passing `$tenantId` (as `monthlyPayrollCreate` does at :2892) avoids any token or session lookup, so no Laravel app boot, no HTTP request and no login is needed.

NEVER call: `monthlyPayrollStore` (:3257, writes payslips, PDFs, `document_library`), `monthlyPayrollPdf` (:2114, stores a PDF when called with `storeDoc`), `monthlyPayrollLock`, `deleteMonthlyPayrolls`, or any route; `monthlyPayrollCreate` (:2778-2930) only reads [source] but needs a logged-in session or token, so it is not a convenient route and was not called.

## How it was run (and how T1 should run it)
1. A tiny PHP-CLI script boots only Illuminate's database `Capsule` (no service providers, no `.env` loading by Laravel, no app boot), points the `DB` facade at one host, and instantiates `new PayrollController()` (no constructor).
2. Guard 1: `SET SESSION TRANSACTION READ ONLY` on that connection, then asserts `@@session.tx_read_only = 1` (aborts otherwise). The variable read 1 on both MariaDB 10.1 and 10.11 [verified]; a write should then be rejected by the server (error 1792) even if some code path tried one [inferred: I deliberately did not attempt a write to prove it].
3. Guard 2: a query listener tallies the first word of every statement; the run prints the tally and flags anything other than SELECT/SET. Result of the baseline runs: dev `SET 1, SELECT 22598`, db3 `SET 1, SELECT 24016`.
4. For each tenant-month it builds the request exactly as the two real callers do: the screen shape (`from_date`/`to_date` as Carbon objects, from `Carbon::createFromDate`, :2875-2879) and the payslip-PDF shape (`Y-m-d` strings, :2176-2194), and records both totals (they matched on every row).
5. Credentials: the script parses `C:\Users\MILAN\Downloads\hp_erp\.env` at run time (keys `DB_*` for dev and `DB3_*` for db3) and never prints them. Do not log the connection config.

Run: `php ss_b_recompute.php <dev|db3> <out.csv> [tenant] [Y-m]` from the hp_erp folder (it needs `vendor/autoload.php`). One host at a time; db3 takes about 10 minutes (remote latency), dev about 1.5 minutes.

## T1 on a local clone (new code, no risk to dev/db3)
- Load `B-inputs-*-<host>.csv` into a local scratch database (tables `hrms_attendances`, `hrms_emp_leaves`, `hrms_holidays`, `tbluser` columns in the roster file, `hrms_weekdays`, empty `general_data` and `tenant_setting`), point the harness at it (add a third host entry), run it with the NEW code, and diff against `B-recompute-<host>.csv`. Expected: 0 differences in `att_plus, holidays_plus, weekoff_plus, tot_leave_plus, sandwich_minus, lwp_minus, sat_late_minus, sat_late_count, total_days_screen, total_days_pdf`.
- The fixtures that live data cannot exercise (late 2nd Saturday with a cutoff of 0.5 and 1, `approved_lwp` half and full, month-spanning holiday, half-day holiday, department-scoped holiday, Sunday punch, duplicate punch row, soft-deleted rows, clamp and force-zero) must be inserted on the LOCAL clone only, inside a transaction that is rolled back, or into sentinel orgs 99901-99904 on a local database. Insert nothing on dev or db3 for T1.
- If T1 must run the same function against dev/db3 after the rebuild, use this harness unchanged (read-only guard on): it is the safe route.

## What is missing / limits [verified or stated]
- The harness runs the code in THIS working tree. Whether the code deployed behind dev and db3 equals it is [unverified].
- Months from Dec 2026 on are excluded (the screen uses `now()` as end date for the current month, :2876-2877; a recompute changes daily).
- Only users that exist in the tenant's `tbluser` are computed; a stored payslip whose employee id is not in `tbluser` (93 on dev, tenant 7) cannot be recomputed.
- `getTotalDays` ignores shifts and `hrms_weekdays`; the harness therefore does too, which is the point: it is the old system's output.

## Harness source (credentials are read from `.env`, never printed)

`ss_db.php` (helper; the harness only needs `ss_cfg`):
```php
<?php
// ss_ read-only DB helper. Parses .env at runtime; never prints credentials.
function ss_env(): array {
    $out = [];
    foreach (file('C:/Users/MILAN/Downloads/hp_erp/.env', FILE_IGNORE_NEW_LINES) as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#' || strpos($l, '=') === false) continue;
        [$k, $v] = explode('=', $l, 2);
        $v = trim($v);
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) $v = substr($v, 1, -1);
        $out[trim($k)] = $v;
    }
    return $out;
}
function ss_cfg(string $host): array {
    $e = ss_env();
    if ($host === 'dev') return ['h'=>$e['DB_HOST'],'p'=>$e['DB_PORT']??'3306','d'=>$e['DB_DATABASE'],'u'=>$e['DB_USERNAME'],'w'=>$e['DB_PASSWORD']];
    if ($host === 'db3') return ['h'=>$e['DB3_HOST'],'p'=>$e['DB3_PORT']??'3306','d'=>$e['DB3_DATABASE'],'u'=>$e['DB3_USERNAME'],'w'=>$e['DB3_PASSWORD']];
    throw new Exception('bad host');
}
```

`ss_b_recompute.php`:
```php
<?php
// ss_ B-agent: READ-ONLY recompute of payable days using the EXISTING PayrollController::getTotalDays.
// Guards: (1) session READ ONLY on the DB connection (server rejects any write, error 1792),
//         (2) every statement Laravel sends is tallied by verb and the tally is printed + asserted SELECT/SET only.
// Usage: php ss_b_recompute.php <dev|db3> <outfile.csv> [onlyTenant] [onlyYm]
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
require __DIR__.'/ss_db.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Http\Request;
use Carbon\Carbon;

date_default_timezone_set('UTC');
$host = $argv[1]; $out = $argv[2]; $onlyT = $argv[3] ?? null; $onlyYm = $argv[4] ?? null;
$c = ss_cfg($host);
$container = new Container();
$capsule = new Capsule($container);
$capsule->addConnection([
  'driver'=>'mysql','host'=>$c['h'],'port'=>$c['p'],'database'=>$c['d'],'username'=>$c['u'],'password'=>$c['w'],
  'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>'','strict'=>false,
  'options'=>[PDO::ATTR_EMULATE_PREPARES=>true, PDO::ATTR_TIMEOUT=>60],
]);
$capsule->setEventDispatcher(new Dispatcher($container));
$capsule->setAsGlobal();
$container->instance('db', $capsule->getDatabaseManager());
Facade::setFacadeApplication($container);
$conn = $capsule->getConnection();
$verbs = [];
$conn->listen(function ($q) use (&$verbs) { $v = strtoupper(strtok(ltrim($q->sql), " \t\n(")); $verbs[$v] = ($verbs[$v] ?? 0) + 1; });
$conn->statement('SET SESSION TRANSACTION READ ONLY');
$ro = $conn->select('select @@session.tx_read_only as ro')[0]->ro;
if ((int)$ro !== 1) { fwrite(STDERR, "GUARD NOT ACTIVE, abort\n"); exit(2); }

$ctl = new \App\Http\Controllers\Payroll\PayrollController();
$db = $capsule->getConnection();

// ---- tenant-month universe -------------------------------------------------
$tm = []; // "t|Y-m" => reasons
$add = function($t,$ym,$why) use (&$tm){ $tm["$t|$ym"][$why]=1; };
foreach ($db->select("SELECT DISTINCT sub_institute_id t, DATE_FORMAT(day,'%Y-%m') ym FROM hrms_attendances") as $r) $add($r->t,$r->ym,'attendance');
$mnum = ['jan'=>1,'feb'=>2,'mar'=>3,'apr'=>4,'may'=>5,'jun'=>6,'jul'=>7,'july'=>7,'aug'=>8,'sep'=>9,'oct'=>10,'nov'=>11,'dec'=>12];
foreach ($db->select("SELECT DISTINCT sub_institute_id t, month m, year y FROM employee_monthly_salary_data") as $r) $add($r->t, sprintf('%04d-%02d',$r->y,$mnum[strtolower($r->m)]), 'stored');
foreach ($db->select("SELECT sub_institute_id t, from_date f, to_date e FROM hrms_emp_leaves WHERE status IS NOT NULL AND status<>'cancelled'") as $r) {
  $d = Carbon::parse($r->f)->startOfMonth(); $e = Carbon::parse($r->e)->startOfMonth();
  for (; $d->lte($e); $d->addMonth()) $add($r->t,$d->format('Y-m'),'leave');
}
ksort($tm);
$excluded = [];
$fh = fopen($out,'w');
fputcsv($fh, ['host','tenant','ym','user_id','active','dept_id','att_rows','att_days','leave_rows','stored_rows','is_control',
  'att_plus','holidays_plus','weekoff_plus','tot_leave_plus','sandwich_minus','lwp_minus','sat_late_minus','sat_late_count','sat_cutoff','total_days_screen','total_days_pdf','stored_total_day','stored_vs_screen_diff','screen_vs_pdf_diff']);
$n=0;
foreach ($tm as $key=>$why) {
  [$t,$ym] = explode('|',$key);
  if ($onlyT !== null && (string)$t !== (string)$onlyT) continue;
  if ($onlyYm !== null && $ym !== $onlyYm) continue;
  if ($ym >= '2026-12') { $excluded[] = "$t $ym (".implode('+',array_keys($why)).")"; continue; }
  $from = Carbon::parse($ym.'-01')->startOfMonth(); $to = $from->copy()->endOfMonth();
  $f = $from->format('Y-m-d'); $e = $to->format('Y-m-d');
  $mn = $from->format('M');
  $att = []; foreach ($db->select("SELECT user_id u, COUNT(*) n, COUNT(DISTINCT day) dd FROM hrms_attendances WHERE sub_institute_id=? AND day BETWEEN ? AND ? GROUP BY user_id",[$t,$f,$e]) as $r) $att[(int)$r->u]=[(int)$r->n,(int)$r->dd];
  $lv = []; foreach ($db->select("SELECT user_id u, COUNT(*) n FROM hrms_emp_leaves WHERE sub_institute_id=? AND status IS NOT NULL AND status<>'cancelled' AND from_date<=? AND to_date>=? GROUP BY user_id",[$t,$e,$f]) as $r) $lv[(int)$r->u]=(int)$r->n;
  $st = []; foreach ($db->select("SELECT employee_id u, COUNT(*) n, MAX(total_day) td FROM employee_monthly_salary_data WHERE sub_institute_id=? AND year=? AND LOWER(month) IN (?,?) GROUP BY employee_id",[$t,(int)$from->format('Y'),strtolower($mn),strtolower($from->format('F'))]) as $r) $st[(int)$r->u]=[(int)$r->n,(float)$r->td];
  $users = []; foreach ($db->select("SELECT id, status, department_id FROM tbluser WHERE sub_institute_id=?",[$t]) as $r) $users[(int)$r->id]=['a'=>(int)$r->status,'d'=>$r->department_id];
  $ids = array_unique(array_merge(array_keys($att),array_keys($lv),array_keys($st)));
  $ctrl = [];
  $zeros = array_values(array_filter(array_keys($users), fn($i)=>$users[$i]['a']===1 && !in_array($i,$ids,true)));
  sort($zeros); foreach ($zeros as $z) { $ctrl[$z]=1; }
  $all = array_merge($ids, array_keys($ctrl)); sort($all);
  $cut = $db->table('general_data')->where('sub_institute_id',$t)->where('fieldname','sat_late_day')->value('fieldvalue');
  foreach ($all as $uid) {
    if (!isset($users[$uid])) continue; // not a tbluser of this tenant (cannot be paid by this tenant's run)
    $dept = $users[$uid]['d'];
    // screen path (monthlyPayrollCreate): Carbon objects, createFromDate keeps time of day
    $sf = Carbon::createFromDate((int)$from->format('Y'),(int)$from->format('n'),1); $se = $sf->copy()->endOfMonth();
    $r1 = $ctl->getTotalDays(new Request(['type'=>'API','sub_institute_id'=>$t,'syear'=>null,'from_date'=>$sf,'to_date'=>$se,'department_id'=>$dept,'emp_id'=>$uid]), (int)$t);
    // PDF path (monthlyPayrollPdf): strings
    $r2 = $ctl->getTotalDays(new Request(['type'=>'API','sub_institute_id'=>$t,'syear'=>null,'from_date'=>$f,'to_date'=>$e,'department_id'=>$dept,'emp_id'=>$uid]), (int)$t);
    $j = json_decode($r1['json'], true);
    $cnt = $ctl->getSaturdayLateCount($f, $e, $uid);
    $sd = isset($st[$uid]) ? $st[$uid][1] : '';
    fputcsv($fh, [$host,$t,$ym,$uid,$users[$uid]['a'],$dept,$att[$uid][0]??0,$att[$uid][1]??0,$lv[$uid]??0,$st[$uid][0]??0,isset($ctrl[$uid])?1:0,
      $j['att_+'],$j['holidays_+'],$j['weekoff_+'],$j['tot_leave_+'],$j['sandwich_-'],$j['lwp_-'],$j['sat_late-'],$cnt,$cut??'',
      $r1['totalDays'],$r2['totalDays'], $sd, ($sd===''?'':round($r1['totalDays']-$sd,2)), round($r1['totalDays']-$r2['totalDays'],2)]);
    $n++;
  }
}
fclose($fh);
$ro2 = $conn->select('select @@session.tx_read_only as ro')[0]->ro;
echo "host=$host rows=$n guard_before=$ro guard_after=$ro2\n";
echo "statement verbs: ".json_encode($verbs)."\n";
echo "excluded open/future tenant-months: ".(count($excluded)?implode('; ',$excluded):'none')."\n";
$bad = array_diff(array_keys($verbs), ['SELECT','SET']);
echo $bad ? "!!! NON-READ VERBS SEEN: ".implode(',',$bad)."\n" : "OK: only SELECT/SET statements were issued\n";
```

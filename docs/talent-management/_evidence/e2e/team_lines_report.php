<?php
/*
 * READ ONLY. How reliable are the reporting lines today, per organisation: would "a manager sees only their own team" leave line managers with nobody?   23 Dec 2026
 *
 *   php team_lines_report.php <mysql|live>        (NO e2e env: this uses the repository's own .env, so `mysql` is DEV and `live` is the live host)
 *
 * A READ ONLY transaction (the server itself refuses a write) and counts only: never a name, an address or a row. For each organisation that has line managers it prints
 *   - active people, and how many of them name a reporting manager (tbluser.reporting_manager_id)
 *   - line managers BY ROLE (reporting_manager, department_head), and how many of those have at least one direct report, and how many head a department (hrms_departments.head_user_id)
 *   - how many line managers would have NO team at all under the rule "direct and indirect reports + the departments they head"
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php team_lines_report.php <mysql|live>\n");
    exit(2);
}
$cfg = config("database.connections.$name");
if ($name === 'mysql' && in_array($cfg['host'], ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: 'mysql' is the local clone in this shell; run it without e2e_env.sh so it reads dev\n");
    exit(2);
}
DB::setDefaultConnection($name);
$db = DB::connection($name);
echo "host {$cfg['host']}, database {$cfg['database']}, server ", $db->selectOne('select version() as v')->v, "\n";
$db->statement('SET SESSION max_statement_time = 30');
$db->unprepared('START TRANSACTION READ ONLY');

$role = [];
foreach ($db->table('tbluser')->whereNotNull('user_profile_id')->groupBy('user_profile_id')->pluck('user_profile_id') as $profileId) {
    $role[(int) $profileId] = RoleKey::forProfileId((int) $profileId);
}

$people = $db->table('tbluser')->where('status', 1)->whereNull('terminated_date')->get(['id', 'sub_institute_id', 'user_profile_id', 'department_id', 'reporting_manager_id']);
$byTenant = [];
foreach ($people as $p) {
    $byTenant[(int) $p->sub_institute_id][] = $p;
}
$heads = [];
foreach ($db->table('hrms_departments')->whereNull('deleted_at')->whereNotNull('head_user_id')->where('head_user_id', '>', 0)->get(['id', 'sub_institute_id', 'head_user_id']) as $d) {
    $heads[(int) $d->head_user_id][] = (int) $d->id;
}

printf("%-6s %8s %10s | %9s %9s | %12s %12s %12s\n", 'org', 'active', 'name a mgr', 'line mgrs', 'with rep.', 'head a dept', 'no team', 'no team %');
$totals = ['mgr' => 0, 'noteam' => 0];
ksort($byTenant);
foreach ($byTenant as $tenant => $rows) {
    $line = array_values(array_filter($rows, fn ($p) => in_array($role[(int) $p->user_profile_id] ?? null, ['reporting_manager', 'department_head'], true)));
    if ($line === []) {
        continue;
    }
    $named = count(array_filter($rows, fn ($p) => (int) $p->reporting_manager_id > 0 && (int) $p->reporting_manager_id !== (int) $p->id));
    $reportsOf = [];
    foreach ($rows as $p) {
        if ((int) $p->reporting_manager_id > 0 && (int) $p->reporting_manager_id !== (int) $p->id) {
            $reportsOf[(int) $p->reporting_manager_id][] = (int) $p->id;
        }
    }
    $deptMembers = [];
    foreach ($rows as $p) {
        $deptMembers[(int) $p->department_id][] = (int) $p->id;
    }
    $withReports = 0;
    $headsDept = 0;
    $noTeam = 0;
    foreach ($line as $m) {
        $id = (int) $m->id;
        $hasReports = !empty($reportsOf[$id]);
        $headsOne = !empty($heads[$id]);
        $deptPeople = 0;
        foreach ($heads[$id] ?? [] as $deptId) {
            $deptPeople += count(array_diff($deptMembers[$deptId] ?? [], [$id]));
        }
        $withReports += $hasReports ? 1 : 0;
        $headsDept += $headsOne ? 1 : 0;
        $noTeam += (!$hasReports && $deptPeople === 0) ? 1 : 0;
    }
    $totals['mgr'] += count($line);
    $totals['noteam'] += $noTeam;
    printf("%-6s %8d %10d | %9d %9d | %12d %12d %11d%%\n", $tenant, count($rows), $named, count($line), $withReports, $headsDept, $noTeam, count($line) ? round(100 * $noTeam / count($line)) : 0);
}
printf("\nline managers in all organisations: %d, of which with NO team under the rule: %d\n", $totals['mgr'], $totals['noteam']);
$db->unprepared('ROLLBACK');

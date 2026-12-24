<?php
/*
 * BE-T, CR-5 data check (READ ONLY, SELECT only, counts only): how many accounts does the profile gate treat as administrators only because of the `is_admin` flag or the user name `adminuser`,
 * while RoleKey cannot resolve a role for them? Those accounts pass `profile:admin,hr,manager` (the gate of `advance`) but are narrowed to themself by PerformanceTeam.
 *   php bet_isadmin_probe.php <mysql|live>        (NO e2e env: the repository's own .env)
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php bet_isadmin_probe.php <mysql|live>\n");
    exit(2);
}
$cfg = config("database.connections.$name");
echo "host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
DB::setDefaultConnection($name);
$db = DB::connection($name);
$db->statement('SET SESSION max_statement_time = 20');
$db->unprepared('START TRANSACTION READ ONLY');
echo 'server ' . $db->selectOne('select version() as v')->v . "\n";

$users = $db->table('tbluser')->whereNull('deleted_at')
    ->where(function ($q) {
        $q->where('is_admin', 1)->orWhereRaw("LOWER(user_name) = 'adminuser'");
    })
    ->get(['id', 'sub_institute_id', 'user_profile_id', 'status', 'is_admin', 'user_name']);

$byTenant = [];
foreach ($users as $u) {
    $role = RoleKey::forProfileId($u->user_profile_id ? (int) $u->user_profile_id : null);
    $t = (string) $u->sub_institute_id;
    $byTenant[$t] ??= ['flagged' => 0, 'role_resolved' => 0, 'no_role' => 0, 'no_role_active' => 0];
    $byTenant[$t]['flagged']++;
    if ($role === null) {
        $byTenant[$t]['no_role']++;
        if ((int) $u->status === 1) {
            $byTenant[$t]['no_role_active']++;
        }
    } else {
        $byTenant[$t]['role_resolved']++;
    }
}
ksort($byTenant);
$total = ['flagged' => 0, 'no_role' => 0, 'no_role_active' => 0];
foreach ($byTenant as $t => $c) {
    foreach ($total as $k => $_) {
        $total[$k] += $c[$k];
    }
    if ($c['no_role'] > 0) {
        echo "tenant $t: flagged {$c['flagged']}, role resolved {$c['role_resolved']}, NO role {$c['no_role']} (active {$c['no_role_active']})\n";
    }
}
echo 'TOTAL flagged accounts ' . $total['flagged'] . ', without a resolvable role ' . $total['no_role'] . ' (active ' . $total['no_role_active'] . ")\n";
$db->unprepared('ROLLBACK');

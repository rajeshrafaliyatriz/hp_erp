<?php
/**
 * READ-ONLY (SELECT only), D1 (14 Dec 2026): do the rules of config/menu_rights_enforcement.php fit ONE database? For each rule: does the menu row it is judged by exist (live, not deleted),
 * which ids and statuses, and - because a role that holds nothing on that row would be refused on enforcement - how many ACTIVE people sit on roles that hold NO Add / Edit / Delete on it
 * (the people a switch to enforce would affect first). Counts only: no names, e-mails or phone numbers.
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_d1_rules_check.php --connection=mysql    (dev, 202.47.117.220)
 *   php Docs/platform-services/roles-permissions/_evidence/rp_d1_rules_check.php --connection=db3      (live, 128.199.17.97)
 *
 * The people listed are an UPPER BOUND on who a refusal could hit: every active non-administrator on a role without the right, whether or not that person ever calls the route
 * (most are plain employees, who never should). Read the HR-type keys first (hr_manager, hr_executive, reporting_manager, department_head, recruiter): those are the roles whose writes the route's
 * own gate (profile:admin,hr and so on) lets through today. The shadow log (rights:shadow-report) says who actually writes.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--connection=')) {
        $conn = substr($arg, strlen('--connection='));
    }
}
$hosts = ['db3' => '128.199.17.97', 'mysql' => '202.47.117.220'];
if (!isset($hosts[$conn ?? ''])) {
    fwrite(STDERR, "usage: --connection=db3|mysql\n");
    exit(2);
}
$db = DB::connection($conn);
if (config('database.connections.' . $conn . '.host') !== $hosts[$conn]) {
    fwrite(STDERR, "refusing: connection $conn does not point at {$hosts[$conn]}\n");
    exit(2);
}

$rules = config('menu_rights_enforcement.rules', []);
echo "connection=$conn host={$hosts[$conn]} rules=" . count($rules) . "\n\n";

$admins = $db->table('tbluserprofilemaster')->whereNull('deleted_at')->where('role_key', 'administrator')->pluck('id')->all();

foreach ($rules as $name => $rule) {
    $links = array_values(array_filter(array_map('strval', (array) ($rule['menu'] ?? []))));
    $rows = $db->table('tblmenumaster_g2g')->whereIn('access_link', $links)->get(['id', 'status', 'deleted_at', 'access_link']);
    $live = $rows->filter(fn ($r) => $r->deleted_at === null);

    echo str_pad($name, 26) . ' menu rows live=' . $live->count() . ' of ' . count($links) . ' screen(s) ids=' . $live->pluck('id')->implode(',') . ' status=' . $live->pluck('status')->unique()->implode(',') . "
";

    if ($live->isEmpty()) {
        echo str_repeat(' ', 27) . "!! no live menu row for " . implode(' | ', $links) . ": the rule cannot be judged on this host, so it never refuses here
";
        continue;
    }

    $ids = $live->pluck('id')->all();
    $holders = $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->where(fn ($q) => $q->where('can_add', 1)->orWhere('can_edit', 1)->orWhere('can_delete', 1))->pluck('profile_id')->unique()->all();

    // the people a refusal would reach: active, on a live role that is not an Administrator role and holds NONE of Add/Edit/Delete on any of the rule's screens, grouped by the role's key
    $byKey = [];
    foreach ($db->table('tbluser as u')->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')->whereNull('u.deleted_at')->where('u.status', 1)->whereNull('p.deleted_at')
        ->selectRaw('p.id pid, p.role_key rk, COUNT(*) n')->groupBy('p.id', 'p.role_key')->get() as $r) {
        if (in_array((int) $r->pid, $admins, true) || in_array((int) $r->pid, $holders, true)) {
            continue;
        }
        $key = $r->rk ?? '(no key)';
        $byKey[$key]['roles'] = ($byKey[$key]['roles'] ?? 0) + 1;
        $byKey[$key]['people'] = ($byKey[$key]['people'] ?? 0) + (int) $r->n;
    }
    ksort($byKey);

    echo str_repeat(' ', 27) . 'roles holding any of Add/Edit/Delete: ' . count($holders) . "; people on roles with NONE (role key: roles/people): "
        . implode(', ', array_map(fn ($k, $v) => "$k: {$v['roles']}/{$v['people']}", array_keys($byKey), $byKey)) . "
";
}

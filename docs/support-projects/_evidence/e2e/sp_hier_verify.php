<?php
/**
 * READ-ONLY verifier of tenant shape D (C1): is the world sp_hier_seed.php built really the world production would build? Every check can FAIL; exit 1 on any failure.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_hier_verify.php [--expect-support]
 *
 * It reads rows with SQL, and it asks the PRODUCT classes the questions production asks (GroupAccess::children / childOf / resolve, PersonalAccessTokenResolver::findToken), so a seed that
 * only LOOKS right (a row in the right table) but would not be honoured by the real code fails here. The session is READ ONLY: even the depth-rule probe (GroupAccess::attach with an illegal pair,
 * which must throw before it writes) cannot write; if the rule did NOT stop it, the database refuses the write and the check reports a failure instead of changing data.
 * `--expect-support` additionally requires the Support Projects world (sp_hier_support_world.php) to be present.
 */

require __DIR__ . '/c2_common.php';
c2_boot();

use App\Services\Group\GroupAccess;
use App\Support\PersonalAccessTokenResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$guard = c2_guard('sp_hier_verify');
DB::statement('SET SESSION TRANSACTION READ ONLY');
$manifest = c2_manifest_read(__DIR__ . '/sp_hier_manifest.json');
if (empty($manifest['users'])) {
    fwrite(STDERR, "no manifest: run sp_hier_seed.php first.\n");
    exit(2);
}
$sessionFile = $manifest['session_file'] ?? '';
$session = is_file($sessionFile) ? json_decode((string) file_get_contents($sessionFile), true) : [];

$checks = [];
$check = function (string $name, bool $ok, $detail = null) use (&$checks): void {
    $checks[$name] = ['result' => $ok ? 'PASS' : 'FAIL'] + ($detail !== null ? ['detail' => $detail] : []);
};
$HQ = 99604;
$B1 = 99605;
$B2 = 99606;
$u = $manifest['users'];

// 1. the tenants and the link
$rows = DB::table('school_setup')->whereIn('id', [$HQ, $B1, $B2])->orderBy('id')->get(['id', 'parent_sub_institute_id', 'deleted_at', 'syear'])->keyBy('id');
$check('S1 three school_setup rows exist and are live', $rows->count() === 3 && $rows->every(fn ($r) => $r->deleted_at === null), $rows->keys()->all());
$check('S2 the parent is top-level, both branches point at it', $rows->has($HQ) && $rows[$HQ]->parent_sub_institute_id === null && (int) ($rows[$B1]->parent_sub_institute_id ?? 0) === $HQ && (int) ($rows[$B2]->parent_sub_institute_id ?? 0) === $HQ);
$check('S3 GroupAccess::children(parent) is exactly the two branches', array_map(fn ($c) => (int) $c->id, GroupAccess::children($HQ)) === [$B1, $B2], array_map(fn ($c) => (int) $c->id, GroupAccess::children($HQ)));
$check('S4 childOf: a branch of the parent yes; the parent itself, the other branch as a parent, no',
    GroupAccess::childOf($HQ, $B1) !== null && GroupAccess::childOf($HQ, $B2) !== null && GroupAccess::childOf($HQ, $HQ) === null && GroupAccess::childOf($B1, $B2) === null);
$depth = 'not thrown';
try {
    GroupAccess::attach($B2, $B1);   // a branch as the parent of a branch: depth three, must be refused before any write
} catch (InvalidArgumentException $e) {
    $depth = 'refused: ' . $e->getMessage();
} catch (Throwable $e) {
    $depth = 'WRITE ATTEMPTED (read-only session refused it): ' . substr($e->getMessage(), 0, 80);
}
$check('S5 the depth rule refuses a branch under a branch (nothing written)', str_starts_with($depth, 'refused'), $depth);
$check('S6 every tenant runs school year 2025 and its term is open today', $rows->every(fn ($r) => $r->syear === '2025') && GroupAccess::termIsOpen($HQ) && GroupAccess::termIsOpen($B1) && GroupAccess::termIsOpen($B2));

// 2. authority and delegates
$grant = DB::table('group_admins')->where('parent_sub_institute_id', $HQ)->whereNull('revoked_at')->get();
$check('G1 exactly one live group_admins grant for the parent, held by d_ga', $grant->count() === 1 && (int) $grant[0]->user_id === (int) $u['d_ga']);
$del = DB::table('group_delegates')->whereIn('child_sub_institute_id', [$B1, $B2])->orderBy('child_sub_institute_id')->get();
$check('G2 one live delegate row per branch, home = d_ga, parent = the group', $del->count() === 2 && $del->every(fn ($d) => (int) $d->home_user_id === (int) $u['d_ga'] && (int) $d->parent_sub_institute_id === $HQ && $d->revoked_at === null));
$delUsers = DB::table('tbluser')->whereIn('id', $del->pluck('delegate_user_id')->all())->get(['id', 'sub_institute_id', 'status', 'group_home_user_id', 'email', 'user_profile_id']);
$adminProfiles = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', [$B1, $B2])->where('role_key', 'administrator')->pluck('id', 'sub_institute_id');
$check('G3 each delegate user lives IN its branch, status 0, marked with the home user, on that branch\'s administrator profile',
    $delUsers->count() === 2 && $delUsers->every(fn ($d) => (int) $d->status === 0 && (int) $d->group_home_user_id === (int) $u['d_ga'] && str_ends_with((string) $d->email, '@delegates.invalid')
        && (int) $d->user_profile_id === (int) ($adminProfiles[$d->sub_institute_id] ?? -1)));
$check('G4 two "enter" rows in group_switch_audit, none ended', DB::table('group_switch_audit')->whereIn('child_sub_institute_id', [$B1, $B2])->where('action', 'enter')->whereNull('ended_at')->count() === 2);

// 3. tokens: the session file's tokens resolve to the right person, and GroupAccess answers as it should
$tok = [];
foreach ($session as $key => $p) {
    $found = PersonalAccessTokenResolver::findToken($p['token']);
    $user = $found?->tokenable;
    $tok[$key] = $user ? ['user' => (int) $user->id, 'tenant' => (int) $user->sub_institute_id, 'actor' => GroupAccess::resolve($user)] : null;
}
$expectCount = 16;
$check('T1 the session file holds ' . $expectCount . ' personas and every token resolves to its own user and tenant',
    count($session) === $expectCount && ! in_array(null, $tok, true) && array_reduce(array_keys($tok), fn ($ok, $k) => $ok && $tok[$k]['user'] === (int) $session[$k]['user_id'] && $tok[$k]['tenant'] === (int) $session[$k]['tenant'], true));
$check('T2 GroupAccess::resolve: d_ga is the group admin of the parent (not inside a branch)', ($tok['d_ga']['actor'] ?? null) !== null && $tok['d_ga']['actor']->parentId === $HQ && $tok['d_ga']['actor']->delegate === null);
$check('T3 GroupAccess::resolve: each delegate token resolves to the same group admin, inside its branch',
    ($tok['d_ga_in_b1']['actor'] ?? null) !== null && ($tok['d_ga_in_b2']['actor'] ?? null) !== null && (int) $tok['d_ga_in_b1']['actor']->home->id === (int) $u['d_ga'] && (int) $tok['d_ga_in_b2']['actor']->home->id === (int) $u['d_ga']
    && (int) $tok['d_ga_in_b1']['actor']->delegate->sub_institute_id === $B1 && (int) $tok['d_ga_in_b2']['actor']->delegate->sub_institute_id === $B2);
$nonAdmins = ['d_pa', 'd_pe', 'd1_admin', 'd1_lead', 'd1_agent1', 'd1_agent2', 'd1_impl', 'd1_plain', 'd2_admin', 'd2_lead', 'd2_agent', 'd2_rollout', 'd2_plain'];
// (not `?? 'x'`: the null-coalescing operator treats a real null as "missing", which made the first version of this check fail vacuously)
$check('T4 GroupAccess::resolve is null for everybody else, including the parent\'s own administrator and each branch\'s administrator',
    array_reduce($nonAdmins, fn ($ok, $k) => $ok && is_array($tok[$k] ?? null) && array_key_exists('actor', $tok[$k]) && $tok[$k]['actor'] === null, true));

// 4. isolation of the data, tenant by tenant
$by = fn (string $table, string $col = 'sub_institute_id') => DB::table($table)->whereIn($col, [$HQ, $B1, $B2])->selectRaw("$col as t, count(*) as n")->groupBy($col)->pluck('n', 't')->map(fn ($v) => (int) $v)->all();
$expect3 = [$HQ => 3, $B1 => 3, $B2 => 3];
$tasks = $by('task');
$projects = $by('task_management_projects');
// With the Support Projects world (sp_hier_support_world.php, after the migrations) each BRANCH holds one more project and two more tasks (a due-only and a start+due task filed only in its Support Project).
$withSupport = ($manifest['support_world'] ?? []) !== [];
$wantTasks = $withSupport ? [$HQ => 3, $B1 => 5, $B2 => 5] : $expect3;
$wantProjects = $withSupport ? [$HQ => 1, $B1 => 2, $B2 => 2] : [$HQ => 1, $B1 => 1, $B2 => 1];
$check('D1 the world: three tasks and one project in each tenant (a branch with a Support Project: five tasks, two projects)', ($manifest['world'] ?? []) === [] || ($tasks === $wantTasks && $projects === $wantProjects), ['tasks' => $tasks, 'projects' => $projects, 'with_support_world' => $withSupport]);
$check('D2 the departments of the two branches have different names (and the parent\'s differ from both)', (function () {
    $names = DB::table('hrms_departments')->whereIn('sub_institute_id', [99604, 99605, 99606])->get(['sub_institute_id', 'department'])->groupBy('sub_institute_id')->map(fn ($g) => $g->pluck('department')->all())->all();

    return count($names) === 3 && count(array_unique(array_merge(...array_values($names)))) === count(array_merge(...array_values($names)));
})());
$cross = DB::select('SELECT pt.id FROM task_management_project_tasks pt JOIN task t ON t.id = pt.task_id JOIN task_management_projects p ON p.id = pt.project_id WHERE t.sub_institute_id <> p.sub_institute_id AND p.sub_institute_id IN (99604, 99605, 99606)');
$check('D3 no task is filed under a project of another tenant', $cross === []);
$tickets = $by('crm_tickets');
$orgs = $by('crm_organizations');
$check('D4 CRM: two organisations and two tickets in each branch, one of each in the parent', ($manifest['crm']['tickets'] ?? []) === [] || ($tickets === [$HQ => 1, $B1 => 2, $B2 => 2] && $orgs === [$HQ => 1, $B1 => 2, $B2 => 2]), ['tickets' => $tickets, 'orgs' => $orgs]);
$tooMany = DB::table('crm_tickets as k')->join('crm_organizations as o', 'o.id', '=', 'k.organization_id')->whereIn('k.sub_institute_id', [$HQ, $B1, $B2])->whereColumn('o.sub_institute_id', '<>', 'k.sub_institute_id')->count();
$check('D5 every ticket points at an organisation of its own tenant', $tooMany === 0);

// 5. rights
// The Support Projects and Tickets leaf rows are written explicitly and deterministically by sp_hier_grant.php (and judged by the permission matrix), so the "copy of the real rights" comparison leaves them out.
$supportMenus = DB::table('tblmenumaster_g2g')->whereIn('access_link', ['/module/crm/support/projects', '/module/crm/support/tickets'])->pluck('id')->all();
$rights = DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', array_values($manifest['profile_ids']))->whereNotIn('menu_id', $supportMenus)->selectRaw('profile_id, count(*) n')->groupBy('profile_id')->pluck('n', 'profile_id')->map(fn ($v) => (int) $v)->all();
$p = $manifest['profile_ids'];
$srcAdmin = (int) DB::table('tblgroupwise_rights_g2g')->where('profile_id', C2_SOURCE_ADMIN_PROFILE)->whereNotIn('menu_id', $supportMenus)->count();
$srcEmp = (int) DB::table('tblgroupwise_rights_g2g')->where('profile_id', C2_SOURCE_EMPLOYEE_PROFILE)->whereNotIn('menu_id', $supportMenus)->count();
$check('R1 admin profiles carry a copy of the real Admin rights, employee and head profiles a copy of the Employee rights, the plain profiles none',
    ($rights[$p['HQ_admin']] ?? 0) === $srcAdmin && ($rights[$p['B1_admin']] ?? 0) === $srcAdmin && ($rights[$p['B2_admin']] ?? 0) === $srcAdmin
    && ($rights[$p['HQ_emp']] ?? 0) === $srcEmp && ($rights[$p['B1_emp']] ?? 0) === $srcEmp && ($rights[$p['B1_head']] ?? 0) === $srcEmp && ($rights[$p['B2_emp']] ?? 0) === $srcEmp && ($rights[$p['B2_head']] ?? 0) === $srcEmp
    && ! isset($rights[$p['B1_plain']]) && ! isset($rights[$p['B2_plain']]), ['source_admin' => $srcAdmin, 'source_employee' => $srcEmp]);

// 6. the graph outbox stayed quiet and the tables holding rows are the expected family
$outbox = (int) DB::table('g2g_graph_outbox')->whereIn('sub_institute_id', [$HQ, $B1, $B2])->count();
$check('O1 the graph outbox holds nothing for the sentinel tenants (the session switch worked)', $outbox === 0, $outbox);
$holding = c2_tables_holding(c2_tenant_tables(), C2_HIER_TENANTS);
$check('O2 only tables of the expected family hold sentinel rows (no stray writer)', array_diff($holding, ['academic_year', 'crm_organizations', 'crm_tickets', 'hrms_departments', 'task', 'task_management_projects', 'task_management_workstreams',
    'tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'g2g_event', 'g2g_audit_change', 'task_management_project_tickets']) === [], $holding);

// 7. the Support Projects world (after the migrations), only when asked for
if (in_array('--expect-support', $argv, true)) {
    $has = Schema::hasColumn('task_management_projects', 'project_kind');
    $sup = $has ? DB::table('task_management_projects')->whereIn('sub_institute_id', [$B1, $B2])->where('project_kind', 'SUPPORT')->get(['id', 'sub_institute_id', 'parent_project_id', 'crm_organization_id']) : collect();
    $check('P1 a Support Project in each branch, under that branch\'s main project, with a customer of that branch',
        $has && $sup->count() === 2 && $sup->every(fn ($s) => (int) DB::table('task_management_projects')->where('id', $s->parent_project_id)->value('sub_institute_id') === (int) $s->sub_institute_id
            && (int) DB::table('crm_organizations')->where('id', $s->crm_organization_id)->value('sub_institute_id') === (int) $s->sub_institute_id), $has ? $sup->all() : 'project_kind column missing: migrations not applied');
}

$fail = array_filter($checks, fn ($c) => $c['result'] !== 'PASS');
echo json_encode(['database' => $guard['host'] . '/' . $guard['database'], 'checks' => $checks, 'summary' => ['checks' => count($checks), 'failed' => count($fail)]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit($fail === [] ? 0 : 1);

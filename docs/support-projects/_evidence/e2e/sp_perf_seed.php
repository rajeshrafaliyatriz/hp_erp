<?php
/**
 * C2 - THE PERFORMANCE FIXTURE (tenant 99610): 600 tasks shaped like the real data, for the Gantt's budget (drag commit, query count, render time). DEV only, deterministic, chunked.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_perf_seed.php <session-file.json OUTSIDE the repository> [--base=2026-12-14]
 *   php Docs/support-projects/_evidence/e2e/sp_perf_counts.php            (the reader: counts per table, every number checked; exit 1 on a deviation)
 *   php Docs/support-projects/_evidence/e2e/sp_perf_cleanup.php [--dry-run]
 *   php Docs/support-projects/_evidence/e2e/sp_perf_finish.php            (after the Support Projects migrations: marks the three Support Projects and links the ten tickets)
 *
 * WHAT IS IN IT (all rows carry sub_institute_id 99610, school year 2025; every number is fixed, only the dates move with --base):
 *   people      40 in 5 departments (8 each); u01 is the administrator, u09 / u17 / u25 / u33 the other department heads, the rest employees. Tokens for four of them (p_admin, p_head, p_agent1, p_agent2).
 *   projects    8: one main (STANDARD), three that become Support Projects under it (sp1 sp2 sp3; each has its own customer organisation), four standard (s1..s4). Until the migrations of CONTRACT section 3
 *               have run on dev, all eight are ordinary rows (project_kind does not exist yet); sp_perf_finish.php (or this script, when the columns already exist) marks the three.
 *   tasks       600 `task` rows: 596 filed in a project (main 100, sp1 126, sp2 110, sp3 90, s1 60, s2 50, s3 40, s4 20) + 4 that belong to tickets (task_links, source ticket, NOT filed in a
 *               project: CONTRACT D3 derives them on the ticket's row). SP-13 shape, exact counts: 420 due only (70%), 120 one-day span (20%), 48 multi-day (8%), 12 undated (2%).
 *               36 carry a time of day, 30 are COMPLETED, exactly 5 are overdue as of --base (pending or in progress, due 1-12 days before it). Nothing is filed in two projects.
 *   dependencies 60 (FS 44, SS 6, FF 5, SF 5; lags -1..5), 8 of them between two due-only tasks (3 on the same due date, as 19 of the 22 real edges are; 2 where the successor is due BEFORE the
 *               predecessor; 3 ordinary, successor due 1-14 days later), the other 52 between tasks that have both dates. Every edge joins two tasks of ONE project and points from a lower to a higher slot number, so there is no cycle.
 *   milestones  12 (main 2, sp1..sp3 2 each, s1..s4 1 each).
 *   tickets     30 across 5 customer organisations (4 with none): 10 linked to a Support Project (sp1 4, sp2 3, sp3 3, always a ticket of the project's own customer), 4 of those 10 have a task of
 *               their own (task_links). The link rows (task_management_project_tickets) are written only when that table exists; otherwise sp_perf_finish.php writes them later.
 * The PRNG is a 32-bit xorshift written in this file (not mt_rand), so the same seed gives the same fixture on any PHP version. Bulk writes go in chunks of 100 rows.
 * Tokens go to the session file the caller names (3 hours) and are never printed. Ids (no secrets) go to sp_perf_manifest.json.
 */

require __DIR__ . '/c2_common.php';
c2_boot();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

final class C2Rng
{
    private int $x;

    public function __construct(int $seed)
    {
        $this->x = ($seed & 0xFFFFFFFF) ?: 2463534242;
        for ($i = 0; $i < 12; $i++) {
            $this->u32();
        }
    }

    public function u32(): int
    {
        $x = $this->x;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;

        return $this->x = $x & 0xFFFFFFFF;
    }

    public function float(): float
    {
        return $this->u32() / 4294967296.0;
    }

    public function int(int $min, int $max): int
    {
        return $min + (int) floor($this->float() * ($max - $min + 1));
    }

    public function pick(array $a)
    {
        return $a[$this->int(0, count($a) - 1)];
    }

    public function shuffle(array $a): array
    {
        for ($i = count($a) - 1; $i > 0; $i--) {
            $j = $this->int(0, $i);
            [$a[$i], $a[$j]] = [$a[$j], $a[$i]];
        }

        return $a;
    }
}

const PERF = 99610;
const SEED = 20261215;

$sessionFile = $argv[1] ?? null;
$base = '2026-12-14';
foreach ($argv as $a) {
    if (str_starts_with($a, '--base=')) {
        $base = substr($a, 7);
    }
}
if (! $sessionFile || str_starts_with($sessionFile, '--') || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $base)) {
    fwrite(STDERR, "usage: php sp_perf_seed.php <session-file.json outside the repo> [--base=YYYY-MM-DD]\n");
    exit(2);
}
$repo = str_replace('\\', '/', dirname(__DIR__, 4));
$sessionAbs = str_replace('\\', '/', (string) (realpath(dirname($sessionFile)) ?: dirname($sessionFile))) . '/' . basename($sessionFile);
if (stripos($sessionAbs, $repo . '/') === 0) {
    fwrite(STDERR, "refusing to run: the session file holds tokens and must live OUTSIDE the repository.\n");
    exit(2);
}
$guard = c2_guard('sp_perf_seed');
c2_assert_empty(C2_PERF_TENANTS, 'sp_perf_cleanup.php');
c2_graph_off();
$t0 = microtime(true);
$rng = new C2Rng(SEED);

$day = function (int $offset) use ($base): string {
    return (new DateTimeImmutable($base . ' 00:00:00', new DateTimeZone('UTC')))->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d');
};

// ---------------------------------------------------------------- the plan
$PROJECTS = [
    'main' => ['name' => 'PERF Main Implementation', 'kind' => 'STANDARD', 'tasks' => 100, 'start' => 0, 'end' => 107, 'dept' => 0, 'edges' => 10, 'dueonly_edges' => 2, 'milestones' => 2],
    'sp1' => ['name' => 'PERF Support Project 1', 'kind' => 'SUPPORT', 'tasks' => 126, 'start' => 0, 'end' => 91, 'dept' => 1, 'edges' => 14, 'dueonly_edges' => 2, 'milestones' => 2, 'org' => 'C1', 'parent' => 'main'],
    'sp2' => ['name' => 'PERF Support Project 2', 'kind' => 'SUPPORT', 'tasks' => 110, 'start' => 7, 'end' => 102, 'dept' => 2, 'edges' => 11, 'dueonly_edges' => 1, 'milestones' => 2, 'org' => 'C2', 'parent' => 'main'],
    'sp3' => ['name' => 'PERF Support Project 3', 'kind' => 'SUPPORT', 'tasks' => 90, 'start' => 21, 'end' => 107, 'dept' => 3, 'edges' => 9, 'dueonly_edges' => 1, 'milestones' => 2, 'org' => 'C3', 'parent' => 'main'],
    's1' => ['name' => 'PERF Standard Project 1', 'kind' => 'STANDARD', 'tasks' => 60, 'start' => -7, 'end' => 88, 'dept' => 4, 'edges' => 6, 'dueonly_edges' => 1, 'milestones' => 1],
    's2' => ['name' => 'PERF Standard Project 2', 'kind' => 'STANDARD', 'tasks' => 50, 'start' => 3, 'end' => 95, 'dept' => 0, 'edges' => 5, 'dueonly_edges' => 1, 'milestones' => 1],
    's3' => ['name' => 'PERF Standard Project 3', 'kind' => 'STANDARD', 'tasks' => 40, 'start' => 10, 'end' => 80, 'dept' => 1, 'edges' => 3, 'dueonly_edges' => 0, 'milestones' => 1],
    's4' => ['name' => 'PERF Standard Project 4', 'kind' => 'STANDARD', 'tasks' => 20, 'start' => 14, 'end' => 60, 'dept' => 2, 'edges' => 2, 'dueonly_edges' => 0, 'milestones' => 1],
];
$DEPTS = ['Implementation Desk', 'Client Services', 'Engineering', 'Training', 'Quality'];
$WS = ['Setup', 'Data', 'Configuration', 'Rollout', 'Adoption'];
$BASE_TITLES = ['Clean the source workbook', 'Create institutes and centres', 'Create departments', 'Map job roles', 'Dry-run the import', 'Rehearse in a rolled-back transaction', 'Apply per institute',
    'Verify with the consistency check', 'Set reporting lines', 'Check the employee directory', 'Configure roles and rights', 'Import leave balances', 'Set up attendance rules', 'Configure task templates',
    'Train the administrators', 'Train the managers', 'Collect sign-off', 'Run the pilot with one centre', 'Fix the data issues from the pilot', 'Prepare the go-live checklist', 'Test the rollback',
    'Review the audit trail', 'Set up the support queue', 'Document the hand-over', 'Plan the second wave', 'Confirm the invite list', 'Check the reports', 'Close the open questions'];
$UNITS = ['NAEMD', 'NASM', 'LSI', 'NAFDI', 'IMSR', 'GAPA', 'NAMG', 'Group'];

$manifest = ['purpose' => 'Track C performance fixture (tenant 99610)', 'database' => $guard['host'] . '/' . $guard['database'], 'tenant' => PERF, 'seed' => SEED, 'base' => $base, 'created_at' => date('c'),
    'projects' => [], 'departments' => [], 'users' => [], 'orgs' => [], 'tickets' => [], 'samples' => [], 'counts' => []];
$session = [];

DB::transaction(function () use (&$manifest, &$session, $rng, $day, $base, $PROJECTS, $DEPTS, $WS, $BASE_TITLES, $UNITS) {
    // -- the organisation
    DB::table('school_setup')->insert(['id' => PERF, 'SchoolName' => 'SP TEST PERFORMANCE FIXTURE (delete me)', 'ShortCode' => 'SPPF', 'syear' => '2025', 'created_at' => now(), 'updated_at' => now()]);
    c2_put('academic_year', ['sub_institute_id' => PERF, 'syear' => '2025', 'title' => 'Academic Year 2025-2026', 'start_date' => '2025-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);

    // -- profiles, departments, people
    $profile = function (string $name, string $roleKey, string $scope): int {
        return c2_put('tbluserprofilemaster', ['parent_id' => null, 'name' => $name, 'description' => 'SP perf role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => PERF, 'client_id' => null, 'role_key' => $roleKey,
            'data_scope' => $scope, 'is_system' => null, 'created_at' => now(), 'updated_at' => now()]);
    };
    $pAdmin = $profile('Admin', 'administrator', 'organization');
    $pHead = $profile('Department head', 'department_head', 'organization');
    $pEmp = $profile('Employee', 'employee', 'self');
    $manifest['profiles'] = ['admin' => $pAdmin, 'head' => $pHead, 'employee' => $pEmp];
    $deptId = [];
    foreach ($DEPTS as $i => $name) {
        $deptId[$i] = c2_put('hrms_departments', ['department' => $name, 'sub_institute_id' => PERF, 'status' => 1, 'is_calculated' => 0, 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['departments'][$name] = $deptId[$i];
    }
    $hash = Hash::make(bin2hex(random_bytes(12)));
    $userRows = [];
    for ($n = 1; $n <= 40; $n++) {
        $d = intdiv($n - 1, 8);
        $first = ($n - 1) % 8 === 0;
        $key = sprintf('u%02d', $n);
        $userRows[] = ['user_name' => 'sp_c2_perf_' . $key, 'email' => 'sp_c2_perf_' . $key . '@sp-test.invalid', 'password' => $hash, 'first_name' => 'Perf' . $key, 'last_name' => 'SPTest', 'sub_institute_id' => PERF,
            'user_profile_id' => $n === 1 ? $pAdmin : ($first ? $pHead : $pEmp), 'department_id' => $deptId[$d], 'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now()];
    }
    c2_put_many('tbluser', $userRows, 40);
    $users = DB::table('tbluser')->where('sub_institute_id', PERF)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();   // u01..u40 in insertion order
    foreach ($users as $i => $id) {
        $manifest['users'][sprintf('u%02d', $i + 1)] = $id;
    }
    for ($d = 0; $d < 5; $d++) {
        $headId = $users[$d * 8];
        DB::table('hrms_departments')->where('id', $deptId[$d])->update(['head_user_id' => $headId]);
        for ($k = 1; $k < 8; $k++) {
            DB::table('tbluser')->where('id', $users[$d * 8 + $k])->update(['reporting_manager_id' => $headId]);
        }
    }
    c2_copy_rights(C2_SOURCE_ADMIN_PROFILE, $pAdmin, PERF);
    c2_copy_rights(C2_SOURCE_EMPLOYEE_PROFILE, $pHead, PERF);
    c2_copy_rights(C2_SOURCE_EMPLOYEE_PROFILE, $pEmp, PERF);
    foreach (['p_admin' => 0, 'p_head' => 8, 'p_agent1' => 2, 'p_agent2' => 3] as $key => $idx) {
        $uid = $users[$idx];
        $profileId = $idx === 0 ? $pAdmin : ($idx === 8 ? $pHead : $pEmp);
        $role = $idx === 0 ? 'administrator' : ($idx === 8 ? 'department_head' : 'employee');
        $session[$key] = ['user_id' => $uid, 'tenant' => PERF, 'profile_id' => $profileId, 'role_key' => $role, 'kind' => 'user', 'org_name' => 'SP TEST PERFORMANCE FIXTURE', 'token' => c2_token(tbluserModel::findOrFail($uid), 'sp-c2-perf'),
            'user_name' => 'sp_c2_perf_' . sprintf('u%02d', $idx + 1), 'first_name' => 'Perf' . sprintf('u%02d', $idx + 1), 'syear' => '2025'];
    }
    $admin = $users[0];

    // -- customers and tickets (30 tickets: 10 linked to the three Support Projects, 20 not)
    $orgIds = [];
    foreach (['C1', 'C2', 'C3', 'C4', 'C5'] as $k) {
        $orgIds[$k] = c2_put('crm_organizations', ['account_no' => 'SPP-' . $k, 'name' => 'PERF Customer ' . $k, 'account_type' => 'Customer', 'industry' => 'Education', 'sub_institute_id' => PERF, 'created_by' => $admin, 'assigned_to' => $admin,
            'created_at' => now(), 'updated_at' => now()]);
    }
    $manifest['orgs'] = $orgIds;
    // ticket plan: linked ten first (sp1 4 of C1, sp2 3 of C2, sp3 3 of C3), then twenty more
    $ticketPlan = [];
    foreach (['sp1' => [4, 'C1'], 'sp2' => [3, 'C2'], 'sp3' => [3, 'C3']] as $label => [$n, $org]) {
        for ($i = 1; $i <= $n; $i++) {
            $ticketPlan[] = ['key' => strtoupper($label) . '-' . $i, 'org' => $org, 'linked' => $label];
        }
    }
    $others = ['C1', 'C1', 'C2', 'C2', 'C3', 'C3', 'C4', 'C4', 'C4', 'C4', 'C5', 'C5', 'C5', 'C5', null, null, null, null, 'C1', 'C2'];
    foreach ($others as $i => $org) {
        $ticketPlan[] = ['key' => 'X-' . ($i + 1), 'org' => $org, 'linked' => null];
    }
    $statuses = ['Open', 'Open', 'In Progress', 'Open', 'Closed', 'Open'];
    $priorities = ['High', 'Medium', 'Medium', 'Low', 'High', 'Medium'];
    $ticketRows = [];
    foreach ($ticketPlan as $i => $t) {
        $assignee = $i % 3 === 0 ? null : $users[1 + ($i * 5) % 39];
        $ticketRows[] = ['ticket_no' => 'TKT-SPP-' . $t['key'], 'title' => 'PERF ticket ' . $t['key'] . ' - ' . $BASE_TITLES[$i % count($BASE_TITLES)], 'organization_id' => $t['org'] ? $orgIds[$t['org']] : null, 'status' => $statuses[$i % 6],
            'priority' => $priorities[$i % 6], 'severity' => 'Minor', 'category' => 'Implementation', 'description' => 'Performance fixture ticket.', 'assigned_to' => $assignee, 'sub_institute_id' => PERF, 'created_by' => $admin,
            'created_at' => now(), 'updated_at' => now()];
    }
    c2_put_many('crm_tickets', $ticketRows, 30);
    $ticketId = DB::table('crm_tickets')->where('sub_institute_id', PERF)->pluck('id', 'ticket_no')->map(fn ($v) => (int) $v)->all();
    foreach ($ticketPlan as $t) {
        $manifest['tickets'][$t['key']] = ['id' => $ticketId['TKT-SPP-' . $t['key']], 'org' => $t['org'], 'linked_to' => $t['linked']];
    }

    // -- projects, departments, members, workstreams
    $projId = [];
    $members = [];
    $wsIds = [];
    $code = 0;
    foreach ($PROJECTS as $label => $p) {
        $code++;
        $manager = $users[$p['dept'] * 8];
        $projId[$label] = c2_put('task_management_projects', [
            'code' => sprintf('SPP-%04d', $code), 'name' => $p['name'], 'description' => 'Performance fixture project.', 'department_id' => $deptId[$p['dept']], 'sponsor_id' => $admin, 'manager_id' => $manager, 'priority' => 'Medium',
            'status' => 'IN PROGRESS', 'start_date' => $day($p['start']), 'due_date' => $day($p['end']), 'crm_organization_id' => isset($p['org']) ? $orgIds[$p['org']] : null, 'sub_institute_id' => PERF, 'syear' => '2025',
            'created_by' => $admin, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manifest['projects'][$label] = ['id' => $projId[$label], 'kind' => $p['kind'], 'parent' => $p['parent'] ?? null, 'tasks' => $p['tasks']];
        c2_put('task_management_project_departments', ['project_id' => $projId[$label], 'department_id' => $deptId[$p['dept']], 'is_primary' => 1, 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()]);
        c2_put('task_management_project_departments', ['project_id' => $projId[$label], 'department_id' => $deptId[($p['dept'] + 1) % 5], 'is_primary' => 0, 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()]);
        // 18 members: the manager, the administrator and 16 others in a fixed spread (so every project has people from several departments)
        $m = array_values(array_unique([$manager, $admin]));   // the main project's manager IS the administrator
        $start = ($code * 7) % 40;
        for ($k = 0; count($m) < 18; $k++) {
            $cand = $users[($start + $k * 2) % 40];
            if (! in_array($cand, $m, true)) {
                $m[] = $cand;
            }
        }
        $members[$label] = $m;
        c2_put_many('task_management_project_members', array_map(fn ($uid) => ['project_id' => $projId[$label], 'user_id' => $uid, 'role' => $uid === $manager ? 'LEAD' : 'MEMBER', 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()], $m), 20);
        $count = $label === 'main' ? 5 : ($p['kind'] === 'SUPPORT' ? 4 : 3);
        for ($w = 0; $w < $count; $w++) {
            $wsIds[$label][$w] = c2_put('task_management_workstreams', ['project_id' => $projId[$label], 'name' => $WS[$w], 'kind' => 'DELIVERY', 'status' => 'IN PROGRESS', 'sort_order' => $w + 1, 'created_by' => $admin,
                'start_date' => $day($p['start']), 'due_date' => $day($p['end']), 'created_at' => now(), 'updated_at' => now()]);
        }
    }
    $manifest['workstreams'] = $wsIds;

    // -- the 600 task slots, in a fixed order (project by project; the four ticket tasks last). `slot` is also the topological order of the dependencies.
    $slots = [];
    foreach ($PROJECTS as $label => $p) {
        for ($i = 1; $i <= $p['tasks']; $i++) {
            $slots[] = ['project' => $label, 'ticket' => null];
        }
    }
    $ticketTasks = array_slice(array_keys(array_filter($manifest['tickets'], fn ($t) => $t['linked_to'] === 'sp1')), 0, 4);
    foreach ($ticketTasks as $key) {
        $slots[] = ['project' => 'sp1', 'ticket' => $key];
    }
    $N = count($slots);   // 600
    // shapes with exact counts; the four ticket tasks are due-only
    $shapes = array_merge(array_fill(0, 416, 'due_only'), array_fill(0, 120, 'one_day'), array_fill(0, 48, 'multi_day'), array_fill(0, 12, 'undated'));
    $shapes = $rng->shuffle($shapes);
    $si = 0;
    foreach ($slots as $i => &$s) {
        $s['shape'] = $s['ticket'] !== null ? 'due_only' : $shapes[$si++];
        $s['slot'] = $i;
        $s['status'] = null;
        $s['due'] = null;
        $s['start'] = null;
        $s['time'] = null;
    }
    unset($s);
    // dates (day offsets from the base): inside the project's window
    foreach ($slots as $i => &$s) {
        if ($s['shape'] === 'undated') {
            continue;
        }
        $p = $PROJECTS[$s['project']];
        $lo = max($p['start'] + 1, 1);   // an ordinary task is due AFTER the base: only the five special ones may be overdue
        $hi = $p['end'] - 1;
        $due = $rng->int($lo, $hi);
        if ($s['shape'] === 'multi_day') {
            $len = $rng->pick([2, 3, 3, 4, 4, 5, 6, 8, 9]);
            $due = min(max($due, $p['start'] + $len), $hi);
            $s['start'] = $due - ($len - 1);
        } elseif ($s['shape'] === 'one_day') {
            $s['start'] = $due;
        }
        $s['due'] = $due;
    }
    unset($s);
    // 5 overdue: pending or in progress, due 1-12 days before the base (they are due-only or one-day tasks, never ticket tasks, never undated)
    $eligible = array_values(array_filter(array_keys($slots), fn ($i) => $slots[$i]['ticket'] === null && in_array($slots[$i]['shape'], ['due_only', 'one_day'], true)));
    $eligible = $rng->shuffle($eligible);
    $overdue = array_slice($eligible, 0, 5);
    foreach ($overdue as $k => $i) {
        $off = -$rng->int(1, 12);
        $slots[$i]['due'] = $off;
        if ($slots[$i]['shape'] === 'one_day') {
            $slots[$i]['start'] = $off;
        }
        $slots[$i]['status'] = $k % 2 === 0 ? 'PENDING' : 'IN-PROGRESS';
        $slots[$i]['special'] = 'overdue';
    }
    // 30 completed: dated 1-20 days before the base (finished work sits in the past), never an overdue or ticket task
    $rest = array_values(array_filter($eligible, fn ($i) => ! in_array($i, $overdue, true)));
    $multi = array_values(array_filter(array_keys($slots), fn ($i) => $slots[$i]['shape'] === 'multi_day'));
    $pool = $rng->shuffle(array_merge(array_slice($rest, 0, 40), array_slice($multi, 0, 6)));
    $completed = array_slice($pool, 0, 30);
    foreach ($completed as $i) {
        $off = -$rng->int(1, 20);
        if ($slots[$i]['shape'] === 'multi_day') {
            $len = $slots[$i]['due'] - $slots[$i]['start'] + 1;
            $slots[$i]['due'] = $off;
            $slots[$i]['start'] = $off - ($len - 1);
        } else {
            $slots[$i]['due'] = $off;
            if ($slots[$i]['shape'] === 'one_day') {
                $slots[$i]['start'] = $off;
            }
        }
        $slots[$i]['status'] = 'COMPLETED';
        $slots[$i]['special'] = 'completed';
    }
    // 36 with a time of day (due-only or one-day, not undated, not completed)
    $timedPool = $rng->shuffle(array_values(array_filter(array_keys($slots), fn ($i) => $slots[$i]['ticket'] === null && in_array($slots[$i]['shape'], ['due_only', 'one_day'], true) && ($slots[$i]['status'] ?? null) !== 'COMPLETED')));
    $timedIdx = array_slice($timedPool, 0, 36);
    foreach ($timedIdx as $i) {
        $slots[$i]['time'] = $rng->pick(['09:00:00', '10:00:00', '11:30:00', '14:00:00', '15:30:00']);
    }
    // the rest: status, priority, assignee (from the project's own members), workstream
    foreach ($slots as $i => &$s) {
        if ($s['status'] === null) {
            $r = $rng->float();
            $s['status'] = $r < 0.75 ? 'PENDING' : ($r < 0.97 ? 'IN-PROGRESS' : 'ON HOLD');
        }
        $r = $rng->float();
        $s['priority'] = $r < 0.6 ? 'Medium' : ($r < 0.85 ? 'High' : 'Low');
        $s['assignee'] = $members[$s['project']][$rng->int(2, count($members[$s['project']]) - 1)];
        $count = count($wsIds[$s['project']]);
        $s['ws'] = $s['ticket'] !== null ? null : ($rng->float() < 0.08 ? null : $wsIds[$s['project']][$rng->int(0, $count - 1)]);
    }
    unset($s);

    // -- dependencies (chosen on the slot numbers, so every edge points from a lower to a higher slot and a cycle is impossible)
    $byProject = [];
    foreach ($slots as $i => $s) {
        if ($s['ticket'] === null) {
            $byProject[$s['project']][] = $i;
        }
    }
    $typesBoth = $rng->shuffle(array_merge(array_fill(0, 36, 'FS'), array_fill(0, 6, 'SS'), array_fill(0, 5, 'FF'), array_fill(0, 5, 'SF')));
    $tb = 0;
    $dueOnlyKinds = ['same', 'same', 'same', 'before', 'before', 'after', 'after', 'after'];
    $dk = 0;
    $edges = [];
    $seen = [];
    $usedDueOnly = [];
    foreach ($PROJECTS as $label => $p) {
        $cand = $byProject[$label];
        $both = array_values(array_filter($cand, fn ($i) => in_array($slots[$i]['shape'], ['one_day', 'multi_day'], true)));
        $dueOnly = array_values(array_filter($cand, fn ($i) => $slots[$i]['shape'] === 'due_only' && ! isset($slots[$i]['special'])));
        $nBoth = $p['edges'] - $p['dueonly_edges'];
        $tries = 0;
        for ($e = 0; $e < $nBoth && $tries < 500; $tries++) {
            $a = $rng->pick($both);
            $b = $rng->pick($both);
            if ($a === $b) {
                continue;
            }
            [$a, $b] = $a < $b ? [$a, $b] : [$b, $a];
            if (isset($seen["$a-$b"])) {
                continue;
            }
            $seen["$a-$b"] = true;
            $type = $typesBoth[$tb++];
            $lag = $type === 'FS' ? $rng->pick([0, 0, 0, 1, 2, 3, -1, 5]) : $rng->pick([0, 0, 1, 2, -1]);
            $edges[] = ['a' => $a, 'b' => $b, 'type' => $type, 'lag' => $lag, 'project' => $label, 'kind' => 'both'];
            $e++;
        }
        for ($e = 0; $e < $p['dueonly_edges'] && $tries < 2000; $tries++) {
            $kind = $dueOnlyKinds[$dk];
            $a = $rng->pick($dueOnly);
            $b = $rng->pick($dueOnly);
            if ($a === $b || isset($usedDueOnly[$a]) || isset($usedDueOnly[$b])) {
                continue;   // each due-only task is in at most one of these eight edges, so no later edge can undo the shape chosen here
            }
            [$a, $b] = $a < $b ? [$a, $b] : [$b, $a];
            if ($kind === 'before' && $slots[$a]['due'] < 7) {
                continue;   // room below the predecessor's due date for a successor that is due before it
            }
            $usedDueOnly[$a] = $usedDueOnly[$b] = true;
            $dk++;
            if ($kind === 'same') {
                $slots[$b]['due'] = $slots[$a]['due'];
            } elseif ($kind === 'before') {
                $slots[$b]['due'] = $slots[$a]['due'] - $rng->int(1, 5);
            } else {
                $slots[$b]['due'] = $slots[$a]['due'] + $rng->int(1, 14);   // an ordinary due-only pair: the successor is due later (never accidentally "before")
            }
            $edges[] = ['a' => $a, 'b' => $b, 'type' => 'FS', 'lag' => 0, 'project' => $label, 'kind' => 'due_only_' . $kind];
            $e++;
        }
        if ($e < $p['dueonly_edges'] || $nBoth > 0 && count(array_filter($edges, fn ($x) => $x['project'] === $label && $x['kind'] === 'both')) < $nBoth) {
            throw new RuntimeException("could not place the planned dependencies of project $label (the seed is deterministic: change the plan, not the luck)");
        }
    }

    // -- insert the 600 tasks (titles carry the slot number: the ids are read back by it)
    $taskRows = [];
    foreach ($slots as $i => $s) {
        $unit = $UNITS[$i % count($UNITS)];
        $titleBase = $BASE_TITLES[($i * 7 + intdiv($i, 28)) % count($BASE_TITLES)];
        $manager = $users[$PROJECTS[$s['project']]['dept'] * 8];
        $taskRows[] = ['task_title' => sprintf('PERF %03d - %s (%s)', $i + 1, $titleBase, $unit), 'task_description' => 'Performance fixture task.', 'task_type' => $s['priority'], 'status' => $s['status'],
            'task_allocated' => $manager, 'task_allocated_to' => $s['assignee'], 'SYEAR' => '2025', 'sub_institute_id' => PERF, 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now(),
            'task_date' => $s['due'] === null ? null : $day($s['due']), 'planned_start_date' => $s['start'] === null ? null : $day($s['start']),
            'time_start' => $s['time'], 'time_end' => $s['time'] === null ? null : date('H:i:s', strtotime('2000-01-01 ' . $s['time']) + 3600)];
    }
    c2_put_many('task', $taskRows, 100);
    $taskId = [];
    foreach (DB::table('task')->where('sub_institute_id', PERF)->get(['id', 'task_title']) as $row) {
        $taskId[(int) substr($row->task_title, 5, 3) - 1] = (int) $row->id;
    }
    if (count($taskId) !== $N) {
        throw new RuntimeException('expected ' . $N . ' task ids, read back ' . count($taskId));
    }
    // filed in a project (596); the four ticket tasks are NOT filed (CONTRACT D3)
    $fileRows = [];
    foreach ($slots as $i => $s) {
        if ($s['ticket'] === null) {
            $fileRows[] = ['project_id' => $projId[$s['project']], 'workstream_id' => $s['ws'], 'task_id' => $taskId[$i], 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()];
        }
    }
    c2_put_many('task_management_project_tasks', $fileRows, 100);
    // the tasks of tickets (task_links, source ticket)
    $linkRows = [];
    foreach ($slots as $i => $s) {
        if ($s['ticket'] !== null) {
            $linkRows[] = ['sub_institute_id' => PERF, 'task_id' => $taskId[$i], 'source_type' => 'ticket', 'source_id' => $manifest['tickets'][$s['ticket']]['id'], 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()];
        }
    }
    c2_put_many('task_links', $linkRows, 10);
    // dependencies
    $depRows = [];
    foreach ($edges as $e) {
        $depRows[] = ['predecessor_task_id' => $taskId[$e['a']], 'successor_task_id' => $taskId[$e['b']], 'project_id' => $projId[$e['project']], 'workstream_id' => null, 'dependency_type' => $e['type'], 'lag_days' => $e['lag'],
            'sub_institute_id' => PERF, 'syear' => '2025', 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()];
    }
    c2_put_many('task_management_dependencies', $depRows, 100);
    // milestones
    $msRows = [];
    foreach ($PROJECTS as $label => $p) {
        for ($k = 1; $k <= $p['milestones']; $k++) {
            $off = $p['start'] + intdiv(($p['end'] - $p['start']) * $k, $p['milestones'] + 1);
            $msRows[] = ['project_id' => $projId[$label], 'workstream_id' => null, 'name' => 'PERF milestone ' . strtoupper($label) . '-' . $k, 'description' => 'Performance fixture milestone.', 'target_date' => $day($off),
                'status' => $k === 1 && $label === 'main' ? 'AT RISK' : 'UPCOMING', 'sub_institute_id' => PERF, 'syear' => '2025', 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()];
        }
    }
    c2_put_many('task_management_milestones', $msRows, 20);

    // -- samples for the browser and the budget runs (ids only)
    $pick = function (callable $f, int $n = 8) use ($slots, $taskId): array {
        $out = [];
        foreach ($slots as $i => $s) {
            if ($f($s) && count($out) < $n) {
                $out[] = $taskId[$i];
            }
        }

        return $out;
    };
    $manifest['samples'] = [
        'due_only' => $pick(fn ($s) => $s['shape'] === 'due_only' && $s['ticket'] === null && ! isset($s['special']) && $s['time'] === null && $s['project'] === 'main'),
        'one_day' => $pick(fn ($s) => $s['shape'] === 'one_day' && ! isset($s['special']) && $s['project'] === 'sp1'),
        'multi_day' => $pick(fn ($s) => $s['shape'] === 'multi_day' && ! isset($s['special']) && $s['project'] === 'sp1'),
        'undated' => $pick(fn ($s) => $s['shape'] === 'undated', 12),
        'timed' => $pick(fn ($s) => $s['time'] !== null && $s['project'] === 'main', 6),
        'completed' => $pick(fn ($s) => ($s['special'] ?? '') === 'completed', 6),
        'overdue' => $pick(fn ($s) => ($s['special'] ?? '') === 'overdue', 5),
        'ticket_tasks' => $pick(fn ($s) => $s['ticket'] !== null, 4),
    ];
    $manifest['counts'] = ['tasks' => $N, 'filed' => count($fileRows), 'dependencies' => count($depRows), 'milestones' => count($msRows), 'tickets' => count($ticketRows), 'users' => 40,
        'overdue_ids' => $manifest['samples']['overdue'], 'edge_kinds' => array_count_values(array_column($edges, 'kind'))];
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
$manifest['session_file'] = str_replace('\\', '/', $sessionFile);

// the Support Projects part, when the migrations are already on this database
require_once __DIR__ . '/sp_perf_finish.php';
$manifest['support'] = c2_perf_finish($manifest, true);
$manifest['seconds'] = round(microtime(true) - $t0, 1);
file_put_contents(__DIR__ . '/sp_perf_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo json_encode(['status' => 'seeded', 'database' => $manifest['database'], 'tenant' => PERF, 'base' => $base, 'counts' => $manifest['counts'], 'support' => $manifest['support'], 'seconds' => $manifest['seconds'],
    'session_keys' => array_keys($session)], JSON_UNESCAPED_SLASHES) . "\n";

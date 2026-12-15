<?php
/**
 * READ-ONLY reader of the performance fixture (C2): counts per table for tenant 99610, each one CHECKED against the plan written out below (not against the seed's own manifest), so the
 * fixture can be verified by something other than the script that built it. Exit 0 = every check passes, 1 = at least one deviation (or, with --strict, a check that had to be skipped
 * because the Support Projects migrations are not on this database yet), 2 = could not run.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_perf_counts.php [--strict] [--today=YYYY-MM-DD]
 *
 * The numbers are the brief's (8 projects: 1 main, 3 Support Projects, 4 standard; 600 tasks, SP-13 shape; 40 people in 5 departments; 60 dependencies; 12 milestones; 30 tickets, 10 linked)
 * plus the choices the seed documents (36 timed, 30 completed, exactly 5 overdue as of the base date, 4 ticket tasks). "Overdue as of the base date" is what the fixture promises; "as of today"
 * is printed for information (the dates do not move, so more tasks become overdue as the days pass).
 */

require __DIR__ . '/c2_common.php';
c2_boot();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const T = 99610;
$guard = c2_guard('sp_perf_counts');
DB::statement('SET SESSION TRANSACTION READ ONLY');
$strict = in_array('--strict', $argv, true);
$today = date('Y-m-d');
foreach ($argv as $a) {
    if (str_starts_with($a, '--today=')) {
        $today = substr($a, 8);
    }
}
$manifest = c2_manifest_read(__DIR__ . '/sp_perf_manifest.json');
$base = $manifest['base'] ?? null;

$rows = [];
$add = function (string $name, $expected, $actual, ?bool $ok = null, bool $skipped = false) use (&$rows): void {
    $ok ??= ($expected === $actual);
    $rows[] = ['check' => $name, 'expected' => $expected, 'actual' => $actual, 'result' => $skipped ? 'SKIPPED' : ($ok ? 'PASS' : 'FAIL')];
};
$one = fn (string $sql, array $b = []) => DB::selectOne($sql, $b);
$n = fn (string $sql, array $b = []) => (int) ((array) DB::selectOne($sql, $b))['c'];

if ($n('SELECT COUNT(*) c FROM school_setup WHERE id = ?', [T]) !== 1) {
    fwrite(STDERR, "tenant 99610 does not exist: run sp_perf_seed.php first.\n");
    exit(2);
}
$add('school year of the tenant', '2025', (string) DB::table('school_setup')->where('id', T)->value('syear'));

// people
$add('people (tbluser)', 40, $n('SELECT COUNT(*) c FROM tbluser WHERE sub_institute_id = ? AND deleted_at IS NULL', [T]));
$perDept = DB::table('tbluser')->where('sub_institute_id', T)->whereNotNull('department_id')->groupBy('department_id')->selectRaw('COUNT(*) AS c')->pluck('c')->map(fn ($v) => (int) $v)->all();
$add('departments with people / people in each', [5, 8], [count($perDept), count($perDept) ? min($perDept) : 0], count($perDept) === 5 && array_unique($perDept) === [8]);

// projects
$add('projects', 8, $n('SELECT COUNT(*) c FROM task_management_projects WHERE sub_institute_id = ?', [T]));
if (Schema::hasColumn('task_management_projects', 'project_kind')) {
    $add('projects: SUPPORT / STANDARD', [3, 5], [$n("SELECT COUNT(*) c FROM task_management_projects WHERE sub_institute_id = ? AND project_kind = 'SUPPORT'", [T]), $n("SELECT COUNT(*) c FROM task_management_projects WHERE sub_institute_id = ? AND project_kind = 'STANDARD'", [T])]);
    $add('the three Support Projects hang under the one main project', 3, $n("SELECT COUNT(*) c FROM task_management_projects c JOIN task_management_projects p ON p.id = c.parent_project_id WHERE c.sub_institute_id = ? AND c.project_kind = 'SUPPORT' AND p.project_kind = 'STANDARD' AND p.parent_project_id IS NULL AND p.sub_institute_id = c.sub_institute_id", [T]));
} else {
    $add('projects: SUPPORT / STANDARD', [3, 5], 'project_kind column not on this database yet', null, true);
}
$add('every project has a customer-less or tenant-owned customer (no cross-tenant organisation)', 0, $n('SELECT COUNT(*) c FROM task_management_projects p JOIN crm_organizations o ON o.id = p.crm_organization_id WHERE p.sub_institute_id = ? AND o.sub_institute_id <> p.sub_institute_id', [T]));
$add('projects with a customer organisation (the three that become Support Projects)', 3, $n('SELECT COUNT(*) c FROM task_management_projects WHERE sub_institute_id = ? AND crm_organization_id IS NOT NULL', [T]));

// tasks: the SP-13 shape
$live = 'sub_institute_id = ? AND deleted_at IS NULL';
$add('tasks', 600, $n("SELECT COUNT(*) c FROM task WHERE $live", [T]));
$add('shape: due only (70%)', 420, $n("SELECT COUNT(*) c FROM task WHERE $live AND task_date IS NOT NULL AND planned_start_date IS NULL", [T]));
$add('shape: one-day span (20%)', 120, $n("SELECT COUNT(*) c FROM task WHERE $live AND task_date IS NOT NULL AND planned_start_date = task_date", [T]));
$add('shape: multi-day (8%)', 48, $n("SELECT COUNT(*) c FROM task WHERE $live AND task_date IS NOT NULL AND planned_start_date < task_date", [T]));
$add('shape: undated (2%)', 12, $n("SELECT COUNT(*) c FROM task WHERE $live AND task_date IS NULL AND planned_start_date IS NULL", [T]));
$add('a task with a start date but no due date', 0, $n("SELECT COUNT(*) c FROM task WHERE $live AND task_date IS NULL AND planned_start_date IS NOT NULL", [T]));
$add('a task whose start is after its due date', 0, $n("SELECT COUNT(*) c FROM task WHERE $live AND planned_start_date > task_date", [T]));
$add('tasks with a time of day', 36, $n("SELECT COUNT(*) c FROM task WHERE $live AND time_start IS NOT NULL", [T]));
$add('tasks COMPLETED', 30, $n("SELECT COUNT(*) c FROM task WHERE $live AND status = 'COMPLETED'", [T]));
if ($base) {
    $add("tasks overdue as of the base date $base (not completed, due before it)", 5, $n("SELECT COUNT(*) c FROM task WHERE $live AND status <> 'COMPLETED' AND task_date < ?", [T, $base]));
} else {
    $add('tasks overdue as of the base date', 5, 'no manifest: the base date is unknown', null, true);
}
$info = $n("SELECT COUNT(*) c FROM task WHERE $live AND status <> 'COMPLETED' AND task_date < ?", [T, $today]);
$rows[] = ['check' => "(information) tasks overdue as of $today", 'expected' => 'rises with the days', 'actual' => $info, 'result' => 'INFO'];
$add('tasks in a school year other than 2025 (a wrong syear hides a task in My Tasks)', 0, $n("SELECT COUNT(*) c FROM task WHERE $live AND SYEAR <> '2025'", [T]));

// filing: one home per task
$plan = [100, 126, 110, 90, 60, 50, 40, 20];
$perProject = DB::table('task_management_projects as p')->leftJoin('task_management_project_tasks as pt', 'pt.project_id', '=', 'p.id')->where('p.sub_institute_id', T)->groupBy('p.id')->orderBy('p.id')->selectRaw('COUNT(pt.id) AS c')->pluck('c')->map(fn ($v) => (int) $v)->all();
$add('tasks filed per project (main, sp1, sp2, sp3, s1..s4)', $plan, $perProject);
$add('rows in task_management_project_tasks', 596, $n('SELECT COUNT(*) c FROM task_management_project_tasks pt JOIN task_management_projects p ON p.id = pt.project_id WHERE p.sub_institute_id = ?', [T]));
$add('a task filed in two projects', 0, $n('SELECT COUNT(*) c FROM (SELECT pt.task_id FROM task_management_project_tasks pt JOIN task_management_projects p ON p.id = pt.project_id WHERE p.sub_institute_id = ? GROUP BY pt.task_id HAVING COUNT(*) > 1) x', [T]));
$add('a filed task of another tenant (or a link to a missing task)', 0, $n('SELECT COUNT(*) c FROM task_management_project_tasks pt JOIN task_management_projects p ON p.id = pt.project_id LEFT JOIN task t ON t.id = pt.task_id WHERE p.sub_institute_id = ? AND (t.id IS NULL OR t.sub_institute_id <> p.sub_institute_id)', [T]));
$add('tasks assigned to somebody outside their project\'s team', 0, $n('SELECT COUNT(*) c FROM task_management_project_tasks pt JOIN task_management_projects p ON p.id = pt.project_id JOIN task t ON t.id = pt.task_id LEFT JOIN task_management_project_members m ON m.project_id = p.id AND m.user_id = t.task_allocated_to WHERE p.sub_institute_id = ? AND m.id IS NULL', [T]));

// ticket tasks
$add('task_links of kind ticket', 4, $n("SELECT COUNT(*) c FROM task_links WHERE sub_institute_id = ? AND source_type = 'ticket'", [T]));
$add('a ticket task that is ALSO filed in a project (CONTRACT D3: it must not be)', 0, $n("SELECT COUNT(*) c FROM task_links l JOIN task_management_project_tasks pt ON pt.task_id = l.task_id WHERE l.sub_institute_id = ? AND l.source_type = 'ticket'", [T]));

// dependencies
$deps = DB::table('task_management_dependencies')->where('sub_institute_id', T)->get(['predecessor_task_id as a', 'successor_task_id as b', 'project_id', 'dependency_type as type', 'lag_days as lag']);
$byType = $deps->groupBy('type')->map->count()->all();
ksort($byType);
$add('dependencies', 60, $deps->count());
$add('dependencies by type (FF, FS, SF, SS)', ['FF' => 5, 'FS' => 44, 'SF' => 5, 'SS' => 6], $byType);
$add('dependencies between tasks that are not both filed in the edge\'s project', 0, $n('SELECT COUNT(*) c FROM task_management_dependencies d WHERE d.sub_institute_id = ? AND NOT (EXISTS (SELECT 1 FROM task_management_project_tasks x WHERE x.project_id = d.project_id AND x.task_id = d.predecessor_task_id) AND EXISTS (SELECT 1 FROM task_management_project_tasks y WHERE y.project_id = d.project_id AND y.task_id = d.successor_task_id))', [T]));
$add('a dependency from a task to itself, or a reverse duplicate', 0, $deps->filter(fn ($d) => $d->a === $d->b)->count() + $n('SELECT COUNT(*) c FROM task_management_dependencies d JOIN task_management_dependencies r ON r.predecessor_task_id = d.successor_task_id AND r.successor_task_id = d.predecessor_task_id WHERE d.sub_institute_id = ?', [T]));
// no cycle (Kahn)
$indeg = [];
$adj = [];
foreach ($deps as $d) {
    $adj[$d->a][] = $d->b;
    $indeg[$d->b] = ($indeg[$d->b] ?? 0) + 1;
    $indeg[$d->a] ??= 0;
}
$queue = array_keys(array_filter($indeg, fn ($v) => $v === 0));
$seen = 0;
while ($queue) {
    $x = array_pop($queue);
    $seen++;
    foreach ($adj[$x] ?? [] as $y) {
        if (--$indeg[$y] === 0) {
            $queue[] = $y;
        }
    }
}
$add('a cycle in the dependency graph (nodes left after a topological sort)', 0, count($indeg) - $seen);
$dates = DB::table('task')->where('sub_institute_id', T)->get(['id', 'task_date', 'planned_start_date'])->keyBy('id');
$dueOnlyPairs = $deps->filter(fn ($d) => $dates[$d->a]->planned_start_date === null && $dates[$d->b]->planned_start_date === null && $dates[$d->a]->task_date !== null && $dates[$d->b]->task_date !== null);
$same = $dueOnlyPairs->filter(fn ($d) => $dates[$d->a]->task_date === $dates[$d->b]->task_date)->count();
$before = $dueOnlyPairs->filter(fn ($d) => $dates[$d->b]->task_date < $dates[$d->a]->task_date)->count();
$add('dependencies between two due-only tasks (a few)', 8, $dueOnlyPairs->count());
$add('... of them on the same due date (as 19 of the 22 real edges are)', 3, $same);
$add('... of them with the successor due BEFORE the predecessor', 2, $before);
$add('dependencies with an undated end', 0, $deps->filter(fn ($d) => $dates[$d->a]->task_date === null || $dates[$d->b]->task_date === null)->count());
$add('lags used lie in -1..5', true, $deps->every(fn ($d) => $d->lag >= -1 && $d->lag <= 5));

// milestones, people, tickets
$add('milestones', 12, $n('SELECT COUNT(*) c FROM task_management_milestones WHERE sub_institute_id = ?', [T]));
$add('milestones per project (main, sp1, sp2, sp3, s1..s4)', [2, 2, 2, 2, 1, 1, 1, 1], DB::table('task_management_projects as p')->leftJoin('task_management_milestones as m', 'm.project_id', '=', 'p.id')->where('p.sub_institute_id', T)->groupBy('p.id')->orderBy('p.id')->selectRaw('COUNT(m.id) AS c')->pluck('c')->map(fn ($v) => (int) $v)->all());
$add('customer organisations', 5, $n('SELECT COUNT(*) c FROM crm_organizations WHERE sub_institute_id = ? AND deleted_at IS NULL', [T]));
$add('tickets', 30, $n('SELECT COUNT(*) c FROM crm_tickets WHERE sub_institute_id = ? AND deleted_at IS NULL', [T]));
$add('tickets with no customer organisation', 4, $n('SELECT COUNT(*) c FROM crm_tickets WHERE sub_institute_id = ? AND organization_id IS NULL', [T]));
if (Schema::hasTable('task_management_project_tickets')) {
    $add('tickets linked to a project', 10, $n('SELECT COUNT(*) c FROM task_management_project_tickets WHERE sub_institute_id = ?', [T]));
    $add('a ticket linked to a project of ANOTHER customer', 0, $n('SELECT COUNT(*) c FROM task_management_project_tickets l JOIN crm_tickets k ON k.id = l.ticket_id JOIN task_management_projects p ON p.id = l.project_id WHERE l.sub_institute_id = ? AND k.organization_id IS NOT NULL AND p.crm_organization_id IS NOT NULL AND k.organization_id <> p.crm_organization_id', [T]));
    $add('linked tickets that also have a task of their own', 4, $n("SELECT COUNT(*) c FROM task_management_project_tickets l JOIN task_links tl ON tl.sub_institute_id = l.sub_institute_id AND tl.source_type = 'ticket' AND tl.source_id = l.ticket_id WHERE l.sub_institute_id = ?", [T]));
} else {
    $add('tickets linked to a project', 10, 'task_management_project_tickets not on this database yet', null, true);
}

// a fingerprint of the CONTENT (titles, dates, times, status, priority, assignee's user name, project name; the dependencies as title pairs), free of auto-increment ids: two seeds of the
// same plan and base date must print the same digest, on any machine
$lines = [];
$titleOf = [];
foreach (DB::table('task as t')->leftJoin('tbluser as u', 'u.id', '=', 't.task_allocated_to')->leftJoin('task_management_project_tasks as pt', 'pt.task_id', '=', 't.id')->leftJoin('task_management_projects as p', 'p.id', '=', 'pt.project_id')
    ->where('t.sub_institute_id', T)->whereNull('t.deleted_at')->orderBy('t.task_title')->get(['t.id', 't.task_title', 't.task_date', 't.planned_start_date', 't.time_start', 't.time_end', 't.status', 't.task_type', 'u.user_name', 'p.name as project']) as $r) {
    $titleOf[$r->id] = $r->task_title;
    $lines[] = implode('|', [$r->task_title, $r->task_date, $r->planned_start_date, $r->time_start, $r->time_end, $r->status, $r->task_type, $r->user_name, $r->project]);
}
foreach ($deps as $d) {
    $lines[] = 'dep|' . ($titleOf[$d->a] ?? '?') . '|' . ($titleOf[$d->b] ?? '?') . '|' . $d->type . '|' . $d->lag;
}
sort($lines, SORT_STRING);
$rows[] = ['check' => '(information) content digest, sha256 of ' . count($lines) . ' lines (same plan + same base date = same digest)', 'expected' => '-', 'actual' => hash('sha256', implode("
", $lines)), 'result' => 'INFO'];

// housekeeping
// NOT `> NOW()`: the application writes UTC (app.timezone) and the database server runs in IST, so NOW() is 5.5 hours ahead of every timestamp the app stored (verified 15 Dec 2026)
$add('live tokens', 4, $n('SELECT COUNT(*) c FROM personal_access_tokens t JOIN tbluser u ON u.id = t.tokenable_id WHERE u.sub_institute_id = ? AND t.tokenable_type LIKE ? AND (t.expires_at IS NULL OR t.expires_at > ?)', [T, '%tbluser%', now()->format('Y-m-d H:i:s')]));
$add('graph outbox rows (the session switch kept it quiet)', 0, $n('SELECT COUNT(*) c FROM g2g_graph_outbox WHERE sub_institute_id = ?', [T]));
$tables = c2_tables_holding(c2_tenant_tables(), [T]);
$rows[] = ['check' => '(information) tables holding rows of this tenant', 'expected' => '-', 'actual' => $tables, 'result' => 'INFO'];

$failed = count(array_filter($rows, fn ($r) => $r['result'] === 'FAIL'));
$skipped = count(array_filter($rows, fn ($r) => $r['result'] === 'SKIPPED'));
echo json_encode(['database' => $guard['host'] . '/' . $guard['database'], 'tenant' => T, 'base' => $base, 'rows' => $rows, 'summary' => ['checks' => count(array_filter($rows, fn ($r) => $r['result'] !== 'INFO')), 'failed' => $failed, 'skipped' => $skipped]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit($failed > 0 || ($strict && $skipped > 0) ? 1 : 0);

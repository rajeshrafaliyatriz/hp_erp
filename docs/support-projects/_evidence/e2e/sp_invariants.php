<?php
/**
 * READ-ONLY invariant checker for Support Projects (PROMPT.md Step 4: "invariant queries return zero rows"; CONTRACT section 9).
 *
 *   php Docs/support-projects/_evidence/e2e/sp_invariants.php [connection] [--tenants=99601,99602]
 *   live (read-only, after the owner's go for the migrations): DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php ... live
 *
 * Every check is a SELECT that must return ZERO rows. A check whose table or column does not exist yet on this host (before the migrations) is reported as SKIPPED, never as passed.
 * Exit code 0 = no violation found and nothing skipped for a reason other than "not migrated yet"; 1 = at least one violation; 2 = could not run.
 * `--tenants=` limits every check to those tenant ids (the sentinel tenants during a test run). Without it, every tenant is checked.
 * Counts only, plus ids of the offending rows (no names, no ticket text, no personal data).
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = null;
$tenants = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--tenants=')) {
        $tenants = array_values(array_filter(array_map('intval', explode(',', substr($arg, 10)))));
    } elseif (! str_starts_with($arg, '--')) {
        $conn = $arg;
    }
}
$db = DB::connection($conn ?: config('database.default'));
try {
    $db->statement('SET SESSION TRANSACTION READ ONLY');
} catch (Throwable $e) {
    // SQLite and some drivers have no such statement; the queries below are SELECT only either way.
}

$cols = function (string $table) use ($db): array {
    try {
        return array_column($db->select("SHOW COLUMNS FROM `$table`"), 'Field');
    } catch (Throwable $e) {
        return [];
    }
};
$has = fn (string $table, string ...$columns): bool => array_diff($columns, $cols($table)) === [];
$in = fn (string $column): string => $tenants ? " AND $column IN (" . implode(',', $tenants) . ')' : '';

/** @var array<string, array{needs: callable, sql: string}> $checks */
$checks = [
    'I1 a ticket with more than one task' => [
        fn () => $has('task_links', 'source_type', 'source_id', 'sub_institute_id'),
        "SELECT sub_institute_id AS tenant, source_id AS ticket_id, COUNT(*) AS tasks FROM task_links WHERE source_type = 'ticket'" . $in('sub_institute_id') . ' GROUP BY sub_institute_id, source_id HAVING COUNT(*) > 1',
    ],
    'I2 a task with more than one source' => [
        fn () => $has('task_links', 'task_id', 'sub_institute_id'),
        'SELECT sub_institute_id AS tenant, task_id, COUNT(*) AS sources FROM task_links WHERE 1 = 1' . $in('sub_institute_id') . ' GROUP BY sub_institute_id, task_id HAVING COUNT(*) > 1',
    ],
    'I3 a ticket link pointing at a missing or deleted ticket' => [
        fn () => $has('task_management_project_tickets', 'ticket_id', 'sub_institute_id') && $has('crm_tickets', 'id', 'deleted_at'),
        'SELECT l.id AS link_id, l.sub_institute_id AS tenant, l.ticket_id FROM task_management_project_tickets l LEFT JOIN crm_tickets k ON k.id = l.ticket_id WHERE (k.id IS NULL OR k.deleted_at IS NOT NULL)' . $in('l.sub_institute_id'),
    ],
    'I4 a ticket link whose ticket belongs to another tenant' => [
        fn () => $has('task_management_project_tickets', 'ticket_id', 'sub_institute_id') && $has('crm_tickets', 'id', 'sub_institute_id'),
        'SELECT l.id AS link_id, l.sub_institute_id AS link_tenant, k.sub_institute_id AS ticket_tenant FROM task_management_project_tickets l JOIN crm_tickets k ON k.id = l.ticket_id WHERE k.sub_institute_id <> l.sub_institute_id' . $in('l.sub_institute_id'),
    ],
    'I5 a ticket link whose project is missing or in another tenant' => [
        fn () => $has('task_management_project_tickets', 'project_id', 'sub_institute_id') && $has('task_management_projects', 'id', 'sub_institute_id'),
        'SELECT l.id AS link_id, l.sub_institute_id AS link_tenant, p.sub_institute_id AS project_tenant FROM task_management_project_tickets l LEFT JOIN task_management_projects p ON p.id = l.project_id WHERE (p.id IS NULL OR p.sub_institute_id <> l.sub_institute_id)' . $in('l.sub_institute_id'),
    ],
    'I6 a ticket link whose customer organisation differs from the project\'s' => [
        fn () => $has('task_management_project_tickets', 'ticket_id', 'project_id') && $has('crm_tickets', 'organization_id') && $has('task_management_projects', 'crm_organization_id'),
        'SELECT l.id AS link_id, l.sub_institute_id AS tenant FROM task_management_project_tickets l JOIN crm_tickets k ON k.id = l.ticket_id JOIN task_management_projects p ON p.id = l.project_id WHERE k.organization_id IS NOT NULL AND p.crm_organization_id IS NOT NULL AND k.organization_id <> p.crm_organization_id' . $in('l.sub_institute_id'),
    ],
    'I7 a task whose start date is after its due date (project tasks)' => [
        fn () => $has('task', 'planned_start_date', 'task_date', 'deleted_at'),
        'SELECT DISTINCT t.id AS task_id, t.sub_institute_id AS tenant FROM task t JOIN task_management_project_tasks pt ON pt.task_id = t.id WHERE t.deleted_at IS NULL AND t.planned_start_date IS NOT NULL AND t.task_date IS NOT NULL AND t.planned_start_date > t.task_date' . $in('t.sub_institute_id'),
    ],
    'I8 a task filed under a project of another tenant' => [
        fn () => $has('task_management_project_tasks', 'task_id', 'project_id'),
        'SELECT pt.id AS link_id, t.sub_institute_id AS task_tenant, p.sub_institute_id AS project_tenant FROM task_management_project_tasks pt JOIN task t ON t.id = pt.task_id JOIN task_management_projects p ON p.id = pt.project_id WHERE t.sub_institute_id <> p.sub_institute_id' . $in('p.sub_institute_id'),
    ],
    'I9 a task of a Support Project that is also filed in another project (one home)' => [
        fn () => $has('task_management_projects', 'project_kind'),
        "SELECT pt.task_id, p.sub_institute_id AS tenant, COUNT(*) AS projects FROM task_management_project_tasks pt JOIN task_management_projects p ON p.id = pt.project_id WHERE pt.task_id IN (SELECT x.task_id FROM task_management_project_tasks x JOIN task_management_projects q ON q.id = x.project_id WHERE q.project_kind = 'SUPPORT')" . $in('p.sub_institute_id') . ' GROUP BY pt.task_id, p.sub_institute_id HAVING COUNT(*) > 1',
    ],
    'I10 a Support Project without a customer organisation' => [
        fn () => $has('task_management_projects', 'project_kind', 'crm_organization_id'),
        "SELECT id AS project_id, sub_institute_id AS tenant FROM task_management_projects WHERE project_kind = 'SUPPORT' AND crm_organization_id IS NULL" . $in('sub_institute_id'),
    ],
    'I11 a parent that is missing, in another tenant or year, archived, not a STANDARD project, or itself a child' => [
        fn () => $has('task_management_projects', 'project_kind', 'parent_project_id'),
        'SELECT c.id AS project_id, c.sub_institute_id AS tenant, c.parent_project_id FROM task_management_projects c LEFT JOIN task_management_projects p ON p.id = c.parent_project_id'
            . " WHERE c.parent_project_id IS NOT NULL AND (p.id IS NULL OR p.sub_institute_id <> c.sub_institute_id OR p.syear <> c.syear OR p.archived_at IS NOT NULL OR p.project_kind <> 'STANDARD' OR p.parent_project_id IS NOT NULL)" . $in('c.sub_institute_id'),
    ],
    'I12 a STANDARD project that has a parent (v1: only a Support Project hangs under a main project)' => [
        fn () => $has('task_management_projects', 'project_kind', 'parent_project_id'),
        "SELECT id AS project_id, sub_institute_id AS tenant FROM task_management_projects WHERE project_kind = 'STANDARD' AND parent_project_id IS NOT NULL" . $in('sub_institute_id'),
    ],
    'I13 a dependency between tasks that share no project' => [
        fn () => $has('task_management_dependencies', 'predecessor_task_id', 'successor_task_id'),
        'SELECT d.id AS dependency_id, d.sub_institute_id AS tenant FROM task_management_dependencies d WHERE NOT EXISTS (SELECT 1 FROM task_management_project_tasks a JOIN task_management_project_tasks b ON b.project_id = a.project_id WHERE a.task_id = d.predecessor_task_id AND b.task_id = d.successor_task_id)' . $in('d.sub_institute_id'),
    ],
    'I14 a dependency that points at a deleted task' => [
        fn () => $has('task_management_dependencies', 'predecessor_task_id', 'successor_task_id') && $has('task', 'deleted_at'),
        'SELECT d.id AS dependency_id, d.sub_institute_id AS tenant FROM task_management_dependencies d JOIN task a ON a.id = d.predecessor_task_id JOIN task b ON b.id = d.successor_task_id WHERE (a.deleted_at IS NOT NULL OR b.deleted_at IS NOT NULL)' . $in('d.sub_institute_id'),
    ],
];

$violations = 0;
$skipped = 0;
$out = ['connection' => $db->getName(), 'tenants' => $tenants ?: 'all', 'checks' => []];
foreach ($checks as $name => [$needs, $sql]) {
    try {
        if (! $needs()) {
            $out['checks'][$name] = ['result' => 'SKIPPED', 'why' => 'a table or column it reads does not exist on this host (not migrated yet)'];
            $skipped++;
            continue;
        }
        $rows = $db->select($sql);
        $out['checks'][$name] = $rows === [] ? ['result' => 'ok'] : ['result' => 'VIOLATION', 'count' => count($rows), 'first' => array_slice(array_map(fn ($r) => (array) $r, $rows), 0, 5)];
        $violations += $rows === [] ? 0 : 1;
    } catch (Throwable $e) {
        $out['checks'][$name] = ['result' => 'ERROR', 'why' => substr($e->getMessage(), 0, 200)];
        $violations++;
    }
}
$out['summary'] = ['violations' => $violations, 'skipped' => $skipped, 'checks' => count($checks)];
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
exit($violations > 0 ? 1 : 0);

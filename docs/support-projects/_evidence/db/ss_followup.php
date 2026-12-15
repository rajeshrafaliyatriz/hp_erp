<?php
/**
 * READ-ONLY follow-up measurement for Support Projects (PROMPT.md Step 1), 15 Dec 2026. Same rules as ss_measure.php: SELECT only, read-only session,
 * counts and business names only (project and workstream names, department names), never personal data.
 *
 *   php Docs/support-projects/_evidence/db/ss_followup.php [connection]
 *   live: DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php Docs/support-projects/_evidence/db/ss_followup.php live
 *
 * Prints JSON to stdout and writes ss_followup-<connection>-<YYYYMMDD>.json next to this file.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');

$out = ['connection' => $conn, 'host' => config("database.connections.$conn.host")];

function q(string $label, callable $fn, array &$out): void
{
    try {
        $out[$label] = $fn();
    } catch (Throwable $e) {
        $out[$label] = ['error' => substr($e->getMessage(), 0, 300)];
    }
}

$hasDue = "(t.task_date IS NOT NULL AND CAST(t.task_date AS CHAR) NOT IN ('','0000-00-00'))";
$hasStart = "(t.planned_start_date IS NOT NULL AND CAST(t.planned_start_date AS CHAR) NOT IN ('','0000-00-00'))";

q('projects', fn () => $db->select("SELECT p.id, p.sub_institute_id AS tenant, p.code, p.name, p.status, p.syear, p.start_date, p.due_date, p.department_id, p.manager_id, p.crm_organization_id, p.archived_at,
    (SELECT COUNT(*) FROM task_management_project_tasks pt WHERE pt.project_id = p.id) AS task_links,
    (SELECT COUNT(*) FROM task_management_workstreams w WHERE w.project_id = p.id) AS workstreams,
    (SELECT COUNT(*) FROM task_management_project_members m WHERE m.project_id = p.id) AS members,
    (SELECT COUNT(*) FROM task_management_project_departments d WHERE d.project_id = p.id) AS departments
  FROM task_management_projects p ORDER BY p.sub_institute_id, p.id"), $out);

q('workstreams', fn () => $db->select('SELECT w.id, w.project_id, w.name, w.kind, w.status, w.start_date, w.due_date, w.parent_id FROM task_management_workstreams w ORDER BY w.project_id, w.sort_order, w.id'), $out);

q('effort_and_time_coverage_project_linked', fn () => $db->select("SELECT p.sub_institute_id AS tenant, COUNT(*) AS linked_tasks,
    SUM(CASE WHEN t.estimated_hours IS NOT NULL AND t.estimated_hours > 0 THEN 1 ELSE 0 END) AS with_estimated_hours,
    SUM(CASE WHEN t.time_start IS NOT NULL THEN 1 ELSE 0 END) AS with_time_of_day,
    SUM(CASE WHEN t.task_allocated_to IS NOT NULL AND t.task_allocated_to > 0 THEN 1 ELSE 0 END) AS with_assignee
  FROM task_management_project_tasks pt JOIN task t ON t.id = pt.task_id JOIN task_management_projects p ON p.id = pt.project_id
  WHERE t.deleted_at IS NULL GROUP BY p.sub_institute_id ORDER BY p.sub_institute_id"), $out);

q('effort_coverage_all_tasks', fn () => (array) $db->selectOne("SELECT COUNT(*) AS tasks,
    SUM(CASE WHEN t.estimated_hours IS NOT NULL AND t.estimated_hours > 0 THEN 1 ELSE 0 END) AS with_estimated_hours,
    SUM(CASE WHEN t.time_start IS NOT NULL THEN 1 ELSE 0 END) AS with_time_of_day
  FROM task t WHERE t.deleted_at IS NULL"), $out);

q('task_status_vocabulary_tenants_with_projects', fn () => $db->select("SELECT t.sub_institute_id AS tenant, UPPER(COALESCE(t.status,'(null)')) AS status, COUNT(*) AS n FROM task t
  WHERE t.deleted_at IS NULL AND t.sub_institute_id IN (SELECT DISTINCT sub_institute_id FROM task_management_projects) GROUP BY t.sub_institute_id, UPPER(COALESCE(t.status,'(null)')) ORDER BY t.sub_institute_id, n DESC"), $out);

q('project_linked_task_status_vocabulary', fn () => $db->select("SELECT UPPER(COALESCE(t.status,'(null)')) AS status, COUNT(*) AS n FROM task_management_project_tasks pt JOIN task t ON t.id = pt.task_id WHERE t.deleted_at IS NULL GROUP BY UPPER(COALESCE(t.status,'(null)')) ORDER BY n DESC"), $out);

// Dependencies on due-only data: what an FS edge can mean when neither task has a start date.
q('dependencies_detail', fn () => $db->select("SELECT d.id, d.sub_institute_id AS tenant, d.project_id, d.dependency_type, d.lag_days,
    pr.task_date AS pred_due, pr.planned_start_date AS pred_start, su.task_date AS succ_due, su.planned_start_date AS succ_start,
    UPPER(COALESCE(pr.status,'')) AS pred_status, UPPER(COALESCE(su.status,'')) AS succ_status
  FROM task_management_dependencies d JOIN task pr ON pr.id = d.predecessor_task_id JOIN task su ON su.id = d.successor_task_id
  ORDER BY d.sub_institute_id, d.id"), $out);

q('assignees_per_project_tenant_of_projects', fn () => $db->select("SELECT p.id AS project_id, COUNT(DISTINCT t.task_allocated_to) AS distinct_assignees
  FROM task_management_project_tasks pt JOIN task t ON t.id = pt.task_id JOIN task_management_projects p ON p.id = pt.project_id WHERE t.deleted_at IS NULL GROUP BY p.id ORDER BY p.id"), $out);

q('priority_values', fn () => $db->select("SELECT t.task_type AS priority, COUNT(*) AS n FROM task t WHERE t.deleted_at IS NULL AND t.sub_institute_id IN (SELECT DISTINCT sub_institute_id FROM task_management_projects) GROUP BY t.task_type ORDER BY n DESC LIMIT 12"), $out);

$json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
file_put_contents(__DIR__ . "/ss_followup-$conn-" . date('Ymd') . '.json', $json);
echo "wrote ss_followup-$conn-" . date('Ymd') . ".json\n";

<?php
/**
 * READ-ONLY measurement for Support Projects (PROMPT.md Step 1 a + b), 15 Dec 2026.
 *
 *   php Docs/support-projects/_evidence/db/ss_measure.php [connection] [output-folder]
 *   live: DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php Docs/support-projects/_evidence/db/ss_measure.php live
 *
 * SELECT and SHOW only; the session is made read-only first. Output is counts, ids, statuses, department names and menu/rights rows - business
 * configuration. Never e-mail addresses, phone numbers, personal names, ticket titles or customer names. The connection defaults to the app's own
 * (dev). `live` is the deployed production host (MariaDB 10.1.48); this script only reads, and no migration or write is run from here.
 *
 * Every query is wrapped so a missing table or column on one host is reported as {"error": ...} instead of ending the run (a migration is not a
 * schema). Table existence uses information_schema, never Schema::hasTable().
 *
 * Writes two files into the output folder (default: this folder):
 *   ss_measure-<connection>-<YYYYMMDD>.json   the numbers and rows
 *   schema-<connection>-<YYYYMMDD>.sql        SHOW CREATE TABLE for every table in TABLES that exists (the schema as the host really has it)
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$outDir = rtrim($argv[2] ?? __DIR__, '/\\');
$db = DB::connection($conn);

try {
    $db->statement('SET SESSION TRANSACTION READ ONLY');
} catch (Throwable $e) {
    fwrite(STDERR, 'could not make the session read-only: ' . $e->getMessage() . "\n");
    exit(2);
}

$out = [
    'connection' => $conn,
    'host' => config("database.connections.$conn.host"),
    'database' => config("database.connections.$conn.database"),
    'measured_at_php' => date('c'),
    'task_links_enabled_config' => config('task_links.enabled'),
];

const TABLES = [
    'task', 'task_management_projects', 'task_management_project_members', 'task_management_project_departments',
    'task_management_workstreams', 'task_management_project_tasks', 'task_management_dependencies', 'task_management_milestones',
    'task_management_backlog_items', 'task_management_idempotency_keys', 'task_management_calendar_events',
    'task_links', 'crm_tickets', 'crm_organizations', 'crm_sla_policies', 'hrms_departments',
    'tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'school_setup', 'academic_year',
];

function q(string $label, callable $fn, array &$out): void
{
    try {
        $out[$label] = $fn();
    } catch (Throwable $e) {
        $out[$label] = ['error' => substr($e->getMessage(), 0, 300)];
    }
}

function exists($db, string $table): bool
{
    return $db->select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
}

$schema = '';
$present = [];
foreach (TABLES as $t) {
    $present[$t] = exists($db, $t);
    if ($present[$t]) {
        $row = (array) $db->selectOne("SHOW CREATE TABLE `$t`");
        $schema .= "-- $t\n" . (array_values($row)[1] ?? '') . ";\n\n";
    }
}
$out['tables_present'] = $present;

q('server', fn () => (array) $db->selectOne('SELECT VERSION() AS version, @@sql_mode AS sql_mode, @@explicit_defaults_for_timestamp AS explicit_defaults_for_timestamp, @@time_zone AS time_zone, @@system_time_zone AS system_time_zone, NOW() AS now_db'), $out);

// ── migrations recorded on this host (the diff dev vs live is made from these two lists) ─────────────────────────────────────────────────────────
q('migrations_relevant', fn () => $db->select("SELECT migration, batch FROM migrations WHERE migration LIKE '%task_management%' OR migration LIKE '%task_links%' OR migration LIKE '%crm_ticket%' OR migration LIKE '%crm_sla%' OR migration LIKE '%hrms_departments%' OR migration LIKE '%project%' OR migration LIKE '%task_competency%' OR migration LIKE '%idempotency%' ORDER BY migration"), $out);
q('migrations_2027_recorded', fn () => $db->select("SELECT migration, batch FROM migrations WHERE migration >= '2027_01' ORDER BY migration"), $out);

// ── date coverage of tasks: the number that decides whether a Gantt can show bars (hypothesis H1) ────────────────────────────────────────────────
$hasDue = "(t.task_date IS NOT NULL AND CAST(t.task_date AS CHAR) NOT IN ('','0000-00-00'))";
$hasStart = "(t.planned_start_date IS NOT NULL AND CAST(t.planned_start_date AS CHAR) NOT IN ('','0000-00-00'))";
$buckets = "COUNT(*) AS tasks,
  SUM(CASE WHEN $hasDue AND $hasStart THEN 1 ELSE 0 END) AS both_dates,
  SUM(CASE WHEN $hasDue AND NOT $hasStart THEN 1 ELSE 0 END) AS due_only,
  SUM(CASE WHEN NOT $hasDue AND $hasStart THEN 1 ELSE 0 END) AS start_only,
  SUM(CASE WHEN NOT $hasDue AND NOT $hasStart THEN 1 ELSE 0 END) AS no_dates,
  SUM(CASE WHEN $hasDue AND $hasStart AND t.planned_start_date > t.task_date THEN 1 ELSE 0 END) AS start_after_due,
  SUM(CASE WHEN $hasDue AND $hasStart AND t.planned_start_date = t.task_date THEN 1 ELSE 0 END) AS one_day_span,
  SUM(CASE WHEN UPPER(COALESCE(t.status,'')) = 'COMPLETED' THEN 1 ELSE 0 END) AS completed";

q('projects_per_tenant', fn () => $db->select("SELECT p.sub_institute_id AS tenant, COUNT(*) AS projects,
    SUM(CASE WHEN p.archived_at IS NOT NULL THEN 1 ELSE 0 END) AS archived,
    SUM(CASE WHEN p.crm_organization_id IS NOT NULL THEN 1 ELSE 0 END) AS with_customer_org,
    SUM(CASE WHEN p.manager_id IS NOT NULL AND p.manager_id > 0 THEN 1 ELSE 0 END) AS with_manager,
    SUM(CASE WHEN p.start_date IS NOT NULL AND p.due_date IS NOT NULL THEN 1 ELSE 0 END) AS with_window,
    GROUP_CONCAT(DISTINCT p.syear ORDER BY p.syear SEPARATOR ',') AS syears,
    GROUP_CONCAT(DISTINCT p.status ORDER BY p.status SEPARATOR ',') AS statuses
  FROM task_management_projects p GROUP BY p.sub_institute_id ORDER BY p.sub_institute_id"), $out);

q('task_dates_tenants_with_projects', fn () => $db->select("SELECT t.sub_institute_id AS tenant, $buckets
  FROM task t WHERE t.deleted_at IS NULL AND t.sub_institute_id IN (SELECT DISTINCT sub_institute_id FROM task_management_projects)
  GROUP BY t.sub_institute_id ORDER BY t.sub_institute_id"), $out);

q('task_dates_project_linked', fn () => $db->select("SELECT p.sub_institute_id AS tenant, $buckets
  FROM task_management_project_tasks pt JOIN task t ON t.id = pt.task_id JOIN task_management_projects p ON p.id = pt.project_id
  WHERE t.deleted_at IS NULL GROUP BY p.sub_institute_id ORDER BY p.sub_institute_id"), $out);

q('task_dates_all_tasks_global', fn () => (array) $db->selectOne("SELECT $buckets FROM task t WHERE t.deleted_at IS NULL"), $out);

q('project_task_links', fn () => $db->select("SELECT p.sub_institute_id AS tenant, COUNT(*) AS links, COUNT(DISTINCT pt.task_id) AS distinct_tasks,
    SUM(CASE WHEN pt.workstream_id IS NOT NULL THEN 1 ELSE 0 END) AS placed_in_workstream
  FROM task_management_project_tasks pt JOIN task_management_projects p ON p.id = pt.project_id GROUP BY p.sub_institute_id ORDER BY p.sub_institute_id"), $out);

q('tasks_in_two_or_more_projects', fn () => $db->select("SELECT x.tid AS tenant, COUNT(*) AS tasks_in_multiple_projects FROM (
    SELECT pt.task_id, MIN(pr.sub_institute_id) AS tid, COUNT(*) AS c FROM task_management_project_tasks pt JOIN task_management_projects pr ON pr.id = pt.project_id GROUP BY pt.task_id HAVING COUNT(*) > 1) x
  GROUP BY x.tid ORDER BY x.tid"), $out);

q('task_syear_vs_project_syear', fn () => $db->select("SELECT p.sub_institute_id AS tenant, COUNT(*) AS linked_tasks,
    SUM(CASE WHEN CAST(t.SYEAR AS CHAR) <> CAST(p.syear AS CHAR) THEN 1 ELSE 0 END) AS task_year_differs_from_project_year
  FROM task_management_project_tasks pt JOIN task t ON t.id = pt.task_id JOIN task_management_projects p ON p.id = pt.project_id
  WHERE t.deleted_at IS NULL GROUP BY p.sub_institute_id ORDER BY p.sub_institute_id"), $out);

q('task_syear_spread_tenants_with_projects', fn () => $db->select("SELECT t.sub_institute_id AS tenant, t.SYEAR AS syear, COUNT(*) AS tasks FROM task t
  WHERE t.deleted_at IS NULL AND t.sub_institute_id IN (SELECT DISTINCT sub_institute_id FROM task_management_projects)
  GROUP BY t.sub_institute_id, t.SYEAR ORDER BY t.sub_institute_id, t.SYEAR"), $out);

q('academic_year_rows_for_those_tenants', fn () => $db->select("SELECT * FROM academic_year WHERE sub_institute_id IN (SELECT DISTINCT sub_institute_id FROM task_management_projects) ORDER BY sub_institute_id LIMIT 60"), $out);

// ── project structure ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
q('workstreams_per_tenant', fn () => $db->select("SELECT p.sub_institute_id AS tenant, COUNT(*) AS workstreams,
    SUM(CASE WHEN w.start_date <=> p.start_date AND w.due_date <=> p.due_date THEN 1 ELSE 0 END) AS window_identical_to_project
  FROM task_management_workstreams w JOIN task_management_projects p ON p.id = w.project_id GROUP BY p.sub_institute_id ORDER BY p.sub_institute_id"), $out);
q('workstream_kinds', fn () => $db->select("SELECT p.sub_institute_id AS tenant, w.kind, COUNT(*) AS n FROM task_management_workstreams w JOIN task_management_projects p ON p.id = w.project_id GROUP BY p.sub_institute_id, w.kind ORDER BY p.sub_institute_id"), $out);
q('project_departments_per_tenant', fn () => $db->select("SELECT p.sub_institute_id AS tenant,
    SUM(CASE WHEN c.n >= 2 THEN 1 ELSE 0 END) AS with_two_or_more_departments,
    SUM(CASE WHEN c.n = 1 THEN 1 ELSE 0 END) AS with_one_department,
    SUM(CASE WHEN c.n IS NULL THEN 1 ELSE 0 END) AS with_no_department_row
  FROM task_management_projects p LEFT JOIN (SELECT project_id, COUNT(*) AS n FROM task_management_project_departments GROUP BY project_id) c ON c.project_id = p.id
  GROUP BY p.sub_institute_id ORDER BY p.sub_institute_id"), $out);
q('project_member_roles', fn () => $db->select("SELECT p.sub_institute_id AS tenant, m.role, COUNT(*) AS n FROM task_management_project_members m JOIN task_management_projects p ON p.id = m.project_id GROUP BY p.sub_institute_id, m.role ORDER BY p.sub_institute_id"), $out);
q('dependencies_per_tenant', fn () => $db->select("SELECT sub_institute_id AS tenant, dependency_type, COUNT(*) AS n, SUM(CASE WHEN lag_days <> 0 THEN 1 ELSE 0 END) AS with_lag, SUM(CASE WHEN project_id IS NULL THEN 1 ELSE 0 END) AS without_project
  FROM task_management_dependencies GROUP BY sub_institute_id, dependency_type ORDER BY sub_institute_id"), $out);
q('milestones_per_tenant', fn () => $db->select("SELECT sub_institute_id AS tenant, status, COUNT(*) AS n FROM task_management_milestones GROUP BY sub_institute_id, status ORDER BY sub_institute_id"), $out);

// ── tickets and their links to tasks ───────────────────────────────────────────────────────────────────────────────────────────────────────────
q('tickets_per_tenant', fn () => $db->select("SELECT k.sub_institute_id AS tenant, COUNT(*) AS tickets,
    SUM(CASE WHEN k.status IS NULL OR k.status <> 'Closed' THEN 1 ELSE 0 END) AS open_tickets,
    SUM(CASE WHEN (k.status IS NULL OR k.status <> 'Closed') AND (k.assigned_to IS NULL OR k.assigned_to = 0) THEN 1 ELSE 0 END) AS open_unassigned,
    SUM(CASE WHEN k.assigned_to IS NOT NULL AND k.assigned_to > 0 THEN 1 ELSE 0 END) AS assigned,
    SUM(CASE WHEN k.organization_id IS NOT NULL THEN 1 ELSE 0 END) AS with_customer_org,
    SUM(CASE WHEN l.id IS NOT NULL THEN 1 ELSE 0 END) AS with_linked_task
  FROM crm_tickets k LEFT JOIN task_links l ON l.sub_institute_id = k.sub_institute_id AND l.source_type = 'ticket' AND l.source_id = k.id
  WHERE k.deleted_at IS NULL GROUP BY k.sub_institute_id ORDER BY k.sub_institute_id"), $out);
q('task_links_by_type', fn () => $db->select("SELECT sub_institute_id AS tenant, source_type, COUNT(*) AS n FROM task_links GROUP BY sub_institute_id, source_type ORDER BY sub_institute_id, source_type"), $out);
q('ticket_linked_tasks_dates', fn () => $db->select("SELECT l.sub_institute_id AS tenant, $buckets
  FROM task_links l JOIN task t ON t.id = l.task_id WHERE l.source_type = 'ticket' AND t.deleted_at IS NULL GROUP BY l.sub_institute_id ORDER BY l.sub_institute_id"), $out);
q('customer_organisations_per_tenant', fn () => $db->select("SELECT sub_institute_id AS tenant, COUNT(*) AS organisations FROM crm_organizations WHERE deleted_at IS NULL GROUP BY sub_institute_id ORDER BY sub_institute_id"), $out);
q('sla_policies', fn () => $db->select('SELECT * FROM crm_sla_policies ORDER BY sub_institute_id, id LIMIT 60'), $out);

// ── departments and people (how differently tenants are shaped) ────────────────────────────────────────────────────────────────────────────────
q('hrms_departments_columns', fn () => array_column($db->select('SHOW COLUMNS FROM hrms_departments'), 'Field'), $out);
q('departments_of_tenants_with_projects_or_tickets', function () use ($db) {
    $cols = array_column($db->select('SHOW COLUMNS FROM hrms_departments'), 'Field');
    $sel = implode(', ', array_map(fn ($c) => "`$c`", array_values(array_intersect(['id', 'sub_institute_id', 'department', 'status', 'deleted_at', 'location_id'], $cols))));
    $notDeleted = in_array('deleted_at', $cols, true) ? ' AND deleted_at IS NULL' : '';

    // Plain SQL on purpose: the query builder wraps a UNION inside IN (...) in parentheses, which MariaDB 10.1 (live) refuses.
    return $db->select("SELECT $sel FROM hrms_departments WHERE sub_institute_id IN (SELECT sub_institute_id FROM task_management_projects UNION SELECT sub_institute_id FROM crm_tickets)$notDeleted ORDER BY sub_institute_id, id");
}, $out);
q('departments_per_tenant_count', fn () => $db->select('SELECT sub_institute_id AS tenant, COUNT(*) AS departments FROM hrms_departments GROUP BY sub_institute_id ORDER BY sub_institute_id'), $out);
q('active_users_and_missing_department', fn () => $db->select("SELECT u.sub_institute_id AS tenant, COUNT(*) AS active_users,
    SUM(CASE WHEN u.department_id IS NULL OR u.department_id = 0 THEN 1 ELSE 0 END) AS without_department
  FROM tbluser u WHERE u.status = 1 AND u.deleted_at IS NULL
    AND u.sub_institute_id IN (SELECT DISTINCT sub_institute_id FROM task_management_projects UNION SELECT DISTINCT sub_institute_id FROM crm_tickets)
  GROUP BY u.sub_institute_id ORDER BY u.sub_institute_id"), $out);

// ── who holds Support / Task Management rights (menu rows and the rights table, raw) ───────────────────────────────────────────────────────────
q('menu_rows_support_and_task', fn () => $db->select("SELECT id, menu_name, parent_id, level, access_link, status, sub_institute_id FROM tblmenumaster_g2g
  WHERE deleted_at IS NULL AND (access_link LIKE '/module/crm/support%' OR access_link LIKE '%task-management%' OR access_link LIKE '%/task%' OR access_link LIKE '%project%')
  ORDER BY parent_id, id"), $out);
q('rights_table_columns', fn () => array_column($db->select('SHOW COLUMNS FROM tblgroupwise_rights_g2g'), 'Field'), $out);
q('rights_rows_for_support_menu_rows', function () use ($db) {
    $cols = array_column($db->select('SHOW COLUMNS FROM tblgroupwise_rights_g2g'), 'Field');
    $menuCol = in_array('menu_id', $cols, true) ? 'menu_id' : (in_array('menu_master_id', $cols, true) ? 'menu_master_id' : null);
    if ($menuCol === null) {
        return ['error' => 'no menu column found', 'columns' => $cols];
    }
    $ids = $db->table('tblmenumaster_g2g')->whereNull('deleted_at')->where('access_link', 'like', '/module/crm/support%')->pluck('id')->all();
    if ($ids === []) {
        return [];
    }

    return $db->table('tblgroupwise_rights_g2g')->whereIn($menuCol, $ids)->orderBy($menuCol)->limit(400)->get()->all();
}, $out);

$stamp = date('Ymd');
file_put_contents("$outDir/ss_measure-$conn-$stamp.json", json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
file_put_contents("$outDir/schema-$conn-$stamp.sql", $schema);
echo "wrote ss_measure-$conn-$stamp.json and schema-$conn-$stamp.sql in $outDir (" . count(array_filter($present)) . ' of ' . count(TABLES) . " tables present)\n";

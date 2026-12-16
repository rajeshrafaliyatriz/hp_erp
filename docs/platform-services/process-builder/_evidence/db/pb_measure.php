<?php
/**
 * READ-ONLY measurement of everything the two process systems store, and of what they touch
 * (Platform Services > Process Builder, started 15 Dec 2026).
 *
 *   php docs/platform-services/process-builder/_evidence/db/pb_measure.php [connection] [output-folder]
 *   (live: DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php ... live)
 *
 * SELECT and SHOW only; the session is made read-only first. Counts, ids, statuses, process names and step titles (business content);
 * never e-mail addresses, phone numbers or personal names. The connection defaults to the app's own (dev, 202.47.117.220).
 * `live` is the deployed production host (MariaDB 10.1.48). The owner allowed live work with safeguards on 15 Dec 2026; this script only reads.
 *
 * Every query is wrapped so one missing table or column on one host is reported as "error" instead of ending the run (a migration is not a
 * schema). Table existence uses information_schema, never Schema::hasTable().
 *
 * Writes two files into the output folder (default: this folder):
 *   pb_measure-<connection>-<YYYYMMDD>.json   the numbers and rows
 *   schema-<connection>-<YYYYMMDD>.sql        SHOW CREATE TABLE for every table in $TABLES that exists (the schema as the host really has it)
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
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
    'g2g_process', 'g2g_process_task', 'g2g_process_version',
    'department_processes', 'department_process_steps', 'department_process_edges', 'department_process_versions',
    'department_process_runs', 'department_process_run_steps', 'department_process_run_events', 'department_process_task_drafts',
    'task_links', 'task_management_idempotency_keys', 'tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'school_setup', 'academic_year',
];

function q(string $label, callable $fn, array &$out): void
{
    try {
        $out[$label] = $fn();
    } catch (Throwable $e) {
        $out[$label] = ['error' => substr($e->getMessage(), 0, 240)];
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

q('counts', function () use ($db, $present) {
    $c = [];
    foreach (['g2g_process', 'g2g_process_task', 'g2g_process_version', 'department_processes', 'department_process_steps', 'department_process_edges',
        'department_process_versions', 'department_process_runs', 'department_process_run_steps', 'department_process_run_events',
        'department_process_task_drafts', 'task_links'] as $t) {
        $c[$t] = $present[$t] ? (int) $db->table($t)->count() : null;
    }

    return $c;
}, $out);

q('g2g_process', fn () => $db->table('g2g_process')->orderBy('id')->get(['id', 'sub_institute_id', 'name', 'module', 'status', 'created_at', 'updated_at'])->all(), $out);
q('g2g_process_task_with_task_status', fn () => $db->table('g2g_process_task as p')->leftJoin('task as t', 't.id', '=', 'p.task_id')
    ->orderBy('p.id')->get(['p.process_id', 'p.sub_institute_id', 'p.task_id', 'p.task_ref', 'p.title', 'p.assignee_id', 't.status as task_status', 't.SYEAR as task_syear', 't.task_date', 't.created_at as task_created_at', 't.updated_at as task_updated_at'])->all(), $out);
q('department_processes', fn () => $db->table('department_processes')->orderBy('id')->get(['id', 'sub_institute_id', 'department_id', 'name', 'category', 'status', 'current_version', 'trigger_type', 'deleted_at', 'created_at'])->all(), $out);
q('department_process_versions', fn () => $db->table('department_process_versions')->orderBy('id')->get(['id', 'process_id', 'sub_institute_id', 'version_number', 'published_at'])->all(), $out);
q('step_counts_per_process', fn () => $db->table('department_process_steps')->select('process_id', DB::raw('COUNT(*) as steps'))->groupBy('process_id')->orderBy('process_id')->get()->all(), $out);
q('step_types', fn () => $db->table('department_process_steps')->select('step_type', 'assignee_type', DB::raw('COUNT(*) as n'))->groupBy('step_type', 'assignee_type')->orderBy('step_type')->get()->all(), $out);
q('department_process_runs', fn () => $db->table('department_process_runs')->orderBy('id')->get(['id', 'process_id', 'process_version', 'sub_institute_id', 'department_id', 'subject_type', 'subject_id', 'status', 'started_at', 'completed_at'])->all(), $out);
q('department_process_run_steps_with_task_status', fn () => $db->table('department_process_run_steps as r')->leftJoin('task as t', 't.id', '=', 'r.task_id')
    ->orderBy('r.id')->get(['r.id', 'r.run_id', 'r.step_node_key', 'r.step_type_snapshot', 'r.assignee_user_id', 'r.status', 'r.task_id', 'r.due_at', 'r.updated_at', 't.status as task_status', 't.SYEAR as task_syear'])->all(), $out);
q('run_event_types', fn () => $db->table('department_process_run_events')->select('event_type', DB::raw('COUNT(*) as n'))->groupBy('event_type')->get()->all(), $out);

q('idempotency_keys_process', fn () => $db->table('task_management_idempotency_keys')
    ->where(fn ($q) => $q->where('idempotency_key', 'like', 'process-%')->orWhere('idempotency_key', 'like', 'dept-process-%'))
    ->orderBy('id')->get(['sub_institute_id', 'idempotency_key', 'task_id'])->all(), $out);

q('tenants_involved', function () use ($db) {
    $ids = collect($db->table('g2g_process')->pluck('sub_institute_id'))
        ->merge($db->table('department_processes')->pluck('sub_institute_id'))
        ->merge($db->table('g2g_process_task')->pluck('sub_institute_id'))->unique()->values()->all();
    $rows = [];
    foreach ($ids as $t) {
        $rows[] = [
            'tenant' => (int) $t,
            'school_setup_syear' => $db->table('school_setup')->where('Id', $t)->value('syear'),
            'academic_year_syear' => $db->table('academic_year')->where('sub_institute_id', $t)->pluck('syear')->all(),
            'active_users' => (int) $db->table('tbluser')->where('sub_institute_id', $t)->where('status', 1)->whereNull('deleted_at')->count(),
            'task_syear_spread' => $db->table('task')->where('sub_institute_id', $t)->whereNull('deleted_at')->select('SYEAR', DB::raw('COUNT(*) as n'))->groupBy('SYEAR')->get()->all(),
        ];
    }

    return $rows;
}, $out);

q('menu_level1', function () use ($db) {
    $rows = [];
    foreach ($db->table('tblmenumaster_g2g')->whereNull('deleted_at')->where('level', 1)->orderBy('sort_order')->get(['id', 'menu_name', 'access_link', 'status', 'sub_institute_id']) as $m) {
        $m = (array) $m;
        $m['children_all'] = (int) $db->table('tblmenumaster_g2g')->whereNull('deleted_at')->where('parent_id', $m['id'])->count();
        $m['children_visible'] = (int) $db->table('tblmenumaster_g2g')->whereNull('deleted_at')->where('parent_id', $m['id'])->where('status', 1)->count();
        $rows[] = $m;
    }

    return $rows;
}, $out);
q('menu_level2_visible_sample_access_links', fn () => $db->table('tblmenumaster_g2g')->whereNull('deleted_at')->where('level', 2)->where('status', 1)->orderBy('parent_id')->orderBy('sort_order')->get(['id', 'parent_id', 'menu_name', 'access_link'])->all(), $out);
q('menu_platform_services_rows', fn () => $db->table('tblmenumaster_g2g')->whereNull('deleted_at')->where('access_link', 'like', '/platform-services%')->orderBy('id')->get(['id', 'menu_name', 'parent_id', 'level', 'access_link', 'status'])->all(), $out);
q('menu_department_management_rows', fn () => $db->table('tblmenumaster_g2g')->whereNull('deleted_at')->where('access_link', 'like', '%department-management%')->get(['id', 'menu_name', 'parent_id', 'level', 'access_link', 'status'])->all(), $out);

$stamp = date('Ymd');
file_put_contents("$outDir/pb_measure-$conn-$stamp.json", json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
file_put_contents("$outDir/schema-$conn-$stamp.sql", $schema);
echo "wrote pb_measure-$conn-$stamp.json and schema-$conn-$stamp.sql in $outDir (" . count(array_filter($present)) . " of " . count(TABLES) . " tables present)\n";

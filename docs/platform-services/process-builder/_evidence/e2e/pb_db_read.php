<?php
/**
 * READ-ONLY database assertions for the Process Builder end-to-end run (15 Dec 2026). The API's own answer is never the evidence; this is.
 *
 *   php pb_db_read.php process <id>
 *   php pb_db_read.php run <id>                 run, its steps, the task each step raised, the task_links row, the bell notice
 *   php pb_db_read.php task <id>
 *   php pb_db_read.php events <run id>
 *   php pb_db_read.php group <tenant> <key>
 *   php pb_db_read.php counts <tenant>          process, version, run, task and group counts for the tenant (to prove a preview stores nothing)
 *   php pb_db_read.php menu                     the hidden "Process builder" menu row and who holds it
 *
 * SELECT only; the session is made read-only first. Business content and ids only.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$db = DB::connection();
$db->statement('SET SESSION TRANSACTION READ ONLY');

$kind = $argv[1] ?? '';
$a = $argv[2] ?? null;
$b = $argv[3] ?? null;
$out = null;

switch ($kind) {
    case 'process':
        $row = $db->selectOne('SELECT * FROM department_processes WHERE id = ?', [(int) $a]);
        $out = ['process' => $row,
            'steps' => (int) $db->selectOne('SELECT COUNT(*) AS n FROM department_process_steps WHERE process_id = ?', [(int) $a])->n,
            'edges' => (int) $db->selectOne('SELECT COUNT(*) AS n FROM department_process_edges WHERE process_id = ?', [(int) $a])->n,
            'versions' => $db->select('SELECT version_number, published_at FROM department_process_versions WHERE process_id = ? ORDER BY version_number', [(int) $a])];
        break;

    case 'run':
        $run = $db->selectOne('SELECT * FROM department_process_runs WHERE id = ?', [(int) $a]);
        $steps = $db->select(
            'SELECT s.id AS run_step_id, s.step_node_key AS node, s.step_title_snapshot AS title, s.step_type_snapshot AS type, s.status AS step_status, s.task_id,
                    s.assignee_user_id, s.due_at, s.completed_by, s.outcome,
                    t.status AS task_status, t.SYEAR AS task_syear, t.task_allocated_to AS task_assignee, t.task_allocated AS task_giver, t.task_date AS task_due, t.task_title, t.task_description,
                    l.id AS link_id, l.source_type AS link_type, l.source_id AS link_source
               FROM department_process_run_steps s
               LEFT JOIN task t ON t.id = s.task_id
               LEFT JOIN task_links l ON l.task_id = s.task_id AND l.source_type = \'process_step\'
              WHERE s.run_id = ? ORDER BY s.id',
            [(int) $a]
        );
        $bells = [];
        foreach ($steps as $s) {
            if ($s->task_id) {
                $bells[(int) $s->task_id] = $db->select('SELECT user_id, type, title FROM task_management_notifications WHERE task_id = ?', [(int) $s->task_id]);
            }
        }
        $out = ['run' => $run, 'steps' => $steps, 'bell_by_task' => $bells];
        break;

    case 'task':
        $out = $db->selectOne('SELECT id, task_title, status, SYEAR, task_allocated_to, task_allocated, task_date, sub_institute_id, approve_remarks FROM task WHERE id = ?', [(int) $a]);
        break;

    case 'events':
        $out = $db->select('SELECT id, event_type, actor_user_id, run_step_id, payload, created_at FROM department_process_run_events WHERE run_id = ? ORDER BY id', [(int) $a]);
        break;

    case 'notices':   // the in-app notices a Notify step wrote for an organisation (type process_notice: no task behind them)
        $out = $db->select("SELECT user_id, type, title, body, task_id FROM task_management_notifications WHERE type = 'process_notice' AND sub_institute_id = ? ORDER BY id", [(int) $a]);
        break;

    case 'group':
        $out = $db->selectOne('SELECT * FROM process_groups WHERE sub_institute_id = ? AND group_key = ?', [(int) $a, (string) $b]);
        break;

    case 'counts':
        $t = (int) $a;
        $out = [
            'processes' => (int) $db->selectOne('SELECT COUNT(*) AS n FROM department_processes WHERE sub_institute_id = ?', [$t])->n,
            'runs' => (int) $db->selectOne('SELECT COUNT(*) AS n FROM department_process_runs WHERE sub_institute_id = ?', [$t])->n,
            'tasks' => (int) $db->selectOne('SELECT COUNT(*) AS n FROM task WHERE sub_institute_id = ?', [$t])->n,
            'groups' => Schema::hasTable('process_groups') ? (int) $db->selectOne('SELECT COUNT(*) AS n FROM process_groups WHERE sub_institute_id = ?', [$t])->n : null,
        ];
        break;

    case 'modules':   // <tenant> <administrator profile id>: the places the CONTRACT (section 5.1) says this organisation should be offered
        $out = $db->select(
            "SELECT m.id, m.menu_name, m.access_link,
                    (SELECT COUNT(*) FROM tblmenumaster_g2g c WHERE c.parent_id = m.id AND c.status = 1 AND c.deleted_at IS NULL
                        AND c.access_link NOT LIKE '/platform-services%' AND (c.sub_institute_id IS NULL OR c.sub_institute_id = '' OR FIND_IN_SET(?, c.sub_institute_id))) AS subs
               FROM tblmenumaster_g2g m
               JOIN tblgroupwise_rights_g2g r ON r.menu_id = m.id AND r.profile_id = ? AND r.can_view = 1
              WHERE m.parent_id = 0 AND m.status = 1 AND m.deleted_at IS NULL AND (m.sub_institute_id IS NULL OR m.sub_institute_id = '' OR FIND_IN_SET(?, m.sub_institute_id))
                AND m.access_link NOT LIKE '/platform-services%'
             HAVING subs > 0
              ORDER BY m.sort_order, m.id",
            [(int) $a, (int) $b, (int) $a]
        );
        break;

    case 'audit_max':
        $out = ['max_id' => (int) ($db->selectOne('SELECT COALESCE(MAX(id), 0) AS m FROM g2g_event WHERE sub_institute_id = ?', [(int) $a])->m)];
        break;

    case 'audit_since':   // events of the organisation written after <id>: what the audit trail got from one request
        $rows = $db->select('SELECT * FROM g2g_event WHERE sub_institute_id = ? AND id > ? ORDER BY id', [(int) $a, (int) $b]);
        $out = array_map(function ($r) {
            $r = (array) $r;

            return array_intersect_key($r, array_flip(['id', 'type', 'entity_type', 'entity_id', 'actor_id', 'module', 'sub_module', 'summary', 'outcome', 'data_quality']));
        }, $rows);
        break;

    case 'menu':
        $row = $db->selectOne("SELECT id, menu_name, access_link, level, parent_id, status FROM tblmenumaster_g2g WHERE access_link = '/platform-services/add-process' AND deleted_at IS NULL");
        $out = ['row' => $row, 'holders' => $row ? $db->select('SELECT profile_id, can_view, can_add, can_edit, can_delete FROM tblgroupwise_rights_g2g WHERE menu_id = ? AND profile_id IN (SELECT id FROM tbluserprofilemaster WHERE sub_institute_id IN (99401, 99402))', [(int) $row->id]) : []];
        break;

    default:
        fwrite(STDERR, "unknown kind '$kind'\n");
        exit(2);
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";

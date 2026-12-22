<?php
/**
 * The two claims of the reports that the cold review (16 Dec 2026) could not find evidence for: (1) "live: the one running run's task has been untouched since 5 Oct" (run 1, step 2,
 * task 3686) and (2) "organisation 16's four tasks 4560-4563 are ownerless and still PENDING". READ ONLY: the session is opened `READ ONLY` and only SELECTs run; prints ids, status,
 * assignee id and the stamps; no name, no text of any task.
 *
 *   php live_orphans_check.php [connection]        (default: live)
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$db = DB::connection($argv[1] ?? 'live');
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo 'connection ', $argv[1] ?? 'live', ', version ', $db->selectOne('SELECT VERSION() v')->v, ', now ', $db->selectOne('SELECT NOW() n')->n, "\n";

echo "--- the running native run(s) and the tasks their steps hold\n";
foreach ($db->select("SELECT r.id AS run_id, r.sub_institute_id AS tenant, r.status AS run_status, rs.id AS run_step, rs.step_node_key, rs.status AS step_status, rs.task_id, rs.updated_at AS step_updated,
                              t.status AS task_status, t.task_allocated_to AS task_assignee, t.SYEAR AS task_syear, t.updated_at AS task_updated
                         FROM department_process_runs r
                         JOIN department_process_run_steps rs ON rs.run_id = r.id
                         LEFT JOIN task t ON t.id = rs.task_id
                        WHERE r.status = 'running' AND rs.task_id IS NOT NULL ORDER BY r.id, rs.id") as $row) {
    echo '  ', json_encode($row), "\n";
}

echo "--- organisation 16: the idempotency keys of the deleted old process 4 and the tasks they point at\n";
foreach ($db->select("SELECT k.idempotency_key, k.task_id, t.status AS task_status, t.task_allocated_to AS task_assignee, t.task_allocated AS task_giver, t.SYEAR AS task_syear, t.deleted_at, t.updated_at
                        FROM task_management_idempotency_keys k LEFT JOIN task t ON t.id = k.task_id
                       WHERE k.sub_institute_id = 16 AND k.idempotency_key LIKE 'process-4-%' ORDER BY k.task_id") as $row) {
    echo '  ', json_encode($row), "\n";
}
echo "old process 4 still there? ", $db->selectOne("SELECT COUNT(*) n FROM g2g_process WHERE sub_institute_id = 16 AND id = 4")->n, " row(s) in g2g_process; its task rows: ", $db->selectOne("SELECT COUNT(*) n FROM g2g_process_task WHERE sub_institute_id = 16 AND process_id = 4")->n, " in g2g_process_task\n";

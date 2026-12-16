<?php
/**
 * READ-ONLY: the `task` rows and run-step rows that pb07_probe.py created (Process Builder, 15 Dec 2026), so the claim "completing a step in the run does not
 * complete its task; completing the task does not move the step" is shown by the database and not by the API's own answer.
 *
 *   php docs/platform-services/process-builder/_evidence/e2e/pb07_rows.php <run id> [<run id> ...]
 *
 * SELECT only; the session is made read-only first. Business content and ids only.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$db = DB::connection();
$db->statement('SET SESSION TRANSACTION READ ONLY');

$out = [];
foreach (array_slice($argv, 1) as $runId) {
    $steps = $db->select(
        'SELECT s.id AS run_step_id, s.step_title_snapshot AS title, s.step_type_snapshot AS type, s.status AS step_status, s.task_id, s.assignee_user_id,
                t.status AS task_status, t.SYEAR AS task_syear, t.task_allocated_to AS task_assignee, t.task_allocated AS task_giver, t.sub_institute_id AS task_tenant
           FROM department_process_run_steps s
           LEFT JOIN task t ON t.id = s.task_id
          WHERE s.run_id = ? ORDER BY s.id',
        [(int) $runId]
    );
    $run = $db->selectOne('SELECT id, status, sub_institute_id AS tenant, department_id FROM department_process_runs WHERE id = ?', [(int) $runId]);
    $out['run_' . $runId] = ['run' => $run, 'steps' => $steps];
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";

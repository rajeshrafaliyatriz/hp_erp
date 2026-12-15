<?php
/**
 * The Support Projects part of the performance fixture (tenant 99610): marks the three Support Projects (project_kind = 'SUPPORT', parent_project_id = the main project) and writes the ten
 * ticket links (task_management_project_tickets). Both need the migrations of CONTRACT section 3, which are not on dev until the lead runs them; sp_perf_seed.php calls c2_perf_finish() at its
 * end (it does whatever is possible and reports what is pending), and this file can be run on its own later on an already seeded fixture, with no need to re-seed 600 tasks:
 *
 *   php Docs/support-projects/_evidence/e2e/sp_perf_finish.php
 *
 * Idempotent: running it twice changes nothing the second time. DEV only; every statement is restricted to tenant 99610.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (! function_exists('c2_perf_finish')) {
    /** @return array{kind_applied: bool, tickets_linked: int, pending: list<string>} */
    function c2_perf_finish(array $manifest, bool $quiet = false): array
    {
        $out = ['kind_applied' => false, 'tickets_linked' => 0, 'pending' => []];
        $projects = $manifest['projects'] ?? [];
        if (Schema::hasColumn('task_management_projects', 'project_kind') && Schema::hasColumn('task_management_projects', 'parent_project_id')) {
            foreach ($projects as $label => $p) {
                if (($p['kind'] ?? 'STANDARD') === 'SUPPORT') {
                    DB::table('task_management_projects')->where('id', $p['id'])->where('sub_institute_id', 99610)->update(['project_kind' => 'SUPPORT', 'parent_project_id' => $projects[$p['parent']]['id']]);
                }
            }
            $out['kind_applied'] = true;
        } else {
            $out['pending'][] = 'project_kind / parent_project_id (migration 1 of CONTRACT section 3)';
        }
        if (Schema::hasTable('task_management_project_tickets')) {
            $have = DB::table('task_management_project_tickets')->where('sub_institute_id', 99610)->pluck('ticket_id')->map(fn ($v) => (int) $v)->all();
            $rows = [];
            foreach (($manifest['tickets'] ?? []) as $t) {
                if (! empty($t['linked_to']) && ! in_array((int) $t['id'], $have, true)) {
                    $rows[] = ['sub_institute_id' => 99610, 'project_id' => $projects[$t['linked_to']]['id'], 'ticket_id' => (int) $t['id'], 'created_by' => $manifest['users']['u01'], 'created_at' => now(), 'updated_at' => now()];
                }
            }
            if ($rows !== []) {
                c2_put_many('task_management_project_tickets', $rows, 20);
            }
            $out['tickets_linked'] = (int) DB::table('task_management_project_tickets')->where('sub_institute_id', 99610)->count();
        } else {
            $out['pending'][] = 'task_management_project_tickets (migration 2 of CONTRACT section 3)';
        }

        return $out;
    }
}

if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    require_once __DIR__ . '/c2_common.php';
    c2_boot();
    c2_guard('sp_perf_finish');
    c2_graph_off();
    $file = __DIR__ . '/sp_perf_manifest.json';
    $manifest = c2_manifest_read($file);
    if (empty($manifest['projects'])) {
        fwrite(STDERR, "run sp_perf_seed.php first (no manifest).\n");
        exit(3);
    }
    $res = c2_perf_finish($manifest);
    c2_manifest_write($file, ['support' => $res]);
    echo json_encode($res) . "\n";
    exit($res['pending'] === [] ? 0 : 4);
}

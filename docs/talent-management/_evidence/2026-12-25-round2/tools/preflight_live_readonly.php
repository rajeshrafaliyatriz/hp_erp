<?php
/*
 * Round 2 pre-flight (25 Dec 2026): READ ONLY facts about the live MariaDB (connection "live") that the plan needs before building.
 *   php preflight_live_readonly.php           (NO e2e env: this must use the repository's own .env)
 * READ ONLY by construction: only SELECT / information_schema, inside START TRANSACTION READ ONLY (the server itself refuses a write), max_statement_time 20 s.
 * Prints counts per organisation id only: never a name, never a person's row, never a credential.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$cfg = config('database.connections.live');
echo "host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
$db = DB::connection('live');
echo 'server ' . $db->selectOne('select version() as v')->v . "\n";
$db->statement('SET SESSION max_statement_time = 20');
$db->unprepared('START TRANSACTION READ ONLY');

function q($db, string $title, string $sql): void
{
    echo "\n== $title\n";
    try {
        $rows = $db->select($sql);
        if (!$rows) {
            echo "(no rows)\n";
            return;
        }
        foreach ($rows as $row) {
            echo '  ' . json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";
        }
    } catch (Throwable $e) {
        $code = $e instanceof Illuminate\Database\QueryException ? (int) ($e->errorInfo[1] ?? 0) : 0;
        echo "  ERROR $code: " . preg_replace('~\s+~', ' ', substr($e->getMessage(), 0, 160)) . "\n";
    }
}

q($db, 'tables that matter exist (information_schema)',
    "select table_name, table_rows from information_schema.tables where table_schema = database() and table_name in
     ('talent_team_members','talent_team_roles','talent_assessment_blueprints','talent_candidate_assessments','talent_candidate_competency_scores','jobrole_competency_map','competency_kasba_item','s_user_jobrole','s_jobrole') order by table_name");

q($db, 'talent_team_members columns',
    "select column_name, column_type, is_nullable from information_schema.columns where table_schema = database() and table_name = 'talent_team_members' order by ordinal_position");

q($db, 'talent_candidate_assessments columns (fit_percent / strategy present?)',
    "select column_name, column_type from information_schema.columns where table_schema = database() and table_name = 'talent_candidate_assessments' and column_name in ('fit_percent','strategy','attempt_id','qualified')");

q($db, 'hiring team rows per organisation, role, active (counts only)',
    "select sub_institute_id, role, active, count(*) as n from talent_team_members where deleted_at is null group by sub_institute_id, role, active order by sub_institute_id");

q($db, 'assessment blueprints per organisation (soft-deleted counted apart)',
    "select sub_institute_id, sum(deleted_at is null) as live_rows, sum(deleted_at is not null) as removed_rows from talent_assessment_blueprints group by sub_institute_id");

q($db, 'candidate assessments per status',
    "select status, count(*) as n from talent_candidate_assessments group by status");

q($db, 'tenant job roles per organisation: all / linked to the skills catalogue',
    "select sub_institute_id, count(*) as roles, sum(catalogue_jobrole_id is not null) as catalogue_linked from s_user_jobrole where deleted_at is null group by sub_institute_id order by roles desc limit 12");

q($db, 'roles with at least one mapped competency, per organisation',
    "select sub_institute_id, count(distinct jobrole_id) as roles_with_map, count(*) as map_rows from jobrole_competency_map group by sub_institute_id order by roles_with_map desc limit 12");

q($db, 'roles whose mapped competencies have at least one KASBA item (what the competency exam needs), per organisation',
    "select m.sub_institute_id, count(distinct m.jobrole_id) as roles_with_items
       from jobrole_competency_map m join competency_kasba_item k on k.competency_id = m.competency_id
      group by m.sub_institute_id order by roles_with_items desc limit 12");

q($db, 'profiles that resolve to a standard role key, per organisation (hiring role links)',
    "select sub_institute_id, role_key, count(*) as n from tbluserprofilemaster where role_key is not null and role_key <> '' group by sub_institute_id, role_key order by sub_institute_id, role_key limit 40");

$db->unprepared('ROLLBACK');
echo "\n(done: read only, rolled back)\n";

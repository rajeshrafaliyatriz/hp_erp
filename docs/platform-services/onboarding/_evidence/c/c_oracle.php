<?php
// Track C. READ-ONLY two-source check. For several real dev organisations (and a person of each) the catalogue's proof is evaluated and compared with a hand-written SQL count.
// Prints one line per (organisation, step); a mismatch prints MISMATCH and the script exits 1.  php c_oracle.php [tenant ids...]
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Proof\ProofContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$tenants = array_map('intval', array_slice($argv, 1)) ?: [14, 3, 6, 7, 1, 999999];

// key => [table, extra condition after the organisation filter, user column or null, minimum]
$S = [
    'organization.centers' => ['org_locations', 'deleted_at is null', null, 1],
    'organization.departments' => ['hrms_departments', 'deleted_at is null', null, 1],
    'hrms.leave_types' => ['hrms_leave_types', 'deleted_at is null and status = 1', null, 1],
    'hrms.holidays' => ['hrms_holidays', 'deleted_at is null', null, 1],
    'hrms.entitlements' => ['hrms_leave_allocation', 'deleted_at is null', null, 1],
    'hrms.shifts' => ['hrms_shifts', 'deleted_at is null', null, 1],
    'hrms.payroll_types' => ['payroll_types', 'deleted_at is null', null, 1],
    'hrms.salary_structure' => ['employee_salary_structures', 'deleted_at is null', null, 1],
    'hrms.apply_leave' => ['hrms_emp_leaves', 'deleted_at is null', 'user_id', 1],
    'hrms.attendance' => ['hrms_attendances', 'deleted_at is null', 'user_id', 1],
    'hrms.expense_claim' => ['hrms_expense_claims', "deleted_at is null and status <> 'draft'", 'employee_id', 1],
    'talent.hiring_team' => ['talent_team_members', 'deleted_at is null and active = 1', null, 1],
    'talent.interview_panel' => ['talent_interview_panel', 'deleted_at is null', null, 1],
    'talent.offer_template' => ['talent_offer_templates', '1=1', null, 1],
    'talent.open_role' => ['talent_job_postings', "deleted_at is null and status = 'Active'", null, 1],
    'talent.first_application' => ['talent_job_applications', 'deleted_at is null', null, 1],
    'talent.interview' => ['talent_interview_schedules', 'deleted_at is null', null, 1],
    'talent.offer' => ['talent_offers', '1=1', null, 1],
    'talent.joiner_onboarding' => ['talent_onboarding_journeys', 'deleted_at is null', null, 1],
    'talent.internal_job' => ['s_mobility_applications', 'deleted_at is null', 'user_id', 1],
    'lms.course' => ['sub_std_map', 'deleted_at is null', null, 1],
    'lms.publish' => ['sub_std_map', 'deleted_at is null and status = 1', null, 1],
    'lms.assign' => ['lms_assignments', 'deleted_at is null', null, 1],
    'lms.session' => ['lms_virtual_classroom', 'deleted_at is null', null, 1],
    'lms.start_learning' => ['lms_content_progress', 'deleted_at is null', 'user_id', 1],
    'lms.finish_course' => ['lms_course_enroll', "deleted_at is null and status = 'completed'", 'user_id', 1],
    'lms.certificate' => ['lms_certificates', 'deleted_at is null', 'user_id', 1],
    'lms.simulation' => ['g2g_simulation_progress', '1=1', 'user_id', 1],
    'competency.competencies' => ['competency', 'deleted_at is null', null, 1],
    'competency.good_looks_like' => ['competency_kasba_item', '1=1', null, 1],
    'competency.framework' => ['s_competency_frameworks', 'deleted_at is null', null, 1],
    'competency.assessment_round' => ['s_competency_assessment_cycles', 'deleted_at is null', null, 1],
    'competency.development_plan' => ['s_competency_development_plans', 'deleted_at is null', null, 1],
    'competency.my_certifications' => ['s_competency_certifications', 'deleted_at is null', 'user_id', 1],
    'task.statuses' => ['task_management_statuses', 'active = 1', null, 1],
    'task.project' => ['task_management_projects', 'archived_at is null', null, 1],
    'task.dependency' => ['task_management_dependencies', '1=1', null, 1],
    'task.first_task' => ['task', 'deleted_at is null', 'created_by', 1],
    'task.finish_task' => ['task', "deleted_at is null and status = 'COMPLETED'", 'task_allocated_to', 1],
    'task.calendar' => ['task_management_calendar_events', 'deleted_at is null', 'owner_id', 1],
    'crm.products' => ['g2g_product_master', "status = 'active'", null, 1],
    'crm.campaign' => ['crm_campaigns', 'deleted_at is null', null, 1],
    'crm.organization' => ['crm_organizations', 'deleted_at is null', 'created_by', 1],
    'crm.contact' => ['crm_contacts', 'deleted_at is null', 'created_by', 1],
    'crm.lead' => ['crm_leads', 'deleted_at is null', 'created_by', 1],
    'crm.deal' => ['crm_opportunities', 'deleted_at is null', 'created_by', 1],
    'crm.quote' => ['crm_quotes', 'deleted_at is null', 'created_by', 1],
    'crm.ticket' => ['crm_tickets', 'deleted_at is null', 'created_by', 1],
    'platform.workflow' => ['g2g_automation', 'deleted_at is null', null, 1],
    'platform.process' => ['g2g_process', '1=1', null, 1],
    'platform.document' => ['document_library', 'deleted_at is null', 'created_by', 1],
];

$marker = Schema::hasColumn('tbluser', 'group_home_user_id');
$people = 'from tbluser where sub_institute_id = ? and status = 1 and deleted_at is null' . ($marker ? ' and group_home_user_id is null' : '');
$reg = CatalogueRegistry::default();
$bad = 0;
$lines = 0;

foreach ($tenants as $t) {
    $anyUser = (int) (DB::table('tbluser')->where('sub_institute_id', $t)->where('status', 1)->whereNull('deleted_at')->value('id') ?? 0);

    foreach ($reg->steps() as $key => $step) {
        $users = [0];

        if ($step->proof->perUser()) {
            $users = [];
            if (isset($S[$key]) && $S[$key][2]) {
                $withRows = (int) (DB::table($S[$key][0])->where('sub_institute_id', $t)->whereNotNull($S[$key][2])->value($S[$key][2]) ?? 0);
                if ($withRows) {
                    $users[] = $withRows;
                }
            }
            $users[] = $anyUser;
            $users[] = 987654321;
            $users = array_values(array_unique($users));
        }

        foreach ($users as $u) {
            $res = $step->proof->evaluate(new ProofContext($t, $u));
            $expected = null;
            $how = 'custom (no hand SQL)';

            if (isset($S[$key])) {
                [$table, $where, $ucol, $min] = $S[$key];
                $sql = "select count(*) c from `$table` where sub_institute_id = ? and $where" . ($ucol ? " and `$ucol` = ?" : '');
                $n = (int) DB::selectOne($sql, $ucol ? [$t, $u] : [$t])->c;
                $expected = $n >= $min;
                $how = "sql=$n";
            } elseif ($key === 'organization.profile') {
                $n = (int) DB::selectOne("select count(*) c from org_details where sub_institute_id = ? and trim(coalesce(legal_name,'')) <> '' and trim(coalesce(registered_address,'')) <> '' and trim(coalesce(industry,'')) <> ''", [$t])->c;
                $expected = $n >= 1;
                $how = "sql=$n";
            } elseif ($key === 'organization.people') {
                $n = (int) DB::selectOne("select count(*) c $people", [$t])->c;
                $expected = $n >= 2;
                $how = "sql=$n";
            } elseif ($key === 'organization.reporting_line') {
                $n = (int) DB::selectOne("select count(*) c $people and reporting_manager_id > 0", [$t])->c;
                $expected = $n >= 1;
                $how = "sql=$n";
            } elseif ($key === 'platform.email_account') {
                $n = (int) DB::selectOne("select count(*) c from smtp_details where sub_institute_id = ? and deleted_at is null and trim(coalesce(gmail,'')) <> '' and trim(coalesce(password,'')) <> ''", [$t])->c;
                $expected = $n >= 1;
                $how = "sql=$n";
            } elseif ($key === 'platform.field') {
                $n = (int) DB::selectOne('select count(*) c from g2g_field_meta where origin_sub_institute_id = ?', [$t])->c;
                $expected = $n >= 1;
                $how = "sql=$n";
            }

            $flag = $expected === null ? '' : ($expected === $res->done ? 'agree' : 'MISMATCH');

            if ($flag === 'MISMATCH') {
                $bad++;
            }

            $lines++;
            printf("t=%-6d u=%-9d %-30s done=%-3s have=%-5s need=%-3s %-20s %s %s\n", $t, $u, $key, $res->done ? 'yes' : 'no', var_export($res->have, true), var_export($res->need, true), $how, $flag, $res->detail ? "[{$res->detail}]" : '');
        }
    }
}

echo "-- $lines evaluations, $bad mismatches\n";
exit($bad ? 1 : 0);

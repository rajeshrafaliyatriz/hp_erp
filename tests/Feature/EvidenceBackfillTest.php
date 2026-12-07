<?php

namespace Tests\Feature;

use App\Services\Competency\EvidenceBackfill;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEvidenceWorld;
use Tests\Support\BuildsTaskEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-C, step S9 (7 Dec 2026): the back-fill of competency evidence for what happened before the common evidence path - regression test 9 of the audit ("the dry run writes nothing;
 * applying twice writes once; no certificate and no level is ever created by it") plus the task side (the 131 live `task.approved` events project to 0 rows until links exist).
 *
 * Which KIND of check: feature tests of the service against in-memory tables (the commands are BackfillEvidenceCommandsTest). The real databases are the lead's dry run.
 */
class EvidenceBackfillTest extends TestCase
{
    use BuildsEvidenceWorld;
    use BuildsTaskEvidenceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildTaskLinkTable();
        $this->buildLmsWorld(true);
        $this->buildLmsIdentity();
        $this->buildTaskWorld();
        $this->buildTaskIdentities();
        $this->evCompetency(5, 'Report writing', [1, 1]);
        $this->evCompetency(6, 'Planning', [1]);
    }

    private function backfill(): EvidenceBackfill
    {
        return app(EvidenceBackfill::class);
    }

    /** Course 10: a valid assessment (pass mark 60), mapped to competency 5 at level 3, passed by person 63 with 100 percent. Returns the attempt id. */
    private function passedCourse(int $course = 10, int $user = 63, float $percent = 100.0, ?int $level = 3, int $tenant = self::ET, ?int $passMark = 60): int
    {
        $this->lmsCourse($course, $tenant, 2, ['passing_score' => $passMark]);
        [$paper] = $this->lmsPaper($course, $tenant);
        $this->lmsMap($course, 5, $level, $tenant);

        return (int) $this->lmsAttempt($user, $course, $paper, $percent, $passMark, $tenant)->id;
    }

    private function counts(): array
    {
        return [
            'evidence' => DB::table('competency_evidence')->count(),
            'ratings' => DB::table('competency_kasba_rating')->count(),
            'history' => DB::table('competency_rating_history')->count(),
            'certificates' => DB::table('lms_certificates')->count(),
            'proposals' => DB::table('competency_assessment_rating_proposal')->count(),
            'events' => DB::table('g2g_event')->count(),
            'enrolments' => DB::table('lms_course_enroll')->count(),
        ];
    }

    public function test_the_lms_plan_writes_nothing_and_says_what_it_would_do_and_why_an_attempt_is_skipped(): void
    {
        $attempt = $this->passedCourse(10);
        // course 11: a paper with no pass mark is not a valid assessment today
        $this->lmsCourse(11, self::ET, 2, ['passing_score' => null]);
        [$paper11] = $this->lmsPaper(11);
        $this->lmsMap(11, 5, 3);
        $this->lmsAttempt(63, 11, $paper11, 90.0, null);
        // course 12: mapped to no competency
        $this->lmsCourse(12, self::ET, 2, ['passing_score' => 60]);
        [$paper12] = $this->lmsPaper(12);
        $this->lmsAttempt(63, 12, $paper12, 80.0, 60);
        $before = $this->counts();

        $plan = $this->backfill()->lmsPlan(self::ET);

        $this->assertSame($before, $this->counts(), 'a plan is a read');
        $this->assertSame(3, $plan['totals']['attempts']);
        $this->assertSame(1, $plan['totals']['attempt_rows_to_write']);
        $this->assertSame(2, $plan['totals']['attempts_skipped'] + 1, 'one is "nothing to record" and one is skipped');
        $byCourse = array_column($plan['attempts'], null, 'course_id');
        $this->assertSame('write', $byCourse[10]['state']);
        $this->assertSame($attempt, $byCourse[10]['attempt_id']);
        $this->assertSame('create', $byCourse[10]['competencies'][0]['action']);
        $this->assertSame(3, $byCourse[10]['competencies'][0]['today_level'] ?? null, 'the default mode is a proposal, so today_level shows what the rule would suggest');
        $this->assertSame('skipped', $byCourse[11]['state']);
        $this->assertSame('no_pass_mark', $byCourse[11]['reason']);
        $this->assertSame('nothing_to_record', $byCourse[12]['state']);
        $this->assertSame('no_competency_mapped', $byCourse[12]['reason']);
    }

    public function test_applying_writes_the_assessment_evidence_once_with_no_level_no_certificate_and_no_proposal(): void
    {
        $attempt = $this->passedCourse(10);
        $this->tkSettings(['evidence_mode' => 'automatic']);   // even the strongest mode: the back-fill writes no level
        $before = $this->counts();

        $first = $this->backfill()->lmsApply(self::ET, $this->backfill()->lmsPlan(self::ET));
        $second = $this->backfill()->lmsApply(self::ET, $this->backfill()->lmsPlan(self::ET));

        $this->assertSame(1, $first['created']);
        $this->assertSame(0, $second['created'], 'a second run writes nothing');
        $this->assertSame($before['evidence'] + 1, DB::table('competency_evidence')->count());
        $row = DB::table('competency_evidence')->first();
        $this->assertSame('lms_assessment', $row->source_type);
        $this->assertSame($attempt, (int) $row->source_id);
        $this->assertSame(63, (int) $row->user_id);
        $this->assertSame(5, (int) $row->competency_id);
        $this->assertSame(10, (int) $row->course_id);
        $this->assertSame('system', $row->verification);
        $this->assertNull($row->level_allowed, 'the back-fill allowed no level');
        $this->assertSame('backfill', $row->rule_key);
        $this->assertStringContainsString('wrote no level', (string) $row->applied_note);
        $this->assertSame(0, DB::table('competency_kasba_rating')->count());
        foreach (['ratings', 'history', 'certificates', 'proposals', 'events', 'enrolments'] as $key) {
            $this->assertSame($before[$key], $this->counts()[$key], $key . ' untouched');
        }
    }

    public function test_it_never_overwrites_a_row_the_live_path_wrote(): void
    {
        $attempt = $this->passedCourse(10);
        DB::table('competency_evidence')->insert([
            'sub_institute_id' => self::ET, 'user_id' => 63, 'competency_id' => 5, 'course_id' => 10, 'source_type' => 'lms_assessment', 'source_id' => $attempt,
            'outcome' => 'assessment_passed', 'direction' => 'positive', 'verification' => 'system', 'level_allowed' => 3, 'rule_key' => 'assessment_course_level', 'applied_note' => 'live path',
            'created_at' => '2026-12-07 10:00:00', 'updated_at' => '2026-12-07 10:00:00',
        ]);

        $plan = $this->backfill()->lmsPlan(self::ET);
        $this->assertSame(1, $plan['totals']['attempt_rows_there']);
        $this->assertSame(0, $plan['totals']['attempt_rows_to_write']);
        $this->backfill()->lmsApply(self::ET, $plan);

        $row = DB::table('competency_evidence')->first();
        $this->assertSame('live path', $row->applied_note);
        $this->assertSame(3, (int) $row->level_allowed);
        $this->assertSame(1, DB::table('competency_evidence')->count());
    }

    public function test_certificates_become_evidence_without_a_level_and_only_active_ones_of_this_organisation(): void
    {
        $this->passedCourse(10);
        $cert = fn (int $id, string $status, ?int $tenant, int $user = 63) => DB::table('lms_certificates')->insert([
            'id' => $id, 'user_id' => $user, 'course_id' => 10, 'certificate_number' => 'CERT-' . $id, 'status' => $status, 'sub_institute_id' => $tenant, 'issued_at' => '2026-12-07 10:00:00',
        ]);
        $cert(1, 'active', self::ET);
        $cert(2, 'revoked', self::ET, 64);
        $cert(3, 'active', null, 64);                  // names no organisation
        $cert(4, 'active', self::EO, 900);             // another organisation

        $plan = $this->backfill()->lmsPlan(self::ET);
        $this->assertSame(1, $plan['totals']['certificate_rows_to_write']);
        $this->assertSame(1, $plan['certificates_without_organisation']);

        $this->backfill()->lmsApply(self::ET, $plan);

        $row = DB::table('competency_evidence')->where('source_type', 'lms_certificate')->first();
        $this->assertSame(1, (int) $row->source_id);
        $this->assertNull($row->level_allowed);
        $this->assertSame(0, DB::table('competency_kasba_rating')->count(), 'a certificate alone never moves a level');
        $this->assertSame(1, DB::table('competency_evidence')->where('source_type', 'lms_certificate')->count());
    }

    public function test_the_proposals_that_say_level_five_are_reported_with_what_the_rule_says_and_left_untouched(): void
    {
        $attempt = $this->passedCourse(10, 63, 100.0, 3);
        DB::table('competency_assessment_rating_proposal')->insert([
            'sub_institute_id' => self::ET, 'attempt_id' => $attempt, 'test_id' => 1, 'user_id' => 63, 'source' => 'lms_quiz', 'competency_id' => 5, 'questions' => 3,
            'scored_percent' => 100, 'proposed_rating' => 5, 'current_rating' => 1, 'status' => 'pending', 'created_at' => '2026-12-07 10:00:00', 'updated_at' => '2026-12-07 10:00:00',
        ]);
        DB::table('competency_assessment_rating_proposal')->insert([
            'sub_institute_id' => self::ET, 'attempt_id' => $attempt, 'test_id' => 1, 'user_id' => 64, 'source' => 'lms_quiz', 'competency_id' => 5, 'questions' => 3,
            'scored_percent' => 80, 'proposed_rating' => 4, 'status' => 'pending', 'created_at' => '2026-12-07 10:00:00', 'updated_at' => '2026-12-07 10:00:00',
        ]);
        $image = DB::table('competency_assessment_rating_proposal')->orderBy('id')->get()->toJson();

        $plan = $this->backfill()->lmsPlan(self::ET);
        $this->backfill()->lmsApply(self::ET, $plan);

        $this->assertSame(1, $plan['totals']['pending_high']);
        $this->assertSame(5, $plan['pending_high'][0]['proposed']);
        $this->assertSame(3, $plan['pending_high'][0]['course_level']);
        $this->assertSame(3, $plan['pending_high'][0]['rule_says']);
        $this->assertSame($image, DB::table('competency_assessment_rating_proposal')->orderBy('id')->get()->toJson(), 'the proposals are byte for byte what they were');
    }

    public function test_another_organisations_attempts_are_not_planned_here_and_are_planned_there(): void
    {
        $this->passedCourse(10);
        $this->evCompetency(55, 'Elsewhere', [1], self::EO);
        $this->lmsCourse(20, self::EO, 2, ['passing_score' => 60]);
        [$paper] = $this->lmsPaper(20, self::EO);
        $this->lmsMap(20, 55, 3, self::EO);
        $this->lmsAttempt(900, 20, $paper, 90.0, 60, self::EO);

        $mine = $this->backfill()->lmsPlan(self::ET);
        $this->assertSame([10], array_column($mine['attempts'], 'course_id'));

        $this->backfill()->lmsApply(self::ET, $mine);
        $this->assertSame([self::ET], DB::table('competency_evidence')->pluck('sub_institute_id')->map(fn ($v) => (int) $v)->unique()->values()->all());

        $theirs = $this->backfill()->lmsPlan(self::EO);
        $this->assertSame([20], array_column($theirs['attempts'], 'course_id'));
        $this->assertSame([self::ET, self::EO], $this->backfill()->lmsTenants());
    }

    public function test_an_attempt_filed_under_this_organisation_by_a_person_of_another_one_is_never_turned_into_evidence(): void
    {
        $this->passedCourse(10);
        [$paper] = $this->lmsPaper(10);
        $this->lmsAttempt(900, 10, $paper, 95.0, 60, self::ET);   // person 900 belongs to the OTHER organisation

        $plan = $this->backfill()->lmsPlan(self::ET);

        $this->assertSame([63], array_column($plan['attempts'], 'user_id'), 'only the person who belongs here');
    }

    public function test_a_database_without_the_migration_is_told_so_and_nothing_is_written(): void
    {
        $this->passedCourse(10);
        \Illuminate\Support\Facades\Schema::drop('competency_evidence');
        $this->buildEvidenceTable(false);

        $plan = $this->backfill()->lmsPlan(self::ET);

        $this->assertFalse($plan['evidence_ready']);
        $this->assertSame(['created' => 0, 'existing' => 0, 'skipped' => 0], $this->backfill()->lmsApply(self::ET, $plan));
        $this->assertSame(0, DB::table('competency_evidence')->count());
    }

    /* ── tasks ─────────────────────────────────────────────────────────────── */

    public function test_the_131_events_shape_unlinked_approvals_project_to_nothing_and_the_plan_says_so(): void
    {
        // three approved tasks: 101 linked and approved by another person, 102 not linked, 103 linked and approved by the assignee; 104 approved and then reopened; and one task that no longer exists
        foreach ([101, 102, 103, 104] as $id) {
            $this->tkTask($id, 40, self::ET, 'COMPLETED');
        }
        $this->tkLink(101, 5, 3);
        $this->tkLink(103, 5, 3);
        $this->tkApprovalEvent(101, 40, 29);
        $this->tkApprovalEvent(102, 40, 29);
        $this->tkApprovalEvent(103, 40, 40);
        $this->tkApprovalEvent(104, 40, 29, 'task.approved', '2026-12-04 10:00:00');
        $this->tkApprovalEvent(104, 40, 29, 'task.reopened', '2026-12-05 10:00:00');
        $this->tkApprovalEvent(999, 40, 29);
        $before = $this->counts();

        $plan = $this->backfill()->taskPlan(self::ET);

        $this->assertSame($before, $this->counts(), 'a plan is a read');
        $this->assertSame(['events' => 5, 'tasks' => 5], $plan['events']['task.approved']);
        $this->assertSame(['events' => 1, 'tasks' => 1], $plan['events']['task.reopened']);
        $this->assertSame(['approved' => 4, 'sent_back' => 0, 'reopened' => 1], $plan['latest']);
        $this->assertSame(4, $plan['approved']['tasks']);
        $this->assertSame(1, $plan['approved']['task_missing']);
        $this->assertSame(3, $plan['approved']['task_found']);
        $this->assertSame(2, $plan['approved']['linked']);
        $this->assertSame(1, $plan['approved']['unlinked']);
        $this->assertSame(1, $plan['approved']['by_the_assignee']);
        $this->assertSame(2, $plan['approved']['by_another_person']);
        $this->assertSame(2, $plan['linked_tasks']['tasks']);
        $this->assertSame(2, $plan['linked_tasks']['rows_to_create']);
        $this->assertSame(1, $plan['linked_tasks']['verified']);
        $this->assertSame(1, $plan['linked_tasks']['recorded'], 'the assignee approved their own task: recorded, not verified');
    }

    public function test_applying_the_task_back_fill_records_and_verifies_linked_tasks_only_and_never_writes_a_level(): void
    {
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 1]);   // even with the rule ON the back-fill writes no level
        foreach ([101, 102] as $id) {
            $this->tkTask($id, 40, self::ET, 'COMPLETED');
        }
        $this->tkLink(101, 5, 3);
        $this->tkApprovalEvent(101, 40, 29);
        $this->tkApprovalEvent(102, 40, 29);   // not linked
        $ratings = $this->counts();

        $this->backfill()->taskApply(self::ET);
        $this->backfill()->taskApply(self::ET);

        $rows = $this->tkEvidence(40);
        $this->assertCount(1, $rows, 'one row for the one linked task, once');
        $this->assertSame(101, (int) $rows[0]->source_id);
        $this->assertSame('verified', $rows[0]->verification);
        $this->assertSame(29, (int) $rows[0]->verified_by);
        $this->assertSame(0, DB::table('competency_kasba_rating')->count(), 'never a level');
        foreach (['ratings', 'history', 'certificates', 'proposals', 'events'] as $key) {
            $this->assertSame($ratings[$key], $this->counts()[$key], $key . ' untouched');
        }
    }

    public function test_the_duty_reach_is_counted_both_ways_and_the_copy_only_happens_when_asked(): void
    {
        DB::table('s_user_jobrole_task')->insert(['id' => 900, 'jobrole' => 'Analyst', 'task' => 'Write the report', 'sub_institute_id' => self::ET, 'catalogue_task_id' => null]);
        DB::table('jobrole_task_competency_map')->insert(['sub_institute_id' => self::ET, 'user_jobrole_task_id' => 900, 'jobrole_task_id' => null, 'competency_id' => 5]);
        // a task whose id is ALSO a catalogue key in the map (the two id spaces)
        DB::table('jobrole_task_competency_map')->insert(['sub_institute_id' => self::ET, 'user_jobrole_task_id' => null, 'jobrole_task_id' => 901, 'competency_id' => 6]);
        $this->tkTask(101, 40, self::ET, 'COMPLETED', ['jobrole_task_id' => 900]);
        $this->tkTask(102, 40, self::ET, 'COMPLETED', ['jobrole_task_id' => 901]);
        $this->tkTask(103, 40, self::ET, 'PENDING', ['jobrole_task_id' => 900]);   // not completed

        $plan = $this->backfill()->taskPlan(self::ET);

        $this->assertSame(2, $plan['duty']['completed_with_duty']);
        $this->assertSame(1, $plan['duty']['reach_by_duty'], 'task 101 reaches competency 5 through its own duty; 102 has no duty row of its own');
        $this->assertSame(1, $plan['duty']['reach_if_id_were_a_catalogue_id'], 'read the other way, 102 would be reached through a catalogue key');

        $this->backfill()->taskApply(self::ET, false);
        $this->assertSame(0, DB::table('task_competency_link')->count(), 'no copy without --link-from-duty');

        $done = $this->backfill()->taskApply(self::ET, true);
        $this->assertSame(['tasks' => 1, 'linked_from_duty' => 1, 'links_added' => 1], $done);
        $this->assertSame([101], DB::table('task_competency_link')->pluck('task_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('duty', DB::table('task_competency_link')->value('origin'));
    }

    public function test_another_organisations_events_and_links_are_not_in_this_plan(): void
    {
        $this->tkTask(201, 902, self::EO, 'COMPLETED');
        $this->tkLink(201, 5, 3, self::EO);
        $this->tkApprovalEvent(201, 902, 901, 'task.approved', '2026-12-05 10:00:00', self::EO);

        $mine = $this->backfill()->taskPlan(self::ET);

        $this->assertSame(0, $mine['events']['task.approved']['events']);
        $this->assertSame(0, $mine['linked_tasks']['tasks']);
        $this->assertSame([self::EO], $this->backfill()->taskTenants());
    }
}

<?php

namespace Tests\Feature;

use App\Services\Lms\CourseAssessmentGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-A step S3 (7 Dec 2026), the gate: "does this course have a VALID assessment?" and "is this learner awaiting one?".
 *
 * A valid assessment (audit 2.5, lead decision 4) is a paper that is not deleted, belongs to the SAME organisation as the course (67 papers on dev and live do not), is visible, holds a
 * live question and has an explicit pass mark. Regression tests 1 (no assessment: awaiting, nothing issued) and 8 (another organisation's paper is not an assessment) start here.
 */
class CourseAssessmentGateTest extends TestCase
{
    use BuildsEvidenceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildLmsWorld(true);
    }

    private function gate(): CourseAssessmentGate
    {
        return new CourseAssessmentGate();
    }

    public function test_a_visible_paper_with_a_question_and_a_pass_mark_of_the_same_organisation_is_valid(): void
    {
        $course = $this->lmsCourse(10, self::ET, 2, ['passing_score' => 60]);
        [$paper] = $this->lmsPaper($course);

        $result = $this->gate()->assess(self::ET, $course);

        $this->assertTrue($result['valid']);
        $this->assertNull($result['reason']);
        $this->assertSame($paper, $result['paper_id']);
        $this->assertSame(60, $result['pass_mark']);
        $this->assertSame(3, $result['questions']);
    }

    public function test_every_way_a_course_can_lack_one_has_its_own_reason(): void
    {
        // no paper at all (course with lessons and nothing else: 46 on dev, 49 on live)
        $bare = $this->lmsCourse(11);
        $this->assertSame(CourseAssessmentGate::NO_PAPER, $this->gate()->assess(self::ET, $bare)['reason']);

        // a paper with no live question
        $empty = $this->lmsCourse(12, self::ET, 2, ['passing_score' => 60]);
        $this->lmsPaper($empty, self::ET, 0);
        $this->assertSame(CourseAssessmentGate::NO_QUESTIONS, $this->gate()->assess(self::ET, $empty)['reason']);

        // a paper whose only question was deleted
        $gone = $this->lmsCourse(13, self::ET, 2, ['passing_score' => 60]);
        [, $ids] = $this->lmsPaper($gone, self::ET, 1);
        DB::table('lms_question_master')->whereIn('id', $ids)->update(['deleted_at' => now()]);
        $this->assertSame(CourseAssessmentGate::NO_QUESTIONS, $this->gate()->assess(self::ET, $gone)['reason']);

        // hidden
        $hidden = $this->lmsCourse(14, self::ET, 2, ['passing_score' => 60]);
        $this->lmsPaper($hidden, self::ET, 3, ['show_hide' => 0]);
        $this->assertSame(CourseAssessmentGate::HIDDEN, $this->gate()->assess(self::ET, $hidden)['reason']);

        // no pass mark: no settings row, a NULL mark and a mark of 0 (lead decision 4)
        foreach ([[15, null], [16, ['passing_score' => null]], [17, ['passing_score' => 0]]] as [$id, $settings]) {
            $c = $this->lmsCourse($id, self::ET, 2, $settings);
            $this->lmsPaper($c);
            $result = $this->gate()->assess(self::ET, $c);
            $this->assertFalse($result['valid'], 'course ' . $id);
            $this->assertSame(CourseAssessmentGate::NO_PASS_MARK, $result['reason'], 'course ' . $id);
        }

        // a deleted paper is no paper
        $deleted = $this->lmsCourse(18, self::ET, 2, ['passing_score' => 60]);
        $this->lmsPaper($deleted, self::ET, 3, ['deleted_at' => now()]);
        $this->assertSame(CourseAssessmentGate::NO_PAPER, $this->gate()->assess(self::ET, $deleted)['reason']);
    }

    public function test_another_organisations_paper_on_this_course_is_not_an_assessment_and_another_organisations_course_is_not_found(): void
    {
        $course = $this->lmsCourse(20, self::ET, 2, ['passing_score' => 60]);
        $this->lmsPaper($course, self::EO);   // the paper says organisation EO, the course is ET's: 67 of these exist on dev and live

        $result = $this->gate()->assess(self::ET, $course);
        $this->assertFalse($result['valid']);
        $this->assertSame(CourseAssessmentGate::OTHER_ORGANISATION, $result['reason']);

        // asked as the OTHER organisation, the course is not theirs at all
        $this->assertSame(CourseAssessmentGate::NO_COURSE, $this->gate()->assess(self::EO, $course)['reason']);
    }

    public function test_a_paper_that_lists_only_another_organisations_questions_has_no_questions_of_its_own(): void
    {
        // lead's follow-up (7 Dec): the question count carries the organisation too. No such paper exists on dev or live today (measured, 0 of 0), so this closes the door rather than changes a number.
        $course = $this->lmsCourse(21, self::ET, 2, ['passing_score' => 60]);
        [, $ids] = $this->lmsPaper($course, self::ET, 2);
        DB::table('lms_question_master')->whereIn('id', $ids)->update(['sub_institute_id' => self::EO]);

        $result = $this->gate()->assess(self::ET, $course);

        $this->assertFalse($result['valid']);
        $this->assertSame(CourseAssessmentGate::NO_QUESTIONS, $result['reason']);
    }

    public function test_the_newest_paper_is_the_one_judged_as_the_learner_is_served(): void
    {
        $course = $this->lmsCourse(21, self::ET, 2, ['passing_score' => 60]);
        $this->lmsPaper($course);                              // older, valid
        $this->lmsPaper($course, self::ET, 3, ['show_hide' => 0]);   // newer, hidden

        $this->assertSame(CourseAssessmentGate::HIDDEN, $this->gate()->assess(self::ET, $course)['reason']);
    }

    public function test_a_learner_who_finished_a_course_with_no_valid_assessment_is_marked_awaiting_once_and_progress_is_kept(): void
    {
        $course = $this->lmsCourse(30);
        $enrol = $this->lmsLearner(63, $course);

        $first = $this->gate()->syncLearner(self::ET, 63, $course);
        $second = $this->gate()->syncLearner(self::ET, 63, $course);

        $this->assertSame('awaiting', $first['state']);
        $this->assertSame(CourseAssessmentGate::NO_PAPER, $first['reason']);
        $this->assertSame('2026-12-03 10:00:00', $first['since'], 'the day they finished, not the day somebody looked');
        $this->assertSame($first['since'], $second['since'], 'marked once');
        $this->assertSame('2026-12-03 10:00:00', DB::table('lms_course_enroll')->where('id', $enrol)->value('awaiting_assessment_since'));
        $this->assertSame('in-progress', DB::table('lms_course_enroll')->where('id', $enrol)->value('status'), 'the status is untouched');
        $this->assertSame(2, DB::table('lms_content_progress')->where('user_id', 63)->where('status', 'completed')->count(), 'progress is kept');
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertStringContainsString('3 Dec', $this->gate()->awaitingSentence($first['since']));
    }

    public function test_a_learner_who_has_not_finished_or_who_already_holds_a_certificate_is_never_marked(): void
    {
        $course = $this->lmsCourse(31);
        $this->lmsLearner(63, $course, self::ET, 1);   // one of two lessons
        $this->assertSame('in_progress', $this->gate()->syncLearner(self::ET, 63, $course)['state']);

        $old = $this->lmsCourse(89);
        $this->lmsLearner(64, $old);
        DB::table('lms_certificates')->insert(['user_id' => 64, 'course_id' => $old, 'certificate_number' => 'CERT-OLD', 'status' => 'active', 'sub_institute_id' => self::ET]);
        $this->assertSame('certified', $this->gate()->syncLearner(self::ET, 64, $old)['state'], 'issued under the old rule: valid and untouched');

        $this->assertSame(0, DB::table('lms_course_enroll')->whereNotNull('awaiting_assessment_since')->count());
    }

    public function test_when_the_assessment_is_valid_the_learner_is_ready_and_the_marker_is_kept_for_the_notice_then_cleared_on_a_pass(): void
    {
        $course = $this->lmsCourse(32, self::ET, 2, ['passing_score' => 60]);
        $this->lmsLearner(63, $course);
        $this->assertSame('awaiting', $this->gate()->syncLearner(self::ET, 63, $course)['state'], 'no paper yet');

        $this->lmsPaper($course);
        $ready = $this->gate()->syncLearner(self::ET, 63, $course);
        $this->assertSame('ready', $ready['state']);
        $this->assertNotNull($ready['since'], 'kept: the next track needs the list of people to tell');

        $this->gate()->clearAwaiting(self::ET, 63, $course);
        $this->assertNull(DB::table('lms_course_enroll')->where('user_id', 63)->value('awaiting_assessment_since'));
    }

    public function test_it_does_not_mark_anybody_on_a_database_that_has_not_been_migrated(): void
    {
        Schema::drop('lms_course_enroll');
        Schema::drop('lms_certificates');
        $this->buildLmsOldEnrolAndCertificateTables();
        $course = $this->lmsCourse(33);
        $this->lmsLearner(63, $course);

        $result = $this->gate()->syncLearner(self::ET, 63, $course);

        $this->assertSame('awaiting', $result['state']);
        $this->assertSame(1, DB::table('lms_course_enroll')->count(), 'one enrolment, unchanged');
        $this->assertFalse(Schema::hasColumn('lms_course_enroll', 'awaiting_assessment_since'));
    }

    private function buildLmsOldEnrolAndCertificateTables(): void
    {
        Schema::create('lms_course_enroll', function ($t) {
            $t->bigIncrements('id');
            $t->integer('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->default(0);
            $t->unsignedBigInteger('course_id')->default(0);
            $t->string('status')->default('enrolled');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_certificates', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('enrollment_id')->nullable();
            $t->string('certificate_number', 100)->unique();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }
}

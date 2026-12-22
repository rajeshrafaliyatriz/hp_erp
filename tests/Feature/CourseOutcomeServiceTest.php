<?php

namespace Tests\Feature;

use App\Services\Competency\EvidenceSettings;
use App\Services\Events\CertificateIssuer;
use App\Services\Events\EventRecorder;
use App\Services\Lms\CourseOutcomeService;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-A step S3 (7 Dec 2026): what a SUBMITTED, PASSED quiz attempt does, and the one door to a certificate.
 *
 * The audit's regression tests 1, 3, 4, 5, 6, 7, 8 and 12 (EVIDENCE-ARCHITECTURE.md section 5), with the live pending proposals (90 and 100 percent on level-3 courses, both proposing 5
 * under the old score band) as the fixtures of test 4. The learner is 63, a throwaway identity of the in-memory world; the organisation is the sentinel 7701.
 */
class CourseOutcomeServiceTest extends TestCase
{
    use BuildsEvidenceWorld;

    private const LEARNER = 63;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildLmsWorld(true);
    }

    private function outcomes(): CourseOutcomeService
    {
        return app(CourseOutcomeService::class);
    }

    private function automatic(array $more = []): void
    {
        $this->app->instance(EvidenceSettings::class, EvidenceSettings::fixed(array_merge(['evidence_mode' => 'automatic'], $more)));
    }

    /** A course with a valid assessment mapped to the given competencies [id => level|null]; the learner has finished the lessons. Returns [course, paper]. */
    private function readyCourse(int $course, array $map, array $settings = ['passing_score' => 60], int $lessons = 2): array
    {
        $this->lmsCourse($course, self::ET, $lessons, $settings);
        [$paper] = $this->lmsPaper($course);
        foreach ($map as $competency => $level) {
            $this->lmsMap($course, $competency, $level);
        }
        $this->lmsLearner(self::LEARNER, $course);

        return [$course, $paper];
    }

    private function events(string $type): int
    {
        return DB::table('g2g_event')->where('type', $type)->count();
    }

    public function test_a_pass_issues_one_certificate_one_evidence_row_per_competency_and_the_level_of_the_course_not_of_the_score(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1, 1]);
        [$course, $paper] = $this->readyCourse(100, [5 => 3]);
        $attempt = $this->lmsAttempt(self::LEARNER, $course, $paper, 100.0);

        $out = $this->outcomes()->onAttemptSubmitted($attempt, self::ET, self::LEARNER);

        // exactly one certificate, from the one door, with its origin key
        $this->assertSame('issued', $out['certificate_status']);
        $this->assertSame(1, DB::table('lms_certificates')->count());
        $cert = DB::table('lms_certificates')->first();
        $this->assertStringStartsWith('CERT-', $cert->certificate_number);
        $this->assertSame('active', $cert->status);
        $this->assertSame(self::ET, (int) $cert->sub_institute_id);
        $this->assertSame('enrol:' . DB::table('lms_course_enroll')->value('id'), $cert->origin_key);

        // evidence: the attempt and the certificate, one row each for the one mapped competency
        $assessment = DB::table('competency_evidence')->where('source_type', 'lms_assessment')->get();
        $this->assertCount(1, $assessment);
        $this->assertSame($attempt->id, (int) $assessment[0]->source_id);
        $this->assertSame(5, (int) $assessment[0]->competency_id);
        $this->assertSame(self::LEARNER, (int) $assessment[0]->user_id);
        $this->assertSame($course, (int) $assessment[0]->course_id);
        $this->assertSame(3, (int) $assessment[0]->level_allowed, '100 percent on a level-3 course allows 3, never 5');
        $this->assertSame('assessment_course_level', $assessment[0]->rule_key);
        $this->assertSame(1, DB::table('competency_evidence')->where('source_type', 'lms_certificate')->where('source_id', $cert->id)->count());
        $this->assertNull(DB::table('competency_evidence')->where('source_type', 'lms_certificate')->value('level_allowed'), 'a certificate alone never moves a level');

        // the level: 3 on every item, written by the one writer, source lms_quiz, traceable to the attempt
        foreach ($items as $item) {
            $rating = $this->evRatingOf(self::LEARNER, $item);
            $this->assertSame(3, (int) $rating->rating);
            $this->assertSame('lms_quiz', $rating->source);
            $this->assertSame($attempt->id, (int) $rating->source_ref_id);
        }

        // the enrolment is complete, the assignment says so, and nobody is awaiting
        $this->assertSame('completed', DB::table('lms_course_enroll')->value('status'));
        $this->assertNotNull(DB::table('lms_course_enroll')->value('end_date'));
        $this->assertSame('Completed', DB::table('lms_assignments')->value('status'));
        $this->assertNull(DB::table('lms_course_enroll')->value('awaiting_assessment_since'));

        // and it was announced once each
        $this->assertSame(1, $this->events('course.completed'));
        $this->assertSame(1, $this->events('assessment.completed'));
        $this->assertSame(1, $this->events('certification.issued'));
    }

    public function test_submitting_again_replaying_or_a_late_course_completed_event_changes_nothing(): void
    {
        $this->automatic();
        $this->evCompetency(5, 'Secure coding', [1]);
        [$course, $paper] = $this->readyCourse(100, [5 => 3]);
        $attempt = $this->lmsAttempt(self::LEARNER, $course, $paper, 90.0);
        $this->outcomes()->onAttemptSubmitted($attempt, self::ET, self::LEARNER);

        $count = fn () => [
            DB::table('lms_certificates')->count(), DB::table('competency_evidence')->count(), DB::table('competency_rating_history')->count(),
            DB::table('competency_assessment_rating_proposal')->count(), DB::table('g2g_event')->count(),
        ];
        $before = $count();
        $number = DB::table('lms_certificates')->value('certificate_number');

        $again = $this->outcomes()->onAttemptSubmitted($attempt, self::ET, self::LEARNER);
        $this->assertSame('existing', $again['certificate_status']);
        $this->assertSame($before, $count(), 'a second submit result writes nothing new');

        // the claim door asked later
        $claim = $this->outcomes()->certify(self::ET, self::LEARNER, $course, self::LEARNER, 'claim');
        $this->assertSame('existing', $claim['status']);
        $this->assertSame($number, $claim['certificate']->certificate_number);

        // the event door, delivered late: the reactor finds the same certificate and mints nothing
        $enrolment = (int) DB::table('lms_course_enroll')->value('id');
        $eventId = (int) DB::table('g2g_event')->where('type', 'course.completed')->value('id');
        (new CertificateIssuer(new EventRecorder()))->dispatch(DB::table('g2g_event')->find($eventId));

        $this->assertSame($before[0], DB::table('lms_certificates')->count(), 'no second certificate (and no G2G- number)');
        $this->assertSame(0, DB::table('lms_certificates')->where('certificate_number', 'like', 'G2G-%')->count());
        $this->assertSame($enrolment, (int) DB::table('lms_certificates')->value('enrollment_id'));
        $this->assertSame($before[1], DB::table('competency_evidence')->count());
        $this->assertSame($before[2], DB::table('competency_rating_history')->count());
    }

    public function test_the_default_mode_applies_a_per_item_verified_quiz_result_automatically(): void
    {
        // the two live fixtures: 90 and 100 percent on a level-3 course used to propose 5
        foreach ([90.0, 100.0] as $i => $percent) {
            $competency = 20 + $i;
            $items = $this->evCompetency($competency, 'Competency ' . $competency, [1]);
            [$course, $paper] = $this->readyCourse(200 + $i, [$competency => 3]);
            $attempt = $this->lmsAttempt(self::LEARNER, $course, $paper, $percent);

            $out = $this->outcomes()->onAttemptSubmitted($attempt, self::ET, self::LEARNER);

            $this->assertSame(1, $out['proposed']);
            $proposal = DB::table('competency_assessment_rating_proposal')->where('competency_id', $competency)->first();
            $this->assertSame(3, (int) $proposal->proposed_rating, $percent . ' percent proposes the course level 3, not 5');
            $this->assertSame('auto_applied', $proposal->status);
            $this->assertSame(3, (int) $this->evRatingOf(self::LEARNER, $items[0])->rating, 'automatic evidence moves the measured item');
            $this->assertSame(3, (int) DB::table('competency_evidence')->where('source_type', 'lms_assessment')->where('competency_id', $competency)->value('level_allowed'));
        }
    }

    public function test_the_quiz_outcome_reports_only_still_pending_rating_exceptions(): void
    {
        $this->automatic();
        $items = $this->evCompetency(30, 'Four-item competency', [1, 1, 1, 1]);
        [$course, $paper] = $this->readyCourse(300, [30 => 3]);
        $attempt = $this->lmsAttempt(self::LEARNER, $course, $paper, 100.0);

        $out = $this->outcomes()->onAttemptSubmitted($attempt, self::ET, self::LEARNER);

        $this->assertSame(4, $out['proposed']);
        $this->assertSame(1, $out['applied']);
        $this->assertSame(0, $out['pending'], 'auto-applied proposal rows must not be reported as waiting for review');
        $this->assertSame(0, DB::table('competency_assessment_rating_proposal')->where('status', 'pending')->count());
        $this->assertSame(4, DB::table('competency_assessment_rating_proposal')->where('status', 'auto_applied')->count());
    }

    public function test_a_pending_proposal_made_earlier_that_says_five_stays_pending_and_untouched_while_the_rule_writes_three(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        [$course, $paper] = $this->readyCourse(100, [5 => 3]);
        $attempt = $this->lmsAttempt(self::LEARNER, $course, $paper, 100.0);
        // the live fixture: a pass at 100 percent on a level-3 course, proposed as 5 by the old score band
        $proposal = (int) DB::table('competency_assessment_rating_proposal')->insertGetId([
            'sub_institute_id' => self::ET, 'attempt_id' => $attempt->id, 'test_id' => $paper, 'user_id' => self::LEARNER, 'source' => 'lms_quiz', 'kasba_type' => 'competency',
            'competency_id' => 5, 'questions' => 3, 'scored_percent' => 100, 'proposed_rating' => 5, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->outcomes()->onAttemptSubmitted($attempt, self::ET, self::LEARNER);

        $this->assertSame(3, (int) $this->evRatingOf(self::LEARNER, $items[0])->rating, 'the rule writes the course level');
        $row = DB::table('competency_assessment_rating_proposal')->find($proposal);
        $this->assertSame('pending', $row->status, 'the old proposal is a person\'s to decide');
        $this->assertSame(5, (int) $row->proposed_rating);
        $this->assertNull($row->decided_by);
        $this->assertSame(2, DB::table('competency_assessment_rating_proposal')->count(), 'the old competency-level row remains auditable while the new item row is created');
        $this->assertSame('auto_applied', DB::table('competency_assessment_rating_proposal')->whereNotNull('kasba_item_id')->value('status'));
    }

    public function test_a_course_level_two_after_a_level_four_rating_changes_nothing_and_says_why(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        $this->evRate(self::LEARNER, $items[0], 4, 'lms_quiz');
        [$course, $paper] = $this->readyCourse(100, [5 => 2]);

        $this->outcomes()->onAttemptSubmitted($this->lmsAttempt(self::LEARNER, $course, $paper, 95.0), self::ET, self::LEARNER);

        $this->assertSame(4, (int) $this->evRatingOf(self::LEARNER, $items[0])->rating, 'an assessment never lowers a level');
        $row = DB::table('competency_evidence')->where('source_type', 'lms_assessment')->first();
        $this->assertStringContainsString('existing higher rating', (string) $row->applied_note);
        $this->assertSame('pending', DB::table('competency_assessment_rating_proposal')->value('status'), 'the proposal stays for a person');
    }

    public function test_a_manual_rating_is_not_replaced_and_the_proposal_stays_pending(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        $this->evRate(self::LEARNER, $items[0], 2, 'manual');
        [$course, $paper] = $this->readyCourse(100, [5 => 3]);

        $this->outcomes()->onAttemptSubmitted($this->lmsAttempt(self::LEARNER, $course, $paper, 80.0), self::ET, self::LEARNER);

        $rating = $this->evRatingOf(self::LEARNER, $items[0]);
        $this->assertSame(2, (int) $rating->rating);
        $this->assertSame('manual', $rating->source);
        $this->assertSame('pending', DB::table('competency_assessment_rating_proposal')->value('status'));
        $this->assertStringContainsString('a person set was kept', (string) DB::table('competency_evidence')->where('source_type', 'lms_assessment')->value('applied_note'));
        $this->assertSame(1, DB::table('lms_certificates')->count(), 'the certificate does not depend on the level');
    }

    public function test_a_fail_records_nothing_then_a_pass_inside_the_attempts_issues_everything_and_marking_pending_issues_nothing(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        [$course, $paper] = $this->readyCourse(100, [5 => 3]);

        $fail = $this->lmsAttempt(self::LEARNER, $course, $paper, 40.0);
        $this->assertSame(0, $this->outcomes()->onAttemptSubmitted($fail, self::ET, self::LEARNER)['evidence']);
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertNull($this->evRatingOf(self::LEARNER, $items[0]));

        $unmarked = $this->lmsAttempt(self::LEARNER, $course, $paper, 85.0, 60, self::ET, ['attempt_no' => 2, 'awaiting_review' => 2]);
        $out = $this->outcomes()->onAttemptSubmitted($unmarked, self::ET, self::LEARNER);
        $this->assertSame('awaiting_review', $out['reason']);
        $this->assertSame(0, DB::table('lms_certificates')->count(), 'a score that is not final certifies nothing');

        $pass = $this->lmsAttempt(self::LEARNER, $course, $paper, 85.0, 60, self::ET, ['attempt_no' => 3]);
        $this->outcomes()->onAttemptSubmitted($pass, self::ET, self::LEARNER);
        $this->assertSame(1, DB::table('lms_certificates')->count());
        $this->assertSame($pass->id, (int) DB::table('competency_evidence')->where('source_type', 'lms_assessment')->value('source_id'), 'only the pass is evidence; the fail stays history in the attempt row');
        $this->assertSame(3, (int) $this->evRatingOf(self::LEARNER, $items[0])->rating);
    }

    public function test_three_competencies_each_at_their_own_level_and_one_held_back_does_not_block_the_others(): void
    {
        $this->automatic();
        $a = $this->evCompetency(5, 'A', [1])[0];
        $b = $this->evCompetency(6, 'B', [1])[0];
        $c = $this->evCompetency(7, 'C', [1])[0];
        $this->evRate(self::LEARNER, $b, 1, 'manual');
        [$course, $paper] = $this->readyCourse(100, [5 => 2, 6 => 3, 7 => 4]);

        $this->outcomes()->onAttemptSubmitted($this->lmsAttempt(self::LEARNER, $course, $paper, 92.0), self::ET, self::LEARNER);

        $this->assertSame(2, (int) $this->evRatingOf(self::LEARNER, $a)->rating);
        $this->assertSame(1, (int) $this->evRatingOf(self::LEARNER, $b)->rating, 'B was held back by a person\'s own rating');
        $this->assertSame(4, (int) $this->evRatingOf(self::LEARNER, $c)->rating);
        $levels = DB::table('competency_evidence')->where('source_type', 'lms_assessment')->orderBy('competency_id')->pluck('level_allowed', 'competency_id')->all();
        $this->assertSame([5 => 2, 6 => 3, 7 => 4], array_map('intval', $levels));
        $this->assertSame(6, DB::table('competency_evidence')->count(), 'three competencies, one attempt row and one certificate row each');
    }

    public function test_a_course_mapped_with_no_level_writes_no_level_but_still_records_the_evidence(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        [$course, $paper] = $this->readyCourse(100, [5 => null]);

        $this->outcomes()->onAttemptSubmitted($this->lmsAttempt(self::LEARNER, $course, $paper, 95.0), self::ET, self::LEARNER);

        $this->assertNull($this->evRatingOf(self::LEARNER, $items[0]));
        $row = DB::table('competency_evidence')->where('source_type', 'lms_assessment')->first();
        $this->assertNull($row->level_allowed);
        $this->assertSame('assessment_no_course_level', $row->rule_key);
        $this->assertSame(4, (int) DB::table('competency_assessment_rating_proposal')->value('proposed_rating'), 'HR is offered the score band, capped at 4');
    }

    public function test_an_archived_competency_gets_the_evidence_but_never_a_level(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Old competency', [1], self::ET, 'Cancelled');
        [$course, $paper] = $this->readyCourse(100, [5 => 3]);

        $this->outcomes()->onAttemptSubmitted($this->lmsAttempt(self::LEARNER, $course, $paper, 95.0), self::ET, self::LEARNER);

        $this->assertNull($this->evRatingOf(self::LEARNER, $items[0]));
        $this->assertSame('competency_not_usable', DB::table('competency_evidence')->where('source_type', 'lms_assessment')->value('rule_key'));
    }

    public function test_another_organisations_paper_is_not_an_assessment_so_nothing_is_issued_recorded_or_rated(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        $this->lmsCourse(100, self::ET, 2, ['passing_score' => 60]);
        [$paper] = $this->lmsPaper(100, self::EO);   // the paper says organisation EO; the course is ET's
        $this->lmsMap(100, 5, 3);
        $this->lmsLearner(self::LEARNER, 100);

        $out = $this->outcomes()->onAttemptSubmitted($this->lmsAttempt(self::LEARNER, 100, $paper, 100.0, 60, self::ET), self::ET, self::LEARNER);

        $this->assertTrue($out['awaiting_assessment']);
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertNull($this->evRatingOf(self::LEARNER, $items[0]));

        // and asked as the other organisation, nothing of this one's is touched
        $stranger = $this->outcomes()->onAttemptSubmitted($this->lmsAttempt(self::LEARNER, 100, $paper, 100.0, 60, self::EO, ['attempt_no' => 2]), self::EO, self::LEARNER);
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertFalse((bool) ($stranger['certificate_available'] ?? false));
    }

    public function test_sessions_still_outstanding_hold_the_certificate_not_the_evidence_and_the_claim_issues_it_later(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        [$course, $paper] = $this->readyCourse(100, [5 => 3]);
        $session = (int) DB::table('lms_virtual_classroom')->insertGetId(['course_id' => $course, 'room_name' => 'Workshop', 'sub_institute_id' => self::ET]);
        $registration = (int) DB::table('lms_session_registrations')->insertGetId(['session_id' => $session, 'user_id' => self::LEARNER, 'status' => 'registered', 'sub_institute_id' => self::ET]);

        $out = $this->outcomes()->onAttemptSubmitted($this->lmsAttempt(self::LEARNER, $course, $paper, 90.0), self::ET, self::LEARNER);

        $this->assertNull($out['certificate_status']);
        $this->assertSame('sessions_outstanding', $out['reason']);
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertSame(3, (int) $this->evRatingOf(self::LEARNER, $items[0])->rating, 'the pass is evidence and the level moved, as it did before');
        $blocked = $this->outcomes()->certify(self::ET, self::LEARNER, $course, self::LEARNER, 'claim');
        $this->assertSame('blocked', $blocked['status']);
        $this->assertSame('content_outstanding', $blocked['code']);

        DB::table('lms_session_registrations')->where('id', $registration)->update(['status' => 'attended']);
        $claim = $this->outcomes()->certify(self::ET, self::LEARNER, $course, self::LEARNER, 'claim');

        $this->assertSame('issued', $claim['status']);
        $this->assertSame(1, DB::table('lms_certificates')->count());
        $this->assertSame(1, DB::table('competency_evidence')->where('source_type', 'lms_certificate')->count());
        $this->assertSame('completed', DB::table('lms_course_enroll')->value('status'));
    }

    public function test_a_course_that_does_not_issue_certificates_completes_with_evidence_and_no_certificate(): void
    {
        $this->automatic();
        $this->evCompetency(5, 'Secure coding', [1]);
        [$course, $paper] = $this->readyCourse(100, [5 => 3], ['passing_score' => 60, 'issue_certificate' => 0]);

        $out = $this->outcomes()->onAttemptSubmitted($this->lmsAttempt(self::LEARNER, $course, $paper, 90.0), self::ET, self::LEARNER);

        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertTrue($out['completed']);
        $this->assertSame('completed', DB::table('lms_course_enroll')->value('status'));
        $this->assertSame(1, DB::table('competency_evidence')->where('source_type', 'lms_assessment')->count());
        $this->assertSame(0, DB::table('competency_evidence')->where('source_type', 'lms_certificate')->count());
        $claim = $this->outcomes()->certify(self::ET, self::LEARNER, $course, self::LEARNER, 'claim');
        $this->assertSame('blocked', $claim['status']);
        $this->assertSame('certificates_off', $claim['code']);
    }

    public function test_scenario_b_finishing_a_course_with_no_valid_assessment_issues_nothing_records_nothing_and_marks_the_learner_awaiting(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        $this->lmsCourse(100);
        $this->lmsMap(100, 5, 3);
        $this->lmsLearner(self::LEARNER, 100);

        $first = $this->outcomes()->certify(self::ET, self::LEARNER, 100, self::LEARNER, 'claim');
        $second = $this->outcomes()->certify(self::ET, self::LEARNER, 100, self::LEARNER, 'claim');

        $this->assertSame('blocked', $first['status']);
        $this->assertSame('assessment_missing', $first['code']);
        $this->assertSame($first['code'], $second['code']);
        $this->assertStringContainsString('not ready yet', $first['reason']);
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertNull($this->evRatingOf(self::LEARNER, $items[0]));
        // S1 (9 Dec 2026, owner decision D3) changed ONE thing here: finishing the lessons of a course with no assessment now completes the enrolment, and announces it ONCE as
        // `course.lessons_completed` (never `course.completed`, which is what mints a certificate). This line used to say "no event of any kind"; everything else above still holds.
        $this->assertSame(0, DB::table('g2g_event')->where('type', '!=', 'course.lessons_completed')->count());
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'course.lessons_completed')->count(), 'announced once, however many times the claim is pressed');
        $this->assertNotNull(DB::table('lms_course_enroll')->value('awaiting_assessment_since'));
        $this->assertSame(2, DB::table('lms_content_progress')->where('status', 'completed')->count(), 'progress is kept');
    }

    public function test_a_certificate_issued_under_the_old_rule_is_returned_untouched_even_though_the_course_has_no_assessment(): void
    {
        $this->lmsCourse(89);
        $this->lmsLearner(self::LEARNER, 89);
        DB::table('lms_certificates')->insert(['user_id' => self::LEARNER, 'course_id' => 89, 'certificate_number' => 'CERT-2026-00089-00063', 'status' => 'active', 'sub_institute_id' => self::ET]);

        $result = $this->outcomes()->certify(self::ET, self::LEARNER, 89, self::LEARNER, 'claim');

        $this->assertSame('existing', $result['status']);
        $this->assertSame(1, DB::table('lms_certificates')->count());
        $this->assertNull(DB::table('lms_course_enroll')->value('awaiting_assessment_since'));
    }
}

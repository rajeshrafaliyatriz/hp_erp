<?php

namespace Tests\Feature\Talent;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCandidatePackWorld;
use Tests\TestCase;

/**
 * "MY INTERVIEWS": THE TESTS A CANDIDATE SAT, AS THE PANEL READS THEM (Talent interviewer programme, wave 1, 26 Dec 2026).
 *
 * The brief of an interview, with the REAL candidate pack on a real graded paper (the world of the pack's own tests: BuildsCandidatePackWorld), through the real route and a real token. What
 * `MyInterviewsTest` proves for the interview, the panel, the resume and the HR-only values, this proves for the paper: the interviewer is given a BAND, the competency levels against what
 * the role needs, the gaps and the questions to ask, and NOT ONE mark: no score, no percent, no pass mark, no margin, no fit figure, no per-competency percent, no answer.
 *
 * The Accountant's template: 20 marks, pass mark 10, so the bar is 50 percent. Scores [4, 2, 2, 3] are 11 of 20 = 55 percent (over the bar by 5: "Meets the bar"); the ledger is at level 3
 * against 4 (53.33 percent of its marks) and the reports at level 3 against 3 (60 percent).
 */
class MyInterviewsAssessmentTest extends TestCase
{
    use BuildsCandidatePackWorld;

    private int $panelist;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPackWorld();

        // the interview table of this world has no length of an interview; the real table has (baseline migration)
        Schema::table('talent_interview_schedules', function ($t) {
            $t->integer('duration')->nullable();
        });

        $this->panelist = $this->hsPerson('Meera', 17);   // an Employee
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** A decided competency paper of the Accountant (the real rule decides it) for a candidate with a profile, and an interview the employee is on. @return array{application: int, interview: int} */
    private function interviewAfterATest(array $scores): array
    {
        $s = $this->competencySitting($scores, 57, 'competency');
        DB::table('talent_job_applications')->where('id', $s['application'])->update(['first_name' => 'Aarav', 'last_name' => 'Shah', 'experience' => '4 years', 'status' => 'Interview Scheduled']);
        // one template per role: the first paper makes it, the next ones use it
        $template = DB::table('talent_assessment_blueprints')->where('sub_institute_id', self::HS_T)->where('jobrole_id', self::R_ACCOUNTANT)->value('id') ?: $this->assessmentTemplate(self::R_ACCOUNTANT);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $template]);
        $this->sittingService()->finaliseAndShortlist(DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->first(), self::HS_T, null);

        $interview = (int) DB::table('talent_interview_schedules')->insertGetId([
            'sub_institute_id' => self::HS_T, 'applicant_id' => $s['application'], 'job_id' => null, 'round_no' => '1', 'status' => 'Scheduled', 'interview_date' => '2026-12-30 00:00:00',
            'time' => '10:30:00', 'duration' => 45, 'location' => 'Room 2', 'interviewer_id' => json_encode([$this->panelist]), 'additional_notes' => 'HR-ONLY-NOTE-31',
            'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        return ['application' => $s['application'], 'interview' => $interview];
    }

    private function brief(int $interview, ?int $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer ' . $this->hsToken($as ?? $this->panelist))->getJson('/api/me/talent/interviews/' . $interview);
    }

    public function test_the_panel_reads_a_band_the_competency_levels_the_gaps_and_the_questions_to_ask(): void
    {
        foreach ([2 => 'Posts simple entries', 3 => 'Reconciles a ledger', 4 => 'Explains variances to a manager'] as $level => $text) {
            DB::table('competency_proficiency_levels')->insert(['competency_id' => self::C_LEDGER, 'level' => $level, 'descriptor' => $text, 'indicators' => null]);
        }
        $made = $this->interviewAfterATest([4, 2, 2, 3]);

        $response = $this->brief($made['interview'])->assertOk();
        $pack = $response->json('data.candidate_pack');
        $round = $pack['assessment']['rounds'][0];

        $this->assertSame('interviewer', $pack['audience']);
        $this->assertSame('Aarav Shah', $pack['application']['name']);
        $this->assertSame([1, 1, true], [$pack['assessment']['rounds_total'], count($pack['assessment']['rounds']), $pack['assessment']['complete']]);
        $this->assertSame(['competency', 'meets'], [$round['kind'], $round['band']]);
        $this->assertSame([
            ['competency_id' => self::C_LEDGER, 'name' => 'General Ledger', 'required_level' => 4, 'level' => 3, 'gap' => 1, 'mandatory' => true],
            ['competency_id' => self::C_REPORTS, 'name' => 'Financial Reporting', 'required_level' => 3, 'level' => 3, 'gap' => 0, 'mandatory' => false],
        ], $round['competencies']);
        $this->assertSame([['competency' => 'General Ledger', 'topics' => ['Explains variances to a manager']]], $round['probes'], 'the one level between the candidate and the requirement');

        // the interview itself is the employee's own, with its facts
        $this->assertSame([1, '2026-12-30', '10:30', 45, 'Room 2'], [
            $response->json('data.interview.interview_no'), $response->json('data.interview.date'), $response->json('data.interview.time'),
            $response->json('data.interview.duration_minutes'), $response->json('data.interview.location'),
        ]);
    }

    public function test_not_one_mark_is_in_the_brief_of_a_graded_paper(): void
    {
        $made = $this->interviewAfterATest([4, 2, 2, 3]);

        $json = $this->brief($made['interview'])->assertOk()->getContent();

        // the keys an HR pack carries about a paper
        foreach (['"score', '"max_score"', 'percent', '"pass_', '"margin"', '"weight"', '"marked_by"', '"awaiting"', '"flags"', '"attempts"', '"sitting_id"', '"attempt_no"', '"time_taken_s"', '"overtime_s"',
            '"measured_items"', '"qualified"', '"qualification_marks"', '"answers"', '"answer', '"model_answer"', '"composite"', '"rank"', '"fit', '"strategy"', '"invited_at"', '"submitted_at"', '"graded_at"'] as $key) {
            $this->assertStringNotContainsString($key, $json, "the brief must not carry {$key}");
        }

        // and the numbers worked out by hand for this paper: 11 of 20, 55 percent, a bar of 50, 53.33 and 60 percent of the two competencies' marks
        foreach (['53.33', '"55', ':55,', '"11"', ':11,', ':20,', ':50,', '60.0'] as $number) {
            $this->assertStringNotContainsString($number, $json, "a mark of this paper: {$number}");
        }

        $this->assertStringNotContainsString('HR-ONLY-NOTE-31', $json);
        $this->assertStringNotContainsString('@candidates.invalid', $json);
    }

    public function test_every_band_reads_as_a_word_from_the_edges_of_the_bar(): void
    {
        // bar 50 percent of 20 marks. 17 marks = 85 percent: strong (bar + 15 or more); 10 = 50: meets; 9 = 45: borderline (within 10 under); 4 = 20: below
        foreach ([[[5, 5, 5, 2], 'strong'], [[5, 2, 2, 1], 'meets'], [[3, 2, 2, 2], 'borderline'], [[1, 1, 1, 1], 'below']] as [$scores, $band]) {
            $made = $this->interviewAfterATest($scores);

            $this->assertSame($band, $this->brief($made['interview'])->assertOk()->json('data.candidate_pack.assessment.rounds.0.band'), json_encode($scores));
        }
    }

    public function test_a_paper_nobody_has_marked_is_not_marked_yet_and_never_a_fail(): void
    {
        $made = $this->interviewAfterATest([4, null, 2, 3]);   // one answer still waits for a person's mark

        $round = $this->brief($made['interview'])->assertOk()->json('data.candidate_pack.assessment.rounds.0');

        $this->assertSame('pending', $round['band']);
        $this->assertStringNotContainsString('"awaiting"', json_encode($round));
    }

    public function test_a_person_who_is_not_on_the_interview_gets_the_same_404_for_a_candidate_with_a_paper(): void
    {
        $made = $this->interviewAfterATest([4, 2, 2, 3]);
        $stranger = $this->hsPerson('Stranger', 17);

        $this->assertSame(404, $this->brief($made['interview'], $stranger)->getStatusCode());
        $this->assertSame($this->brief(987654, $stranger)->getContent(), $this->brief($made['interview'], $stranger)->getContent());
    }
}

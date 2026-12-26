<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\CandidatePack;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsCandidatePackWorld;
use Tests\TestCase;

/**
 * TWO CANDIDATES, ONE PAPER (Talent interviewer programme, wave 1, 26 Dec 2026): the Screening tab's read of a candidate's answers (`GET api/talent/applications/{id}/assessment`).
 *
 * That read took the answers by paper and subject type alone, with no person in the query. While every candidate sat a paper of their own that was invisible; the day two candidates sit the
 * SAME paper (the plan: one fixed paper for every candidate of a test) it would have shown each candidate the other's answers. The read is now keyed on the person the answers are stored
 * under (the sitting's engine user), and its summary (marks, percent, pass or fail, fit, competencies) is the round the pack builds: the Screening tab and the candidate report cannot differ.
 */
class TalentAssessmentSharedPaperTest extends TestCase
{
    use BuildsCandidatePackWorld;

    private int $recruiter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPackWorld();
        $this->recruiter = $this->hsPerson('Rita', 22);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /**
     * A second candidate who sat the SAME paper as the first: their own application, their own attempt and their own answers under their own person number.
     *
     * @param  array{application: int, test: int, questions: list<int>}  $first
     * @return array{application: int, sitting: int, attempt: int}
     */
    private function sameTestSatBy(array $first, int $candidateId, array $scores, string $word): array
    {
        $application = $this->hsApplication('Assessment');
        $attempt = (int) DB::table('competency_assessment_attempt')->insertGetId([
            'sub_institute_id' => self::HS_T, 'test_id' => $first['test'], 'user_id' => $candidateId, 'subject_type' => 'candidate',
            'started_at' => self::HS_NOW, 'submitted_at' => self::HS_NOW, 'status' => 'submitted', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        foreach ($first['questions'] as $i => $question) {
            DB::table('competency_assessment_response')->insert([
                'sub_institute_id' => self::HS_T, 'test_id' => $first['test'], 'question_id' => $question, 'user_id' => $candidateId, 'subject_type' => 'candidate',
                'answer_text' => $word . '-ANSWER-' . ($i + 1), 'score' => $scores[$i], 'scored_by' => 'manual', 'answered_at' => self::HS_NOW, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
            ]);
        }

        $sitting = (int) DB::table('talent_candidate_assessments')->insertGetId([
            'sub_institute_id' => self::HS_T, 'application_id' => $application, 'candidate_id' => $candidateId, 'test_id' => $first['test'], 'attempt_id' => $attempt,
            'blueprint_id' => DB::table('talent_assessment_blueprints')->value('id'), 'status' => 'submitted', 'token_hash' => hash('sha256', 'second-' . $candidateId), 'token_used_at' => self::HS_NOW,
            'invited_at' => self::HS_NOW, 'submitted_at' => self::HS_NOW, 'strategy' => 'competency', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        return ['application' => $application, 'sitting' => $sitting, 'attempt' => $attempt];
    }

    private function asRecruiter(string $uri): array
    {
        $this->flushHeaders();
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->hsToken($this->recruiter)])->json('GET', $uri);

        return [$response->getStatusCode(), (array) $response->json()];
    }

    public function test_two_candidates_on_one_paper_each_see_only_their_own_answers_on_the_screening_tab(): void
    {
        $first = $this->competencySitting([5, 4, 2, 5], 57);
        DB::table('competency_assessment_response')->where('test_id', $first['test'])->where('user_id', 57)->get()
            ->each(fn ($row, $i) => DB::table('competency_assessment_response')->where('id', $row->id)->update(['answer_text' => 'FIRST-ANSWER-' . ($i + 1)]));
        DB::table('talent_candidate_assessments')->where('id', $first['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);
        $second = $this->sameTestSatBy($first, 58, [1, 1, 1, 1], 'SECOND');

        // the fixture is a real one: the old read (this paper and the subject type, no person) would have found both candidates' answers, eight rows for four questions
        $this->assertSame(8, DB::table('competency_assessment_response')->where('test_id', $first['test'])->where('subject_type', 'candidate')->count());

        [$status, $one] =$this->asRecruiter('/api/talent/applications/' . $first['application'] . '/assessment');
        [, $two] = $this->asRecruiter('/api/talent/applications/' . $second['application'] . '/assessment');

        $this->assertSame(200, $status);
        $this->assertCount(4, $one['data']['answers'], 'four questions, four answers: not eight');
        $this->assertSame(['FIRST-ANSWER-1', 'FIRST-ANSWER-2', 'FIRST-ANSWER-3', 'FIRST-ANSWER-4'], array_column($one['data']['answers'], 'answer'));
        $this->assertSame([5.0, 4.0, 2.0, 5.0], array_map('floatval', array_column($one['data']['answers'], 'score')));
        $this->assertStringNotContainsString('SECOND-ANSWER', (string) json_encode($one), 'the second candidate\'s words are nowhere on the first candidate\'s screen');

        $this->assertCount(4, $two['data']['answers']);
        $this->assertSame(['SECOND-ANSWER-1', 'SECOND-ANSWER-2', 'SECOND-ANSWER-3', 'SECOND-ANSWER-4'], array_column($two['data']['answers'], 'answer'));
        $this->assertStringNotContainsString('FIRST-ANSWER', (string) json_encode($two), 'nor the first candidate\'s on the second\'s');
        $this->assertSame($second['sitting'], $two['data']['id']);
    }

    public function test_the_screening_tab_and_the_report_say_the_same_about_a_result(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5], 57);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);
        $this->sittingService()->finaliseAndShortlist(DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->first(), self::HS_T, null);

        [, $tab] = $this->asRecruiter('/api/talent/applications/' . $s['application'] . '/assessment');
        $round = app(CandidatePack::class)->for($s['application'], self::HS_T, CandidatePack::HR)['assessment']['rounds'][0];
        $data = $tab['data'];

        $this->assertSame($round['sitting_id'], $data['id']);
        $this->assertSame($round['state'], $data['status']);
        $this->assertEquals($round['score'], $data['score']);
        $this->assertEquals($round['max_score'], $data['max_score']);
        $this->assertEquals($round['percent'], $data['percent']);
        $this->assertSame($round['qualification_marks'], $data['qualification_marks']);
        $this->assertSame($round['qualified'], $data['qualified']);
        $this->assertEquals($round['fit_percent'], $data['fit_percent']);
        $this->assertSame($round['strategy'], $data['strategy']);
        $this->assertSame($round['title'], $data['title']);
        $this->assertSame(array_column($round['competencies'], 'level'), array_column($data['competencies'], 'level'));
        $this->assertSame(array_column($round['competencies'], 'required_level'), array_column($data['competencies'], 'required_level'));
        $this->assertSame(array_column($round['competencies'], 'mandatory'), array_column($data['competencies'], 'is_mandatory'));
        $this->assertSame(['id', 'status', 'title', 'score', 'max_score', 'percent', 'qualification_marks', 'qualified', 'fit_percent', 'strategy', 'competencies', 'invited_at', 'submitted_at', 'graded_at', 'expires_at', 'link_used', 'answers'], array_keys($data), 'the shape of the answer is the one the screen has always read');
    }

    public function test_an_application_with_no_sitting_still_answers_data_null_and_a_foreign_one_is_not_read(): void
    {
        $none = $this->packApplication();

        [$status, $body] = $this->asRecruiter('/api/talent/applications/' . $none . '/assessment');
        $this->assertSame(200, $status);
        $this->assertSame(['status' => 1, 'data' => null], $body);

        $other = $this->hsApplication('Assessment', self::HS_T2);
        DB::table('talent_candidate_assessments')->insert(['sub_institute_id' => self::HS_T2, 'application_id' => $other, 'candidate_id' => 99, 'status' => 'graded', 'score' => 20, 'max_score' => 20,
            'percent' => 100, 'qualified' => 1, 'token_hash' => hash('sha256', 'other'), 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        [, $body] = $this->asRecruiter('/api/talent/applications/' . $other . '/assessment');
        $this->assertSame(['status' => 1, 'data' => null], $body, 'another organisation\'s sitting is not read');
    }
}

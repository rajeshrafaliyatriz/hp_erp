<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Competency\AiAssessmentController;
use App\Http\Controllers\Api\Competency\AssessmentReviewController;
use App\Services\Talent\CandidateAssessmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsTalentRoundsWorld;
use Tests\TestCase;

/**
 * THE PAPER OF A TEST, AND TWO CANDIDATES ON ONE PAPER (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3).
 *
 * A test has ONE paper and every candidate of the test sits it. This is the proof that it is safe to share: two candidates answer ONE paper differently and neither sees the other's answers
 * anywhere (the candidate's page, saving an answer, handing in, HR's Screening tab, HR's marking). Then the paper itself: the rules a hand-written question must pass (the same ones as the
 * competency test a person writes), draft and publish, the marks that must add up, a paper that is edited in place until somebody sits it and copied after, a generated paper reviewed before
 * it is used. And the two one-line leaks fixed on the way: an employee of the same role could start a hiring paper, and "my result" did not tell an employee from a candidate.
 */
class TalentRoundPapersTest extends TestCase
{
    use BuildsTalentRoundsWorld;

    private int $recruiter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRoundsWorld();
        $this->recruiter = $this->hsPerson('Rita', 22);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    private function simpleTest(array $over = []): int
    {
        return (int) $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints', $over + [
            'jobrole_id' => self::R_ACCOUNTANT, 'title' => 'Aptitude', 'kind' => 'simple', 'total_marks' => 20, 'pass_percent' => 60, 'time_limit_minutes' => 30,
        ])[1]['data']['id'];
    }

    /** @return list<array<string, mixed>> */
    private function questions(int $count = 4, int $marks = 5, string $prefix = 'Question'): array
    {
        $out = [];
        for ($i = 1; $i <= $count; $i++) {
            $out[] = ['question_text' => $prefix . ' ' . $i, 'options' => ['Right', 'Wrong', 'Unsure'], 'correct_option' => 'Right', 'max_score' => $marks];
        }

        return $out;
    }

    private function savePaper(int $test, array $body): array
    {
        return $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $test . '/paper', $body);
    }

    // ── the mandatory one: two candidates, one paper ────────────────────────────────────────────────────────────────────────────

    public function test_two_candidates_sit_one_paper_and_never_see_each_others_answers_anywhere(): void
    {
        $test = $this->roundTest(1, ['pass_percent' => 60, 'total_marks' => 25]);
        $paper = $this->roundPaper($test);
        // a written answer: it waits for a person to mark it, which is where HR's marking comes in
        $written = (int) DB::table('competency_assessment_question')->insertGetId([
            'sub_institute_id' => self::HS_T, 'test_id' => $paper['test'], 'kasba_item_id' => null, 'format' => 'short_answer', 'question_text' => 'Say why', 'model_answer' => 'Because',
            'max_score' => 5, 'sort_order' => 5, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
        $questions = array_merge($paper['questions'], [$written]);
        $this->app->instance(CandidateAssessmentService::class, $this->sittingService());

        [$a, $b] = [$this->roundApplication(), $this->roundApplication()];
        $tokenA = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $a . '/assessment/invite', ['blueprint_id' => $test])[1]);
        $tokenB = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $b . '/assessment/invite', ['blueprint_id' => $test])[1]);
        $this->assertSame(DB::table('talent_candidate_assessments')->where('application_id', $a)->value('test_id'), DB::table('talent_candidate_assessments')->where('application_id', $b)->value('test_id'), 'ONE paper');
        [$sittingA, $sittingB] = [(int) $this->sittingRow($a)->id, (int) $this->sittingRow($b)->id];

        // A answers Right, Right, Right, Wrong and writes "ALPHA words"; B answers Wrong, Wrong, Right, Right and writes "BRAVO words"
        $picksA = ['Right', 'Right', 'Right', 'Wrong'];
        $picksB = ['Wrong', 'Wrong', 'Right', 'Right'];
        foreach ($paper['questions'] as $i => $question) {
            $this->assertSame(200, $this->asCandidate('POST', '/api/candidate-assessment/' . $tokenA . '/answer', ['question_id' => $question, 'selected_option' => $picksA[$i]])[0]);
            $this->assertSame(200, $this->asCandidate('POST', '/api/candidate-assessment/' . $tokenB . '/answer', ['question_id' => $question, 'selected_option' => $picksB[$i]])[0]);
        }
        $this->asCandidate('POST', '/api/candidate-assessment/' . $tokenA . '/answer', ['question_id' => $written, 'answer' => 'ALPHA words']);
        $this->asCandidate('POST', '/api/candidate-assessment/' . $tokenB . '/answer', ['question_id' => $written, 'answer' => 'BRAVO words']);

        // saveAnswer: every answer is stored under its OWN sitting, never under the other's and never under a candidate number both could share
        $this->assertSame(5, DB::table('competency_assessment_response')->where('user_id', $sittingA)->where('subject_type', 'candidate')->count());
        $this->assertSame(5, DB::table('competency_assessment_response')->where('user_id', $sittingB)->where('subject_type', 'candidate')->count());
        $this->assertSame(10, DB::table('competency_assessment_response')->count());
        $this->assertSame(2, DB::table('competency_assessment_attempt')->where('test_id', $paper['test'])->count(), 'one attempt each, on the one paper');

        // show: each page holds the saved picks of its own candidate only
        [, $pageA] = $this->asCandidate('GET', '/api/candidate-assessment/' . $tokenA);
        [, $pageB] = $this->asCandidate('GET', '/api/candidate-assessment/' . $tokenB);
        $answersA = collect($pageA['data']['questions'])->pluck('answer', 'id')->all();
        $answersB = collect($pageB['data']['questions'])->pluck('answer', 'id')->all();
        $this->assertSame(['Right', 'Right', 'Right', 'Wrong', 'ALPHA words'], array_map(fn ($q) => $answersA[$q], $questions));
        $this->assertSame(['Wrong', 'Wrong', 'Right', 'Right', 'BRAVO words'], array_map(fn ($q) => $answersB[$q], $questions));
        $this->assertStringNotContainsString('BRAVO', (string) json_encode($pageA));
        $this->assertStringNotContainsString('ALPHA', (string) json_encode($pageB));

        // submit: A and B are marked on their own answers (the written one waits for a person, so neither is decided yet)
        $this->assertSame(200, $this->asCandidate('POST', '/api/candidate-assessment/' . $tokenA . '/submit')[0]);
        $this->assertSame(200, $this->asCandidate('POST', '/api/candidate-assessment/' . $tokenB . '/submit')[0]);
        $totals = fn (int $application) => DB::table('competency_assessment_attempt')->where('id', $this->sittingRow($application)->attempt_id)->first();
        $this->assertEquals(15, $totals($a)->total_score, 'A: three right of four, 15 marks');
        $this->assertEquals(10, $totals($b)->total_score, 'B: two right of four, 10 marks');
        $this->assertSame([1, 1], [(int) $totals($a)->awaiting_review, (int) $totals($b)->awaiting_review]);
        $this->assertSame(['submitted', 'submitted'], [$this->sittingRow($a)->status, $this->sittingRow($b)->status], 'held for a person: not judged');

        // result(): HR's Screening tab reads each candidate's own answers
        [, $screenA] = $this->asStaff($this->recruiter, 'GET', '/api/talent/applications/' . $a . '/assessment');
        [, $screenB] = $this->asStaff($this->recruiter, 'GET', '/api/talent/applications/' . $b . '/assessment');
        $this->assertSame($sittingA, $screenA['data']['id']);
        $this->assertSame($sittingB, $screenB['data']['id']);
        $this->assertCount(5, $screenA['data']['answers']);
        $this->assertContains('ALPHA words', array_column($screenA['data']['answers'], 'answer'));
        $this->assertNotContains('BRAVO words', array_column($screenA['data']['answers'], 'answer'));
        $this->assertContains('BRAVO words', array_column($screenB['data']['answers'], 'answer'));
        $this->assertStringNotContainsString('ALPHA', (string) json_encode($screenB));
        $this->assertStringNotContainsString('BRAVO', (string) json_encode($screenA));

        // HR marking: a person marks A's written answer; it decides A's sitting and touches nothing of B's
        $reviewer = new class($this->scoringService()) extends AssessmentReviewController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6, 'user_id' => 11];
            }
        };
        $attemptA = (int) $this->sittingRow($a)->attempt_id;
        $listed = json_decode((string) $reviewer->answers(Request::create('/x', 'GET'), $attemptA)->getContent(), true)['data']['answers'];
        $this->assertContains('ALPHA words', array_column($listed, 'answer_text'));
        $this->assertNotContains('BRAVO words', array_column($listed, 'answer_text'), 'the marker\'s list of A\'s attempt holds A\'s answers only');

        $responseA = (int) DB::table('competency_assessment_response')->where('user_id', $sittingA)->where('question_id', $written)->value('id');
        $responseB = (int) DB::table('competency_assessment_response')->where('user_id', $sittingB)->where('question_id', $written)->value('id');
        $reply = json_decode((string) $reviewer->scoreAnswer(Request::create('/x', 'POST', ['score' => 5]), $responseA, $this->scoringService())->getContent(), true);

        $this->assertSame(1, $reply['status']);
        $this->assertSame('graded', $this->sittingRow($a)->status, 'A is decided: 20 of 25 is 80 percent against 60');
        $this->assertSame(1, (int) $this->sittingRow($a)->qualified);
        $this->assertSame('submitted', $this->sittingRow($b)->status, 'B is untouched: still waiting for its own written answer to be marked');
        $this->assertNull($this->sittingRow($b)->qualified);
        $this->assertNull(DB::table('competency_assessment_response')->where('id', $responseB)->value('score'), 'B\'s written answer has no mark');
        $this->assertEquals(10, $totals($b)->total_score);
        $this->assertSame(1, (int) $totals($b)->awaiting_review);
    }

    // ── the rules of a hand-written question ────────────────────────────────────────────────────────────────────────────────────

    public function test_a_question_is_refused_by_the_same_rules_as_a_hand_written_competency_test_and_named_by_number(): void
    {
        $test = $this->simpleTest();
        $good = $this->questions(3);
        $long = str_repeat('x', 241);

        $cases = [
            'malformed_question' => [['question_text' => 'Q', 'options' => ['A', ['B']], 'correct_option' => 'A']],
            'format_not_supported' => [['question_text' => 'Q', 'format' => 'short_answer', 'options' => ['A', 'B'], 'correct_option' => 'A']],
            'empty_question' => [['question_text' => '  ', 'options' => ['A', 'B'], 'correct_option' => 'A']],
            'question_too_long' => [['question_text' => str_repeat('q', 2001), 'options' => ['A', 'B'], 'correct_option' => 'A']],
            'option_count' => [['question_text' => 'Q', 'options' => ['A'], 'correct_option' => 'A']],
            'duplicate_option' => [['question_text' => 'Q', 'options' => ['A', ' a '], 'correct_option' => 'A']],
            'option_too_long' => [['question_text' => 'Q', 'options' => [$long, 'B'], 'correct_option' => $long]],
            'correct_not_an_option' => [['question_text' => 'Q', 'options' => ['A', 'B'], 'correct_option' => 'C']],
            'bad_marks' => [['question_text' => 'Q', 'options' => ['A', 'B'], 'correct_option' => 'A', 'max_score' => 0]],
        ];

        foreach ($cases as $reason => $bad) {
            [$status, $answer] = $this->savePaper($test, ['questions' => array_merge($good, $bad)]);
            $this->assertSame(422, $status, $reason . ': ' . json_encode($answer));
            $this->assertSame($reason, $answer['reason'], $reason);
            $this->assertSame(4, $answer['data']['question'], 'it names the question by its number');
            $this->assertStringStartsWith('Question 4', $answer['message'], $reason);
        }

        foreach ([101, 1.5, 'five'] as $marks) {
            [$status, $answer] = $this->savePaper($test, ['questions' => [['question_text' => 'Q', 'options' => ['A', 'B'], 'correct_option' => 'A', 'max_score' => $marks]]]);
            $this->assertSame('bad_marks', $answer['reason'] ?? null, 'marks ' . $marks);
        }

        $this->assertSame(0, DB::table('competency_assessment_test')->count(), 'nothing is saved while a question is wrong');
        $this->assertSame(422, $this->savePaper($test, ['questions' => $this->questions(51, 1)])[0], 'a paper has at most 50 questions');
        $this->assertSame(422, $this->savePaper($test, ['questions' => []])[0]);
    }

    // ── save, review, publish ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_paper_is_saved_as_a_draft_read_back_with_its_key_and_published_when_the_marks_add_up(): void
    {
        $test = $this->simpleTest();

        [$status, $saved] = $this->savePaper($test, ['title' => 'Accounts aptitude', 'instructions' => 'Read each question twice.', 'questions' => $this->questions(3)]);   // 15 marks of 20

        $this->assertSame(200, $status, json_encode($saved));
        $this->assertSame('Saved as a draft. The marks do not add up to the test total yet, so it cannot be published.', $saved['message']);
        $paper = $saved['data']['paper'];
        $this->assertSame('draft', $paper['status']);
        $this->assertFalse($paper['published']);
        $this->assertFalse($paper['marks_match']);
        $this->assertEquals(15, $paper['total_marks']);
        $this->assertSame(20, $paper['test_total_marks']);
        $this->assertSame('person', $paper['written_by']);
        $this->assertFalse($saved['data']['copied']);

        // stored exactly like the engine's own papers: scope recruitment, no competency item, the key on the question
        $row = DB::table('competency_assessment_test')->where('id', $paper['test_id'])->first();
        $this->assertSame('recruitment', $row->scope_type);
        $this->assertSame('human-authored', $row->model);
        $this->assertSame('Accounts aptitude', $row->title);
        $this->assertSame(self::R_ACCOUNTANT, (int) $row->jobrole_id);
        $this->assertNull($row->pass_percent, 'the pass mark is the test\'s, never a rival one on the paper');
        $questions = DB::table('competency_assessment_question')->where('test_id', $paper['test_id'])->orderBy('sort_order')->get();
        $this->assertSame([null, null, null], $questions->pluck('kasba_item_id')->all());
        $this->assertSame(['Right', 'Right', 'Right'], $questions->pluck('correct_option')->all());
        $this->assertSame([1, 2, 3], $questions->pluck('sort_order')->map(fn ($n) => (int) $n)->all());
        $this->assertSame($paper['test_id'], (int) DB::table('talent_assessment_blueprints')->where('id', $test)->value('paper_test_id'));
        $this->assertSame('human', DB::table('talent_assessment_blueprints')->where('id', $test)->value('paper_strategy'));

        // HR reads it back with the answer key, and the template list shows the paper's state
        [, $read] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/blueprints/' . $test . '/paper');
        $this->assertSame('Right', $read['data']['paper']['questions'][0]['correct_option']);
        $this->assertSame(['Right', 'Wrong', 'Unsure'], $read['data']['paper']['questions'][0]['options']);
        [, $list] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/blueprints');
        $this->assertEquals(['status' => 'draft', 'published' => false, 'question_count' => 3, 'total_marks' => 15.0, 'locked' => false], $list['data'][0]['paper']);

        // publishing needs the marks to add up, and says plainly by how much they do not
        [$status, $refused] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $test . '/paper/publish');
        $this->assertSame(422, $status);
        $this->assertSame('marks_mismatch', $refused['reason']);
        $this->assertSame('The questions add up to 15 marks but this test is out of 20. Change the marks of the questions, or the total marks of the test.', $refused['message']);

        $this->assertSame(200, $this->savePaper($test, ['questions' => $this->questions(4)])[0]);
        [$status, $published] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $test . '/paper/publish');
        $this->assertSame(200, $status, json_encode($published));
        $this->assertSame('Published. Every candidate of this test now sits this paper.', $published['message']);
        $this->assertTrue($published['data']['paper']['published']);
        $this->assertSame('published', DB::table('competency_assessment_test')->where('id', $paper['test_id'])->value('status'));
        $this->assertNotNull(DB::table('competency_assessment_test')->where('id', $paper['test_id'])->value('published_at'));
        $this->assertSame(4, (int) DB::table('talent_assessment_blueprints')->where('id', $test)->value('question_count'));
        $this->assertSame($paper['test_id'], $published['data']['paper']['test_id'], 'the same test row all along');

        // publishing twice is a quiet no
        $this->assertSame('This paper is already published.', $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $test . '/paper/publish')[1]['message']);

        // and a candidate can now be sent it
        $application = $this->roundApplication();
        $this->assertSame(200, $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $application . '/assessment/invite', ['blueprint_id' => $test])[0]);
        $this->assertSame($paper['test_id'], (int) $this->sittingRow($application)->test_id);
    }

    public function test_publishing_a_test_with_no_paper_or_no_questions_is_refused_and_a_competency_test_has_no_paper_to_write(): void
    {
        $test = $this->simpleTest();
        $this->assertSame('This test has no paper yet.', $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $test . '/paper/publish')[1]['message']);

        $competency = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints', [
            'jobrole_id' => self::R_ACCOUNTANT, 'title' => 'Competency', 'kind' => 'competency', 'test_types' => ['aptitude'], 'question_count' => 4, 'total_marks' => 20, 'pass_percent' => 60,
        ])[1]['data']['id'];
        [$status, $refused] = $this->savePaper($competency, ['questions' => $this->questions(4)]);
        $this->assertSame(422, $status);
        $this->assertSame('not_simple', $refused['reason']);
        $this->assertSame(404, $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/99999/paper/publish')[0]);
    }

    // ── immutable once sat ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_paper_nobody_has_sat_is_edited_in_place_and_goes_back_to_draft(): void
    {
        $test = $this->simpleTest();
        $first = $this->savePaper($test, ['questions' => $this->questions(4)])[1]['data']['paper']['test_id'];
        $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $test . '/paper/publish');
        $application = $this->roundApplication();

        [$status, $edited] = $this->savePaper($test, ['title' => 'Better title', 'questions' => $this->questions(4, 5, 'Reworded')]);

        $this->assertSame(200, $status);
        $this->assertFalse($edited['data']['copied'], 'nobody has sat it');
        $this->assertSame($first, $edited['data']['paper']['test_id'], 'edited in place');
        $this->assertSame('draft', $edited['data']['paper']['status'], 'an edited paper is published again');
        $this->assertSame(['Reworded 1', 'Reworded 2', 'Reworded 3', 'Reworded 4'], array_column($edited['data']['paper']['questions'], 'question_text'));
        $this->assertSame(4, DB::table('competency_assessment_question')->where('test_id', $first)->count(), 'the old questions are gone');

        [$status, $refused] = $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $application . '/assessment/invite', ['blueprint_id' => $test]);
        $this->assertSame(422, $status);
        $this->assertSame('This test\'s paper is not published yet.', $refused['message']);
    }

    public function test_a_paper_somebody_has_sat_is_never_changed_the_edit_is_a_new_version_the_test_points_at(): void
    {
        $test = $this->simpleTest();
        $old = $this->savePaper($test, ['questions' => $this->questions(4)])[1]['data']['paper']['test_id'];
        $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $test . '/paper/publish');
        $early = $this->roundApplication();
        $token = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $early . '/assessment/invite', ['blueprint_id' => $test])[1]);
        $oldQuestions = DB::table('competency_assessment_question')->where('test_id', $old)->orderBy('sort_order')->pluck('id')->all();
        $this->assertSame(200, $this->sit($token, $oldQuestions, [true, true, true, true])[0]);
        $before = DB::table('competency_assessment_question')->where('test_id', $old)->orderBy('sort_order')->get()->map(fn ($q) => (array) $q)->all();

        [$status, $saved] = $this->savePaper($test, ['title' => 'Version two', 'questions' => $this->questions(4, 5, 'New')]);

        $this->assertSame(200, $status, json_encode($saved));
        $this->assertTrue($saved['data']['copied']);
        $this->assertStringStartsWith('Saved as a new version. Candidates have already sat the earlier one, which is kept.', $saved['message']);
        $new = $saved['data']['paper']['test_id'];
        $this->assertNotSame($old, $new);
        $this->assertSame('draft', $saved['data']['paper']['status']);
        $this->assertSame($new, (int) DB::table('talent_assessment_blueprints')->where('id', $test)->value('paper_test_id'), 'the test points at the new version');

        // the old paper, its questions and the sitting that sat it are exactly as they were
        $this->assertSame($before, DB::table('competency_assessment_question')->where('test_id', $old)->orderBy('sort_order')->get()->map(fn ($q) => (array) $q)->all());
        $this->assertSame('published', DB::table('competency_assessment_test')->where('id', $old)->value('status'));
        $this->assertSame($old, (int) $this->sittingRow($early)->test_id);
        $this->assertSame(1, (int) $this->sittingRow($early)->qualified);

        // nobody new can be sent the test until the new version is published
        $late = $this->roundApplication();
        $this->assertSame(422, $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $late . '/assessment/invite', ['blueprint_id' => $test])[0]);

        $this->assertSame(200, $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $test . '/paper/publish')[0]);
        $this->assertSame(200, $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $late . '/assessment/invite', ['blueprint_id' => $test])[0]);
        $this->assertSame($new, (int) $this->sittingRow($late)->test_id, 'a new candidate sits the new version; the first candidate\'s result stays on the one they sat');

        // the plan card says the paper is locked: it has been sent to a candidate now, so it too can only be copied
        [, $list] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/blueprints');
        $this->assertTrue($list['data'][0]['paper']['locked']);
        $this->assertSame($new, $list['data'][0]['paper_test_id']);
    }

    // ── a paper written from the role's competencies ────────────────────────────────────────────────────────────────────────────

    public function test_a_competency_tests_paper_is_written_once_on_request_reviewed_and_never_hand_edited(): void
    {
        $test = (int) $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints', [
            'jobrole_id' => self::R_ACCOUNTANT, 'title' => 'Competency', 'kind' => 'competency', 'test_types' => ['aptitude'], 'question_count' => 4, 'total_marks' => 20, 'pass_percent' => 60,
        ])[1]['data']['id'];
        $this->app->instance(\App\Services\Talent\RecruitmentAssessmentGenerator::class, $this->generator);

        [$status, $answer] = $this->savePaper($test, ['generate' => true]);

        $this->assertSame(200, $status, json_encode($answer));
        $this->assertTrue($answer['data']['generated']);
        $this->assertSame(1, $this->generator->written);
        $stored = (int) DB::table('talent_assessment_blueprints')->where('id', $test)->value('paper_test_id');
        $this->assertSame($stored, $answer['data']['paper']['test_id']);
        $this->assertTrue($answer['data']['paper']['published'], 'the generator publishes what it writes');
        $this->assertCount(4, $answer['data']['paper']['questions']);

        // the first invitation then uses it: the paper is not written a second time
        $application = $this->roundApplication();
        $this->assertSame(200, $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $application . '/assessment/invite', ['blueprint_id' => $test])[0]);
        $this->assertSame(1, $this->generator->written);
        $this->assertSame($stored, (int) $this->sittingRow($application)->test_id);

        // a simple test is not generated, and a model that fails is a 502 that changes nothing
        $simple = $this->simpleTest(['title' => 'Simple']);
        $this->assertSame('not_competency', $this->savePaper($simple, ['generate' => true])[1]['reason']);
        $this->generator->failWith = 'The model could not be reached.';
        [$status, $failed] = $this->savePaper($test, ['generate' => true]);
        $this->assertSame(502, $status);
        $this->assertSame('generation_failed', $failed['reason']);
        $this->assertSame($stored, (int) DB::table('talent_assessment_blueprints')->where('id', $test)->value('paper_test_id'));
    }

    // ── the two one-line leaks fixed on the way ─────────────────────────────────────────────────────────────────────────────────

    private function competencyController(): AiAssessmentController
    {
        return new class extends AiAssessmentController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6, 'user_id' => 31];
            }

            protected function resolveJobRoleId($user): ?int
            {
                return 101;
            }
        };
    }

    public function test_an_employee_of_the_same_role_cannot_start_a_hiring_paper_but_can_start_the_employees_test(): void
    {
        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->text('allocated_standards')->nullable();
        });
        DB::table('tbluser')->insert(['id' => 31, 'first_name' => 'Emp', 'last_name' => 'Loyee', 'sub_institute_id' => self::HS_T, 'jobtitle_id' => self::R_ACCOUNTANT, 'status' => 1]);

        $hiring = (int) DB::table('competency_assessment_test')->insertGetId(['sub_institute_id' => self::HS_T, 'jobrole_id' => self::R_ACCOUNTANT, 'scope_type' => 'recruitment', 'title' => 'Hiring', 'status' => 'published', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        $theirs = (int) DB::table('competency_assessment_test')->insertGetId(['sub_institute_id' => self::HS_T, 'jobrole_id' => self::R_ACCOUNTANT, 'scope_type' => 'jobrole', 'title' => 'Theirs', 'status' => 'published', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);

        $start = fn (int $test) => $this->competencyController()->start(Request::create('/competency/ai-assessment/start', 'POST', ['test_id' => $test]));

        $refused = $start($hiring);
        $this->assertSame(403, $refused->getStatusCode());
        $this->assertSame('This assessment is not open to you.', json_decode((string) $refused->getContent(), true)['message']);
        $this->assertSame(0, DB::table('competency_assessment_attempt')->where('test_id', $hiring)->count(), 'no attempt was made on the candidates\' paper');
        $this->assertSame(200, $start($theirs)->getStatusCode(), 'the employees\' own test of their role is still theirs to start');
    }

    public function test_my_result_never_reads_a_candidates_attempt_that_shares_the_employees_number(): void
    {
        $test = (int) DB::table('competency_assessment_test')->insertGetId(['sub_institute_id' => self::HS_T, 'jobrole_id' => self::R_ACCOUNTANT, 'scope_type' => 'recruitment', 'title' => 'Hiring', 'status' => 'published', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        $question = (int) DB::table('competency_assessment_question')->insertGetId(['sub_institute_id' => self::HS_T, 'test_id' => $test, 'format' => 'mcq', 'question_text' => 'Q', 'options' => json_encode(['A', 'B']), 'correct_option' => 'A', 'max_score' => 5, 'sort_order' => 1, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        // a candidate's attempt whose person key is 31 (a sitting number), submitted, with an answer
        DB::table('competency_assessment_attempt')->insert(['sub_institute_id' => self::HS_T, 'test_id' => $test, 'user_id' => 31, 'subject_type' => 'candidate', 'submitted_at' => self::HS_NOW, 'total_score' => 5, 'max_score' => 5, 'percent' => 100, 'status' => 'scored', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        DB::table('competency_assessment_response')->insert(['sub_institute_id' => self::HS_T, 'test_id' => $test, 'question_id' => $question, 'user_id' => 31, 'subject_type' => 'candidate', 'selected_option' => 'A', 'score' => 5, 'scored_by' => 'auto', 'answered_at' => self::HS_NOW, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);

        $mine = fn () => json_decode((string) $this->competencyController()->myResult(Request::create('/competency/ai-assessment/my-result', 'GET'))->getContent(), true);

        $this->assertNull($mine()['data'], 'employee 31 has submitted nothing: the candidate numbered 31 is not them');

        // control: their own attempt, as an employee, is read, with their own answers only
        DB::table('competency_assessment_attempt')->insert(['sub_institute_id' => self::HS_T, 'test_id' => $test, 'user_id' => 31, 'subject_type' => 'employee', 'submitted_at' => self::HS_NOW, 'total_score' => 0, 'max_score' => 5, 'percent' => 0, 'status' => 'scored', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        $own = $mine()['data'];
        $this->assertNotNull($own);
        $this->assertEquals(0, $own['attempt']['percent']);
        $this->assertNull($own['questions'][0]['score'], 'the candidate\'s mark on the same question number is not read into the employee\'s result');
    }
}

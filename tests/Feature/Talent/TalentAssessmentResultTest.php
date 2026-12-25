<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Competency\AiAssessmentController;
use App\Http\Controllers\Api\Competency\AssessmentReviewController;
use App\Services\Talent\CandidateAssessmentService;
use App\Services\Talent\CandidateCompetencyRollup;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsTalentAssessmentWorld;
use Tests\TestCase;

/**
 * What a candidate's paper says per competency, and what keeps it honest (Talent round 2, 25 Dec 2026).
 *
 * Every number is worked out by hand from BuildsTalentAssessmentWorld::competencySitting(): four questions of 5 marks (20 in all) on the Accountant's three items - Q1 double-entry rules,
 * Q2 and Q3 posting journal entries, Q4 preparing a trial balance. The organisation's scale is the default one (level 5 from 90 percent, 4 from 75, 3 from 60, 2 from 40, otherwise 1).
 *
 *   per item        percent earned -> level;  per competency   weighted mean of its measured items' levels, kept as a whole level, and the percent earned on them;
 *   fit             min(level / required, 1) over the measured competencies, a mandatory one (General Ledger, required 4) counting twice.
 */
class TalentAssessmentResultTest extends TestCase
{
    use BuildsTalentAssessmentWorld;

    private int $recruiter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAssessmentWorld();
        $this->recruiter = $this->hsPerson('Rita', 22);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    private function sittingRow(int $id): object
    {
        return DB::table('talent_candidate_assessments')->where('id', $id)->first();
    }

    /** @return array<int, array<string, mixed>> the kept rows by competency id */
    private function keptRows(int $sitting): array
    {
        return DB::table('talent_candidate_competency_scores')->where('candidate_assessment_id', $sitting)->get()
            ->mapWithKeys(fn ($row) => [(int) $row->competency_id => (array) $row])->all();
    }

    // ── the roll-up and the fit ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_competency_gets_a_level_and_the_fit_is_worked_out_the_way_the_role_fit_rule_says(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5]);

        $result = app(CandidateCompetencyRollup::class)->persist($this->sittingRow($s['sitting']), self::HS_T);

        // General Ledger: item 601 is 5 of 5 (level 5), item 602 is 4 + 2 of 10 = 60% (level 3): the mean is 4.0, so level 4; 11 of 15 marks = 73.33%
        // Financial Reporting: item 603 is 5 of 5, level 5; 100%
        $this->assertSame([self::C_LEDGER, self::C_REPORTS], array_column($result['competencies'], 'competency_id'), 'the mandatory competency first');
        $this->assertSame(
            ['competency_id' => self::C_LEDGER, 'competency_name' => 'General Ledger', 'required_level' => 4, 'is_mandatory' => true, 'score_percent' => 73.33, 'level' => 4, 'measured_items' => 2],
            $result['competencies'][0]
        );
        $this->assertSame(
            ['competency_id' => self::C_REPORTS, 'competency_name' => 'Financial Reporting', 'required_level' => 3, 'is_mandatory' => false, 'score_percent' => 100.0, 'level' => 5, 'measured_items' => 1],
            $result['competencies'][1]
        );
        // fit: ledger min(4/4, 1) = 1 counted twice, reports min(5/3, 1) = 1: (2 + 1) / 3
        $this->assertSame(100.0, $result['fit_percent']);

        // kept: two rows and the fit on the sitting
        $kept = $this->keptRows($s['sitting']);
        $this->assertSame([self::C_LEDGER, self::C_REPORTS], array_keys($kept));
        $this->assertSame(4, (int) $kept[self::C_LEDGER]['level']);
        $this->assertSame(1, (int) $kept[self::C_LEDGER]['is_mandatory']);
        $this->assertSame($s['application'], (int) $kept[self::C_LEDGER]['application_id']);
        $this->assertSame(self::R_ACCOUNTANT, (int) $kept[self::C_LEDGER]['jobrole_id']);
        $this->assertEquals(100.0, (float) $this->sittingRow($s['sitting'])->fit_percent);
    }

    public function test_a_candidate_below_the_bar_has_a_fit_below_100_and_the_mandatory_competency_counts_twice(): void
    {
        $s = $this->competencySitting([4, 2, 2, 3]);

        $result = app(CandidateCompetencyRollup::class)->persist($this->sittingRow($s['sitting']), self::HS_T);

        // ledger: item 601 80% (level 4), item 602 4 of 10 = 40% (level 2): mean 3.0, level 3, 8 of 15 = 53.33%. reports: 3 of 5 = 60%, level 3
        $this->assertSame([3, 3], array_column($result['competencies'], 'level'));
        $this->assertSame([53.33, 60.0], array_column($result['competencies'], 'score_percent'));
        // fit: ledger min(3/4, 1) = 0.75 counted twice = 1.5, reports min(3/3, 1) = 1: 2.5 / 3
        $this->assertSame(83.33, $result['fit_percent']);
    }

    public function test_an_answer_still_waiting_for_a_mark_leaves_its_competency_unmeasured_never_zero(): void
    {
        $s = $this->competencySitting([null, null, null, 5]);

        $result = app(CandidateCompetencyRollup::class)->persist($this->sittingRow($s['sitting']), self::HS_T);

        $ledger = $result['competencies'][0];
        $this->assertSame(self::C_LEDGER, $ledger['competency_id']);
        $this->assertNull($ledger['level'], 'nothing of it is marked: no level, not level 1');
        $this->assertNull($ledger['score_percent']);
        $this->assertSame(0, $ledger['measured_items']);
        $this->assertSame(5, $result['competencies'][1]['level']);
        // the unmeasured competency is left OUT of the fit, not scored as 0: only Financial Reporting is compared
        $this->assertSame(100.0, $result['fit_percent']);
        $this->assertNull($this->keptRows($s['sitting'])[self::C_LEDGER]['level']);
    }

    public function test_a_question_left_unanswered_counts_as_zero_marks_like_it_does_in_the_total(): void
    {
        $s = $this->competencySitting([5, 'skipped', 'skipped', 5]);

        $result = app(CandidateCompetencyRollup::class)->persist($this->sittingRow($s['sitting']), self::HS_T);

        // item 602 was asked and not answered: 0 of 10, level 1. Ledger: (5 + 1) / 2 = 3.0, level 3; 5 of 15 = 33.33%
        $this->assertSame(3, $result['competencies'][0]['level']);
        $this->assertSame(33.33, $result['competencies'][0]['score_percent']);
        $this->assertSame(2, $result['competencies'][0]['measured_items']);
        $this->assertSame(83.33, $result['fit_percent']);
    }

    public function test_running_it_again_replaces_the_rows_and_does_not_double_them(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5]);
        $rollup = app(CandidateCompetencyRollup::class);

        $rollup->persist($this->sittingRow($s['sitting']), self::HS_T);
        $first = $this->keptRows($s['sitting']);
        $rollup->persist($this->sittingRow($s['sitting']), self::HS_T);

        $this->assertCount(2, $this->keptRows($s['sitting']), 'two rows, however many times it runs');
        $this->assertSame($first[self::C_LEDGER]['level'], $this->keptRows($s['sitting'])[self::C_LEDGER]['level']);

        // a person re-marks Q3 from 2 to 5: the rows are rebuilt from the marks, not patched
        DB::table('competency_assessment_response')->where('id', $s['responses'][2])->update(['score' => 5]);
        $result = $rollup->persist($this->sittingRow($s['sitting']), self::HS_T);

        $this->assertCount(2, $this->keptRows($s['sitting']));
        $this->assertSame(5, (int) $this->keptRows($s['sitting'])[self::C_LEDGER]['level'], '602 is now 9 of 10 = 90%, level 5; the ledger mean is 5');
        $this->assertSame(100.0, $result['fit_percent']);
    }

    public function test_the_level_the_role_required_and_whether_it_was_mandatory_are_frozen_with_the_sitting(): void
    {
        $s = $this->competencySitting([4, 2, 2, 3]);
        $rollup = app(CandidateCompetencyRollup::class);
        $rollup->persist($this->sittingRow($s['sitting']), self::HS_T);

        // the role's map changes afterwards: the ledger is no longer mandatory and now needs level 2
        DB::table('jobrole_competency_map')->where('competency_id', self::C_LEDGER)->update(['is_mandatory' => 0, 'required_proficiency' => 2]);
        $result = $rollup->persist($this->sittingRow($s['sitting']), self::HS_T);

        $this->assertSame(4, $result['competencies'][0]['required_level'], 'what this candidate was measured against does not move');
        $this->assertTrue($result['competencies'][0]['is_mandatory'], 'and neither does what the role could not do without');
        $this->assertSame(83.33, $result['fit_percent']);
    }

    public function test_a_paper_written_from_the_catalogue_has_nothing_to_compare_and_keeps_no_rows(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5], 57, 'catalogue');

        $this->assertNull(app(CandidateCompetencyRollup::class)->persist($this->sittingRow($s['sitting']), self::HS_T));

        $this->assertSame([], $this->keptRows($s['sitting']));
        $this->assertNull($this->sittingRow($s['sitting'])->fit_percent);
    }

    // ── the decision and the roll-up are made together, and again after a human mark ─────────────────────────────────────────────

    public function test_deciding_a_paper_keeps_the_per_competency_result_beside_the_unchanged_hiring_decision(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);

        $decision = $this->sittingService()->finaliseAndShortlist($this->sittingRow($s['sitting']), self::HS_T, null);

        // 5 + 4 + 2 + 5 = 16 of 20, the pass mark is 10: qualified and moved on - exactly the rule that existed before
        $this->assertTrue($decision['qualified']);
        $this->assertTrue($decision['moved']);
        $this->assertSame('Interview Scheduled', DB::table('talent_job_applications')->where('id', $s['application'])->value('status'));
        $row = $this->sittingRow($s['sitting']);
        $this->assertSame('graded', $row->status);
        $this->assertEquals(100.0, (float) $row->fit_percent);
        $this->assertCount(2, $this->keptRows($s['sitting']));
    }

    public function test_a_human_mark_decides_the_paper_again_and_rebuilds_the_result(): void
    {
        $s = $this->competencySitting([5, null, 5, 5]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);
        $this->app->instance(CandidateAssessmentService::class, $this->sittingService());

        // at submit one written answer could not be marked: the paper is held, nobody is judged
        $held = $this->sittingService()->finaliseAndShortlist($this->sittingRow($s['sitting']), self::HS_T, null);
        $this->assertSame(1, $held['awaiting']);
        $this->assertNull($this->sittingRow($s['sitting'])->qualified);
        $this->assertSame('Assessment', DB::table('talent_job_applications')->where('id', $s['application'])->value('status'));
        $this->assertSame(1, (int) $this->keptRows($s['sitting'])[self::C_LEDGER]['measured_items'], 'item 602 is not measured while its Q2 waits for a mark');

        // a person marks it: 4 of 5
        $reviewer = new class($this->scoringService()) extends AssessmentReviewController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6, 'user_id' => 11];
            }
        };
        $response = $reviewer->scoreAnswer(Request::create('/competency/ai-assessment/responses/' . $s['responses'][1] . '/score', 'POST', ['score' => 4]), $s['responses'][1], $this->scoringService());
        $answer = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode(), json_encode($answer));
        $this->assertTrue($answer['data']['decision']['qualified']);
        $row = $this->sittingRow($s['sitting']);
        $this->assertSame('graded', $row->status, 'decided again, by the same rule');
        $this->assertSame(1, (int) $row->qualified);
        $this->assertSame('Interview Scheduled', DB::table('talent_job_applications')->where('id', $s['application'])->value('status'));
        $this->assertSame(2, (int) $this->keptRows($s['sitting'])[self::C_LEDGER]['measured_items'], 'item 602 is measured now: 9 of 10 = level 5');
        $this->assertEquals(100.0, (float) $row->fit_percent);

        // marking the same answer again leaves one result
        $reviewer->scoreAnswer(Request::create('/x', 'POST', ['score' => 4]), $s['responses'][1], $this->scoringService());
        $this->assertCount(2, $this->keptRows($s['sitting']));
        $this->assertSame(1, DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->count());
    }

    public function test_a_mark_on_a_paper_the_candidate_has_not_submitted_does_not_grade_it(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['status' => 'started', 'submitted_at' => null, 'token_used_at' => null]);

        $this->assertNull($this->sittingService()->redecideForAttempt($s['attempt'], self::HS_T, 11));
        $this->assertSame('started', $this->sittingRow($s['sitting'])->status);
        $this->assertSame([], $this->keptRows($s['sitting']));
    }

    // ── a candidate is not an employee ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_candidates_paper_never_proposes_a_rating_for_the_employee_who_shares_their_number(): void
    {
        // employee number 57 has a rating on the very item the candidate numbered 57 was asked about
        DB::table('competency_kasba_rating')->insert(['sub_institute_id' => self::HS_T, 'user_id' => 57, 'kasba_item_id' => self::ITEM_LEDGER_K, 'rating' => 4, 'source' => 'manual', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        $s = $this->competencySitting([5, 4, 2, 5], 57);

        $totals = $this->scoringService()->finalise($s['attempt'], self::HS_T);

        $this->assertSame(0, $totals['proposals']);
        $this->assertSame(0, DB::table('competency_assessment_rating_proposal')->count(), 'no proposal row, so no "current rating" read from the employee numbered 57');
        $this->assertSame(1, DB::table('competency_kasba_rating')->count());
        $this->assertSame(4, (int) DB::table('competency_kasba_rating')->value('rating'), 'and the employee\'s rating is untouched');
        $this->assertSame(16.0, $totals['total'], 'the paper is still marked');
    }

    // ── a hiring paper stays out of the employees' tests ────────────────────────────────────────────────────────────────────────

    private function employeeTest(string $status, string $publishedAt, string $scope = 'jobrole'): int
    {
        $id = (int) DB::table('competency_assessment_test')->insertGetId([
            'sub_institute_id' => self::HS_T, 'jobrole_id' => self::R_ACCOUNTANT, 'scope_type' => $scope, 'title' => ucfirst($scope) . ' test ' . $publishedAt,
            'status' => $status, 'published_at' => $status === 'draft' ? null : $publishedAt, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
        DB::table('competency_assessment_question')->insert([
            'sub_institute_id' => self::HS_T, 'test_id' => $id, 'kasba_item_id' => self::ITEM_LEDGER_K, 'format' => 'mcq', 'question_text' => 'Q', 'options' => json_encode(['A', 'B']),
            'correct_option' => 'A', 'max_score' => 1, 'sort_order' => 1, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        return $id;
    }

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

    public function test_an_employee_is_never_served_a_hiring_paper_as_the_test_of_their_role(): void
    {
        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->text('allocated_standards')->nullable();
        });
        DB::table('tbluser')->insert(['id' => 31, 'first_name' => 'Emp', 'last_name' => 'Loyee', 'sub_institute_id' => self::HS_T, 'jobtitle_id' => self::R_ACCOUNTANT, 'status' => 1]);

        $theirs = $this->employeeTest('published', '2026-12-01 09:00:00');
        $hiring = $this->employeeTest('published', '2026-12-20 09:00:00', 'recruitment');   // published LATER: the newest, which is what mine() used to pick

        $served = json_decode((string) $this->competencyController()->mine(Request::create('/competency/ai-assessment/mine', 'GET'))->getContent(), true);

        $this->assertSame($theirs, $served['data']['test']['id']);
        $this->assertNotSame($hiring, $served['data']['test']['id']);
    }

    public function test_publishing_an_employee_test_does_not_supersede_a_hiring_paper_but_still_supersedes_the_old_employee_test(): void
    {
        $old = $this->employeeTest('published', '2026-12-01 09:00:00');
        $hiring = $this->employeeTest('published', '2026-12-10 09:00:00', 'recruitment');
        $new = $this->employeeTest('draft', '2026-12-20 09:00:00');

        $response = $this->competencyController()->publish(Request::create('/competency/ai-assessment/publish', 'POST', ['test_id' => $new]));
        $answer = json_decode((string) $response->getContent(), true);

        $this->assertSame(1, $answer['data']['superseded']);
        $this->assertSame('superseded', DB::table('competency_assessment_test')->where('id', $old)->value('status'), 'the existing rule for employees is unchanged');
        $this->assertSame('published', DB::table('competency_assessment_test')->where('id', $hiring)->value('status'), 'a hiring paper is not an employees\' test');
        $this->assertSame('published', DB::table('competency_assessment_test')->where('id', $new)->value('status'));
    }

    public function test_the_competency_console_does_not_list_hiring_papers(): void
    {
        $theirs = $this->employeeTest('published', '2026-12-01 09:00:00');
        $hiring = $this->employeeTest('published', '2026-12-10 09:00:00', 'recruitment');

        $console = new class($this->scoringService()) extends AssessmentReviewController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6, 'user_id' => 11];
            }
        };
        $listed = json_decode((string) $console->index(Request::create('/competency/ai-assessment/tests', 'GET'))->getContent(), true)['data'];

        $this->assertSame([$theirs], array_column($listed, 'id'));
        $this->assertNotContains($hiring, array_column($listed, 'id'));
    }

    // ── a new invitation starts a new sitting ───────────────────────────────────────────────────────────────────────────────────

    public function test_inviting_again_clears_the_old_attempt_the_old_result_and_the_old_per_competency_rows(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);
        $this->sittingService()->finaliseAndShortlist($this->sittingRow($s['sitting']), self::HS_T, null);
        $graded = $this->sittingRow($s['sitting']);
        $this->assertSame('graded', $graded->status);
        $this->assertCount(2, $this->keptRows($s['sitting']));

        $newTest = (int) DB::table('competency_assessment_test')->insertGetId(['sub_institute_id' => self::HS_T, 'jobrole_id' => self::R_ACCOUNTANT, 'scope_type' => 'recruitment', 'status' => 'published', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        $minted = $this->sittingService()->mint($s['application'], $newTest, (int) $graded->blueprint_id, self::HS_T, 11, 57, 'catalogue');

        $this->assertSame($s['sitting'], $minted['id'], 'the same row: one sitting per application');
        $row = $this->sittingRow($s['sitting']);
        $this->assertSame($newTest, (int) $row->test_id);
        $this->assertNull($row->attempt_id, 'the old attempt is on the old paper: the new link opens a new one');
        foreach (['score', 'max_score', 'percent', 'qualified', 'submitted_at', 'graded_at', 'fit_percent', 'token_used_at'] as $column) {
            $this->assertNull($row->{$column}, $column . ' belonged to the old sitting');
        }
        $this->assertSame('invited', $row->status);
        $this->assertSame('catalogue', $row->strategy, 'the strategy of THIS paper');
        $this->assertSame(hash('sha256', $minted['token']), $row->token_hash);
        $this->assertSame([], $this->keptRows($s['sitting']), 'the old per-competency rows go with the old result');
        $this->assertSame(1, DB::table('competency_assessment_attempt')->where('id', $s['attempt'])->count(), 'the old attempt stays as the record of what was sat');
    }

    // ── what the screen reads ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: array<string, mixed>} */
    private function asPerson(int $userId, string $uri, array $query = []): array
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->hsToken($userId)])->json('GET', $uri, $query);

        return [$response->getStatusCode(), (array) $response->json()];
    }

    public function test_the_result_the_block_reads_carries_the_fit_the_strategy_and_each_competency(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);
        $this->sittingService()->finaliseAndShortlist($this->sittingRow($s['sitting']), self::HS_T, null);

        [$status, $body] = $this->asPerson($this->recruiter, '/api/talent/applications/' . $s['application'] . '/assessment');

        $this->assertSame(200, $status);
        $data = $body['data'];
        // JSON has one kind of number: 100.0 arrives as 100, so these are compared by value
        $this->assertEquals(100.0, $data['fit_percent']);
        $this->assertSame('competency', $data['strategy']);
        $this->assertEquals([
            ['competency_id' => self::C_LEDGER, 'name' => 'General Ledger', 'required_level' => 4, 'level' => 4, 'score_percent' => 73.33, 'measured_items' => 2, 'is_mandatory' => true],
            ['competency_id' => self::C_REPORTS, 'name' => 'Financial Reporting', 'required_level' => 3, 'level' => 5, 'score_percent' => 100.0, 'measured_items' => 1, 'is_mandatory' => false],
        ], $data['competencies']);
        $this->assertTrue($data['qualified']);
        $this->assertCount(4, $data['answers'], 'the answers are still there');
    }

    public function test_the_result_of_a_paper_with_no_competency_has_an_empty_list_and_no_fit(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5], 57, 'catalogue');

        [, $body] = $this->asPerson($this->recruiter, '/api/talent/applications/' . $s['application'] . '/assessment');

        $this->assertSame([], $body['data']['competencies']);
        $this->assertNull($body['data']['fit_percent']);
        $this->assertSame('catalogue', $body['data']['strategy']);
    }

    public function test_the_results_list_carries_fit_and_strategy_and_pages_with_a_total(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT), 'invited_at' => '2026-12-30 10:00:00']);
        $this->sittingService()->finaliseAndShortlist($this->sittingRow($s['sitting']), self::HS_T, null);

        // six more sittings, older: seven in all
        for ($i = 1; $i <= 6; $i++) {
            DB::table('talent_candidate_assessments')->insert([
                'sub_institute_id' => self::HS_T, 'application_id' => $this->hsApplication('Assessment'), 'candidate_id' => 700 + $i, 'status' => 'invited',
                'token_hash' => hash('sha256', 'extra' . $i), 'invited_at' => '2026-12-2' . $i . ' 10:00:00', 'strategy' => 'catalogue', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
            ]);
        }

        [$status, $first] = $this->asPerson($this->recruiter, '/api/talent/assessment/candidates', ['page' => 1, 'per_page' => 5]);
        $this->assertSame(200, $status);
        $this->assertCount(5, $first['data']);
        $this->assertSame(['page' => 1, 'per_page' => 5, 'total' => 7, 'last_page' => 2], $first['pagination']);
        $this->assertSame(7, $first['summary']['total']);

        // newest first: the decided one carries its fit and how its paper was written; the others carry neither
        $this->assertEquals(100.0, $first['data'][0]['fit_percent']);
        $this->assertSame('competency', $first['data'][0]['strategy']);
        $this->assertNull($first['data'][1]['fit_percent']);
        $this->assertSame('catalogue', $first['data'][1]['strategy']);

        [, $second] = $this->asPerson($this->recruiter, '/api/talent/assessment/candidates', ['page' => 2, 'per_page' => 5]);
        $this->assertCount(2, $second['data']);
        $this->assertSame(2, $second['pagination']['page']);
        $this->assertSame(7, $second['pagination']['total']);
        $this->assertSame([], array_intersect(array_column($first['data'], 'id'), array_column($second['data'], 'id')), 'no row on both pages');
    }

    // ── the migration ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_migration_builds_the_table_and_the_two_columns_is_a_no_op_on_a_second_run_and_reverses(): void
    {
        $migration = require base_path('database/migrations/2027_02_03_110000_add_candidate_assessment_competency_scores.php');

        $this->assertTrue(Schema::hasTable('talent_candidate_competency_scores'));
        $this->assertTrue(Schema::hasColumns('talent_candidate_assessments', ['fit_percent', 'strategy']));
        foreach (['id', 'sub_institute_id', 'candidate_assessment_id', 'application_id', 'jobrole_id', 'competency_id', 'competency_name', 'required_level', 'is_mandatory', 'score_percent', 'level', 'measured_items', 'created_at', 'updated_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('talent_candidate_competency_scores', $column), $column);
        }

        $migration->up();   // a second run changes nothing and does not fail
        $this->assertTrue(Schema::hasTable('talent_candidate_competency_scores'));

        // UNIQUE (candidate_assessment_id, competency_id)
        $row = ['sub_institute_id' => 6, 'candidate_assessment_id' => 1, 'application_id' => 1, 'competency_id' => 9, 'competency_name' => 'X', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW];
        DB::table('talent_candidate_competency_scores')->insert($row);
        try {
            DB::table('talent_candidate_competency_scores')->insert($row);
            $this->fail('one row per sitting and competency');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $migration->down();
        $this->assertFalse(Schema::hasTable('talent_candidate_competency_scores'));
        $this->assertFalse(Schema::hasColumn('talent_candidate_assessments', 'fit_percent'));
        $this->assertFalse(Schema::hasColumn('talent_candidate_assessments', 'strategy'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('talent_candidate_competency_scores'));
        $this->assertTrue(Schema::hasColumns('talent_candidate_assessments', ['fit_percent', 'strategy']));
    }

    public function test_a_host_that_has_not_run_the_migration_still_decides_a_paper_and_answers_the_screens(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5], 57, 'competency');
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);
        require_once base_path('database/migrations/2027_02_03_110000_add_candidate_assessment_competency_scores.php');
        (require base_path('database/migrations/2027_02_03_110000_add_candidate_assessment_competency_scores.php'))->down();

        // the hiring decision is made as ever, with nowhere to keep the competency result
        $decision = $this->sittingService()->finaliseAndShortlist(DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->first(), self::HS_T, null);
        $this->assertTrue($decision['qualified']);
        $this->assertSame('graded', DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->value('status'));

        [$listStatus, $list] = $this->asPerson($this->recruiter, '/api/talent/assessment/candidates');
        $this->assertSame(200, $listStatus);
        $this->assertNull($list['data'][0]['fit_percent']);
        $this->assertNull($list['data'][0]['strategy']);

        [$resultStatus, $result] = $this->asPerson($this->recruiter, '/api/talent/applications/' . $s['application'] . '/assessment');
        $this->assertSame(200, $resultStatus);
        $this->assertSame([], $result['data']['competencies']);
        $this->assertNull($result['data']['fit_percent']);

        // inviting again on such a host does not fail either
        $again = $this->sittingService()->mint($s['application'], 1, null, self::HS_T, 11, 57, 'competency');
        $this->assertSame($s['sitting'], $again['id']);
    }
}

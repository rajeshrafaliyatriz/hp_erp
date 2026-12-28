<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\CandidateComposite;
use App\Services\Talent\CandidatePack;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsTalentRankingWorld;
use Tests\TestCase;

/**
 * THE COMPOSITE OF A CANDIDATE'S TESTS (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7a), every figure worked out by hand.
 *
 *   composite = SUM(percent x frozen weight) / SUM(weight) over the CURRENT, DECIDED sittings; a test that is not decided is listed with a reason and never imputed or re-weighted away;
 *   `complete` is true only when every active test of the role's plan is decided; nothing decided is NULL (never 0); the interviewer's pack carries none of it.
 *
 * The pure rule (`CandidateComposite::of`) is proved on rounds written by hand; the plan's names (`planOf`) and the HR pack's `composite` key are proved against the real tables.
 */
class CandidateCompositeTest extends TestCase
{
    use BuildsTalentRankingWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRoundsWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /**
     * A round of the HR pack's shape, decided unless said otherwise.
     *
     * @return array<string, mixed>
     */
    private function round(int $no, string $name, ?float $percent, float $weight = 1.0, string $band = 'meets', string $state = 'graded', int $awaiting = 0): array
    {
        return ['round_no' => $no, 'name' => $name, 'state' => $state, 'band' => $band, 'qualified' => $band === 'pending' ? null : ! in_array($band, ['below', 'borderline'], true), 'percent' => $percent, 'weight' => $weight, 'awaiting' => $awaiting];
    }

    /** @return list<array{round_no: int, name: string}> */
    private function plan(string ...$names): array
    {
        $plan = [];
        foreach (array_values($names) as $i => $name) {
            $plan[] = ['round_no' => $i + 1, 'name' => $name];
        }

        return $plan;
    }

    // ── the formula on 0, 1, 2 and 3 decided rounds ───────────────────────────────────────────────────────────────────────────────

    public function test_nothing_decided_is_no_composite_never_zero(): void
    {
        $none = CandidateComposite::of([], []);

        $this->assertNull($none['percent']);
        $this->assertFalse($none['complete'], 'no test and no plan: nothing to be complete about');
        $this->assertSame([], $none['parts']);
        $this->assertSame([], $none['missing']);
        $this->assertSame('No test has a result yet, so there is no composite.', $none['formula']);

        // a plan with a test the candidate was never sent: listed, still no figure
        $planned = CandidateComposite::of([], $this->plan('Aptitude'));
        $this->assertNull($planned['percent']);
        $this->assertFalse($planned['complete']);
        $this->assertSame([['round_no' => 1, 'name' => 'Aptitude', 'reason' => 'not_sent']], $planned['missing']);
    }

    public function test_one_decided_round_is_its_own_percent(): void
    {
        $one = CandidateComposite::of([$this->round(1, 'Aptitude', 80.0)], $this->plan('Aptitude'));

        $this->assertSame(80.0, $one['percent']);
        $this->assertTrue($one['complete']);
        $this->assertSame([['round_no' => 1, 'name' => 'Aptitude', 'percent' => 80.0, 'weight' => 1.0]], $one['parts']);
        $this->assertSame([], $one['missing']);
        $this->assertSame('(Aptitude 80% x 1) / 1 = 80%', $one['formula']);
    }

    public function test_two_decided_rounds_are_the_weighted_mean_and_the_formula_is_the_one_of_the_brief(): void
    {
        // (80 x 1 + 100 x 2) / 3 = 93.333...
        $two = CandidateComposite::of([$this->round(1, 'Aptitude', 80.0, 1.0), $this->round(2, 'Reasoning', 100.0, 2.0, 'strong')], $this->plan('Aptitude', 'Reasoning'));

        $this->assertSame(93.33, $two['percent'], 'two decimals');
        $this->assertTrue($two['complete']);
        $this->assertSame('(Aptitude 80% x 1 + Reasoning 100% x 2) / 3 = 93.3%', $two['formula'], 'one decimal in the words');
        $this->assertSame([1, 2], array_column($two['parts'], 'round_no'));
    }

    public function test_three_decided_rounds_with_a_weight_of_zero_one_and_a_fraction(): void
    {
        // A counts for nothing (weight 0), B 80 x 1, C 60 x 0.5: (80 + 30) / 1.5 = 73.333...
        $three = CandidateComposite::of([
            $this->round(1, 'Typing', 50.0, 0.0),
            $this->round(2, 'Aptitude', 80.0, 1.0),
            $this->round(3, 'Reasoning', 60.0, 0.5, 'borderline'),
        ], $this->plan('Typing', 'Aptitude', 'Reasoning'));

        $this->assertSame(73.33, $three['percent']);
        $this->assertTrue($three['complete']);
        $this->assertSame('(Typing 50% x 0 + Aptitude 80% x 1 + Reasoning 60% x 0.5) / 1.5 = 73.3%', $three['formula']);
        $this->assertSame(0.0, $three['parts'][0]['weight'], 'a part of weight 0 is listed (it was decided) and contributes nothing');
    }

    public function test_a_fraction_of_a_percent_is_shown_with_one_decimal_in_the_words_and_two_in_the_figure(): void
    {
        // (72.25 x 1 + 90.5 x 1) / 2 = 81.375 -> 81.38 (figure), 81.4 (words); 72.25 -> 72.3 and 90.5 stay readable
        $mixed = CandidateComposite::of([$this->round(1, 'A', 72.25), $this->round(2, 'B', 90.5, 1.0, 'strong')], $this->plan('A', 'B'));

        $this->assertSame(81.38, $mixed['percent']);
        $this->assertSame('(A 72.3% x 1 + B 90.5% x 1) / 2 = 81.4%', $mixed['formula']);
    }

    public function test_when_every_weight_is_zero_there_is_no_composite_but_the_tests_are_still_decided(): void
    {
        $zero = CandidateComposite::of([$this->round(1, 'Typing', 90.0, 0.0, 'strong')], $this->plan('Typing'));

        $this->assertNull($zero['percent'], 'null, never 0');
        $this->assertTrue($zero['complete'], 'every test is decided');
        $this->assertSame('Every test with a result counts for 0, so there is no composite.', $zero['formula']);
    }

    public function test_a_negative_weight_counts_as_zero_and_a_missing_one_as_one(): void
    {
        $odd = CandidateComposite::of([
            ['round_no' => 1, 'name' => 'A', 'state' => 'graded', 'band' => 'meets', 'qualified' => true, 'percent' => 50.0, 'weight' => -3],
            ['round_no' => 2, 'name' => 'B', 'state' => 'graded', 'band' => 'meets', 'qualified' => true, 'percent' => 70.0],
        ], $this->plan('A', 'B'));

        $this->assertSame(70.0, $odd['percent']);
        $this->assertSame('(A 50% x 0 + B 70% x 1) / 1 = 70%', $odd['formula']);
    }

    // ── a test that is not decided is listed, never imputed, never re-weighted away ─────────────────────────────────────────────────

    public function test_a_missing_test_is_listed_with_its_reason_and_is_never_counted_as_zero_or_guessed(): void
    {
        $plan = $this->plan('Aptitude', 'Reasoning', 'Typing');
        $rounds = [
            $this->round(1, 'Aptitude', 80.0),
            $this->round(2, 'Reasoning', null, 1.0, 'pending', 'started'),
            // Typing (3) was never sent: no round at all
        ];

        $composite = CandidateComposite::of($rounds, $plan);

        $this->assertSame(80.0, $composite['percent'], 'the one decided test, not 40 (a zero for Reasoning) and not a guess for either');
        $this->assertFalse($composite['complete']);
        $this->assertSame([
            ['round_no' => 2, 'name' => 'Reasoning', 'reason' => 'in_progress'],
            ['round_no' => 3, 'name' => 'Typing', 'reason' => 'not_sent'],
        ], $composite['missing']);
        $this->assertSame('(Aptitude 80% x 1) / 1 = 80%', $composite['formula'], 'the words name the tests that count and only those');

        // the same candidate once the second test is decided: only then does it change, and Typing is still waited for
        $later = CandidateComposite::of([$rounds[0], $this->round(2, 'Reasoning', 40.0, 3.0, 'below')], $plan);
        $this->assertSame(50.0, $later['percent'], '(80 x 1 + 40 x 3) / 4');
        $this->assertFalse($later['complete']);
        $this->assertSame([3], array_column($later['missing'], 'round_no'));
    }

    public function test_every_reason_a_test_can_be_missing(): void
    {
        $this->assertSame(['not_sent', 'in_progress', 'awaiting_marks', 'no_result'], CandidateComposite::REASONS);

        $cases = [
            'invited' => [$this->round(1, 'T', null, 1.0, 'pending', 'invited'), 'in_progress'],
            'started' => [$this->round(1, 'T', null, 1.0, 'pending', 'started'), 'in_progress'],
            'submitted, an answer waits for a person' => [$this->round(1, 'T', 40.0, 1.0, 'pending', 'submitted', 2), 'awaiting_marks'],
            'submitted, nothing waits (no pass mark to decide on)' => [$this->round(1, 'T', 40.0, 1.0, 'pending', 'submitted', 0), 'no_result'],
            'graded but nothing decided' => [$this->round(1, 'T', 40.0, 1.0, 'pending', 'graded', 0), 'no_result'],
        ];

        foreach ($cases as $what => [$round, $reason]) {
            $composite = CandidateComposite::of([$round], $this->plan('T'));

            $this->assertNull($composite['percent'], $what);
            $this->assertSame([['round_no' => 1, 'name' => 'T', 'reason' => $reason]], $composite['missing'], $what);
            $this->assertFalse($composite['complete'], $what);
        }

        // a percent that is only a partial total (a paper waiting for a mark) is never a part
        $this->assertSame([], CandidateComposite::of([$this->round(1, 'T', 40.0, 1.0, 'pending', 'submitted', 2)], [])['parts']);
    }

    public function test_a_failed_test_is_decided_so_the_composite_is_complete_and_counts_it(): void
    {
        $failed = CandidateComposite::of([$this->round(1, 'Aptitude', 90.0, 1.0, 'strong'), $this->round(2, 'Reasoning', 20.0, 1.0, 'below')], $this->plan('Aptitude', 'Reasoning'));

        $this->assertTrue($failed['complete'], 'a test that was failed is a test that was decided');
        $this->assertSame(55.0, $failed['percent']);
    }

    public function test_complete_needs_every_test_of_the_plan_decided(): void
    {
        $plan = $this->plan('Aptitude', 'Reasoning');

        $this->assertFalse(CandidateComposite::of([$this->round(1, 'Aptitude', 80.0)], $plan)['complete'], 'Test 2 was never sent');
        $this->assertFalse(CandidateComposite::of([$this->round(2, 'Reasoning', 80.0)], $plan)['complete'], 'Test 1 is not there');
        $this->assertTrue(CandidateComposite::of([$this->round(2, 'Reasoning', 80.0), $this->round(1, 'Aptitude', 70.0)], $plan)['complete'], 'in any order');
    }

    public function test_a_role_with_no_plan_waits_for_every_test_the_candidate_sat(): void
    {
        $this->assertFalse(CandidateComposite::of([], [])['complete']);
        $this->assertTrue(CandidateComposite::of([$this->round(1, 'Aptitude', 80.0)], [])['complete']);
        $this->assertFalse(CandidateComposite::of([$this->round(1, 'Aptitude', 80.0), $this->round(2, 'Reasoning', null, 1.0, 'pending', 'started')], [])['complete']);
    }

    public function test_a_test_the_plan_no_longer_has_still_counts_when_decided_and_never_blocks_when_not(): void
    {
        $plan = $this->plan('Aptitude');

        // Reasoning (2) was sat and decided, then taken out of the plan: it is a decided sitting, so it counts
        $counted = CandidateComposite::of([$this->round(1, 'Aptitude', 80.0), $this->round(2, 'Reasoning', 60.0)], $plan);
        $this->assertSame(70.0, $counted['percent']);
        $this->assertTrue($counted['complete']);

        // ...and one that was not finished is not what the plan waits for
        $open = CandidateComposite::of([$this->round(1, 'Aptitude', 80.0), $this->round(2, 'Reasoning', null, 1.0, 'pending', 'invited')], $plan);
        $this->assertSame(80.0, $open['percent']);
        $this->assertTrue($open['complete']);
        $this->assertSame([], $open['missing']);
    }

    public function test_a_long_test_name_is_cut_in_the_words_only(): void
    {
        $long = str_repeat('Quantitative reasoning ', 4);
        $composite = CandidateComposite::of([$this->round(1, trim($long), 80.0)], []);

        $this->assertStringContainsString('…', $composite['formula']);
        $this->assertSame(trim($long), $composite['parts'][0]['name'], 'the part keeps the whole name');
    }

    // ── the plan, and the HR pack's key ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_plan_is_the_active_tests_of_the_role_in_order_with_the_words_a_screen_calls_them(): void
    {
        $this->rankTest(2, 'Reasoning', 2.0, 70.0);
        $this->rankTest(1, 'Aptitude', 1.0, 60.0);
        $paused = $this->rankTest(3, 'Paused one');
        DB::table('talent_assessment_blueprints')->where('id', $paused)->update(['is_active' => 0]);
        $gone = $this->rankTest(4, 'Removed one');
        DB::table('talent_assessment_blueprints')->where('id', $gone)->update(['deleted_at' => self::HS_NOW]);
        $this->rankTest(1, 'Other organisation', 1.0, 60.0, [], self::R_OTHER, self::HS_T2);

        $plan = CandidateComposite::planOf(self::R_ACCOUNTANT, self::HS_T);

        $this->assertSame([1, 2], array_column($plan, 'round_no'));
        $this->assertSame(['Aptitude', 'Reasoning'], array_column($plan, 'name'));
        $this->assertSame([1.0, 2.0], array_column($plan, 'weight'));
        $this->assertSame([60.0, 70.0], array_column($plan, 'pass_percent'));
        $this->assertSame([], CandidateComposite::planOf(self::R_GHOST, self::HS_T), 'a role with no test has no plan');
        $this->assertSame([], CandidateComposite::planOf(null, self::HS_T));
        $this->assertSame([], CandidateComposite::planOf(self::R_ACCOUNTANT, self::HS_T2), 'another organisation\'s plan is its own');
    }

    public function test_an_unnamed_test_is_called_by_its_paper_and_then_by_its_number(): void
    {
        $withPaper = $this->rankTest(1, 'x');
        $bare = $this->rankTest(2, 'x');
        DB::table('talent_assessment_blueprints')->whereIn('id', [$withPaper, $bare])->update(['title' => null]);
        $this->roundPaper($withPaper);
        DB::table('competency_assessment_test')->where('id', DB::table('talent_assessment_blueprints')->where('id', $withPaper)->value('paper_test_id'))->update(['title' => 'Written paper']);

        $this->assertSame(['Written paper', 'Test 2'], array_column(CandidateComposite::planOf(self::R_ACCOUNTANT, self::HS_T), 'name'));
    }

    public function test_the_hr_pack_carries_the_composite_and_the_interviewers_pack_carries_none_of_it(): void
    {
        $aptitude = $this->rankTest(1, 'Aptitude', 1.0, 60.0);
        $reasoning = $this->rankTest(2, 'Reasoning', 2.0, 60.0);
        $posting = $this->rankPosting();
        $application = $this->rankApplication($posting, 'Meera');
        $this->rankSitting($application, $aptitude, 80.0);
        $this->rankSitting($application, $reasoning, 100.0);

        $hr = app(CandidatePack::class)->for($application, self::HS_T, CandidatePack::HR);
        $interviewer = app(CandidatePack::class)->for($application, self::HS_T, CandidatePack::INTERVIEWER);

        $this->assertSame(['rounds_total', 'complete', 'rounds', 'composite'], array_keys($hr['assessment']));
        $this->assertSame(93.33, $hr['assessment']['composite']['percent']);
        $this->assertTrue($hr['assessment']['composite']['complete']);
        $this->assertSame('(Aptitude 80% x 1 + Reasoning 100% x 2) / 3 = 93.3%', $hr['assessment']['composite']['formula']);
        $this->assertSame([], $hr['assessment']['composite']['missing']);

        // the interviewer's pack is exactly what it was: three keys, and no word of the composite anywhere in it (a sentinel scan over the whole JSON)
        $this->assertSame(['rounds_total', 'complete', 'rounds'], array_keys($interviewer['assessment']));
        $this->assertSame(['round_no', 'name', 'kind', 'state', 'band', 'competencies', 'probes'], array_keys($interviewer['assessment']['rounds'][0]));
        $json = (string) json_encode($interviewer);
        foreach (['composite', 'formula', '"parts"', '"missing"', '"rank"', '"percent"', '"weight"', '93.3', '93.33'] as $never) {
            $this->assertStringNotContainsString($never, $json, 'the interviewer never sees ' . $never);
        }
        $this->assertStringContainsString('"band":"strong"', $json, 'the scan is not empty: what an interviewer may see is there');
    }

    public function test_an_hr_pack_with_no_test_has_a_composite_that_says_so(): void
    {
        $posting = $this->rankPosting('Clerk', self::HS_T, self::R_GHOST);
        $application = $this->rankApplication($posting, 'Nobody');

        $composite = app(CandidatePack::class)->for($application, self::HS_T, CandidatePack::HR)['assessment']['composite'];

        $this->assertSame(['percent' => null, 'complete' => false, 'parts' => [], 'missing' => [], 'formula' => 'No test has a result yet, so there is no composite.'], $composite);
    }

    public function test_a_retake_replaces_the_attempt_and_the_old_one_is_ignored(): void
    {
        $aptitude = $this->rankTest(1, 'Aptitude', 1.0, 60.0);
        $posting = $this->rankPosting();
        $application = $this->rankApplication($posting, 'Retaker');
        $first = $this->rankSitting($application, $aptitude, 20.0);
        DB::table('talent_candidate_assessments')->where('id', $first)->update(['superseded_at' => self::HS_NOW]);
        $this->rankSitting($application, $aptitude, 90.0, ['attempt_no' => 2]);

        $composite = app(CandidatePack::class)->for($application, self::HS_T, CandidatePack::HR)['assessment']['composite'];

        $this->assertSame(90.0, $composite['percent'], 'the 20 percent attempt was replaced by a retake and counts for nothing');
        $this->assertCount(1, $composite['parts']);
    }

    public function test_the_weight_is_the_one_frozen_on_the_sitting_not_the_templates_today(): void
    {
        $aptitude = $this->rankTest(1, 'Aptitude', 1.0, 60.0);
        $reasoning = $this->rankTest(2, 'Reasoning', 1.0, 60.0);
        $posting = $this->rankPosting();
        $application = $this->rankApplication($posting, 'Frozen');
        $this->rankSitting($application, $aptitude, 80.0);
        $this->rankSitting($application, $reasoning, 40.0);

        // HR changes the template's weight AFTER the candidates sat: the sittings keep what they were held to
        DB::table('talent_assessment_blueprints')->where('id', $reasoning)->update(['weight' => 9]);

        $composite = app(CandidatePack::class)->for($application, self::HS_T, CandidatePack::HR)['assessment']['composite'];

        $this->assertSame(60.0, $composite['percent'], '(80 x 1 + 40 x 1) / 2, not (80 + 360) / 10');
    }
}

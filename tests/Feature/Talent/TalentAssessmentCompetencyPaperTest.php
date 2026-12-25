<?php

namespace Tests\Feature\Talent;

use App\Services\Competency\TenantJobRoles;
use App\Services\DeepSeekService;
use App\Services\Talent\RecruitmentAssessmentGenerator;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\BuildsTalentAssessmentWorld;
use Tests\TestCase;

/**
 * The paper a candidate sits (Talent round 2, 25 Dec 2026): written from the role's OWN competencies when it has them, from the skills catalogue otherwise, decided on the day of the invitation.
 *
 * No network: the one call to the model (`askModel`) is replaced by a function that answers from the PLAN the prompt carries, so every number below is worked out by hand. The Accountant
 * (see BuildsTalentAssessmentWorld) has General Ledger (mandatory, required level 4, items 601 and 602) and Financial Reporting (level 3, item 603); the Clerk has only a catalogue link; the
 * Ghost has neither.
 */
class TalentAssessmentCompetencyPaperTest extends TestCase
{
    use BuildsTalentAssessmentWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAssessmentWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** @param callable(array<int, array{role:string, content:string}>): array<string, mixed> $respond */
    private function generator(callable $respond): RecruitmentAssessmentGenerator
    {
        $ai = new class extends DeepSeekService {
            public function __construct()
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }
        };

        return new class($ai, $respond) extends RecruitmentAssessmentGenerator {
            /** @var list<array<int, array{role:string, content:string}>> */
            public array $asked = [];

            public function __construct(DeepSeekService $ai, private $respond)
            {
                parent::__construct($ai);
            }

            protected function askModel(array $messages, int $tenantId, ?int $actorId): array
            {
                $this->asked[] = $messages;

                return ($this->respond)($messages);
            }
        };
    }

    private function blueprint(int $role, array $over = []): object
    {
        return (object) ($over + [
            'id' => 1, 'jobrole_id' => $role, 'title' => 'Hiring exam', 'test_types' => 'domain_knowledge,aptitude',
            'question_count' => 4, 'total_marks' => 20, 'qualification_marks' => 10, 'time_limit_minutes' => 30,
        ]);
    }

    /** @return list<array<string, mixed>> the PLAN the competency prompt carries */
    private function planOf(array $messages): array
    {
        $this->assertSame(1, preg_match('/PLAN \(JSON\)\n(.*)\n\nWrite the assessment now/s', $messages[1]['content'], $m), 'the prompt carries the plan as JSON');

        return json_decode($m[1], true);
    }

    /** One multiple-choice question per entry of the plan, worth $marks each. */
    private function onePerSlot(int $marks): callable
    {
        return fn (array $messages) => ['questions' => array_map(fn (array $slot) => [
            'kasba_item_id' => $slot['kasba_item_id'], 'format' => 'mcq', 'question_text' => 'About ' . $slot['item'],
            'options' => ['A', 'B', 'C', 'D'], 'correct_option' => 'B', 'max_score' => $marks,
        ], $this->planOf($messages))];
    }

    // ── the competency strategy ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_role_with_competencies_gets_a_paper_in_which_every_question_cites_one_of_its_items(): void
    {
        $generator = $this->generator($this->onePerSlot(5));

        $made = $generator->generateForBlueprint($this->blueprint(self::R_ACCOUNTANT), self::HS_T, 11);

        $this->assertSame('competency', $made['strategy']);
        $this->assertSame(2, $made['competencies']);

        // the plan was made before the model was asked: the mandatory competency first, then round the table
        $plan = $this->planOf($generator->asked[0]);
        $this->assertSame([self::ITEM_LEDGER_K, self::ITEM_REPORTS_S, self::ITEM_LEDGER_S, self::ITEM_REPORTS_S], array_column($plan, 'kasba_item_id'));
        $this->assertSame([4, 3, 4, 3], array_column($plan, 'required_level'));
        $this->assertSame([true, false, true, false], array_column($plan, 'mandatory'));

        $test = DB::table('competency_assessment_test')->where('id', $made['test_id'])->first();
        $this->assertSame('recruitment', $test->scope_type, 'a hiring paper stays a hiring paper');
        $this->assertSame('published', $test->status);
        $this->assertSame(self::R_ACCOUNTANT, (int) $test->jobrole_id);
        $this->assertSame(30, (int) $test->time_limit_minutes);

        $questions = DB::table('competency_assessment_question')->where('test_id', $made['test_id'])->orderBy('sort_order')->get();
        $this->assertCount(4, $questions);
        $this->assertSame([self::ITEM_LEDGER_K, self::ITEM_REPORTS_S, self::ITEM_LEDGER_S, self::ITEM_REPORTS_S], $questions->pluck('kasba_item_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(20, (int) $questions->sum('max_score'), 'the mark budget is the contract');

        // THE CITATION, frozen on each question: the item, its type, the competency and the level the role required
        $first = $questions[0];
        $this->assertSame('Double-entry rules', $first->cited_item_label);
        $this->assertSame('knowledge', $first->cited_kasba_type);
        $this->assertSame(self::C_LEDGER, (int) $first->cited_competency_id);
        $this->assertSame('General Ledger', $first->cited_competency_name);
        $this->assertSame(4, (int) $first->cited_required_proficiency);
        $this->assertSame('Accountant', $first->cited_jobrole);
        $this->assertSame(3, (int) $questions[1]->cited_required_proficiency);
    }

    public function test_the_default_entry_point_still_hands_back_just_the_test_id(): void
    {
        $id = $this->generator($this->onePerSlot(5))->generate($this->blueprint(self::R_ACCOUNTANT), self::HS_T, 11);

        $this->assertSame(1, DB::table('competency_assessment_test')->where('id', $id)->count());
    }

    public function test_with_n_competencies_and_at_least_n_questions_none_is_left_out_and_with_fewer_the_mandatory_one_comes_first(): void
    {
        $items = TenantJobRoles::usableItems(self::HS_T, self::R_ACCOUNTANT);
        $generator = $this->generator($this->onePerSlot(5));

        $competencyOf = fn (array $slots) => array_map(fn (int $id) => (int) $items->firstWhere('id', $id)->competency_id, $slots);

        $this->assertSame([self::C_LEDGER], $competencyOf($generator->planSlots($items, 1)), 'one question: the mandatory competency, not the alphabetical one');
        $this->assertEqualsCanonicalizing([self::C_LEDGER, self::C_REPORTS], array_unique($competencyOf($generator->planSlots($items, 2))), 'two questions, two competencies: both covered');
        $this->assertCount(7, $generator->planSlots($items, 7), 'more questions than items: asked again from the first item, never short');
        $this->assertSame([self::ITEM_LEDGER_K, self::ITEM_REPORTS_S, self::ITEM_LEDGER_S, self::ITEM_REPORTS_S, self::ITEM_LEDGER_K, self::ITEM_REPORTS_S, self::ITEM_LEDGER_S], $generator->planSlots($items, 7));

        // a higher bar goes before a lower one when neither is mandatory
        DB::table('jobrole_competency_map')->where('jobrole_id', self::R_ACCOUNTANT)->update(['is_mandatory' => 0]);
        DB::table('jobrole_competency_map')->where('competency_id', self::C_REPORTS)->update(['required_proficiency' => 5]);
        $items = TenantJobRoles::usableItems(self::HS_T, self::R_ACCOUNTANT);
        $this->assertSame([self::C_REPORTS], $competencyOf($generator->planSlots($items, 1)));
    }

    public function test_a_question_naming_an_item_the_role_does_not_have_is_dropped_and_the_marks_still_add_up(): void
    {
        $generator = $this->generator(function (array $messages) {
            $paper = ($this->onePerSlot(5))($messages);
            $paper['questions'][1]['kasba_item_id'] = 999999;              // invented
            $paper['questions'][2]['kasba_item_id'] = self::ITEM_LEDGER_S;
            $paper['questions'][] = [...$paper['questions'][0], 'format' => 'essay'];   // a format the engine cannot mark
            $paper['questions'][] = ['kasba_item_id' => self::ITEM_LEDGER_K, 'format' => 'mcq', 'question_text' => 'Broken', 'options' => ['A', 'B'], 'correct_option' => 'Z', 'max_score' => 5];

            return $paper;
        });

        $made = $generator->generateForBlueprint($this->blueprint(self::R_ACCOUNTANT), self::HS_T, 11);

        $questions = DB::table('competency_assessment_question')->where('test_id', $made['test_id'])->get();
        $this->assertCount(3, $questions, 'the invented id, the unmarkable format and the broken multiple choice are not stored');
        $this->assertNotContains(999999, $questions->pluck('kasba_item_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(20, (int) $questions->sum('max_score'), 'the shortfall is absorbed so the pass mark still means what HR set');
    }

    public function test_a_model_that_cites_nothing_real_saves_nothing(): void
    {
        $generator = $this->generator(fn () => ['questions' => [['kasba_item_id' => 424242, 'format' => 'mcq', 'question_text' => 'x', 'options' => ['A', 'B'], 'correct_option' => 'A', 'max_score' => 20]]]);

        try {
            $generator->generateForBlueprint($this->blueprint(self::R_ACCOUNTANT), self::HS_T, 11);
            $this->fail('a paper with no usable question must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Nothing was saved', $e->getMessage());
        }

        $this->assertSame(0, DB::table('competency_assessment_test')->count());
    }

    // ── the catalogue strategy, unchanged, and never blocked by the other ───────────────────────────────────────────────────────

    public function test_a_role_with_no_competencies_but_a_catalogue_link_is_written_from_the_catalogue_as_before(): void
    {
        $generator = $this->generator(fn () => ['questions' => [
            ['format' => 'mcq', 'question_text' => 'Which is a posting?', 'options' => ['Debit', 'Cheque'], 'correct_option' => 'Debit', 'max_score' => 10],
            ['format' => 'short_answer', 'question_text' => 'Describe filing.', 'model_answer' => 'By date', 'max_score' => 10],
        ]]);

        $made = $generator->generateForBlueprint($this->blueprint(self::R_CLERK, ['question_count' => 2]), self::HS_T, 11);

        $this->assertSame('catalogue', $made['strategy']);
        $this->assertSame(0, $made['competencies']);
        $this->assertStringContainsString('Data entry', $generator->asked[0][1]['content'], 'the catalogue skills are the source material');
        $this->assertStringNotContainsString('PLAN (JSON)', $generator->asked[0][1]['content']);

        $questions = DB::table('competency_assessment_question')->where('test_id', $made['test_id'])->get();
        $this->assertCount(2, $questions);
        $this->assertSame([null, null], $questions->pluck('kasba_item_id')->all(), 'a catalogue question cites no competency item');
        $this->assertSame([null, null], $questions->pluck('cited_competency_id')->all());
        $this->assertSame(['Clerk', 'Clerk'], $questions->pluck('cited_jobrole')->all());
        $this->assertSame(20, (int) $questions->sum('max_score'));
    }

    public function test_a_role_with_neither_is_refused_in_words_that_say_what_to_do(): void
    {
        $generator = $this->generator(fn () => ['questions' => []]);

        try {
            $generator->generateForBlueprint($this->blueprint(self::R_GHOST), self::HS_T, 11);
            $this->fail('a role with no source material cannot be written for');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Role Requirements', $e->getMessage());
            $this->assertStringContainsString('Capability Library', $e->getMessage());
        }

        $this->assertSame([], $generator->asked, 'the model was never asked');
    }

    public function test_the_strategy_follows_what_the_map_holds_on_the_day(): void
    {
        $generator = $this->generator(function (array $messages) {
            return str_contains($messages[1]['content'], 'PLAN (JSON)')
                ? ($this->onePerSlot(5))($messages)
                : ['questions' => [['format' => 'short_answer', 'question_text' => 'Q', 'model_answer' => 'A', 'max_score' => 20]]];
        });
        // give the Accountant a catalogue link too, so both strategies are open to it
        DB::table('s_user_jobrole')->where('id', self::R_ACCOUNTANT)->update(['catalogue_jobrole_id' => 7001]);

        $this->assertSame('competency', $generator->generateForBlueprint($this->blueprint(self::R_ACCOUNTANT), self::HS_T, 11)['strategy']);

        DB::table('jobrole_competency_map')->where('jobrole_id', self::R_ACCOUNTANT)->delete();
        $this->assertSame('catalogue', $generator->generateForBlueprint($this->blueprint(self::R_ACCOUNTANT, ['question_count' => 1]), self::HS_T, 11)['strategy'], 'the map was emptied between two invitations');
    }
}

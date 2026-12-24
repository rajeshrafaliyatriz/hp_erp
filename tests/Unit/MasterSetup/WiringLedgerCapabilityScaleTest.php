<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\CapabilityScaleArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Api\Competency\AiAssessmentController;
use App\Http\Controllers\Api\Competency\AssessmentReviewController;
use App\Services\Competency\AssessmentScoringService;
use App\Services\Competency\CapabilityScale;
use App\Services\Competency\EvidenceRules;
use App\Services\Competency\EvidenceSettings;
use App\Services\Lms\CourseQuizGenerator;
use App\Services\Lms\QuizScoringService;
use App\Services\DeepSeekService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\BuildsEvidenceWorld;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Capability scale and scoring (the twin of `WiringLedgerTest` and `WiringLedgerProbationNoticeTest`).
 *
 * Each setting names the `Class::method` list that obeys it. This test takes each setting, sets it to two different values (through the area's own cleaning, so both are values a
 * person could really save), SAVES each as the organisation's version, and asks EVERY reader the setting names the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite): the pure function, the lookup, the proposals a test result makes, the rule behind an automatic level, the
 * per-item level and the course statistic of a quiz, the numbers the two controllers publish, the generator's bands and the hand-written test that is refused when it asks too little.
 * One reader is reached sideways: `AssessmentScoringService::finalise` reads `information_schema` for its review-cycle feed, which sqlite does not have, so the proposals it makes are
 * observed through `buildProposals`, the method it calls for them (`test_finalise_makes_its_proposals_through_build_proposals` pins that).
 */
class WiringLedgerCapabilityScaleTest extends TestCase
{
    use BuildsEvidenceWorld;

    /** The organisation under test: the sentinel the evidence world uses for its tables. */
    public const T = 7701;

    private const LEARNER = 63;

    private const COURSE = 100;

    private const ROLE = 4342;

    /** A day long before any test run, so the saved version is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    private CapabilityScaleArea $area;

    private PolicyStore $store;

    private CapabilityScale $scale;

    private AssessmentScoringService $scoring;

    private int $paper;

    private int $item;

    /** @var list<int> the two items of competency 442, which the hand-written test is about */
    private array $authorItems;

    private int $attemptNo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildLmsWorld(true);
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        $this->buildAssessmentWorld();

        // the evidence rule in proposal mode: a decision names the level it would suggest and writes nothing
        $this->app->instance(EvidenceSettings::class, EvidenceSettings::fixed(['evidence_mode' => 'proposal']));

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return [];
            }
        };
        $this->area = new CapabilityScaleArea();
        $this->store = new PolicyStore();
        $this->scale = new CapabilityScale(new Resolver($this->store, $facts));
        $this->scoring = app(AssessmentScoringService::class);

        [$this->item] = $this->evCompetency(5, 'Secure coding', [1], self::T);
        $this->authorItems = $this->evCompetency(442, 'Back-End Design', [1, 1], self::T);
        $this->lmsCourse(self::COURSE, self::T, 2, ['passing_score' => 30]);
        [$this->paper] = $this->lmsPaper(self::COURSE, self::T);
        $this->lmsMap(self::COURSE, 5, 4, self::T);
        DB::table('s_user_jobrole')->insert(['id' => self::ROLE, 'sub_institute_id' => self::T, 'jobrole' => 'Full Stack Developer']);
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::T, 'jobrole_id' => self::ROLE, 'competency_id' => 442, 'required_proficiency' => 3]);
    }

    /** The competency assessment tables (test, attempt, question, response), the people and the job-role tables the controllers read; one superset of the columns the readers touch. */
    private function buildAssessmentWorld(): void
    {
        Schema::create('competency_assessment_test', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('scope_type')->default('jobrole');
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('title', 191)->nullable();
            $t->unsignedInteger('time_limit_minutes')->nullable();
            $t->decimal('pass_percent', 5, 2)->nullable();
            $t->boolean('is_open')->default(false);
            $t->string('model', 100)->nullable();
            $t->string('status')->default('draft');
            $t->unsignedBigInteger('generated_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_assessment_attempt', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('test_id');
            $t->unsignedBigInteger('user_id');
            $t->string('subject_type')->default('employee');
            $t->timestamp('started_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->decimal('total_score', 8, 2)->nullable();
            $t->decimal('max_score', 8, 2)->nullable();
            $t->decimal('percent', 5, 2)->nullable();
            $t->unsignedSmallInteger('awaiting_review')->default(0);
            $t->string('status')->default('submitted');
            $t->timestamps();
        });
        Schema::create('competency_assessment_question', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('test_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('cited_item_label')->nullable();
            $t->string('cited_kasba_type')->nullable();
            $t->unsignedBigInteger('cited_competency_id')->nullable();
            $t->string('cited_competency_name')->nullable();
            $t->string('cited_jobrole')->nullable();
            $t->unsignedTinyInteger('cited_required_proficiency')->nullable();
            $t->string('format');
            $t->text('question_text');
            $t->text('options')->nullable();
            $t->string('correct_option')->nullable();
            $t->text('model_answer')->nullable();
            $t->decimal('max_score', 5, 2)->default(1);
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->timestamps();
        });
        Schema::create('competency_assessment_response', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('question_id');
            $t->unsignedBigInteger('user_id');
            $t->decimal('score', 5, 2)->nullable();
            $t->string('scored_by')->nullable();
            $t->timestamp('answered_at')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency');
        });

        // MySQL's CONCAT_WS (the review screen's name column) is not in this sqlite: teach it the same behaviour, NULLs skipped
        DB::connection()->getPdo()->sqliteCreateFunction('concat_ws', static fn (?string $separator, ?string ...$parts): string => implode((string) $separator, array_filter($parts, static fn (?string $p): bool => $p !== null)), -1);
    }

    // ── saving a version ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Save the cleaned scale as the organisation's own version (replacing any earlier flip), then check the lookup sees it.
     *
     * @param  array<string, mixed>  $clean
     */
    private function saved(array $clean): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->delete();   // the test's own reset; the application never deletes a version
        $this->store->append(self::T, CapabilityScale::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::LONG_AGO, self::LONG_AGO, null, 1);

        $this->assertSame('organisation', $this->scale->for(self::T)['source'], 'the flipped version is read through the organisation level');
    }

    /**
     * The scale a flip starts from, with the one setting under test set to `$value`, cleaned by the area itself so only values a person could really save are ever used.
     *
     * @return array<string, mixed>
     */
    private function cleanWith(string $key, mixed $value): array
    {
        $payload = ['bands' => [5 => 90, 4 => 75, 3 => 60, 2 => 40], 'min_questions' => 2];
        if ($key === 'min_questions') {
            $payload['min_questions'] = $value;
        } else {
            $payload['bands'][(int) substr($key, 6)] = $value;
        }

        return $this->area->normalise(self::T, $payload);
    }

    // ── the readers, each asked its own question ──────────────────────────────────────────────────────────────────────────────────

    private function viaRatingFor(float $percent): int
    {
        return CapabilityScale::ratingFor($percent, $this->scale->bands(self::T));
    }

    private function viaScoringRatingFor(float $percent): int
    {
        return $this->scoring->ratingFor($percent, self::T);
    }

    private function viaScoreBand(float $percent): int
    {
        return EvidenceRules::scoreBand($percent, $this->scale->bands(self::T));
    }

    /** The proposed level of an item a test result measured with two scored questions adding up to `$percent`: what `finalise` hands to its proposals. */
    private function viaFinalise(float $percent): ?int
    {
        DB::table('competency_assessment_rating_proposal')->delete();
        $attempt = (object) ['id' => 1, 'test_id' => 8, 'user_id' => self::LEARNER, 'subject_type' => 'employee'];
        $answer = (object) ['kasba_item_id' => $this->item, 'score' => $percent / 2, 'max_score' => 50, 'cited_item_label' => 'Secure coding item 1', 'cited_competency_id' => 5];

        (new ReflectionMethod($this->scoring, 'buildProposals'))->invoke($this->scoring, $attempt, collect([$answer, $answer]), self::T);

        $level = DB::table('competency_assessment_rating_proposal')->where('attempt_id', 1)->where('kasba_item_id', $this->item)->value('proposed_rating');

        return $level === null ? null : (int) $level;
    }

    /** How many proposals the automatic rule applies for a passed attempt whose proposal is made from two scored questions. */
    private function viaAutoApply(float $percent): int
    {
        foreach (['competency_assessment_rating_proposal', 'competency_kasba_rating', 'competency_rating_history', 'competency_evidence', 'competency_assessment_attempt', 'competency_assessment_test'] as $table) {
            DB::table($table)->delete();
        }
        DB::table('competency_assessment_test')->insert(['id' => 8, 'sub_institute_id' => self::T, 'pass_percent' => 60]);
        DB::table('competency_assessment_attempt')->insert(['id' => 2, 'sub_institute_id' => self::T, 'test_id' => 8, 'user_id' => self::LEARNER, 'submitted_at' => now(), 'percent' => 80]);
        DB::table('competency_assessment_rating_proposal')->insert([
            'sub_institute_id' => self::T, 'attempt_id' => 2, 'test_id' => 8, 'user_id' => self::LEARNER, 'subject_type' => 'employee', 'source' => 'assessment',
            'kasba_item_id' => $this->item, 'kasba_type' => 'skill', 'item_id' => 1, 'item_label' => 'Secure coding item 1', 'competency_id' => 5, 'questions' => 2,
            'scored_percent' => 80, 'proposed_rating' => 4, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->scoring->autoApplyEligible(2, self::T)['applied'];
    }

    /** The evidence rule for a pass of `$percent` on a level-4 course, marked from `$questions` questions, given the organisation's own numbers: one field of its decision. */
    private function viaRule(float $percent, int $questions, string $field): mixed
    {
        $scale = $this->scale->for(self::T);
        $decision = EvidenceRules::forAssessment(EvidenceSettings::fixed(['evidence_mode' => 'proposal'])->for(self::T), [
            'passed' => true, 'awaiting_review' => 0, 'pass_mark' => 30, 'percent' => $percent, 'questions' => $questions, 'course_level' => 4,
            'min_questions' => $scale['min_questions'], 'bands' => $scale['bands'],
        ]);

        return $decision[$field];
    }

    /** A passed quiz attempt on the level-4 course, run through the real proposal step: one field of the decision it made for the competency. */
    private function viaProposeRatings(float $percent, string $field): mixed
    {
        DB::table('competency_assessment_rating_proposal')->delete();
        $attempt = $this->lmsAttempt(self::LEARNER, self::COURSE, $this->paper, $percent, 30, self::T, ['questions' => 2, 'attempt_no' => ++$this->attemptNo]);

        return app(QuizScoringService::class)->proposeRatings($attempt, self::T, null)['decisions'][5]['decision'][$field];
    }

    /** The course statistic: the level of the course's mean percent. */
    private function viaEffectiveness(float $percent): int
    {
        DB::table('lms_quiz_attempt')->delete();
        $attempt = $this->lmsAttempt(self::LEARNER, self::COURSE, $this->paper, $percent, 30, self::T, ['attempt_no' => ++$this->attemptNo]);
        app(QuizScoringService::class)->recordEffectiveness($attempt, self::T);

        return (int) DB::table('lms_course_competency_effectiveness')->where('course_id', self::COURSE)->where('competency_id', 5)->value('derived_level');
    }

    /** @return array<string, mixed> `data` of the employee's own result: it carries the bands the person is shown */
    private function viaMyResult(): array
    {
        DB::table('competency_assessment_test')->delete();
        DB::table('competency_assessment_attempt')->delete();
        DB::table('competency_assessment_test')->insert(['id' => 8, 'sub_institute_id' => self::T, 'jobrole_id' => self::ROLE, 'title' => 'Scale test', 'pass_percent' => 60, 'scope_type' => 'competency', 'time_limit_minutes' => 30]);
        DB::table('competency_assessment_attempt')->insert([
            'id' => 2, 'sub_institute_id' => self::T, 'test_id' => 8, 'user_id' => self::LEARNER, 'started_at' => '2026-12-10 10:00:00', 'submitted_at' => '2026-12-10 10:15:00',
            'total_score' => 9, 'max_score' => 12, 'percent' => 75, 'awaiting_review' => 0, 'status' => 'submitted', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $controller = new class extends AiAssessmentController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => WiringLedgerCapabilityScaleTest::T, 'user_id' => 63];
            }
        };

        return $controller->myResult(Request::create('/competency/ai-assessment/my-result', 'GET', ['test_id' => 8]))->getData(true)['data'];
    }

    /** @return array<string, mixed> the whole answer of the review screen's proposals: its bands and its minimum */
    private function viaProposals(): array
    {
        $controller = new class($this->scoring) extends AssessmentReviewController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => WiringLedgerCapabilityScaleTest::T, 'user_id' => 28];
            }
        };

        return $controller->proposals(Request::create('/competency/ai-assessment/proposals', 'GET'))->getData(true);
    }

    /** @return array<int|string, array{min: float, label: string}> */
    private function viaGeneratorBands(): array
    {
        return (new CourseQuizGenerator($this->createMock(DeepSeekService::class)))->bands(self::T);
    }

    /** The status code of a hand-written test with two questions for each of two items. */
    private function viaAuthor(): int
    {
        DB::table('competency_assessment_test')->delete();
        DB::table('competency_assessment_question')->delete();

        $question = fn (int $item, string $text): array => ['kasba_item_id' => $item, 'format' => 'mcq', 'question_text' => $text, 'options' => ['Yes', 'No'], 'correct_option' => 'Yes'];
        [$first, $second] = $this->authorItems;
        $body = [
            'jobrole_id' => self::ROLE, 'scope_type' => 'competency', 'competency_id' => 442, 'title' => 'Back-End Design check', 'pass_percent' => 75, 'time_limit_minutes' => 20,
            'questions' => [$question($first, 'First question?'), $question($first, 'Second question?'), $question($second, 'Third question?'), $question($second, 'Fourth question?')],
        ];

        $controller = new class extends AiAssessmentController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => WiringLedgerCapabilityScaleTest::T, 'user_id' => 28];
            }
        };

        return $controller->author(Request::create('/competency/ai-assessment/author', 'POST', $body))->getStatusCode();
    }

    // ── the cases ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => value A, value B, the percent the readers are asked about (between the two starts) and every reader the setting names with what it is asked, given that percent
     *
     * @return array<string, array{a: float, b: float, probe: float, readers: array<string, callable(float): mixed>}>
     */
    private function cases(): array
    {
        $scoring = AssessmentScoringService::class;
        $quiz = QuizScoringService::class;
        $cases = [];

        // level => [today's start, another start, a percent that is in one level under the first and in another under the second]
        foreach ([5 => [90, 95, 92.0], 4 => [75, 70, 72.0], 3 => [60, 65, 62.0], 2 => [40, 35, 38.0]] as $level => [$a, $b, $probe]) {
            $readers = [
                CapabilityScale::class . '::ratingFor' => fn (float $p) => $this->viaRatingFor($p),
                $scoring . '::ratingFor' => fn (float $p) => $this->viaScoringRatingFor($p),
                $scoring . '::finalise' => fn (float $p) => $this->viaFinalise($p),
                $quiz . '::recordEffectiveness' => fn (float $p) => $this->viaEffectiveness($p),
                EvidenceRules::class . '::scoreBand' => fn (float $p) => $this->viaScoreBand($p),
                AiAssessmentController::class . '::myResult' => fn (float $p) => $this->viaMyResult()['bands'][$level]['min'],
                AssessmentReviewController::class . '::proposals' => fn (float $p) => $this->viaProposals()['bands'][$level]['min'],
                CourseQuizGenerator::class . '::bands' => fn (float $p) => $this->viaGeneratorBands()[$level]['min'],
            ];
            if ($level < 5) {
                // a quiz never writes level 5: where level 5 starts changes nothing a quiz result does (the area does not name it as a reader of bands.5)
                $readers[$quiz . '::proposeRatings'] = fn (float $p) => $this->viaProposeRatings($p, 'proposal_level');
            }
            $cases['bands.' . $level] = ['a' => (float) $a, 'b' => (float) $b, 'probe' => $probe, 'readers' => $readers];
        }

        $cases['min_questions'] = ['a' => 2.0, 'b' => 3.0, 'probe' => 80.0, 'readers' => [
            CapabilityScale::class . '::minQuestions' => fn (float $p) => $this->scale->minQuestions(self::T),
            $scoring . '::finalise' => fn (float $p) => $this->viaFinalise($p),
            $scoring . '::autoApplyEligible' => fn (float $p) => $this->viaAutoApply($p),
            EvidenceRules::class . '::forAssessment' => fn (float $p) => $this->viaRule($p, 2, 'rule_key'),
            $quiz . '::proposeRatings' => fn (float $p) => $this->viaProposeRatings($p, 'rule_key'),
            AiAssessmentController::class . '::author' => fn (float $p) => $this->viaAuthor(),
            AssessmentReviewController::class . '::proposals' => fn (float $p) => $this->viaProposals()['min_questions_to_propose'],
        ]];

        return $cases;
    }

    // ── the tests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertSame(['bands.2', 'bands.3', 'bands.4', 'bands.5', 'min_questions'], $declared);
    }

    public function test_each_setting_is_flipped_through_exactly_the_readers_it_names(): void
    {
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting;
        }

        foreach ($this->cases() as $key => $case) {
            $named = $byKey[$key]->readers;
            $flipped = array_keys($case['readers']);
            sort($named);
            sort($flipped);

            $this->assertSame($named, $flipped, "{$key}: every reader it names is flipped here, and nothing is flipped that it does not name");
        }
    }

    public function test_every_reader_a_setting_names_exists(): void
    {
        foreach ($this->area->settings() as $setting) {
            $this->assertNotSame([], $setting->readers, "{$setting->key} names a reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(CapabilityScaleArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new CapabilityScaleArea())->settings() as $setting) {
            $out[$setting->key] = [$setting->key];
        }

        return $out;
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        $case = $this->cases()[$key];

        foreach ($case['readers'] as $reader => $observe) {
            $this->saved($this->cleanWith($key, $case['a']));
            $withA = $observe($case['probe']);
            $this->saved($this->cleanWith($key, $case['b']));
            $withB = $observe($case['probe']);

            $this->assertNotEquals($withA, $withB, "setting {$key} to {$case['a']} or {$case['b']} gives the same answer from {$reader}: nothing reads it");
        }
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => $case) {
            foreach ($case['readers'] as $reader => $observe) {
                $this->saved($this->cleanWith($key, $case['a']));
                $first = $observe($case['probe']);
                $this->saved($this->cleanWith($key, $case['a']));

                $this->assertEquals($first, $observe($case['probe']), "{$key} through {$reader}: the reader is steady for one value");
            }
        }
    }

    public function test_the_answers_of_the_pure_flips_are_the_hand_worked_levels(): void
    {
        // bands.5: 92 percent is level 5 where level 5 starts at 90 and level 4 where it starts at 95
        $this->saved($this->cleanWith('bands.5', 90));
        $this->assertSame(5, $this->viaRatingFor(92.0));
        $this->assertSame(5, $this->viaFinalise(92.0), 'the proposal says level 5: a proposal is not capped, a person decides');
        $this->saved($this->cleanWith('bands.5', 95));
        $this->assertSame(4, $this->viaRatingFor(92.0));
        $this->assertSame(4, $this->viaFinalise(92.0));

        // bands.4: 72 is level 3 under 75 and level 4 under 70
        $this->saved($this->cleanWith('bands.4', 75));
        $this->assertSame([3, 3], [$this->viaScoringRatingFor(72.0), $this->viaProposeRatings(72.0, 'proposal_level')]);
        $this->saved($this->cleanWith('bands.4', 70));
        $this->assertSame([4, 4], [$this->viaScoringRatingFor(72.0), $this->viaProposeRatings(72.0, 'proposal_level')], 'the course is level 4, so the suggestion reaches it');

        // bands.3: 62 is level 3 under 60 and level 2 under 65
        $this->saved($this->cleanWith('bands.3', 60));
        $this->assertSame([3, 3], [$this->viaRatingFor(62.0), $this->viaEffectiveness(62.0)]);
        $this->saved($this->cleanWith('bands.3', 65));
        $this->assertSame([2, 2], [$this->viaRatingFor(62.0), $this->viaEffectiveness(62.0)]);

        // bands.2: 38 is level 1 under 40 and level 2 under 35
        $this->saved($this->cleanWith('bands.2', 40));
        $this->assertSame(1, $this->viaScoreBand(38.0));
        $this->assertSame(1, $this->viaProposeRatings(38.0, 'proposal_level'));
        $this->saved($this->cleanWith('bands.2', 35));
        $this->assertSame(2, $this->viaScoreBand(38.0));
        $this->assertSame(2, $this->viaProposeRatings(38.0, 'proposal_level'));
    }

    public function test_the_answers_of_the_minimum_flips_are_the_hand_worked_ones(): void
    {
        // two scored questions: enough when 2 are needed, not enough when 3 are
        $this->saved($this->cleanWith('min_questions', 2));
        $this->assertSame(4, $this->viaFinalise(80.0), '80 percent is level 4');
        $this->assertSame(1, $this->viaAutoApply(80.0), 'the passed attempt is applied');
        $this->assertSame('assessment_course_level', $this->viaRule(80.0, 2, 'rule_key'));
        $this->assertSame('assessment_course_level', $this->viaProposeRatings(80.0, 'rule_key'));
        $this->assertSame(201, $this->viaAuthor(), 'two questions an item is what is asked');
        $this->assertSame(2, $this->viaProposals()['min_questions_to_propose']);

        $this->saved($this->cleanWith('min_questions', 3));
        $this->assertNull($this->viaFinalise(80.0), 'the item is still recorded, with its score and no proposed level');
        $this->assertSame(0, $this->viaAutoApply(80.0));
        $this->assertSame('too_few_questions', $this->viaRule(80.0, 2, 'rule_key'));
        $this->assertSame('too_few_questions', $this->viaProposeRatings(80.0, 'rule_key'));
        $this->assertSame(422, $this->viaAuthor(), 'two questions an item is now too few: the test is refused');
        $this->assertSame(3, $this->viaProposals()['min_questions_to_propose']);
    }

    public function test_nothing_saved_the_readers_say_what_they_said_before_this_area_existed_and_the_level_words_are_the_default_set(): void
    {
        // no version at all: the lookup says the defaults, and every published number is today's
        $this->assertSame('default', $this->scale->for(self::T)['source']);

        $mine = $this->viaMyResult();
        $review = $this->viaProposals();
        $this->assertSame(json_encode(AssessmentScoringService::RATING_BANDS), json_encode($mine['bands']), 'the employee\'s result shows the same bands, byte for byte');
        $this->assertSame(json_encode(AssessmentScoringService::RATING_BANDS), json_encode($review['bands']), 'and so does the review screen');
        $this->assertSame(json_encode(AssessmentScoringService::RATING_BANDS), json_encode($this->viaGeneratorBands()));
        $this->assertSame(json_encode(AssessmentScoringService::RATING_BANDS), json_encode((new CourseQuizGenerator($this->createMock(DeepSeekService::class)))->bands()), 'with no organisation it is the constant itself');
        $this->assertSame(2, $review['min_questions_to_propose']);

        // slice 2 (D33): every NUMBER is today's, and the WORDS are now the one default set on every one of these screens (they were Expert / Advanced / Intermediate / Basic / Awareness)
        $this->assertEquals([90, 75, 60, 40, 0], array_column($mine['bands'], 'min'), 'a number that went through JSON: 90.0 is read back as 90');
        foreach ([$mine['bands'], $review['bands'], $this->viaGeneratorBands()] as $bands) {
            $this->assertSame([
                'Strategic Leadership - near-complete mastery',
                'Advanced Practice - solid working command',
                'Applied Expertise - dependable on routine work',
                'Working Knowledge - has the foundations',
                'Awareness - aware of it, not yet able',
            ], array_column($bands, 'label'));
        }

        $this->assertSame([5, 4, 4, 3, 3, 2, 2, 1, 1], array_map(fn (float $p) => $this->viaScoringRatingFor($p), [90.0, 89.9, 75.0, 74.99, 60.0, 59.99, 40.0, 39.9, 0.0]));
        $this->assertSame(4, $this->viaFinalise(80.0));
        $this->assertSame(1, $this->viaAutoApply(80.0));
        $this->assertSame('assessment_course_level', $this->viaProposeRatings(80.0, 'rule_key'));
        $this->assertSame(201, $this->viaAuthor());
    }

    public function test_the_quiz_reads_the_scale_and_the_minimum_for_each_item_it_cites(): void
    {
        $proposals = function (): array {
            DB::table('competency_assessment_rating_proposal')->delete();
            DB::table('lms_quiz_response')->delete();
            $attempt = $this->lmsAttempt(self::LEARNER, self::COURSE, $this->paper, 50.0, 30, self::T, ['questions' => 2, 'attempt_no' => ++$this->attemptNo]);
            // two questions on one item: one right, one wrong: 50 percent of the item
            foreach ([1.0, 0.0] as $i => $score) {
                $question = (int) DB::table('lms_question_master')->insertGetId(['question_title' => 'Cited ' . $attempt->id . '-' . $i, 'points' => 1, 'sub_institute_id' => self::T, 'kasba_item_id' => $this->item]);
                DB::table('lms_quiz_response')->insert(['attempt_id' => $attempt->id, 'question_id' => $question, 'score' => $score, 'max_score' => 1]);
            }
            app(QuizScoringService::class)->proposeRatings($attempt, self::T, null);

            return DB::table('competency_assessment_rating_proposal')->where('attempt_id', $attempt->id)->where('source', 'lms_quiz')->pluck('proposed_rating')->map(fn ($v) => (int) $v)->all();
        };

        $this->assertSame([2], $proposals(), 'nothing saved: 50 percent of the item is level 2 (40 or more)');

        $this->saved($this->cleanWith('bands.2', 55));
        $this->assertSame([1], $proposals(), 'level 2 starts at 55: 50 percent of the item is level 1');

        $this->saved($this->cleanWith('bands.2', 40));
        $this->saved($this->cleanWith('min_questions', 3));
        $this->assertSame([], $proposals(), 'three scored questions are needed and the item has two: no level is proposed for it');
    }

    public function test_the_rule_behind_an_automatic_level_words_the_minimum_it_was_given_and_is_unchanged_without_one(): void
    {
        $settings = EvidenceSettings::fixed(['evidence_mode' => 'proposal'])->for(self::T);
        $fact = ['passed' => true, 'awaiting_review' => 0, 'pass_mark' => 30, 'percent' => 80.0, 'questions' => 1, 'course_level' => 4];

        $this->assertSame('Fewer than two questions were marked, which is too few to suggest a level.', EvidenceRules::forAssessment($settings, $fact)['note'], 'no number given: today\'s sentence, word for word');
        $this->assertSame('Fewer than three questions were marked, which is too few to suggest a level.', EvidenceRules::forAssessment($settings, $fact + ['min_questions' => 3])['note']);
        $this->assertSame('Fewer than one question was marked, which is too few to suggest a level.', EvidenceRules::forAssessment($settings, ['questions' => 0] + $fact + ['min_questions' => 1])['note']);
        $this->assertSame('Fewer than ten questions were marked, which is too few to suggest a level.', EvidenceRules::forAssessment($settings, $fact + ['min_questions' => 10])['note']);
        $this->assertSame(EvidenceRules::KEY_COURSE_LEVEL, EvidenceRules::forAssessment($settings, ['questions' => 1] + $fact + ['min_questions' => 1])['rule_key'], 'one question is enough when one is asked for');

        // the band: 62 percent is level 3 by default and level 4 when the organisation starts level 4 at 60
        $this->assertSame(3, EvidenceRules::forAssessment($settings, ['percent' => 62.0, 'questions' => 2] + $fact)['proposal_level']);
        $this->assertSame(4, EvidenceRules::forAssessment($settings, ['percent' => 62.0, 'questions' => 2, 'bands' => [5 => 90, 4 => 60, 3 => 50, 2 => 40]] + $fact)['proposal_level']);
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"capability.scale"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerCapabilityScaleTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }

    public function test_finalise_makes_its_proposals_through_build_proposals(): void
    {
        $source = file_get_contents((new \ReflectionClass(AssessmentScoringService::class))->getFileName());

        $this->assertStringContainsString("'proposals' => \$this->buildProposals(\$attempt, \$rows, \$tenantId),", $source, 'finalise hands the attempt\'s answers to buildProposals, which is what the flips above observe');
        $this->assertStringContainsString('$scale = $this->scale->for($tenantId);', $source);
        $this->assertStringContainsString('CapabilityScale::ratingFor($percent, $scale[\'bands\'])', $source);
    }
}

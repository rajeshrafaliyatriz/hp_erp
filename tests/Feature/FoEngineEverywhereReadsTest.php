<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CareerPathController;
use App\Http\Controllers\Api\Competency\CompetencyGapController;
use App\Http\Controllers\Api\Competency\CompetencyProfileController;
use App\Http\Controllers\Api\Competency\JobroleTaskCompetencyMapController;
use App\Http\Controllers\Api\Competency\NineBoxController;
use App\Http\Controllers\Api\Competency\RoleFitController;
use App\Services\Competency\EngineRules;
use App\Services\Competency\EngineSwitches;
use App\Services\Competency\ProficiencyService;
use App\Services\DeepSeekService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\BuildsFoEngineEverywhereWorld;
use Tests\TestCase;

/**
 * FO1d, places 3 to 6 and the consumers that read the gap: the task competency verdict, RoleFit, the 9-box capability axis, the competency profile, the career-path percent and the AI
 * narrative prompt. Each says what the engine says once an organisation turns a switch on, and with every switch off answers EXACTLY what it answered before.
 *
 * Through the REAL controllers on in-memory tables, with the one person of BuildsFoEngineEverywhereWorld. The numbers in each test were worked out by hand from that fixture
 * (see the comments), not by running the code.
 *
 * The task map's two endpoints (forTask, readiness) cannot run on the in-memory database (they ask information_schema for the catalogue bridge): the comparison they BOTH call
 * is tested here directly, and the endpoints themselves are run against the real database by Docs/capability-intelligence/_evidence/2026-12-07/fo1d/fo1d_places_check.php.
 */
class FoEngineEverywhereReadsTest extends TestCase
{
    use BuildsFoEngineEverywhereWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEverywhereWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownEverywhereWorld();
        parent::tearDown();
    }

    public function tenantId(): int
    {
        return self::TENANT;
    }

    public function callerId(): int
    {
        return self::PERSON_A;
    }

    // ── the task competency verdict (places 3 / the one comparison forTask() and readiness() share) ──

    /** @return array{state:string,reason:?string} */
    private function verdict(?float $level, ?float $required, ?array $engine = null): array
    {
        $method = new ReflectionMethod(JobroleTaskCompetencyMapController::class, 'competencyVerdict');
        $method->setAccessible(true);

        return $method->invoke(null, $level, $required, $engine);
    }

    private function engineFor(bool $selfOnly, ?string $newest, array $switches): array
    {
        return ['switches' => EngineSwitches::normalise($switches), 'self_only' => $selfOnly, 'newest' => $newest, 'today' => '2026-12-05'];
    }

    public function test_the_task_verdict_is_what_it_always_was_without_the_engine(): void
    {
        $this->assertSame(['state' => 'met', 'reason' => null], $this->verdict(3.0, 3.0));
        $this->assertSame(['state' => 'below', 'reason' => null], $this->verdict(2.0, 3.0));
        $this->assertSame(['state' => 'unknown', 'reason' => 'not_assessed'], $this->verdict(null, 3.0));
        $this->assertSame(['state' => 'unknown', 'reason' => 'no_target'], $this->verdict(4.0, null), 'a role that sets no level has always been no_target here');
        $this->assertSame(['state' => 'met', 'reason' => null], $this->verdict(3.0, 0.0), 'a level of 0 passes everyone today - the empty pass switch a removes');
    }

    public function test_the_task_verdict_with_a_switch_on_never_clears_what_the_engine_will_not_call_met(): void
    {
        $all = [EngineSwitches::NO_TARGET => true, EngineSwitches::SELF_RATING => true, EngineSwitches::STALE_DAYS => 180];

        // a level of 0 is no bar
        $this->assertSame(['state' => 'unknown', 'reason' => 'no_target'], $this->verdict(3.0, 0.0, $this->engineFor(false, '2026-12-01', $all)));
        // a self-rated reading that would pass: unverified, so the task is not cleared on it
        $this->assertSame(['state' => 'unknown', 'reason' => 'unverified'], $this->verdict(4.0, 3.0, $this->engineFor(true, '2026-12-01', $all)));
        // DEC23: a self-rated shortfall is still below
        $this->assertSame(['state' => 'below', 'reason' => null], $this->verdict(2.0, 3.0, $this->engineFor(true, '2026-12-01', $all)));
        // DEC24: an old reading is stale whether it passes or falls short
        $this->assertSame(['state' => 'unknown', 'reason' => 'stale'], $this->verdict(4.0, 3.0, $this->engineFor(false, '2025-06-01', $all)));
        $this->assertSame(['state' => 'unknown', 'reason' => 'stale'], $this->verdict(2.0, 3.0, $this->engineFor(false, '2025-06-01', $all)));
        // a verified, recent pass is met; nobody rated is not assessed
        $this->assertSame(['state' => 'met', 'reason' => null], $this->verdict(4.0, 3.0, $this->engineFor(false, '2026-12-01', $all)));
        $this->assertSame(['state' => 'unknown', 'reason' => 'not_assessed'], $this->verdict(null, 3.0, $this->engineFor(false, null, $all)));
        // an engine that is handed in but has every switch off changes nothing (the same answers as above)
        $off = $this->engineFor(true, '2025-06-01', []);
        $this->assertSame(['state' => 'met', 'reason' => null], $this->verdict(4.0, 3.0, $off));
        $this->assertSame(['state' => 'unknown', 'reason' => 'no_target'], $this->verdict(4.0, null, $off));
    }

    // ── RoleFit (place 5) ──────────────────────────────────────────────────────────────────

    private function roleFit(): array
    {
        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('role_key')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert(['id' => 1, 'role_key' => 'administrator']);
        DB::table('tbluser')->where('id', self::PERSON_A)->update(['user_profile_id' => 1]);

        $controller = new class(app(ProficiencyService::class), new DeepSeekService(), $this) extends RoleFitController {
            public function __construct($proficiency, $ai, private $test)
            {
                parent::__construct($proficiency, $ai);
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $controller->rank(Request::create('/competency/role-fit', 'GET', ['jobrole_id' => self::ROLE]))->getData(true)['data'];
    }

    public function test_role_fit_no_longer_divides_by_a_requirement_that_has_no_level(): void
    {
        // C1 has no level (NULL) and C2 a level of 0, and both are RATED: this used to be `$level / 0.0` = DivisionByZeroError, so the whole ranking answered 500 - whatever the switches said.
        $ranked = $this->roleFit();

        // C3 4/3 -> 1.0, C4 2/3, C5 1.0, C6 2/3, C7 1.0 (C1 and C2 are no bar; C8 is unmeasured) -> (1 + 0.6667 + 1 + 0.6667 + 1) / 5
        $this->assertSame(5, $ranked['ranked'][0]['measured_count']);
        $this->assertSame(8, $ranked['ranked'][0]['required_count']);
        $this->assertEqualsWithDelta(0.8667, $ranked['ranked'][0]['fit_score'], 0.0001);
        $this->assertSame(2, $ranked['no_target_requirements'], 'said plainly instead of guessed');

        // with every switch off no engine key and no per-person engine key
        $this->assertArrayNotHasKey('engine', $ranked);
        $this->assertSame(['user_id', 'name', 'fit_score', 'measured_count', 'required_count'], array_keys($ranked['ranked'][0]));
    }

    public function test_role_fit_answers_with_no_new_key_when_nobody_is_rated_on_the_requirement_with_no_level(): void
    {
        // the old code answered this case (it never reached the division), so with every switch off the answer must be exactly the old one: the same three keys
        DB::table('competency_kasba_rating')->whereIn('kasba_item_id', DB::table('competency_kasba_item')->whereIn('competency_id', [1, 2])->pluck('id'))->delete();

        $answer = $this->roleFit();

        $this->assertSame(['jobrole_id', 'required', 'ranked'], array_keys($answer));
        $this->assertSame(5, $answer['ranked'][0]['measured_count']);
        $this->assertEqualsWithDelta(0.8667, $answer['ranked'][0]['fit_score'], 0.0001);
    }

    public function test_role_fit_with_the_switches_on_leaves_unverified_and_stale_readings_out_of_the_fit(): void
    {
        $this->allOn();

        $ranked = $this->roleFit();
        $person = $ranked['ranked'][0];

        // C3 (self pass) is unverified, C5 and C6 (old) are stale: only C4 (a self-rated shortfall stays a gap, 2/3) and C7 (verified, 1.0) count -> 0.8333
        $this->assertSame(2, $person['measured_count']);
        $this->assertEqualsWithDelta(0.8333, $person['fit_score'], 0.0001);
        $this->assertSame(1, $person['unverified_count']);
        $this->assertSame(2, $person['stale_count']);
        $this->assertSame(['no_target_is_not_met' => true, 'self_rating_is_unverified' => true, 'stale_after_days' => 180], $ranked['engine']);
    }

    // ── the 9-box capability axis (place 8) ────────────────────────────────────────────────

    private function nineBox(): array
    {
        Schema::create('s_performance_reviews', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->decimal('manager_rating', 3, 1)->nullable();
            $t->decimal('overall_rating', 3, 1)->nullable();
            $t->decimal('potential_rating', 3, 1)->nullable();
        });
        DB::table('s_performance_reviews')->insert(['sub_institute_id' => self::TENANT, 'user_id' => self::PERSON_A, 'manager_rating' => 3.0, 'overall_rating' => 3.0, 'potential_rating' => 3.0]);

        $controller = new class(app(ProficiencyService::class), $this) extends NineBoxController {
            public function __construct($proficiency, private $test)
            {
                parent::__construct($proficiency);
            }

            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $controller->index(Request::create('/competency/nine-box', 'GET'))->getData(true)['data'];
    }

    public function test_the_nine_box_axis_is_the_same_mean_with_every_switch_off(): void
    {
        $data = $this->nineBox();
        $person = $data['employees'][0];

        // levels 4, 3, 4, 2, 4, 2, 4 (C1-C7; C8 unrated) = 23 / 7
        $this->assertSame(3.29, $person['capability']);
        $this->assertSame('medium:medium', $person['box']);
        // `name` is the key the 9-box answer gained on 24 Dec 2026 (T-B22): the person's first and last name, null when there is none; the five after it (department, role and center of the person) came on 25 Dec 2026
        $this->assertSame(['user_id', 'name', 'performance', 'capability', 'box', 'competencies_required', 'department_id', 'department', 'jobrole', 'center_id', 'center'], array_keys($person));
        $this->assertArrayNotHasKey('engine', $data);
    }

    public function test_the_nine_box_axis_with_the_switches_on_leaves_out_a_self_rated_pass_and_old_readings(): void
    {
        $this->allOn();

        $data = $this->nineBox();
        $person = $data['employees'][0];

        // C3 (self-rated pass) and C5, C6 (old) are not proof of where she is; C4 (a self-rated shortfall) stays in (DEC23); C1, C2 keep their level (the axis has no target to be missing)
        // levels left: C1 4, C2 3, C4 2, C7 4 = 13 / 4
        $this->assertSame(3.25, $person['capability']);
        $this->assertSame(1, $person['competencies_unverified']);
        $this->assertSame(2, $person['competencies_stale']);
        $this->assertSame(['no_target_is_not_met' => true, 'self_rating_is_unverified' => true, 'stale_after_days' => 180], $data['engine']);
    }

    // ── the competency profile (place 9) ───────────────────────────────────────────────────

    private function profile(): array
    {
        $controller = new class(app(ProficiencyService::class), new DeepSeekService(), $this) extends CompetencyProfileController {
            public function __construct($proficiency, $ai, private $test)
            {
                parent::__construct($proficiency, $ai);
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $controller->show(Request::create('/competency/profile/101', 'GET', ['narrate' => '0']), self::PERSON_A)->getData(true)['data'];
    }

    public function test_the_profile_is_unchanged_with_every_switch_off_and_says_what_can_be_trusted_when_one_is_on(): void
    {
        $off = $this->profile();
        $this->assertSame(['competency_id', 'name', 'code', 'level', 'coverage'], array_keys($off['competencies'][0]));
        $this->assertSame(['user_id', 'name', 'employee_no', 'competencies'], array_keys($off));

        DB::table('s_competency_settings')->truncate();
        $this->allOn();
        $on = $this->profile();

        $byName = [];
        foreach ($on['competencies'] as $row) {
            $byName[$row['name']] = $row['state'];
        }
        ksort($byName);
        // this screen has no target, so the only things to say about a level are whether it can be trusted: both self-rated readings (a pass and a shortfall) rest on her own word
        $this->assertSame([
            'C1 No target' => 'measured', 'C2 Zero target' => 'measured', 'C3 Self pass' => 'unverified', 'C4 Self shortfall' => 'unverified',
            'C5 Old pass' => 'stale', 'C6 Old shortfall' => 'stale', 'C7 Verified pass' => 'measured',
        ], $byName);
        $selfOnly = [];
        foreach ($on['competencies'] as $row) {
            $selfOnly[$row['name']] = $row['self_rated_only'];
        }
        $this->assertSame(['C3 Self pass', 'C4 Self shortfall'], array_keys(array_filter($selfOnly)));
        $this->assertSame(['no_target_is_not_met' => true, 'self_rating_is_unverified' => true, 'stale_after_days' => 180], $on['engine']);
    }

    // ── career path readiness (consumer) ───────────────────────────────────────────────────

    private function careerMatch(): ?array
    {
        $controller = (new ReflectionClass(CareerPathController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($controller, 'competencyMatch');
        $method->setAccessible(true);

        return $method->invoke($controller, self::TENANT, self::ROLE, self::PERSON_A);
    }

    public function test_career_readiness_counts_only_a_met_or_gap_reading_as_measured(): void
    {
        $this->allOffExplicitly();
        // today: C1-C7 are all "measured" (7), five of them met -> 71 percent of 7; coverage 7 of 8
        $this->assertSame(['percent' => 71, 'coverage' => 0.88, 'measured' => 7, 'required' => 8], $this->careerMatch());

        DB::table('s_competency_settings')->truncate();
        $this->allOn();
        // C1, C2 no target, C3 unverified, C5, C6 stale: none of them is evidence of readiness, so only C4 (gap) and C7 (met) are measured
        $this->assertSame(
            ['percent' => 50, 'coverage' => 0.25, 'measured' => 2, 'required' => 8, 'not_counted' => ['no_target' => 2, 'unverified' => 1, 'stale' => 2]],
            $this->careerMatch()
        );
    }

    // ── the AI narrative prompt (consumer) ─────────────────────────────────────────────────

    private function narrativeNote(array $states): string
    {
        $controller = (new ReflectionClass(CompetencyGapController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($controller, 'engineStatesNote');
        $method->setAccessible(true);

        return $method->invoke($controller, ['competencies' => array_map(fn ($s) => ['state' => $s], $states)]);
    }

    public function test_the_narrative_prompt_gains_a_sentence_only_when_a_new_state_is_in_the_data(): void
    {
        $this->assertSame('', $this->narrativeNote(['met', 'gap', 'unmeasured']), 'with every switch off the prompt is the same string it always was');

        $note = $this->narrativeNote(['met', 'unverified', 'stale']);
        $this->assertStringContainsString('"unverified"', $note);
        $this->assertStringContainsString('"stale"', $note);
        $this->assertStringNotContainsString('"no_target"', $note, 'only the states that are present are explained');
        $this->assertStringContainsString('Never describe such a competency as met, as a gap, or as unmeasured', $note);
    }
}

<?php

namespace Tests\Feature;

use App\Services\Competency\CommandCenterService;
use App\Services\Competency\EngineSwitches;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * THE DASHBOARD IS HANDED THE ENGINE SWITCHES (FO1d, Dashboard part - Track J, 5 Dec 2026).
 *
 * CommandCenterService::capabilityHealth reads the organisation's EngineSwitches, loads who-rated-and-when (EngineEvidence) ONLY when a switch is on, and passes both to
 * CapabilityCoverage::summarise. This file pins the two halves of that promise on the REAL service over a small in-memory world:
 *
 *   OFF = TODAY'S ANSWER. With every switch off the capability block equals TODAYS_ANSWER, a literal worked out by hand from the world below (and first run against the service as it stood
 *        BEFORE the hand-over, where it passed - so the literal is today's behaviour, not a copy of new code). "Every switch off" is checked the four ways it can be true: no settings table,
 *        an empty one, explicit off rows, and ANOTHER organisation fully on. No evidence query runs while everything is off.
 *   ON = ONLY THE DOCUMENTED KEYS MOVE. The block gains `engine`, and `requirements` gains `unverified` and `stale`; nothing else is added or removed. Which numbers change is worked out by hand
 *        for each switch: self-rating (two rows become unverified), stale (one row becomes stale), no-target (nothing moves: the Dashboard has always had "no target" as its own state).
 *
 * The world (organisation 6101, today 2026-12-05):
 *   roles    900 Engineer needs C1 at 3, C2 at 2 (optional), C3 with NO level | 901 Analyst needs C1 at 3, C2 at 2 | 902 needs nothing
 *   people   101 Engineer, 102 Engineer, 103 Analyst, 104 holds role 902, 105 has no role
 *   ratings  101: C1 = 2 by assessor 999 | C2 = 3 by herself ('self') | C3 = 4 by 999 on 2026-11-01
 *            102: C1 = 4 by himself ('self') | C2 = 3 by 999 but on 2026-09-01
 *            103: C1 = 1 from a quiz (lms_quiz, the learner stored as assessor)
 */
class CommandCenterEngineHandoverTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    /** The capability block today, every switch off - worked out by hand. */
    private const TODAYS_ANSWER = [
        'people' => ['in_scope' => 5, 'with_role' => 4, 'assessable' => 3, 'measured' => 3, 'with_gap' => 2, 'meeting_all' => 1],
        'requirements' => ['total' => 8, 'met' => 3, 'gap' => 2, 'unmeasured' => 1, 'no_target' => 2],
        'roles' => ['in_use' => 3, 'with_requirements' => 2],
        'by_center' => [],
        'top_gaps' => [
            ['competency_id' => 1, 'name' => 'Secure Software Engineering', 'required' => 3, 'mandatory' => true, 'people_below' => 2, 'people_unmeasured' => 0, 'worst_gap' => 2.0, 'has_course' => true],
        ],
        'top_gaps_total' => 1,
        'evidence' => ['ratings' => 6, 'self_reported' => 3, 'assessor_rated' => 3, 'last_rated_at' => '2026-12-04 10:00:00'],
        'diagnostics' => ['people_without_role' => 1, 'people_without_center' => null, 'roles_in_use_without_requirements' => 1, 'requirements_without_level' => 1],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        Schema::create('course_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedBigInteger('course_id');
        });
        Schema::create('sub_std_map', function ($t) {
            $t->bigIncrements('id');
            $t->dateTime('deleted_at')->nullable();
        });
        Carbon::setTestNow('2026-12-05 12:00:00');
        $this->theWorld();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function theWorld(): void
    {
        $this->role(900, 'Engineer');
        $this->role(901, 'Analyst');
        $this->role(902, 'Nobody needs this');
        $this->person(101, 900);
        $this->person(102, 900);
        $this->person(103, 901);
        $this->person(104, 902);
        $this->person(105, null);

        [$i1] = $this->competency(1, 'Secure Software Engineering', [1]);
        [$i2] = $this->competency(2, 'Negotiation', [1]);
        [$i3] = $this->competency(3, 'Cloud', [1]);
        $this->needsLevel(1, 3, true, 900);
        $this->needsLevel(2, 2, false, 900);
        $this->needsLevel(3, null, true, 900);
        $this->needsLevel(1, 3, true, 901);
        $this->needsLevel(2, 2, true, 901);

        $this->rate(101, $i1, 2, 'manual', 999, '2026-12-01 10:00:00');
        $this->rate(101, $i2, 3, 'self', 101, '2026-12-02 10:00:00');
        $this->rate(101, $i3, 4, 'manual', 999, '2026-11-01 10:00:00');
        $this->rate(102, $i1, 4, 'self', 102, '2026-12-03 10:00:00');
        $this->rate(102, $i2, 3, 'manual', 999, '2026-09-01 10:00:00');
        $this->rate(103, $i1, 1, 'lms_quiz', 103, '2026-12-04 10:00:00');

        // C1 has a live course, C2 a course that was deleted (the map keeps the row; it must not count)
        DB::table('sub_std_map')->insert([['id' => 77, 'deleted_at' => null], ['id' => 78, 'deleted_at' => '2026-11-01 00:00:00']]);
        DB::table('course_competency_map')->insert([
            ['sub_institute_id' => self::TENANT, 'competency_id' => 1, 'course_id' => 77],
            ['sub_institute_id' => self::TENANT, 'competency_id' => 2, 'course_id' => 78],
        ]);
    }

    /** The REAL service, built by the container (so the switches and the evidence reader are wired exactly as in production), asked for the capability block. */
    private function block(): array
    {
        $service = app(CommandCenterService::class);
        $answer = (new \ReflectionMethod($service, 'capabilityHealth'))->invoke($service, self::TENANT, null, null);

        $this->assertNotNull($answer, 'the capability block must be measured, not null');

        return $answer['block'];
    }

    private function sameAsToday(array $block): void
    {
        $this->assertSame(json_encode(self::TODAYS_ANSWER), json_encode($block), 'with every switch off the capability block must be exactly today\'s answer, key order included');
    }

    /** SELECTs the engine evidence reader issues (the only query that reads `assessor_id` through the alias `r`). */
    private function evidenceQueries(callable $run): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $n = count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], '"r"."assessor_id"')));
        DB::disableQueryLog();

        return $n;
    }

    // ------------------------------------------------------------------ OFF = today

    public function test_with_no_settings_table_the_block_is_exactly_todays_answer_and_no_evidence_is_read(): void
    {
        Schema::drop('s_competency_settings');

        $block = [];
        $evidence = $this->evidenceQueries(function () use (&$block) { $block = $this->block(); });

        $this->sameAsToday($block);
        $this->assertSame(0, $evidence, 'nothing reads who rated what while every switch is off');
    }

    public function test_with_an_empty_settings_table_and_with_explicit_off_rows_the_block_is_exactly_todays_answer(): void
    {
        $this->sameAsToday($this->block());   // the table exists and is empty (dev and live today)

        $this->setSwitch('no_target_is_not_met', false);
        $this->setSwitch('self_rating_is_unverified', false);
        $this->setSwitch('stale_after_days', 0);

        $this->sameAsToday($this->block());
    }

    public function test_another_organisation_having_every_switch_on_changes_nothing_here(): void
    {
        $this->setSwitch('no_target_is_not_met', true, self::OTHER_TENANT);
        $this->setSwitch('self_rating_is_unverified', true, self::OTHER_TENANT);
        $this->setSwitch('stale_after_days', 30, self::OTHER_TENANT);

        $this->sameAsToday($this->block());
    }

    // ------------------------------------------------------------------ ON = only the documented keys

    /** @return array<string, mixed> the block with the documented additions removed, to be compared with today's answer where nothing is meant to move */
    private function withoutTheDocumentedAdditions(array $block): array
    {
        unset($block['engine'], $block['requirements']['unverified'], $block['requirements']['stale']);

        return $block;
    }

    public function test_self_rating_switch_on_two_rows_become_unverified_and_only_the_documented_keys_appear(): void
    {
        $this->setSwitch('self_rating_is_unverified', true);

        $on = $this->block();

        $this->assertSame(array_merge(array_keys(self::TODAYS_ANSWER), ['engine']), array_keys($on), 'one new key in the block: engine');
        $this->assertSame(array_merge(array_keys(self::TODAYS_ANSWER['requirements']), ['unverified', 'stale']), array_keys($on['requirements']), 'two new keys in requirements');
        $this->assertSame(['no_target_is_not_met' => false, 'self_rating_is_unverified' => true, 'stale_after_days' => 0], $on['engine']);

        // 101's C2 and 102's C1 rest on the person's own rating only: neither met nor a gap. 103's quiz is a test, not a self-rating.
        $this->assertSame(['total' => 8, 'met' => 1, 'gap' => 2, 'unmeasured' => 1, 'no_target' => 2, 'unverified' => 2, 'stale' => 0], $on['requirements']);
        $this->assertSame(['in_scope' => 5, 'with_role' => 4, 'assessable' => 3, 'measured' => 3, 'with_gap' => 2, 'meeting_all' => 0], $on['people'], '102 no longer meets everything');

        foreach (['roles', 'by_center', 'top_gaps', 'top_gaps_total', 'diagnostics'] as $untouched) {
            $this->assertSame(self::TODAYS_ANSWER[$untouched], $on[$untouched], $untouched . ' is not touched by the switch');
        }
        // the second copy of the self-rating rule now agrees with EngineRules: the quiz is not a self-rating
        $this->assertSame(['ratings' => 6, 'self_reported' => 2, 'assessor_rated' => 4, 'last_rated_at' => '2026-12-04 10:00:00'], $on['evidence']);
    }

    public function test_stale_switch_on_one_old_rating_becomes_stale_and_nothing_else_moves(): void
    {
        $this->setSwitch('stale_after_days', 30);

        $on = $this->block();

        // 102's C2 was rated on 2026-09-01 (95 days ago). 101's C3 is 34 days old but has no target, and "no target" comes first.
        $this->assertSame(['total' => 8, 'met' => 2, 'gap' => 2, 'unmeasured' => 1, 'no_target' => 2, 'unverified' => 0, 'stale' => 1], $on['requirements']);
        $this->assertSame(['in_scope' => 5, 'with_role' => 4, 'assessable' => 3, 'measured' => 3, 'with_gap' => 2, 'meeting_all' => 0], $on['people']);
        $this->assertSame(['no_target_is_not_met' => false, 'self_rating_is_unverified' => false, 'stale_after_days' => 30], $on['engine']);
        foreach (['roles', 'by_center', 'top_gaps', 'top_gaps_total', 'diagnostics'] as $untouched) {
            $this->assertSame(self::TODAYS_ANSWER[$untouched], $on[$untouched]);
        }
    }

    public function test_no_target_switch_on_moves_nothing_because_the_dashboard_always_had_no_target_as_its_own_state(): void
    {
        $this->setSwitch('no_target_is_not_met', true);

        $on = $this->block();

        $this->assertSame(['no_target_is_not_met' => true, 'self_rating_is_unverified' => false, 'stale_after_days' => 0], $on['engine']);
        $this->assertSame(0, $on['requirements']['unverified']);
        $this->assertSame(0, $on['requirements']['stale']);

        $expected = self::TODAYS_ANSWER;
        $expected['evidence'] = ['ratings' => 6, 'self_reported' => 2, 'assessor_rated' => 4, 'last_rated_at' => '2026-12-04 10:00:00'];   // any switch on: the quiz is not a self-rating
        $this->assertSame(json_encode($expected), json_encode($this->withoutTheDocumentedAdditions($on)));
    }
}

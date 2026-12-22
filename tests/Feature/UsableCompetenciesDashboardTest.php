<?php

namespace Tests\Feature;

use App\Services\Competency\CommandCenterService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * FO11, the Dashboard's capability block (CommandCenterService::capabilityHealth): an archived competency is not a requirement the Dashboard counts - not in "N requirements", not in
 * the people measured against it, not in the roles that "say what the job needs". Its ratings stay; restoring it gives the old block back, key for key.
 *
 * The world is the one of CommandCenterEngineHandoverTest (copied, not shared, so that file stays untouched):
 *   roles    900 needs C1 at 3, C2 at 2, C3 with NO level | 901 needs C1 at 3, C2 at 2 | 902 needs nothing
 *   people   101, 102 on 900; 103 on 901; 104 on 902; 105 has no role
 * Pairs (person x requirement): 101 C1 gap, C2 met, C3 no level | 102 C1 met, C2 met, C3 no level | 103 C1 gap, C2 unrated = 8 (met 3, gap 2, unmeasured 1, no target 2).
 * Archive C2 ("Negotiation"): it leaves 101 C2 (met), 102 C2 (met) and 103 C2 (unrated) -> 5 pairs: met 1, gap 2, unmeasured 0, no target 2.
 */
class UsableCompetenciesDashboardTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        Schema::table('competency', function ($t) {
            $t->string('approve_status', 20)->nullable();
        });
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function block(): array
    {
        $service = app(CommandCenterService::class);
        $answer = (new \ReflectionMethod($service, 'capabilityHealth'))->invoke($service, self::TENANT, null, null);
        $this->assertNotNull($answer);

        return $answer['block'];
    }

    private function review(int $competencyId, ?string $state): void
    {
        DB::table('competency')->where('id', $competencyId)->update(['approve_status' => $state]);
    }

    public function test_an_archived_competency_is_not_a_requirement_the_dashboard_counts_and_restoring_it_gives_the_old_block_back(): void
    {
        $before = $this->block();
        $this->assertSame(['total' => 8, 'met' => 3, 'gap' => 2, 'unmeasured' => 1, 'no_target' => 2], $before['requirements']);
        $ratings = DB::table('competency_kasba_rating')->count();

        $this->review(2, 'Cancelled');
        $during = $this->block();

        $this->assertSame(['total' => 5, 'met' => 1, 'gap' => 2, 'unmeasured' => 0, 'no_target' => 2], $during['requirements']);
        $this->assertSame(['in_use' => 3, 'with_requirements' => 2], $during['roles'], 'both roles still have a requirement that counts (C1)');
        $this->assertSame($ratings, DB::table('competency_kasba_rating')->count());
        $this->assertSame(1, DB::table('jobrole_competency_map')->where('competency_id', 2)->where('jobrole_id', 900)->count(), 'the requirement row is still there');

        $this->review(2, null);
        $this->assertSame(json_encode($before), json_encode($this->block()));
    }

    public function test_a_role_whose_only_requirements_are_archived_no_longer_says_what_the_job_needs(): void
    {
        $this->assertSame(2, $this->block()['roles']['with_requirements']);

        // role 901 needs C1 and C2, role 900 needs C1, C2 and C3. Archive C1 and C2: role 901 has nothing left, and role 900 keeps only C3, which has no level - a role "says what the job
        // needs" only through a requirement that has a level, so neither role does any more
        $this->review(1, 'Cancelled');
        $this->review(2, 'Cancelled');

        $roles = $this->block()['roles'];
        $this->assertSame(['in_use' => 3, 'with_requirements' => 0], $roles);

        // restoring C1 gives both roles a requirement with a level again
        $this->review(1, null);
        $this->assertSame(['in_use' => 3, 'with_requirements' => 2], $this->block()['roles']);
    }

    public function test_with_the_gate_on_only_approved_competencies_are_requirements(): void
    {
        $this->review(1, 'Approved');
        DB::table('s_competency_settings')->insert([
            'sub_institute_id' => self::TENANT, 'scope' => 'approval', 'scope_id' => null, 'key' => 'gate_on', 'value' => '1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // only C1 counts: 101 (gap), 102 (met), 103 (gap)
        $this->assertSame(['total' => 3, 'met' => 1, 'gap' => 2, 'unmeasured' => 0, 'no_target' => 0], $this->block()['requirements']);
    }
}

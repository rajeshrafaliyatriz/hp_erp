<?php

namespace Tests\Feature;

use App\Services\Ai\AiRequestScope;
use App\Services\Lms\Builder\G2gCompetencyAutopilot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

/** The competency course autopilot. In-memory sqlite, a fake planner/creator and a fake disk: nothing real is written. */
class G2gCompetencyAutopilotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        Storage::fake('local');
        Schema::create('hrms_departments', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('department');
            $t->softDeletes();
        });
        Schema::create('competency', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('name');
            $t->string('code')->nullable();
            $t->text('description')->nullable();
            $t->string('competency_type')->nullable();
            $t->string('criticality')->nullable();
            $t->integer('framework_id')->nullable();
            $t->string('status')->default('1');
            $t->timestamp('created_at')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('jobrole');
            $t->string('department')->nullable();
            $t->integer('department_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->integer('jobrole_id');
            $t->integer('competency_id');
            $t->integer('required_proficiency')->default(3);
            $t->boolean('is_mandatory')->default(false);
        });
        Schema::create('s_competency_frameworks', function ($t) {
            $t->increments('id');
            $t->string('name');
        });
        Schema::create('competency_proficiency_levels', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->integer('competency_id');
            $t->integer('level');
            $t->text('descriptor')->nullable();
        });
        Schema::create('course_competency_map', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->integer('course_id');
            $t->integer('competency_id');
        });
        DB::table('hrms_departments')->insert([['sub_institute_id' => 1, 'department' => 'Development'], ['sub_institute_id' => 2, 'department' => 'Other']]);
        DB::table('competency')->insert([
            ['sub_institute_id' => 1, 'name' => 'Covered', 'description' => null, 'status' => '1'],
            ['sub_institute_id' => 1, 'name' => 'Needs course A', 'description' => 'About A', 'status' => 'draft'],
            ['sub_institute_id' => 1, 'name' => 'Needs course B', 'description' => null, 'status' => 'published'],
            ['sub_institute_id' => 1, 'name' => 'Archived one', 'description' => null, 'status' => 'archived'],
            ['sub_institute_id' => 2, 'name' => 'Other org competency', 'description' => null, 'status' => '1'],
        ]);
        DB::table('course_competency_map')->insert(['sub_institute_id' => 1, 'course_id' => 9, 'competency_id' => 1]);
        // competency 2 and 3 are needed by a role in Development (id 1); 'Needs course B' also by a second role; none for any other
        DB::table('s_competency_frameworks')->insert(['name' => 'Software Framework']);
        DB::table('s_user_jobrole')->insert([
            ['sub_institute_id' => 1, 'jobrole' => 'Support Engineer', 'department' => 'Development', 'department_id' => 1],
            ['sub_institute_id' => 1, 'jobrole' => 'Ghost role', 'department' => 'Nowhere', 'department_id' => 99],
        ]);
        DB::table('jobrole_competency_map')->insert([
            ['sub_institute_id' => 1, 'jobrole_id' => 1, 'competency_id' => 2, 'required_proficiency' => 4, 'is_mandatory' => 1],
            ['sub_institute_id' => 1, 'jobrole_id' => 1, 'competency_id' => 3, 'required_proficiency' => 2, 'is_mandatory' => 0],
        ]);
        DB::table('competency_proficiency_levels')->insert(['sub_institute_id' => 1, 'competency_id' => 2, 'level' => 3, 'descriptor' => 'Works alone']);
    }

    private function scope(bool $admin = true): AiRequestScope
    {
        return new AiRequestScope(5, $admin ? 'administrator' : 'staff', 1, [1], 3, null, false, false);
    }

    private function pilot(array &$planned, array &$made, ?\Closure $creator = null): G2gCompetencyAutopilot
    {
        return new G2gCompetencyAutopilot(
            function ($scope, $in) use (&$planned) {
                $planned[] = $in;

                return ['status' => 'plan', 'plan' => ['title' => 'Course ' . count($planned), 'competencies' => [['id' => 3, 'name' => 'x', 'proficiency_level' => 3, 'is_primary' => true]]]];
            },
            $creator ?? function ($plan) use (&$made) {
                $made[] = $plan;

                return ['status' => 'created', 'course_id' => 100 + count($made)];
            },
        );
    }

    public function test_only_this_organisations_live_competencies_without_a_course_are_listed(): void
    {
        $p = []; $m = [];
        $names = array_column($this->pilot($p, $m)->uncovered(1), 'name');

        $this->assertSame(['Needs course A', 'Needs course B'], $names);
    }

    public function test_only_an_administrator_can_switch_it_on(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);

        try {
            $pilot->configure(['enabled' => true], $this->scope(false));
            $this->fail('a non-administrator switched it on');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('administrator', $e->getMessage());
        }
        $this->assertFalse($pilot->settings(1)['enabled']);
        $this->assertTrue($pilot->configure(['enabled' => true], $this->scope())['enabled'], 'no department has to be chosen: it comes from the competency');
    }

    public function test_the_course_is_built_from_what_the_competency_records_and_nobody_is_asked(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true, 'batch' => 1], $this->scope());
        $pilot->runOnce(1);

        $in = $p[0];
        $this->assertSame(1, $in['department_id'], "the department is the one of the role that needs the competency");
        $this->assertSame('Support Engineer', $in['jobrole']);
        $this->assertStringContainsString('About A', $in['requirement']);
        $this->assertStringContainsString('level 4 of 5', $in['requirement']);
        $this->assertSame(4, $m[0]['competencies'][0]['proficiency_level'], 'mapped at the level the role needs');
    }

    public function test_a_competency_no_role_needs_is_left_for_a_person_with_the_reason_and_never_attempted(): void
    {
        DB::table('competency')->insert(['sub_institute_id' => 1, 'name' => 'Orphan', 'description' => null, 'status' => '1']);
        DB::table('s_user_jobrole')->insert(['sub_institute_id' => 1, 'jobrole' => 'Ghost', 'department' => 'Nowhere', 'department_id' => 99]);
        DB::table('competency')->insert(['sub_institute_id' => 1, 'name' => 'Ghost only', 'description' => null, 'status' => '1']);
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => 1, 'jobrole_id' => 3, 'competency_id' => 7, 'required_proficiency' => 3, 'is_mandatory' => 1]);
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true, 'batch' => 3], $this->scope());
        $out = $pilot->runOnce(1);

        $this->assertCount(2, $out['created'], 'only the two competencies whose department is known');
        $waiting = array_column($pilot->status($this->scope())['waiting'], null, 'name');
        $this->assertSame('blocked', $waiting['Orphan']['state']);
        $this->assertStringContainsString('No job role', $waiting['Orphan']['reason']);
        $this->assertSame('blocked', $waiting['Ghost only']['state']);
        $this->assertStringContainsString('no department', $waiting['Ghost only']['reason']);
    }

    public function test_it_does_nothing_while_off_and_prepares_only_the_chosen_batch_when_on(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $this->assertFalse($pilot->runOnce(1)['ran']);

        $pilot->configure(['enabled' => true, 'batch' => 1], $this->scope());
        $out = $pilot->runOnce(1);

        $this->assertTrue($out['ran']);
        $this->assertCount(1, $out['created']);
        $this->assertSame('Needs course A', $p[0] ? $this->nameOf($p[0]['requirement']) : '');
        $this->assertSame(1, $p[0]['department_id']);
        // the competency itself is always the primary mapped competency, whatever the model picked
        $this->assertSame(2, $m[0]['competencies'][0]['id']);
        $this->assertTrue($m[0]['competencies'][0]['is_primary']);
        $this->assertSame(['Needs course B'], array_column($pilot->status($this->scope())['waiting'], 'name'));
    }

    private function nameOf(string $requirement): string
    {
        preg_match('/competency "([^"]+)"/', $requirement, $x);

        return $x[1] ?? '';
    }

    public function test_a_competency_that_gets_a_course_is_not_made_again(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true, 'batch' => 3], $this->scope());
        $first = $pilot->runOnce(1);
        // the LMS fake does not write the map; the ledger alone must prevent a second course
        $second = $pilot->runOnce(1);

        $this->assertCount(2, $first['created']);
        $this->assertCount(0, $second['created']);
        $this->assertCount(2, $m);
    }

    public function test_a_model_failure_stops_the_cycle_records_the_reason_and_retries_later(): void
    {
        $p = []; $m = [];
        $fail = true;
        $pilot = new G2gCompetencyAutopilot(
            function ($scope, $in) use (&$fail) {
                if ($fail) {
                    throw new \RuntimeException('The model is over its daily limit.');
                }

                return ['status' => 'plan', 'plan' => ['title' => 'T', 'competencies' => []]];
            },
            function () use (&$m) {
                $m[] = 1;

                return ['status' => 'created', 'course_id' => 77];
            },
        );
        $pilot->configure(['enabled' => true, 'batch' => 3], $this->scope());
        $out = $pilot->runOnce(1);

        $this->assertSame([], $out['created']);
        $this->assertStringContainsString('over its daily limit', (string) $out['stopped']);
        $waiting = $pilot->status($this->scope())['waiting'];
        $this->assertSame('failed', $waiting[0]['state']);
        $this->assertSame('waiting', $waiting[1]['state'], 'the rest of the batch was not hammered');

        // the failed one is not retried straight away; the next one still gets its turn
        $fail = false;
        $again = $pilot->runOnce(1);
        $this->assertCount(1, $again['created']);
        $this->assertSame('Needs course B', $again['created'][0]['competency']);
        $this->assertSame('failed', $pilot->status($this->scope())['waiting'][0]['state']);
    }

    public function test_a_course_that_was_started_but_not_finished_is_kept_and_not_made_twice(): void
    {
        $made = 0;
        $pilot = new G2gCompetencyAutopilot(
            fn () => ['status' => 'plan', 'plan' => ['title' => 'T', 'competencies' => []]],
            function () use (&$made) {
                $made++;

                return ['status' => 'partial', 'course_id' => 55, 'message' => 'Stopped at "Capability mapping"'];
            },
        );
        $pilot->configure(['enabled' => true, 'batch' => 1], $this->scope());
        $pilot->runOnce(1);
        $pilot->runOnce(1);
        $pilot->runOnce(1);

        $this->assertSame(2, $made, 'one partial course per competency, never a second for the same one');
    }

    public function test_run_now_acts_as_the_administrator_who_pressed_it_and_reports_progress_counts(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['batch' => 1], $this->scope());   // saved, but NOT switched on

        $out = $pilot->start(1, $this->scope());

        $this->assertTrue($out['ran_here']);
        $this->assertCount(1, $out['created']);
        $s = $pilot->status($this->scope());
        $this->assertSame(5, $pilot->settings(1)['run_as']['user_id']);
        $this->assertNull($s['running']);
        $this->assertSame(['pending' => 1, 'failed' => 0, 'needs_person' => 0, 'created' => 1], $s['counts']);
    }

    public function test_the_screen_gets_every_competency_with_its_state_and_new_ones_are_marked(): void
    {
        DB::table('competency')->insert(['sub_institute_id' => 1, 'name' => 'Just added', 'description' => null, 'status' => '1', 'created_at' => now()->toDateTimeString()]);
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $before = $pilot->status($this->scope());

        $this->assertSame(4, $before['progress']['total']);
        $this->assertSame(1, $before['progress']['with_course']);   // the one that already had a course
        $byName = array_column($before['items'], null, 'name');
        $this->assertSame('existing', $byName['Covered']['state']);
        $this->assertSame('waiting', $byName['Needs course A']['state']);
        $this->assertTrue($byName['Just added']['new'], 'a competency created in the last 3 days is marked new');
        $this->assertFalse($byName['Covered']['new']);

        $pilot->configure(['enabled' => true, 'batch' => 1], $this->scope());
        $pilot->runOnce(1);
        $after = array_column($pilot->status($this->scope())['items'], null, 'name');

        $this->assertSame('waiting', $after['Needs course B']['state']);
        $this->assertSame(2, $pilot->status($this->scope())['progress']['with_course'], 'the one that already had a course, plus the one the autopilot just made');
    }

    public function test_the_screen_gets_the_flow_the_next_check_and_an_activity_log(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true, 'batch' => 1], $this->scope());
        $this->assertFalse($pilot->status($this->scope())['scheduler_ok'], 'switched on but no check has happened yet');
        $pilot->runOnce(1);
        $st = $pilot->status($this->scope());

        $this->assertTrue($st['scheduler_ok']);
        $this->assertSame(1, $st['flow']['waiting']);
        $this->assertGreaterThanOrEqual(0, $st['next_check']['seconds']);
        $this->assertLessThanOrEqual(900, $st['next_check']['seconds']);
        $this->assertSame(['created', 'checked', 'started'], array_column($st['log'], 'type'), 'newest first');
        $this->assertStringContainsString('Needs course A', $st['log'][2]['text']);
        $this->assertStringContainsString('Development for Support Engineer at level 4', $st['log'][1]['text']);
    }

    public function test_a_failed_competency_is_set_aside_with_its_reason_and_the_next_one_goes_on(): void
    {
        $made = [];
        $pilot = new G2gCompetencyAutopilot(
            function ($scope, $in) {
                if (str_contains($in['requirement'], 'Needs course A')) {
                    throw new \RuntimeException('The plan came back without any module.');   // not a quota problem
                }

                return ['status' => 'plan', 'plan' => ['title' => 'B course', 'competencies' => []]];
            },
            function ($plan) use (&$made) {
                $made[] = $plan['title'];

                return ['status' => 'created', 'course_id' => 88];
            },
        );
        $pilot->configure(['enabled' => true, 'batch' => 3], $this->scope());
        $out = $pilot->runOnce(1);

        $this->assertSame(['Needs course B'], array_column($out['created'], 'competency'), 'B was made although A failed first');
        $items = array_column($pilot->status($this->scope())['items'], null, 'name');
        $this->assertSame('failed', $items['Needs course A']['state']);
        $this->assertStringContainsString('without any module', $items['Needs course A']['reason']);
        $this->assertContains('failed', array_column($pilot->status($this->scope())['log'], 'type'));
    }

    public function test_an_organisation_that_switched_it_off_is_not_in_the_scheduled_list(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true], $this->scope());
        $this->assertSame([1], $pilot->enabledInstitutes());
        $pilot->configure(['enabled' => false], $this->scope());
        $this->assertSame([], $pilot->enabledInstitutes());
    }

    public function test_time_is_measured_forwards_old_competencies_are_not_new_and_a_silent_scheduler_is_noticed(): void
    {
        DB::table('competency')->where('id', 2)->update(['created_at' => now()->subDays(3)->toDateTimeString()]);
        DB::table('competency')->where('id', 3)->update(['created_at' => now()->subHour()->toDateTimeString()]);
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true, 'batch' => 1], $this->scope());
        $path = 'ai/g2g_competency_autopilot/1.json';

        $items = array_column($pilot->status($this->scope())['items'], null, 'name');
        $this->assertFalse($items['Needs course A']['new'], 'three days old is not new');
        $this->assertTrue($items['Needs course B']['new']);

        $s = json_decode(Storage::disk('local')->get($path), true);
        $s['last_run'] = ['at' => now()->subMinutes(30)->toIso8601String()];
        $s['attempts'][2] = ['status' => 'failed', 'count' => 1, 'at' => now()->subHours(4)->toIso8601String(), 'name' => 'Needs course A', 'reason' => 'x'];
        Storage::disk('local')->put($path, json_encode($s));

        $this->assertFalse($pilot->status($this->scope())['scheduler_ok'], 'no check for 30 minutes while switched on');
        $this->assertSame('Needs course A', $pilot->runOnce(1)['created'][0]['competency'] ?? '', 'a failure older than 3 hours is retried');
    }

    public function test_a_provider_problem_stops_the_cycle_costs_no_attempts_and_retry_failed_clears_the_failures(): void
    {
        $calls = 0;
        $pilot = new G2gCompetencyAutopilot(
            function () use (&$calls) {
                $calls++;

                throw new \RuntimeException('Course Outline Agent could not finish its part: DeepSeek refused the request (HTTP 402: Insufficient Balance).');
            },
            fn () => ['status' => 'created', 'course_id' => 1],
        );
        $pilot->configure(['enabled' => true, 'batch' => 3], $this->scope());
        $out = $pilot->runOnce(1);

        $this->assertSame(1, $calls, 'the second competency was not even tried: it would fail the same way');
        $this->assertSame(0, $pilot->settings(1)['attempts'][2]['count'], 'a provider problem is not the competency\'s fault');

        $pilot->configure(['retry_failed' => true], $this->scope());
        $this->assertSame([], $pilot->settings(1)['attempts'], 'cleared, so every failed one goes again at once');
    }
}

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
            $t->string('status')->default('1');
            $t->softDeletes();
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

    public function test_it_needs_an_administrator_and_a_real_department_before_it_can_be_switched_on(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);

        try {
            $pilot->configure(['enabled' => true], $this->scope(false));
            $this->fail('a non-administrator switched it on');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('administrator', $e->getMessage());
        }
        try {
            $pilot->configure(['enabled' => true], $this->scope());
            $this->fail('switched on without a department');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('department', $e->getMessage());
        }
        try {
            $pilot->configure(['department_id' => 2], $this->scope());   // another organisation's department
            $this->fail('accepted another organisation\'s department');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('does not belong', $e->getMessage());
        }
        $this->assertFalse($pilot->settings(1)['enabled']);
    }

    public function test_it_does_nothing_while_off_and_prepares_only_the_chosen_batch_when_on(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $this->assertFalse($pilot->runOnce(1)['ran']);

        $pilot->configure(['department_id' => 1, 'enabled' => true, 'batch' => 1], $this->scope());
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
        $pilot->configure(['department_id' => 1, 'enabled' => true, 'batch' => 3], $this->scope());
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
        $pilot->configure(['department_id' => 1, 'enabled' => true, 'batch' => 3], $this->scope());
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
        $pilot->configure(['department_id' => 1, 'enabled' => true, 'batch' => 1], $this->scope());
        $pilot->runOnce(1);
        $pilot->runOnce(1);
        $pilot->runOnce(1);

        $this->assertSame(2, $made, 'one partial course per competency, never a second for the same one');
    }

    public function test_run_now_acts_as_the_administrator_who_pressed_it_and_reports_progress_counts(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['department_id' => 1, 'batch' => 1], $this->scope());   // saved, but NOT switched on

        $out = $pilot->start(1, $this->scope());

        $this->assertTrue($out['ran_here']);
        $this->assertCount(1, $out['created']);
        $s = $pilot->status($this->scope());
        $this->assertSame(5, $pilot->settings(1)['run_as']['user_id']);
        $this->assertNull($s['running']);
        $this->assertSame(['pending' => 1, 'failed' => 0, 'needs_person' => 0, 'created' => 1], $s['counts']);
    }

    public function test_run_now_without_a_department_says_what_to_do(): void
    {
        $p = []; $m = [];
        $out = $this->pilot($p, $m)->start(1, $this->scope());

        $this->assertFalse($out['started']);
        $this->assertStringContainsString('Choose the department', $out['reason']);
    }

    public function test_an_organisation_that_switched_it_off_is_not_in_the_scheduled_list(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['department_id' => 1, 'enabled' => true], $this->scope());
        $this->assertSame([1], $pilot->enabledInstitutes());
        $pilot->configure(['enabled' => false], $this->scope());
        $this->assertSame([], $pilot->enabledInstitutes());
    }
}

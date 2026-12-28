<?php

namespace Tests\Feature;

use App\Services\Ai\AiRequestScope;
use App\Services\Lms\Builder\CourseSources\JobRoleSource;
use App\Services\Lms\Builder\G2gCompetencyAutopilot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The Job Role source: one course per role built from its tasks, and the report of what the course did and did not cover. In-memory only. */
class G2gJobRoleSourceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        Storage::fake('local');
        Schema::create('hrms_departments', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->string('department'); $t->softDeletes();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->string('jobrole'); $t->text('description')->nullable(); $t->integer('department_id')->nullable();
            $t->string('jobrole_category')->nullable(); $t->string('job_level')->nullable(); $t->string('status')->nullable(); $t->timestamp('created_at')->nullable(); $t->softDeletes();
        });
        Schema::create('s_user_jobrole_task', function ($t) {
            $t->increments('id'); $t->integer('jobrole_id'); $t->integer('sub_institute_id'); $t->string('critical_work_function')->nullable(); $t->text('task')->nullable(); $t->softDeletes();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->string('jobrole')->nullable(); $t->softDeletes();
        });
        Schema::create('competency', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->string('name'); $t->string('status')->default('1'); $t->softDeletes();
        });
        Schema::create('course_competency_map', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->integer('course_id'); $t->integer('competency_id');
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->increments('id'); $t->integer('sub_institute_id'); $t->integer('jobrole_id'); $t->integer('competency_id'); $t->integer('required_proficiency')->nullable();
        });
        DB::table('hrms_departments')->insert([['sub_institute_id' => 1, 'department' => 'Development'], ['sub_institute_id' => 1, 'department' => 'Sales']]);
        $role = fn (array $o) => $o + ['description' => null, 'department_id' => 0, 'jobrole_category' => null, 'job_level' => null, 'status' => null];
        DB::table('s_user_jobrole')->insert(array_map($role, [
            ['sub_institute_id' => 1, 'jobrole' => 'ML Engineer', 'description' => 'Builds models', 'department_id' => 1, 'jobrole_category' => 'Tech'],      // 1
            ['sub_institute_id' => 1, 'jobrole' => 'Sales Rep', 'department_id' => 2, 'jobrole_category' => 'Sales'],                                          // 2
            ['sub_institute_id' => 1, 'jobrole' => 'Retired role', 'department_id' => 1, 'status' => 'Inactive'],                                              // 3
            ['sub_institute_id' => 1, 'jobrole' => 'Nowhere role', 'department_id' => 0],                                                                      // 4
            ['sub_institute_id' => 2, 'jobrole' => 'Other org', 'department_id' => 1],                                                                         // 5
        ]));
        DB::table('s_user_jobrole_task')->insert([
            ['jobrole_id' => 1, 'sub_institute_id' => 1, 'critical_work_function' => 'Model building', 'task' => 'Train classification models on labelled datasets'],
            ['jobrole_id' => 1, 'sub_institute_id' => 1, 'critical_work_function' => 'Model building', 'task' => 'Deploy inference services to production clusters'],
            ['jobrole_id' => 1, 'sub_institute_id' => 1, 'critical_work_function' => 'Governance', 'task' => 'Audit fairness across demographic groups'],
        ]);
        DB::table('sub_std_map')->insert([['sub_institute_id' => 1, 'jobrole' => 'sales rep']]);
    }

    private function scope(): AiRequestScope
    {
        return new AiRequestScope(5, 'administrator', 1, [1], 3, null, false, false);
    }

    public function test_it_lists_live_roles_and_reads_coverage_from_the_courses_made_by_hand(): void
    {
        $s = new JobRoleSource();
        $this->assertSame(['ML Engineer', 'Sales Rep', 'Nowhere role'], array_column($s->items(1), 'name'));
        $this->assertSame([2 => 1], $s->courseMap(1), 'Sales Rep already has a course, matched by name');
    }

    public function test_context_carries_the_tasks_and_refuses_a_role_with_no_department(): void
    {
        $s = new JobRoleSource();
        $items = array_column($s->items(1), null, 'name');
        $x = $s->context(1, $items['ML Engineer']);
        $this->assertTrue($x['ok']);
        $this->assertSame(3, $x['tasks_total']);
        $this->assertSame('Development', $x['department']);
        $this->assertStringContainsString('Model building: Train classification', implode(' ', $s->promptLines($items['ML Engineer'], $x)));
        $this->assertFalse($s->context(1, $items['Nowhere role'])['ok']);
    }

    public function test_one_role_is_built_and_the_report_says_which_tasks_the_course_did_not_cover(): void
    {
        $planned = [];
        $pilot = new G2gCompetencyAutopilot(
            function ($scope, $in) use (&$planned) {
                $planned[] = $in;

                return ['status' => 'plan', 'plan' => ['title' => 'ML Engineer course', 'competencies' => [], 'modules' => [
                    ['title' => 'Training', 'description' => '', 'lessons' => [['title' => 'Train classification models', 'body' => 'Use labelled datasets']]],
                    ['title' => 'Serving', 'description' => 'Deploy inference services', 'lessons' => [['title' => 'Production clusters', 'body' => 'Deploy to production']]],
                ]]];
            },
            fn ($plan) => ['status' => 'created', 'course_id' => 300],
            new JobRoleSource(),
        );
        $pilot->configure(['enabled' => true, 'job' => ['requirement' => 'Course for ML Engineer', 'filters' => ['jobrole' => '1']]], $this->scope());

        $this->assertSame(['ML Engineer'], array_column($pilot->uncovered(1), 'name'), 'only the named role');
        $out = $pilot->runOnce(1, true, $this->scope());
        $this->assertSame(['ML Engineer'], array_column($out['created'], 'competency'));
        $this->assertStringContainsString('Audit fairness', $planned[0]['requirement'], 'the role\'s own tasks reach the planner');

        $r = $pilot->status($this->scope())['work_report'];
        $this->assertSame(1, $r['done']);
        $this->assertSame(3, $r['tasks']);
        $this->assertSame(2, $r['tasks_covered']);
        $this->assertSame('ML Engineer', $r['tasks_not_covered'][0]['item']);
        $this->assertStringContainsString('fairness', $r['tasks_not_covered'][0]['task']);
    }
}

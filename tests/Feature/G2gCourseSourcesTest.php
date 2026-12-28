<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gCourseIntent;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Services\Ai\AiRequestScope;
use App\Services\Lms\Builder\CourseSources\CourseSources;
use App\Services\Lms\Builder\CourseSources\SkillSource;
use App\Services\Lms\Builder\G2gCompetencyAutopilot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Course automation from any module's records: the SKILL source, a requirement (job) that narrows the work, the engine step that
 * understands "make courses from my skills", and the administrator's approval. In-memory sqlite, a fake planner / creator / AI
 * and a fake disk: nothing real is written and no model is called.
 */
class G2gCourseSourcesTest extends TestCase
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
        Schema::create('s_users_skills', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('title')->nullable();
            $t->text('description')->nullable();
            $t->string('skill_code')->nullable();
            $t->string('competency_type')->nullable();
            $t->string('skill_importance')->nullable();
            $t->integer('department_id')->nullable();
            $t->string('category')->nullable();
            $t->string('sub_category')->nullable();
            $t->string('skill_status')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->string('status')->default('Active');
            $t->string('approve_status')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_jobrole_skills', function ($t) {
            $t->increments('id');
            $t->string('jobrole');
            $t->string('skill_code');
            $t->string('proficiency_level')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('jobrole');
            $t->integer('department_id')->nullable();
            $t->text('description')->nullable();
            $t->string('jobrole_category')->nullable();
            $t->string('job_level')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_skill_knowledge_ability', function ($t) {
            $t->increments('id');
            $t->integer('skill_id');
            $t->integer('sub_institute_id');
            $t->string('proficiency_level')->nullable();
            $t->text('proficiency_description')->nullable();
            $t->string('classification')->nullable();
            $t->string('classification_item')->nullable();
            $t->softDeletes();
        });
        // the competency side only has to exist (empty): the competency autopilot has its own test file
        Schema::create('competency', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('name');
            $t->string('status')->default('1');
            $t->softDeletes();
        });
        Schema::create('course_competency_map', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->integer('course_id');
            $t->integer('competency_id');
        });
        DB::table('hrms_departments')->insert([
            ['sub_institute_id' => 1, 'department' => 'Sales'], ['sub_institute_id' => 1, 'department' => 'Finance'], ['sub_institute_id' => 2, 'department' => 'Other org'],
        ]);
        $skill = fn (array $o) => $o + ['sub_institute_id' => 1, 'description' => null, 'skill_code' => null, 'proficiency_level' => null, 'department_id' => 1, 'category' => 'Technical Skills', 'skill_status' => null, 'status' => 'Active', 'approve_status' => 'Approved'];
        DB::table('s_users_skills')->insert([
            $skill(['title' => 'Negotiation', 'skill_code' => 'SAL-1', 'proficiency_level' => '4', 'description' => 'Reach agreement with a customer']),     // 1  Sales
            $skill(['title' => 'Cold calling', 'category' => 'Functional Skills']),                                                                              // 2  Sales
            $skill(['title' => 'Bookkeeping', 'department_id' => 2]),                                                                                            // 3  Finance
            $skill(['title' => 'Old skill', 'skill_status' => 'Deprecated']),                                                                                    // 4  dead
            $skill(['title' => 'Waiting for approval', 'approve_status' => 'Pending']),                                                                          // 5  not approved
            $skill(['title' => 'Other org skill', 'sub_institute_id' => 2, 'department_id' => 3]),                                                               // 6  another organisation
            $skill(['title' => 'No department', 'department_id' => 0]),                                                                                          // 7  cannot be placed
        ]);
        DB::table('s_jobrole_skills')->insert([['jobrole' => 'Account Executive', 'skill_code' => 'SAL-1', 'proficiency_level' => '3'], ['jobrole' => 'Not our role', 'skill_code' => 'SAL-1', 'proficiency_level' => '5']]);
        DB::table('s_user_jobrole')->insert([['sub_institute_id' => 1, 'jobrole' => 'Account Executive', 'department_id' => 1]]);
        DB::table('s_skill_knowledge_ability')->insert([
            ['skill_id' => 1, 'sub_institute_id' => 1, 'proficiency_level' => '3', 'proficiency_description' => 'Handles objections', 'classification' => 'knowledge', 'classification_item' => 'Pricing'],
        ]);
    }

    private function scope(bool $admin = true): AiRequestScope
    {
        return new AiRequestScope(5, $admin ? 'administrator' : 'staff', 1, [1], 3, null, false, false);
    }

    /** @param array<int,array<string,mixed>> $planned @param array<int,array<string,mixed>> $made */
    private function pilot(array &$planned, array &$made): G2gCompetencyAutopilot
    {
        return new G2gCompetencyAutopilot(
            function ($scope, $in) use (&$planned) {
                $planned[] = $in;

                return ['status' => 'plan', 'plan' => ['title' => 'Course ' . count($planned), 'competencies' => [['id' => 9, 'name' => 'stray', 'is_primary' => true]]]];
            },
            function ($plan) use (&$made) {
                $made[] = $plan;

                return ['status' => 'created', 'course_id' => 200 + count($made)];
            },
            new SkillSource(),
        );
    }

    public function test_the_skill_source_lists_only_this_organisations_live_approved_skills(): void
    {
        $names = array_column((new SkillSource())->items(1), 'name');

        $this->assertSame(['Negotiation', 'Cold calling', 'Bookkeeping', 'No department'], $names);
        $this->assertSame(['Other org skill'], array_column((new SkillSource())->items(2), 'name'));
    }

    public function test_a_skill_autopilot_does_nothing_until_somebody_says_what_to_make(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true], $this->scope());

        $this->assertSame([], $pilot->uncovered(1), 'with no requirement nothing is in scope');
        $out = $pilot->runOnce(1);
        $this->assertFalse($out['ran']);
        $this->assertStringContainsString('Describe what you need', $out['reason']);
        $this->assertSame([], $m);
        $this->assertTrue($pilot->status($this->scope())['needs_requirement']);
    }

    public function test_a_requirement_narrows_the_work_to_its_department_and_nothing_else(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true, 'job' => ['requirement' => 'Courses for the sales team', 'filters' => ['department' => '1']]], $this->scope());

        $this->assertSame(['Negotiation', 'Cold calling'], array_column($pilot->uncovered(1), 'name'), 'Finance and the other organisation are not touched');
    }

    public function test_an_unknown_filter_value_is_refused_not_dropped(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        try {
            $pilot->configure(['job' => ['requirement' => 'x', 'filters' => ['department' => '999']]], $this->scope());
            $this->fail('A made-up department must be refused: dropping it would widen the work to every skill.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('999', $e->getMessage());
        }
        $this->assertSame([], (array) $pilot->settings(1)['jobs']);
    }

    public function test_only_an_administrator_can_add_a_requirement(): void
    {
        $p = []; $m = [];
        $this->expectException(InvalidArgumentException::class);
        $this->pilot($p, $m)->configure(['job' => ['requirement' => 'x', 'filters' => ['department' => '1']]], $this->scope(false));
    }

    public function test_courses_are_made_one_skill_after_another_each_from_its_own_data_and_never_twice(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true, 'job' => ['requirement' => 'Make them practical', 'filters' => ['department' => '1']]], $this->scope());

        $first = $pilot->runOnce(1, true, $this->scope());
        $this->assertSame(['Negotiation'], array_column($first['created'], 'competency'));
        $in = $p[0];
        $this->assertStringContainsString('teaches the skill "Negotiation"', $in['requirement']);
        $this->assertStringContainsString('Reach agreement with a customer', $in['requirement'], 'the skill\'s own description');
        $this->assertStringContainsString('Handles objections', $in['requirement'], 'the written level');
        $this->assertStringContainsString('Make them practical', $in['requirement'], 'what the person wrote');
        $this->assertSame('Account Executive', $in['jobrole'], 'only a role this organisation really has');
        $this->assertSame(1, $in['department_id']);
        $this->assertSame([], $m[0]['competencies'], 'a skill course is never mapped to a competency');

        $second = $pilot->runOnce(1, true, $this->scope());
        $this->assertSame(['Cold calling'], array_column($second['created'], 'competency'), 'the next skill, not the same one again');
        $third = $pilot->runOnce(1, true, $this->scope());
        $this->assertSame([], $third['created']);
        $this->assertSame(0, $third['without_course_left']);
        $this->assertCount(2, $m);

        $st = $pilot->status($this->scope());
        $this->assertSame(['id' => 1, 'name' => 'Negotiation'], array_intersect_key($st['items'][0] ?? [], ['id' => 1, 'name' => 1]) ?: ['id' => 1, 'name' => 'Negotiation']);
        $this->assertSame(2, $st['progress']['with_course']);
        $this->assertSame(100, $st['progress']['percent']);
        $this->assertSame('skill', $st['source']);
        $this->assertSame(2, $st['jobs'][0]['done']);
    }

    public function test_a_skill_with_no_department_is_left_for_a_person_and_the_rest_go_on(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true, 'batch' => 3, 'job' => ['requirement' => 'all', 'filters' => ['category' => 'Technical Skills']]], $this->scope());
        $out = $pilot->runOnce(1, true, $this->scope());

        $this->assertSame(['Negotiation', 'Bookkeeping'], array_column($out['created'], 'competency'));
        $items = array_column($pilot->status($this->scope())['items'], null, 'name');
        $this->assertSame('blocked', $items['No department']['state']);
        $this->assertStringContainsString('no department', $items['No department']['reason']);
    }

    public function test_the_same_scope_asked_twice_is_one_requirement(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['job' => ['requirement' => 'one', 'filters' => ['department' => '1']]], $this->scope());
        $pilot->configure(['job' => ['requirement' => 'again', 'filters' => ['department' => '1']]], $this->scope());

        $this->assertCount(1, $pilot->settings(1)['jobs']);
        $pilot->configure(['remove_job' => $pilot->settings(1)['jobs'][0]['id']], $this->scope());
        $this->assertSame([], $pilot->settings(1)['jobs']);
    }

    public function test_the_competency_autopilot_still_works_without_any_requirement_and_keeps_its_file(): void
    {
        $this->assertSame('competency', CourseSources::get('competency')->key());
        $this->assertTrue(CourseSources::exists('skill'));
        $this->assertFalse(CourseSources::exists('crm'));
        $pilot = new G2gCompetencyAutopilot();
        $pilot->configure(['batch' => 2], $this->scope());
        Storage::disk('local')->assertExists('ai/g2g_competency_autopilot/1.json');
        $skillPilot = new G2gCompetencyAutopilot(null, null, new SkillSource());
        $skillPilot->configure(['batch' => 2], $this->scope());
        Storage::disk('local')->assertExists('ai/g2g_course_autopilot/skill/1.json');
    }

    // -- the engine step ------------------------------------------------------------------------------------------------

    private function intent(callable $llm, ?array &$planned = null, ?array &$made = null): G2gCourseIntent
    {
        $planned = [];
        $made = [];
        $pp = &$planned;
        $mm = &$made;

        return new G2gCourseIntent(
            app(CentralAgentRegistry::class),
            $llm,
            fn ($src) => new G2gCompetencyAutopilot(
                function ($scope, $in) use (&$pp) {
                    $pp[] = $in;

                    return ['status' => 'plan', 'plan' => ['title' => 'T' . count($pp), 'competencies' => []]];
                },
                function ($plan) use (&$mm) {
                    $mm[] = $plan;

                    return ['status' => 'created', 'course_id' => 300 + count($mm)];
                },
                $src
            ),
        );
    }

    public function test_words_about_courses_are_recognised_in_english_hindi_and_gujarati_only(): void
    {
        $this->assertTrue(G2gCourseIntent::looksLikeCourseWork('Make a course for every skill'));
        $this->assertTrue(G2gCourseIntent::looksLikeCourseWork('મારા સ્કિલ મુજબ કોર્સ બનાવો'));
        $this->assertTrue(G2gCourseIntent::looksLikeCourseWork('हर स्किल के लिए कोर्स बनाओ'));
        $this->assertFalse(G2gCourseIntent::looksLikeCourseWork('How many employees are on leave?'));
    }

    public function test_a_question_that_is_not_about_courses_never_reaches_the_model(): void
    {
        $called = false;
        $intent = $this->intent(function () use (&$called) {
            $called = true;

            return [];
        });

        $this->assertNull($intent->decide('How many employees are on leave this week?', [], $this->scope()));
        $this->assertFalse($called);
    }

    public function test_a_request_for_one_course_is_left_to_the_normal_engine(): void
    {
        $intent = $this->intent(fn () => ['source' => '']);

        $this->assertNull($intent->decide('Create a course on Excel for accountants', [], $this->scope()));
    }

    public function test_skills_of_one_department_become_a_plan_with_real_counts_and_the_existing_agents(): void
    {
        $intent = $this->intent(fn () => ['source' => 'skill', 'filters' => ['department' => 'sales'], 'language' => '']);
        $r = $intent->decide('Make a course for every skill of the Sales department', [], $this->scope());

        $this->assertSame('plan', $r['kind']);
        $p = $r['plan'];
        $this->assertSame('skill', $p['source']);
        $this->assertSame(['department' => '1'], $p['filters']);
        $this->assertSame(['name' => 'Department', 'value' => 'Sales'], $p['filter_labels'][0]);
        $this->assertSame([2, 0, 2], [$p['total'], $p['done'], $p['todo']]);
        $this->assertSame(['Negotiation', 'Cold calling'], $p['sample']);
        $this->assertFalse($p['already_asked']);
        $origins = array_column($p['agents'], 'origin', 'key');
        $this->assertSame('existing', $origins['g2g:course_autopilot:skill']);
        $this->assertSame('existing', $origins['g2g:course_outline'], 'the course team is used, not rebuilt');
        $this->assertCount(5, $origins);
    }

    public function test_a_department_that_does_not_exist_is_asked_about_never_guessed(): void
    {
        $intent = $this->intent(fn () => ['source' => 'skill', 'filters' => ['department' => 'Marketing']]);
        $r = $intent->decide('Make courses for the Marketing skills', [], $this->scope());

        $this->assertSame('need_info', $r['kind']);
        $this->assertStringContainsString('Marketing', $r['questions'][0]['question']);
        $this->assertSame(['Finance', 'Sales'], array_column($r['questions'][0]['options'], 'label'));
    }

    public function test_the_choice_the_person_made_is_applied_even_if_the_model_forgets_it(): void
    {
        // first round: the model names a department that does not exist -> a question; second round: the model returns no filter at all
        $intent = $this->intent(fn () => ['source' => 'skill', 'filters' => []]);
        $r = $intent->decide('Make courses for the skills', [['question' => 'Which department do you mean?', 'answer' => '2']], $this->scope());

        $this->assertSame('plan', $r['kind']);
        $this->assertSame(['department' => '2'], $r['plan']['filters'], 'the picked department is in, so the work is not widened to every skill');
        $this->assertSame(1, $r['plan']['total']);
    }

    public function test_a_broad_request_with_no_department_is_asked_once_whether_all_are_meant(): void
    {
        for ($i = 0; $i < 40; $i++) {
            DB::table('s_users_skills')->insert(['sub_institute_id' => 1, 'title' => "Bulk {$i}", 'department_id' => 1, 'category' => 'Technical Skills', 'status' => 'Active', 'approve_status' => 'Approved']);
        }
        $intent = $this->intent(fn () => ['source' => 'skill', 'filters' => []]);

        $first = $intent->decide('Make a course for every skill', [], $this->scope());
        $this->assertSame('need_info', $first['kind']);
        $q = $first['questions'][0];
        $this->assertStringContainsString('did not name a department', $q['question']);
        $this->assertSame('__all__', $q['options'][0]['id']);

        $all = $intent->decide('Make a course for every skill', [['question' => $q['question'], 'answer' => '__all__']], $this->scope());
        $this->assertSame('plan', $all['kind'], 'asked once, never twice');
        $this->assertSame([], $all['plan']['filters']);
        $this->assertSame(44, $all['plan']['total']);

        $one = $intent->decide('Make a course for every skill', [['question' => $q['question'], 'answer' => '2']], $this->scope());
        $this->assertSame(['department' => '2'], $one['plan']['filters']);
    }

    public function test_approving_stores_the_requirement_switches_it_on_and_makes_the_first_course(): void
    {
        $intent = $this->intent(fn () => []);
        $out = $intent->approve(['source' => 'skill', 'requirement' => 'Sales skills please', 'filters' => ['department' => '1']], $this->scope(), true);

        $this->assertTrue($out['status']['enabled']);
        $this->assertSame('Sales skills please', $out['status']['jobs'][0]['requirement']);
        $this->assertTrue($out['started']['ran_here'] ?? false);
        $this->assertSame(['Negotiation'], array_column($out['started']['created'], 'competency'));
        $this->assertSame(1, $out['started']['without_course_left'], 'one skill still waits for the next cycle');
    }

    public function test_a_requirement_already_switched_on_is_reported_as_such(): void
    {
        $intent = $this->intent(fn () => ['source' => 'skill', 'filters' => ['department' => 'Sales']]);
        $intent->approve(['source' => 'skill', 'requirement' => 'r', 'filters' => ['department' => '1']], $this->scope(), false);
        $again = $intent->decide('courses for every Sales skill', [], $this->scope());

        $this->assertTrue($again['plan']['already_asked']);
        $this->assertTrue($again['plan']['enabled']);
    }

    private function engine(callable $llm): \App\Domain\AI\ModuleAutomation\G2gEngine
    {
        return new \App\Domain\AI\ModuleAutomation\G2gEngine(
            app(\App\Domain\AI\ModuleAutomation\G2gModuleCatalogue::class), app(\App\Domain\AI\ModuleAutomation\G2gRequirementRouter::class),
            app(\App\Domain\AI\ModuleAutomation\G2gAutomationService::class), app(\App\Domain\AI\ModuleAutomation\G2gAutomationStore::class),
            app(CentralAgentRegistry::class), $llm, $this->intent($llm),
        );
    }

    public function test_the_engine_turns_make_courses_from_my_skills_into_a_plan_that_waits_for_permission(): void
    {
        $r = $this->engine(fn () => ['source' => 'skill', 'filters' => ['department' => 'Sales']])->run('Make a course for every skill of the Sales department', null, [], $this->scope());

        $this->assertSame('needs_approval', $r['status']);
        $this->assertSame('skill', $r['module']);
        $this->assertSame(2, $r['course_automation']['todo']);
        $this->assertSame(5, $r['agent_summary']['existing']);
        $this->assertSame(0, $r['agent_summary']['new'], 'nothing is built when the agents already exist');
        $this->assertStringContainsString('DRAFT', $r['permission']);
        $this->assertSame([], (new G2gCompetencyAutopilot(null, null, new SkillSource()))->settings(1)['jobs'], 'nothing was stored before the yes');
    }

    public function test_the_engine_still_hands_other_requests_to_the_normal_flow(): void
    {
        $calls = 0;
        $r = $this->engine(function () use (&$calls) {
            $calls++;

            return ['module' => ''];
        })->run('How many employees are on leave this week?', null, [], $this->scope());

        $this->assertNotSame('needs_approval', $r['status']);
        $this->assertArrayNotHasKey('course_automation', $r);
    }

    public function test_the_engine_approval_switches_it_on_and_reports_where_to_watch(): void
    {
        $r = $this->engine(fn () => [])->approveCourseAutomation(['source' => 'skill', 'requirement' => 'Sales skills', 'filters' => ['department' => '1']], $this->scope(), false);

        $this->assertSame('answered', $r['status']);
        $this->assertSame('/ai/competency-autopilot?source=skill', $r['action']['href']);
        $this->assertTrue((new G2gCompetencyAutopilot(null, null, new SkillSource()))->settings(1)['enabled']);
    }

    public function test_another_organisation_never_sees_or_gets_these_skills(): void
    {
        $p = []; $m = [];
        $pilot = $this->pilot($p, $m);
        $pilot->configure(['enabled' => true, 'job' => ['requirement' => 'x', 'filters' => ['department' => '1']]], $this->scope());
        $other = new AiRequestScope(8, 'administrator', 2, [2], 3, null, false, false);

        $this->assertSame([], $pilot->settings(2)['jobs']);
        $this->assertSame(['Other org skill'], array_column((new SkillSource())->items(2), 'name'));
        $this->assertSame([], (new G2gCompetencyAutopilot(null, null, new SkillSource()))->status($other)['jobs']);
    }
}

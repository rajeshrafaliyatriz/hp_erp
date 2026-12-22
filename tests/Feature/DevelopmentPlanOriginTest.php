<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\DevelopmentPlanController;
use App\Support\Competency\PlanOrigin;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A development plan remembers its competency, where the person started, where it must get to, and where it came from (PL1; review points #4 and #23; gap GAP19).
 *
 * Until now a plan could name one competency (the form never sent it), and gaps were recalculated live with nothing stored - so when a plan was finished nobody could say what had
 * changed. The plan now keeps the competency, the person's STARTING LEVEL when it was made, the TARGET level, and its SOURCE word. The three new columns come from the DRAFT
 * migration, which this test runs itself, so the code and the migration cannot drift apart.
 *
 * The REAL `store`, `update`, `show` and `index` are driven on in-memory sqlite; only the login lookup is replaced by a subclass. Tenant ids 6801 / 6802 are sentinels.
 *
 * What is pinned, and why:
 *  - post then read: the four things posted come back exactly, each in ITS column, in `show` and in the list (silent data loss is the failure this module keeps having);
 *  - the starting level and target are recorded by the SERVER from the one roll-up and the role's requirement when the request names none; nobody rated = NULL, never 0;
 *  - an edit that does not carry the keys leaves them; one key moves only itself; an empty value clears one; moving the plan to another competency records the numbers again;
 *  - the columns are NOT there yet (a back end deployed before the migration): store / update / show / list answer exactly as before - no new key, no refusal for the new fields;
 *  - another organisation's competency is refused and nothing is written; another organisation's plan is not found; values off the 1-5 scale are refused, not cut.
 * The per-person read guards of QF22 are NOT re-tested here (DevelopmentPlanReadGuardTest and PlanRelatedReadGuardTest own them and run unchanged beside this file).
 */
class DevelopmentPlanOriginTest extends TestCase
{
    private const T = 6801;

    private const OTHER = 6802;

    private const ADMIN = 11;       // administrator of T: the caller

    private const EMP = 12;         // employee of T: the person plans are for, rated on COMP

    private const EMP2 = 13;        // employee of T nobody has rated

    private const OUTSIDER = 21;    // employee of ANOTHER organisation

    private const COMP = 701;       // competency of T, two equal items
    private const COMP_B = 702;     // another competency of T, one item
    private const COMP_FOREIGN = 703; // competency of OTHER
    private const SKILL_ERA = 5;    // a number that is a SKILL of T and no competency of T

    private const ROLE = 3001;      // 'Developer' in T; requires COMP at level 4, COMP_B at level 5

    private const MIGRATION = '2027_01_10_090600_add_origin_columns_to_development_plans.php';

    /** The keys a plan answers with today, before this step: nothing may be added to them while the columns are absent. */
    private const ROW_KEYS = [
        'id', 'title', 'user_id', 'employee_name', 'employee_initials', 'employee_no', 'jobrole', 'department_id', 'department', 'status', 'status_label', 'progress',
        'start_date', 'due_date', 'start_date_label', 'due_date_label', 'approver_id', 'owner_name', 'owner_initials', 'approval_status', 'competency_id', 'framework_id',
        'career_path_id', 'completed_at',
    ];

    private const SHOW_KEYS = ['objective', 'focus_areas', 'career_path', 'next_milestone', 'action_counts'];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('user_name')->nullable();
            $t->string('employee_no')->nullable();
        });
        // the plans table exactly as it is BEFORE this step (the 25 columns dev and live both have)
        Schema::create('s_competency_development_plans', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title');
            $t->text('objective')->nullable();
            $t->text('focus_areas')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('career_path_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('status')->default('active');
            $t->unsignedTinyInteger('progress')->default(0);
            $t->date('start_date')->nullable();
            $t->date('due_date')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->unsignedBigInteger('approver_id')->nullable();
            $t->string('approval_status')->nullable();
            $t->unsignedBigInteger('mentor_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_plan_actions', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('plan_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->nullable();
            $t->date('due_date')->nullable();
            $t->integer('sequence')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('s_competency_career_paths', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('status')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('department')->nullable();
            $t->softDeletes();
        });
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name')->nullable();
            $t->string('action');
            $t->text('description')->nullable();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name')->nullable();
            $t->text('changes')->nullable();
            $t->timestamps();
        });
        // the engine's tables (the columns the roll-up and the name resolver read)
        Schema::create('competency', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code')->nullable();
            $t->string('name');
            $t->string('competency_type')->nullable();
            $t->string('status')->default('active');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title');
            $t->string('category')->nullable();
            $t->string('sub_category')->nullable();
            $t->string('competency_type')->nullable();
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type')->default('skill');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->decimal('weight', 5, 2)->default(1);
        });
        Schema::create('competency_kasba_rating', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->tinyInteger('rating');
            $t->dateTime('rated_at')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
        });

        foreach ([[self::ADMIN, 'administrator', self::T], [self::EMP, 'employee', self::T], [self::EMP2, 'employee', self::T], [self::OUTSIDER, 'employee', self::OTHER]] as [$id, $role, $tenant]) {
            DB::table('tbluserprofilemaster')->insert(['id' => 800 + $id, 'sub_institute_id' => $tenant, 'name' => $role, 'role_key' => $role]);
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'user_profile_id' => 800 + $id, 'first_name' => 'P' . $id, 'last_name' => 'X']);
        }
        DB::table('s_user_jobrole')->insert(['id' => self::ROLE, 'sub_institute_id' => self::T, 'jobrole' => 'Developer']);

        // COMP: two equal items; EMP rated 2 and 3 -> level 2.5. COMP_B: one item nobody rated. COMP_FOREIGN belongs to the other organisation.
        DB::table('competency')->insert([
            ['id' => self::COMP, 'sub_institute_id' => self::T, 'code' => 'C1', 'name' => 'Stakeholder Management', 'competency_type' => 'Leadership'],
            ['id' => self::COMP_B, 'sub_institute_id' => self::T, 'code' => 'C2', 'name' => 'Negotiation', 'competency_type' => null],
            ['id' => self::COMP_FOREIGN, 'sub_institute_id' => self::OTHER, 'code' => 'C3', 'name' => 'Another organisation competency', 'competency_type' => null],
        ]);
        DB::table('s_users_skills')->insert(['id' => self::SKILL_ERA, 'sub_institute_id' => self::T, 'title' => 'Business Continuity Management']);
        DB::table('competency_kasba_item')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'competency_id' => self::COMP, 'item_label' => 'Item one', 'weight' => 1],
            ['id' => 2, 'sub_institute_id' => self::T, 'competency_id' => self::COMP, 'item_label' => 'Item two', 'weight' => 1],
            ['id' => 3, 'sub_institute_id' => self::T, 'competency_id' => self::COMP_B, 'item_label' => 'Item three', 'weight' => 1],
        ]);
        DB::table('competency_kasba_rating')->insert([
            ['sub_institute_id' => self::T, 'user_id' => self::EMP, 'kasba_item_id' => 1, 'rating' => 2, 'rated_at' => '2026-12-01 10:00:00'],
            ['sub_institute_id' => self::T, 'user_id' => self::EMP, 'kasba_item_id' => 2, 'rating' => 3, 'rated_at' => '2026-12-01 10:00:00'],
        ]);
        DB::table('jobrole_competency_map')->insert([
            ['sub_institute_id' => self::T, 'jobrole_id' => self::ROLE, 'competency_id' => self::COMP, 'required_proficiency' => 4],
            ['sub_institute_id' => self::T, 'jobrole_id' => self::ROLE, 'competency_id' => self::COMP_B, 'required_proficiency' => 5],
        ]);
    }

    /** Adds the three columns with the DRAFT migration - or, once the lead has moved it, the real one. */
    private function withOriginColumns(): void
    {
        $real = database_path('migrations/' . self::MIGRATION);
        $path = is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/E-pl1/migration-draft/' . self::MIGRATION);
        (require $path)->up();
    }

    private function controller(int $tenant = self::T, int $caller = self::ADMIN): DevelopmentPlanController
    {
        $controller = new class extends DevelopmentPlanController {
            public int $tenant = 0;

            public int $caller = 0;

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => $this->caller];
            }
        };
        $controller->tenant = $tenant;
        $controller->caller = $caller;

        return $controller;
    }

    private function reply($response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    private function makePlan(array $payload, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->store(Request::create('/x', 'POST', $payload + ['title' => 'A plan'])));
    }

    private function editPlan(int $id, array $payload, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->update(Request::create('/x', 'PUT', $payload), $id));
    }

    private function readPlan(int $id, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->show(Request::create('/x', 'GET'), $id));
    }

    private function listPlans(int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->index(Request::create('/x', 'GET')));
    }

    /** The five keys the origin adds, as `show` answers them. */
    private function origin(int $id, int $tenant = self::T): array
    {
        $data = $this->readPlan($id, $tenant)['body']['data'];

        return array_intersect_key($data, array_flip(['competency_id', 'competency_name', 'competency_source', 'starting_level', 'target_level', 'source']));
    }

    private function newPlanId(array $payload, int $tenant = self::T): int
    {
        $made = $this->makePlan($payload, $tenant);
        $this->assertSame(201, $made['status'], json_encode($made['body']));

        return (int) $made['body']['data']['id'];
    }

    // ---- post it, then read it back ----

    public function test_the_four_things_posted_come_back_exactly_each_in_its_own_column_in_show_and_in_the_list(): void
    {
        $this->withOriginColumns();

        $id = $this->newPlanId([
            'user_id_target' => self::EMP, 'jobrole' => 'Developer',
            'competency_id' => self::COMP, 'starting_level' => 2.25, 'target_level' => 4, 'source' => 'gap',
        ]);

        $this->assertSame([
            'competency_id' => self::COMP, 'competency_name' => 'Stakeholder Management', 'competency_source' => 'competency',
            'starting_level' => 2.25, 'target_level' => 4, 'source' => 'gap',
        ], $this->origin($id), 'what was posted must come back, every key');

        $row = (array) DB::table('s_competency_development_plans')->where('id', $id)->first();
        $this->assertSame(self::COMP, (int) $row['competency_id']);
        $this->assertEqualsWithDelta(2.25, (float) $row['starting_level'], 0.0001);
        $this->assertSame(4, (int) $row['target_level']);
        $this->assertSame('gap', $row['source']);

        $listed = collect($this->listPlans()['body']['data'])->firstWhere('id', $id);
        $this->assertSame(2.25, $listed['starting_level']);
        $this->assertSame(4, $listed['target_level']);
        $this->assertSame('gap', $listed['source']);
        $this->assertSame('Stakeholder Management', $listed['competency_name']);
    }

    public function test_a_saved_number_that_is_a_skill_is_named_the_qf3_way_and_never_left_blank(): void
    {
        $this->withOriginColumns();
        // older plans hold a skill id (tenant 1's seeded plans do); the id 5 is a skill of this organisation and no competency of it
        $id = (int) DB::table('s_competency_development_plans')->insertGetId([
            'sub_institute_id' => self::T, 'title' => 'Seeded', 'user_id' => self::EMP, 'competency_id' => self::SKILL_ERA, 'created_at' => '2026-03-01 10:00:00',
        ]);
        $lost = (int) DB::table('s_competency_development_plans')->insertGetId([
            'sub_institute_id' => self::T, 'title' => 'Points at nothing', 'user_id' => self::EMP, 'competency_id' => 9999, 'created_at' => '2026-03-01 10:00:00',
        ]);

        $this->assertSame('Business Continuity Management', $this->origin($id)['competency_name']);
        $this->assertSame('skill', $this->origin($id)['competency_source']);
        $this->assertSame('Unknown competency (id 9999)', $this->origin($lost)['competency_name']);
        $this->assertNull($this->origin($id)['starting_level'], 'an older plan never recorded a level and is not given one');

        // handing that older plan to somebody else must not measure the competency that merely shares its number (here: none, but in tenant 1 there is one)
        $this->assertSame(200, $this->editPlan($id, ['user_id_target' => self::EMP2])['status']);
        $this->assertSame([self::SKILL_ERA, 'Business Continuity Management', null, null], [
            $this->origin($id)['competency_id'], $this->origin($id)['competency_name'], $this->origin($id)['starting_level'], $this->origin($id)['target_level'],
        ]);
    }

    public function test_the_two_shapes_the_screens_post_work_and_say_where_they_came_from_only_when_they_say_so(): void
    {
        $this->withOriginColumns();

        // the Employee Profile dialog (paths 3 and 4): title, user_id, jobrole, due date, status - no competency, and (until REQUEST 1) no source
        $profile = ['title' => 'Development Plan: P12 X', 'user_id' => self::EMP, 'jobrole' => 'Developer', 'due_date' => '2027-01-31', 'status' => 'active'];
        $plain = $this->newPlanId($profile);
        $this->assertSame(
            ['competency_id' => null, 'competency_name' => null, 'competency_source' => null, 'starting_level' => null, 'target_level' => null, 'source' => null],
            $this->origin($plain)
        );
        $this->assertSame(self::EMP, $this->readPlan($plain)['body']['data']['user_id'], 'the person is still recorded from `user_id`');
        $this->assertSame('manual', $this->origin($this->newPlanId($profile + ['source' => 'manual']))['source']);

        // the Workspace form (paths 1 and 2) with the new picker: user_id_target + competency_id + source, and NO level - the server records them
        $workspace = $this->newPlanId([
            'title' => 'Systems plan', 'user_id_target' => self::EMP, 'jobrole' => 'Developer', 'status' => 'active', 'start_date' => '2026-12-05', 'due_date' => '2027-03-01',
            'objective' => 'Lead a project', 'focus_areas' => 'Negotiation, Delivery', 'competency_id' => self::COMP, 'source' => 'manual',
        ]);
        $this->assertSame(
            ['competency_id' => self::COMP, 'competency_name' => 'Stakeholder Management', 'competency_source' => 'competency', 'starting_level' => 2.5, 'target_level' => 4, 'source' => 'manual'],
            $this->origin($workspace)
        );
    }

    // ---- the server knows the levels ----

    public function test_without_levels_in_the_request_the_server_records_them_from_the_engine_and_never_writes_zero(): void
    {
        $this->withOriginColumns();

        // EMP rated 2 and 3 on COMP's two equal items -> 2.5; the role Developer requires level 4
        $rated = $this->newPlanId(['user_id_target' => self::EMP, 'jobrole' => 'Developer', 'competency_id' => self::COMP]);
        $this->assertSame(2.5, $this->origin($rated)['starting_level']);
        $this->assertSame(4, $this->origin($rated)['target_level']);
        $this->assertNull($this->origin($rated)['source'], 'nothing said where it came from');

        // EMP2 was never rated: the level is NOT MEASURED (null), not a score of 0 - and the role still has a target
        $unrated = $this->newPlanId(['user_id_target' => self::EMP2, 'jobrole' => 'Developer', 'competency_id' => self::COMP]);
        $this->assertNull($this->origin($unrated)['starting_level']);
        $this->assertSame(4, $this->origin($unrated)['target_level']);

        // a level the request carries wins over the engine
        $typed = $this->newPlanId(['user_id_target' => self::EMP, 'jobrole' => 'Developer', 'competency_id' => self::COMP, 'starting_level' => 1, 'target_level' => 5]);
        $this->assertSame(1, $this->origin($typed)['starting_level'], 'a whole number travels as a whole number');
        $this->assertSame(5, $this->origin($typed)['target_level']);

        // no competency, nothing to measure
        $none = $this->newPlanId(['user_id_target' => self::EMP, 'jobrole' => 'Developer']);
        $this->assertSame(
            ['competency_id' => null, 'competency_name' => null, 'competency_source' => null, 'starting_level' => null, 'target_level' => null, 'source' => null],
            $this->origin($none)
        );
    }

    // ---- an edit never blanks what it did not carry ----

    public function test_an_edit_without_the_keys_leaves_them_one_key_moves_only_itself_and_empty_clears_one(): void
    {
        $this->withOriginColumns();
        $id = $this->newPlanId(['user_id_target' => self::EMP, 'jobrole' => 'Developer', 'competency_id' => self::COMP, 'starting_level' => 2.25, 'target_level' => 4, 'source' => 'gap']);
        $kept = $this->origin($id);

        // an older front end: a rename and a new due date, none of the new keys
        $this->assertSame(200, $this->editPlan($id, ['title' => 'Renamed', 'due_date' => '2027-03-01'])['status']);
        $this->assertSame($kept, $this->origin($id), 'an edit without the keys must not blank them');

        // one key: only that key moves
        $this->assertSame(200, $this->editPlan($id, ['source' => 'manual'])['status']);
        $this->assertSame(array_replace($kept, ['source' => 'manual']), $this->origin($id));

        // an empty value (what a form sends to clear; null is what ConvertEmptyStringsToNull makes of it) clears that one and only that one
        $this->assertSame(200, $this->editPlan($id, ['target_level' => null, 'source' => ''])['status']);
        $after = $this->origin($id);
        $this->assertNull($after['target_level']);
        $this->assertNull($after['source']);
        $this->assertSame(2.25, $after['starting_level']);
        $this->assertSame(self::COMP, $after['competency_id']);

        // the audit row names the change in the owner's words
        $log = DB::table('s_competency_activity_log')->where('action', 'updated_development_plan')->orderByDesc('id')->first();
        $labels = array_column(json_decode((string) $log->changes, true), 'label');
        $this->assertContains('Target Level', $labels);
        $this->assertContains('Plan Source', $labels);
    }

    public function test_moving_the_plan_to_another_competency_records_the_numbers_again_and_an_unrelated_edit_keeps_them(): void
    {
        $this->withOriginColumns();
        $id = $this->newPlanId(['user_id_target' => self::EMP, 'jobrole' => 'Developer', 'competency_id' => self::COMP]);
        $this->assertSame([2.5, 4], [$this->origin($id)['starting_level'], $this->origin($id)['target_level']]);

        // an edit that does not touch the competency or the person keeps what was recorded - even after the engine's answer has moved on
        DB::table('competency_kasba_rating')->where('kasba_item_id', 1)->update(['rating' => 5]);
        $this->assertSame(200, $this->editPlan($id, ['objective' => 'Reach the level'])['status']);
        $this->assertSame([2.5, 4], [$this->origin($id)['starting_level'], $this->origin($id)['target_level']], 'the level when the plan was made does not drift');

        // COMP_B: EMP has no rating on it, the role requires 5 - the old numbers described another competency and are replaced
        $this->assertSame(200, $this->editPlan($id, ['competency_id' => self::COMP_B])['status']);
        $this->assertSame(['Negotiation', null, 5], [$this->origin($id)['competency_name'], $this->origin($id)['starting_level'], $this->origin($id)['target_level']]);

        // clearing the competency clears the two numbers with it
        $this->assertSame(200, $this->editPlan($id, ['competency_id' => null])['status']);
        $this->assertSame([null, null, null], [$this->origin($id)['competency_name'], $this->origin($id)['starting_level'], $this->origin($id)['target_level']]);
    }

    // ---- the columns are not there yet ----

    public function test_without_the_columns_every_answer_is_exactly_what_it_was_before_and_the_new_keys_are_ignored(): void
    {
        $this->assertFalse(PlanOrigin::available(), 'the plans table has no origin columns yet');

        // the new keys, even invalid ones, are ignored: no 422, no 500, nothing stored
        $id = $this->newPlanId(['user_id_target' => self::EMP, 'jobrole' => 'Developer', 'competency_id' => self::COMP, 'starting_level' => 99, 'target_level' => 'high', 'source' => 'bogus']);
        $this->assertSame(200, $this->editPlan($id, ['source' => 'bogus', 'target_level' => 77, 'objective' => 'Still saves'])['status']);

        $shown = $this->readPlan($id);
        $this->assertSame(200, $shown['status']);
        $this->assertEqualsCanonicalizing(array_merge(self::ROW_KEYS, self::SHOW_KEYS), array_keys($shown['body']['data']), 'not one new key while the columns are absent');
        $this->assertSame(self::COMP, $shown['body']['data']['competency_id'], 'the competency was always saved');
        $this->assertSame('Still saves', $shown['body']['data']['objective']);

        $listed = $this->listPlans();
        $this->assertSame(200, $listed['status']);
        $this->assertEqualsCanonicalizing(self::ROW_KEYS, array_keys($listed['body']['data'][0]));
        $this->assertFalse(Schema::hasColumn('s_competency_development_plans', 'source'), 'and nothing created the columns behind our back');
    }

    public function test_only_some_of_the_columns_also_reads_as_not_there_yet(): void
    {
        Schema::table('s_competency_development_plans', fn ($t) => $t->string('source', 30)->nullable());
        $this->assertFalse(PlanOrigin::available());
        $id = $this->newPlanId(['user_id_target' => self::EMP, 'competency_id' => self::COMP, 'source' => 'gap']);
        $this->assertArrayNotHasKey('source', $this->readPlan($id)['body']['data']);
    }

    // ---- tenants ----

    public function test_another_organisations_competency_is_refused_nothing_is_written_and_the_plans_own_older_id_may_be_re_sent(): void
    {
        $this->withOriginColumns();

        $refused = $this->makePlan(['user_id_target' => self::EMP, 'competency_id' => self::COMP_FOREIGN]);
        $this->assertSame(422, $refused['status']);
        $this->assertSame(0, DB::table('s_competency_development_plans')->count(), 'a refused plan leaves no row');
        $this->assertSame(422, $this->makePlan(['user_id_target' => self::EMP, 'competency_id' => 424242])['status'], 'an id that is nobody\'s is refused too');

        $id = $this->newPlanId(['user_id_target' => self::EMP, 'competency_id' => self::COMP]);
        $this->assertSame(422, $this->editPlan($id, ['competency_id' => self::COMP_FOREIGN])['status']);
        $this->assertSame(self::COMP, $this->origin($id)['competency_id'], 'the plan is unchanged');

        // an older plan holds a skill-era id; an edit that carries the id it already has is not refused (the form never re-sends it, but another client may)
        $old = (int) DB::table('s_competency_development_plans')->insertGetId(['sub_institute_id' => self::T, 'title' => 'Seeded', 'user_id' => self::EMP, 'competency_id' => self::SKILL_ERA]);
        $this->assertSame(200, $this->editPlan($old, ['competency_id' => self::SKILL_ERA, 'title' => 'Seeded again'])['status']);

        // a deleted competency is refused
        DB::table('competency')->where('id', self::COMP_B)->update(['deleted_at' => now()]);
        $this->assertSame(422, $this->makePlan(['user_id_target' => self::EMP, 'competency_id' => self::COMP_B])['status']);
    }

    public function test_another_organisations_plan_is_not_found_and_nothing_changes(): void
    {
        $this->withOriginColumns();
        $id = $this->newPlanId(['user_id_target' => self::EMP, 'competency_id' => self::COMP, 'source' => 'gap']);

        $foreign = $this->controller(self::OTHER);
        $this->assertSame(404, $this->reply($foreign->update(Request::create('/x', 'PUT', ['source' => 'manual', 'competency_id' => null]), $id))['status']);
        $this->assertSame(404, $this->reply($foreign->show(Request::create('/x', 'GET'), $id))['status']);
        $this->assertSame('gap', $this->origin($id)['source']);
        $this->assertSame(self::COMP, $this->origin($id)['competency_id']);
        $this->assertSame([], $this->listPlans(self::OTHER)['body']['data'], 'and the other organisation\'s list does not carry it');
    }

    // ---- the scale ----

    public function test_a_value_off_the_scale_is_refused_not_cut_and_the_edge_values_are_kept_whole(): void
    {
        $this->withOriginColumns();

        foreach ([['starting_level' => 0.5], ['starting_level' => 5.01], ['target_level' => 0], ['target_level' => 6], ['target_level' => 2.5], ['source' => 'Manual'], ['source' => 'bogus']] as $bad) {
            $refused = $this->makePlan(['user_id_target' => self::EMP, 'competency_id' => self::COMP] + $bad);
            $this->assertSame(422, $refused['status'], json_encode($bad));
        }
        $this->assertSame(0, DB::table('s_competency_development_plans')->count(), 'nothing was written by any refused request');

        $low = $this->newPlanId(['user_id_target' => self::EMP, 'competency_id' => self::COMP, 'starting_level' => 1, 'target_level' => 1, 'source' => 'assessment']);
        $high = $this->newPlanId(['user_id_target' => self::EMP, 'competency_id' => self::COMP, 'starting_level' => 5, 'target_level' => 5, 'source' => 'career_path']);
        $this->assertSame([1, 1, 'assessment'], [$this->origin($low)['starting_level'], $this->origin($low)['target_level'], $this->origin($low)['source']]);
        $this->assertSame([5, 5, 'career_path'], [$this->origin($high)['starting_level'], $this->origin($high)['target_level'], $this->origin($high)['source']]);
        $this->assertSame(2.67, $this->origin($this->newPlanId(['user_id_target' => self::EMP, 'competency_id' => self::COMP, 'starting_level' => 2.666]))['starting_level'], 'two places, as the column holds');
    }

    // ---- the migration ----

    public function test_the_migration_adds_exactly_the_columns_the_code_uses_twice_over_and_takes_them_away_again(): void
    {
        $before = Schema::getColumnListing('s_competency_development_plans');

        $this->withOriginColumns();
        $this->withOriginColumns();   // repeatable: a second run adds nothing and does not fail

        $after = Schema::getColumnListing('s_competency_development_plans');
        $this->assertEqualsCanonicalizing(PlanOrigin::COLUMNS, array_values(array_diff($after, $before)));
        $this->assertTrue(PlanOrigin::available());
        $this->assertSame(0, DB::table('s_competency_development_plans')->count(), 'and it changed no data');

        $real = database_path('migrations/' . self::MIGRATION);
        $path = is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/E-pl1/migration-draft/' . self::MIGRATION);
        (require $path)->down();
        $this->assertEqualsCanonicalizing($before, Schema::getColumnListing('s_competency_development_plans'), 'down() removes only what up() added');
        $this->assertFalse(PlanOrigin::available());
    }
}

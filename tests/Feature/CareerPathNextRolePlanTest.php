<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\DevelopmentPlanController;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * PL3 (7 Dec 2026), "Plan this move": a plan started from the next step of a career path is saved through the EXISTING create endpoint, and what was posted comes back exactly.
 *
 * The payload below is the literal the plan form builds when it is opened prefilled by the next-step block (g2gv0 lib/competency/career-next-role.test.tsx pins the same object
 * from the form's side): the title, the person, the path, the objective, the competency of the first requirement that is not met, where the plan came from (`career_path`) and the
 * level the NEXT role asks of that competency (3). No new endpoint exists for this; the test proves the old one can carry it - post it, then read it back, every key.
 *
 * It also proves the reason the target level is sent: the server would record the person's CURRENT role's requirement for the competency as the plan's target, and a competency only the
 * next role needs has none, so the plan would be stored with no bar (PL2b could then never close it on the capability). The starting level is NOT sent: the server records the person's
 * level today from the same roll-up the reading used (2.0 here).
 */
class CareerPathNextRolePlanTest extends TestCase
{
    private const T = 6811;

    private const ADMIN = 11;

    private const ASHA = 12;

    private const R_DEV = 1001;

    private const R_SENIOR = 1002;

    private const COMP = 3001;

    private const MIGRATION = '2027_01_10_090600_add_origin_columns_to_development_plans.php';

    /** Exactly what the prefilled plan form posts (lib/competency/career-next-role.test.tsx). */
    private function payload(): array
    {
        return [
            'title' => 'Move to Senior Developer',
            'user_id_target' => (string) self::ASHA,
            'status' => 'active',
            'jobrole' => 'Developer',
            'career_path_id' => '501',
            'objective' => 'Prepare for the move from Developer to Senior Developer on the Engineering path. 2 of 5 requirements for Senior Developer are not met yet.',
            'competency_id' => self::COMP,
            'source' => 'career_path',
            'target_level' => 3,
        ];
    }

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
        // the plans table exactly as it is BEFORE the origin columns (the 25 columns dev and live both have)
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

        foreach ([[self::ADMIN, 'administrator'], [self::ASHA, 'employee']] as [$id, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => 800 + $id, 'sub_institute_id' => self::T, 'name' => $role, 'role_key' => $role]);
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => self::T, 'user_profile_id' => 800 + $id, 'first_name' => 'P' . $id, 'last_name' => 'X']);
        }
        DB::table('s_user_jobrole')->insert([['id' => self::R_DEV, 'sub_institute_id' => self::T, 'jobrole' => 'Developer'], ['id' => self::R_SENIOR, 'sub_institute_id' => self::T, 'jobrole' => 'Senior Developer']]);
        DB::table('s_competency_career_paths')->insert(['id' => 501, 'sub_institute_id' => self::T, 'name' => 'Engineering path', 'status' => 'active']);

        // the competency the NEXT role needs at level 3 and the CURRENT role does not mention; Asha is rated 2 on its one item
        DB::table('competency')->insert(['id' => self::COMP, 'sub_institute_id' => self::T, 'code' => 'C1', 'name' => 'Competency 1']);
        DB::table('competency_kasba_item')->insert(['id' => 1, 'sub_institute_id' => self::T, 'competency_id' => self::COMP, 'item_label' => 'Item one', 'weight' => 1]);
        DB::table('competency_kasba_rating')->insert(['sub_institute_id' => self::T, 'user_id' => self::ASHA, 'kasba_item_id' => 1, 'rating' => 2, 'rated_at' => '2026-12-01 10:00:00']);
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::T, 'jobrole_id' => self::R_SENIOR, 'competency_id' => self::COMP, 'required_proficiency' => 3]);
    }

    private function withOriginColumns(): void
    {
        $real = database_path('migrations/' . self::MIGRATION);
        $path = is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/E-pl1/migration-draft/' . self::MIGRATION);
        (require $path)->up();
    }

    private function controller(): DevelopmentPlanController
    {
        return new class extends DevelopmentPlanController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6811, 'user_id' => 11];
            }
        };
    }

    private function reply($response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    public function test_a_plan_started_from_the_next_step_comes_back_exactly_as_it_was_posted(): void
    {
        $this->withOriginColumns();

        $made = $this->reply($this->controller()->store(Request::create('/x', 'POST', $this->payload())));
        $this->assertSame(201, $made['status'], json_encode($made['body']));
        $id = (int) $made['body']['data']['id'];

        // read it back through the endpoint a screen would use
        $shown = $this->reply($this->controller()->show(Request::create('/x', 'GET'), $id))['body']['data'];
        $this->assertSame('Move to Senior Developer', $shown['title']);
        $this->assertSame(self::ASHA, (int) $shown['user_id']);
        $this->assertSame(501, (int) $shown['career_path_id']);
        $this->assertSame(self::COMP, (int) $shown['competency_id']);
        $this->assertSame('Competency 1', $shown['competency_name']);
        $this->assertSame($this->payload()['objective'], $shown['objective']);
        $this->assertSame('career_path', $shown['source'], 'where the plan came from');
        $this->assertSame(3, $shown['target_level'], "the level the NEXT role asks, as posted");
        $this->assertEquals(2.0, $shown['starting_level'], "the person's level today, recorded by the server from the one roll-up");

        // and in the stored row, each in its own column
        $row = (array) DB::table('s_competency_development_plans')->where('id', $id)->first();
        $this->assertSame(['career_path', 3, 501, self::COMP], [$row['source'], (int) $row['target_level'], (int) $row['career_path_id'], (int) $row['competency_id']]);
        $this->assertEqualsWithDelta(2.0, (float) $row['starting_level'], 0.0001);

        // the list says the same
        $listed = collect($this->reply($this->controller()->index(Request::create('/x', 'GET')))['body']['data'])->firstWhere('id', $id);
        $this->assertSame(['career_path', 3, 501], [$listed['source'], $listed['target_level'], (int) $listed['career_path_id']]);
    }

    public function test_without_the_target_level_the_server_would_store_no_bar_for_a_competency_only_the_next_role_needs(): void
    {
        $this->withOriginColumns();

        $payload = $this->payload();
        unset($payload['target_level']);

        $id = (int) $this->reply($this->controller()->store(Request::create('/x', 'POST', $payload)))['body']['data']['id'];

        $this->assertNull(DB::table('s_competency_development_plans')->where('id', $id)->value('target_level'), "the person's current role (Developer) requires nothing of this competency");
    }
}

<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\RoleSkillReferenceController;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsLegacyRatingWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * L1, track L1-B: who may PROMOTE (7 Dec 2026). The promote action is a role-requirement write, so it takes the lock the other Competency Framework writes take:
 * `capgate:/module/capability-intelligence/competency-framework@edit` - an administrator always, anybody else only with the EDIT right on that screen in the permission matrix, and a refusal that names
 * the screen. NOT an engine switch, so no extra HR Executive refusal. The organisation is the token's, never the request's.
 *
 * The route is registered here with the very middleware line the lead is asked to add to routes/api.php (HANDOFF, REQUESTS); the real controller, the real gate and real tokens run on in-memory tables.
 */
class RoleSkillPromoteGateTest extends TestCase
{
    use BuildsLegacyRatingWorld;
    use CreatesEventStore;

    private const URI = '/api/competency/role-skill-references/promote';

    private const LINK = '/module/capability-intelligence/competency-framework';

    private const MENU = 701;

    /** @var array<string,string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();
        Cache::flush();
        config(['competency.matrix_gates_off' => false, 'competency.matrix_gates_exempt_tenants' => []]);

        $this->buildRatingTables();
        $this->ratingWorld();
        Schema::table('tbluser', function ($t) {
            $t->unsignedInteger('is_admin')->default(0);
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('school_setup', function ($t) {
            $t->increments('id');
        });
        DB::table('school_setup')->insert(['id' => 1]);
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('menu_name')->nullable();
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
            $t->text('sub_institute_id')->nullable();
        });
        DB::table('tblmenumaster_g2g')->insert(['id' => self::MENU, 'menu_name' => 'Competency Framework', 'access_link' => self::LINK, 'status' => 1]);

        foreach ([[902, self::RT, 'HR', 'hr_manager', [1, 1, 1, 1]], [903, self::RT, 'HR view only', 'hr_manager', [1, 0, 0, 0]], [904, self::RT, 'Employee', 'employee', [1, 0, 0, 0]],
            [901, self::RT, 'Admin', 'administrator', [1, 0, 0, 0]], [907, self::RO, 'HR other org', 'hr_manager', [1, 1, 1, 1]]] as [$profile, $tenant, $name, $role, [$v, $a, $e, $d]]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'sub_institute_id' => $tenant, 'name' => $name, 'role_key' => $role]);
            DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => self::MENU, 'profile_id' => $profile, 'can_view' => $v, 'can_add' => $a, 'can_edit' => $e, 'can_delete' => $d, 'sub_institute_id' => (string) $tenant]);
        }
        foreach (['admin' => [1, 901, self::RT], 'hr' => [2, 902, self::RT], 'hr_view' => [3, 903, self::RT], 'employee' => [4, 904, self::RT], 'other_org' => [7, 907, self::RO]] as $key => [$id, $profile, $tenant]) {
            DB::table('tbluser')->insert(['id' => 800 + $id, 'user_name' => $key, 'first_name' => $key, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'is_admin' => 0]);
            $this->tokens[$key] = tbluserModel::findOrFail(800 + $id)->createToken('test')->plainTextToken;
        }

        foreach ([[301, 'Auditor', self::RT], [302, 'Chemist', self::RT], [401, 'Auditor', self::RO]] as [$id, $name, $tenant]) {
            DB::table('s_user_jobrole')->insert(['id' => $id, 'jobrole' => $name, 'sub_institute_id' => $tenant]);
        }
        foreach ([[1, self::RT, 301, 101, 3], [2, self::RT, 302, 101, 2], [3, self::RT, 301, 102, 4], [4, self::RO, 401, 201, 3]] as [$id, $tenant, $role, $skill, $level]) {
            DB::table('role_skill_reference')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'jobrole_id' => $role, 'skill_item_id' => $skill, 'required_level' => $level, 'run_id' => 'run-test', 'created_at' => now(), 'updated_at' => now()]);
        }

        // the very line the lead is asked to put in routes/api.php
        Route::post(self::URI, [RoleSkillReferenceController::class, 'promote'])->middleware('capgate:' . self::LINK . '@edit');
    }

    private function promoteAs(?string $who, array $ids)
    {
        return $this->postJson(self::URI, ['reference_ids' => $ids], $who === null ? [] : ['Authorization' => 'Bearer ' . $this->tokens[$who]]);
    }

    private function nothingWritten(): void
    {
        $this->assertSame(0, DB::table('jobrole_competency_map')->count());
        $this->assertSame(0, DB::table('competency')->where('code', 'SKILL-101')->count());
        $this->assertSame(0, DB::table('role_skill_reference')->whereNotNull('competency_id')->count());
    }

    public function test_without_a_token_or_without_the_right_nothing_is_promoted(): void
    {
        $this->promoteAs(null, [1])->assertStatus(401);
        $this->nothingWritten();

        $refused = $this->promoteAs('hr_view', [1]);
        $refused->assertStatus(403);
        $this->assertStringContainsString('edit rights on Competency Framework', (string) $refused->json('message'));
        $this->nothingWritten();

        $this->promoteAs('employee', [1])->assertStatus(403);
        $this->nothingWritten();
    }

    public function test_an_administrator_and_an_hr_manager_with_the_edit_right_can_promote_in_their_own_organisation(): void
    {
        $this->promoteAs('admin', [1])->assertStatus(201);
        $this->assertSame(1, DB::table('jobrole_competency_map')->where('sub_institute_id', self::RT)->where('jobrole_id', 301)->count());

        $this->promoteAs('hr', [2])->assertStatus(201);
        $this->assertSame(2, DB::table('jobrole_competency_map')->where('sub_institute_id', self::RT)->count());
        $this->assertSame(0, DB::table('jobrole_competency_map')->where('sub_institute_id', self::RO)->count());
    }

    public function test_the_organisation_is_the_tokens_never_the_requests(): void
    {
        // an HR manager of RO names a reference of RT, and puts RT in the body as well
        $response = $this->postJson(self::URI, ['reference_ids' => [1], 'sub_institute_id' => self::RT], ['Authorization' => 'Bearer ' . $this->tokens['other_org']]);

        $response->assertStatus(404);
        $this->nothingWritten();
        $this->assertSame(0, DB::table('competency')->where('sub_institute_id', self::RO)->count());
    }
}

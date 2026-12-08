<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireMatrixGate;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The matrix lock on the capability write endpoints (QF20, 5 Dec 2026; decisions DEC22 "matrix decides, admin always in" and DEC22b "on everywhere at deploy").
 *
 *     ->middleware('capgate:/module/capability-intelligence/competency-framework@edit')
 *
 * Allowed when the caller is an ADMINISTRATOR (the role, always - so nobody can lock the admin out; on live tenant 7 even the Admin profile holds view-only rows) OR their profile holds
 * the named right on the named screen in `tblgroupwise_rights_g2g`, decided by the same function every other matrix gate uses (App\Support\MenuRight). Anyone else gets a 403 that
 * NAMES THE SCREEN and the right, because that is a row an administrator can change - never "admins only".
 *
 * Measured before this existed (dev = live): the HR Manager holds view-only on all six Capability screens, so closing the endpoints with this lock stops HR editing until the rows are granted;
 * the same measurement shows 18 HR Manager profiles (one per organisation). Hence the emergency off-switch in config/competency.php (default NOT set).
 *
 * Runs the real middleware on in-memory tables, with real Sanctum tokens. Tenant ids are sentinels (6501 / 6502).
 */
class RequireMatrixGateTest extends TestCase
{
    private const TENANT = 6501;

    private const OTHER_TENANT = 6502;

    private const LINK = '/module/capability-intelligence/competency-framework';

    private const LINK_2 = '/module/capability-intelligence/capability-library';

    // profiles
    private const P_ADMIN = 901;        // role administrator, view-only rows (like live tenant 7)
    private const P_HR_RIGHTS = 902;    // hr_manager with add/edit/delete on the framework screen
    private const P_HR_VIEW = 903;      // hr_manager with view only (like today on every tenant)
    private const P_EMPLOYEE = 904;     // employee, view only
    private const P_NO_ROWS = 905;      // hr_executive, no rows at all
    private const P_DENIED = 906;       // hr_manager whose edit is explicitly DENIED for this person (individual deny beats the group grant)
    private const P_OTHER_ORG = 907;    // hr_manager of ANOTHER organisation holding the rights there

    private const MENU = 701;           // competency framework
    private const MENU_2 = 702;         // capability library

    /** @var array<string,string> user key => plain token */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();
        Cache::flush();
        config(['competency.matrix_gates_off' => false, 'competency.matrix_gates_exempt_tenants' => []]);

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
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

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => self::MENU, 'menu_name' => 'Competency Framework', 'access_link' => self::LINK, 'status' => 1],
            ['id' => self::MENU_2, 'menu_name' => 'Capability Library', 'access_link' => self::LINK_2, 'status' => 1],
        ]);

        $profiles = [
            [self::P_ADMIN, self::TENANT, 'Admin', 'administrator'],
            [self::P_HR_RIGHTS, self::TENANT, 'HR', 'hr_manager'],
            [self::P_HR_VIEW, self::TENANT, 'HR (view only)', 'hr_manager'],
            [self::P_EMPLOYEE, self::TENANT, 'Employee', 'employee'],
            [self::P_NO_ROWS, self::TENANT, 'HR Executive', 'hr_executive'],
            [self::P_DENIED, self::TENANT, 'HR (denied)', 'hr_manager'],
            [self::P_OTHER_ORG, self::OTHER_TENANT, 'HR other org', 'hr_manager'],
        ];
        foreach ($profiles as [$id, $tenant, $name, $role]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'role_key' => $role]);
        }

        // rights: admin view-only (the role carries it); HR with full rights on the framework screen; HR view-only; employee view-only; an explicit individual DENY on edit
        $this->rights(self::P_ADMIN, self::MENU, 1, 0, 0, 0, self::TENANT);
        $this->rights(self::P_HR_RIGHTS, self::MENU, 1, 1, 1, 1, self::TENANT);
        $this->rights(self::P_HR_VIEW, self::MENU, 1, 0, 0, 0, self::TENANT);
        $this->rights(self::P_EMPLOYEE, self::MENU, 1, 0, 0, 0, self::TENANT);
        $this->rights(self::P_DENIED, self::MENU, 1, 1, 1, 1, self::TENANT, ['right_edit' => 'deny']);
        $this->rights(self::P_OTHER_ORG, self::MENU, 1, 1, 1, 1, self::OTHER_TENANT);
        // the capability library: only HR-with-rights holds edit there
        $this->rights(self::P_HR_RIGHTS, self::MENU_2, 1, 0, 1, 0, self::TENANT);

        foreach ([
            'admin' => [1, self::P_ADMIN, self::TENANT],
            'hr_rights' => [2, self::P_HR_RIGHTS, self::TENANT],
            'hr_view' => [3, self::P_HR_VIEW, self::TENANT],
            'employee' => [4, self::P_EMPLOYEE, self::TENANT],
            'no_rows' => [5, self::P_NO_ROWS, self::TENANT],
            'denied' => [6, self::P_DENIED, self::TENANT],
            'other_org' => [7, self::P_OTHER_ORG, self::OTHER_TENANT],
        ] as $key => [$id, $profile, $tenant]) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => $key, 'first_name' => $key, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
            $this->tokens[$key] = tbluserModel::findOrFail($id)->createToken('test')->plainTextToken;
        }
    }

    private function rights(int $profile, int $menu, int $v, int $a, int $e, int $d, int $tenant, array $individual = []): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(array_merge([
            'menu_id' => $menu, 'profile_id' => $profile, 'can_view' => $v, 'can_add' => $a, 'can_edit' => $e, 'can_delete' => $d, 'sub_institute_id' => (string) $tenant,
        ], $individual));
    }

    /** Runs the middleware as $who against the given gate tokens; returns the response (200 "ok" when it let the request through). */
    private function through(?string $who, string ...$gate): Response
    {
        $request = Request::create('/api/competency/frameworks', 'POST');
        if ($who !== null) {
            $request->headers->set('Authorization', 'Bearer ' . ($this->tokens[$who] ?? $who));
        }

        return (new RequireMatrixGate())->handle($request, fn () => response('ok', 200), ...$gate);
    }

    private function body(Response $r): array
    {
        return json_decode((string) $r->getContent(), true) ?? [];
    }

    public function test_an_administrator_always_passes_even_with_view_only_rows(): void
    {
        $this->assertSame(200, $this->through('admin', self::LINK . '@edit')->getStatusCode());
        $this->assertSame(200, $this->through('admin', self::LINK . '@delete')->getStatusCode());
        $this->assertSame(200, $this->through('admin', self::LINK_2 . '@add')->getStatusCode(), 'a screen the admin has no row on at all');
    }

    public function test_a_profile_holding_the_right_on_that_screen_passes(): void
    {
        foreach (['add', 'edit', 'delete'] as $action) {
            $this->assertSame(200, $this->through('hr_rights', self::LINK . '@' . $action)->getStatusCode(), $action);
        }
    }

    public function test_hr_with_view_only_is_refused_and_the_refusal_names_the_screen_and_the_right(): void
    {
        $r = $this->through('hr_view', self::LINK . '@edit');

        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame('Your role does not have edit rights on Competency Framework. An administrator can grant them in Role & Permissions.', $this->body($r)['message']);
    }

    public function test_an_employee_is_refused(): void
    {
        $this->assertSame(403, $this->through('employee', self::LINK . '@add')->getStatusCode());
        $this->assertSame(403, $this->through('employee', self::LINK . '@delete')->getStatusCode());
    }

    public function test_a_profile_with_no_rows_at_all_is_refused(): void
    {
        $this->assertSame(403, $this->through('no_rows', self::LINK . '@edit')->getStatusCode());
    }

    public function test_the_right_is_per_screen_not_global(): void
    {
        // hr_rights holds edit on the capability library but NOT add there
        $this->assertSame(200, $this->through('hr_rights', self::LINK_2 . '@edit')->getStatusCode());
        $this->assertSame(403, $this->through('hr_rights', self::LINK_2 . '@add')->getStatusCode());
    }

    public function test_an_individual_deny_beats_the_group_grant(): void
    {
        $this->assertSame(403, $this->through('denied', self::LINK . '@edit')->getStatusCode());
        $this->assertSame(200, $this->through('denied', self::LINK . '@add')->getStatusCode(), 'only the denied action is closed');
    }

    public function test_any_one_of_several_listed_screens_is_enough(): void
    {
        // a write reachable from two screens: HR holds edit on the library but not on the framework screen
        $this->assertSame(200, $this->through('hr_rights', self::LINK_2 . '@edit', self::LINK . '@view')->getStatusCode());
        $this->assertSame(403, $this->through('hr_view', self::LINK . '@edit', self::LINK_2 . '@edit')->getStatusCode());
    }

    public function test_a_right_held_in_another_organisation_does_not_travel(): void
    {
        // the other organisation's HR holds the rights on its own rows; its person is judged by its own profile - and here its profile id has no row on the OTHER screen
        $this->assertSame(200, $this->through('other_org', self::LINK . '@edit')->getStatusCode(), 'its own rights work');
        $this->assertSame(403, $this->through('other_org', self::LINK_2 . '@edit')->getStatusCode(), 'and it has nothing on a screen it was never granted');
    }

    public function test_no_token_a_wrong_token_and_an_expired_token_are_401(): void
    {
        $this->assertSame(401, $this->through(null, self::LINK . '@edit')->getStatusCode());
        $this->assertSame(401, $this->through('999|not-a-real-secret', self::LINK . '@edit')->getStatusCode());

        DB::table('personal_access_tokens')->update(['expires_at' => now()->subDay()]);
        $this->assertSame(401, $this->through('admin', self::LINK . '@edit')->getStatusCode());
    }

    public function test_a_malformed_rule_fails_closed_with_500_never_open(): void
    {
        $this->assertSame(500, $this->through('admin')->getStatusCode(), 'empty rule');
        $this->assertSame(500, $this->through('admin', self::LINK . '@erase')->getStatusCode(), 'unknown action');
        $this->assertSame(500, $this->through('admin', 'competency-framework@edit')->getStatusCode(), 'not an access link');
        $this->assertSame(500, $this->through('admin', self::LINK)->getStatusCode(), 'a screen with no action: a write lock must never default to view');
        $this->assertSame('Access rule must be <screen link>@<action>: ' . self::LINK, $this->body($this->through('admin', self::LINK))['message']);
    }

    public function test_a_screen_that_does_not_exist_grants_nothing_to_anyone_but_the_admin_role(): void
    {
        $this->assertSame(403, $this->through('hr_rights', '/module/nowhere@edit')->getStatusCode());
        $this->assertSame(200, $this->through('admin', '/module/nowhere@edit')->getStatusCode());
    }

    public function test_the_emergency_off_switch_lets_everyone_through_and_is_off_by_default(): void
    {
        $this->assertSame(403, $this->through('employee', self::LINK . '@edit')->getStatusCode(), 'default: enforced');

        config(['competency.matrix_gates_off' => true]);
        $this->assertSame(200, $this->through('employee', self::LINK . '@edit')->getStatusCode(), 'off-switch set');
    }

    public function test_one_organisation_can_be_exempted_without_touching_the_others(): void
    {
        config(['competency.matrix_gates_exempt_tenants' => [self::TENANT]]);

        $this->assertSame(200, $this->through('employee', self::LINK . '@edit')->getStatusCode(), 'the exempted organisation');
        $this->assertSame(403, $this->through('other_org', self::LINK_2 . '@edit')->getStatusCode(), 'another organisation is still locked');
    }

    public function test_the_shipped_configuration_enforces_everywhere(): void
    {
        // Read the file itself: setUp() overrides the live config so each test controls the switches.
        $shipped = require base_path('config/competency.php');

        $this->assertFalse($shipped['matrix_gates_off'], 'the off-switch is not set by default');
        $this->assertSame([], $shipped['matrix_gates_exempt_tenants'], 'nobody is exempt by default');
    }
}

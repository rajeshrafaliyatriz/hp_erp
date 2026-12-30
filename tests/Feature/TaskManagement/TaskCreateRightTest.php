<?php

namespace Tests\Feature\TaskManagement;

use App\Services\TaskManagement\TaskCreateRight;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\TaskReadersWorld;
use Tests\TestCase;

/**
 * Who may create a task from the "Needs your attention" card (30 Dec 2026): the `can_create` flag of GET /api/task-management/finding-tasks, decided by Role and Permissions
 * (Add on the Task Management Dashboard row; an administrator always), through the real route with real Sanctum tokens and real rights rows (the tables are the real ones' shape).
 *
 * The precedence itself (individual deny, group, the organisation's own row over a legacy one) belongs to App\Support\MenuRight and is tested there and in MenuRightsEnforcementTest; here
 * it is only proved to be the precedence this flag USES, by a case each: a flag that re-implemented it would pass the plain cases and fail these.
 *
 * Profiles 96531 and 96532 are used by no other test: RoleKey caches a profile's role for the life of the process.
 */
class TaskCreateRightTest extends TestCase
{
    use TaskReadersWorld;
    use BuildsRightsTables;

    private const FP = 'hr.task_workflow:overdue:t1:organization0:';

    private const HR = 96531;

    private const HEAD = 96532;

    private int $hr;

    private int $head;

    private int $module;

    private int $menu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReadersWorld();

        $this->buildRightsTables();

        // The idempotency table the lookup reads, as database/migrations/2026_08_04_140000_create_task_management_support_tables.php shapes it.
        Schema::dropIfExists('task_management_idempotency_keys');
        Schema::create('task_management_idempotency_keys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('idempotency_key', 100);
            $t->unsignedBigInteger('task_id');
            $t->timestamp('created_at')->nullable();
            $t->unique(['sub_institute_id', 'idempotency_key'], 'tm_idem_tenant_key_unique');
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => self::HR, 'name' => 'HR', 'role_key' => 'hr_manager'],
            ['id' => self::HEAD, 'name' => 'Department Head', 'role_key' => 'department_head'],
        ]);
        $this->hr = $this->person('Hana', 'HR', self::HR, $this->T);
        $this->head = $this->person('Hugo', 'Head', self::HEAD, $this->T);

        $this->module = (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Task Management', 'access_link' => '/module/task-management']);
        $this->menu = (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Task Management Dashboard', 'parent_id' => $this->module, 'access_link' => TaskCreateRight::ACCESS_LINK]);
        $this->forgetRowIds();
    }

    protected function tearDown(): void
    {
        $this->dropRightsTables();
        Schema::dropIfExists('task_management_idempotency_keys');
        $this->tearDownReadersWorld();
        parent::tearDown();
    }

    /** A rights row for a profile on the dashboard row (or another), the organisation's own by default. */
    private function grant(int $profile, array $over = [], ?int $menu = null): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert($over + ['menu_id' => $menu ?? $this->menu, 'profile_id' => $profile, 'can_view' => 1, 'can_add' => 1, 'sub_institute_id' => (string) $this->T]);
    }

    private function ask(int $user): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($this->as($user))->getJson('/api/task-management/finding-tasks?fingerprints=' . rawurlencode(self::FP));
    }

    /** The flag, exactly as the browser reads it: a JSON boolean, not 1 and not "1". */
    private function flag(int $user): mixed
    {
        $response = $this->ask($user);
        $response->assertOk();

        return $response->json('data.can_create');
    }

    // ── the administrator ────────────────────────────────────────────────────────

    public function test_an_administrator_may_with_no_rights_row_at_all(): void
    {
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->count());

        $this->assertSame(true, $this->flag($this->admin), 'the matrix gives an administrator every right, and a missing row must not lock them out');
    }

    public function test_the_products_administrator_switch_is_the_one_this_follows(): void
    {
        config(['menu_rights_enforcement.administrator_bypass' => false]);

        $this->assertSame(false, $this->flag($this->admin), 'switched off: an administrator is asked like everybody else, and holds no row');

        $this->grant(9652);
        $this->assertSame(true, $this->flag($this->admin), 'and then the row decides');
    }

    // ── everybody else: the tick is the control ──────────────────────────────────

    public function test_a_role_with_add_on_the_dashboard_row_may_and_one_without_may_not(): void
    {
        $this->assertSame(false, $this->flag($this->hr), 'no row at all for the role');

        $this->grant(self::HR, ['can_add' => 0]);
        $this->assertSame(false, $this->flag($this->hr), 'the screen is theirs to see but Add is not ticked');

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', self::HR)->update(['can_add' => 1]);
        $this->assertSame(true, $this->flag($this->hr), 'Add ticked');
        $this->assertSame(false, $this->flag($this->head), 'another role is not the first role');
    }

    public function test_a_tick_in_role_and_permissions_shows_on_the_very_next_call_and_so_does_an_untick(): void
    {
        $this->grant(self::HR);
        $this->assertSame(true, $this->flag($this->hr));

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', self::HR)->update(['can_add' => 0]);
        $this->assertSame(false, $this->flag($this->hr), 'nothing is remembered between calls');

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', self::HR)->update(['can_add' => 1]);
        $this->assertSame(true, $this->flag($this->hr));
    }

    public function test_the_right_is_add_and_not_view_edit_or_delete(): void
    {
        $this->grant(self::HR, ['can_view' => 1, 'can_add' => 0, 'can_edit' => 1, 'can_delete' => 1]);

        $this->assertSame(false, $this->flag($this->hr), 'view, edit and delete are not the right to create');
    }

    public function test_a_role_that_cannot_even_see_the_task_module_still_gets_the_button_when_add_is_ticked_on_the_row(): void
    {
        // Department Heads and Reporting Managers hold no Task Management module row on either host today. The sidebar would not list the dashboard for them, so a flag read from the
        // sidebar would ignore the tick; this one does not.
        $this->grant(self::HEAD);
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $this->module)->count());

        $this->assertSame(true, $this->flag($this->head));
    }

    public function test_a_tick_on_another_row_of_the_module_is_not_the_right(): void
    {
        $other = (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'My Tasks', 'parent_id' => $this->module, 'access_link' => '/module/task-management/my-tasks']);
        $this->forgetRowIds();
        $this->grant(self::HR, [], $other);
        $this->grant(self::HR, [], $this->module);

        $this->assertSame(false, $this->flag($this->hr), 'Add on My Tasks or on the module is another right');
    }

    // ── the product's precedence, not a copy of it ───────────────────────────────

    public function test_an_individual_deny_beats_a_group_tick(): void
    {
        $this->grant(self::HR, ['can_add' => 1, 'right_add' => 'deny']);

        $this->assertSame(false, $this->flag($this->hr));
    }

    public function test_an_individual_allow_cannot_widen_a_group_that_does_not_hold_the_right(): void
    {
        $this->grant(self::HR, ['can_add' => 0, 'right_add' => 'allow']);

        $this->assertSame(false, $this->flag($this->hr), 'the group matrix is the upper bound (MenuRight::permits)');
    }

    public function test_the_organisations_own_rights_row_wins_over_a_legacy_one(): void
    {
        // Two rows for one role and one screen: the one stamped with this organisation, and a legacy one stamped with nothing.
        $this->grant(self::HR, ['can_add' => 0]);
        $this->grant(self::HR, ['can_add' => 1, 'sub_institute_id' => null]);
        $this->assertSame(false, $this->flag($this->hr), 'the stamped row says no');

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', self::HR)->delete();
        $this->grant(self::HR, ['can_add' => 1]);
        $this->grant(self::HR, ['can_add' => 0, 'sub_institute_id' => null]);
        $this->assertSame(true, $this->flag($this->hr), 'the stamped row says yes');

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', self::HR)->delete();
        $this->grant(self::HR, ['can_add' => 1, 'sub_institute_id' => null]);
        $this->assertSame(true, $this->flag($this->hr), 'with no stamped row a legacy one applies (4,238 of live\'s rights rows carry no organisation)');
    }

    // ── the rows are found by address ────────────────────────────────────────────

    public function test_a_right_on_any_row_that_carries_the_address_is_enough(): void
    {
        $second = (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Task Management Dashboard', 'parent_id' => $this->module, 'access_link' => TaskCreateRight::ACCESS_LINK]);
        $this->forgetRowIds();
        $this->grant(self::HR, [], $second);

        $this->assertSame(true, $this->flag($this->hr));
    }

    public function test_a_catalogue_without_the_row_offers_the_button_to_nobody_but_the_administrator(): void
    {
        $this->grant(self::HR);
        DB::table('tblmenumaster_g2g')->where('id', $this->menu)->delete();
        $this->forgetRowIds();

        $this->assertSame(false, $this->flag($this->hr), 'an offer, unlike a refusal, does not fail open');
        $this->assertSame(true, $this->flag($this->admin));
    }

    public function test_a_deleted_row_does_not_count(): void
    {
        $this->grant(self::HR);
        DB::table('tblmenumaster_g2g')->where('id', $this->menu)->update(['deleted_at' => now()]);
        $this->forgetRowIds();

        $this->assertSame(false, $this->flag($this->hr));
    }

    // ── what the call is, and is not ─────────────────────────────────────────────

    public function test_a_person_with_no_role_is_not_offered_it(): void
    {
        $nobody = $this->person('Nia', 'NoProfile', 0, $this->T);

        $this->assertSame(false, $this->flag($nobody));
    }

    public function test_the_flag_is_on_every_answer_a_real_boolean_beside_the_unchanged_items(): void
    {
        $this->grant(self::HR);

        foreach ([[$this->admin, true], [$this->hr, true], [$this->head, false], [$this->ann, false]] as [$user, $expected]) {
            $response = $this->ask($user);
            $response->assertOk();
            $this->assertSame(1, $response->json('status'));
            $this->assertSame($expected, $response->json('data.can_create'));
            $this->assertIsArray($response->json('data.items'));
            $this->assertArrayHasKey(self::FP, $response->json('data.items'));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_asking_changes_nothing(): void
    {
        $this->grant(self::HR);
        $before = [DB::table('tblgroupwise_rights_g2g')->count(), DB::table('tblmenumaster_g2g')->count(), DB::table('task')->count(), DB::table('task_management_idempotency_keys')->count(), DB::table('g2g_event')->count()];

        $this->flag($this->hr);
        $this->flag($this->admin);
        $this->flag($this->head);

        $this->assertSame($before, [DB::table('tblgroupwise_rights_g2g')->count(), DB::table('tblmenumaster_g2g')->count(), DB::table('task')->count(), DB::table('task_management_idempotency_keys')->count(), DB::table('g2g_event')->count()]);
    }

    public function test_the_class_alone_gives_the_same_answers_and_refuses_a_missing_person_or_organisation(): void
    {
        $this->grant(self::HR);
        $right = new TaskCreateRight();
        $hr = \App\Models\auth\tbluserModel::find($this->hr);
        $head = \App\Models\auth\tbluserModel::find($this->head);

        $this->assertTrue($right->holds($hr, $this->T));
        $this->assertFalse($right->holds($head, $this->T));
        $this->assertFalse($right->holds(null, $this->T));
        $this->assertFalse($right->holds($hr, null));
    }

    public function test_the_address_is_the_one_the_front_end_routes_the_dashboard_by(): void
    {
        $path = base_path('../g2gv0/hooks/content-map-m6.ts');

        if (! is_file($path)) {
            $this->markTestSkipped('The front end is not checked out beside this tree.');
        }

        $map = (string) file_get_contents($path);

        $this->assertStringContainsString("accessLink: '" . TaskCreateRight::ACCESS_LINK . "', menuId: '210'", $map, 'the right is Add on the screen whose Assign Task form the card opens');
    }

    // ── the same answer for the screens that open the Assign Task form: GET /api/task-management/create-right ──

    private function askCreateRight(?int $user): \Illuminate\Testing\TestResponse
    {
        $request = $user === null ? $this->withHeaders([]) : $this->withHeaders($this->as($user));

        return $request->getJson('/api/task-management/create-right');
    }

    public function test_the_screens_endpoint_needs_a_token_and_an_organisation(): void
    {
        $this->askCreateRight(null)->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer not-a-token-anybody-issued'])->getJson('/api/task-management/create-right')->assertStatus(401);

        $nobody = (int) DB::table('tbluser')->insertGetId(['user_name' => 'nobody', 'first_name' => 'No', 'last_name' => 'Org', 'sub_institute_id' => null, 'user_profile_id' => self::HR]);
        $this->askCreateRight($nobody)->assertStatus(400);
    }

    public function test_the_screens_endpoint_says_what_the_cards_lookup_says_for_every_tier_as_a_real_boolean(): void
    {
        $this->grant(self::HR);

        foreach ([[$this->admin, true], [$this->hr, true], [$this->head, false], [$this->ann, false]] as [$user, $expected]) {
            $response = $this->askCreateRight($user);
            $response->assertOk();
            $this->assertSame(1, $response->json('status'));
            $this->assertSame($expected, $response->json('data.can_create'));
            $this->assertSame($expected, $this->flag($user), 'the card\'s lookup says the same');
            $this->assertSame(['can_create'], array_keys((array) $response->json('data')), 'one word, nothing else');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_the_screens_endpoint_follows_a_tick_and_an_untick_on_the_very_next_call(): void
    {
        $this->assertSame(false, $this->askCreateRight($this->hr)->json('data.can_create'));

        $this->grant(self::HR);
        $this->assertSame(true, $this->askCreateRight($this->hr)->json('data.can_create'));

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', self::HR)->update(['can_add' => 0]);
        $this->assertSame(false, $this->askCreateRight($this->hr)->json('data.can_create'));

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', self::HR)->update(['can_add' => 1, 'right_add' => 'deny']);
        $this->assertSame(false, $this->askCreateRight($this->hr)->json('data.can_create'), 'an individual deny beats the group tick here too');
    }

    public function test_the_screens_endpoint_writes_nothing(): void
    {
        $this->grant(self::HR);
        $tables = ['tblgroupwise_rights_g2g', 'tblmenumaster_g2g', 'task', 'task_management_idempotency_keys', 'g2g_event'];
        $before = array_map(fn (string $table) => DB::table($table)->count(), $tables);

        $this->askCreateRight($this->hr);
        $this->askCreateRight($this->admin);
        $this->askCreateRight($this->head);

        $this->assertSame($before, array_map(fn (string $table) => DB::table($table)->count(), $tables));
    }

    public function test_the_screens_endpoint_is_limited_to_sixty_a_minute_for_each_person_not_for_the_organisation(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->askCreateRight($this->ann)->assertOk();
        }

        $limited = $this->askCreateRight($this->ann);
        $limited->assertStatus(429);
        $this->assertNotNull($limited->headers->get('Retry-After'));

        $this->askCreateRight($this->bob)->assertOk();
    }

    public function test_the_two_limits_are_separate_so_the_card_and_the_screens_do_not_starve_each_other(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->askCreateRight($this->ann)->assertOk();
        }
        $this->askCreateRight($this->ann)->assertStatus(429);

        $this->ask($this->ann)->assertOk();   // the card's lookup has its own count
    }
}

<?php

namespace Tests\Feature;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Services\Onboarding\NextStepsService;
use App\Support\RoleKey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsGroupWorld;
use Tests\TestCase;

/**
 * A group admin's delegate is a technical identity inside a branch, not a person, so the setup nudges that COUNT people must not count it.
 *
 * Found in a real browser run: Branch 1's "What to do next" card said "None of your 8 people have a manager" while the branch has 7 people. The worst case is
 * a BRAND-NEW branch: it has exactly one real person, and "Add your people" is still to do at one or fewer. The delegate made it two, which marks that step done and switches
 * on the steps that need more than one person.
 *
 * HOW IT IS ASKED NOW. The dashboard checklist is an adapter over the onboarding engine (NextStepsService), so this test no longer reaches into private measuring closures:
 * it asks what the PERSON SEES (`forUser()`), over the REAL catalogue, for a branch with ONE real person plus a delegate. Each assertion would be different without the exclusion:
 * with the delegate counted, `people` would be done (so absent) and `reporting_line` and `measure_capability` would no longer be waiting.
 *
 * ONE DELIBERATE CHANGE, pinned in the last test: the engine counts only people whose status is 1 (and not deleted), the old checklist counted every row that was not a delegate,
 * so a suspended person used to make "Add your people" read as done.
 */
class AGroupDelegateWhatIfTest extends TestCase
{
    use BuildsGroupWorld;

    private const DIRECTORY = '/module/organizational-management/user-management/employee-directory';

    private const PROGRESS = '/module/talent-management/capability-progress';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGroupWorld();

        Schema::table('tbluser', function (Blueprint $t) {
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
        });

        // The engine's own tables and the menu the steps are gated on (the same shapes the real ones have; only the columns the code reads).
        DB::connection()->getPdo()->sqliteCreateFunction(
            'FIND_IN_SET',
            fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1),
            2
        );
        Schema::create('tblmenumaster_g2g', function (Blueprint $t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->nullable()->default(0);
            $t->integer('level')->default(1);
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->text('sub_institute_id')->nullable();
            $t->integer('sort_order')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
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
        });
        Schema::create('user_onboarding_status', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('feature');
            $t->timestamp('completed_at')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('competency_kasba_rating', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
        });
        (require base_path('database/migrations/2027_01_20_100000_create_g2g_onboarding_state.php'))->up();

        // Branch B starts with exactly ONE real person, its own administrator (the group world gives it none).
        DB::table('tbluser')->insert([
            'id' => 60, 'user_name' => 'b-admin', 'first_name' => 'Bea', 'last_name' => 'Admin', 'email' => 'bea@example.test', 'password' => 'x',
            'sub_institute_id' => self::BRANCH_B, 'user_profile_id' => self::BRANCH_B * 10 + 1, 'is_admin' => 1, 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // The administrator of Branch B may open the employee directory (add, edit) and capability progress, with every parent of both on, the way the sidebar needs them.
        $organisation = $this->menu('Organizational Management', 0, null);
        $users = $this->menu('User Management', $organisation, null);
        $directory = $this->menu('Employee Directory', $users, self::DIRECTORY);
        $talent = $this->menu('Talent Management', 0, null);
        $progress = $this->menu('Capability Progress', $talent, self::PROGRESS);

        $profile = self::BRANCH_B * 10 + 1;
        foreach ([$organisation, $users, $talent, $progress] as $id) {
            $this->grant($profile, $id, ['view']);
        }
        $this->grant($profile, $directory, ['view', 'add', 'edit']);

        RoleKey::flushCache();
        Cache::flush();
        CatalogueRegistry::reset();
        app()->instance("group.marker_column", false); // WHAT-IF: the marker is unknown
    }

    protected function tearDown(): void
    {
        CatalogueRegistry::reset();
        RoleKey::flushCache();
        Cache::flush();
        parent::tearDown();
    }

    private function menu(string $name, int $parent, ?string $link): int
    {
        return (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => $name, 'parent_id' => $parent, 'access_link' => $link, 'status' => 1]);
    }

    /** @param  list<string>  $verbs */
    private function grant(int $profile, int $menuId, array $verbs): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert(
            ['sub_institute_id' => self::BRANCH_B, 'menu_id' => $menuId, 'profile_id' => $profile]
            + array_combine(array_map(fn ($verb) => "can_{$verb}", $verbs), array_fill(0, count($verbs), 1))
        );
    }

    /** What the signed-in administrator of Branch B is shown, keyed by the old step key. @return array<string, array<string, mixed>> */
    private function shown(): array
    {
        $result = app(NextStepsService::class)->forUser(self::BRANCH_B, 60);
        $this->assertSame('administrator', $result['role'], 'the administrator of the branch is recognised');

        return collect($result['steps'])->keyBy('key')->all();
    }

    private function enterBranchB(): void
    {
        $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_B)->assertOk();
        $this->assertSame(1, DB::table('tbluser')->where('sub_institute_id', self::BRANCH_B)->whereNotNull('group_home_user_id')->count(), 'the delegate exists in the branch');
        $this->assertSame(2, DB::table('tbluser')->where('sub_institute_id', self::BRANCH_B)->count(), 'so the raw row count is TWO');
    }

    private function addRealPerson(int $id, array $over = []): void
    {
        DB::table('tbluser')->insert($over + [
            'id' => $id, 'user_name' => "b-emp{$id}", 'first_name' => 'Eve', 'last_name' => 'Employee', 'email' => "eve{$id}@example.test", 'password' => 'x',
            'sub_institute_id' => self::BRANCH_B, 'user_profile_id' => self::BRANCH_B * 10 + 2, 'is_admin' => 0, 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_new_branch_with_one_real_person_still_says_add_your_people_after_the_group_admin_enters(): void
    {
        $this->enterBranchB();

        $shown = $this->shown();

        $this->assertArrayHasKey('people', $shown, 'still to do: there is one real person');
        $this->assertSame('Add your people', $shown['people']['title']);
        $this->assertStringStartsWith('1 person.', $shown['people']['detail'], 'the engine found ONE person: the delegate is not counted');
    }

    public function test_a_delegate_is_not_a_person_even_when_it_is_switched_on(): void
    {
        // A delegate is created switched off (status 0), which already keeps it out of the count. The marker is the second, independent reason: it must hold on its own.
        $this->enterBranchB();
        DB::table('tbluser')->whereNotNull('group_home_user_id')->update(['status' => 1]);

        $shown = $this->shown();

        $this->assertArrayHasKey('people', $shown, 'a switched-on delegate is still not a second person');
        $this->assertStringStartsWith('1 person.', $shown['people']['detail']);
        $this->assertArrayNotHasKey('reporting_line', $shown);
    }

    public function test_the_reporting_line_and_capability_steps_do_not_switch_on_because_of_a_delegate(): void
    {
        $this->enterBranchB();

        $shown = $this->shown();

        $this->assertArrayHasKey('people', $shown);
        $this->assertArrayNotHasKey('reporting_line', $shown, 'one real person: nothing to say about reporting yet (it waits for people)');
        $this->assertArrayNotHasKey('measure_capability', $shown, 'one real person: add people first (it waits for people)');
    }

    public function test_real_people_are_still_counted_and_the_delegate_is_the_only_thing_left_out(): void
    {
        $this->enterBranchB();
        $this->addRealPerson(700);

        // 2 real people + 1 delegate = 3 rows. Two real people is "added", so the step is gone and the reporting line is the next thing to do.
        $shown = $this->shown();
        $this->assertArrayNotHasKey('people', $shown, '2 real people: Add your people is done');
        $this->assertArrayHasKey('reporting_line', $shown, 'nobody has a manager yet');

        // a manager recorded on the DELEGATE is not a reporting line between people
        DB::table('tbluser')->whereNotNull('group_home_user_id')->update(['reporting_manager_id' => 60]);
        $this->assertArrayHasKey('reporting_line', $this->shown(), 'the manager count uses the same people: a delegate with a manager does not count');

        // a manager recorded on a real person does
        DB::table('tbluser')->where('id', 700)->update(['reporting_manager_id' => 60]);
        $this->assertArrayNotHasKey('reporting_line', $this->shown(), 'one real person has a manager: the reporting line is done');
    }

    public function test_a_suspended_person_is_not_a_person_for_the_checklist_any_more(): void
    {
        // CHANGED ON PURPOSE. The old checklist counted every row that was not a delegate ("these queries have never filtered suspended people"), so one suspended person made
        // "Add your people" read as done in a branch with one real person. The engine counts people the way the rest of the platform does: status 1, not deleted, not a delegate.
        $this->addRealPerson(701, ['status' => 0]);

        $shown = $this->shown();

        $this->assertArrayHasKey('people', $shown, 'one active person and one suspended person: still to do');
        $this->assertStringStartsWith('1 person.', $shown['people']['detail']);

        // and an active second person is what completes it
        $this->addRealPerson(702);
        $this->assertArrayNotHasKey('people', $this->shown());
    }
}

<?php

namespace Tests\Feature\Onboarding;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The two Onboarding migrations on the in-memory database (Blueprint path): the state table goes up, down and up again, holds one row per person and step, and the
 * management menu row is created hidden, granted to Administrators only, never touches an existing row, and comes off again without taking anybody else's grant with it.
 * (The MariaDB path is the raw DDL; it was run on the dev database and its SHOW CREATE TABLE is saved under _evidence/b.)
 */
class OnboardingMigrationsTest extends TestCase
{
    private const STATE = 'database/migrations/2027_01_20_100000_create_g2g_onboarding_state.php';

    private const MENU = 'database/migrations/2027_01_20_100100_add_onboarding_menu_row.php';

    private const LINK = '/platform-services/onboarding';

    private function migration(string $file): object
    {
        return require base_path($file);
    }

    private function menuWorld(): void
    {
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('level')->default(1);
            $t->string('page_type')->nullable();
            $t->string('access_link')->nullable();
            $t->string('icon')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->default(0);
            $t->text('sub_institute_id')->nullable();
            $t->string('menu_type')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->tinyInteger('dashboard_right')->default(0);
            $t->tinyInteger('is_mobile')->default(0);
            $t->timestamp('created_at')->nullable();
        });

        DB::table('tblmenumaster_g2g')->insert(['id' => 1, 'menu_name' => 'Organizational Management', 'access_link' => '/module/organizational-management', 'status' => 1, 'sort_order' => 5]);
        DB::table('tblmenumaster_g2g')->insert(['id' => 2, 'menu_name' => 'Existing', 'parent_id' => 1, 'level' => 2, 'access_link' => '/existing', 'status' => 1, 'sort_order' => 28]);
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 10, 'name' => 'Whatever', 'role_key' => 'administrator', 'sub_institute_id' => 1],
            ['id' => 11, 'name' => 'Administrator', 'role_key' => null, 'sub_institute_id' => 2],        // a legacy name: still the administrator role
            ['id' => 12, 'name' => 'Staff', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 13, 'name' => 'HR', 'role_key' => 'hr_manager', 'sub_institute_id' => 1],
        ]);
    }

    public function test_the_state_table_goes_up_down_and_up_again_and_running_it_twice_is_harmless(): void
    {
        $migration = $this->migration(self::STATE);

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasTable('g2g_onboarding_state'));
        $this->assertSame(
            ['id', 'sub_institute_id', 'user_id', 'step_key', 'status', 'note', 'actor_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('g2g_onboarding_state'),
        );

        $migration->down();
        $this->assertFalse(Schema::hasTable('g2g_onboarding_state'));
        $migration->down();                       // down on a missing table is not an error

        $migration->up();
        $this->assertTrue(Schema::hasTable('g2g_onboarding_state'));
    }

    public function test_the_state_table_keeps_one_row_per_organisation_person_and_step_and_defaults_to_the_whole_organisation(): void
    {
        $this->migration(self::STATE)->up();
        $row = ['sub_institute_id' => 1, 'step_key' => 'hrms.shifts', 'status' => 'skipped', 'actor_id' => 5];

        DB::table('g2g_onboarding_state')->insert($row);
        $this->assertSame(0, (int) DB::table('g2g_onboarding_state')->value('user_id'), 'user_id defaults to 0, the whole organisation');

        try {
            DB::table('g2g_onboarding_state')->insert($row);
            $this->fail('a second row for the same organisation, person and step was accepted');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }

        DB::table('g2g_onboarding_state')->insert(['user_id' => 7] + $row);
        DB::table('g2g_onboarding_state')->insert(['sub_institute_id' => 2] + $row);
        $this->assertSame(3, DB::table('g2g_onboarding_state')->count());

        // a row with no organisation, or no actor, is refused
        foreach ([['sub_institute_id' => null], ['actor_id' => null], ['step_key' => null], ['status' => null]] as $bad) {
            try {
                DB::table('g2g_onboarding_state')->insert(['user_id' => 99] + $bad + $row);
                $this->fail('a row with a missing required column was accepted: ' . json_encode($bad));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_menu_row_is_created_hidden_under_the_central_root_and_granted_to_administrators_only(): void
    {
        $this->menuWorld();
        $this->migration(self::MENU)->up();

        $row = DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->first();
        $this->assertNotNull($row);
        $this->assertSame([0, 1, 2, null], [(int) $row->status, (int) $row->parent_id, (int) $row->level, $row->sub_institute_id]);
        $this->assertSame(29, (int) $row->sort_order, 'after the last sibling');

        $grants = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->orderBy('profile_id')->get();
        $this->assertSame([10, 11], $grants->pluck('profile_id')->map(fn ($id) => (int) $id)->all(), 'both administrator profiles, one by role key and one by legacy name; nobody else');
        foreach ($grants as $grant) {
            $this->assertSame([1, 1, 1, 1], [(int) $grant->can_view, (int) $grant->can_add, (int) $grant->can_edit, (int) $grant->can_delete]);
        }
        $this->assertSame([1, 2], $grants->pluck('sub_institute_id')->map(fn ($id) => (int) $id)->all(), 'each grant carries its own profile\'s organisation');
    }

    public function test_running_the_menu_migration_twice_adds_nothing_and_never_overwrites_a_choice_somebody_made(): void
    {
        $this->menuWorld();
        $migration = $this->migration(self::MENU);
        $migration->up();

        // an administrator's grant was later narrowed by hand in Roles and Permissions
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 10)->update(['can_delete' => 0]);
        $migration->up();

        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->count());
        $this->assertSame(2, DB::table('tblgroupwise_rights_g2g')->count());
        $this->assertSame(0, (int) DB::table('tblgroupwise_rights_g2g')->where('profile_id', 10)->value('can_delete'), 'the narrowed grant is as it was left');
    }

    public function test_the_menu_migration_changes_no_existing_row(): void
    {
        $this->menuWorld();
        $before = DB::table('tblmenumaster_g2g')->orderBy('id')->get()->all();

        $this->migration(self::MENU)->up();

        $this->assertEquals($before, DB::table('tblmenumaster_g2g')->whereIn('id', [1, 2])->orderBy('id')->get()->all());
        $this->assertSame(3, DB::table('tblmenumaster_g2g')->count());
    }

    public function test_the_menu_migration_comes_off_again_and_goes_up_again(): void
    {
        $this->menuWorld();
        $migration = $this->migration(self::MENU);

        $migration->up();
        $migration->down();
        $this->assertSame(0, DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->count());
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->count(), 'the grants it made went with the row');
        $this->assertSame(2, DB::table('tblmenumaster_g2g')->count(), 'and nothing else was touched');
        $migration->down();                                   // already gone: not an error

        $migration->up();
        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->count());
        $this->assertSame(2, DB::table('tblgroupwise_rights_g2g')->count());
    }

    public function test_taking_the_menu_row_off_keeps_it_and_the_grant_when_somebody_else_was_given_it(): void
    {
        $this->menuWorld();
        $migration = $this->migration(self::MENU);
        $migration->up();
        $menu = (int) DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->value('id');

        // an administrator gave the HR manager the right in Roles and Permissions
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => 1, 'menu_id' => $menu, 'profile_id' => 13, 'can_view' => 1]);

        $migration->down();

        $this->assertSame(1, DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->count(), 'the row stays: somebody else holds a grant on it');
        $this->assertSame([13], DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->pluck('profile_id')->map(fn ($id) => (int) $id)->all(), 'the administrators\' grants went, the HR manager\'s did not');
    }

    public function test_the_menu_migration_does_nothing_on_a_database_with_no_menu_table(): void
    {
        $migration = $this->migration(self::MENU);

        $migration->up();
        $migration->down();

        $this->assertFalse(Schema::hasTable('tblmenumaster_g2g'));
    }
}

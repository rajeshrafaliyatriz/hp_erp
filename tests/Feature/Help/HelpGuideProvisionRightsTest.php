<?php

namespace Tests\Feature\Help;

use App\Http\Controllers\Api\signup_api\SchoolSetupController;
use App\Services\Help\HelpGuideProvisionRights;
use App\Services\Organization\StandardRoles;
use App\Services\Organization\TenantProvisioner;
use App\Support\MenuRight;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * An organisation created AFTER the Help migration holds the Help rights from its first minute (the sibling of Master Setup's ProvisionRights).
 *
 * EXPECTED, written before the assertions:
 *   the rows              VIEW for every profile id given, ADD / EDIT / DELETE for the `administrator` profile only; each row stamped with the new organisation; nothing when the Help row does
 *                         not exist on the host, when there is no organisation, or when there is no profile; a profile id given twice gets one row
 *   TenantProvisioner     a provisioned organisation (nine roles) holds view on the Help row in every role and edit only as administrator, which MenuRight (the real check) confirms;
 *                         everything else it seeds is exactly what it seeded before: the default menu rows, and Master Setup for the administrator alone
 *   SchoolSetupController the older signup endpoint (three roles) seeds the same
 *   a host without the row  seeds exactly what it did before, no error
 */
class HelpGuideProvisionRightsTest extends TestCase
{
    private const TENANT = 77;

    private const HELP = '/platform-services/help-guide';

    private const MASTER_SETUP = '/platform-services/master-setup';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->string('access_link')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->tinyInteger('dashboard_right')->default(0);
            $t->tinyInteger('is_mobile')->default(0);
            $t->text('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
        });

        // the active menu rows the default grants point at, so the seeding has something real to write
        $ids = [];
        foreach (SchoolSetupController::DEFAULT_MENU_RIGHTS as $grants) {
            $ids = array_merge($ids, array_keys($grants));
        }
        foreach (array_unique($ids) as $id) {
            DB::table('tblmenumaster_g2g')->insert(['id' => $id, 'menu_name' => "Menu {$id}", 'access_link' => "/default/{$id}", 'status' => 1]);
        }

        Cache::flush();
    }

    /** @return array<string, int> the nine roles of a provisioned organisation: role_key => profile id */
    private function nine(): array
    {
        $profiles = [];
        foreach (array_keys(StandardRoles::ROLES) as $i => $roleKey) {
            $profiles[$roleKey] = 101 + $i;
        }

        return $profiles;
    }

    private function addHelpRow(): int
    {
        return (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Help Guide', 'access_link' => self::HELP, 'status' => 0]);
    }

    private function addMasterSetupRow(): int
    {
        return (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Master setup', 'access_link' => self::MASTER_SETUP, 'status' => 0]);
    }

    /** @return list<array<string, mixed>> what TenantProvisioner::seedMenuRights wrote, in a stable order */
    private function seeded(array $profiles): array
    {
        DB::table('tblgroupwise_rights_g2g')->delete();

        (new ReflectionMethod(TenantProvisioner::class, 'seedMenuRights'))->invoke(new TenantProvisioner(new StandardRoles()), self::TENANT, $profiles);

        return $this->rightsRows();
    }

    /** @return list<array<string, mixed>> */
    private function rightsRows(): array
    {
        return DB::table('tblgroupwise_rights_g2g')->orderBy('menu_id')->orderBy('profile_id')->get()->map(function ($row) {
            $row = (array) $row;
            unset($row['id'], $row['created_at']);

            return $row;
        })->all();
    }

    public function test_view_for_every_profile_and_the_rest_for_the_administrator_only_each_stamped_with_the_organisation(): void
    {
        $menu = $this->addHelpRow();
        $profiles = $this->nine();

        $rows = HelpGuideProvisionRights::rows(self::TENANT, $profiles);

        $this->assertCount(9, $rows);
        $this->assertSame(array_values($profiles), array_column($rows, 'profile_id'));
        foreach ($rows as $row) {
            $this->assertSame([$menu, self::TENANT, 1, 0, 0], [$row['menu_id'], $row['sub_institute_id'], $row['can_view'], $row['dashboard_right'], $row['is_mobile']]);
            $admin = $row['profile_id'] === $profiles['administrator'];
            $this->assertSame($admin ? [1, 1, 1] : [0, 0, 0], [$row['can_add'], $row['can_edit'], $row['can_delete']], 'profile ' . $row['profile_id']);
        }
    }

    public function test_nothing_is_written_for_a_host_with_no_row_no_organisation_or_no_profile_and_a_profile_given_twice_gets_one_row(): void
    {
        $this->assertSame([], HelpGuideProvisionRights::rows(self::TENANT, $this->nine()), 'the row does not exist on this host');

        $this->addHelpRow();
        $this->assertSame([], HelpGuideProvisionRights::rows(0, $this->nine()), 'no organisation');
        $this->assertSame([], HelpGuideProvisionRights::rows(self::TENANT, []), 'no profile');
        $this->assertSame([], HelpGuideProvisionRights::rows(self::TENANT, ['administrator' => null, 'employee' => 0]), 'no real profile id');

        $twice = HelpGuideProvisionRights::rows(self::TENANT, ['administrator' => 5, 'hr_manager' => 5, 'employee' => 6]);
        $this->assertSame([5, 6], array_column($twice, 'profile_id'));
        $this->assertSame([1, 0], array_column($twice, 'can_edit'));

        $noAdmin = HelpGuideProvisionRights::rows(self::TENANT, ['employee' => 6, 'hr_manager' => 7]);
        $this->assertSame([[1, 0, 0, 0], [1, 0, 0, 0]], array_map(fn ($r) => [$r['can_view'], $r['can_add'], $r['can_edit'], $r['can_delete']], $noAdmin), 'without an administrator profile nobody is given more than view');
    }

    public function test_a_provisioned_organisation_holds_the_help_rights_view_for_every_role_and_edit_for_the_administrator_only(): void
    {
        $menu = $this->addHelpRow();
        $profiles = $this->nine();

        $this->seeded($profiles);

        foreach ($profiles as $roleKey => $profileId) {
            $this->assertTrue(MenuRight::can($profileId, $menu, self::TENANT, 'view'), "{$roleKey} may view");
            foreach (['add', 'edit', 'delete'] as $verb) {
                $this->assertSame($roleKey === 'administrator', MenuRight::can($profileId, $menu, self::TENANT, $verb), "{$roleKey} {$verb}");
            }
        }
        $this->assertSame(9, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->count());
        $this->assertSame([(string) self::TENANT], DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->pluck('sub_institute_id')->unique()->map(fn ($v) => (string) $v)->all());
    }

    public function test_everything_else_the_provisioner_seeds_is_what_it_seeded_before_and_master_setup_stays_the_administrators_alone(): void
    {
        $profiles = $this->nine();
        $masterSetup = $this->addMasterSetupRow();

        $before = $this->seeded($profiles);   // no Help row on this host yet: the state of the code before this change
        $this->assertNotEmpty($before);
        $master = array_values(array_filter($before, fn ($row) => $row['menu_id'] === $masterSetup));
        $this->assertCount(1, $master, 'Master Setup: one row');
        $this->assertSame([$profiles['administrator'], 1, 1, 1, 1], [$master[0]['profile_id'], $master[0]['can_view'], $master[0]['can_add'], $master[0]['can_edit'], $master[0]['can_delete']]);

        $help = $this->addHelpRow();
        $after = $this->seeded($profiles);

        $this->assertSame($before, array_values(array_filter($after, fn ($row) => $row['menu_id'] !== $help)), 'the default menu rows and Master Setup are exactly as before');
        $this->assertCount(count($before) + 9, $after, 'the nine Help rows are the only addition');
        $this->assertSame(9, count(array_filter($after, fn ($row) => $row['menu_id'] === $help)));
    }

    public function test_a_host_without_the_help_row_seeds_exactly_what_it_did_before_and_the_count_is_the_rows_written(): void
    {
        $profiles = $this->nine();
        DB::table('tblgroupwise_rights_g2g')->delete();

        $written = (new ReflectionMethod(TenantProvisioner::class, 'seedMenuRights'))->invoke(new TenantProvisioner(new StandardRoles()), self::TENANT, $profiles);

        $this->assertSame(DB::table('tblgroupwise_rights_g2g')->count(), $written);
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', DB::table('tblmenumaster_g2g')->where('access_link', self::HELP)->pluck('id'))->count());
    }

    public function test_the_older_signup_endpoint_seeds_the_same_for_its_three_roles(): void
    {
        $menu = $this->addHelpRow();
        $profiles = ['administrator' => 11, 'employee' => 12, 'hr_manager' => 13];

        (new ReflectionMethod(SchoolSetupController::class, 'seedDefaultMenuRights'))->invoke(new SchoolSetupController(), self::TENANT, $profiles);

        $help = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->orderBy('profile_id')->get();
        $this->assertSame([11, 12, 13], $help->pluck('profile_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([[1, 1, 1, 1], [1, 0, 0, 0], [1, 0, 0, 0]], $help->map(fn ($r) => [(int) $r->can_view, (int) $r->can_add, (int) $r->can_edit, (int) $r->can_delete])->all());
        $this->assertSame([self::TENANT], $help->pluck('sub_institute_id')->map(fn ($v) => (int) $v)->unique()->values()->all());
        $this->assertGreaterThan(3, DB::table('tblgroupwise_rights_g2g')->count(), 'the default menu rights were written as well');
    }
}

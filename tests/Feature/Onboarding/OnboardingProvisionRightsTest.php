<?php

namespace Tests\Feature\Onboarding;

use App\Domain\Onboarding\Viewer;
use App\Domain\Onboarding\Visibility\ManageRight;
use App\Domain\Onboarding\Visibility\OnboardingProvisionRights;
use App\Http\Controllers\Api\signup_api\SchoolSetupController;
use App\Services\Organization\StandardRoles;
use App\Services\Organization\TenantProvisioner;
use App\Support\MenuRight;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * An organisation created AFTER the Onboarding migration can read everyone's progress as its Administrator, from its first minute.
 *
 * EXPECTED, written before the assertions:
 *   the rows              one row, view/add/edit/delete for the `administrator` profile only, stamped with the new organisation, no dashboard or mobile right; nothing when the People
 *                         row does not exist on the host, when there is no organisation or when there is no administrator profile
 *   TenantProvisioner     a provisioned organisation (nine roles) has the People right for its Administrator and for no other role, which MenuRight (the real check) and
 *                         ManageRight (what the People tab asks) both confirm; everything else it seeds is exactly what it seeded before
 *   a host without the row seeds exactly what it did before, with no error
 * Why it exists: the migration granted only the Administrator profiles that existed on the day it ran, and the row is hidden (status 0), which the default grants skip.
 * Without this, the first Administrator of every later organisation has no People tab until somebody grants it in Roles and Permissions.
 */
class OnboardingProvisionRightsTest extends TestCase
{
    private const TENANT = 4242;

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
            $profiles[$roleKey] = 301 + $i;
        }

        return $profiles;
    }

    private function addPeopleRow(int $status = 0): int
    {
        return (int) DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Onboarding progress of everyone', 'access_link' => ManageRight::LINK, 'status' => $status]);
    }

    /** @return list<array<string, mixed>> what TenantProvisioner::seedMenuRights wrote */
    private function seeded(array $profiles): array
    {
        DB::table('tblgroupwise_rights_g2g')->delete();

        (new ReflectionMethod(TenantProvisioner::class, 'seedMenuRights'))->invoke(new TenantProvisioner(new StandardRoles()), self::TENANT, $profiles);

        return DB::table('tblgroupwise_rights_g2g')->orderBy('menu_id')->orderBy('profile_id')->get()->map(fn ($row) => (array) $row)->all();
    }

    public function test_one_row_for_the_administrator_only_with_all_four_rights_and_the_new_organisation(): void
    {
        $menu = $this->addPeopleRow();

        $rows = OnboardingProvisionRights::rows(self::TENANT, 302);

        $this->assertCount(1, $rows);
        $this->assertSame(
            ['menu_id' => $menu, 'profile_id' => 302, 'sub_institute_id' => self::TENANT, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1, 'dashboard_right' => 0, 'is_mobile' => 0],
            array_diff_key($rows[0], ['created_at' => 1]),
        );
    }

    public function test_nothing_for_a_host_without_the_row_no_organisation_or_no_administrator(): void
    {
        $this->assertSame([], OnboardingProvisionRights::rows(self::TENANT, 302), 'this host has no People row');

        $this->addPeopleRow();
        $this->assertSame([], OnboardingProvisionRights::rows(0, 302), 'no organisation');
        $this->assertSame([], OnboardingProvisionRights::rows(self::TENANT, null), 'no administrator profile');
        $this->assertSame([], OnboardingProvisionRights::rows(self::TENANT, 0), 'not a real profile id');
    }

    public function test_the_row_is_found_by_its_link_not_by_its_id(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['id' => 9000, 'menu_name' => 'Elsewhere', 'access_link' => '/platform-services/onboarding-other', 'status' => 0]);
        $this->assertSame([], OnboardingProvisionRights::rows(self::TENANT, 302), 'a different link is not the People row');

        DB::table('tblmenumaster_g2g')->insert(['id' => 9001, 'menu_name' => 'People', 'access_link' => ManageRight::LINK, 'status' => 0]);
        $this->assertSame(9001, OnboardingProvisionRights::rows(self::TENANT, 302)[0]['menu_id']);
    }

    public function test_the_provisioner_gives_the_new_administrator_the_people_right_and_no_other_role(): void
    {
        $menu = $this->addPeopleRow();
        $profiles = $this->nine();

        $rows = $this->seeded($profiles);

        $mine = array_values(array_filter($rows, fn ($r) => (int) $r['menu_id'] === $menu));
        $this->assertCount(1, $mine, 'exactly one grant on the People row');
        $this->assertSame($profiles['administrator'], (int) $mine[0]['profile_id']);
        $this->assertSame((string) self::TENANT, (string) $mine[0]['sub_institute_id'], 'always stamped with the new organisation');

        // the real checks agree: the Administrator may, every other role may not
        $this->assertTrue(MenuRight::can($profiles['administrator'], $menu, self::TENANT, 'view'));
        foreach ($profiles as $roleKey => $profileId) {
            if ($roleKey !== 'administrator') {
                $this->assertFalse(MenuRight::can($profileId, $menu, self::TENANT, 'view'), "$roleKey is granted by an administrator, never by default");
            }
        }
        $this->assertTrue(ManageRight::held(new Viewer(self::TENANT, 1, $profiles['administrator'], 'administrator')), 'the People tab is offered to the new Administrator');
        $this->assertFalse(ManageRight::held(new Viewer(self::TENANT, 2, $profiles['hr_manager'], 'hr_manager')));
    }

    public function test_everything_else_the_provisioner_seeds_is_exactly_what_it_seeded_before(): void
    {
        $profiles = $this->nine();

        $without = $this->seeded($profiles);                  // no People row on this host
        $menu = $this->addPeopleRow();
        $with = $this->seeded($profiles);

        $this->assertCount(count($without) + 1, $with, 'one more row, and only one');
        $strip = fn (array $rows) => array_map(fn ($r) => array_diff_key($r, ['id' => 1, 'created_at' => 1]), array_values(array_filter($rows, fn ($r) => (int) $r['menu_id'] !== $menu)));
        $this->assertSame($strip($without), $strip($with), 'every other row is identical');
    }

    public function test_the_tenant_provisioner_hands_the_row_out_when_it_creates_an_organisation(): void
    {
        $source = (string) file_get_contents((new \ReflectionClass(TenantProvisioner::class))->getFileName());

        $this->assertStringContainsString('OnboardingProvisionRights::rows(', $source, 'seedMenuRights must give a new Administrator the People right');
    }
}

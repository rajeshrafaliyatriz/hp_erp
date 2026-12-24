<?php

namespace Tests\Feature\Onboarding;

use App\Domain\Onboarding\Errors\OnboardingNotFound;
use App\Domain\Onboarding\OnboardingService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * THE ONE VISIBILITY RULE (CONTRACT.md section 2), across roles x rights on a fixture catalogue: a step is returned only if its screen is switched on, not deleted and open to
 * the organisation, AND the person's profile holds the step's right on it (stamped row over legacy row, individual deny over group allow), AND their role is in the step's audience.
 * Nothing about a step that is not returned may appear anywhere in a response.
 */
class VisibilityMatrixTest extends TestCase
{
    use BuildsGettingStartedWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGettingStartedWorld();
        $this->seedFixtureMenus();
    }

    protected function tearDown(): void
    {
        $this->tearDownGettingStartedWorld();
        parent::tearDown();
    }

    /** @return list<string> the keys of every step this person is shown, in the order shown */
    private function shown(array $person): array
    {
        $service = new OnboardingService();
        $overview = $service->overview($this->viewerOf($person));
        $keys = [];

        foreach ($overview['journeys'] as $journey) {
            foreach ($service->journey($this->viewerOf($person), $journey['module'])['steps'] as $step) {
                $keys[] = $step['key'];
            }
        }

        return $keys;
    }

    public function test_an_administrator_with_every_right_sees_every_step_in_catalogue_order(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());

        $this->assertSame([
            'hrms.org_profile', 'hrms.departments', 'hrms.people', 'hrms.shifts', 'hrms.attendance_rules', 'hrms.read_policy', 'hrms.first_leave',
            'crm.pipeline', 'crm.first_lead',
            'platform.comms',
        ], $this->shown($admin));
    }

    public function test_the_same_rights_with_a_different_role_show_only_the_steps_that_role_is_for(): void
    {
        $rights = $this->allFixtureRights();

        $this->assertSame(
            ['hrms.departments', 'hrms.people', 'hrms.read_policy', 'hrms.first_leave', 'crm.first_lead'],
            $this->shown($this->person('hr_manager', $rights)),
            'audience: the administrator-only setup steps are not for an HR manager even though the rights allow them',
        );
        $this->assertSame(
            ['hrms.read_policy', 'hrms.first_leave', 'crm.first_lead'],
            $this->shown($this->person('employee', $rights)),
        );
        $this->assertSame(['hrms.read_policy', 'hrms.first_leave', 'crm.first_lead'], $this->shown($this->person('auditor', $rights)), 'a role nobody wrote a step for still gets the steps for everyone');
    }

    public function test_the_right_a_step_needs_decides_not_only_whether_the_person_may_open_the_screen(): void
    {
        $viewOnly = $this->person('hr_manager', ['/fx/departments' => ['view'], '/fx/leave' => ['view']]);
        $this->assertSame(['hrms.first_leave'], $this->shown($viewOnly), 'departments is a configure step: it needs edit, view is not enough');

        $editor = $this->person('hr_manager', ['/fx/departments' => ['view', 'edit']]);
        $this->assertSame(['hrms.departments'], $this->shown($editor));

        $addOnly = $this->person('hr_manager', ['/fx/people' => ['view', 'add'], '/fx/crm/leads' => ['view']]);
        $this->assertSame(['hrms.people'], $this->shown($addOnly), 'people needs add; leads needs add too, so view is not enough');
    }

    public function test_a_person_with_no_right_on_any_screen_sees_no_journey_and_a_clean_empty_answer(): void
    {
        $nobody = $this->person('administrator', []);
        $overview = (new OnboardingService())->overview($this->viewerOf($nobody));

        $this->assertSame([], $overview['journeys']);
        $this->assertNull($overview['viewer']['notice'], 'a role with nothing to show is not the "no role" case');
        $this->assertSame('administrator', $overview['viewer']['role']);
    }

    public function test_a_stamped_row_beats_a_legacy_row_and_an_individual_deny_beats_a_group_allow(): void
    {
        // legacy row says yes, stamped row says no: the stamped row wins
        $a = $this->person('hr_manager', []);
        $this->grant($a['profile'], '/fx/departments', ['view', 'edit'], null);
        $this->grant($a['profile'], '/fx/departments', [], self::T);
        $this->assertSame([], $this->shown($a));

        // legacy row says no, stamped row says yes
        $b = $this->person('hr_manager', []);
        $this->grant($b['profile'], '/fx/departments', [], null);
        $this->grant($b['profile'], '/fx/departments', ['view', 'edit'], self::T);
        $this->assertSame(['hrms.departments'], $this->shown($b));

        // only a legacy row (the usual state on live): it applies
        $c = $this->person('hr_manager', []);
        $this->grant($c['profile'], '/fx/departments', ['view', 'edit'], null);
        $this->assertSame(['hrms.departments'], $this->shown($c));

        // group allow, individual deny
        $d = $this->person('hr_manager', []);
        $this->grant($d['profile'], '/fx/departments', ['view', 'edit'], self::T, ['right_edit' => 'deny']);
        $this->assertSame([], $this->shown($d));

        // group allow, individual allow: allowed
        $e = $this->person('hr_manager', []);
        $this->grant($e['profile'], '/fx/departments', ['view', 'edit'], self::T, ['right_edit' => 'allow']);
        $this->assertSame(['hrms.departments'], $this->shown($e));
    }

    public function test_a_screen_that_is_switched_off_or_deleted_or_not_open_to_the_organisation_hides_its_step(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $this->assertContains('hrms.departments', $this->shown($admin));

        DB::table('tblmenumaster_g2g')->where('access_link', '/fx/departments')->update(['status' => 0]);
        $this->assertNotContains('hrms.departments', $this->shown($admin), 'status 0: the screen is off');
        $this->assertContains('hrms.org_profile', $this->shown($admin));

        DB::table('tblmenumaster_g2g')->where('access_link', '/fx/departments')->update(['status' => 1, 'deleted_at' => '2026-12-01 10:00:00']);
        $this->assertNotContains('hrms.departments', $this->shown($admin), 'soft-deleted screen');

        DB::table('tblmenumaster_g2g')->where('access_link', '/fx/departments')->update(['deleted_at' => null, 'sub_institute_id' => '5,6']);
        $this->assertNotContains('hrms.departments', $this->shown($admin), 'a screen listed for other organisations only');

        foreach ([null, '', '1', '5,1,6'] as $open) {
            DB::table('tblmenumaster_g2g')->where('access_link', '/fx/departments')->update(['sub_institute_id' => $open]);
            $this->assertContains('hrms.departments', $this->shown($admin), 'open to the organisation: ' . var_export($open, true));
        }
    }

    public function test_a_link_with_no_menu_row_at_all_hides_its_step(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        DB::table('tblmenumaster_g2g')->where('access_link', '/fx/shifts')->delete();

        $this->assertNotContains('hrms.shifts', $this->shown($admin));
    }

    public function test_a_duplicate_menu_row_for_the_link_is_enough_when_one_of_them_grants_the_right(): void
    {
        $person = $this->person('hr_manager', []);
        $second = $this->menu('/fx/departments');           // a second, switched-on row carrying the same link
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => self::T, 'menu_id' => $second, 'profile_id' => $person['profile'], 'can_view' => 1, 'can_edit' => 1]);

        $this->assertSame(['hrms.departments'], $this->shown($person));
    }

    public function test_another_organisations_rights_row_or_person_never_shows_this_organisations_person_anything(): void
    {
        $theirs = $this->person('administrator', $this->allFixtureRights(), self::T2);
        $mine = $this->person('administrator', []);

        $this->assertNotSame([], $this->shown($theirs));
        $this->assertSame([], $this->shown($mine), 'rights belong to a profile: nothing of another organisation carries over');
    }

    public function test_nothing_about_a_hidden_step_appears_anywhere_in_what_a_person_is_given(): void
    {
        $employee = $this->person('employee', $this->allFixtureRights());
        $service = new OnboardingService();
        $viewer = $this->viewerOf($employee);

        $text = json_encode([$service->overview($viewer), $service->journey($viewer, 'hrms'), $service->journey($viewer, 'crm')]);

        foreach (\App\Domain\Onboarding\Catalogue\CatalogueRegistry::current()->steps() as $step) {
            if (in_array($step->key, ['hrms.read_policy', 'hrms.first_leave', 'crm.first_lead'], true)) {
                continue;
            }

            foreach ([$step->key, $step->title, $step->why, $step->doneWhen, $step->actionLabel, $step->actionLink] as $needle) {
                $this->assertStringNotContainsString($needle, (string) $text, "a hidden step's {$step->key} text leaked");
            }
        }

        $this->assertStringNotContainsString('Settings for the whole organisation', (string) $text, 'a journey with no visible step is not named either');
    }

    public function test_a_journey_with_no_visible_step_answers_exactly_as_one_that_does_not_exist(): void
    {
        $employee = $this->person('employee', $this->allFixtureRights());
        $service = new OnboardingService();

        $messages = [];
        foreach (['platform', 'nonsense'] as $module) {
            try {
                $service->journey($this->viewerOf($employee), $module);
                $this->fail("{$module} was shown");
            } catch (OnboardingNotFound $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertSame($messages[0], $messages[1]);
    }
}

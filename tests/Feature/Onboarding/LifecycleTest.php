<?php

namespace Tests\Feature\Onboarding;

use App\Domain\Onboarding\Errors\OnboardingInvalid;
use App\Domain\Onboarding\Errors\OnboardingNotFound;
use App\Domain\Onboarding\OnboardingService;
use App\Domain\Onboarding\Viewer;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * How the engine follows the organisation and the person (plan D4): everything is derived when asked, so a new organisation starts at "to do", a new person has no state, a
 * right granted later makes a journey appear, a right taken away makes steps vanish, and work done in any other screen is seen the next time anybody asks.
 */
class LifecycleTest extends TestCase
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

    private function service(): OnboardingService
    {
        return new OnboardingService();
    }

    /** @return array<string, string> step key => status, for a journey */
    private function statuses(array $person, string $module): array
    {
        $steps = $this->service()->journey($this->viewerOf($person), $module)['steps'];

        return array_column($steps, 'status', 'key');
    }

    private function card(array $person, string $module): ?array
    {
        foreach ($this->service()->overview($this->viewerOf($person))['journeys'] as $card) {
            if ($card['module'] === $module) {
                return $card;
            }
        }

        return null;
    }

    public function test_a_brand_new_organisation_starts_with_every_step_to_do_even_though_provisioning_seeded_rows(): void
    {
        // what provisioning leaves behind: an organisation profile row with empty columns, and the one administrator
        DB::table('fx_org')->insert(['sub_institute_id' => 1, 'legal_name' => null, 'industry' => null]);
        $admin = $this->person('administrator', $this->allFixtureRights());

        $this->assertSame([
            'hrms.org_profile' => 'todo', 'hrms.departments' => 'todo', 'hrms.people' => 'waiting', 'hrms.shifts' => 'todo', 'hrms.attendance_rules' => 'waiting', 'hrms.read_policy' => 'todo', 'hrms.first_leave' => 'todo',
        ], $this->statuses($admin, 'hrms'));
        $this->assertSame(['crm.pipeline' => 'todo', 'crm.first_lead' => 'todo'], $this->statuses($admin, 'crm'));

        $card = $this->card($admin, 'hrms');
        $this->assertSame(['done' => 0, 'total' => 5, 'skipped' => 0], $card['setup']);
        $this->assertSame(['done' => 0, 'total' => 2, 'skipped' => 0], $card['mine']);
        $this->assertSame(['key' => 'hrms.org_profile', 'title' => 'Fill in your organisation details', 'scope' => 'org'], $card['next']);
        $this->assertTrue($card['isNew']);

        // nothing found: no sentence and no numbers, so the screen has no "Found 0 of 1" to print; the seeded profile row says what is blank, in words
        $steps = array_column($this->service()->journey($this->viewerOf($admin), 'hrms')['steps'], null, 'key');
        $this->assertSame(['todo', null, null], [$steps['hrms.departments']['status'], $steps['hrms.departments']['detail'], $steps['hrms.departments']['progress']]);
        $this->assertSame(['todo', 'Still blank: legal name, industry', null], [$steps['hrms.org_profile']['status'], $steps['hrms.org_profile']['detail'], $steps['hrms.org_profile']['progress']]);
    }

    public function test_work_done_in_another_screen_is_seen_the_next_time_anybody_asks_and_is_never_remembered(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $other = $this->person('hr_manager', $this->allFixtureRights());

        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'Sales']);
        DB::table('fx_org')->insert(['sub_institute_id' => 1, 'legal_name' => 'Acme', 'industry' => 'Education']);

        foreach ([$admin, $other] as $person) {
            $steps = $this->service()->journey($this->viewerOf($person), 'hrms')['steps'];
            $by = array_column($steps, null, 'key');

            $this->assertSame('done', $by['hrms.departments']['status']);
            $this->assertSame('1 department', $by['hrms.departments']['detail']);
            $this->assertSame(['have' => 1, 'need' => 1], $by['hrms.departments']['progress']);
        }

        // the department is deleted again: the step goes back to todo, because nothing was ever stored
        DB::table('fx_departments')->update(['deleted_at' => '2026-12-21 11:00:00']);
        $this->assertSame('todo', $this->statuses($admin, 'hrms')['hrms.departments']);
        $this->assertSame(0, DB::table('g2g_onboarding_state')->count(), 'a derived step leaves no state behind');
    }

    public function test_an_organisation_step_is_shared_and_a_personal_step_is_the_persons_own(): void
    {
        $asha = $this->person('employee', $this->allFixtureRights());
        $ben = $this->person('employee', $this->allFixtureRights());

        DB::table('fx_leaves')->insert(['sub_institute_id' => 1, 'user_id' => $asha['id']]);

        $this->assertSame('done', $this->statuses($asha, 'hrms')['hrms.first_leave']);
        $this->assertSame('todo', $this->statuses($ben, 'hrms')['hrms.first_leave'], 'Asha applying for leave is not Ben applying');
    }

    public function test_a_new_employee_with_no_state_gets_a_path_built_from_their_role_and_rights_alone(): void
    {
        $this->person('administrator', $this->allFixtureRights());                   // the organisation exists and is busy
        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'Sales']);

        $new = $this->person('employee', ['/fx/leave' => ['view'], '/fx/policy' => ['view']]);

        $this->assertSame(0, DB::table('g2g_onboarding_state')->where('user_id', $new['id'])->count());
        $this->assertSame(['hrms.read_policy' => 'todo', 'hrms.first_leave' => 'todo'], $this->statuses($new, 'hrms'));
        $this->assertNull($this->card($new, 'crm'));
        $this->assertTrue($this->card($new, 'hrms')['isNew']);
    }

    public function test_a_right_granted_later_makes_the_journey_appear_as_new_until_it_is_opened(): void
    {
        $person = $this->person('employee', ['/fx/leave' => ['view']]);
        $this->assertNull($this->card($person, 'crm'));

        $this->grant($person['profile'], '/fx/crm/leads', ['view', 'add'], self::T);

        $card = $this->card($person, 'crm');
        $this->assertNotNull($card, 'the new right makes the journey appear');
        $this->assertTrue($card['isNew']);
        $this->assertTrue($this->card($person, 'hrms')['isNew'], 'hrms is also still unopened');

        $this->assertSame(['modules' => ['crm']], $this->service()->markSeen($this->viewerOf($person), ['crm']));

        $this->assertFalse($this->card($person, 'crm')['isNew']);
        $this->assertTrue($this->card($person, 'hrms')['isNew'], 'only the opened journey stopped being new');
        $this->assertSame(1, DB::table('g2g_onboarding_state')->where(['user_id' => $person['id'], 'step_key' => 'journey:crm', 'status' => 'seen'])->count());
    }

    public function test_marking_a_journey_seen_twice_keeps_one_row_and_ignores_what_the_person_cannot_see_or_nobody_defines(): void
    {
        $person = $this->person('employee', ['/fx/leave' => ['view']]);
        $service = $this->service();

        $service->markSeen($this->viewerOf($person), ['hrms', 'hrms']);
        $result = $service->markSeen($this->viewerOf($person), ['hrms', 'crm', 'platform', 'nonsense', '']);

        $this->assertSame(['modules' => ['hrms']], $result, 'only the journey they can see; no hint which of the others is hidden and which is unknown');
        $this->assertSame(['journey:hrms'], DB::table('g2g_onboarding_state')->pluck('step_key')->all());
    }

    public function test_a_right_taken_away_makes_its_steps_vanish_and_a_stored_state_is_not_shown_for_them(): void
    {
        $person = $this->person('hr_manager', ['/fx/departments' => ['view', 'edit'], '/fx/people' => ['view', 'add'], '/fx/leave' => ['view']]);
        $this->assertSame(['hrms.departments', 'hrms.people', 'hrms.first_leave'], array_keys($this->statuses($person, 'hrms')));

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', $person['profile'])->where('menu_id', $this->menuId('/fx/people'))->delete();

        $this->assertSame(['hrms.departments', 'hrms.first_leave'], array_keys($this->statuses($person, 'hrms')));

        // and one cannot act on what is no longer visible
        $this->expectException(OnboardingNotFound::class);
        $this->service()->setState($this->viewerOf($person), 'hrms.people', 'acknowledge');
    }

    public function test_a_person_with_no_role_gets_no_journeys_and_the_one_notice_and_is_never_guessed_at(): void
    {
        $noKey = $this->person(null, $this->allFixtureRights());                                  // a profile with no role key and a name nobody maps
        $noProfile = $this->person('administrator', [], self::T, ['user_profile_id' => null]);
        $noTenant = $this->person('administrator', $this->allFixtureRights(), self::T, ['sub_institute_id' => null]);

        // the way the controller builds them: from the token's own user, so a user with no profile has none
        $scope = fn (array $person, ?int $profile) => new \App\Services\Ai\AiRequestScope($person['id'], 'staff', $person['tenant'], [$person['tenant']], $profile, null, false, false);

        foreach ([Viewer::fromScope($scope($noKey, $noKey['profile'])), Viewer::fromScope($scope($noProfile, null))] as $viewer) {
            $overview = $this->service()->overview($viewer);

            $this->assertSame([], $overview['journeys']);
            $this->assertSame('no_role', $overview['viewer']['notice']);
            $this->assertNull($overview['viewer']['role']);
            $this->assertFalse($overview['viewer']['canManage']);
        }

        $overview = $this->service()->overview(new Viewer(0, $noTenant['id'], $noTenant['profile'], 'administrator'));
        $this->assertSame([], $overview['journeys']);
        $this->assertSame('no_role', $overview['viewer']['notice']);

        $this->expectException(OnboardingNotFound::class);
        $this->service()->journey(new Viewer(self::T, $noKey['id'], $noKey['profile'], null), 'hrms');
    }

    public function test_a_step_waits_on_its_prerequisite_until_it_is_done_or_skipped_and_the_screen_is_told_what_it_waits_on(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());

        $people = array_column($this->service()->journey($this->viewerOf($admin), 'hrms')['steps'], null, 'key')['hrms.people'];
        $this->assertSame('waiting', $people['status']);
        $this->assertSame(['key' => 'hrms.departments', 'title' => 'Add your departments'], $people['waitingOn']);
        $this->assertSame('todo', $this->service()->journey($this->viewerOf($admin), 'hrms')['steps'][1]['status']);

        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'Sales']);
        $people = array_column($this->service()->journey($this->viewerOf($admin), 'hrms')['steps'], null, 'key')['hrms.people'];
        $this->assertSame(['todo', null], [$people['status'], $people['waitingOn']]);
    }

    public function test_a_prerequisite_the_person_cannot_see_is_ignored_and_never_named(): void
    {
        // people comes after departments; this HR manager may add people but may not open departments at all
        $person = $this->person('hr_manager', ['/fx/people' => ['view', 'add']]);

        $step = $this->service()->journey($this->viewerOf($person), 'hrms')['steps'][0];

        $this->assertSame('hrms.people', $step['key']);
        $this->assertSame(['todo', null], [$step['status'], $step['waitingOn']]);
        $this->assertStringNotContainsString('Add your departments', json_encode($step));
    }

    public function test_a_skipped_prerequisite_releases_the_step_waiting_on_it(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $viewer = $this->viewerOf($admin);
        $steps = fn () => array_column($this->service()->journey($viewer, 'hrms')['steps'], null, 'key');

        // attendance rules come after shifts, and shifts can be skipped
        $this->assertSame(['waiting', 'hrms.shifts'], [$steps()['hrms.attendance_rules']['status'], $steps()['hrms.attendance_rules']['waitingOn']['key']]);

        // a step that is not skippable stays in the way: departments cannot be skipped, so people keep waiting
        try {
            $this->service()->setState($viewer, 'hrms.departments', 'skip');
            $this->fail('a step that is not skippable was skipped');
        } catch (OnboardingInvalid) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('waiting', $steps()['hrms.people']['status']);

        $this->service()->setState($viewer, 'hrms.shifts', 'skip');

        $this->assertSame(['skipped', 'todo'], [$steps()['hrms.shifts']['status'], $steps()['hrms.attendance_rules']['status']], 'a skipped prerequisite releases the step');
        $this->assertNull($steps()['hrms.attendance_rules']['waitingOn']);
    }

    public function test_skipping_removes_a_step_from_the_total_reports_it_separately_and_never_counts_it_as_done(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());

        $before = $this->card($admin, 'hrms');
        $this->assertSame(['done' => 0, 'total' => 5, 'skipped' => 0], $before['setup']);

        $step = $this->service()->setState($this->viewerOf($admin), 'hrms.shifts', 'skip', 'We have no night shift');

        $this->assertSame('skipped', $step['status']);
        $this->assertSame('skipped', $step['state']['status']);
        $this->assertSame('We have no night shift', $step['state']['note']);
        $this->assertSame('Asha Rao', $step['state']['by']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $step['state']['at']);
        $this->assertFalse($step['canSkip']);

        $after = $this->card($admin, 'hrms');
        $this->assertSame(['done' => 0, 'total' => 4, 'skipped' => 1], $after['setup'], 'skipped leaves the total, is reported on its own, and is not done');

        // the data wins over a stale skip: when shifts are really set up the step is done and the skip row is not shown
        DB::table('fx_shifts')->insert(['sub_institute_id' => 1, 'active' => 1]);
        $steps = array_column($this->service()->journey($this->viewerOf($admin), 'hrms')['steps'], null, 'key');
        $this->assertSame(['done', null], [$steps['hrms.shifts']['status'], $steps['hrms.shifts']['state']]);
    }

    public function test_a_manual_step_is_done_only_by_acknowledging_and_reopening_puts_it_back(): void
    {
        $person = $this->person('employee', $this->allFixtureRights());
        $viewer = $this->viewerOf($person);

        $step = array_column($this->service()->journey($viewer, 'hrms')['steps'], null, 'key')['hrms.read_policy'];
        $this->assertSame(['todo', true, true], [$step['status'], $step['canAcknowledge'], $step['canSkip']]);

        $step = $this->service()->setState($viewer, 'hrms.read_policy', 'acknowledge');
        $this->assertSame(['done', 'acknowledged'], [$step['status'], $step['state']['status']]);
        $this->assertSame(['done' => 1, 'total' => 2, 'skipped' => 0], $this->card($person, 'hrms')['mine']);

        $step = $this->service()->setState($viewer, 'hrms.read_policy', 'reopen');
        $this->assertSame(['todo', null], [$step['status'], $step['state']]);
        $this->assertSame(0, DB::table('g2g_onboarding_state')->count());
    }

    public function test_a_personal_manual_state_is_the_persons_own_and_an_organisation_one_is_shared(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $other = $this->person('administrator', $this->allFixtureRights());
        $asha = $this->person('employee', $this->allFixtureRights());
        $ben = $this->person('employee', $this->allFixtureRights());

        // personal: Asha's acknowledgement is not Ben's
        $this->service()->setState($this->viewerOf($asha), 'hrms.read_policy', 'acknowledge');
        $this->assertSame('done', $this->statuses($asha, 'hrms')['hrms.read_policy']);
        $this->assertSame('todo', $this->statuses($ben, 'hrms')['hrms.read_policy']);
        $this->assertSame(1, DB::table('g2g_onboarding_state')->where('user_id', $asha['id'])->count());

        // organisation: one administrator's acknowledgement is every administrator's, stored once under user 0
        $this->service()->setState($this->viewerOf($admin), 'crm.pipeline', 'acknowledge');
        $this->assertSame('done', $this->statuses($other, 'crm')['crm.pipeline']);
        $this->assertSame(1, DB::table('g2g_onboarding_state')->where(['user_id' => 0, 'step_key' => 'crm.pipeline'])->count());
    }

    public function test_a_step_that_is_waiting_cannot_be_acknowledged_out_of_order(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        $viewer = $this->viewerOf($admin);

        try {
            $this->service()->setState($viewer, 'hrms.attendance_rules', 'acknowledge');   // manual, but waiting on shifts
            $this->fail('a waiting step was acknowledged');
        } catch (OnboardingInvalid $e) {
            $this->assertStringContainsString('Set up shifts', $e->getMessage());
        }
        $this->assertSame(0, DB::table('g2g_onboarding_state')->count(), 'nothing was written');

        // shifts done in its own screen: now the step can be acknowledged
        DB::table('fx_shifts')->insert(['sub_institute_id' => 1, 'active' => 1]);
        $this->assertSame('done', $this->service()->setState($viewer, 'hrms.attendance_rules', 'acknowledge')['status']);
    }

    public function test_one_organisations_state_never_touches_another(): void
    {
        $mine = $this->person('administrator', $this->allFixtureRights());
        $theirs = $this->person('administrator', $this->allFixtureRights(), self::T2);

        $this->service()->setState($this->viewerOf($mine), 'crm.pipeline', 'acknowledge');

        $this->assertSame('done', $this->statuses($mine, 'crm')['crm.pipeline']);
        $this->assertSame('todo', $this->statuses($theirs, 'crm')['crm.pipeline']);
        $this->assertSame([1], DB::table('g2g_onboarding_state')->pluck('sub_institute_id')->unique()->values()->all());
    }

    public function test_a_step_whose_table_has_gone_does_not_break_the_screen_for_everybody(): void
    {
        $admin = $this->person('administrator', $this->allFixtureRights());
        \Illuminate\Support\Facades\Schema::drop('fx_shifts');

        $statuses = $this->statuses($admin, 'hrms');

        $this->assertSame('todo', $statuses['hrms.shifts'], 'the broken step reads as to do');
        $this->assertSame('todo', $statuses['hrms.departments'], 'and every other step still answers');
    }
}

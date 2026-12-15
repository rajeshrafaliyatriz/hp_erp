<?php

namespace Tests\Unit\Fields;

use App\Domain\Fields\Policy\RecordPolicy;
use App\Domain\Fields\Policy\RoleSetPolicy;
use PHPUnit\Framework\TestCase;

/**
 * The stock record policy. The employee entity uses it as view = administrator, hr_manager, hr_executive or the person themself; edit = administrator, hr_manager,
 * hr_executive. Organisation 1 is the actor's own; the record id of an employee is the user id.
 */
final class RoleSetPolicyTest extends TestCase
{
    private const HR = ['administrator', 'hr_manager', 'hr_executive'];

    public function test_it_is_a_record_policy(): void
    {
        $this->assertInstanceOf(RecordPolicy::class, new RoleSetPolicy(self::HR, self::HR));
    }

    public function test_the_hr_roles_view_and_edit_any_record_of_their_own_organisation(): void
    {
        $policy = new RoleSetPolicy(self::HR, self::HR);

        foreach (self::HR as $role) {
            $actor = FieldBuilder::actor(['userId' => 10, 'orgId' => 1, 'roleKey' => $role]);

            $this->assertTrue($policy->canView($actor, 1, 555), $role);
            $this->assertTrue($policy->canEdit($actor, 1, 555), $role);
        }
    }

    public function test_an_ordinary_employee_views_only_themself_and_edits_nobody(): void
    {
        $policy = new RoleSetPolicy(self::HR, self::HR);
        $me = FieldBuilder::actor(['userId' => 10, 'orgId' => 1, 'roleKey' => 'employee']);

        $this->assertTrue($policy->canView($me, 1, 10), 'my own record');
        $this->assertFalse($policy->canView($me, 1, 11), 'a colleague');
        $this->assertFalse($policy->canEdit($me, 1, 10), 'viewing yourself is not editing yourself');
        $this->assertFalse($policy->canEdit($me, 1, 11));
    }

    public function test_self_view_can_be_switched_off(): void
    {
        $policy = new RoleSetPolicy(self::HR, self::HR, selfCanView: false);
        $me = FieldBuilder::actor(['userId' => 10, 'orgId' => 1, 'roleKey' => 'employee']);

        $this->assertFalse($policy->canView($me, 1, 10));
        $this->assertTrue($policy->canView(FieldBuilder::actor(['userId' => 10, 'orgId' => 1, 'roleKey' => 'hr_manager']), 1, 10), 'a role still views');
    }

    public function test_nobody_reaches_into_another_organisation_by_role_or_by_being_the_record(): void
    {
        $policy = new RoleSetPolicy(self::HR, self::HR);

        $hr = FieldBuilder::actor(['userId' => 10, 'orgId' => 1, 'roleKey' => 'administrator']);
        $this->assertFalse($policy->canView($hr, 2, 555), 'an administrator of organisation 1 on organisation 2');
        $this->assertFalse($policy->canEdit($hr, 2, 555));

        $me = FieldBuilder::actor(['userId' => 10, 'orgId' => 1, 'roleKey' => 'employee']);
        $this->assertFalse($policy->canView($me, 2, 10), 'the same user id in another organisation is another person');
    }

    public function test_an_actor_with_no_organisation_is_refused_everything(): void
    {
        $policy = new RoleSetPolicy(self::HR, self::HR);
        $nowhere = FieldBuilder::actor(['userId' => 10, 'orgId' => null, 'roleKey' => 'administrator']);

        $this->assertFalse($policy->canView($nowhere, 1, 10));
        $this->assertFalse($policy->canEdit($nowhere, 1, 10));
    }

    public function test_a_platform_owner_is_never_granted_anything_by_a_policy(): void
    {
        $policy = new RoleSetPolicy(self::HR, self::HR);

        $owner = FieldBuilder::actor(['userId' => 10, 'orgId' => 1, 'roleKey' => 'employee', 'isPlatformOwner' => true]);
        $this->assertFalse($policy->canEdit($owner, 1, 555), 'no role, so no edit, owner or not');
        $this->assertFalse($policy->canView($owner, 1, 555));
        $this->assertTrue($policy->canView($owner, 1, 10), 'their own record, like anyone');

        $this->assertFalse($policy->canView($owner, 2, 555), 'another organisation');
        $this->assertFalse($policy->canEdit(FieldBuilder::actor(['orgId' => 1, 'roleKey' => 'employee', 'isPlatformOwner' => true]), 2, 555));
    }

    public function test_a_delegate_is_judged_by_role_and_organisation_like_anyone_else(): void
    {
        $policy = new RoleSetPolicy(self::HR, self::HR);

        $this->assertTrue($policy->canEdit(FieldBuilder::actor(['orgId' => 1, 'roleKey' => 'administrator', 'isDelegate' => true]), 1, 555));
        $this->assertFalse($policy->canEdit(FieldBuilder::actor(['orgId' => 1, 'roleKey' => 'employee', 'isDelegate' => true]), 1, 555));
    }

    public function test_the_role_is_compared_without_case_and_a_missing_role_matches_nothing(): void
    {
        $policy = new RoleSetPolicy(self::HR, self::HR);

        $this->assertTrue($policy->canEdit(FieldBuilder::actor(['orgId' => 1, 'roleKey' => ' HR_Manager ']), 1, 555));
        $this->assertFalse($policy->canEdit(FieldBuilder::actor(['orgId' => 1, 'roleKey' => null]), 1, 555));
        $this->assertFalse($policy->canView(FieldBuilder::actor(['userId' => 10, 'orgId' => 1, 'roleKey' => null]), 1, 555));
    }

    public function test_an_empty_role_set_allows_nobody_but_the_person_themself_to_view(): void
    {
        $policy = new RoleSetPolicy([], []);
        $admin = FieldBuilder::actor(['userId' => 10, 'orgId' => 1, 'roleKey' => 'administrator']);

        $this->assertFalse($policy->canView($admin, 1, 555));
        $this->assertFalse($policy->canEdit($admin, 1, 555));
        $this->assertTrue($policy->canView($admin, 1, 10));
    }

    public function test_view_and_edit_are_separate_sets(): void
    {
        $policy = new RoleSetPolicy(['auditor'], ['hr_manager'], selfCanView: false);

        $auditor = FieldBuilder::actor(['orgId' => 1, 'roleKey' => 'auditor']);
        $this->assertTrue($policy->canView($auditor, 1, 5));
        $this->assertFalse($policy->canEdit($auditor, 1, 5), 'viewing does not edit');

        $hr = FieldBuilder::actor(['orgId' => 1, 'roleKey' => 'hr_manager']);
        $this->assertTrue($policy->canEdit($hr, 1, 5));
        $this->assertFalse($policy->canView($hr, 1, 5), 'editing is not viewing unless the view set says so');
    }

    public function test_a_user_with_no_id_is_nobodys_own_record(): void
    {
        $policy = new RoleSetPolicy(self::HR, self::HR);

        $this->assertFalse($policy->canView(FieldBuilder::actor(['userId' => 0, 'orgId' => 1, 'roleKey' => 'employee']), 1, 0));
    }
}

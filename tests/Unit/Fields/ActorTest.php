<?php

namespace Tests\Unit\Fields;

use App\Domain\Fields\Actor;
use PHPUnit\Framework\TestCase;

/**
 * The one small piece of logic the resolver, the guard and the policy all lean on: does this person's role key appear in a list. A list can come from a text column split on
 * commas, so it may hold blanks; a person with no role must never match one.
 */
final class ActorTest extends TestCase
{
    public function test_a_role_matches_without_regard_to_case_or_stray_spaces(): void
    {
        $actor = FieldBuilder::actor(['roleKey' => '  HR_Manager ']);

        $this->assertTrue($actor->hasAnyRole(['hr_manager']));
        $this->assertTrue($actor->hasAnyRole(['administrator', ' Hr_Manager']));
        $this->assertFalse($actor->hasAnyRole(['hr_executive', 'administrator']));
        $this->assertFalse($actor->hasAnyRole([]));
    }

    public function test_a_person_with_no_role_matches_nothing_not_even_a_blank_entry(): void
    {
        foreach ([null, '', '   '] as $role) {
            $actor = FieldBuilder::actor(['roleKey' => $role]);

            $this->assertFalse($actor->hasAnyRole(['']), 'a blank entry (explode of an empty column) must not match, role ' . var_export($role, true));
            $this->assertFalse($actor->hasAnyRole(['  ', null]));
            $this->assertFalse($actor->hasAnyRole(['administrator']));
            $this->assertFalse($actor->hasAnyRole([]));
        }
    }

    public function test_entries_that_are_not_text_never_match(): void
    {
        $actor = FieldBuilder::actor(['roleKey' => 'administrator']);

        $this->assertFalse($actor->hasAnyRole([null, 5, true, ['administrator']]));
        $this->assertTrue($actor->hasAnyRole([null, 'administrator']));
    }

    public function test_the_privileged_roles_are_these_three_and_a_platform_owner_is_not_privileged_by_role(): void
    {
        $this->assertSame(['administrator', 'hr_manager', 'hr_executive'], Actor::PRIVILEGED_ROLES);

        foreach (Actor::PRIVILEGED_ROLES as $role) {
            $this->assertTrue(FieldBuilder::actor(['roleKey' => $role])->hasPrivilegedRole(), $role);
        }

        $this->assertFalse(FieldBuilder::actor(['roleKey' => 'employee'])->hasPrivilegedRole());
        $this->assertFalse(FieldBuilder::actor(['roleKey' => null])->hasPrivilegedRole());
        $this->assertFalse(FieldBuilder::actor(['roleKey' => 'employee', 'isPlatformOwner' => true])->hasPrivilegedRole());
    }

    public function test_the_actor_is_what_the_brief_says_a_named_argument_value_with_two_optional_flags(): void
    {
        $actor = new Actor(userId: 7, orgId: 3, roleKey: 'employee', profileId: 9);

        $this->assertSame([7, 3, 'employee', 9, false, false], [$actor->userId, $actor->orgId, $actor->roleKey, $actor->profileId, $actor->isPlatformOwner, $actor->isDelegate]);
    }
}

<?php

namespace Tests\Unit\Fields;

use App\Domain\Fields\FieldAuthority;
use App\Domain\Fields\Scope;
use App\Domain\Fields\State;
use PHPUnit\Framework\TestCase;

/**
 * Rule R4 beyond the eight cases of the scope table: the traps around null, the delegate in the parent's own context, the legacy flag winning over any scope, and a
 * platform owner having no power over an organisation's private field.
 */
final class FieldAuthorityTest extends TestCase
{
    public function test_an_organisation_changes_its_own_field_and_nobody_elses(): void
    {
        $field = FieldBuilder::definition(['scope' => Scope::ORG, 'ownerOrgId' => 1]);

        $this->assertTrue(FieldAuthority::canManage($field, 1, FieldBuilder::actor(['orgId' => 1])));
        $this->assertFalse(FieldAuthority::canManage($field, 2, FieldBuilder::actor(['orgId' => 2])));
    }

    public function test_a_platform_owner_has_no_power_over_an_organisations_private_or_group_field(): void
    {
        $owner = FieldBuilder::actor(['orgId' => 5, 'isPlatformOwner' => true]);

        $this->assertFalse(FieldAuthority::canManage(FieldBuilder::definition(['scope' => Scope::ORG, 'ownerOrgId' => 1]), 5, $owner));
        $this->assertFalse(FieldAuthority::canManage(FieldBuilder::definition(['scope' => Scope::GROUP, 'ownerOrgId' => 1]), 5, $owner));
    }

    public function test_a_platform_field_is_changed_by_a_platform_owner_whatever_the_request_organisation_is(): void
    {
        $field = FieldBuilder::definition(['scope' => Scope::PLATFORM, 'ownerOrgId' => null]);

        $this->assertTrue(FieldAuthority::canManage($field, 5, FieldBuilder::actor(['isPlatformOwner' => true])));
        $this->assertTrue(FieldAuthority::canManage($field, null, FieldBuilder::actor(['isPlatformOwner' => true])));
        $this->assertFalse(FieldAuthority::canManage($field, 5, FieldBuilder::actor(['isPlatformOwner' => false])));
    }

    public function test_the_legacy_flag_wins_over_every_scope_and_over_a_platform_owner(): void
    {
        foreach ([Scope::ORG, Scope::GROUP, Scope::PLATFORM] as $scope) {
            $field = FieldBuilder::definition(['scope' => $scope, 'ownerOrgId' => $scope === Scope::PLATFORM ? null : 1, 'legacyCommonToAll' => true]);

            $this->assertFalse(FieldAuthority::canManage($field, 1, FieldBuilder::actor(['orgId' => 1, 'isPlatformOwner' => true])), $scope);
        }
    }

    public function test_a_group_field_is_changed_only_from_the_parents_own_context_never_by_a_delegate(): void
    {
        $field = FieldBuilder::definition(['scope' => Scope::GROUP, 'ownerOrgId' => 1]);

        $this->assertTrue(FieldAuthority::canManage($field, 1, FieldBuilder::actor(['orgId' => 1, 'isDelegate' => false])));
        $this->assertFalse(FieldAuthority::canManage($field, 1, FieldBuilder::actor(['orgId' => 1, 'isDelegate' => true])), 'a delegate account never counts as the parent context');
        $this->assertFalse(FieldAuthority::canManage($field, 2, FieldBuilder::actor(['orgId' => 2])), 'a branch administrator');
        $this->assertFalse(FieldAuthority::canManage($field, 2, FieldBuilder::actor(['orgId' => 2, 'isDelegate' => true])), 'a group administrator working inside a branch');
    }

    public function test_a_delegate_may_still_change_the_branchs_own_private_field(): void
    {
        $field = FieldBuilder::definition(['scope' => Scope::ORG, 'ownerOrgId' => 2]);

        $this->assertTrue(FieldAuthority::canManage($field, 2, FieldBuilder::actor(['orgId' => 2, 'isDelegate' => true])));
    }

    public function test_null_never_equals_null(): void
    {
        $actor = FieldBuilder::actor(['orgId' => null]);

        $this->assertFalse(FieldAuthority::canManage(FieldBuilder::definition(['scope' => Scope::ORG, 'ownerOrgId' => null]), null, $actor), 'an org field with no owner, a request with no organisation');
        $this->assertFalse(FieldAuthority::canManage(FieldBuilder::definition(['scope' => Scope::GROUP, 'ownerOrgId' => null]), null, $actor));
        $this->assertFalse(FieldAuthority::canManage(FieldBuilder::definition(['scope' => Scope::ORG, 'ownerOrgId' => 1]), null, $actor), 'no organisation, no change');
        $this->assertFalse(FieldAuthority::canManage(FieldBuilder::definition(['scope' => Scope::ORG, 'ownerOrgId' => null]), 1, FieldBuilder::actor(['orgId' => 1])), 'an ownerless private field belongs to nobody');
    }

    public function test_a_scope_nobody_has_heard_of_can_be_changed_by_nobody(): void
    {
        $this->assertFalse(FieldAuthority::canManage(FieldBuilder::definition(['scope' => 'planet', 'ownerOrgId' => 1]), 1, FieldBuilder::actor(['orgId' => 1, 'isPlatformOwner' => true])));
    }

    public function test_the_state_of_the_definition_is_not_part_of_the_authority(): void
    {
        foreach ([State::ACTIVE, State::HIDDEN, State::REMOVED] as $state) {
            $this->assertTrue(FieldAuthority::canManage(FieldBuilder::definition(['ownerOrgId' => 1, 'state' => $state]), 1, FieldBuilder::actor(['orgId' => 1])), $state);
        }
    }
}

<?php

namespace Tests\Unit\Fields;

use App\Domain\Fields\FieldResolver;
use App\Domain\Fields\FieldType;
use App\Domain\Fields\ResolvedField;
use App\Domain\Fields\Scope;
use App\Domain\Fields\State;
use App\Domain\Fields\Surface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the resolver does on top of the scope table: the role rules, sensitive fields, `required` and `editable` per screen, the reason sentences, the editor's view, and the
 * traps around nulls. (The scope table itself is `ScopeVectorsTest`.) Organisation 1 is "us"; organisation 2 is its parent in the tests that need one.
 */
final class ResolverRulesTest extends TestCase
{
    // ── null organisation, unknown surface ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_null_organisation_sees_nothing_not_even_a_legacy_or_an_enabled_platform_field(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1]),
            FieldBuilder::definition(['id' => 2, 'ownerOrgId' => 9, 'legacyCommonToAll' => true]),
            FieldBuilder::definition(['id' => 3, 'scope' => Scope::PLATFORM, 'ownerOrgId' => null]),
        ];

        $this->assertSame([], FieldResolver::resolve($defs, null, null, [3 => true], Surface::EDIT, FieldBuilder::actor(['orgId' => null])));
        $this->assertSame([], FieldResolver::forEditor($defs, null, null, [3 => true], Surface::EDIT, FieldBuilder::actor(['orgId' => null])));
    }

    public function test_an_unknown_surface_is_refused_loudly_instead_of_returning_a_quiet_empty_list(): void
    {
        foreach (['import', 'LIST', '', 'edit '] as $surface) {
            try {
                FieldResolver::resolve([FieldBuilder::definition()], 1, null, [], $surface, FieldBuilder::actor());
                $this->fail("the surface \"{$surface}\" was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('create, edit, detail, list, filter, export', $e->getMessage());
            }
        }

        $this->expectException(InvalidArgumentException::class);
        FieldResolver::forEditor([], null, null, [], 'import', FieldBuilder::actor());
    }

    // ── editable and required per surface ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: bool}> */
    public static function surfaces(): array
    {
        return [
            'create' => [Surface::CREATE, true],
            'edit' => [Surface::EDIT, true],
            'detail' => [Surface::DETAIL, false],
            'list' => [Surface::LIST, false],
            'filter' => [Surface::FILTER, false],
            'export' => [Surface::EXPORT, false],
        ];
    }

    #[DataProvider('surfaces')]
    public function test_a_field_is_editable_and_required_only_on_create_and_edit(string $surface, bool $typing): void
    {
        $fields = $this->resolve([FieldBuilder::definition(['id' => 1, 'required' => true])], $surface);

        $this->assertCount(1, $fields);
        $this->assertSame($typing, $fields[0]->editable, "editable on {$surface}");
        $this->assertSame($typing, $fields[0]->required, "required on {$surface}");
    }

    #[DataProvider('surfaces')]
    public function test_a_field_that_is_not_required_is_never_required(string $surface, bool $typing): void
    {
        $fields = $this->resolve([FieldBuilder::definition(['id' => 1, 'required' => false])], $surface);

        $this->assertSame($typing, $fields[0]->editable);
        $this->assertFalse($fields[0]->required);
    }

    public function test_a_required_field_the_role_may_not_edit_is_not_required_of_that_person(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'required' => true, 'editRoles' => ['hr_manager']])];

        $mine = $this->resolve($defs, Surface::CREATE, ['roleKey' => 'employee']);
        $this->assertFalse($mine[0]->editable);
        $this->assertFalse($mine[0]->required, 'a field nobody here can type in must never block a save');

        $hr = $this->resolve($defs, Surface::CREATE, ['roleKey' => 'hr_manager']);
        $this->assertTrue($hr[0]->editable);
        $this->assertTrue($hr[0]->required);
    }

    // ── role rules ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_empty_role_lists_leave_the_decision_to_the_records_policy(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'viewRoles' => [], 'editRoles' => []])];

        foreach (['employee', 'administrator', null, 'anything_else'] as $role) {
            $fields = $this->resolve($defs, Surface::EDIT, ['roleKey' => $role]);

            $this->assertCount(1, $fields, 'role ' . var_export($role, true));
            $this->assertTrue($fields[0]->editable);
        }
    }

    public function test_view_roles_restrict_who_gets_the_field(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'viewRoles' => ['hr_manager', 'administrator']])];

        $this->assertCount(1, $this->resolve($defs, Surface::DETAIL, ['roleKey' => 'hr_manager']));
        $this->assertCount(1, $this->resolve($defs, Surface::DETAIL, ['roleKey' => 'administrator']));
        $this->assertCount(1, $this->resolve($defs, Surface::DETAIL, ['roleKey' => '  HR_Manager ']), 'role keys are compared without case or stray spaces');
        $this->assertSame([], $this->resolve($defs, Surface::DETAIL, ['roleKey' => 'employee']));
        $this->assertSame([], $this->resolve($defs, Surface::DETAIL, ['roleKey' => null]), 'a person with no role is in no list');
        $this->assertSame([], $this->resolve($defs, Surface::EDIT, ['roleKey' => 'employee']));
    }

    public function test_a_platform_owner_passes_every_role_list(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'viewRoles' => ['hr_manager'], 'editRoles' => ['hr_manager']])];

        $fields = $this->resolve($defs, Surface::EDIT, ['roleKey' => 'employee', 'isPlatformOwner' => true]);

        $this->assertCount(1, $fields);
        $this->assertTrue($fields[0]->editable);
    }

    public function test_edit_roles_restrict_who_may_type_but_everyone_who_may_view_still_sees_it(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'editRoles' => ['hr_manager']])];

        $this->assertTrue($this->resolve($defs, Surface::EDIT, ['roleKey' => 'hr_manager'])[0]->editable);
        $this->assertFalse($this->resolve($defs, Surface::EDIT, ['roleKey' => 'employee'])[0]->editable);
        $this->assertFalse($this->resolve($defs, Surface::EDIT, ['roleKey' => null])[0]->editable);
    }

    public function test_view_and_edit_roles_apply_to_group_platform_and_legacy_fields_too(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'scope' => Scope::GROUP, 'ownerOrgId' => 2, 'viewRoles' => ['hr_manager']]),
            FieldBuilder::definition(['id' => 2, 'scope' => Scope::PLATFORM, 'ownerOrgId' => null, 'viewRoles' => ['hr_manager']]),
            FieldBuilder::definition(['id' => 3, 'ownerOrgId' => 9, 'legacyCommonToAll' => true, 'viewRoles' => ['hr_manager']]),
        ];

        $this->assertSame([], $this->resolve($defs, Surface::DETAIL, ['roleKey' => 'employee'], 1, 2, [2 => true]));
        $this->assertSame([1, 2, 3], self::ids($this->resolve($defs, Surface::DETAIL, ['roleKey' => 'hr_manager'], 1, 2, [2 => true])));
    }

    public function test_edit_roles_do_not_widen_who_can_view_and_the_settings_screen_still_lists_the_field(): void
    {
        // Read literally: a non-empty viewRoles restricts to those roles, nothing else grants view. Someone who may edit but not view is a mistaken setup; the
        // administrator who made it must still find the field in the settings, or they could never repair it.
        $defs = [FieldBuilder::definition(['id' => 1, 'viewRoles' => ['hr_manager'], 'editRoles' => ['administrator']])];

        $this->assertSame([], $this->resolve($defs, Surface::EDIT, ['roleKey' => 'administrator']));

        $editor = FieldResolver::forEditor($defs, 1, null, [], Surface::EDIT, FieldBuilder::actor(['roleKey' => 'administrator']));
        $this->assertSame([1], self::ids($editor));
    }

    // ── sensitive fields ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: ?string, 1: bool, 2: list<string>, 3: ?bool}> role, platform owner, the field's editRoles, then: null = not shown, else masked */
    public static function sensitiveOnLists(): array
    {
        return [
            'administrator who is no editor is masked' => ['administrator', false, [], true],
            'hr manager who is no editor is masked' => ['hr_manager', false, [], true],
            'hr executive who is no editor is masked' => ['hr_executive', false, [], true],
            'privileged and an editor sees it unmasked' => ['hr_manager', false, ['hr_manager'], false],
            'privileged but the edit roles name someone else is masked' => ['administrator', false, ['hr_manager'], true],
            'an editor who is not privileged sees it unmasked' => ['payroll', false, ['payroll'], false],
            'an ordinary employee does not get the field at all' => ['employee', false, [], null],
            'an ordinary employee is not helped by other edit roles' => ['employee', false, ['hr_manager'], null],
            'a person with no role does not get the field' => [null, false, [], null],
            'a platform owner sees it unmasked' => ['employee', true, [], false],
        ];
    }

    #[DataProvider('sensitiveOnLists')]
    public function test_a_sensitive_field_in_a_list_or_an_export(?string $role, bool $platformOwner, array $editRoles, ?bool $masked): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'sensitive' => true, 'editRoles' => $editRoles])];

        foreach ([Surface::LIST, Surface::EXPORT] as $surface) {
            $fields = $this->resolve($defs, $surface, ['roleKey' => $role, 'isPlatformOwner' => $platformOwner]);

            if ($masked === null) {
                $this->assertSame([], $fields, "hidden on {$surface}");
            } else {
                $this->assertCount(1, $fields, "shown on {$surface}");
                $this->assertSame($masked, $fields[0]->masked, "masked on {$surface}");
            }
        }
    }

    public function test_a_sensitive_field_is_neither_hidden_nor_masked_on_the_other_surfaces(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'sensitive' => true])];

        foreach ([Surface::CREATE, Surface::EDIT, Surface::DETAIL] as $surface) {
            foreach (['employee', 'administrator', null] as $role) {
                $fields = $this->resolve($defs, $surface, ['roleKey' => $role]);

                $this->assertCount(1, $fields, "{$surface} / " . var_export($role, true));
                $this->assertFalse($fields[0]->masked);
            }
        }
    }

    /** @return array<string, array{0: ?string, 1: bool, 2: list<string>, 3: bool}> role, platform owner, the field's editRoles, then: may filter by it */
    public static function sensitiveInAFilter(): array
    {
        return [
            'an editor who may see the real value can filter by it' => ['hr_manager', false, ['hr_manager'], true],
            'a platform owner can' => ['employee', true, [], true],
            'a privileged role who is shown only the mask cannot' => ['administrator', false, [], false],
            'a privileged role whose edit roles name someone else cannot' => ['hr_manager', false, ['administrator'], false],
            'an ordinary employee cannot' => ['employee', false, [], false],
            'a person with no role cannot' => [null, false, [], false],
        ];
    }

    /** A hidden answer must not be readable one guess at a time through a filter. */
    #[DataProvider('sensitiveInAFilter')]
    public function test_a_sensitive_field_is_a_filter_only_for_a_person_who_may_see_its_real_value(?string $role, bool $platformOwner, array $editRoles, bool $mayFilter): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'sensitive' => true, 'editRoles' => $editRoles])];

        $fields = $this->resolve($defs, Surface::FILTER, ['roleKey' => $role, 'isPlatformOwner' => $platformOwner]);

        $this->assertSame($mayFilter ? [1] : [], self::ids($fields));
        $this->assertSame([1], self::ids($this->resolve([FieldBuilder::definition(['id' => 1, 'sensitive' => false])], Surface::FILTER, ['roleKey' => 'employee'])), 'a field that is not sensitive is always a filter');
    }

    public function test_a_field_that_is_not_sensitive_is_never_masked_or_hidden_in_a_list(): void
    {
        $fields = $this->resolve([FieldBuilder::definition(['id' => 1, 'sensitive' => false])], Surface::LIST, ['roleKey' => 'employee']);

        $this->assertCount(1, $fields);
        $this->assertFalse($fields[0]->masked);
    }

    public function test_the_view_roles_still_apply_to_a_sensitive_field(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'sensitive' => true, 'viewRoles' => ['hr_manager']])];

        $this->assertSame([], $this->resolve($defs, Surface::LIST, ['roleKey' => 'administrator']), 'privileged, but not among the view roles');
        $this->assertCount(1, $this->resolve($defs, Surface::LIST, ['roleKey' => 'hr_manager']));
    }

    // ── reasons ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_field_says_in_one_plain_sentence_why_it_is_there(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'sortOrder' => 1]),
            FieldBuilder::definition(['id' => 2, 'sortOrder' => 2, 'scope' => Scope::GROUP, 'ownerOrgId' => 2]),
            FieldBuilder::definition(['id' => 3, 'sortOrder' => 3, 'scope' => Scope::PLATFORM, 'ownerOrgId' => null]),
            FieldBuilder::definition(['id' => 4, 'sortOrder' => 4, 'ownerOrgId' => 9, 'legacyCommonToAll' => true]),
        ];

        $reasons = [];

        foreach ($this->resolve($defs, Surface::DETAIL, [], 1, 2, [3 => true]) as $field) {
            $reasons[$field->definition->id] = $field->reason;
        }

        $this->assertSame([
            1 => 'Yours: made by this organisation.',
            2 => 'From your group.',
            3 => 'Offered by the platform and switched on here.',
            4 => 'An older field that applies to every organisation.',
        ], $reasons);

        foreach ($reasons as $sentence) {
            $this->assertMatchesRegularExpression('/^[^\n]+\.$/', $sentence, 'one sentence, ending in a full stop');
        }
    }

    public function test_the_group_that_made_a_field_is_told_it_is_shared_with_its_branches(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'scope' => Scope::GROUP, 'ownerOrgId' => 1])];

        $fields = $this->resolve($defs, Surface::DETAIL, [], 1, null);

        $this->assertSame('Yours: shared with your branches.', $fields[0]->reason);
    }

    public function test_an_organisations_own_legacy_flagged_field_is_described_as_the_older_field_it_is(): void
    {
        $fields = $this->resolve([FieldBuilder::definition(['id' => 1, 'ownerOrgId' => 1, 'legacyCommonToAll' => true])], Surface::DETAIL);

        $this->assertSame('An older field that applies to every organisation.', $fields[0]->reason);
    }

    // ── what the settings screen lists ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_editor_also_lists_this_organisations_own_hidden_fields_flagged_by_state(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'sortOrder' => 3]),
            FieldBuilder::definition(['id' => 2, 'sortOrder' => 1, 'state' => State::HIDDEN]),
            FieldBuilder::definition(['id' => 3, 'sortOrder' => 2, 'state' => State::REMOVED]),
        ];
        $actor = FieldBuilder::actor();

        $this->assertSame([1], self::ids(FieldResolver::resolve($defs, 1, null, [], Surface::EDIT, $actor)));

        $editor = FieldResolver::forEditor($defs, 1, null, [], Surface::EDIT, $actor);
        $this->assertSame([2, 1], self::ids($editor), 'a removed field is gone from the editor too; the order is the same sort order');
        $this->assertSame([State::HIDDEN, State::ACTIVE], array_map(static fn (ResolvedField $f): string => $f->definition->state, $editor));
    }

    public function test_a_hidden_field_in_the_editor_cannot_be_typed_into_and_says_so(): void
    {
        $defs = [FieldBuilder::definition(['id' => 2, 'state' => State::HIDDEN, 'required' => true])];

        $field = FieldResolver::forEditor($defs, 1, null, [], Surface::EDIT, FieldBuilder::actor())[0];

        $this->assertFalse($field->editable);
        $this->assertFalse($field->required, 'a hidden field never blocks a save');
        $this->assertFalse($field->masked);
        $this->assertSame('Hidden. Saved answers are kept.', $field->reason);
    }

    public function test_the_editor_never_lists_other_organisations_hidden_fields_or_hidden_legacy_ones(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'ownerOrgId' => 9, 'state' => State::HIDDEN]),
            FieldBuilder::definition(['id' => 2, 'scope' => Scope::GROUP, 'ownerOrgId' => 2, 'state' => State::HIDDEN]),
            FieldBuilder::definition(['id' => 3, 'scope' => Scope::PLATFORM, 'ownerOrgId' => null, 'state' => State::HIDDEN]),
            FieldBuilder::definition(['id' => 4, 'ownerOrgId' => 1, 'legacyCommonToAll' => true, 'state' => State::HIDDEN]),
        ];

        $editor = FieldResolver::forEditor($defs, 1, 2, [3 => true], Surface::EDIT, FieldBuilder::actor());

        $this->assertSame([], $editor, 'a branch cannot bring back its parent\'s hidden group field, nobody brings back a hidden platform or legacy one');
    }

    public function test_the_group_that_owns_a_hidden_group_field_sees_it_in_the_editor(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'scope' => Scope::GROUP, 'ownerOrgId' => 1, 'state' => State::HIDDEN])];

        $this->assertSame([1], self::ids(FieldResolver::forEditor($defs, 1, null, [], Surface::EDIT, FieldBuilder::actor())));
    }

    public function test_the_editor_is_not_narrowed_by_role_or_sensitivity_because_it_lists_definitions_not_data(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'viewRoles' => ['hr_manager']]),
            FieldBuilder::definition(['id' => 2, 'sensitive' => true]),
        ];
        $actor = FieldBuilder::actor(['roleKey' => 'employee']);

        $this->assertSame([], FieldResolver::resolve($defs, 1, null, [], Surface::LIST, $actor));
        $this->assertSame([1, 2], self::ids(FieldResolver::forEditor($defs, 1, null, [], Surface::LIST, $actor)));
        $this->assertFalse(FieldResolver::forEditor($defs, 1, null, [], Surface::LIST, $actor)[1]->masked);
    }

    public function test_the_editor_applies_the_same_scope_rules_as_the_resolver(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'ownerOrgId' => 9]),
            FieldBuilder::definition(['id' => 2, 'scope' => Scope::PLATFORM, 'ownerOrgId' => null]),
            FieldBuilder::definition(['id' => 3, 'scope' => Scope::GROUP, 'ownerOrgId' => 2]),
        ];

        $this->assertSame([3], self::ids(FieldResolver::forEditor($defs, 1, 2, [], Surface::EDIT, FieldBuilder::actor())));
        $this->assertSame([2, 3], self::ids(FieldResolver::forEditor($defs, 1, 2, [2 => true], Surface::EDIT, FieldBuilder::actor())));
    }

    // ── the clash rule beyond the table ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_own_field_hides_a_group_field_with_the_same_key_whatever_its_case(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'key' => 'Staff_Code', 'ownerOrgId' => 1]),
            FieldBuilder::definition(['id' => 2, 'key' => 'staff_code', 'scope' => Scope::GROUP, 'ownerOrgId' => 2]),
        ];

        $this->assertSame([1], self::ids($this->resolve($defs, Surface::DETAIL, [], 1, 2)));
    }

    public function test_a_clash_is_per_entity(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'entity' => 'employee', 'key' => 'code', 'ownerOrgId' => 1]),
            FieldBuilder::definition(['id' => 2, 'entity' => 'lead', 'key' => 'code', 'scope' => Scope::GROUP, 'ownerOrgId' => 2]),
        ];

        $this->assertSame([1, 2], self::ids($this->resolve($defs, Surface::DETAIL, [], 1, 2)));
    }

    public function test_a_hidden_own_field_does_not_hide_the_groups_field_so_hiding_an_override_brings_the_group_one_back(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'key' => 'code', 'ownerOrgId' => 1, 'state' => State::HIDDEN]),
            FieldBuilder::definition(['id' => 2, 'key' => 'code', 'scope' => Scope::GROUP, 'ownerOrgId' => 2]),
        ];

        $this->assertSame([2], self::ids($this->resolve($defs, Surface::DETAIL, [], 1, 2)));
    }

    public function test_an_own_field_hides_another_organisations_legacy_field_with_the_same_key(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'key' => 'code', 'ownerOrgId' => 1]),
            FieldBuilder::definition(['id' => 2, 'key' => 'code', 'ownerOrgId' => 9, 'legacyCommonToAll' => true]),
        ];

        $this->assertSame([1], self::ids($this->resolve($defs, Surface::DETAIL)));
    }

    public function test_another_organisations_field_with_the_same_key_does_not_clash(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 1, 'key' => 'code', 'ownerOrgId' => 9]),
            FieldBuilder::definition(['id' => 2, 'key' => 'code', 'scope' => Scope::GROUP, 'ownerOrgId' => 2]),
        ];

        $this->assertSame([2], self::ids($this->resolve($defs, Surface::DETAIL, [], 1, 2)));
    }

    // ── traps around nulls and states ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_group_field_with_no_owner_is_never_visible_even_when_the_organisation_has_no_parent(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'scope' => Scope::GROUP, 'ownerOrgId' => null])];

        $this->assertSame([], $this->resolve($defs, Surface::DETAIL, [], 1, null), 'null must not equal null');
        $this->assertSame([], $this->resolve($defs, Surface::DETAIL, [], 1, 2));
    }

    public function test_a_group_field_is_visible_only_to_its_owner_and_its_owners_branches(): void
    {
        $defs = [FieldBuilder::definition(['id' => 1, 'scope' => Scope::GROUP, 'ownerOrgId' => 5])];

        $this->assertSame([], $this->resolve($defs, Surface::DETAIL, [], 1, null), 'a standalone organisation');
        $this->assertSame([], $this->resolve($defs, Surface::DETAIL, [], 1, 6), 'a branch of another group');
        $this->assertSame([1], self::ids($this->resolve($defs, Surface::DETAIL, [], 1, 5)), 'a branch of the owner');
        $this->assertSame([1], self::ids($this->resolve($defs, Surface::DETAIL, [], 5, null)), 'the owner itself');
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function switches(): array
    {
        return [
            'true' => [true, true],
            'the number 1 from a database' => [1, true],
            'the text 1 from a database' => ['1', true],
            'false' => [false, false],
            'the number 0' => [0, false],
            'the text 0' => ['0', false],
            'the text false' => ['false', false],
            'null' => [null, false],
        ];
    }

    #[DataProvider('switches')]
    public function test_a_platform_field_is_on_only_when_the_organisation_says_so(mixed $state, bool $visible): void
    {
        $defs = [FieldBuilder::definition(['id' => 4, 'scope' => Scope::PLATFORM, 'ownerOrgId' => null])];

        $this->assertSame($visible, $this->resolve($defs, Surface::DETAIL, [], 1, null, [4 => $state]) !== []);
    }

    public function test_a_platform_field_is_off_with_no_row_and_another_fields_row_does_not_switch_it_on(): void
    {
        $defs = [FieldBuilder::definition(['id' => 4, 'scope' => Scope::PLATFORM, 'ownerOrgId' => null])];

        $this->assertSame([], $this->resolve($defs, Surface::DETAIL, [], 1, null, []));
        $this->assertSame([], $this->resolve($defs, Surface::DETAIL, [], 1, null, [5 => true]));
    }

    public function test_hidden_and_removed_platform_group_and_legacy_fields_are_never_visible(): void
    {
        foreach ([State::HIDDEN, State::REMOVED] as $state) {
            $defs = [
                FieldBuilder::definition(['id' => 1, 'state' => $state]),
                FieldBuilder::definition(['id' => 2, 'state' => $state, 'scope' => Scope::GROUP, 'ownerOrgId' => 2]),
                FieldBuilder::definition(['id' => 3, 'state' => $state, 'scope' => Scope::PLATFORM, 'ownerOrgId' => null]),
                FieldBuilder::definition(['id' => 4, 'state' => $state, 'ownerOrgId' => 9, 'legacyCommonToAll' => true]),
            ];

            $this->assertSame([], $this->resolve($defs, Surface::DETAIL, [], 1, 2, [3 => true]), "state {$state}");
        }
    }

    public function test_a_state_nobody_has_heard_of_is_not_visible(): void
    {
        $this->assertSame([], $this->resolve([FieldBuilder::definition(['id' => 1, 'state' => 'archived'])], Surface::DETAIL));
    }

    public function test_a_scope_nobody_has_heard_of_is_not_visible_unless_the_legacy_flag_says_everyone(): void
    {
        $this->assertSame([], $this->resolve([FieldBuilder::definition(['id' => 1, 'scope' => 'planet'])], Surface::DETAIL));
        $this->assertSame([1], self::ids($this->resolve([FieldBuilder::definition(['id' => 1, 'scope' => 'planet', 'ownerOrgId' => 9, 'legacyCommonToAll' => true])], Surface::DETAIL)));
    }

    public function test_a_candidate_that_is_not_a_definition_is_skipped_and_a_repeated_id_appears_once(): void
    {
        $one = FieldBuilder::definition(['id' => 1]);
        $again = FieldBuilder::definition(['id' => 1, 'label' => 'Same id again']);

        $fields = $this->resolve([$one, 'not a definition', null, $again], Surface::DETAIL);

        $this->assertSame([1], self::ids($fields));
        $this->assertSame('Field 1', $fields[0]->definition->label, 'the first one wins');
    }

    // ── order ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_order_is_sort_order_then_id_including_negative_sort_orders(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 30, 'sortOrder' => 0]),
            FieldBuilder::definition(['id' => 10, 'sortOrder' => 5]),
            FieldBuilder::definition(['id' => 20, 'sortOrder' => 0]),
            FieldBuilder::definition(['id' => 40, 'sortOrder' => -3]),
            FieldBuilder::definition(['id' => 5, 'sortOrder' => 5]),
        ];

        $this->assertSame([40, 20, 30, 5, 10], self::ids($this->resolve($defs, Surface::DETAIL)));
    }

    public function test_the_order_does_not_depend_on_the_order_the_candidates_arrive_in(): void
    {
        $defs = [
            FieldBuilder::definition(['id' => 3, 'sortOrder' => 1]),
            FieldBuilder::definition(['id' => 1, 'sortOrder' => 2]),
            FieldBuilder::definition(['id' => 2, 'sortOrder' => 1]),
        ];

        $forwards = self::ids($this->resolve($defs, Surface::DETAIL));
        $backwards = self::ids($this->resolve(array_reverse($defs), Surface::DETAIL));

        $this->assertSame([2, 3, 1], $forwards);
        $this->assertSame($forwards, $backwards);
    }

    public function test_the_surface_constants_are_the_six_the_contract_names(): void
    {
        $this->assertSame(['create', 'edit', 'detail', 'list', 'filter', 'export'], Surface::all());
        $this->assertTrue(Surface::isEditable('create') && Surface::isEditable('edit'));
        $this->assertFalse(Surface::isEditable('detail') || Surface::isEditable('list') || Surface::isEditable('filter') || Surface::isEditable('export'));
        $this->assertSame(['administrator', 'hr_manager', 'hr_executive'], FieldResolver::PRIVILEGED_ROLES);
        $this->assertSame(['text', 'textarea', 'number', 'date', 'yesno', 'dropdown', 'pickmany', 'phone', 'email'], FieldType::offeredForNew());
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<mixed>  $defs
     * @param  array<string, mixed>  $actor  overrides for the person asking
     * @param  array<int, mixed>  $states
     * @return list<ResolvedField>
     */
    private function resolve(array $defs, string $surface, array $actor = [], int $org = 1, ?int $parent = null, array $states = []): array
    {
        return FieldResolver::resolve($defs, $org, $parent, $states, $surface, FieldBuilder::actor(['orgId' => $org] + $actor));
    }

    /**
     * @param  list<ResolvedField>  $fields
     * @return list<int>
     */
    private static function ids(array $fields): array
    {
        return array_map(static fn (ResolvedField $f): int => $f->definition->id, $fields);
    }
}

<?php

namespace App\Domain\Fields;

use InvalidArgumentException;

/**
 * Which custom fields a person sees on a screen: the scope rules R1 to R5 of CONTRACT.md in one place, with no database. The caller loads the candidate definitions of ONE
 * entity (it may load too many: other organisations' fields are filtered out here, which is the whole point) and hands them over with the organisation's on/off choices.
 *
 * Rule R2, in words. A definition is visible to organisation O when it is active and
 * - it is an `org` field and O owns it; or
 * - it is a `group` field and O, or O's parent, owns it; or
 * - it is a `platform` field and O has switched it on (`$orgStates[fieldId] === true`; no row means off); or
 * - it carries the legacy `common_to_all` flag (on for everyone).
 * CLASH: if O has an ACTIVE `org` field with the same key on the entity, any group, platform or legacy field with that key is not visible to O (a hidden own field does not
 * count: the owner can hide its own override to get the group's field back). Hidden and removed definitions are never visible. Order: `sortOrder`, then id.
 *
 * Rule R5: a null organisation sees nothing.
 *
 * On top of that the role rules, per person (see `present()`): empty `viewRoles` / `editRoles` mean "whoever may view / edit the record" (the record's own policy decides),
 * a non-empty list restricts to those role keys, and a platform owner passes. A `sensitive` field is hidden from the list and the export unless the person is privileged or
 * one of the field's editors, and is masked for a privileged person who is no editor.
 */
final class FieldResolver
{
    /** Roles that may see a sensitive field in a list or an export (masked, unless the field names them as editors). The list lives on `Actor`. */
    public const PRIVILEGED_ROLES = Actor::PRIVILEGED_ROLES;

    private const OWN = 'own';

    private const GROUP_OWN = 'group_own';

    private const GROUP_PARENT = 'group_parent';

    private const PLATFORM = 'platform';

    private const LEGACY = 'legacy';

    private const HIDDEN = 'hidden';

    /**
     * The fields the person sees on `$surface`, in order.
     *
     * @param  list<FieldDefinition>  $candidates  the definitions of one entity
     * @param  array<int, bool>  $orgStates  field id => switched on, for THIS organisation
     * @return list<ResolvedField>
     */
    public static function resolve(array $candidates, ?int $orgId, ?int $parentOrgId, array $orgStates, string $surface, Actor $actor): array
    {
        return self::run($candidates, $orgId, $parentOrgId, $orgStates, $surface, $actor, false);
    }

    /**
     * What the Field settings screen lists: everything `resolve()` returns, plus this organisation's own HIDDEN definitions (flagged by `definition->state`) so that they can be
     * shown again. It lists definitions, not data, so it is not narrowed by the viewer's role or by sensitivity: an administrator must never lose a field from the settings by
     * restricting it to somebody else's role.
     *
     * @param  list<FieldDefinition>  $candidates
     * @param  array<int, bool>  $orgStates
     * @return list<ResolvedField>
     */
    public static function forEditor(array $candidates, ?int $orgId, ?int $parentOrgId, array $orgStates, string $surface, Actor $actor): array
    {
        return self::run($candidates, $orgId, $parentOrgId, $orgStates, $surface, $actor, true);
    }

    /**
     * The fields an organisation may put in a REPORT: the ones it has on its screens (rule R2, the same clash rule), in order, minus every field a report cannot judge for the person reading it.
     *
     * A report is built once and read by whoever may open it, so it cannot ask "who is looking". A field limited to some roles, or marked sensitive, is therefore left out of every report
     * rather than shown to somebody the field was never meant for; the way to put such a field in a report is to read it where the role is known (a screen, a download).
     *
     * @param  list<FieldDefinition>  $candidates  the definitions of one entity
     * @param  array<int, bool>  $orgStates  field id => switched on, for THIS organisation
     * @return list<FieldDefinition>
     */
    public static function forReport(array $candidates, ?int $orgId, ?int $parentOrgId, array $orgStates): array
    {
        if ($orgId === null) {
            return [];
        }

        $ownKeys = self::ownKeys($candidates, $orgId);
        $picked = [];
        $seen = [];

        foreach ($candidates as $definition) {
            if (! $definition instanceof FieldDefinition || isset($seen[$definition->id])) {
                continue;
            }

            $seen[$definition->id] = true;

            if (self::visibility($definition, $orgId, $parentOrgId, $orgStates, $ownKeys, false) !== null && ! $definition->sensitive && $definition->viewRoles === []) {
                $picked[] = $definition;
            }
        }

        usort($picked, static fn (FieldDefinition $a, FieldDefinition $b): int => [$a->sortOrder, $a->id] <=> [$b->sortOrder, $b->id]);

        return $picked;
    }

    /**
     * @param  list<FieldDefinition>  $candidates
     * @param  array<int, bool>  $orgStates
     * @return list<ResolvedField>
     */
    private static function run(array $candidates, ?int $orgId, ?int $parentOrgId, array $orgStates, string $surface, Actor $actor, bool $forEditor): array
    {
        if (! Surface::isValid($surface)) {
            throw new InvalidArgumentException('Unknown surface "' . $surface . '"; use one of: ' . implode(', ', Surface::all()) . '.');
        }

        // R5: an account with no organisation sees nothing.
        if ($orgId === null) {
            return [];
        }

        $ownKeys = self::ownKeys($candidates, $orgId);
        $picked = [];
        $seen = [];

        foreach ($candidates as $definition) {
            if (! $definition instanceof FieldDefinition || isset($seen[$definition->id])) {
                continue;
            }

            $seen[$definition->id] = true;
            $why = self::visibility($definition, $orgId, $parentOrgId, $orgStates, $ownKeys, $forEditor);

            if ($why !== null) {
                $picked[] = [$definition, $why];
            }
        }

        usort($picked, static fn (array $a, array $b): int => [$a[0]->sortOrder, $a[0]->id] <=> [$b[0]->sortOrder, $b[0]->id]);

        $resolved = [];

        foreach ($picked as [$definition, $why]) {
            $field = self::present($definition, $why, $surface, $actor, $forEditor);

            if ($field !== null) {
                $resolved[] = $field;
            }
        }

        return $resolved;
    }

    /**
     * The keys of this organisation's own ACTIVE `org` fields: the ones that win a clash.
     *
     * @param  list<FieldDefinition>  $candidates
     * @return array<string, true>
     */
    private static function ownKeys(array $candidates, int $orgId): array
    {
        $keys = [];

        foreach ($candidates as $definition) {
            if ($definition instanceof FieldDefinition
                && $definition->scope === Scope::ORG
                && $definition->ownerOrgId === $orgId
                && $definition->state === State::ACTIVE) {
                $keys[self::keyOf($definition)] = true;
            }
        }

        return $keys;
    }

    private static function keyOf(FieldDefinition $definition): string
    {
        // Compared the way the database compares the unique `live_key`: without regard to case.
        return $definition->entity . "\0" . mb_strtolower(trim($definition->key));
    }

    /**
     * Why this definition is on the organisation's screen (one of the constants above), or null when it is not.
     *
     * @param  array<int, bool>  $orgStates
     * @param  array<string, true>  $ownKeys
     */
    private static function visibility(FieldDefinition $d, int $orgId, ?int $parentOrgId, array $orgStates, array $ownKeys, bool $forEditor): ?string
    {
        // A null owner never equals anything: with a null parent, `null === null` would otherwise make every ownerless group field "the parent's".
        $ownsIt = $d->ownerOrgId !== null && $d->ownerOrgId === $orgId;

        if ($d->state !== State::ACTIVE) {
            $listed = $forEditor
                && $d->state === State::HIDDEN
                && $ownsIt
                && ! $d->legacyCommonToAll
                && in_array($d->scope, [Scope::ORG, Scope::GROUP], true);

            return $listed ? self::HIDDEN : null;
        }

        // The organisation's own field is never pushed out by a clash: it is the one that wins.
        if ($d->scope === Scope::ORG && $ownsIt) {
            return $d->legacyCommonToAll ? self::LEGACY : self::OWN;
        }

        if (isset($ownKeys[self::keyOf($d)])) {
            return null;
        }

        if ($d->legacyCommonToAll) {
            return self::LEGACY;
        }

        if ($d->scope === Scope::GROUP && $d->ownerOrgId !== null) {
            if ($ownsIt) {
                return self::GROUP_OWN;
            }

            return $parentOrgId !== null && $d->ownerOrgId === $parentOrgId ? self::GROUP_PARENT : null;
        }

        if ($d->scope === Scope::PLATFORM && self::isOn($orgStates[$d->id] ?? false)) {
            return self::PLATFORM;
        }

        return null;
    }

    private static function isOn(mixed $state): bool
    {
        return $state === true || $state === 1 || $state === '1';
    }

    /** Apply the role rules and the sensitive rule to a field that is on the organisation's screen; null when this person does not get it. */
    private static function present(FieldDefinition $d, string $why, string $surface, Actor $actor, bool $forEditor): ?ResolvedField
    {
        if ($why === self::HIDDEN) {
            return new ResolvedField($d, false, false, false, self::reason($why));
        }

        $owner = $actor->isPlatformOwner;

        if (! $forEditor && ! $owner && $d->viewRoles !== [] && ! $actor->hasAnyRole($d->viewRoles)) {
            return null;
        }

        $masked = false;

        if (! $forEditor && $d->sensitive && ($surface === Surface::LIST || $surface === Surface::EXPORT || $surface === Surface::FILTER)) {
            $isEditor = $owner || $actor->hasAnyRole($d->editRoles);
            $isPrivileged = $owner || $actor->hasPrivilegedRole();

            if (! $isEditor && ! $isPrivileged) {
                return null;
            }

            $masked = $isPrivileged && ! $isEditor;

            // A person who is shown only "••••" must not be able to FILTER by the real value either: filtering is how a hidden answer is read out one guess at a time ("is it O positive?
            // is it A positive?"). Only a person who may see the real value gets the field as a filter.
            if ($surface === Surface::FILTER && $masked) {
                return null;
            }
        }

        $editable = Surface::isEditable($surface) && ($owner || $d->editRoles === [] || $actor->hasAnyRole($d->editRoles));

        return new ResolvedField($d, $editable, $d->required && $editable, $masked, self::reason($why));
    }

    private static function reason(string $why): string
    {
        return match ($why) {
            self::OWN => 'Yours: made by this organisation.',
            self::GROUP_OWN => 'Yours: shared with your branches.',
            self::GROUP_PARENT => 'From your group.',
            self::PLATFORM => 'Offered by the platform and switched on here.',
            self::LEGACY => 'An older field that applies to every organisation.',
            default => 'Hidden. Saved answers are kept.',
        };
    }
}

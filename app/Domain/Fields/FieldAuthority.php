<?php

namespace App\Domain\Fields;

/**
 * Who may change a DEFINITION (rule R4). Changing an answer is a different question, answered by the record's policy and the field's own roles.
 *
 * - `org`: the request's organisation is the owner.
 * - `group`: the request's organisation is the owner, i.e. the parent's own context. A delegate account (a parent's person working inside a branch) never counts, and neither
 *   does a branch administrator.
 * - `platform`: a platform owner.
 * - the legacy `common_to_all` flag: nobody, whatever the scope says. Other readers depend on those rows (reports, the teacher resources), so they are read-only to every
 *   organisation.
 *
 * Every one of these also needs the Field Settings right; that is checked by the route, not here. `$requestOrgId` is the organisation of the token owner (rule R5): the
 * caller must never pass a header or an input.
 */
final class FieldAuthority
{
    public static function canManage(FieldDefinition $d, ?int $requestOrgId, Actor $actor): bool
    {
        if ($d->legacyCommonToAll) {
            return false;
        }

        // A null owner or a null request organisation can never be "the same organisation", so null === null is guarded out explicitly.
        $sameOrg = $requestOrgId !== null && $d->ownerOrgId !== null && $requestOrgId === $d->ownerOrgId;

        return match ($d->scope) {
            Scope::ORG => $sameOrg,
            Scope::GROUP => $sameOrg && ! $actor->isDelegate,
            Scope::PLATFORM => $actor->isPlatformOwner,
            default => false,
        };
    }
}

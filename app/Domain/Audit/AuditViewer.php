<?php

namespace App\Domain\Audit;

use App\Support\RoleKey;
use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;

/**
 * WHO IS LOOKING.
 *
 * Built from the caller's RESOLVED identity (the token), never from a request value. The role is read through RoleKey, exactly as the route middleware does: most live
 * profiles have `role_key = NULL`, and a raw read would silently refuse the administrator of nine organisations (see SubjectAuthority's own notes).
 */
final class AuditViewer
{
    /** The tier that sees every event of its organisation and the technical details. */
    public const FULL_TIER = ['administrator', 'auditor'];

    public function __construct(
        public readonly int $userId,
        public readonly int $tenantId,
        public readonly ?string $roleKey,
    ) {
    }

    /** @param array{user:object, user_id:int, sub_institute_id:int} $identity the result of ResolvesApiIdentity::resolveApiIdentity() */
    public static function fromIdentity(array $identity): self
    {
        return new self((int) $identity['user_id'], (int) $identity['sub_institute_id'], RoleKey::forUser($identity['user']));
    }

    public function isFullTier(): bool
    {
        // FULL_TIER holds ROLE KEYS, so it is compared as role keys. RoleKey::satisfies() takes the route vocabulary ('admin', 'hr'...) and does not know the key
        // 'administrator': through it a real administrator was NOT in the full tier (found 15 Dec 2026 by the backfill track; only auditors passed).
        return SubjectAuthority::roleSatisfies($this->roleKey, self::FULL_TIER);
    }

    /** May read other people's HR records, so may read the history of those records (administrator, HR, executive, auditor). */
    public function canReadPeople(): bool
    {
        return SubjectAuthority::roleSatisfies($this->roleKey, SubjectAuthority::HR_ELEVATED);
    }

    /**
     * May this viewer read the HISTORY of one record? The same question the record itself asks, so a person cannot learn from the history what the record would not tell them.
     * Anything this does not know how to judge is refused, except for the full tier.
     */
    public function canViewHistoryOf(string $entityType, int $entityId): bool
    {
        if ($entityId <= 0) {
            return false;
        }

        if (in_array($entityType, (array) config('audit.person_entities', []), true)) {
            if (! $this->personInTenant($entityId)) {
                return false; // a person of another organisation answers like a person that does not exist
            }

            return $entityId === $this->userId
                || $this->canReadPeople()
                || SubjectAuthority::roleSatisfies($this->roleKey, SubjectAuthority::PEOPLE_MANAGERS);
        }

        return $this->isFullTier();
    }

    private function personInTenant(int $userId): bool
    {
        try {
            return DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $this->tenantId)->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}

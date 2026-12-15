<?php

namespace App\Domain\Audit;

use Illuminate\Database\Query\Builder;

/**
 * WHICH ROWS MAY THIS PERSON SEE: ONE SCOPE, USED BY EVERY ENDPOINT.
 *
 * The central list, the detail of one event, the history of one record, "my activity" and the export all call scope(). A list that grants a wider tier than the detail
 * endpoint checks makes rows that open as "not found": this repository has had that bug three times, and the cure is one function.
 *
 * Tenant first, always: the token decides it. Then the mode:
 *   central   the full tier (administrator, auditor) sees everything of its organisation. Anyone else who was given the Audit right sees their own events, and, when their
 *             role may read people's records, the business events of the organisation, never the security events of others.
 *   history   the history of ONE record: the caller has already asked AuditViewer::canViewHistoryOf(), so only the tenant is applied here.
 *   mine      what I did, and what was done about me. Nothing else, whatever is asked.
 */
final class Visibility
{
    public static function scope(Builder $query, AuditViewer $viewer, string $mode): Builder
    {
        $query->where('e.sub_institute_id', $viewer->tenantId);

        if ($mode === 'mine') {
            return $query->where(fn (Builder $q) => $q
                ->where('e.actor_id', $viewer->userId)
                ->orWhere('e.subject_user_id', $viewer->userId)
                ->orWhere('e.acting_for_id', $viewer->userId));
        }

        if ($mode === 'history' || $viewer->isFullTier()) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($viewer) {
            $q->where('e.actor_id', $viewer->userId)->orWhere('e.subject_user_id', $viewer->userId);

            if ($viewer->canReadPeople()) {
                // Business and activity events of the organisation, and never a security event about somebody else. NULL tier = an older event: a security type stays hidden.
                $q->orWhere(function (Builder $others) {
                    $others->where(fn (Builder $tier) => $tier->whereIn('e.tier', ['business', 'activity'])->orWhereNull('e.tier'));

                    foreach (['auth', 'access', 'rights', 'role', 'audit', 'login'] as $prefix) {
                        $others->where('e.type', 'not like', $prefix . '.%');
                    }
                });
            }
        });
    }
}

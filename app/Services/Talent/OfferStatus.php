<?php

namespace App\Services\Talent;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one answer to "has this offer been accepted?".
 *
 * `talent_offers.status` is ENUM('draft','sent','rejected','expired') on every database (SHOW COLUMNS on dev and live, 21 Dec 2026) and can never hold 'accepted'.
 * Acceptance is recorded in `talent_offer_acceptances` (decision = 'accepted', `accepted_employee_id` = the person it created). Every reader that needs "accepted" asks
 * here, so the Offers list, the onboarding guards, the "start from offer" picker and the candidate's tracking page cannot disagree about it again.
 *
 * The 19 Dec guards compared `talent_offers.status` with 'accepted' directly: that comparison can never be true, so Start-onboarding-from-offer failed for every offer
 * (and, through a `deleted_at` lookup on a table that has no such column, failed with a database error when an offer id was supplied at all).
 */
final class OfferStatus
{
    /**
     * The accepted offers of one organisation: offer id => the employee that accepting it produced (null when none was recorded).
     *
     * @param  list<int>|null  $offerIds  limit to these offers; null = every accepted offer of the organisation
     * @return Collection<int, int|null>
     */
    public static function accepted(int $tenant, ?array $offerIds = null): Collection
    {
        return DB::table('talent_offer_acceptances')
            ->where('sub_institute_id', $tenant)
            ->where('decision', 'accepted')
            ->whereNull('deleted_at')
            ->when($offerIds !== null, fn ($query) => $query->whereIn('offer_id', $offerIds ?: [0]))
            ->pluck('accepted_employee_id', 'offer_id');
    }

    public static function isAccepted(int $tenant, int $offerId): bool
    {
        return self::accepted($tenant, [$offerId])->has($offerId);
    }

    /** The employee an accepted offer produced, or null (not accepted, or accepted without a recorded employee). */
    public static function employeeOf(int $tenant, int $offerId): ?int
    {
        $employee = self::accepted($tenant, [$offerId])->get($offerId);

        return $employee ? (int) $employee : null;
    }

    /**
     * What a person should read for an offer: 'accepted' once accepted, otherwise the stored status.
     *
     * @param  Collection<int, int|null>  $accepted  the result of accepted() for the same organisation
     */
    public static function presented(object $offer, Collection $accepted): string
    {
        return $accepted->has($offer->id) ? 'accepted' : (string) $offer->status;
    }
}
